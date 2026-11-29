<?php
/**
 * Data access layer: queries and business calculations.
 *
 * @package MM_Register
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static query & calculation helpers. All SQL uses $wpdb->prepare.
 */
class MMR_Data {

	/* ---------------------------------------------------------------------
	 * Students
	 * ------------------------------------------------------------------ */

	/**
	 * Fetch students.
	 *
	 * @param array $args status => active|archived|all, search => string
	 *                    (name/email/email_2/phone), orderby => name|level.
	 * @return array
	 */
	public static function students( $args = array() ) {
		global $wpdb;
		$table = MMR_DB::table( 'students' );
		$status = isset( $args['status'] ) ? $args['status'] : 'all';

		$where = '1=1';
		$params = array();
		if ( 'all' !== $status ) {
			$where .= ' AND status = %s';
			$params[] = $status;
		}
		if ( ! empty( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where .= ' AND (name LIKE %s OR email LIKE %s OR email_2 LIKE %s OR phone LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$orderby = ( isset( $args['orderby'] ) && 'level' === $args['orderby'] )
			? 'level ASC, name ASC'
			: 'name ASC';
		$sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY {$orderby}";
		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Single student.
	 *
	 * @param int $id Student ID.
	 * @return object|null
	 */
	public static function student( $id ) {
		global $wpdb;
		$table = MMR_DB::table( 'students' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Insert or update a student.
	 *
	 * @param array $data Sanitised fields.
	 * @param int   $id   Existing ID or 0.
	 * @return int Student ID.
	 */
	public static function save_student( $data, $id = 0 ) {
		global $wpdb;
		$table = MMR_DB::table( 'students' );
		$now = current_time( 'mysql' );

		$row = array(
			'name'            => $data['name'],
			'email'           => $data['email'],
			'email_2'         => isset( $data['email_2'] ) ? $data['email_2'] : '',
			'phone'           => isset( $data['phone'] ) ? $data['phone'] : '',
			'level'           => isset( $data['level'] ) ? $data['level'] : '',
			'tbt_monthly_fee' => $data['tbt_monthly_fee'],
			'notes'           => $data['notes'],
			'status'          => $data['status'],
			'updated_at'      => $now,
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%s', '%s' );

		if ( $id ) {
			$wpdb->update( $table, $row, array( 'id' => $id ), $formats, array( '%d' ) );
			return $id;
		}
		$row['created_at'] = $now;
		$formats[] = '%s';
		$wpdb->insert( $table, $row, $formats );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Archive / restore a student.
	 *
	 * @param int    $id     Student ID.
	 * @param string $status active|archived.
	 */
	public static function set_student_status( $id, $status ) {
		global $wpdb;
		$table = MMR_DB::table( 'students' );
		$wpdb->update(
			$table,
			array( 'status' => $status, 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Classes & members
	 * ------------------------------------------------------------------ */

	/**
	 * Fetch classes.
	 *
	 * @param array $args status, search, client_type, company_id, orderby
	 *                   ('status' puts active classes before archived ones).
	 * @return array
	 */
	public static function classes( $args = array() ) {
		global $wpdb;
		$table = MMR_DB::table( 'classes' );
		$status = isset( $args['status'] ) ? $args['status'] : 'all';

		$where = '1=1';
		$params = array();
		if ( 'all' !== $status ) {
			$where .= ' AND status = %s';
			$params[] = $status;
		}
		if ( ! empty( $args['search'] ) ) {
			$where .= ' AND name LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $args['search'] ) . '%';
		}
		if ( ! empty( $args['client_type'] ) ) {
			$where .= ' AND client_type = %s';
			$params[] = $args['client_type'];
		}
		if ( ! empty( $args['company_id'] ) ) {
			$where .= ' AND company_id = %d';
			$params[] = (int) $args['company_id'];
		}

		// 'active' sorts before 'archived', so the enum's own order is the one
		// the picker wants: still-running classes first, history below.
		$order_sql = ( isset( $args['orderby'] ) && 'status' === $args['orderby'] )
			? 'status ASC, name ASC'
			: 'name ASC';

		$sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY {$order_sql}";
		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Single class.
	 *
	 * @param int $id Class ID.
	 * @return object|null
	 */
	public static function class_row( $id ) {
		global $wpdb;
		$table = MMR_DB::table( 'classes' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Distinct existing values of a classes column (for datalist suggestions).
	 *
	 * @param string $field client_type|settle_method.
	 * @return string[]
	 */
	public static function class_field_values( $field ) {
		global $wpdb;
		if ( ! in_array( $field, array( 'client_type', 'settle_method' ), true ) ) {
			return array();
		}
		$table = MMR_DB::table( 'classes' );
		// Column name comes from the whitelist above; safe to interpolate.
		$rows = $wpdb->get_col( "SELECT DISTINCT {$field} FROM {$table} WHERE {$field} IS NOT NULL AND {$field} <> '' ORDER BY {$field} ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_filter( (array) $rows );
	}

	/**
	 * Fetch class rows keyed by ID, in one query.
	 *
	 * Any status: an event may legitimately be raised against an archived
	 * class, and a historical event must stay editable.
	 *
	 * @param int[] $ids Class IDs.
	 * @return array id => row object.
	 */
	public static function classes_by_ids( $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$table = MMR_DB::table( 'classes' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id IN ({$placeholders})", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$map = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row->id ] = $row;
		}
		return $map;
	}

	/**
	 * Members of a class, joined with student data.
	 *
	 * @param int $class_id Class ID.
	 * @return array
	 */
	public static function class_members( $class_id ) {
		global $wpdb;
		$m = MMR_DB::table( 'class_members' );
		$s = MMR_DB::table( 'students' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT cm.*, st.name AS student_name, st.tbt_monthly_fee
			 FROM {$m} cm
			 JOIN {$s} st ON st.id = cm.student_id
			 WHERE cm.class_id = %d
			 ORDER BY st.name ASC",
			$class_id
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Count members of a class.
	 *
	 * @param int $class_id Class ID.
	 * @return int
	 */
	public static function member_count( $class_id ) {
		global $wpdb;
		$m = MMR_DB::table( 'class_members' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$m} WHERE class_id = %d", $class_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Insert / update a class.
	 *
	 * @param array $data Sanitised fields.
	 * @param int   $id   Existing ID or 0.
	 * @return int Class ID.
	 */
	public static function save_class( $data, $id = 0 ) {
		global $wpdb;
		$table = MMR_DB::table( 'classes' );

		$company_id = ! empty( $data['company_id'] ) ? (int) $data['company_id'] : null;
		$row = array(
			'name'          => $data['name'],
			'fee'           => $data['fee'],
			'client_type'   => $data['client_type'],
			'settle_method' => $data['settle_method'],
			'company_id'    => $company_id,
			// Every writer (form, import, quick-add) goes through here; absent = 0.
			'pay_per_member' => empty( $data['pay_per_member'] ) ? 0 : 1,
			'notes'         => $data['notes'],
			'status'        => $data['status'],
		);
		$formats = array( '%s', '%f', '%s', '%s', null === $company_id ? null : '%d', '%d', '%s', '%s' );

		// 2.10: written only when the caller passes it, so writers that know
		// nothing about it (quick-add, a form with the credit box hidden) leave
		// the stored value alone. Anything outside the whitelist stores NULL
		// (= invoice).
		if ( array_key_exists( 'prepay_method', $data ) ) {
			$method = strtolower( trim( (string) $data['prepay_method'] ) );
			$row['prepay_method'] = in_array( $method, self::prepay_methods(), true ) ? $method : null;
			$formats[] = null === $row['prepay_method'] ? null : '%s';
		}

		// 2.16: second company (pays half), written only when passed, so
		// writers that know nothing about it (quick-add) leave it alone.
		if ( array_key_exists( 'company2_id', $data ) ) {
			$row['company2_id'] = ! empty( $data['company2_id'] ) ? (int) $data['company2_id'] : null;
			$formats[] = null === $row['company2_id'] ? null : '%d';
		}

		// 2.12: payment-email contact, written only when passed (same reason
		// as prepay_method). Empty strings store NULL.
		foreach ( array( 'contact_name', 'contact_email' ) as $field ) {
			if ( array_key_exists( $field, $data ) ) {
				$value = trim( (string) $data[ $field ] );
				$row[ $field ] = '' === $value ? null : $value;
				$formats[] = null === $row[ $field ] ? null : '%s';
			}
		}

		if ( $id ) {
			$wpdb->update( $table, $row, array( 'id' => $id ), $formats, array( '%d' ) );
			return $id;
		}
		$wpdb->insert( $table, $row, $formats );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Archive / restore a class.
	 *
	 * @param int    $id     Class ID.
	 * @param string $status active|archived.
	 */
	public static function set_class_status( $id, $status ) {
		global $wpdb;
		$table = MMR_DB::table( 'classes' );
		$wpdb->update( $table, array( 'status' => $status ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
	}

	/**
	 * Replace the member set of a class.
	 *
	 * @param int   $class_id Class ID.
	 * @param array $members  List of [ student_id, share|null, settle_method?,
	 *                        company_id? ]. The last two (2.14) are optional:
	 *                        absent or empty stores NULL (= as the class).
	 */
	public static function set_members( $class_id, $members ) {
		global $wpdb;
		$m = MMR_DB::table( 'class_members' );
		$wpdb->delete( $m, array( 'class_id' => $class_id ), array( '%d' ) );
		foreach ( $members as $member ) {
			$student_id = (int) $member['student_id'];
			if ( ! $student_id ) {
				continue;
			}
			$share = ( null === $member['share'] || '' === $member['share'] ) ? null : (float) $member['share'];
			$method = isset( $member['settle_method'] ) ? trim( (string) $member['settle_method'] ) : '';
			$method = '' === $method ? null : $method;
			$company_id = ! empty( $member['company_id'] ) ? (int) $member['company_id'] : null;
			$wpdb->insert(
				$m,
				array(
					'class_id'         => $class_id,
					'student_id'       => $student_id,
					'share_per_lesson' => $share,
					'settle_method'    => $method,
					'company_id'       => $company_id,
				),
				array( '%d', '%d', null === $share ? null : '%f', null === $method ? null : '%s', null === $company_id ? null : '%d' )
			);
		}
	}

	/**
	 * Members' own settle method / company (2.14), for classes billed per member.
	 *
	 * Only current members are listed; a former member who still appears in a
	 * lesson's share snapshot bills as the class does.
	 *
	 * @param int[] $class_ids Class IDs.
	 * @return array class_id => student_id => [ settle_method, company_id, company ].
	 */
	public static function member_billing( $class_ids ) {
		global $wpdb;
		$class_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $class_ids ) ) ) );
		if ( empty( $class_ids ) ) {
			return array();
		}
		$m = MMR_DB::table( 'class_members' );
		$co = MMR_DB::table( 'companies' );
		$placeholders = implode( ',', array_fill( 0, count( $class_ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT cm.class_id, cm.student_id, cm.settle_method, cm.company_id, co.name AS company_name
			 FROM {$m} cm
			 LEFT JOIN {$co} co ON co.id = cm.company_id
			 WHERE cm.class_id IN ({$placeholders})
			   AND ( cm.settle_method IS NOT NULL OR cm.company_id IS NOT NULL )",
			$class_ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->class_id ][ (int) $row->student_id ] = array(
				'settle_method' => (string) $row->settle_method,
				'company_id'    => $row->company_name ? (int) $row->company_id : 0,
				'company'       => (string) $row->company_name,
			);
		}
		return $out;
	}

	/**
	 * The settle method a member's own line is billed with (2.14): their own
	 * method when set, else the class's. Never for rozliczenie (prepaid
	 * credit) on either side — that bookkeeping follows the class.
	 *
	 * @param string $class_method The class's settle method.
	 * @param string $own_method   The member's own settle method ('' = none).
	 * @return string
	 */
	public static function effective_member_method( $class_method, $own_method ) {
		$own_method = trim( (string) $own_method );
		if ( '' === $own_method
			|| 'rozliczenie' === self::event_type_hint( $class_method )
			|| 'rozliczenie' === self::event_type_hint( $own_method )
		) {
			return (string) $class_method;
		}
		return $own_method;
	}

	/* ---------------------------------------------------------------------
	 * Prepaid credit (2.8) — rozliczenie classes only.
	 *
	 * Payments are the only stored figures. The balance is computed from the
	 * lessons' fee_snapshot values, never from the current class fee, so a
	 * later fee change never rewrites what was already drawn down. All money
	 * arithmetic below is in integer grosze; DECIMAL values are converted on
	 * read and only turned back into złoty for output.
	 * ------------------------------------------------------------------ */

	/**
	 * DECIMAL string / number → integer grosze.
	 *
	 * @param mixed $decimal Value read from a DECIMAL column.
	 * @return int
	 */
	protected static function to_grosze( $decimal ) {
		return (int) round( (float) $decimal * 100 );
	}

	/**
	 * Clean, unique, positive class IDs.
	 *
	 * @param array $ids Raw IDs.
	 * @return int[]
	 */
	protected static function clean_ids( $ids ) {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
	}

	/**
	 * Payments of several classes, in one query (no N+1 on the Classes page).
	 *
	 * @param int[] $class_ids Class IDs.
	 * @return array class_id => list of [ id, student_id (0 when NULL),
	 *               credit_date, amount, note ], ordered by credit_date, then id.
	 *               `amount` is the DECIMAL string.
	 */
	public static function credits_for_classes( array $class_ids ) {
		global $wpdb;
		$ids = self::clean_ids( $class_ids );
		if ( empty( $ids ) ) {
			return array();
		}
		$t = MMR_DB::table( 'class_credits' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, class_id, student_id, credit_date, amount, note FROM {$t}
			 WHERE class_id IN ({$placeholders})
			 ORDER BY credit_date ASC, id ASC",
			$ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$map = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row->class_id ][] = array(
				'id'          => (int) $row->id,
				'student_id'  => (int) $row->student_id,
				'credit_date' => $row->credit_date,
				'amount'      => $row->amount,
				'note'        => (string) $row->note,
			);
		}
		return $map;
	}

	/**
	 * Validate one typed payment row — the class form and the importer share
	 * this, so both accept and reject exactly the same rows.
	 *
	 * @param mixed $date   Raw date (Y-m-d).
	 * @param mixed $amount Raw amount (`3 600,00`, `3600.00`, a number…).
	 * @param mixed $note   Raw note.
	 * @return array|WP_Error [ date, amount (float złoty), note ].
	 */
	public static function normalize_credit_row( $date, $amount, $note ) {
		$date = trim( sanitize_text_field( (string) $date ) );
		if ( ! mmr_valid_date( $date ) ) {
			return new WP_Error( 'mmr_credit_date', __( 'Each payment needs a date.', 'mm-register' ) );
		}
		if ( is_string( $amount ) ) {
			$amount = trim( sanitize_text_field( $amount ) );
		}
		$value = mmr_sanitize_money( $amount );
		if ( ! mmr_money_is_parseable( $amount ) || self::to_grosze( $value ) <= 0 ) {
			return new WP_Error( 'mmr_credit_amount', __( 'Payment amounts must be above 0.', 'mm-register' ) );
		}
		return array(
			'date'   => $date,
			'amount' => $value,
			'note'   => mb_substr( sanitize_text_field( (string) $note ), 0, 190 ),
		);
	}

	/**
	 * Sync the payment set of a class with the posted rows (2.10).
	 *
	 * Payments keep their IDs across saves, because a payment's event
	 * (events.source_kind = 'credit', source_id = payment ID) points at it:
	 * - a row whose `id` is a payment of this class updates that payment;
	 * - a row with no / an unknown / a foreign / an already-used `id` is
	 *   inserted as a new payment;
	 * - stored payments not posted are deleted. An empty list deletes every
	 *   payment — that is what removing every row means.
	 *
	 * Rows are already validated by the caller, including the issued-event
	 * locks (see MMR_Admin::parse_credit_rows()). As a last line of defence a
	 * payment whose event is issued is never deleted here and only its note
	 * may change: an issued document is a snapshot of that payment.
	 *
	 * @param int   $class_id Class ID.
	 * @param array $rows     List of [ id (optional, 0 = new), date (Y-m-d),
	 *                        amount (float złoty), note, student_id (optional;
	 *                        0/empty stores NULL) ].
	 * @return array [ inserted => int[], updated => int[], deleted => int[] ].
	 *               `updated` lists only payments whose stored values changed.
	 */
	public static function set_class_credits( $class_id, array $rows ) {
		global $wpdb;
		$class_id = (int) $class_id;
		$t = MMR_DB::table( 'class_credits' );
		$result = array( 'inserted' => array(), 'updated' => array(), 'deleted' => array() );

		$stored = self::credits_for_classes( array( $class_id ) );
		$stored_by_id = array();
		foreach ( isset( $stored[ $class_id ] ) ? $stored[ $class_id ] : array() as $credit ) {
			$stored_by_id[ $credit['id'] ] = $credit;
		}
		$events = $stored_by_id ? self::credit_events( $class_id ) : array();

		$kept = array();
		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			$note = mb_substr( isset( $row['note'] ) ? (string) $row['note'] : '', 0, 190 );
			$student_id = isset( $row['student_id'] ) ? absint( $row['student_id'] ) : 0;

			if ( ! $id || ! isset( $stored_by_id[ $id ] ) || isset( $kept[ $id ] ) ) {
				$new_id = self::insert_credit( $class_id, $row['date'], $row['amount'], $note, $student_id );
				if ( $new_id ) {
					$result['inserted'][] = $new_id;
				}
				continue;
			}

			$kept[ $id ] = true;
			$old = $stored_by_id[ $id ];
			$issued = isset( $events[ $id ] ) && ! (int) $events[ $id ]->is_draft;
			if ( $issued ) {
				// Locked: keep the snapshot's date, amount and payer.
				$row['date'] = $old['credit_date'];
				$row['amount'] = $old['amount'];
				$student_id = (int) $old['student_id'];
			}
			// String, so no float ever reaches the DECIMAL column.
			$amount = number_format( (float) $row['amount'], 2, '.', '' );
			$changed = $row['date'] !== $old['credit_date']
				|| self::to_grosze( $amount ) !== self::to_grosze( $old['amount'] )
				|| $note !== $old['note']
				|| $student_id !== (int) $old['student_id'];
			if ( ! $changed ) {
				continue;
			}
			$wpdb->update(
				$t,
				array(
					'student_id'  => $student_id ? $student_id : null,
					'credit_date' => $row['date'],
					'amount'      => $amount,
					'note'        => '' === $note ? null : $note,
				),
				array( 'id' => $id, 'class_id' => $class_id ),
				array( $student_id ? '%d' : null, '%s', '%s', '' === $note ? null : '%s' ),
				array( '%d', '%d' )
			);
			$result['updated'][] = $id;
		}

		foreach ( array_keys( $stored_by_id ) as $id ) {
			if ( isset( $kept[ $id ] ) ) {
				continue;
			}
			if ( isset( $events[ $id ] ) && ! (int) $events[ $id ]->is_draft ) {
				continue; // An issued event's payment is never removed.
			}
			$wpdb->delete( $t, array( 'id' => $id, 'class_id' => $class_id ), array( '%d', '%d' ) );
			$result['deleted'][] = (int) $id;
		}
		return $result;
	}

	/**
	 * Insert one payment row. No validation — callers validate.
	 *
	 * @param int    $class_id Class ID.
	 * @param string $date     Y-m-d.
	 * @param float  $amount   Złoty.
	 * @param string $note       Free text (cut to 190 characters).
	 * @param int    $student_id Who paid; 0/empty stores NULL (unassigned / pot).
	 * @return int New ID.
	 */
	protected static function insert_credit( $class_id, $date, $amount, $note, $student_id = 0 ) {
		global $wpdb;
		$note = mb_substr( (string) $note, 0, 190 );
		$student_id = absint( $student_id );
		$wpdb->insert(
			MMR_DB::table( 'class_credits' ),
			array(
				'class_id'    => (int) $class_id,
				'student_id'  => $student_id ? $student_id : null,
				'credit_date' => $date,
				// String, so no float ever reaches the DECIMAL column.
				'amount'      => number_format( (float) $amount, 2, '.', '' ),
				'note'        => '' === $note ? null : $note,
				'created_at'  => current_time( 'mysql' ),
			),
			array( '%d', $student_id ? '%d' : null, '%s', '%s', '' === $note ? null : '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Add one payment (Settlement top-up form). Re-checks everything itself.
	 *
	 * @param int    $class_id Class ID.
	 * @param string $date     Y-m-d.
	 * @param float  $amount   Złoty, must be > 0.
	 * @param string $note       Free text.
	 * @param int    $student_id Who paid. Required (a current member) in
	 *                           per-member mode; in a pot class kept only when
	 *                           it is a current member, else NULL.
	 * @return int|WP_Error New payment ID.
	 */
	public static function add_class_credit( $class_id, $date, $amount, $note, $student_id = 0 ) {
		$class = self::class_row( (int) $class_id );
		if ( ! $class ) {
			return new WP_Error( 'mmr_credit_class', __( 'Unknown class.', 'mm-register' ) );
		}
		if ( 'rozliczenie' !== self::event_type_hint( $class->settle_method ) ) {
			return new WP_Error( 'mmr_credit_method', __( 'Prepaid credit is only for rozliczenie classes.', 'mm-register' ) );
		}
		if ( ! mmr_valid_date( $date ) ) {
			return new WP_Error( 'mmr_credit_date', __( 'Each payment needs a date.', 'mm-register' ) );
		}
		if ( self::to_grosze( $amount ) <= 0 ) {
			return new WP_Error( 'mmr_credit_amount', __( 'Payment amounts must be above 0.', 'mm-register' ) );
		}
		$student_id = absint( $student_id );
		$is_member = $student_id && in_array( $student_id, array_map( 'intval', wp_list_pluck( self::class_members( (int) $class->id ), 'student_id' ) ), true );
		if ( self::is_per_member_credit( $class ) ) {
			if ( ! $is_member ) {
				return new WP_Error( 'mmr_credit_student', __( 'Choose who paid.', 'mm-register' ) );
			}
		} elseif ( ! $is_member ) {
			$student_id = 0;
		}
		$id = self::insert_credit( (int) $class->id, $date, $amount, $note, $student_id );
		if ( ! $id ) {
			return new WP_Error( 'mmr_credit_db', __( 'The payment could not be saved.', 'mm-register' ) );
		}
		// 2.10: every new payment gets its draft event. A failure here does
		// not undo the payment — the class form then offers Create draft.
		self::create_credit_draft( $id );
		return $id;
	}

	/* ---------------------------------------------------------------------
	 * Prepaid payments → events (2.10)
	 *
	 * How lessons are accounted is unchanged (settle_method = rozliczenie,
	 * monthly rozliczenie events). How the *prepayment* is paid is new: each
	 * payment can have one event of the class's prepay method, linked by
	 * events.source_kind = 'credit', source_id = class_credits.id,
	 * source_period NULL, lines_total NULL. It is always created as a draft
	 * and issued by hand in Events like every other draft. A draft follows its
	 * payment; an issued event is a snapshot and locks the payment's date,
	 * amount and payer.
	 * ------------------------------------------------------------------ */

	/**
	 * How prepayments may be paid.
	 *
	 * @return string[]
	 */
	public static function prepay_methods() {
		return array( 'invoice', 'revolut', 'cash' );
	}

	/**
	 * A class's prepay method; NULL / anything unknown reads as invoice.
	 *
	 * @param object|null $class Class row.
	 * @return string invoice|revolut|cash
	 */
	public static function prepay_method( $class ) {
		$method = ( $class && isset( $class->prepay_method ) ) ? strtolower( trim( (string) $class->prepay_method ) ) : '';
		return in_array( $method, self::prepay_methods(), true ) ? $method : 'invoice';
	}

	/**
	 * Collapse event rows into payment_id => event. Should a payment ever have
	 * two events, an issued one wins (it is the one that locks the payment),
	 * then the oldest.
	 *
	 * @param array $rows Event rows ordered by id.
	 * @return array
	 */
	protected static function map_credit_events( $rows ) {
		$map = array();
		foreach ( (array) $rows as $row ) {
			$cid = (int) $row->source_id;
			if ( ! isset( $map[ $cid ] ) || ( (int) $map[ $cid ]->is_draft && ! (int) $row->is_draft ) ) {
				$map[ $cid ] = $row;
			}
		}
		return $map;
	}

	/**
	 * Events of the payments of several classes, in one query.
	 *
	 * @param int[] $class_ids Class IDs.
	 * @return array payment_id => event row.
	 */
	public static function credit_events_for_classes( array $class_ids ) {
		global $wpdb;
		$ids = self::clean_ids( $class_ids );
		if ( empty( $ids ) ) {
			return array();
		}
		$e = MMR_DB::table( 'events' );
		$t = MMR_DB::table( 'class_credits' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.* FROM {$e} e
			 JOIN {$t} cc ON cc.id = e.source_id
			 WHERE e.source_kind = 'credit' AND cc.class_id IN ({$placeholders})
			 ORDER BY e.id ASC",
			$ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return self::map_credit_events( $rows );
	}

	/**
	 * Events of one class's payments.
	 *
	 * @param int $class_id Class ID.
	 * @return array payment_id => event row.
	 */
	public static function credit_events( $class_id ) {
		return self::credit_events_for_classes( array( (int) $class_id ) );
	}

	/**
	 * Events pointing at given payment IDs, whether or not the payments still
	 * exist (used after a delete, when the join above no longer finds them).
	 *
	 * @param int[] $credit_ids Payment IDs.
	 * @return array payment_id => event row.
	 */
	protected static function events_for_credit_ids( array $credit_ids ) {
		global $wpdb;
		$ids = self::clean_ids( $credit_ids );
		if ( empty( $ids ) ) {
			return array();
		}
		$e = MMR_DB::table( 'events' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$e} WHERE source_kind = 'credit' AND source_id IN ({$placeholders}) ORDER BY id ASC",
			$ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return self::map_credit_events( $rows );
	}

	/**
	 * One payment row.
	 *
	 * @param int $credit_id Payment ID.
	 * @return object|null
	 */
	public static function credit_row( $credit_id ) {
		global $wpdb;
		$t = MMR_DB::table( 'class_credits' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $credit_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * The Who free text of a payment's event: the payer's name when the
	 * payment has one (as Settlement's per-student drafts do), else ''.
	 *
	 * @param int $student_id Payer, 0 when none.
	 * @return string
	 */
	protected static function credit_who_text( $student_id ) {
		$student_id = (int) $student_id;
		if ( ! $student_id ) {
			return '';
		}
		$students = self::students_by_ids( array( $student_id ) );
		return isset( $students[ $student_id ] ) ? (string) $students[ $student_id ]->name : '';
	}

	/**
	 * Create the draft event of one payment.
	 *
	 * @param int $credit_id Payment ID.
	 * @return int|WP_Error New event ID.
	 */
	public static function create_credit_draft( $credit_id ) {
		$credit = self::credit_row( (int) $credit_id );
		if ( ! $credit ) {
			return new WP_Error( 'mmr_credit_unknown', __( 'That payment no longer exists.', 'mm-register' ) );
		}
		$class = self::class_row( (int) $credit->class_id );
		if ( ! $class || 'rozliczenie' !== self::event_type_hint( $class->settle_method ) ) {
			return new WP_Error( 'mmr_credit_method', __( 'Prepaid credit is only for rozliczenie classes.', 'mm-register' ) );
		}
		if ( self::events_for_credit_ids( array( (int) $credit->id ) ) ) {
			return new WP_Error( 'mmr_credit_has_event', __( 'This payment already has an event.', 'mm-register' ) );
		}

		list( $year, $month, $day ) = explode( '-', $credit->credit_date );
		$notes = sprintf(
			/* translators: %s: payment date, e.g. 12.11.2026. */
			__( 'Prepaid credit · %s', 'mm-register' ),
			$day . '.' . $month . '.' . $year
		);
		if ( '' !== trim( (string) $credit->note ) ) {
			$notes .= ' · ' . $credit->note;
		}

		// The type is passed explicitly; resolve_event_who() keeps it for a
		// credit event instead of deriving rozliczenie from the class.
		$id = self::save_event( array(
			'type'          => self::prepay_method( $class ),
			'issue_date'    => current_time( 'Y-m-d' ),
			'class_ids'     => array( (int) $class->id ),
			'who_text'      => self::credit_who_text( $credit->student_id ),
			'amount'        => $credit->amount,
			'notes'         => $notes,
			'source_kind'   => 'credit',
			'source_id'     => (int) $credit->id,
			'source_period' => null,
			'lines_total'   => null,
			'is_draft'      => 1,
		) );
		if ( ! $id ) {
			return new WP_Error( 'mmr_save_failed', __( 'The event could not be saved.', 'mm-register' ) );
		}
		return $id;
	}

	/**
	 * Check posted payment rows against the issued-event locks, before
	 * anything is saved (a refused form saves nothing).
	 *
	 * A payment whose event is issued may not be removed, and its date,
	 * amount and payer may not change; its note may. Deleting the event in
	 * Events unlocks the payment.
	 *
	 * @param int   $class_id Class ID (0 for a new class: nothing to lock).
	 * @param array $rows     Parsed rows: [ id, date, amount (float), note,
	 *                        student_id ] — ids already limited to this class.
	 * @return true|WP_Error
	 */
	public static function check_credit_locks( $class_id, array $rows ) {
		$class_id = (int) $class_id;
		if ( ! $class_id ) {
			return true;
		}
		$events = self::credit_events( $class_id );
		if ( empty( $events ) ) {
			return true;
		}
		$stored = self::credits_for_classes( array( $class_id ) );
		$posted = array();
		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( $id && ! isset( $posted[ $id ] ) ) {
				$posted[ $id ] = $row;
			}
		}
		foreach ( isset( $stored[ $class_id ] ) ? $stored[ $class_id ] : array() as $credit ) {
			$id = (int) $credit['id'];
			if ( ! isset( $events[ $id ] ) || (int) $events[ $id ]->is_draft ) {
				continue;
			}
			if ( ! isset( $posted[ $id ] ) ) {
				return new WP_Error( 'mmr_credit_locked_remove', __( 'A payment with an issued event can\'t be removed. Delete the event first.', 'mm-register' ) );
			}
			$row = $posted[ $id ];
			$sid = isset( $row['student_id'] ) ? (int) $row['student_id'] : 0;
			if ( $row['date'] !== $credit['credit_date']
				|| self::to_grosze( $row['amount'] ) !== self::to_grosze( $credit['amount'] )
				|| $sid !== (int) $credit['student_id'] ) {
				return new WP_Error( 'mmr_credit_locked_change', __( 'This payment has an issued event — its date, amount and payer are locked.', 'mm-register' ) );
			}
		}
		return true;
	}

	/**
	 * Bring payment events in line after a class-form save.
	 *
	 * - inserted payment → a new draft;
	 * - updated payment with a draft → the draft takes the payment's amount
	 *   and payer (its type, date, notes and number stay); with an issued
	 *   event → nothing (the locks already refused any locked change);
	 * - deleted payment with a draft → the draft is deleted.
	 *
	 * @param int   $class_id    Class ID.
	 * @param array $sync_result set_class_credits() result.
	 * @param array $old_rows    The class's payments before the save
	 *                           (credits_for_classes() entries).
	 */
	public static function sync_credit_drafts( $class_id, $sync_result, $old_rows = array() ) {
		$class_id = (int) $class_id;

		foreach ( $sync_result['inserted'] as $credit_id ) {
			self::create_credit_draft( $credit_id );
		}

		if ( $sync_result['updated'] ) {
			$old_by_id = array();
			foreach ( (array) $old_rows as $old ) {
				$old_by_id[ (int) $old['id'] ] = $old;
			}
			$events = self::credit_events( $class_id );
			foreach ( $sync_result['updated'] as $credit_id ) {
				if ( ! isset( $events[ $credit_id ] ) || ! (int) $events[ $credit_id ]->is_draft ) {
					continue;
				}
				$credit = self::credit_row( $credit_id );
				if ( ! $credit ) {
					continue;
				}
				// Only amount and payer flow into the draft; a date or note
				// edit leaves it untouched.
				if ( isset( $old_by_id[ $credit_id ] )
					&& self::to_grosze( $old_by_id[ $credit_id ]['amount'] ) === self::to_grosze( $credit->amount )
					&& (int) $old_by_id[ $credit_id ]['student_id'] === (int) $credit->student_id ) {
					continue;
				}
				$event = $events[ $credit_id ];
				$data = (array) $event;
				$data['amount'] = $credit->amount;
				$data['who_text'] = self::credit_who_text( $credit->student_id );
				$data['class_ids'] = self::event_class_ids( (int) $event->id );
				if ( empty( $data['class_ids'] ) ) {
					$data['class_ids'] = array( $class_id );
				}
				self::save_event( $data, (int) $event->id );
			}
		}

		if ( $sync_result['deleted'] ) {
			foreach ( self::events_for_credit_ids( $sync_result['deleted'] ) as $event ) {
				if ( (int) $event->is_draft ) {
					self::delete_event( (int) $event->id );
				}
			}
		}
	}

	/**
	 * Balance summary per class, for classes with at least one payment
	 * (classes without payments are absent). Three grouped queries in all.
	 *
	 * Used = Σ fee_snapshot of lessons from the earliest payment date up to
	 * and including today. Lessons after today are "booked ahead": they do
	 * not reduce `left`, only `projected`.
	 *
	 * @param int[] $class_ids Class IDs.
	 * @return array class_id => [ start, payments, paid, used, left, booked_sum,
	 *               projected (grosze), taught, booked (counts), fee (grosze),
	 *               left_lessons (int|null), state (good|warn|danger) ].
	 */
	public static function credit_summaries( array $class_ids ) {
		global $wpdb;
		$ids = self::clean_ids( $class_ids );
		if ( empty( $ids ) ) {
			return array();
		}
		$t = MMR_DB::table( 'class_credits' );
		$l = MMR_DB::table( 'lessons' );
		$c = MMR_DB::table( 'classes' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$today = current_time( 'Y-m-d' );

		// 1. Payments.
		$payments = $wpdb->get_results( $wpdb->prepare(
			"SELECT class_id, MIN(credit_date) AS start, SUM(amount) AS paid, COUNT(*) AS n
			 FROM {$t}
			 WHERE class_id IN ({$placeholders})
			 GROUP BY class_id",
			$ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( empty( $payments ) ) {
			return array();
		}

		// 2. Lessons from each class's start date, split at today.
		$params = array_merge( array( $today, $today, $today, $today ), $ids );
		$lessons = $wpdb->get_results( $wpdb->prepare(
			"SELECT le.class_id,
			        SUM(CASE WHEN le.lesson_date <= %s THEN le.fee_snapshot ELSE 0 END) AS used,
			        SUM(CASE WHEN le.lesson_date <= %s THEN 1 ELSE 0 END) AS taught,
			        SUM(CASE WHEN le.lesson_date > %s THEN le.fee_snapshot ELSE 0 END) AS booked_sum,
			        SUM(CASE WHEN le.lesson_date > %s THEN 1 ELSE 0 END) AS booked
			 FROM {$l} le
			 JOIN (
			     SELECT class_id, MIN(credit_date) AS start FROM {$t}
			     WHERE class_id IN ({$placeholders})
			     GROUP BY class_id
			 ) cs ON cs.class_id = le.class_id
			 WHERE le.lesson_date >= cs.start
			 GROUP BY le.class_id",
			$params
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$lesson_map = array();
		foreach ( $lessons as $row ) {
			$lesson_map[ (int) $row->class_id ] = $row;
		}

		// 3. Current fees (only for the "lessons left" estimate).
		$fees = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, fee FROM {$c} WHERE id IN ({$placeholders})",
			$ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$fee_map = array();
		foreach ( $fees as $row ) {
			$fee_map[ (int) $row->id ] = self::to_grosze( $row->fee );
		}

		$out = array();
		foreach ( $payments as $p ) {
			$cid = (int) $p->class_id;
			$lr = isset( $lesson_map[ $cid ] ) ? $lesson_map[ $cid ] : null;
			$paid = self::to_grosze( $p->paid );
			$used = $lr ? self::to_grosze( $lr->used ) : 0;
			$booked_sum = $lr ? self::to_grosze( $lr->booked_sum ) : 0;
			$left = $paid - $used;
			$fee = isset( $fee_map[ $cid ] ) ? $fee_map[ $cid ] : 0;
			$left_lessons = $fee > 0 ? (int) floor( $left / $fee ) : null;

			$state = self::credit_state( $left, $left_lessons );

			$out[ $cid ] = array(
				'start'        => $p->start,
				'payments'     => (int) $p->n,
				'paid'         => $paid,
				'used'         => $used,
				'left'         => $left,
				'booked_sum'   => $booked_sum,
				'projected'    => $left - $booked_sum,
				'taught'       => $lr ? (int) $lr->taught : 0,
				'booked'       => $lr ? (int) $lr->booked : 0,
				'fee'          => $fee,
				'left_lessons' => $left_lessons,
				'state'        => $state,
			);
		}
		return $out;
	}

	/**
	 * The balance flag, for a class pot and for one member alike:
	 * overdrawn → danger; ≤ 2 lessons left (0 = "Used up") → warn; else good.
	 *
	 * @param int      $left         Balance now, grosze.
	 * @param int|null $left_lessons Lessons the balance still covers, or null.
	 * @return string good|warn|danger
	 */
	public static function credit_state( $left, $left_lessons ) {
		if ( $left < 0 ) {
			return 'danger';
		}
		if ( null !== $left_lessons && $left_lessons <= 2 ) {
			return 'warn';
		}
		return 'good';
	}

	/**
	 * Per-member credit mode (2.9): the class maps to rozliczenie, has
	 * "Members pay separately" ticked and at least two current members — the
	 * one place that decides it. Every other rozliczenie class is a pot.
	 *
	 * @param object $class Class row.
	 * @return bool
	 */
	public static function is_per_member_credit( $class ) {
		if ( ! $class || 'rozliczenie' !== self::event_type_hint( $class->settle_method ) || empty( $class->pay_per_member ) ) {
			return false;
		}
		return count( self::class_members( (int) $class->id ) ) >= 2;
	}

	/**
	 * Lessons of a class from a date, each with its member shares in grosze.
	 * Reads once; an empty shares_snapshot falls back to the live split, as
	 * settlement() does (cached per fee, so no query per lesson).
	 *
	 * @param int    $class_id Class ID.
	 * @param string $from     Y-m-d, inclusive.
	 * @return array List of [ date, slot, shares (student_id => grosze) ],
	 *               ordered by date, slot, id.
	 */
	protected static function member_share_lessons( $class_id, $from ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, lesson_date, slot, fee_snapshot, shares_snapshot FROM {$l}
			 WHERE class_id = %d AND lesson_date >= %s
			 ORDER BY lesson_date ASC, slot ASC, id ASC",
			$class_id,
			$from
		) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$fallback = array(); // fee string => shares.
		$out = array();
		foreach ( $rows as $row ) {
			$shares = array();
			if ( ! empty( $row->shares_snapshot ) ) {
				$decoded = json_decode( $row->shares_snapshot, true );
				if ( is_array( $decoded ) ) {
					$shares = $decoded;
				}
			}
			if ( empty( $shares ) ) {
				$key = number_format( (float) $row->fee_snapshot, 2, '.', '' );
				if ( ! isset( $fallback[ $key ] ) ) {
					$fallback[ $key ] = self::compute_share_snapshot( $class_id, (float) $row->fee_snapshot );
				}
				$shares = $fallback[ $key ];
			}
			$grosze = array();
			foreach ( $shares as $sid => $amount ) {
				$grosze[ (int) $sid ] = self::to_grosze( $amount );
			}
			$out[] = array(
				'date'   => $row->lesson_date,
				'slot'   => (int) $row->slot,
				'shares' => $grosze,
			);
		}
		return $out;
	}

	/**
	 * Per-member balances of one class (2.9).
	 *
	 * Members listed = current members (by name), then any former member who
	 * has payments, flagged `former`. A member's start is their own earliest
	 * payment; Used = Σ their share in each lesson from that start up to and
	 * including today, and only lessons whose snapshot contains them — so a
	 * member who joined later is never charged for earlier lessons. Payments
	 * with no student, or a student who no longer exists, are unassigned and
	 * count toward nobody.
	 *
	 * @param int $class_id Class ID.
	 * @return array [
	 *     members    => student_id => null (no payments) | summary with the
	 *                   credit_summaries() keys (`fee` = current share) plus
	 *                   name, former (bool), share (grosze|null),
	 *     roster     => student_id => [ name, former ] for every listed member,
	 *     unassigned => [ count, sum (grosze) ],
	 *     group      => [ state (danger|warn|none|good), text ],
	 * ]
	 */
	public static function member_credit_summaries( $class_id ) {
		$class_id = (int) $class_id;
		$class = self::class_row( $class_id );
		$out = array(
			'members'    => array(),
			'roster'     => array(),
			'unassigned' => array( 'count' => 0, 'sum' => 0 ),
			'group'      => array( 'state' => 'none', 'text' => '' ),
		);
		if ( ! $class ) {
			return $out;
		}
		$today = current_time( 'Y-m-d' );

		$current = array(); // student_id => name, ordered by name.
		foreach ( self::class_members( $class_id ) as $m ) {
			$current[ (int) $m->student_id ] = $m->student_name;
		}
		$credits = self::credits_for_classes( array( $class_id ) );
		$credits = isset( $credits[ $class_id ] ) ? $credits[ $class_id ] : array();

		// Who paid what. Non-members only count when the student still exists.
		$by_student = array();
		$others = array();
		foreach ( $credits as $c ) {
			if ( $c['student_id'] && ! isset( $current[ $c['student_id'] ] ) ) {
				$others[] = $c['student_id'];
			}
		}
		$former_rows = self::students_by_ids( $others );
		foreach ( $credits as $c ) {
			$sid = $c['student_id'];
			if ( ! $sid || ( ! isset( $current[ $sid ] ) && ! isset( $former_rows[ $sid ] ) ) ) {
				$out['unassigned']['count']++;
				$out['unassigned']['sum'] += self::to_grosze( $c['amount'] );
				continue;
			}
			$by_student[ $sid ][] = $c;
		}

		foreach ( $current as $sid => $name ) {
			$out['roster'][ $sid ] = array( 'name' => $name, 'former' => false );
		}
		$former = array();
		foreach ( array_keys( $by_student ) as $sid ) {
			if ( ! isset( $current[ $sid ] ) ) {
				$former[ $sid ] = $former_rows[ $sid ]->name;
			}
		}
		asort( $former );
		foreach ( $former as $sid => $name ) {
			$out['roster'][ $sid ] = array( 'name' => $name, 'former' => true );
		}

		// Lessons once, from the earliest member start.
		$starts = array();
		foreach ( $by_student as $sid => $list ) {
			$starts[ $sid ] = $list[0]['credit_date']; // Ordered by date ASC.
		}
		$lessons = $starts ? self::member_share_lessons( $class_id, min( $starts ) ) : array();

		$current_shares = self::compute_share_snapshot( $class_id, (float) $class->fee );

		$counts = array( 'danger' => 0, 'warn' => 0, 'used_up' => 0, 'none' => 0 );
		foreach ( $out['roster'] as $sid => $info ) {
			if ( ! isset( $by_student[ $sid ] ) ) {
				$out['members'][ $sid ] = null;
				$counts['none']++;
				continue;
			}
			$paid = 0;
			foreach ( $by_student[ $sid ] as $c ) {
				$paid += self::to_grosze( $c['amount'] );
			}
			$used = 0;
			$booked_sum = 0;
			$taught = 0;
			$booked = 0;
			foreach ( $lessons as $le ) {
				if ( $le['date'] < $starts[ $sid ] || ! isset( $le['shares'][ $sid ] ) ) {
					continue;
				}
				if ( $le['date'] <= $today ) {
					$used += $le['shares'][ $sid ];
					$taught++;
				} else {
					$booked_sum += $le['shares'][ $sid ];
					$booked++;
				}
			}
			$share = ( isset( $current[ $sid ], $current_shares[ $sid ] ) ) ? self::to_grosze( $current_shares[ $sid ] ) : null;
			if ( 0 === $share ) {
				$share = null;
			}
			$left = $paid - $used;
			$left_lessons = null !== $share ? (int) floor( $left / $share ) : null;
			$state = self::credit_state( $left, $left_lessons );

			$out['members'][ $sid ] = array(
				'start'        => $starts[ $sid ],
				'payments'     => count( $by_student[ $sid ] ),
				'paid'         => $paid,
				'used'         => $used,
				'left'         => $left,
				'booked_sum'   => $booked_sum,
				'projected'    => $left - $booked_sum,
				'taught'       => $taught,
				'booked'       => $booked,
				'fee'          => null === $share ? 0 : $share,
				'left_lessons' => $left_lessons,
				'state'        => $state,
				'name'         => $info['name'],
				'former'       => $info['former'],
				'share'        => $share,
			);
			if ( 'danger' === $state ) {
				$counts['danger']++;
			} elseif ( 'warn' === $state ) {
				$counts['warn']++;
				if ( 0 === $left_lessons ) {
					$counts['used_up']++;
				}
			}
		}

		// Group chip: the member needing attention most. The one place that
		// writes these texts.
		$n = count( $out['roster'] );
		if ( $counts['danger'] ) {
			/* translators: 1: members overdrawn, 2: members listed. */
			$out['group'] = array( 'state' => 'danger', 'text' => sprintf( _n( '%1$d of %2$d overdrawn', '%1$d of %2$d overdrawn', $n, 'mm-register' ), $counts['danger'], $n ) );
		} elseif ( $counts['warn'] && $counts['used_up'] === $counts['warn'] ) {
			/* translators: 1: members used up, 2: members listed. */
			$out['group'] = array( 'state' => 'warn', 'text' => sprintf( _n( '%1$d of %2$d used up', '%1$d of %2$d used up', $n, 'mm-register' ), $counts['warn'], $n ) );
		} elseif ( $counts['warn'] ) {
			/* translators: 1: members running low, 2: members listed. */
			$out['group'] = array( 'state' => 'warn', 'text' => sprintf( _n( '%1$d of %2$d running low', '%1$d of %2$d running low', $n, 'mm-register' ), $counts['warn'], $n ) );
		} elseif ( $counts['none'] ) {
			/* translators: 1: members without a payment, 2: members listed. */
			$out['group'] = array( 'state' => 'none', 'text' => sprintf( _n( '%1$d of %2$d without credit', '%1$d of %2$d without credit', $n, 'mm-register' ), $counts['none'], $n ) );
		} elseif ( $out['unassigned']['count'] ) {
			$out['group'] = array( 'state' => 'none', 'text' => __( 'Payments not assigned', 'mm-register' ) );
		} else {
			/* translators: %d: members listed. */
			$out['group'] = array( 'state' => 'good', 'text' => sprintf( _n( 'All %d in credit', 'All %d in credit', $n, 'mm-register' ), $n ) );
		}
		return $out;
	}

	/**
	 * Ledger of one member in a per-member class: their payments plus their
	 * share in every lesson from their start that contains them. Same item
	 * shape and ordering as credit_ledger(); lesson numbers count only this
	 * member's lessons.
	 *
	 * @param int $class_id   Class ID.
	 * @param int $student_id Student ID.
	 * @return array Empty when the member has no payments.
	 */
	public static function member_credit_ledger( $class_id, $student_id ) {
		$class_id = (int) $class_id;
		$student_id = (int) $student_id;
		$credits = self::credits_for_classes( array( $class_id ) );
		$mine = array();
		foreach ( isset( $credits[ $class_id ] ) ? $credits[ $class_id ] : array() as $c ) {
			if ( $c['student_id'] === $student_id ) {
				$mine[] = $c;
			}
		}
		if ( ! $student_id || empty( $mine ) ) {
			return array();
		}
		$lessons = array();
		foreach ( self::member_share_lessons( $class_id, $mine[0]['credit_date'] ) as $le ) {
			if ( isset( $le['shares'][ $student_id ] ) ) {
				$lessons[] = array( 'date' => $le['date'], 'amount' => $le['shares'][ $student_id ] );
			}
		}
		return self::merge_ledger( $mine, $lessons );
	}

	/**
	 * Merge sorted payments and sorted lesson charges into ledger items; a
	 * payment wins a date tie. Shared by the class and member ledgers.
	 *
	 * @param array $credits credits_for_classes() rows, date order.
	 * @param array $lessons List of [ date, amount (grosze, positive) ], date/slot order.
	 * @return array
	 */
	protected static function merge_ledger( array $credits, array $lessons ) {
		$today = current_time( 'Y-m-d' );
		$items = array();
		$pi = 0;
		$li = 0;
		$pn = count( $credits );
		$ln = count( $lessons );
		$balance = 0;
		$lesson_no = 0;
		while ( $pi < $pn || $li < $ln ) {
			$take_payment = $pi < $pn && ( $li >= $ln || $credits[ $pi ]['credit_date'] <= $lessons[ $li ]['date'] );
			if ( $take_payment ) {
				$p = $credits[ $pi ];
				$amount = self::to_grosze( $p['amount'] );
				$balance += $amount;
				$items[] = array(
					'date'      => $p['credit_date'],
					'kind'      => 'payment',
					'label'     => 0 === $pi ? __( 'Credit', 'mm-register' ) : __( 'Top-up', 'mm-register' ),
					'note'      => $p['note'],
					'amount'    => $amount,
					'balance'   => $balance,
					'lesson_no' => null,
				);
				$pi++;
				continue;
			}
			$le = $lessons[ $li ];
			$amount = -$le['amount'];
			$balance += $amount;
			$lesson_no++;
			$booked = $le['date'] > $today;
			$items[] = array(
				'date'      => $le['date'],
				'kind'      => $booked ? 'booked' : 'lesson',
				/* translators: %d: lesson number since the credit started. */
				'label'     => $booked ? __( 'Lesson (booked)', 'mm-register' ) : sprintf( __( 'Lesson #%d', 'mm-register' ), $lesson_no ),
				'note'      => '',
				'amount'    => $amount,
				'balance'   => $balance,
				'lesson_no' => $lesson_no,
			);
			$li++;
		}
		return $items;
	}

	/**
	 * Ledger of one class: payments plus lessons from the start date, in date
	 * order. On the same date payments come first; lessons follow by slot.
	 *
	 * @param int $class_id Class ID.
	 * @return array List of [ date, kind (payment|lesson|booked), label, note,
	 *               amount (signed grosze), balance (running grosze),
	 *               lesson_no (int|null) ]. Empty when there are no payments.
	 */
	public static function credit_ledger( $class_id ) {
		global $wpdb;
		$class_id = (int) $class_id;
		$credits = self::credits_for_classes( array( $class_id ) );
		if ( empty( $credits[ $class_id ] ) ) {
			return array();
		}
		$credits = $credits[ $class_id ];
		$start = $credits[0]['credit_date']; // Ordered by date ASC.

		$l = MMR_DB::table( 'lessons' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, lesson_date, slot, fee_snapshot FROM {$l}
			 WHERE class_id = %d AND lesson_date >= %s
			 ORDER BY lesson_date ASC, slot ASC, id ASC",
			$class_id,
			$start
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$lessons = array();
		foreach ( $rows as $row ) {
			$lessons[] = array( 'date' => $row->lesson_date, 'amount' => self::to_grosze( $row->fee_snapshot ) );
		}
		return self::merge_ledger( $credits, $lessons );
	}

	/**
	 * One month of a prepaid credit (2.17), for a rozliczenie event: the
	 * balance going into the month, top-ups in it, the lessons it draws down
	 * and the balance after. Read from the same ledger as the credit panel
	 * (credit_ledger() / member_credit_ledger()), never stored.
	 *
	 * @param int    $class_id   Class ID.
	 * @param int    $student_id Member in a per-member class, else 0.
	 * @param string $period     Y-m.
	 * @return array|null [ before, topups, lessons, lessons_sum, after ]
	 *                    (money in grosze), or null without any payment.
	 */
	public static function credit_month( $class_id, $student_id, $period ) {
		$period = mmr_sanitize_period( $period );
		if ( ! $period ) {
			return null;
		}
		$ledger = $student_id ? self::member_credit_ledger( $class_id, $student_id ) : self::credit_ledger( $class_id );
		if ( empty( $ledger ) ) {
			return null;
		}
		$start = $period . '-01';
		$out = array( 'before' => 0, 'topups' => 0, 'lessons' => 0, 'lessons_sum' => 0, 'after' => 0 );
		foreach ( $ledger as $item ) {
			if ( $item['date'] < $start ) {
				$out['before'] = $item['balance'];
			} elseif ( substr( $item['date'], 0, 7 ) === $period ) {
				if ( 'payment' === $item['kind'] ) {
					$out['topups'] += $item['amount'];
				} else {
					$out['lessons']++;
					$out['lessons_sum'] += -$item['amount'];
				}
			}
		}
		$out['after'] = $out['before'] + $out['topups'] - $out['lessons_sum'];
		return $out;
	}

	/**
	 * The one place that composes the balance chip text, so the Settlement
	 * row and the credit panel always agree.
	 *
	 * @param array $summary One credit_summaries() entry.
	 * @return string
	 */
	public static function credit_chip( array $summary ) {
		$left = (int) $summary['left'];
		if ( $left < 0 ) {
			/* translators: %s: overdrawn amount, e.g. "150,00 zł". */
			return sprintf( __( 'Overdrawn −%s', 'mm-register' ), mmr_money( abs( $left ) / 100 ) );
		}
		$n = $summary['left_lessons'];
		if ( null === $n ) {
			return mmr_money( $left / 100 );
		}
		if ( 0 === $n ) {
			return __( 'Used up', 'mm-register' );
		}
		/* translators: %d: number of lessons the balance still covers. */
		$lessons = sprintf( _n( '%d lesson left', '%d lessons left', $n, 'mm-register' ), $n );
		if ( 'warn' === $summary['state'] ) {
			/* translators: %s: e.g. "2 lessons left". */
			return sprintf( __( 'Running low · %s', 'mm-register' ), $lessons );
		}
		/* translators: 1: money left, 2: e.g. "14 lessons left". */
		return sprintf( __( '%1$s · %2$s', 'mm-register' ), mmr_money( $left / 100 ), $lessons );
	}

	/**
	 * Class names each student belongs to.
	 *
	 * @param int $student_id Student ID.
	 * @return string[]
	 */
	public static function student_class_names( $student_id ) {
		global $wpdb;
		$m = MMR_DB::table( 'class_members' );
		$c = MMR_DB::table( 'classes' );
		return (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT c.name FROM {$m} cm JOIN {$c} c ON c.id = cm.class_id WHERE cm.student_id = %d ORDER BY c.name ASC",
			$student_id
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ---------------------------------------------------------------------
	 * Companies
	 * ------------------------------------------------------------------ */

	/**
	 * Fetch companies.
	 *
	 * @param array $args status => active|archived|all, search => string (name/nip).
	 * @return array
	 */
	public static function companies( $args = array() ) {
		global $wpdb;
		$table = MMR_DB::table( 'companies' );
		$status = isset( $args['status'] ) ? $args['status'] : 'all';

		$where = '1=1';
		$params = array();
		if ( 'all' !== $status ) {
			$where .= ' AND status = %s';
			$params[] = $status;
		}
		if ( ! empty( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where .= ' AND (name LIKE %s OR nip LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		$sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY name ASC";
		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Single company.
	 *
	 * @param int $id Company ID.
	 * @return object|null
	 */
	public static function company( $id ) {
		global $wpdb;
		$table = MMR_DB::table( 'companies' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Find a company by exact name (case-insensitive).
	 *
	 * @param string   $name       Company name.
	 * @param int      $exclude_id Optional ID to exclude (for duplicate checks on edit).
	 * @return object|null
	 */
	public static function company_by_name( $name, $exclude_id = 0 ) {
		global $wpdb;
		$table = MMR_DB::table( 'companies' );
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE LOWER(name) = LOWER(%s) AND id <> %d LIMIT 1",
			$name,
			$exclude_id
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * id => name map for companies (all statuses), for resolving links in lists.
	 *
	 * @return array
	 */
	public static function company_names() {
		global $wpdb;
		$table = MMR_DB::table( 'companies' );
		$rows = $wpdb->get_results( "SELECT id, name FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$map = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row->id ] = $row->name;
		}
		return $map;
	}

	/**
	 * Insert / update a company.
	 *
	 * @param array $data Sanitised fields.
	 * @param int   $id   Existing ID or 0.
	 * @return int Company ID.
	 */
	public static function save_company( $data, $id = 0 ) {
		global $wpdb;
		$table = MMR_DB::table( 'companies' );
		$now = current_time( 'mysql' );

		$row = array(
			'name'       => $data['name'],
			'address'    => $data['address'],
			'nip'        => $data['nip'],
			'notes'      => $data['notes'],
			'status'     => $data['status'],
			'updated_at' => $now,
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%s' );

		if ( $id ) {
			$wpdb->update( $table, $row, array( 'id' => $id ), $formats, array( '%d' ) );
			return $id;
		}
		$row['created_at'] = $now;
		$formats[] = '%s';
		$wpdb->insert( $table, $row, $formats );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Archive / restore a company.
	 *
	 * @param int    $id     Company ID.
	 * @param string $status active|archived.
	 */
	public static function set_company_status( $id, $status ) {
		global $wpdb;
		$table = MMR_DB::table( 'companies' );
		$wpdb->update(
			$table,
			array( 'status' => $status, 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Number of classes linked to a company.
	 *
	 * @param int $company_id Company ID.
	 * @return int
	 */
	public static function company_class_count( $company_id ) {
		global $wpdb;
		$c = MMR_DB::table( 'classes' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$c} WHERE company_id = %d", $company_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Names of classes linked to a company (for the archive warning).
	 *
	 * @param int $company_id Company ID.
	 * @return string[]
	 */
	public static function company_class_names( $company_id ) {
		global $wpdb;
		$c = MMR_DB::table( 'classes' );
		return (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT name FROM {$c} WHERE company_id = %d ORDER BY name ASC",
			$company_id
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ---------------------------------------------------------------------
	 * Lessons
	 * ------------------------------------------------------------------ */

	/**
	 * Lessons for a date range, joined with class name.
	 *
	 * @param string $start Y-m-d inclusive.
	 * @param string $end   Y-m-d inclusive.
	 * @return array Keyed by "date|slot".
	 */
	public static function lessons_between( $start, $end ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$c = MMR_DB::table( 'classes' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT le.*, c.name AS class_name
			 FROM {$l} le
			 JOIN {$c} c ON c.id = le.class_id
			 WHERE le.lesson_date BETWEEN %s AND %s
			 ORDER BY le.lesson_date ASC, le.slot ASC",
			$start,
			$end
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$map = array();
		foreach ( $rows as $row ) {
			$map[ $row->lesson_date . '|' . (int) $row->slot ] = $row;
		}
		return $map;
	}

	/**
	 * Sum of fee_snapshot for lessons in a month period.
	 *
	 * @param string $period Y-m.
	 * @return float
	 */
	public static function month_actual_revenue( $period ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$total = $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(fee_snapshot),0) FROM {$l} WHERE DATE_FORMAT(lesson_date, '%%Y-%%m') = %s",
			$period
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return (float) $total;
	}

	/**
	 * Single lesson with class name.
	 *
	 * @param int $id Lesson ID.
	 * @return object|null
	 */
	public static function lesson( $id ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$c = MMR_DB::table( 'classes' );
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT le.*, c.name AS class_name FROM {$l} le JOIN {$c} c ON c.id = le.class_id WHERE le.id = %d",
			$id
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Is a slot already occupied?
	 *
	 * @param string $date Y-m-d.
	 * @param int    $slot Slot number.
	 * @return bool
	 */
	public static function slot_taken( $date, $slot ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$l} WHERE lesson_date = %s AND slot = %d",
			$date,
			$slot
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $count > 0;
	}

	/**
	 * Create a lesson, snapshotting fee and member shares.
	 *
	 * @param string   $date     Y-m-d.
	 * @param int      $slot     Slot.
	 * @param int      $class_id Class ID.
	 * @param float|null $fee    Explicit fee override, or null to use class fee.
	 * @param string   $note     Optional note.
	 * @return int Lesson ID.
	 */
	public static function create_lesson( $date, $slot, $class_id, $fee = null, $note = '' ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$class = self::class_row( $class_id );
		if ( ! $class ) {
			return 0;
		}
		$fee_snapshot = ( null === $fee ) ? (float) $class->fee : (float) $fee;
		$shares = self::compute_share_snapshot( $class_id, $fee_snapshot );

		$wpdb->insert(
			$l,
			array(
				'lesson_date'     => $date,
				'slot'            => $slot,
				'class_id'        => $class_id,
				'fee_snapshot'    => $fee_snapshot,
				'shares_snapshot' => $shares ? wp_json_encode( $shares ) : null,
				'note'            => $note,
				'created_at'      => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%d', '%f', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Compute a per-member share snapshot for a class at a given lesson fee.
	 * Returns map student_id => share amount. NULL member shares become an
	 * equal split of the lesson fee.
	 *
	 * @param int   $class_id Class ID.
	 * @param float $fee      Lesson fee.
	 * @return array
	 */
	public static function compute_share_snapshot( $class_id, $fee ) {
		$members = self::class_members( $class_id );
		$count = count( $members );
		if ( 0 === $count ) {
			return array();
		}
		$equal = round( $fee / $count, 2 );
		$shares = array();
		foreach ( $members as $member ) {
			$share = ( null === $member->share_per_lesson ) ? $equal : (float) $member->share_per_lesson;
			$shares[ (int) $member->student_id ] = $share;
		}
		return $shares;
	}

	/**
	 * Update a lesson's editable fields.
	 *
	 * @param int   $id   Lesson ID.
	 * @param array $data Fields: class_id, fee_snapshot, note, lesson_date, slot.
	 */
	public static function update_lesson( $id, $data ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$row = array();
		$formats = array();
		if ( isset( $data['class_id'] ) ) {
			$row['class_id'] = (int) $data['class_id'];
			$formats[] = '%d';
			// Re-snapshot shares for the (possibly new) class + fee.
			$fee = isset( $data['fee_snapshot'] ) ? (float) $data['fee_snapshot'] : (float) self::lesson( $id )->fee_snapshot;
			$shares = self::compute_share_snapshot( (int) $data['class_id'], $fee );
			$row['shares_snapshot'] = $shares ? wp_json_encode( $shares ) : null;
			$formats[] = '%s';
		}
		if ( isset( $data['fee_snapshot'] ) ) {
			$row['fee_snapshot'] = (float) $data['fee_snapshot'];
			$formats[] = '%f';
		}
		if ( isset( $data['note'] ) ) {
			$row['note'] = $data['note'];
			$formats[] = '%s';
		}
		if ( isset( $data['lesson_date'] ) ) {
			$row['lesson_date'] = $data['lesson_date'];
			$formats[] = '%s';
		}
		if ( isset( $data['slot'] ) ) {
			$row['slot'] = (int) $data['slot'];
			$formats[] = '%d';
		}
		if ( $row ) {
			$wpdb->update( $l, $row, array( 'id' => $id ), $formats, array( '%d' ) );
		}
	}

	/**
	 * Delete a lesson.
	 *
	 * @param int $id Lesson ID.
	 */
	public static function delete_lesson( $id ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$wpdb->delete( $l, array( 'id' => $id ), array( '%d' ) );
	}

	/* ---------------------------------------------------------------------
	 * Settlement computation (read-only, derived from lessons)
	 * ------------------------------------------------------------------ */

	/**
	 * Compute the monthly settlement report. Nothing is stored — everything
	 * is derived from mmr_lessons (fee + share snapshots), so any month is
	 * reproducible.
	 *
	 * @param string $period Y-m.
	 * @return array {
	 *     classes       => one row per class with >=1 lesson: class_id,
	 *                      class_name, client_type, settle_method, company,
	 *                      lesson_count, fees_used, class_total (Σ fee_snapshot),
	 *                      tbt_total (surcharges attributed to this class),
	 *                      to_bill (class_total + tbt_total — what to invoice),
	 *                      members (per-student breakdown incl. TBT),
	 *     students      => per-student summary: student_id, name, company,
	 *                      lessons, lesson_total, tbt (added once per month),
	 *                      to_bill,
	 *     month_total   => Σ class totals (lesson fees only),
	 *     month_to_bill => Σ class to_bill (lesson fees + TBT surcharges),
	 *     to_bill_total => Σ per-student to_bill (lesson shares + TBT),
	 * }
	 */
	public static function settlement( $period ) {
		global $wpdb;
		$l = MMR_DB::table( 'lessons' );
		$c = MMR_DB::table( 'classes' );
		$co = MMR_DB::table( 'companies' );

		$lessons = $wpdb->get_results( $wpdb->prepare(
			"SELECT le.*, c.name AS class_name, c.client_type, c.settle_method,
			        c.pay_per_member, co.name AS company_name
			 FROM {$l} le
			 JOIN {$c} c ON c.id = le.class_id
			 LEFT JOIN {$co} co ON co.id = c.company_id
			 WHERE DATE_FORMAT(le.lesson_date, '%%Y-%%m') = %s
			 ORDER BY c.name ASC, le.lesson_date ASC",
			$period
		) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$classes = array();
		$per_student = array(); // student_id => [ lessons, lesson_total, companies ].
		foreach ( $lessons as $lesson ) {
			$cid = (int) $lesson->class_id;
			$company = (string) $lesson->company_name;
			if ( ! isset( $classes[ $cid ] ) ) {
				$classes[ $cid ] = array(
					'class_id'      => $cid,
					'class_name'    => $lesson->class_name,
					'client_type'   => $lesson->client_type,
					'settle_method' => $lesson->settle_method,
					'company'       => $company,
					// Billing switch only — no figure below depends on it.
					'pay_per_member' => (int) $lesson->pay_per_member,
					'lesson_count'  => 0,
					'class_total'   => 0.0,
					'fees_used'     => array(),
					'member_totals' => array(), // student_id => [ lessons, amount ].
				);
			}
			$classes[ $cid ]['lesson_count']++;
			$fee = (float) $lesson->fee_snapshot;
			$classes[ $cid ]['class_total'] += $fee;
			$key = number_format( $fee, 2, '.', '' );
			$classes[ $cid ]['fees_used'][ $key ] = isset( $classes[ $cid ]['fees_used'][ $key ] ) ? $classes[ $cid ]['fees_used'][ $key ] + 1 : 1;

			// Per-member split from the snapshot (falls back to live equal split).
			$shares = array();
			if ( ! empty( $lesson->shares_snapshot ) ) {
				$decoded = json_decode( $lesson->shares_snapshot, true );
				if ( is_array( $decoded ) ) {
					$shares = $decoded;
				}
			}
			if ( empty( $shares ) ) {
				$shares = self::compute_share_snapshot( $cid, $fee );
			}
			foreach ( $shares as $sid => $amount ) {
				$sid = (int) $sid;
				$amount = (float) $amount;
				if ( ! isset( $classes[ $cid ]['member_totals'][ $sid ] ) ) {
					$classes[ $cid ]['member_totals'][ $sid ] = array( 'lessons' => 0, 'amount' => 0.0 );
				}
				$classes[ $cid ]['member_totals'][ $sid ]['lessons']++;
				$classes[ $cid ]['member_totals'][ $sid ]['amount'] += $amount;

				if ( ! isset( $per_student[ $sid ] ) ) {
					$per_student[ $sid ] = array( 'lessons' => 0, 'lesson_total' => 0.0, 'companies' => array() );
				}
				$per_student[ $sid ]['lessons']++;
				$per_student[ $sid ]['lesson_total'] += $amount;
				if ( '' !== $company ) {
					$per_student[ $sid ]['companies'][ $company ] = true;
				}
			}
		}

		// Names + TBT fees for every student that appears in a share snapshot
		// (fetched directly so archived / since-removed members still resolve).
		$student_rows = self::students_by_ids( array_keys( $per_student ) );

		$name_of = function ( $sid ) use ( $student_rows ) {
			return isset( $student_rows[ $sid ] ) ? $student_rows[ $sid ]->name : ( '#' . $sid );
		};
		$tbt_of = function ( $sid ) use ( $student_rows ) {
			return isset( $student_rows[ $sid ] ) ? (float) $student_rows[ $sid ]->tbt_monthly_fee : 0.0;
		};

		// Which class carries each student's TBT surcharge this month.
		//
		// The surcharge is a flat monthly amount per student, charged once
		// however many classes they attend (§3.2) — so it cannot simply be
		// added to every class the student appears in. It is attributed to the
		// class where they had the most lessons this month; ties go to the
		// first class by name, then by id, so the same month always resolves
		// the same way. Every class row below then bills the lessons plus
		// whatever surcharges landed on it, and the per-student table still
		// shows each student's own surcharge exactly once.
		$tbt_class = array();
		foreach ( array_keys( $per_student ) as $sid ) {
			if ( $tbt_of( $sid ) <= 0 ) {
				continue;
			}
			$best = null;
			foreach ( $classes as $cid => $data ) {
				if ( ! isset( $data['member_totals'][ $sid ] ) ) {
					continue;
				}
				$lessons = (int) $data['member_totals'][ $sid ]['lessons'];
				if ( null === $best
					|| $lessons > $best['lessons']
					|| ( $lessons === $best['lessons'] && strcmp( $data['class_name'], $best['name'] ) < 0 )
					|| ( $lessons === $best['lessons'] && $data['class_name'] === $best['name'] && $cid < $best['id'] )
				) {
					$best = array( 'lessons' => $lessons, 'name' => $data['class_name'], 'id' => $cid );
				}
			}
			if ( $best ) {
				$tbt_class[ $sid ] = $best['id'];
			}
		}

		// Per-class rows with member breakdown.
		$class_rows = array();
		$month_total = 0.0;
		$month_to_bill = 0.0;
		foreach ( $classes as $cid => $data ) {
			$members = array();
			$tbt_total = 0.0;
			foreach ( $data['member_totals'] as $sid => $mt ) {
				$tbt = ( isset( $tbt_class[ $sid ] ) && $tbt_class[ $sid ] === $cid ) ? $tbt_of( $sid ) : 0.0;
				$tbt_total += $tbt;
				$members[] = array(
					'student_id'   => $sid,
					'student_name' => $name_of( $sid ),
					'lessons'      => $mt['lessons'],
					'lessons_amount' => round( $mt['amount'], 2 ),
					'tbt'          => $tbt,
					'total'        => round( $mt['amount'] + $tbt, 2 ),
				);
			}
			usort( $members, function ( $a, $b ) {
				return strcmp( $a['student_name'], $b['student_name'] );
			} );

			$data['class_total'] = round( $data['class_total'], 2 );
			$data['tbt_total'] = round( $tbt_total, 2 );
			$data['to_bill'] = round( $data['class_total'] + $tbt_total, 2 );
			$data['members'] = $members;
			unset( $data['member_totals'] );
			$month_total += $data['class_total'];
			$month_to_bill += $data['to_bill'];
			$class_rows[] = $data;
		}

		usort( $class_rows, function ( $a, $b ) {
			return strcmp( $a['class_name'], $b['class_name'] );
		} );

		// Per-student summary: TBT surcharge added ONCE per month when the
		// student had >=1 lesson, regardless of how many classes they attend.
		$student_rows_out = array();
		$to_bill_total = 0.0;
		foreach ( $per_student as $sid => $ps ) {
			$tbt = $tbt_of( $sid );
			$to_bill = round( $ps['lesson_total'] + $tbt, 2 );
			$company_names = array_keys( $ps['companies'] );
			sort( $company_names );
			$student_rows_out[] = array(
				'student_id'   => $sid,
				'student_name' => $name_of( $sid ),
				'company'      => implode( ', ', $company_names ),
				'lessons'      => $ps['lessons'],
				'lesson_total' => round( $ps['lesson_total'], 2 ),
				'tbt'          => $tbt,
				'to_bill'      => $to_bill,
			);
			$to_bill_total += $to_bill;
		}
		usort( $student_rows_out, function ( $a, $b ) {
			return strcmp( $a['student_name'], $b['student_name'] );
		} );

		return array(
			'classes'       => $class_rows,
			'students'      => $student_rows_out,
			'month_total'   => round( $month_total, 2 ),
			'month_to_bill' => round( $month_to_bill, 2 ),
			'to_bill_total' => round( $to_bill_total, 2 ),
		);
	}

	/**
	 * Fetch student rows keyed by ID.
	 *
	 * @param int[] $ids Student IDs.
	 * @return array id => row object.
	 */
	public static function students_by_ids( $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', (array) $ids ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$table = MMR_DB::table( 'students' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id IN ({$placeholders})", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$map = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row->id ] = $row;
		}
		return $map;
	}

	/* ---------------------------------------------------------------------
	 * Events — the receivables register
	 *
	 * A flat, chronological list of billing documents: what was issued, to
	 * whom, for how much, and whether the money arrived. Amounts are
	 * snapshots (see normalize_event) — they never re-derive from lessons.
	 * ------------------------------------------------------------------ */

	/**
	 * The fixed event type whitelist.
	 *
	 * @return string[]
	 */
	public static function event_types() {
		// `rozliczenie` (2.7) records prepaid lessons drawn down — never money
		// owed, so it has no KSeF / sent / paid and stays out of the totals.
		return array( 'invoice', 'revolut', 'cash', 'rozliczenie' );
	}

	/**
	 * The list's status filter keys.
	 *
	 * @return string[]
	 */
	public static function event_states() {
		return array( 'all', 'draft', 'unpaid', 'paid', 'unsent', 'no_ksef' );
	}

	/**
	 * Source kinds an event's amount may have been taken from.
	 *
	 * @return string[]
	 */
	public static function event_source_kinds() {
		// `credit` (2.10): a prepaid payment's event, source_id = class_credits.id.
		return array( 'class', 'student', 'company', 'credit' );
	}

	/* --- Who: classes + free text -------------------------------------- */

	/**
	 * Class IDs an event was raised for, in class-name order.
	 *
	 * @param int $event_id Event ID.
	 * @return int[]
	 */
	public static function event_class_ids( $event_id ) {
		global $wpdb;
		$ec = MMR_DB::table( 'event_classes' );
		$c = MMR_DB::table( 'classes' );
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT ec.class_id FROM {$ec} ec JOIN {$c} c ON c.id = ec.class_id WHERE ec.event_id = %d ORDER BY c.name ASC",
			$event_id
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Classes of many events at once, so a list screen never runs one query
	 * per row.
	 *
	 * @param int[] $event_ids Event IDs.
	 * @return array event_id => list of [ id, name, settle_method, company ].
	 */
	public static function event_classes_map( $event_ids ) {
		global $wpdb;
		$event_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $event_ids ) ) ) );
		if ( empty( $event_ids ) ) {
			return array();
		}
		$ec = MMR_DB::table( 'event_classes' );
		$c = MMR_DB::table( 'classes' );
		$co = MMR_DB::table( 'companies' );
		$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT ec.event_id, c.id, c.name, c.settle_method, co.name AS company
			 FROM {$ec} ec
			 JOIN {$c} c ON c.id = ec.class_id
			 LEFT JOIN {$co} co ON co.id = c.company_id
			 WHERE ec.event_id IN ({$placeholders})
			 ORDER BY c.name ASC",
			$event_ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$map = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row->event_id ][] = self::class_ref_payload( $row );
		}
		return $map;
	}

	/**
	 * Shape one class as the form and the picker consume it: the name to show,
	 * the company to disambiguate it, and the settle method behind the derived
	 * type — so the user can always see why Type resolved as it did.
	 *
	 * @param object $class Class row (needs id, name, settle_method, and either
	 *                      a company alias or company_id).
	 * @return array
	 */
	public static function class_ref_payload( $class ) {
		$company = '';
		if ( isset( $class->company ) ) {
			$company = (string) $class->company;
		} elseif ( ! empty( $class->company_id ) ) {
			$row = self::company( (int) $class->company_id );
			$company = $row ? $row->name : '';
		}
		return array(
			'id'            => (int) $class->id,
			'name'          => (string) $class->name,
			'company'       => $company,
			'settle_method' => (string) $class->settle_method,
			'type_hint'     => self::event_type_hint( $class->settle_method ),
			'status'        => isset( $class->status ) ? (string) $class->status : '',
		);
	}

	/**
	 * Replace the class set of an event.
	 *
	 * @param int   $event_id  Event ID.
	 * @param int[] $class_ids Verified class IDs.
	 */
	public static function set_event_classes( $event_id, $class_ids ) {
		global $wpdb;
		$ec = MMR_DB::table( 'event_classes' );
		$wpdb->delete( $ec, array( 'event_id' => $event_id ), array( '%d' ) );
		foreach ( array_unique( array_map( 'absint', (array) $class_ids ) ) as $class_id ) {
			if ( ! $class_id ) {
				continue;
			}
			$wpdb->insert( $ec, array( 'event_id' => $event_id, 'class_id' => $class_id ), array( '%d', '%d' ) );
		}
	}

	/**
	 * Derive the event type from the settle methods of the selected classes.
	 *
	 * Resolution succeeds only when every selected class maps to the same
	 * event type. Anything else is reported as unresolved with the offending
	 * class names, so the form can say what is wrong instead of guessing —
	 * a wrong type on a financial record is worse than one extra click.
	 *
	 * @param int[] $class_ids  Class IDs.
	 * @param array $map        Optional id => class row map, to save a query.
	 * @param int   $student_id 2.14: for a member's own event (source_kind
	 *                          `student`), that member — their own settle
	 *                          method, when set, stands in for the class's.
	 * @return array {
	 *     type     => resolved event type, '' when unresolved,
	 *     resolved => bool,
	 *     reason   => ok|none|mixed|unmapped,
	 *     classes  => names behind the reason (conflicting or unmapped),
	 * }
	 */
	public static function derive_event_type( $class_ids, $map = null, $student_id = 0 ) {
		$class_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $class_ids ) ) ) );
		if ( empty( $class_ids ) ) {
			return array( 'type' => '', 'resolved' => false, 'reason' => 'none', 'classes' => array() );
		}
		if ( null === $map ) {
			$map = self::classes_by_ids( $class_ids );
		}
		$student_id = (int) $student_id;
		$member_billing = $student_id ? self::member_billing( $class_ids ) : array();

		$hints = array();
		$unmapped = array();
		foreach ( $class_ids as $class_id ) {
			if ( ! isset( $map[ $class_id ] ) ) {
				continue;
			}
			$class = $map[ $class_id ];
			$method = $class->settle_method;
			if ( isset( $member_billing[ $class_id ][ $student_id ] ) ) {
				$method = self::effective_member_method( $method, $member_billing[ $class_id ][ $student_id ]['settle_method'] );
			}
			$hint = self::event_type_hint( $method );
			if ( '' === $hint ) {
				$unmapped[] = $class->name;
				continue;
			}
			$hints[ $hint ][] = $class->name;
		}

		if ( $unmapped ) {
			return array( 'type' => '', 'resolved' => false, 'reason' => 'unmapped', 'classes' => $unmapped );
		}
		if ( count( $hints ) > 1 ) {
			$conflicting = array();
			foreach ( $hints as $names ) {
				$conflicting = array_merge( $conflicting, $names );
			}
			return array( 'type' => '', 'resolved' => false, 'reason' => 'mixed', 'classes' => $conflicting );
		}
		if ( 1 === count( $hints ) ) {
			$type = key( $hints );
			return array( 'type' => $type, 'resolved' => true, 'reason' => 'ok', 'classes' => array() );
		}
		return array( 'type' => '', 'resolved' => false, 'reason' => 'none', 'classes' => array() );
	}

	/**
	 * The readable "who" written to `payer_label`: every selected class, then
	 * the free-text remainder. Kept because the whole register — search, sort,
	 * export, the list column — reads that one column, and a snapshot records
	 * who was billed rather than who the class is called today.
	 *
	 * @param string[] $names    Class names.
	 * @param string   $who_text Free-text remainder.
	 * @return string
	 */
	public static function compose_payer_label( $names, $who_text ) {
		$parts = array_filter( array_map( 'trim', (array) $names ) );
		$who_text = trim( (string) $who_text );
		if ( '' !== $who_text ) {
			$parts[] = $who_text;
		}
		$label = implode( ', ', $parts );
		// The column is VARCHAR(190); truncate rather than let MySQL do it.
		return ( function_exists( 'mb_substr' ) && mb_strlen( $label ) > 190 ) ? mb_substr( $label, 0, 190 ) : $label;
	}

	/**
	 * Turn posted class references into the fields the validator stores.
	 *
	 * Orphan IDs are discarded, never saved. Where derivation succeeds the
	 * resolved type replaces whatever the client posted — the client value is
	 * a display convenience, not an input.
	 *
	 * @param array $data Raw fields including `class_ids` and `who_text`.
	 * @return array Same data with class_ids verified, payer_label composed and
	 *               type overwritten when it could be derived.
	 */
	public static function resolve_event_who( $data ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $data['class_ids'] ) ) ) );
		$map = self::classes_by_ids( $ids );

		$verified = array();
		$names = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $map[ $id ] ) ) {
				continue; // Unknown class — drop it rather than store a dangling ID.
			}
			$verified[] = $id;
			$names[] = $map[ $id ]->name;
		}

		$data['class_ids'] = $verified;
		$data['payer_label'] = self::compose_payer_label( $names, isset( $data['who_text'] ) ? $data['who_text'] : '' );

		// A prepaid payment's event (2.10) keeps the type it was given — the
		// class's prepay method — and never takes the rozliczenie its class
		// derives: the payment is money paid, not lessons drawn down.
		$source_kind = isset( $data['source_kind'] ) ? strtolower( trim( (string) $data['source_kind'] ) ) : '';
		if ( 'credit' === $source_kind ) {
			return $data;
		}

		// A member's own event (2.14) takes the member's own settle method.
		$member_id = ( 'student' === $source_kind && ! empty( $data['source_id'] ) ) ? (int) $data['source_id'] : 0;
		$derived = self::derive_event_type( $verified, $map, $member_id );
		if ( $derived['resolved'] ) {
			$data['type'] = $derived['type'];
		}
		return $data;
	}

	/**
	 * The single validator every write path runs through: the POST handler,
	 * the AJAX flag toggle and the importer all call it, so their rules can
	 * never drift apart.
	 *
	 * Who and type are resolved before this runs (see resolve_event_who(),
	 * called by save_event whenever the caller passes class references), so
	 * everything below sees an already-derived `type` and `payer_label`.
	 *
	 * Enforced here, not in the UI:
	 * - `ksef` is an invoice-only fact — any other type forces it to 0;
	 * - a paid event always has a payment date (today when none is given);
	 * - an unpaid event never has one;
	 * - `rozliczenie` is never money owed: ksef, sent and paid are forced to 0;
	 * - auto-issue: a document number, or Sent / Paid ticked, clears `is_draft`
	 *   — typing the invoice number in Events is the act of issuing a draft.
	 *
	 * @param array $data Raw fields from any source.
	 * @return array Normalised row ready for the database.
	 */
	public static function normalize_event( $data ) {
		$type = isset( $data['type'] ) ? strtolower( trim( (string) $data['type'] ) ) : '';
		if ( ! in_array( $type, self::event_types(), true ) ) {
			$type = 'invoice';
		}

		$issue_date = isset( $data['issue_date'] ) ? trim( (string) $data['issue_date'] ) : '';
		if ( ! mmr_valid_date( $issue_date ) ) {
			$issue_date = current_time( 'Y-m-d' );
		}

		$is_rozliczenie = ( 'rozliczenie' === $type );
		$paid = ( $is_rozliczenie || empty( $data['paid'] ) ) ? 0 : 1;
		$sent = ( $is_rozliczenie || empty( $data['sent'] ) ) ? 0 : 1;
		$paid_date = isset( $data['paid_date'] ) ? trim( (string) $data['paid_date'] ) : '';
		if ( ! mmr_valid_date( $paid_date ) ) {
			$paid_date = '';
		}
		if ( $paid ) {
			if ( '' === $paid_date ) {
				$paid_date = current_time( 'Y-m-d' );
			}
		} else {
			// A payment date on an unpaid row is nonsense.
			$paid_date = null;
		}

		$source_kind = isset( $data['source_kind'] ) ? strtolower( trim( (string) $data['source_kind'] ) ) : '';
		if ( ! in_array( $source_kind, self::event_source_kinds(), true ) ) {
			$source_kind = '';
		}
		$source_period = isset( $data['source_period'] ) ? mmr_sanitize_period( $data['source_period'] ) : null;
		$source_id = isset( $data['source_id'] ) ? (int) $data['source_id'] : 0;
		if ( '' === $source_kind ) {
			$source_id = 0;
			$source_period = null;
		}

		$doc_number = isset( $data['doc_number'] ) ? sanitize_text_field( (string) $data['doc_number'] ) : '';

		// Drafts (2.7): only the Settlement page creates them; every other
		// writer either omits the flag (a real document) or replays the stored
		// row. The auto-issue rule runs last so it applies to every source.
		$is_draft = empty( $data['is_draft'] ) ? 0 : 1;
		if ( '' !== trim( $doc_number ) || $sent || $paid ) {
			$is_draft = 0;
		}

		// Drift baseline: NULL means "never checked" and must stay NULL — never
		// coerce it to 0.00, which would flag every manual event as drifted.
		$lines_total = null;
		if ( isset( $data['lines_total'] ) && '' !== $data['lines_total'] ) {
			$lines_total = number_format( mmr_sanitize_money( $data['lines_total'] ), 2, '.', '' );
		}

		return array(
			'type'          => $type,
			'doc_number'    => $doc_number,
			'issue_date'    => $issue_date,
			'payer_label'   => isset( $data['payer_label'] ) ? sanitize_text_field( (string) $data['payer_label'] ) : '',
			'who_text'      => isset( $data['who_text'] ) ? sanitize_text_field( (string) $data['who_text'] ) : '',
			'amount'        => isset( $data['amount'] ) ? mmr_sanitize_money( $data['amount'] ) : 0.0,
			'ksef'          => ( 'invoice' === $type && ! empty( $data['ksef'] ) ) ? 1 : 0,
			'sent'          => $sent,
			'paid'          => $paid,
			'paid_date'     => $paid_date,
			'notes'         => isset( $data['notes'] ) ? sanitize_textarea_field( (string) $data['notes'] ) : '',
			'source_kind'   => '' === $source_kind ? null : $source_kind,
			'source_id'     => $source_id ? $source_id : null,
			'source_period' => $source_period,
			'is_draft'      => $is_draft,
			'lines_total'   => $lines_total,
		);
	}

	/**
	 * Build the shared WHERE clause for the events list and its totals, so a
	 * chip can never be scoped differently from the rows below it.
	 *
	 * @param array $args year, type, state, search, and exclude_non_receivables
	 *                    (totals only: drop drafts and rozliczenie, which are
	 *                    never money issued or owed — the list still shows them).
	 * @return array [ where sql, params ]
	 */
	protected static function event_where( $args ) {
		global $wpdb;

		$where = '1=1';
		$params = array();

		$year = isset( $args['year'] ) ? (int) $args['year'] : 0;
		if ( $year > 0 ) {
			$where .= ' AND YEAR(issue_date) = %d';
			$params[] = $year;
		}

		$type = isset( $args['type'] ) ? (string) $args['type'] : '';
		if ( in_array( $type, self::event_types(), true ) ) {
			$where .= ' AND type = %s';
			$params[] = $type;
		}

		if ( ! empty( $args['exclude_non_receivables'] ) ) {
			$where .= " AND is_draft = 0 AND type <> 'rozliczenie'";
		}

		$state = isset( $args['state'] ) ? (string) $args['state'] : 'all';
		switch ( $state ) {
			case 'draft':
				$where .= ' AND is_draft = 1';
				break;
			case 'unpaid':
				// A draft is not unpaid yet; a rozliczenie is never unpaid.
				$where .= " AND paid = 0 AND is_draft = 0 AND type <> 'rozliczenie'";
				break;
			case 'paid':
				$where .= ' AND paid = 1';
				break;
			case 'unsent':
				$where .= " AND sent = 0 AND is_draft = 0 AND type <> 'rozliczenie'";
				break;
			case 'no_ksef':
				$where .= " AND type = 'invoice' AND ksef = 0";
				break;
		}

		if ( ! empty( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			// The label is a snapshot, so a class renamed after the document
			// was issued would stop matching: the third clause matches an
			// event when ANY of its classes matches under its current name.
			$ec = MMR_DB::table( 'event_classes' );
			$c = MMR_DB::table( 'classes' );
			$where .= " AND (payer_label LIKE %s OR doc_number LIKE %s"
				. " OR id IN (SELECT ec.event_id FROM {$ec} ec JOIN {$c} c ON c.id = ec.class_id WHERE c.name LIKE %s))";
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		return array( $where, $params );
	}

	/**
	 * Fetch events.
	 *
	 * @param array $args year, type, state, search, orderby, order.
	 * @return array
	 */
	public static function events( $args = array() ) {
		global $wpdb;
		$table = MMR_DB::table( 'events' );
		list( $where, $params ) = self::event_where( $args );

		// Newest first by default: the working end of this register is the
		// recent unpaid rows.
		$columns = array( 'issue_date', 'payer_label', 'amount' );
		$orderby = isset( $args['orderby'] ) ? (string) $args['orderby'] : '';
		if ( in_array( $orderby, $columns, true ) ) {
			$order = ( isset( $args['order'] ) && 'asc' === strtolower( (string) $args['order'] ) ) ? 'ASC' : 'DESC';
			$order_sql = $orderby . ' ' . $order . ', id DESC';
		} else {
			$order_sql = 'issue_date DESC, id DESC';
		}

		// $where carries placeholders only; $order_sql is built from the
		// whitelist above.
		$sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY {$order_sql}";
		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Single event.
	 *
	 * @param int $id Event ID.
	 * @return object|null
	 */
	public static function event( $id ) {
		global $wpdb;
		$table = MMR_DB::table( 'events' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Insert / update an event. Every field passes through normalize_event().
	 *
	 * Pass `class_ids` to set the event's classes; the label and the type are
	 * then derived from them and the link rows rewritten. Omit the key
	 * entirely — as the flag toggle does, replaying a stored row — and the
	 * existing classes are left exactly as they are.
	 *
	 * @param array $data Raw fields.
	 * @param int   $id   Existing ID or 0.
	 * @return int Event ID.
	 */
	public static function save_event( $data, $id = 0 ) {
		global $wpdb;
		$table = MMR_DB::table( 'events' );
		$now = current_time( 'mysql' );

		$class_ids = null;
		if ( isset( $data['class_ids'] ) ) {
			$data = self::resolve_event_who( $data );
			$class_ids = $data['class_ids'];
		}

		$row = self::normalize_event( $data );
		$row['updated_at'] = $now;
		// Positional, in normalize_event()'s key order, then updated_at.
		// `lines_total` is %s so a NULL stays NULL (wpdb writes NULL for null
		// values whatever the format) rather than becoming 0.00.
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%f', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s' );

		if ( $id ) {
			$wpdb->update( $table, $row, array( 'id' => $id ), $formats, array( '%d' ) );
		} else {
			$row['created_at'] = $now;
			$formats[] = '%s';
			$wpdb->insert( $table, $row, $formats );
			$id = (int) $wpdb->insert_id;
		}

		if ( null !== $class_ids && $id ) {
			self::set_event_classes( $id, $class_ids );
		}
		return $id;
	}

	/**
	 * Delete an event. Unlike students and classes an event is a record of a
	 * single document, and a wrong row must not linger inside a financial
	 * total — so this is a real delete, not an archive.
	 *
	 * @param int $id Event ID.
	 */
	public static function delete_event( $id ) {
		global $wpdb;
		$wpdb->delete( MMR_DB::table( 'event_classes' ), array( 'event_id' => $id ), array( '%d' ) );
		$wpdb->delete( MMR_DB::table( 'events' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Flip one of the three inline flags, re-running the shared validator so
	 * the ksef / paid_date rules apply exactly as they do on a form save.
	 *
	 * @param int    $id    Event ID.
	 * @param string $flag  ksef|sent|paid.
	 * @param int    $value 0|1.
	 * @return object|null The updated row, or null when the event is unknown.
	 */
	public static function set_event_flag( $id, $flag, $value ) {
		if ( ! in_array( $flag, array( 'ksef', 'sent', 'paid' ), true ) ) {
			return null;
		}
		$event = self::event( $id );
		if ( ! $event ) {
			return null;
		}
		$data = (array) $event;
		$data[ $flag ] = $value ? 1 : 0;
		self::save_event( $data, (int) $event->id );
		return self::event( $id );
	}

	/**
	 * Issued / received / outstanding for a filter set, in one grouped query.
	 *
	 * @param array $args Same filter args as events().
	 * @return array issued, received, outstanding.
	 */
	public static function event_totals( $args = array() ) {
		global $wpdb;
		$table = MMR_DB::table( 'events' );
		// Drafts and rozliczenie are listed but never counted as issued/owed.
		$args['exclude_non_receivables'] = true;
		list( $where, $params ) = self::event_where( $args );

		$sql = "SELECT paid, COALESCE(SUM(amount),0) AS total FROM {$table} WHERE {$where} GROUP BY paid";
		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL

		$received = 0.0;
		$outstanding = 0.0;
		foreach ( $rows as $row ) {
			if ( (int) $row->paid ) {
				$received += (float) $row->total;
			} else {
				$outstanding += (float) $row->total;
			}
		}
		return array(
			'issued'      => round( $received + $outstanding, 2 ),
			'received'    => round( $received, 2 ),
			'outstanding' => round( $outstanding, 2 ),
		);
	}

	/**
	 * Years that have at least one event, newest first.
	 *
	 * @return int[]
	 */
	public static function event_years() {
		global $wpdb;
		$table = MMR_DB::table( 'events' );
		$years = $wpdb->get_col( "SELECT DISTINCT YEAR(issue_date) FROM {$table} ORDER BY 1 DESC" ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( 'intval', (array) $years );
	}

	/* --- Amount picker -------------------------------------------------- */

	/**
	 * Map a class settle_method onto an event type, case-insensitively.
	 * `settle_method` is free text with a datalist, not an enum, so this is
	 * the one place that decides what a method means — the Who field's type
	 * derivation and the amount picker both go through it.
	 *
	 * @param string $method Free-text settle method.
	 * @return string invoice|revolut|cash|rozliczenie, or '' when it does not map.
	 */
	public static function event_type_hint( $method ) {
		$method = strtolower( trim( (string) $method ) );
		if ( '' === $method ) {
			return '';
		}
		if ( false !== strpos( $method, 'invoice' ) ) {
			return 'invoice';
		}
		if ( false !== strpos( $method, 'revolut' ) ) {
			return 'revolut';
		}
		if ( false !== strpos( $method, 'cash' ) || false !== strpos( $method, 'gotówka' ) ) {
			return 'cash';
		}
		if ( false !== strpos( $method, 'rozlicz' ) ) {
			return 'rozliczenie';
		}
		return '';
	}

	/**
	 * Events already recorded against a source for a period, keyed
	 * `kind|id` — one query, so the picker can flag a possible double-bill.
	 *
	 * @param string $period Y-m.
	 * @return array
	 */
	protected static function events_by_source( $period ) {
		global $wpdb;
		$table = MMR_DB::table( 'events' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT source_kind, source_id, COALESCE(SUM(amount),0) AS total, MAX(issue_date) AS last_date
			 FROM {$table}
			 WHERE source_period = %s AND source_kind IS NOT NULL
			 GROUP BY source_kind, source_id",
			$period
		) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$map = array();
		foreach ( $rows as $row ) {
			$map[ $row->source_kind . '|' . (int) $row->source_id ] = $row;
		}
		return $map;
	}

	/**
	 * Build one picker entry, attaching the already-billed hint when the same
	 * source has already produced an event for the period.
	 *
	 * @param string $kind   class|student|company.
	 * @param int    $id     Source ID.
	 * @param string $label  Payer label.
	 * @param float  $amount Suggested amount.
	 * @param string $detail Human explanation of the figure.
	 * @param string $hint   Type hint or ''.
	 * @param array  $billed Map from events_by_source().
	 * @param string $method Settle method behind the hint, for the class chip.
	 * @return array
	 */
	protected static function event_suggestion( $kind, $id, $label, $amount, $detail, $hint, $billed, $method = '' ) {
		$key = $kind . '|' . (int) $id;
		$already = isset( $billed[ $key ] ) ? $billed[ $key ] : null;
		return array(
			'kind'           => $kind,
			'id'             => (int) $id,
			'label'          => $label,
			'amount'         => round( (float) $amount, 2 ),
			'amount_display' => mmr_money( $amount ),
			'detail'         => $detail,
			'type_hint'      => $hint,
			'settle_method'  => (string) $method,
			'billed'         => (bool) $already,
			// A hint, never a block: splitting one settlement across several
			// documents is normal and must stay frictionless.
			'billed_note'    => $already
				? sprintf(
					/* translators: 1: amount already billed, 2: date of the last event. */
					__( 'already billed — %1$s on %2$s', 'mm-register' ),
					mmr_money( $already->total ),
					mmr_date_label( $already->last_date )
				)
				: '',
		);
	}

	/**
	 * Billing suggestions for a month, in three groups, so no number is ever
	 * retyped from the Settlement page into an event.
	 *
	 * Reads MMR_Data::settlement() without altering it; company entries are
	 * built by grouping that report's classes by their company name.
	 *
	 * @param string $period Y-m.
	 * @return array classes, students, companies.
	 */
	public static function event_suggestions( $period ) {
		$period = mmr_sanitize_period( $period );
		$out = array( 'classes' => array(), 'students' => array(), 'companies' => array() );
		if ( ! $period ) {
			return $out;
		}

		$report = self::settlement( $period );
		$billed = self::events_by_source( $period );

		// Classes — the class is what gets invoiced, so the suggestion is what
		// that class is owed for the month: its lessons plus the TBT
		// surcharges attributed to it. The detail names the surcharge, so the
		// figure is never a number the lesson rates alone cannot explain.
		$companies = array();
		foreach ( $report['classes'] as $row ) {
			$fee_parts = array();
			foreach ( $row['fees_used'] as $fee => $count ) {
				$fee_parts[] = mmr_money( $fee ) . ' ×' . $count;
			}
			$detail = sprintf(
				/* translators: 1: lesson count, 2: rates used, e.g. "200,00 zł ×11". */
				_n( '%1$s lesson · %2$s', '%1$s lessons · %2$s', (int) $row['lesson_count'], 'mm-register' ),
				number_format_i18n( (int) $row['lesson_count'] ),
				implode( ', ', $fee_parts )
			);
			if ( $row['tbt_total'] > 0 ) {
				/* translators: %s: TBT monthly surcharge. */
				$detail .= ' · ' . sprintf( __( 'TBT %s', 'mm-register' ), mmr_money( $row['tbt_total'] ) );
			}
			$hint = self::event_type_hint( $row['settle_method'] );

			if ( $row['to_bill'] > 0 ) {
				$out['classes'][] = self::event_suggestion( 'class', $row['class_id'], $row['class_name'], $row['to_bill'], $detail, $hint, $billed, (string) $row['settle_method'] );
			}

			$company = trim( (string) $row['company'] );
			if ( '' === $company ) {
				continue;
			}
			if ( ! isset( $companies[ $company ] ) ) {
				$companies[ $company ] = array( 'total' => 0.0, 'classes' => array(), 'hints' => array() );
			}
			$companies[ $company ]['total'] += (float) $row['to_bill'];
			$companies[ $company ]['classes'][] = $row['class_name'] . ' (' . mmr_money( $row['to_bill'] ) . ')';
			$companies[ $company ]['hints'][ $hint ] = true;
		}

		// Students — lesson shares plus the TBT surcharge, added once a month.
		foreach ( $report['students'] as $row ) {
			if ( $row['to_bill'] <= 0 ) {
				continue;
			}
			$detail = sprintf(
				/* translators: 1: lesson count, 2: lesson total. */
				_n( '%1$s lesson · %2$s', '%1$s lessons · %2$s', (int) $row['lessons'], 'mm-register' ),
				number_format_i18n( (int) $row['lessons'] ),
				mmr_money( $row['lesson_total'] )
			);
			if ( $row['tbt'] > 0 ) {
				/* translators: %s: TBT monthly surcharge. */
				$detail .= ' · ' . sprintf( __( 'TBT %s', 'mm-register' ), mmr_money( $row['tbt'] ) );
			}
			$out['students'][] = self::event_suggestion( 'student', $row['student_id'], $row['student_name'], $row['to_bill'], $detail, '', $billed );
		}

		// Companies — Σ of their classes this month. The detail names the
		// classes rolled up, so a company suggestion is never an opaque number.
		foreach ( $companies as $name => $data ) {
			if ( $data['total'] <= 0 ) {
				continue;
			}
			$company = self::company_by_name( $name );
			// A type hint only survives when every rolled-up class agrees.
			$hints = array_keys( $data['hints'] );
			$hint = ( 1 === count( $hints ) && '' !== $hints[0] ) ? $hints[0] : '';
			$out['companies'][] = self::event_suggestion(
				'company',
				$company ? (int) $company->id : 0,
				$name,
				$data['total'],
				implode( ', ', $data['classes'] ),
				$hint,
				$billed
			);
		}

		foreach ( $out as $group => $entries ) {
			usort( $entries, function ( $a, $b ) {
				return strcmp( $a['label'], $b['label'] );
			} );
			$out[ $group ] = $entries;
		}
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Drafts from Settlement (2.7)
	 *
	 * A *billable line* is the smallest thing one payer pays for in a month:
	 * normally a whole class, or one member of a class with "Members pay
	 * separately" ticked. Line amounts are read from settlement() — never
	 * recomputed here. An event *covers* a line when its source_period is the
	 * month and its classes / source say so (see line_keys_for_event()).
	 *
	 * "One event per line" is a rule of this automation only: nothing in the
	 * schema or the Events form stops a second event covering the same line,
	 * so splitting one month across several documents keeps working.
	 * ------------------------------------------------------------------ */

	/**
	 * Billable lines of a month, in the settlement table's order.
	 *
	 * @param string     $period Y-m.
	 * @param array|null $report settlement() output, when the caller has it.
	 * @return array List of line arrays (see the 2.7 spec §2.4 for the keys).
	 */
	public static function billable_lines( $period, $report = null ) {
		$period = mmr_sanitize_period( $period );
		if ( ! $period ) {
			return array();
		}
		if ( null === $report ) {
			$report = self::settlement( $period );
		}

		// settlement() carries the company name only; the payer key needs the ID.
		$class_rows = self::classes_by_ids( wp_list_pluck( $report['classes'], 'class_id' ) );
		// Members' own settle method / company (2.14), per-member classes only.
		$member_billing = self::member_billing( wp_list_pluck( $report['classes'], 'class_id' ) );

		$lines = array();
		foreach ( $report['classes'] as $row ) {
			$cid = (int) $row['class_id'];
			$company_id = ( isset( $class_rows[ $cid ] ) && ! empty( $class_rows[ $cid ]->company_id ) ) ? (int) $class_rows[ $cid ]->company_id : 0;
			$type = self::event_type_hint( $row['settle_method'] );
			$base = array(
				'period'        => $period,
				'class_id'      => $cid,
				'class_name'    => (string) $row['class_name'],
				'company_id'    => $company_id,
				'company'       => (string) $row['company'],
				'settle_method' => (string) $row['settle_method'],
				'type'          => $type,
			);

			// 2.16: two companies split the class 50/50 — one line each.
			$split = isset( $class_rows[ $cid ] ) ? self::company_split( $class_rows[ $cid ] ) : array();
			if ( $split ) {
				$company_names = self::company_names();
				// Money in grosze; an odd grosz goes to the first company.
				$total = (int) round( (float) $row['to_bill'] * 100 );
				$halves = array( $total - intdiv( $total, 2 ), intdiv( $total, 2 ) );
				foreach ( $split as $i => $split_company ) {
					$name = isset( $company_names[ $split_company ] ) ? (string) $company_names[ $split_company ] : '#' . $split_company;
					$line = array_merge( $base, array(
						'key'          => $cid . '@' . $split_company,
						'student_id'   => 0,
						'split'        => true,
						'company_id'   => $split_company,
						'company'      => $name,
						'name'         => $name,
						'payer_key'    => 'company:' . $split_company,
						'amount'       => $halves[ $i ] / 100,
						'lesson_count' => (int) $row['lesson_count'],
					) );
					$line['ineligible_reason'] = self::line_ineligible_reason( $line );
					$lines[] = $line;
				}
				continue;
			}

			$per_member = ! empty( $row['pay_per_member'] ) && count( $row['members'] ) >= 2;
			if ( ! $per_member ) {
				$line = array_merge( $base, array(
					'key'          => (string) $cid,
					'student_id'   => 0,
					'name'         => (string) $row['class_name'],
					'payer_key'    => $company_id ? 'company:' . $company_id : 'class:' . $cid,
					'amount'       => round( (float) $row['to_bill'], 2 ),
					'lesson_count' => (int) $row['lesson_count'],
				) );
				$line['ineligible_reason'] = self::line_ineligible_reason( $line );
				$lines[] = $line;
				continue;
			}

			foreach ( $row['members'] as $member ) {
				$sid = (int) $member['student_id'];
				$member_base = $base;
				// 2.14: a member's own settle method and company replace the
				// class's on their line only. Not for rozliczenie (prepaid
				// credit) — that bookkeeping follows the class's method, so
				// neither side of it is overridden here.
				$own = isset( $member_billing[ $cid ][ $sid ] ) ? $member_billing[ $cid ][ $sid ] : null;
				if ( $own && 'rozliczenie' !== $type ) {
					$member_base['settle_method'] = self::effective_member_method( $base['settle_method'], $own['settle_method'] );
					$member_base['type'] = self::event_type_hint( $member_base['settle_method'] );
					if ( $own['company_id'] ) {
						$member_base['company_id'] = $own['company_id'];
						$member_base['company'] = $own['company'];
					}
				}
				$line = array_merge( $member_base, array(
					'key'          => $cid . ':' . $sid,
					'student_id'   => $sid,
					'name'         => (string) $member['student_name'],
					'payer_key'    => 'student:' . $sid,
					'amount'       => round( (float) $member['total'], 2 ),
					'lesson_count' => (int) $member['lessons'],
					// True when this member pays differently from the class.
					'own_method'   => $member_base['settle_method'] !== $base['settle_method'],
					'own_company'  => $member_base['company_id'] !== $base['company_id'],
				) );
				$line['ineligible_reason'] = self::line_ineligible_reason( $line );
				$lines[] = $line;
			}
		}
		return $lines;
	}

	/**
	 * The two companies of a class split 50/50 (2.16), or [] when it has one
	 * payer. Not for a class billed per member (each member is the payer) or
	 * a rozliczenie one (prepaid credit follows the class). The same test
	 * decides the lines (billable_lines) and what an event covers
	 * (line_keys_for_event), so the two never disagree.
	 *
	 * @param object $class Class row.
	 * @return int[] [ company_id, company2_id ] or [].
	 */
	public static function company_split( $class ) {
		$first = empty( $class->company_id ) ? 0 : (int) $class->company_id;
		$second = empty( $class->company2_id ) ? 0 : (int) $class->company2_id;
		if ( ! $first || ! $second || $first === $second
			|| ! empty( $class->pay_per_member )
			|| 'rozliczenie' === self::event_type_hint( $class->settle_method )
		) {
			return array();
		}
		return array( $first, $second );
	}

	/**
	 * Why a line cannot be drafted, or '' when it can.
	 *
	 * @param array $line Billable line.
	 * @return string
	 */
	protected static function line_ineligible_reason( $line ) {
		if ( '' === $line['type'] ) {
			/* translators: %s: the class's settle method as typed. */
			return sprintf( __( 'Settle method "%s" isn\'t recognised.', 'mm-register' ), $line['settle_method'] );
		}
		// KSeF needs a company; a member line bills the student, not a company.
		if ( 'invoice' === $line['type'] && 0 === (int) $line['student_id'] && ! $line['company_id'] ) {
			return __( 'No company on this class — set one before invoicing.', 'mm-register' );
		}
		if ( $line['amount'] <= 0 ) {
			return __( 'Nothing to bill.', 'mm-register' );
		}
		return '';
	}

	/**
	 * Line keys an event covers, from its source and its classes.
	 *
	 * - source_kind `student` → the member lines "{class}:{student}";
	 * - source_kind `class` / `company` → the class lines "{class}";
	 * - a class split between two companies (2.16) → "{class}@{company}":
	 *   a `company` event covers its own company's half; any other event
	 *   for the class (a whole-class one from before the split) covers both.
	 * Events without a source cover nothing (they are invisible here).
	 *
	 * @param object     $event      Event row.
	 * @param array      $class_list Its classes (event_classes_map() entries).
	 * @param array|null $class_rows id => class row, when the caller has them.
	 * @return string[]
	 */
	public static function line_keys_for_event( $event, $class_list, $class_rows = null ) {
		$keys = array();
		$kind = (string) $event->source_kind;
		if ( null === $class_rows && ( 'class' === $kind || 'company' === $kind ) ) {
			$class_rows = self::classes_by_ids( wp_list_pluck( (array) $class_list, 'id' ) );
		}
		foreach ( (array) $class_list as $class ) {
			$cid = (int) $class['id'];
			if ( 'student' === $kind ) {
				$keys[] = $cid . ':' . (int) $event->source_id;
			} elseif ( 'class' === $kind || 'company' === $kind ) {
				$split = isset( $class_rows[ $cid ] ) ? self::company_split( $class_rows[ $cid ] ) : array();
				if ( ! $split ) {
					$keys[] = (string) $cid;
				} elseif ( 'company' === $kind && in_array( (int) $event->source_id, $split, true ) ) {
					$keys[] = $cid . '@' . (int) $event->source_id;
				} else {
					foreach ( $split as $split_company ) {
						$keys[] = $cid . '@' . $split_company;
					}
				}
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Coverage for a month: line_key => events covering it, oldest first.
	 * Each event row gets `line_keys` (every line it covers) attached.
	 *
	 * @param string $period Y-m.
	 * @return array
	 */
	public static function events_for_period( $period ) {
		global $wpdb;
		$period = mmr_sanitize_period( $period );
		if ( ! $period ) {
			return array();
		}
		$table = MMR_DB::table( 'events' );
		$events = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE source_period = %s ORDER BY id ASC",
			$period
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( empty( $events ) ) {
			return array();
		}
		$classes = self::event_classes_map( wp_list_pluck( $events, 'id' ) );
		// Class rows once for every event (the 2.16 company split needs them).
		$class_ids = array();
		foreach ( $classes as $list ) {
			$class_ids = array_merge( $class_ids, wp_list_pluck( $list, 'id' ) );
		}
		$class_rows = self::classes_by_ids( $class_ids );

		$map = array();
		foreach ( $events as $event ) {
			$list = isset( $classes[ (int) $event->id ] ) ? $classes[ (int) $event->id ] : array();
			$event->line_keys = self::line_keys_for_event( $event, $list, $class_rows );
			foreach ( $event->line_keys as $key ) {
				$map[ $key ][] = $event;
			}
		}
		return $map;
	}

	/**
	 * Create one draft event for a set of lines of one month.
	 *
	 * Validated here, never trusting the client: every key must be a current,
	 * eligible, uncovered line, and all lines must share one type and payer.
	 *
	 * @param string   $period Y-m.
	 * @param string[] $keys   Line keys.
	 * @return int|WP_Error New event ID.
	 */
	public static function create_event_from_lines( $period, $keys ) {
		$period = mmr_sanitize_period( $period );
		$keys = array_values( array_unique( array_filter( array_map( 'strval', (array) $keys ) ) ) );
		if ( ! $period || empty( $keys ) ) {
			return new WP_Error( 'mmr_no_lines', __( 'Select at least one line.', 'mm-register' ) );
		}

		$by_key = array();
		foreach ( self::billable_lines( $period ) as $line ) {
			$by_key[ $line['key'] ] = $line;
		}
		$coverage = self::events_for_period( $period );

		foreach ( $keys as $key ) {
			if ( ! isset( $by_key[ $key ] ) ) {
				return new WP_Error( 'mmr_unknown_line', __( 'One of the selected lines is no longer in this month\'s settlement. Reload the page and try again.', 'mm-register' ) );
			}
		}

		// Walk the lines in settlement order (not click order), so the classes
		// and the composed payer label always read the same way.
		$lines = array();
		foreach ( $by_key as $key => $line ) {
			if ( ! in_array( (string) $key, $keys, true ) ) {
				continue;
			}
			if ( '' !== $line['ineligible_reason'] ) {
				return new WP_Error( 'mmr_ineligible', $line['name'] . ': ' . $line['ineligible_reason'] );
			}
			if ( ! empty( $coverage[ $key ] ) ) {
				/* translators: %s: line name. */
				return new WP_Error( 'mmr_covered', sprintf( __( '%s already has an event this month.', 'mm-register' ), $line['name'] ) );
			}
			$lines[] = $line;
		}

		$types = array_unique( wp_list_pluck( $lines, 'type' ) );
		if ( count( $types ) > 1 ) {
			return new WP_Error( 'mmr_mixed_type', __( 'Different settle methods can\'t share one event.', 'mm-register' ) );
		}
		$payers = array_unique( wp_list_pluck( $lines, 'payer_key' ) );
		if ( count( $payers ) > 1 ) {
			return new WP_Error( 'mmr_mixed_payer', __( 'Different payers can\'t share one event.', 'mm-register' ) );
		}

		$first = $lines[0];
		$class_ids = array_values( array_unique( array_map( 'intval', wp_list_pluck( $lines, 'class_id' ) ) ) );
		$total = 0.0;
		foreach ( $lines as $line ) {
			$total += (float) $line['amount'];
		}
		$total = round( $total, 2 );

		if ( $first['student_id'] ) {
			$source_kind = 'student';
			$source_id = (int) $first['student_id'];
		} elseif ( 1 === count( $lines ) && empty( $first['split'] ) ) {
			$source_kind = 'class';
			$source_id = (int) $first['class_id'];
		} else {
			// Several class lines with one payer key share one company; a
			// company's half of a split class (2.16) is a company event too —
			// the company is what tells the two halves apart.
			$source_kind = 'company';
			$source_id = (int) $first['company_id'];
		}

		$who_text = '';
		if ( $first['student_id'] ) {
			$who_text = $first['name'];
			// A member with their own company (2.14): name it too, so the
			// register says who is invoiced and bank matching sees the name.
			if ( ! empty( $first['own_company'] ) && '' !== $first['company'] ) {
				$who_text .= ' · ' . $first['company'];
			}
		} elseif ( in_array( true, wp_list_pluck( $lines, 'split' ), true ) ) {
			// 2.16: name the company, so "AWP32PH, Firma X" says which half.
			$who_text = $first['company'];
		}

		$id = self::save_event( array(
			'type'          => $first['type'],
			'issue_date'    => current_time( 'Y-m-d' ),
			'class_ids'     => $class_ids,
			'who_text'      => $who_text,
			'amount'        => $total,
			'lines_total'   => $total,
			'source_period' => $period,
			'source_kind'   => $source_kind,
			'source_id'     => $source_id,
			'is_draft'      => 1,
			'notes'         => '',
		) );
		if ( ! $id ) {
			return new WP_Error( 'mmr_save_failed', __( 'The event could not be saved.', 'mm-register' ) );
		}
		return $id;
	}

	/**
	 * Load an event and refuse unless it is a draft.
	 *
	 * @param int $id Event ID.
	 * @return object|WP_Error
	 */
	protected static function draft_or_error( $id ) {
		$event = self::event( (int) $id );
		if ( ! $event ) {
			return new WP_Error( 'mmr_no_event', __( 'That event no longer exists.', 'mm-register' ) );
		}
		if ( ! (int) $event->is_draft ) {
			return new WP_Error( 'mmr_not_draft', __( 'This event has been issued — its amount is locked.', 'mm-register' ) );
		}
		if ( 'credit' === $event->source_kind ) {
			return new WP_Error( 'mmr_credit_draft', __( 'This draft comes from a prepaid payment, not from Settlement.', 'mm-register' ) );
		}
		return $event;
	}

	/**
	 * Re-save a draft with a given class set, its amount re-read from the
	 * current settlement. Classes whose line has gone from the settlement are
	 * dropped; with none left the draft is deleted.
	 *
	 * @param object $event     Draft event row.
	 * @param int[]  $class_ids Classes to keep.
	 * @return string updated|deleted
	 */
	protected static function rebuild_draft( $event, $class_ids ) {
		$by_key = array();
		foreach ( self::billable_lines( $event->source_period ) as $line ) {
			$by_key[ $line['key'] ] = $line;
		}

		$keep = array();
		$total = 0.0;
		$class_rows = self::classes_by_ids( $class_ids );
		foreach ( $class_ids as $cid ) {
			// The same keys coverage uses, so a split class's half (2.16)
			// is found under "{class}@{company}".
			$found = false;
			foreach ( self::line_keys_for_event( $event, array( array( 'id' => (int) $cid ) ), $class_rows ) as $key ) {
				if ( isset( $by_key[ $key ] ) ) {
					$found = true;
					$total += (float) $by_key[ $key ]['amount'];
				}
			}
			if ( ! $found ) {
				continue; // Lessons gone (or the class switched billing mode).
			}
			$keep[] = (int) $cid;
		}

		if ( empty( $keep ) ) {
			self::delete_event( (int) $event->id );
			return 'deleted';
		}

		$data = (array) $event;
		$data['class_ids'] = $keep;
		$data['amount'] = round( $total, 2 );
		$data['lines_total'] = round( $total, 2 );
		// A company's half of a split class (2.16) keeps its company source —
		// turning it into a class event would make it cover both halves.
		$split_half = false;
		if ( 'company' === $event->source_kind ) {
			foreach ( $keep as $cid ) {
				if ( isset( $class_rows[ $cid ] ) && in_array( (int) $event->source_id, self::company_split( $class_rows[ $cid ] ), true ) ) {
					$split_half = true;
				}
			}
		}
		if ( 'student' !== $event->source_kind && ! $split_half ) {
			if ( 1 === count( $keep ) ) {
				$data['source_kind'] = 'class';
				$data['source_id'] = $keep[0];
			} else {
				$data['source_kind'] = 'company';
				$data['source_id'] = isset( $class_rows[ $keep[0] ] ) ? (int) $class_rows[ $keep[0] ]->company_id : 0;
			}
		}
		self::save_event( $data, (int) $event->id );
		return 'updated';
	}

	/**
	 * Refresh a draft's amount to the current settlement.
	 *
	 * @param int $id Event ID.
	 * @return string|WP_Error updated|deleted
	 */
	public static function update_draft_from_settlement( $id ) {
		$event = self::draft_or_error( $id );
		if ( is_wp_error( $event ) ) {
			return $event;
		}
		if ( ! mmr_sanitize_period( $event->source_period ) ) {
			return new WP_Error( 'mmr_no_period', __( 'This event is not linked to a settlement month.', 'mm-register' ) );
		}
		return self::rebuild_draft( $event, self::event_class_ids( (int) $event->id ) );
	}

	/**
	 * Take one line out of a draft. The last line out deletes the draft.
	 *
	 * @param int    $id  Event ID.
	 * @param string $key Line key.
	 * @return string|WP_Error updated|deleted
	 */
	public static function remove_line_from_draft( $id, $key ) {
		$event = self::draft_or_error( $id );
		if ( is_wp_error( $event ) ) {
			return $event;
		}
		$classes = self::event_classes_map( array( (int) $event->id ) );
		$list = isset( $classes[ (int) $event->id ] ) ? $classes[ (int) $event->id ] : array();
		$key = (string) $key;
		if ( ! in_array( $key, self::line_keys_for_event( $event, $list ), true ) ) {
			return new WP_Error( 'mmr_not_in_event', __( 'That line is not part of this event.', 'mm-register' ) );
		}
		$parts = explode( ':', $key );
		$remove = (int) $parts[0];
		$keep = array();
		foreach ( $list as $class ) {
			if ( (int) $class['id'] !== $remove ) {
				$keep[] = (int) $class['id'];
			}
		}
		if ( empty( $keep ) ) {
			self::delete_event( (int) $event->id );
			return 'deleted';
		}
		return self::rebuild_draft( $event, $keep );
	}

	/**
	 * Issue a draft from the Settlement page.
	 *
	 * - invoice: refused — the invoice number, typed in Events, is the issue act;
	 * - revolut: Sent (the request went out);
	 * - cash: Paid — handing over cash is the payment, so there is no sent step;
	 * - rozliczenie: confirmed (is_draft = 0).
	 * Sent / Paid clear the draft through normalize_event()'s auto-issue rule.
	 *
	 * @param int $id Event ID.
	 * @return true|WP_Error
	 */
	public static function mark_event_issued( $id ) {
		$event = self::event( (int) $id );
		if ( ! $event ) {
			return new WP_Error( 'mmr_no_event', __( 'That event no longer exists.', 'mm-register' ) );
		}
		if ( ! (int) $event->is_draft ) {
			return new WP_Error( 'mmr_not_draft', __( 'This event has already been issued.', 'mm-register' ) );
		}
		switch ( $event->type ) {
			case 'invoice':
				return new WP_Error( 'mmr_invoice_number', __( 'Add the invoice number in Events to issue it.', 'mm-register' ) );
			case 'revolut':
				self::set_event_flag( (int) $event->id, 'sent', 1 );
				return true;
			case 'cash':
				self::set_event_flag( (int) $event->id, 'paid', 1 );
				return true;
			case 'rozliczenie':
				$data = (array) $event;
				$data['is_draft'] = 0;
				self::save_event( $data, (int) $event->id );
				return true;
		}
		return new WP_Error( 'mmr_bad_type', __( 'This event type cannot be issued here.', 'mm-register' ) );
	}

	/**
	 * Mark an issued event paid. Never a draft, never a rozliczenie.
	 *
	 * @param int $id Event ID.
	 * @return true|WP_Error
	 */
	public static function mark_event_paid( $id ) {
		$event = self::event( (int) $id );
		if ( ! $event ) {
			return new WP_Error( 'mmr_no_event', __( 'That event no longer exists.', 'mm-register' ) );
		}
		if ( (int) $event->is_draft ) {
			return new WP_Error( 'mmr_is_draft', __( 'Issue the event before marking it paid.', 'mm-register' ) );
		}
		if ( ! in_array( $event->type, array( 'invoice', 'revolut', 'cash' ), true ) ) {
			return new WP_Error( 'mmr_never_paid', __( 'A rozliczenie is never paid — it records prepaid lessons.', 'mm-register' ) );
		}
		if ( (int) $event->paid ) {
			return new WP_Error( 'mmr_already_paid', __( 'This event is already paid.', 'mm-register' ) );
		}
		self::set_event_flag( (int) $event->id, 'paid', 1 );
		return true;
	}

	/**
	 * Drift: the current settlement figure when it differs from the one the
	 * event was drafted from, else null. Read-only — never writes.
	 *
	 * @param object $event               Event row.
	 * @param float  $current_lines_total Σ current amounts of its lines.
	 * @return float|null
	 */
	public static function event_drift( $event, $current_lines_total ) {
		if ( null === $event->lines_total || '' === $event->lines_total ) {
			return null;
		}
		$current = round( (float) $current_lines_total, 2 );
		if ( abs( $current - (float) $event->lines_total ) > 0.005 ) {
			return $current;
		}
		return null;
	}

	/**
	 * Status of an event as the Settlement page shows it.
	 *
	 * @param object $event Event row.
	 * @return array [ key => draft|issued|paid, label ]
	 */
	public static function event_status( $event ) {
		if ( (int) $event->is_draft ) {
			return array( 'key' => 'draft', 'label' => __( 'Draft', 'mm-register' ) );
		}
		if ( (int) $event->paid ) {
			return array( 'key' => 'paid', 'label' => __( 'Paid', 'mm-register' ) );
		}
		$labels = array(
			'revolut'     => __( 'Requested', 'mm-register' ),
			'rozliczenie' => __( 'Recorded', 'mm-register' ),
		);
		return array(
			'key'   => 'issued',
			'label' => isset( $labels[ $event->type ] ) ? $labels[ $event->type ] : __( 'Issued', 'mm-register' ),
		);
	}
}
