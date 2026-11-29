<?php
/**
 * Bank statement matching (2.11): read a bank export, match each incoming
 * payment to the unpaid Events it settles, and — only after review — mark
 * them paid.
 *
 * Nothing here writes on upload. The statement is parsed into plain lines and
 * kept in a per-user transient; every review re-runs the matching against the
 * live register, so the screen always reflects what is still unpaid. Writes
 * happen only in apply(), for the rows the owner ticked, and every amount is
 * re-checked there against the database rather than trusted from the form.
 *
 * Amounts are compared in integer grosze (cents) throughout, never as floats.
 *
 * @package MM_Register
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parser, matcher and apply step for bank statements.
 */
class MMR_Bank {

	/** Option holding account numbers (digits only) whose payments are never client payments. */
	const IGNORE_OPTION = 'mmr_bank_ignored_accounts';

	/**
	 * Option holding payer names (folded) that are never client payments —
	 * for banks such as Revolut whose export carries no sender account.
	 */
	const IGNORE_NAMES_OPTION = 'mmr_bank_ignored_names';

	/** Transient prefix for the uploaded statement awaiting review. */
	const PREVIEW_KEY = 'mmr_bank_preview_';

	/** Transient prefix for the outcome of the last apply. */
	const RESULT_KEY = 'mmr_bank_result_';

	/** Bulk matching looks at no more than this many events per payer. */
	const SUBSET_LIMIT = 14;

	/* ---------------------------------------------------------------------
	 * Small pure helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Parse a money string into integer cents: `5 900,00 PLN`, `1234.56`,
	 * `-25,00`, `800.00` (a DECIMAL from the database). String-based, so no
	 * float rounding ever touches the figure.
	 *
	 * @param mixed $value Raw amount.
	 * @return int|null Cents, or null when there is no number.
	 */
	public static function to_cents( $value ) {
		$s = str_replace( array( "\xc2\xa0", ' ', "\t" ), '', (string) $value );
		$s = preg_replace( '/[^0-9,.\-+]/', '', $s );
		if ( '' === $s ) {
			return null;
		}
		$negative = ( '-' === $s[0] );
		$s = ltrim( $s, '+-' );

		$last_comma = strrpos( $s, ',' );
		$last_dot = strrpos( $s, '.' );
		$sep = null;
		if ( false !== $last_comma && false !== $last_dot ) {
			$sep = $last_comma > $last_dot ? ',' : '.';
		} elseif ( false !== $last_comma ) {
			$sep = ',';
		} elseif ( false !== $last_dot ) {
			$sep = '.';
		}
		if ( null !== $sep ) {
			$pos = strrpos( $s, $sep );
			$int = substr( $s, 0, $pos );
			$frac = substr( $s, $pos + 1 );
		} else {
			$int = $s;
			$frac = '';
		}
		$int = preg_replace( '/\D/', '', $int );
		$frac = preg_replace( '/\D/', '', $frac );
		// A lone separator followed by exactly three digits is a thousands
		// separator (`1.234`), not a decimal point.
		if ( 3 === strlen( $frac ) && ( false === $last_comma || false === $last_dot ) ) {
			$int .= $frac;
			$frac = '';
		}
		if ( '' === $int && '' === $frac ) {
			return null;
		}
		$cents = (int) $int * 100 + (int) substr( str_pad( $frac, 2, '0' ), 0, 2 );
		return $negative ? -$cents : $cents;
	}

	/**
	 * Cents as a `DECIMAL(10,2)` string for storage.
	 *
	 * @param int $cents Cents.
	 * @return string
	 */
	public static function cents_to_decimal( $cents ) {
		$cents = (int) $cents;
		$sign = $cents < 0 ? '-' : '';
		$cents = abs( $cents );
		return sprintf( '%s%d.%02d', $sign, intdiv( $cents, 100 ), $cents % 100 );
	}

	/**
	 * Cents as `1 234,56 zł`.
	 *
	 * @param int $cents Cents.
	 * @return string
	 */
	public static function money( $cents ) {
		return mmr_money( self::cents_to_decimal( $cents ) );
	}

	/**
	 * Upper-case, diacritics removed, for comparing names and headers.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function fold( $text ) {
		$text = (string) $text;
		$text = strtr( $text, array(
			'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
			'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z',
		) );
		if ( function_exists( 'remove_accents' ) ) {
			$text = remove_accents( $text );
		}
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text, 'UTF-8' ) : strtoupper( $text );
	}

	/**
	 * Words that say nothing about who paid: legal forms, transfer
	 * boilerplate, lesson vocabulary, months.
	 *
	 * @return string[]
	 */
	protected static function stop_words() {
		return array(
			'SPOLKA', 'OGRANICZONA', 'ODPOWIEDZIALNOSCIA', 'AKCYJNA', 'KOMANDYTOWA', 'JAWNA', 'CYWILNA',
			'PRZELEW', 'ZEWNETRZNY', 'WEWNETRZNY', 'PRZYCHODZACY', 'WYCHODZACY', 'SRODKOW', 'NATYCHMIASTOWY',
			'WARSZAWA', 'POLSKA', 'POLAND', 'FAKTURA', 'FAKTURY', 'FAKTURE', 'FAKTURZE', 'OPLATA', 'PLATNOSC',
			'ZAJECIA', 'LEKCJE', 'LEKCJA', 'LEKCJI', 'JEZYKA', 'JEZYK', 'ANGIELSKI', 'ANGIELSKIEGO', 'ANG',
			'KSEF', 'EFA', 'SPK', 'DLA', 'NIP', 'ZAPLATA', 'TYTUL', 'ENGLISH', 'PAYMENT', 'FROM', 'TRANSFER',
			'TOPUP', 'KURS', 'KURSU', 'ZA', 'NR',
			'STYCZEN', 'LUTY', 'MARZEC', 'KWIECIEN', 'MAJ', 'CZERWIEC', 'LIPIEC', 'SIERPIEN', 'WRZESIEN',
			'PAZDZIERNIK', 'LISTOPAD', 'GRUDZIEN',
		);
	}

	/**
	 * Distinct name-like words (≥ 3 letters, not boilerplate, not numbers).
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function tokens( $text ) {
		$words = preg_split( '/[^A-Z0-9]+/', self::fold( $text ), -1, PREG_SPLIT_NO_EMPTY );
		$stop = array_flip( self::stop_words() );
		$out = array();
		foreach ( $words as $word ) {
			if ( strlen( $word ) < 3 || ctype_digit( $word ) || isset( $stop[ $word ] ) ) {
				continue;
			}
			$out[ $word ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * Document references found in a piece of text: eFA-style numbers
	 * reduced to `year/month/day/seq` (so `eFA/2026/11/02/9/KSeF`,
	 * `EFA/2026/11/02/9` and a bare `2026/11/02/9` all agree), plus full
	 * KSeF reference numbers.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function refs( $text ) {
		$text = (string) $text;
		$out = array();
		if ( preg_match_all( '~(?<!\d)(20\d{2})\s*/\s*(\d{1,2})\s*/\s*(\d{1,2})\s*/\s*(\d{1,4})(?!\d)~', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$out[ sprintf( '%d/%d/%d/%d', $hit[1], $hit[2], $hit[3], $hit[4] ) ] = true;
			}
		}
		if ( preg_match_all( '~\b(\d{10}-\d{8}-[0-9A-F]{12}-[0-9A-F]{2})\b~i', $text, $m ) ) {
			foreach ( $m[1] as $hit ) {
				$out[ 'KSEF:' . strtoupper( $hit ) ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * The smallest set of amounts that adds up exactly to the target, or null.
	 * Amounts are positive cents; the search is capped at SUBSET_LIMIT items
	 * so it can never run away.
	 *
	 * @param array $amounts id => cents, in priority order.
	 * @param int   $target  Cents.
	 * @return int[]|null IDs.
	 */
	public static function find_subset( array $amounts, $target ) {
		$amounts = array_filter( $amounts, function ( $cents ) {
			return $cents > 0;
		} );
		$amounts = array_slice( $amounts, 0, self::SUBSET_LIMIT, true );
		$ids = array_keys( $amounts );
		$vals = array_values( $amounts );
		$n = count( $ids );

		for ( $size = 1; $size <= $n; $size++ ) {
			$found = self::subset_of_size( $vals, $target, $size, 0, array() );
			if ( null !== $found ) {
				return array_map( function ( $i ) use ( $ids ) {
					return $ids[ $i ];
				}, $found );
			}
		}
		return null;
	}

	/**
	 * Depth-first helper for find_subset().
	 *
	 * @param int[] $vals   Amounts.
	 * @param int   $target Remaining target.
	 * @param int   $size   Items still to pick.
	 * @param int   $start  First index to consider.
	 * @param int[] $picked Indexes picked so far.
	 * @return int[]|null
	 */
	protected static function subset_of_size( array $vals, $target, $size, $start, array $picked ) {
		if ( 0 === $size ) {
			return 0 === $target ? $picked : null;
		}
		$n = count( $vals );
		for ( $i = $start; $i <= $n - $size; $i++ ) {
			if ( $vals[ $i ] > $target ) {
				continue;
			}
			$found = self::subset_of_size( $vals, $target - $vals[ $i ], $size - 1, $i + 1, array_merge( $picked, array( $i ) ) );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}

	/* ---------------------------------------------------------------------
	 * Parsing
	 * ------------------------------------------------------------------ */

	/**
	 * Header aliases (folded, lower-case) → our field. The first alias found
	 * in the file wins, so the more precise column is listed first.
	 *
	 * mBank's business export (`#Data operacji;#Opis operacji;…;#Kwota`) and
	 * the retail one (`#Data księgowania;…;#Tytuł;#Nadawca/Odbiorca;#Numer
	 * konta;#Kwota`) are both covered; the Revolut aliases follow the columns
	 * Revolut documents for its CSV statements and are untested until a real
	 * export has been tried.
	 *
	 * @return array
	 */
	protected static function header_aliases() {
		return array(
			'date'         => array( 'data operacji', 'data ksiegowania', 'completed date', 'date completed (local)', 'date completed (utc)', 'started date', 'date started (utc)', 'data', 'date' ),
			'description'  => array( 'opis operacji', 'description', 'opis' ),
			'title'        => array( 'tytul', 'tytul operacji', 'reference' ),
			'counterparty' => array( 'nadawca/odbiorca', 'nadawca / odbiorca', 'payer', 'counterparty' ),
			'account'      => array( 'numer konta', 'rachunek nadawcy/odbiorcy' ),
			'amount'       => array( 'kwota', 'kwota operacji', 'amount' ),
			'currency'     => array( 'waluta', 'currency', 'payment currency', 'orig currency' ),
			'state'        => array( 'state', 'status' ),
		);
	}

	/**
	 * Normalise a header cell for alias lookup.
	 *
	 * @param string $cell Cell.
	 * @return string
	 */
	protected static function header_key( $cell ) {
		$cell = strtolower( self::fold( trim( (string) $cell, " \t#\"" ) ) );
		return preg_replace( '/\s+/', ' ', $cell );
	}

	/**
	 * Parse a bank export into plain incoming-payment lines.
	 *
	 * @param string $raw File contents.
	 * @return array lines, own_accounts, outgoing (count), skipped (count), error.
	 */
	public static function parse( $raw ) {
		$result = array(
			'lines'        => array(),
			'own_accounts' => array(),
			'outgoing'     => 0,
			'skipped'      => 0,
			'error'        => '',
		);
		$raw = (string) $raw;
		if ( 0 === strncmp( $raw, "\xEF\xBB\xBF", 3 ) ) {
			$raw = substr( $raw, 3 );
		}
		// mBank exports in Windows-1250; anything that is not valid UTF-8 is
		// assumed to be that.
		if ( '' !== $raw && ! preg_match( '//u', $raw ) ) {
			$converted = function_exists( 'iconv' ) ? @iconv( 'WINDOWS-1250', 'UTF-8//IGNORE', $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $converted && function_exists( 'mb_convert_encoding' ) ) {
				$converted = mb_convert_encoding( $raw, 'UTF-8', 'ISO-8859-2' );
			}
			$raw = false === $converted ? '' : $converted;
		}
		$raw = self::repair_double_encoding( $raw );
		if ( '' === trim( $raw ) ) {
			$result['error'] = __( 'The file is empty.', 'mm-register' );
			return $result;
		}

		$rows = null;
		$map = null;
		$header_at = 0;
		foreach ( array( ';', ',', "\t" ) as $delimiter ) {
			$rows = self::csv_rows( $raw, $delimiter );
			foreach ( $rows as $i => $row ) {
				$map = self::header_map( $row );
				if ( null !== $map ) {
					$header_at = $i;
					break 2;
				}
			}
		}
		if ( null === $map ) {
			$result['error'] = __( 'No column headers found. Upload the CSV export of the account history (it needs at least a date and an amount column).', 'mm-register' );
			return $result;
		}

		// Our own account numbers, from the lines above the header (mBank
		// lists the accounts the export covers there). Transfers between them
		// are never client payments.
		for ( $i = 0; $i < $header_at; $i++ ) {
			$flat = preg_replace( '/\s+/', '', implode( ' ', $rows[ $i ] ) );
			if ( preg_match_all( '/(?<!\d)(\d{26})(?!\d)/', $flat, $m ) ) {
				foreach ( $m[1] as $account ) {
					$result['own_accounts'][ $account ] = true;
				}
			}
		}
		$result['own_accounts'] = array_keys( $result['own_accounts'] );

		$seen = array();
		$count = count( $rows );
		for ( $i = $header_at + 1; $i < $count; $i++ ) {
			$line = self::row_to_line( $rows[ $i ], $map );
			if ( null === $line ) {
				continue;
			}
			if ( 'skip' === $line ) {
				$result['skipped']++;
				continue;
			}
			if ( $line['amount'] <= 0 ) {
				$result['outgoing']++;
				continue;
			}
			// Identity of a bank line across overlapping statements. The
			// occurrence number keeps two genuinely identical transfers on
			// one day apart, and stays stable when the same period is
			// exported again.
			$base = sha1( $line['date'] . '|' . $line['amount'] . '|' . $line['account'] . '|' . self::fold( preg_replace( '/\s+/', ' ', $line['description'] ) ) );
			$seen[ $base ] = isset( $seen[ $base ] ) ? $seen[ $base ] + 1 : 1;
			$line['key'] = $base . '#' . $seen[ $base ];
			$result['lines'][] = $line;
		}

		if ( empty( $result['lines'] ) && 0 === $result['outgoing'] ) {
			$result['error'] = __( 'No transactions found in the file.', 'mm-register' );
		}
		return $result;
	}

	/**
	 * Undo UTF-8 that was encoded twice (Revolut's CSV turns "CHUDZIŃSKI"
	 * into "CHUDZIÅ\u{83}SKI"). Such a file holds only characters up to
	 * U+00FF and becomes valid UTF-8 again when those are read back as
	 * bytes. Correct Polish text never passes both tests — ą, ł, ś… lie
	 * above U+00FF, and a lone ó/Ó read back as a byte is not valid UTF-8 —
	 * so a healthy file is returned untouched.
	 *
	 * @param string $raw UTF-8 text.
	 * @return string
	 */
	public static function repair_double_encoding( $raw ) {
		if ( ! function_exists( 'mb_convert_encoding' ) || ! preg_match( '/[\x{80}-\x{FF}]/u', $raw ) || preg_match( '/[^\x{00}-\x{FF}]/u', $raw ) ) {
			return $raw;
		}
		$bytes = mb_convert_encoding( $raw, 'ISO-8859-1', 'UTF-8' );
		return preg_match( '//u', $bytes ) ? $bytes : $raw;
	}

	/**
	 * A payer name without the address some banks append to it
	 * ("MARIUSZ MIRECKI UL.MADALIŃSKIEGO 57 …" → "MARIUSZ MIRECKI").
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function clean_name( $name ) {
		$name = trim( (string) preg_split( '/\s{2,}/', trim( (string) $name ) )[0] );
		return trim( preg_split( '/\s+(?:UL|AL|OS|PL)(?:\.\s*|\s+)(?=\S)|\s+\d{2}-\d{3}(?:\s|$)/iu', $name )[0] );
	}

	/**
	 * Read CSV rows, quoted fields (and line breaks inside them) included.
	 *
	 * @param string $raw       Contents.
	 * @param string $delimiter Delimiter.
	 * @return array[]
	 */
	protected static function csv_rows( $raw, $delimiter ) {
		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $handle, $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $handle );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter, '"', '' ) ) ) {
			if ( array( null ) === $row ) {
				continue;
			}
			$rows[] = $row;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $rows;
	}

	/**
	 * Column map when this row is a header row (has a date and an amount
	 * column, plus something describing the payment), else null.
	 *
	 * @param array $row Cells.
	 * @return array|null field => column index.
	 */
	protected static function header_map( array $row ) {
		$keys = array_map( array( __CLASS__, 'header_key' ), $row );
		$map = array();
		foreach ( self::header_aliases() as $field => $aliases ) {
			foreach ( $aliases as $alias ) {
				$index = array_search( $alias, $keys, true );
				if ( false !== $index ) {
					$map[ $field ] = $index;
					break;
				}
			}
		}
		if ( ! isset( $map['date'], $map['amount'] ) ) {
			return null;
		}
		if ( ! isset( $map['description'] ) && ! isset( $map['title'] ) && ! isset( $map['counterparty'] ) ) {
			return null;
		}
		return $map;
	}

	/**
	 * One data row → line, 'skip' for a non-completed transaction, or null
	 * for a row that is not a transaction at all (blank, totals, footer).
	 *
	 * @param array $row Cells.
	 * @param array $map Column map.
	 * @return array|string|null
	 */
	protected static function row_to_line( array $row, array $map ) {
		$cell = function ( $field ) use ( $row, $map ) {
			return isset( $map[ $field ], $row[ $map[ $field ] ] ) ? trim( (string) $row[ $map[ $field ] ] ) : '';
		};

		$date = self::normalize_date( $cell( 'date' ) );
		$amount_raw = $cell( 'amount' );
		$amount = self::to_cents( $amount_raw );
		if ( '' === $date || null === $amount ) {
			return null;
		}

		$state = strtoupper( $cell( 'state' ) );
		if ( '' !== $state && preg_match( '/PENDING|REVERT|DECLIN|FAIL|CANCEL|ODRZUC|ANULOW/', $state ) ) {
			return 'skip';
		}

		$currency = strtoupper( $cell( 'currency' ) );
		if ( '' === $currency && preg_match( '/\b([A-Z]{3})\b/', strtoupper( $amount_raw ), $m ) ) {
			$currency = $m[1];
		}
		if ( '' === $currency ) {
			$currency = 'PLN';
		}

		$description = preg_replace( '/[ \t]+$/m', '', $cell( 'description' ) );
		$title = $cell( 'title' );
		$counterparty = $cell( 'counterparty' );
		$account = preg_replace( '/\D/', '', $cell( 'account' ) );

		// Revolut: "Payment from Jan Kowalski" / "Transfer from …".
		if ( '' === $counterparty && preg_match( '/^(?:payment|transfer|money added)\s+from\s+(.+)$/i', $description, $m ) ) {
			$counterparty = trim( $m[1] );
		}
		// A name column padded or followed by its address.
		$counterparty = self::clean_name( $counterparty );

		// mBank business exports pack everything into one description:
		// "NAME ADDRESS, TITLE  NAME  ADDRESS  PRZELEW … PRZYCHODZĄCY  ACCOUNT".
		if ( '' !== $description ) {
			$parts = self::split_description( $description );
			if ( '' === $counterparty ) {
				$counterparty = $parts['counterparty'];
			}
			if ( '' === $title ) {
				$title = $parts['title'];
			}
			if ( '' === $account ) {
				$account = $parts['account'];
			}
		}

		return array(
			'date'         => $date,
			'amount'       => $amount,
			'currency'     => $currency,
			'counterparty' => $counterparty,
			'title'        => $title,
			'account'      => $account,
			'description'  => '' !== $description ? $description : trim( $counterparty . ' ' . $title ),
		);
	}

	/**
	 * `Y-m-d` from `2026-11-28`, `2026-11-28 10:22:11`, `28.11.2026`,
	 * `28-11-2026` or `28/11/2026`; '' when not a date.
	 *
	 * @param string $value Raw.
	 * @return string
	 */
	protected static function normalize_date( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $value, $m ) ) {
			$date = "{$m[1]}-{$m[2]}-{$m[3]}";
		} elseif ( preg_match( '/^(\d{1,2})[.\-\/](\d{1,2})[.\-\/](\d{4})/', $value, $m ) ) {
			$date = sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
		} else {
			return '';
		}
		return mmr_valid_date( $date ) ? $date : '';
	}

	/**
	 * Pull counterparty, title and sender account out of an mBank
	 * description. mBank pads its name/address fields with runs of spaces,
	 * which is what the split relies on.
	 *
	 * @param string $description Description.
	 * @return array counterparty, title, account.
	 */
	public static function split_description( $description ) {
		$account = '';
		if ( preg_match_all( '/(?<!\d)(\d{26})(?!\d)/', $description, $m ) ) {
			$account = end( $m[1] );
		}
		$segments = preg_split( '/\s{2,}/', trim( $description ), -1, PREG_SPLIT_NO_EMPTY );
		$first = isset( $segments[0] ) ? $segments[0] : '';
		$comma = strpos( $first, ',' );
		$name = false === $comma ? $first : substr( $first, 0, $comma );
		$title = false === $comma ? '' : trim( substr( $first, $comma + 1 ) );

		// "NAME UL. STREET 1, title" → prefer the clean name field that
		// follows, when there is one without digits.
		if ( preg_match( '/\d/', $name ) ) {
			$next = isset( $segments[1] ) ? $segments[1] : '';
			if ( '' !== $next && ! preg_match( '/\d/', $next ) && ! preg_match( '/PRZELEW/i', $next ) ) {
				$name = $next;
			} else {
				$name = self::clean_name( $name );
			}
		}
		return array(
			'counterparty' => trim( $name ),
			'title'        => $title,
			'account'      => $account,
		);
	}

	/* ---------------------------------------------------------------------
	 * Matching — pure: works on plain arrays so it can be tested without a
	 * database. load_events() builds the arrays from the register.
	 * ------------------------------------------------------------------ */

	/**
	 * True when an event can still receive money.
	 *
	 * @param array $event Event array.
	 * @return bool
	 */
	public static function is_open( array $event ) {
		return ! $event['paid'] && ! $event['is_draft']
			&& in_array( $event['type'], array( 'invoice', 'revolut', 'cash' ), true )
			&& $event['remaining'] > 0;
	}

	/**
	 * Match every line of a statement.
	 *
	 * Each returned row is the line plus:
	 *   status  match (green, ticked) | suggest (amber) | check (red) |
	 *           ignored (own account / not PLN-free) | done (imported before)
	 *   mode    paid | partial
	 *   events  proposed event IDs
	 *   reason  why, in one sentence
	 *   apply   whether the row starts ticked
	 *
	 * @param array $lines    Parsed lines.
	 * @param array $events   id => event array (see load_events()).
	 * @param array $known    line key => outcome, for lines already imported.
	 * @param array $ignored  Account numbers to ignore.
	 * @param array $ignored_names Payer names (folded) to ignore.
	 * @return array[] Rows, in the order of $lines.
	 */
	public static function evaluate( array $lines, array $events, array $known, array $ignored, array $ignored_names = array() ) {
		$ignored = array_flip( $ignored );
		$ignored_names = array_flip( $ignored_names );

		// Reference index: every event, whatever its state, so a payment
		// quoting a paid invoice or a rozliczenie can be explained.
		$by_ref = array();
		foreach ( $events as $id => $event ) {
			foreach ( $event['refs'] as $ref ) {
				$by_ref[ $ref ][] = $id;
			}
		}

		$rows = array();
		foreach ( $lines as $i => $line ) {
			$row = $line + array(
				'status' => '',
				'mode'   => 'paid',
				'events' => array(),
				'reason' => '',
				'apply'  => false,
				'pre_note' => '',
				'refs'   => self::refs( $line['title'] . ' ' . $line['description'] ),
			);
			if ( isset( $known[ $line['key'] ] ) ) {
				$row['status'] = 'done';
				$row['reason'] = 'ignored' === $known[ $line['key'] ]
					? __( 'Marked as not a client payment in an earlier import.', 'mm-register' )
					: __( 'Already imported from an earlier statement.', 'mm-register' );
			} elseif ( '' !== $line['account'] && isset( $ignored[ $line['account'] ] ) ) {
				$row['status'] = 'ignored';
				$row['reason'] = __( 'From one of your own accounts.', 'mm-register' );
			} elseif ( '' !== $line['counterparty'] && isset( $ignored_names[ self::fold( $line['counterparty'] ) ] ) ) {
				$row['status'] = 'ignored';
				$row['reason'] = __( 'From a payer you always ignore.', 'mm-register' );
			} elseif ( 'PLN' !== $line['currency'] ) {
				$row['status'] = 'check';
				/* translators: %s: currency code. */
				$row['reason'] = sprintf( __( 'Paid in %s — compare the amount by hand.', 'mm-register' ), $line['currency'] );
			}
			$rows[ $i ] = $row;
		}

		$claimed = array();

		// Pass 1: lines that quote document numbers. Exact sums first, so a
		// clean match always claims its events before a fuzzier line can.
		foreach ( $rows as $i => $row ) {
			if ( '' !== $row['status'] || empty( $row['refs'] ) ) {
				continue;
			}
			$rows[ $i ] = self::match_by_refs( $row, $events, $by_ref, $claimed );
		}

		// Pass 2: everything else, by payer name and amount.
		foreach ( $rows as $i => $row ) {
			if ( '' !== $row['status'] ) {
				continue;
			}
			$rows[ $i ] = self::match_by_name( $row, $events, $claimed );
		}

		return $rows;
	}

	/**
	 * Mark events as taken by a row.
	 *
	 * @param array $row     Row.
	 * @param array $claimed Claimed IDs (by reference).
	 */
	protected static function claim( array $row, array &$claimed ) {
		foreach ( $row['events'] as $id ) {
			$claimed[ $id ] = true;
		}
	}

	/**
	 * Short label of one event for a reason sentence.
	 *
	 * @param array $event Event.
	 * @return string
	 */
	protected static function event_ref_label( array $event ) {
		return '' !== $event['doc_number'] ? $event['doc_number'] : $event['payer_label'];
	}

	/**
	 * Pass 1 for a line that quotes document numbers.
	 *
	 * @param array $row     Row.
	 * @param array $events  Events.
	 * @param array $by_ref  ref => IDs.
	 * @param array $claimed Claimed IDs.
	 * @return array Row (status may stay '' to fall through to pass 2).
	 */
	protected static function match_by_refs( array $row, array $events, array $by_ref, array &$claimed ) {
		$amount = $row['amount'];
		$referenced = array();
		foreach ( $row['refs'] as $ref ) {
			if ( isset( $by_ref[ $ref ] ) ) {
				foreach ( $by_ref[ $ref ] as $id ) {
					$referenced[ $id ] = true;
				}
			}
		}
		if ( empty( $referenced ) ) {
			return $row; // Quotes numbers that are not in Events: try the name.
		}

		$open = array();
		$blocked = array();
		foreach ( array_keys( $referenced ) as $id ) {
			$event = $events[ $id ];
			if ( self::is_open( $event ) && ! isset( $claimed[ $id ] ) ) {
				$open[ $id ] = $event['remaining'];
			} else {
				$blocked[ $id ] = self::blocked_reason( $event, isset( $claimed[ $id ] ) );
			}
		}
		$open_total = array_sum( $open );
		$blocked_note = $blocked ? ' ' . implode( ' ', $blocked ) : '';

		if ( $open && $open_total === $amount ) {
			$row['events'] = array_keys( $open );
			$row['status'] = $blocked ? 'suggest' : 'match';
			$row['apply'] = ! $blocked;
			$row['reason'] = count( $open ) > 1
				/* translators: %d: number of invoices. */
				? sprintf( __( 'The title lists %d invoices and they add up to the amount.', 'mm-register' ), count( $open ) )
				: __( 'Invoice number in the title, amount agrees.', 'mm-register' );
			$row['reason'] .= self::rest_note( $row['events'], $events ) . $blocked_note;
			self::claim( $row, $claimed );
			return $row;
		}

		if ( 1 === count( $open ) && $amount < $open_total ) {
			$id = key( $open );
			$row['events'] = array( $id );
			$row['mode'] = 'partial';
			$row['status'] = 'suggest';
			$row['reason'] = sprintf(
				/* translators: 1: amount paid, 2: amount still due, 3: document. */
				__( 'Partial payment: %1$s of %2$s for %3$s. A note will be added; the event stays unpaid.', 'mm-register' ),
				self::money( $amount ),
				self::money( $open_total ),
				self::event_ref_label( $events[ $id ] )
			) . $blocked_note;
			self::claim( $row, $claimed );
			return $row;
		}

		if ( count( $open ) > 1 ) {
			$subset = self::find_subset( $open, $amount );
			if ( null !== $subset ) {
				$row['events'] = $subset;
				$row['status'] = 'suggest';
				$row['reason'] = sprintf(
					/* translators: 1: invoices listed, 2: invoices that add up. */
					__( 'The title lists %1$d invoices; only %2$d of them add up to the amount.', 'mm-register' ),
					count( $open ),
					count( $subset )
				) . $blocked_note;
				self::claim( $row, $claimed );
				return $row;
			}
		}

		if ( ! $open ) {
			// Every quoted document is closed (paid, rozliczenie, draft):
			// look for the payer's open events instead, and say why.
			$row['pre_note'] = trim( $blocked_note );
			return $row;
		}

		$row['status'] = 'check';
		$row['events'] = array_keys( $open );
		if ( $open ) {
			$row['reason'] = sprintf(
				/* translators: 1: amount paid, 2: total of the invoices quoted. */
				__( 'The invoices quoted come to %2$s, but %1$s arrived. Pick what this pays.', 'mm-register' ),
				self::money( $amount ),
				self::money( $open_total )
			) . $blocked_note;
		}
		return $row;
	}

	/**
	 * Why a quoted event cannot take this payment.
	 *
	 * @param array $event   Event.
	 * @param bool  $claimed Already matched to another line.
	 * @return string
	 */
	protected static function blocked_reason( array $event, $claimed ) {
		$label = self::event_ref_label( $event );
		if ( 'rozliczenie' === $event['type'] ) {
			/* translators: %s: document. */
			return sprintf( __( '%s is a rozliczenie, which is never marked paid — if this is a prepayment, record it on the class.', 'mm-register' ), $label );
		}
		if ( $event['paid'] ) {
			/* translators: 1: document, 2: paid date. */
			return sprintf( __( '%1$s is already marked paid (%2$s) — paid twice?', 'mm-register' ), $label, mmr_date_label( $event['paid_date'] ) );
		}
		if ( $event['is_draft'] ) {
			/* translators: %s: document. */
			return sprintf( __( '%s is still a draft — issue it first.', 'mm-register' ), $label );
		}
		if ( $claimed ) {
			/* translators: %s: document. */
			return sprintf( __( '%s is already matched to another payment in this statement.', 'mm-register' ), $label );
		}
		/* translators: %s: document. */
		return sprintf( __( '%s cannot be paid.', 'mm-register' ), $label );
	}

	/**
	 * " (the rest of a partial payment)" when an event already had part paid.
	 *
	 * @param int[] $ids    Event IDs.
	 * @param array $events Events.
	 * @return string
	 */
	protected static function rest_note( array $ids, array $events ) {
		foreach ( $ids as $id ) {
			if ( $events[ $id ]['remaining'] < $events[ $id ]['amount'] ) {
				return ' ' . __( 'This completes an earlier partial payment.', 'mm-register' );
			}
		}
		return '';
	}

	/**
	 * Pass 2: match by payer name, then by amount alone.
	 *
	 * @param array $row     Row.
	 * @param array $events  Events.
	 * @param array $claimed Claimed IDs.
	 * @return array Row.
	 */
	protected static function match_by_name( array $row, array $events, array &$claimed ) {
		$amount = $row['amount'];
		$words = array_flip( self::tokens( $row['counterparty'] . ' ' . $row['title'] . ' ' . $row['description'] ) );

		$candidates = array();
		foreach ( $events as $id => $event ) {
			if ( ! self::is_open( $event ) || isset( $claimed[ $id ] ) ) {
				continue;
			}
			$score = 0;
			foreach ( $event['tokens'] as $token ) {
				if ( isset( $words[ $token ] ) ) {
					$score++;
				}
			}
			if ( $score > 0 ) {
				$candidates[ $id ] = $score;
			}
		}
		// Best name match first, then the oldest debt.
		uksort( $candidates, function ( $a, $b ) use ( $candidates, $events ) {
			if ( $candidates[ $a ] !== $candidates[ $b ] ) {
				return $candidates[ $b ] - $candidates[ $a ];
			}
			return strcmp( $events[ $a ]['issue_date'], $events[ $b ]['issue_date'] ) ?: $a - $b;
		} );

		$unknown_refs = ( $row['refs'] && '' === $row['pre_note'] ) ? ' ' . sprintf(
			/* translators: %s: document numbers quoted in the transfer title. */
			__( 'The title quotes %s, which is not in Events.', 'mm-register' ),
			implode( ', ', array_map( function ( $ref ) {
				return 0 === strpos( $ref, 'KSEF:' ) ? substr( $ref, 5 ) : $ref;
			}, $row['refs'] ) )
		) : '';
		if ( '' !== $row['pre_note'] ) {
			$unknown_refs = ' ' . $row['pre_note'];
		}

		// Name and amount agree.
		$exact = array();
		foreach ( $candidates as $id => $score ) {
			if ( $events[ $id ]['remaining'] === $amount ) {
				$exact[] = $id;
			}
		}
		if ( $exact ) {
			$row['events'] = array( $exact[0] );
			$row['status'] = 'suggest';
			$row['reason'] = 1 === count( $exact )
				? __( 'No invoice number, but the name and amount match.', 'mm-register' )
				/* translators: %d: number of events. */
				: sprintf( __( 'Name and amount match %d unpaid events — the oldest is proposed.', 'mm-register' ), count( $exact ) );
			$row['reason'] .= self::rest_note( $row['events'], $events ) . $unknown_refs;
			self::claim( $row, $claimed );
			return $row;
		}

		// A bulk payment without invoice numbers: several of this payer's
		// events that add up exactly.
		if ( count( $candidates ) > 1 ) {
			$amounts = array();
			foreach ( array_keys( $candidates ) as $id ) {
				$amounts[ $id ] = $events[ $id ]['remaining'];
			}
			$subset = self::find_subset( $amounts, $amount );
			if ( null !== $subset ) {
				$row['events'] = $subset;
				$row['status'] = 'suggest';
				$row['reason'] = sprintf(
					/* translators: %d: number of events. */
					__( 'No invoice numbers; %d unpaid events for this payer add up to the amount.', 'mm-register' ),
					count( $subset )
				) . $unknown_refs;
				self::claim( $row, $claimed );
				return $row;
			}
		}

		$row['status'] = 'check';

		// The name matches but less arrived: probably a partial payment.
		if ( $candidates ) {
			$top = key( $candidates );
			if ( $events[ $top ]['remaining'] > $amount ) {
				$row['events'] = array( $top );
				$row['mode'] = 'partial';
				$row['reason'] = sprintf(
					/* translators: 1: document, 2: its amount still due. */
					__( 'The name matches %1$s (%2$s still due), but less arrived — a partial payment?', 'mm-register' ),
					self::event_ref_label( $events[ $top ] ),
					self::money( $events[ $top ]['remaining'] )
				) . $unknown_refs;
				return $row;
			}
		}

		// Only the amount matches.
		$same_amount = array();
		foreach ( $events as $id => $event ) {
			if ( self::is_open( $event ) && ! isset( $claimed[ $id ] ) && $event['remaining'] === $amount ) {
				$same_amount[] = $id;
			}
		}
		if ( 1 === count( $same_amount ) ) {
			$row['events'] = $same_amount;
			$row['reason'] = __( 'Only the amount matches — the name does not. Check before applying.', 'mm-register' ) . $unknown_refs;
		} elseif ( $same_amount ) {
			/* translators: %d: number of events. */
			$row['reason'] = sprintf( __( '%d unpaid events have this amount — pick the right one.', 'mm-register' ), count( $same_amount ) ) . $unknown_refs;
		} else {
			$row['reason'] = __( 'No unpaid event matches this payment.', 'mm-register' ) . $unknown_refs;
		}
		return $row;
	}

	/* ---------------------------------------------------------------------
	 * Database side
	 * ------------------------------------------------------------------ */

	/**
	 * Events as the matcher needs them: every event that can still be paid,
	 * plus every event with a document number (so a payment quoting a paid
	 * invoice or a rozliczenie can be explained). `remaining` is the amount
	 * minus partial payments already recorded through this tool.
	 *
	 * @return array id => event array.
	 */
	public static function load_events() {
		global $wpdb;
		$table = MMR_DB::table( 'events' );
		$rows = $wpdb->get_results(
			"SELECT id, type, doc_number, notes, payer_label, who_text, issue_date, amount, paid, paid_date, is_draft
			 FROM {$table}
			 WHERE ( paid = 0 AND is_draft = 0 AND type IN ('invoice','revolut','cash') )
			    OR ( doc_number IS NOT NULL AND doc_number <> '' )
			 ORDER BY issue_date ASC, id ASC"
		); // phpcs:ignore WordPress.DB.PreparedSQL

		$partials = self::partial_totals();
		$events = array();
		foreach ( $rows as $row ) {
			$id = (int) $row->id;
			$amount = (int) self::to_cents( $row->amount );
			$events[ $id ] = array(
				'id'          => $id,
				'type'        => (string) $row->type,
				'doc_number'  => (string) $row->doc_number,
				'payer_label' => (string) $row->payer_label,
				'issue_date'  => (string) $row->issue_date,
				'amount'      => $amount,
				'remaining'   => $amount - ( isset( $partials[ $id ] ) ? $partials[ $id ] : 0 ),
				'paid'        => (bool) $row->paid,
				'paid_date'   => (string) $row->paid_date,
				'is_draft'    => (bool) $row->is_draft,
				'refs'        => self::refs( $row->doc_number . ' ' . $row->notes ),
				'tokens'      => self::tokens( $row->payer_label . ' ' . $row->who_text ),
			);
		}

		// Names behind each open event's classes: the class, its company and
		// its members, so "Dorota Wiśniewska-Juszczak" finds "Franek
		// Juszczak, E4P2" and "PwC Advisory" finds the PwC class.
		$open_ids = array();
		foreach ( $events as $id => $event ) {
			if ( self::is_open( $event ) ) {
				$open_ids[] = $id;
			}
		}
		if ( $open_ids ) {
			$ec = MMR_DB::table( 'event_classes' );
			$c = MMR_DB::table( 'classes' );
			$co = MMR_DB::table( 'companies' );
			$m = MMR_DB::table( 'class_members' );
			$s = MMR_DB::table( 'students' );
			$placeholders = implode( ',', array_fill( 0, count( $open_ids ), '%d' ) );
			$names = $wpdb->get_results( $wpdb->prepare(
				"SELECT ec.event_id, c.name AS class_name, co.name AS company, st.name AS student
				 FROM {$ec} ec
				 JOIN {$c} c ON c.id = ec.class_id
				 LEFT JOIN {$co} co ON co.id = c.company_id
				 LEFT JOIN {$m} cm ON cm.class_id = c.id
				 LEFT JOIN {$s} st ON st.id = cm.student_id
				 WHERE ec.event_id IN ({$placeholders})",
				$open_ids
			) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $names as $name ) {
				$id = (int) $name->event_id;
				$events[ $id ]['tokens'] = array_values( array_unique( array_merge(
					$events[ $id ]['tokens'],
					self::tokens( $name->class_name . ' ' . $name->company . ' ' . $name->student )
				) ) );
			}
		}
		return $events;
	}

	/**
	 * event ID => cents already received as partial payments.
	 *
	 * @return array
	 */
	public static function partial_totals() {
		global $wpdb;
		$table = MMR_DB::table( 'bank_lines' );
		$rows = $wpdb->get_results( "SELECT event_ids, amount FROM {$table} WHERE outcome = 'partial'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row->event_ids;
			$out[ $id ] = ( isset( $out[ $id ] ) ? $out[ $id ] : 0 ) + (int) self::to_cents( $row->amount );
		}
		return $out;
	}

	/**
	 * line key => outcome, for the given keys that were imported before.
	 *
	 * @param string[] $keys Line keys.
	 * @return array
	 */
	public static function known_keys( array $keys ) {
		global $wpdb;
		if ( empty( $keys ) ) {
			return array();
		}
		$table = MMR_DB::table( 'bank_lines' );
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT line_key, outcome FROM {$table} WHERE line_key IN ({$placeholders})", $keys ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row->line_key ] = $row->outcome;
		}
		return $out;
	}

	/**
	 * Accounts always ignored (digits only).
	 *
	 * @return string[]
	 */
	public static function ignored_accounts() {
		$stored = get_option( self::IGNORE_OPTION, array() );
		return array_values( array_filter( array_map( function ( $account ) {
			return preg_replace( '/\D/', '', (string) $account );
		}, (array) $stored ) ) );
	}

	/**
	 * Add an account to the always-ignore list.
	 *
	 * @param string $account Account number.
	 */
	public static function ignore_account( $account ) {
		$account = preg_replace( '/\D/', '', (string) $account );
		if ( strlen( $account ) < 10 ) {
			return;
		}
		$list = self::ignored_accounts();
		if ( ! in_array( $account, $list, true ) ) {
			$list[] = $account;
			update_option( self::IGNORE_OPTION, $list, false );
		}
	}

	/**
	 * Payer names always ignored (folded).
	 *
	 * @return string[]
	 */
	public static function ignored_names() {
		return array_values( array_filter( array_map( 'strval', (array) get_option( self::IGNORE_NAMES_OPTION, array() ) ) ) );
	}

	/**
	 * Add a payer name to the always-ignore list.
	 *
	 * @param string $name Payer name as the bank shows it.
	 */
	public static function ignore_name( $name ) {
		$name = self::fold( trim( (string) $name ) );
		if ( strlen( $name ) < 3 ) {
			return;
		}
		$list = self::ignored_names();
		if ( ! in_array( $name, $list, true ) ) {
			$list[] = $name;
			update_option( self::IGNORE_NAMES_OPTION, $list, false );
		}
	}

	/**
	 * Remove a payer name from the always-ignore list.
	 *
	 * @param string $name Folded name.
	 */
	public static function unignore_name( $name ) {
		$list = array_values( array_diff( self::ignored_names(), array( (string) $name ) ) );
		update_option( self::IGNORE_NAMES_OPTION, $list, false );
	}

	/**
	 * Remove an account from the always-ignore list.
	 *
	 * @param string $account Account number.
	 */
	public static function unignore_account( $account ) {
		$account = preg_replace( '/\D/', '', (string) $account );
		$list = array_values( array_diff( self::ignored_accounts(), array( $account ) ) );
		update_option( self::IGNORE_OPTION, $list, false );
	}

	/**
	 * Run the matching for a stored preview against the live register.
	 *
	 * @param array $preview Stored parse result.
	 * @return array rows, events.
	 */
	public static function review( array $preview ) {
		$events = self::load_events();
		$keys = wp_list_pluck( $preview['lines'], 'key' );
		$ignored = array_merge( self::ignored_accounts(), (array) $preview['own_accounts'] );
		return array(
			'rows'   => self::evaluate( $preview['lines'], $events, self::known_keys( $keys ), $ignored, self::ignored_names() ),
			'events' => $events,
		);
	}

	/**
	 * Apply the ticked rows. Every amount is re-read from the register: the
	 * form only says which line goes with which events.
	 *
	 * @param array $preview     Stored parse result.
	 * @param array $choices     index => apply, events[], pick, ignore, ignore_account, ignore_name.
	 * @param bool  $send_thanks Send a thank-you e-mail for each payment marked paid (2.12).
	 * @return array paid (events), partial, ignored, errors[], done[] (messages), thanked, mail_failed[].
	 */
	public static function apply( array $preview, array $choices, $send_thanks = false ) {
		$review = self::review( $preview );
		$rows = $review['rows'];
		$report = array(
			'paid'    => 0,
			'partial' => 0,
			'ignored' => 0,
			'errors'  => array(),
			'done'    => array(),
			'thanked' => 0,
			'mail_failed' => array(),
		);

		foreach ( $choices as $index => $choice ) {
			$index = (int) $index;
			if ( ! isset( $rows[ $index ] ) || 'done' === $rows[ $index ]['status'] ) {
				continue;
			}
			$row = $rows[ $index ];
			$who = '' !== $row['counterparty'] ? $row['counterparty'] : $row['title'];
			$line_label = mmr_date_label( $row['date'] ) . ' · ' . $who . ' · ' . self::money( $row['amount'] );

			if ( ! empty( $choice['ignore_account'] ) && '' !== $row['account'] ) {
				self::ignore_account( $row['account'] );
				$report['ignored']++;
				continue;
			}
			if ( ! empty( $choice['ignore_name'] ) && '' !== $row['counterparty'] ) {
				self::ignore_name( $row['counterparty'] );
				$report['ignored']++;
				continue;
			}
			if ( ! empty( $choice['ignore'] ) ) {
				self::record( $row, 'ignored', array() );
				$report['ignored']++;
				continue;
			}
			if ( empty( $choice['apply'] ) ) {
				continue;
			}

			// Any event may be chosen; apply_line() re-checks that each one is
			// open and that the amounts agree before anything is written.
			$ids = array();
			foreach ( (array) ( isset( $choice['events'] ) ? $choice['events'] : array() ) as $id ) {
				if ( (int) $id > 0 ) {
					$ids[ (int) $id ] = true;
				}
			}
			if ( ! empty( $choice['pick'] ) ) {
				$ids[ (int) $choice['pick'] ] = true;
			}
			$ids = array_keys( $ids );
			if ( empty( $ids ) ) {
				/* translators: %s: bank line. */
				$report['errors'][] = sprintf( __( '%s: no event selected — nothing changed.', 'mm-register' ), $line_label );
				continue;
			}

			$result = self::apply_line( $row, $ids, $review['events'] );
			if ( is_wp_error( $result ) ) {
				$report['errors'][] = $line_label . ': ' . $result->get_error_message();
				continue;
			}
			// Later rows must see this one's effect (claimed events, partials).
			$review = self::review( $preview );
			$rows = $review['rows'];
			if ( 'partial' === $result['outcome'] ) {
				$report['partial']++;
			} else {
				$report['paid'] += count( $ids );
				// Thank-you after the payment is safely recorded; a mail
				// problem never undoes or blocks the bookkeeping.
				if ( $send_thanks ) {
					$mail = MMR_Mail::send_for_events( 'thanks', $ids, $row['date'] );
					$report['thanked'] += $mail['sent'];
					$report['mail_failed'] = array_merge( $report['mail_failed'], $mail['failed'] );
					if ( $mail['sent'] ) {
						$result['message'] .= ' · ' . __( 'thank-you sent', 'mm-register' );
					}
				}
			}
			$report['done'][] = $line_label . ' → ' . $result['message'];
		}
		return $report;
	}

	/**
	 * Mark one bank line's events paid, or note a partial payment.
	 *
	 * @param array $row    Reviewed row.
	 * @param int[] $ids    Chosen event IDs.
	 * @param array $events Loaded events.
	 * @return array|WP_Error outcome, message.
	 */
	protected static function apply_line( array $row, array $ids, array $events ) {
		$total = 0;
		$labels = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $events[ $id ] ) || ! self::is_open( $events[ $id ] ) ) {
				$event = MMR_Data::event( $id );
				return new WP_Error( 'mmr_bank_closed', sprintf(
					/* translators: %s: document or payer. */
					__( '%s is not an unpaid, issued event any more — nothing changed.', 'mm-register' ),
					$event ? ( '' !== (string) $event->doc_number ? $event->doc_number : $event->payer_label ) : '#' . $id
				) );
			}
			$total += $events[ $id ]['remaining'];
			$labels[ $id ] = self::event_ref_label( $events[ $id ] );
		}

		$amount = $row['amount'];
		$date_label = mmr_date_label( $row['date'] );

		if ( $amount === $total ) {
			foreach ( $ids as $id ) {
				$note = '';
				$others = array_diff_key( $labels, array( $id => true ) );
				if ( $others ) {
					$note = sprintf(
						/* translators: 1: date, 2: amount, 3: other documents. */
						__( 'Bank %1$s: paid in one transfer of %2$s together with %3$s.', 'mm-register' ),
						$date_label,
						self::money( $amount ),
						implode( ', ', $others )
					);
				} elseif ( $events[ $id ]['remaining'] < $events[ $id ]['amount'] ) {
					$note = sprintf(
						/* translators: 1: date, 2: amount. */
						__( 'Bank %1$s: remaining %2$s received — paid in full.', 'mm-register' ),
						$date_label,
						self::money( $events[ $id ]['remaining'] )
					);
				}
				self::save_paid( $id, $row['date'], $note );
			}
			self::record( $row, 'paid', $ids );
			return array(
				'outcome' => 'paid',
				/* translators: %s: documents. */
				'message' => sprintf( __( 'paid: %s', 'mm-register' ), implode( ', ', $labels ) ),
			);
		}

		if ( 1 === count( $ids ) && $amount < $total ) {
			$id = $ids[0];
			$note = sprintf(
				/* translators: 1: date, 2: amount received, 3: amount still due. */
				__( 'Bank %1$s: partial payment %2$s received, %3$s still due.', 'mm-register' ),
				$date_label,
				self::money( $amount ),
				self::money( $total - $amount )
			);
			self::append_note( $id, $note );
			self::record( $row, 'partial', $ids );
			return array(
				'outcome' => 'partial',
				/* translators: 1: document, 2: amount still due. */
				'message' => sprintf( __( 'partial payment noted on %1$s (%2$s still due)', 'mm-register' ), $labels[ $id ], self::money( $total - $amount ) ),
			);
		}

		return new WP_Error( 'mmr_bank_sum', sprintf(
			/* translators: 1: amount received, 2: total of the selected events. */
			__( '%1$s arrived but the selected events come to %2$s — nothing changed.', 'mm-register' ),
			self::money( $amount ),
			self::money( $total )
		) );
	}

	/**
	 * Mark an event paid on the bank date, appending a note when given.
	 * Goes through save_event() so every Events rule still applies.
	 *
	 * @param int    $id   Event ID.
	 * @param string $date Bank date.
	 * @param string $note Note to append.
	 */
	protected static function save_paid( $id, $date, $note ) {
		$event = MMR_Data::event( $id );
		if ( ! $event ) {
			return;
		}
		$data = (array) $event;
		$data['paid'] = 1;
		$data['paid_date'] = $date;
		if ( '' !== $note ) {
			$data['notes'] = self::with_note( (string) $event->notes, $note );
		}
		MMR_Data::save_event( $data, (int) $event->id );
	}

	/**
	 * Append a note to an event without touching anything else.
	 *
	 * @param int    $id   Event ID.
	 * @param string $note Note.
	 */
	protected static function append_note( $id, $note ) {
		$event = MMR_Data::event( $id );
		if ( ! $event ) {
			return;
		}
		$data = (array) $event;
		$data['notes'] = self::with_note( (string) $event->notes, $note );
		MMR_Data::save_event( $data, (int) $event->id );
	}

	/**
	 * Existing notes plus a new line.
	 *
	 * @param string $notes Existing.
	 * @param string $note  New.
	 * @return string
	 */
	protected static function with_note( $notes, $note ) {
		$notes = trim( $notes );
		return '' === $notes ? $note : $notes . "\n" . $note;
	}

	/**
	 * Remember a processed bank line, so a later statement covering the same
	 * days skips it. No account numbers are stored here.
	 *
	 * @param array  $row     Row.
	 * @param string $outcome paid | partial | ignored.
	 * @param int[]  $ids     Event IDs.
	 */
	protected static function record( array $row, $outcome, array $ids ) {
		global $wpdb;
		$title = '' !== $row['title'] ? $row['title'] : $row['description'];
		$wpdb->insert(
			MMR_DB::table( 'bank_lines' ),
			array(
				'line_key'     => $row['key'],
				'op_date'      => $row['date'],
				'amount'       => self::cents_to_decimal( $row['amount'] ),
				'counterparty' => self::clip( $row['counterparty'], 190 ),
				'title'        => self::clip( preg_replace( '/\s+/', ' ', $title ), 255 ),
				'outcome'      => $outcome,
				'event_ids'    => implode( ',', array_map( 'intval', $ids ) ),
				'created_at'   => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Multibyte-safe truncation.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	protected static function clip( $text, $max ) {
		$text = trim( (string) $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}
}
