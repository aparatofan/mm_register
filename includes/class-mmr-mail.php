<?php
/**
 * Payment emails (2.12): payment requests for newly issued events (2.13),
 * reminders for unpaid ones and thank-yous for paid ones, in The Blue Tree's
 * house style.
 *
 * Who receives an event's email is worked out from its classes: a class's
 * payment contact when set, otherwise — for a one-to-one class with no
 * company — the student's own address. Group and company classes without a
 * contact are skipped and say why. Several events for the same person are
 * combined into one message.
 *
 * Nothing is sent on its own: reminders go out from the Emails screen when
 * the owner presses Send, thank-yous from there or from the bank statement's
 * Apply (a ticked-by-default box). Every attempt is logged in
 * `mmr_event_emails`, so the register can show the history and a thank-you is
 * never sent twice.
 *
 * @package MM_Register
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Templates, recipients, sending and the log.
 */
class MMR_Mail {

	/** Option holding the settings and templates. */
	const OPTION = 'mmr_email_settings';

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * Default settings — the starting templates, in simple English.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'from_name'        => 'The Blue Tree',
			'from_email'       => '',
			'reply_to'         => '',
			'header_image'     => MMR_URL . 'assets/img/tbt-email-header.jpg',
			'remind_after'     => 7,
			'remind_every'     => 7,
			'payment_details'  => '',
			'request_subject'  => 'Payment for your English lessons: {document}',
			'request_heading'  => 'Hello {name},',
			'request_body'     => "Here is the payment for your English lessons. You can find the details below.\n\nPlease pay by {due_date}. Thank you!",
			'reminder_subject' => 'Friendly reminder: payment for {document}',
			'reminder_heading' => 'Hello {name},',
			'reminder_body'    => "This is a short reminder about the payment for your English lessons. We have not received it yet.\n\nYou can find the details below. If you have already paid, thank you — please ignore this email.",
			'thanks_subject'   => 'Thank you for your payment',
			'thanks_heading'   => 'Thank you, {name}!',
			'thanks_body'      => "We have received your payment. Everything is in order.\n\nThank you, and see you at the next lesson!",
			'signature'        => "Best wishes,\nMariusz\nThe Blue Tree",
			'footer'           => 'The Blue Tree · The Place Where People Grow',
		);
	}

	/**
	 * Current settings, defaults filled in.
	 *
	 * @return array
	 */
	public static function settings() {
		$stored = get_option( self::OPTION, array() );
		$settings = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		if ( '' === trim( (string) $settings['header_image'] ) ) {
			$settings['header_image'] = self::defaults()['header_image'];
		}
		return $settings;
	}

	/**
	 * Save settings from raw form values.
	 *
	 * @param array $raw Raw values.
	 * @return true|WP_Error
	 */
	public static function save_settings( array $raw ) {
		$current = self::settings();
		$out = array();
		foreach ( self::defaults() as $key => $default ) {
			$value = isset( $raw[ $key ] ) ? $raw[ $key ] : $current[ $key ];
			switch ( $key ) {
				case 'remind_after':
				case 'remind_every':
					$out[ $key ] = max( 1, min( 365, (int) $value ) );
					break;
				case 'from_email':
				case 'reply_to':
					$email = sanitize_email( (string) $value );
					if ( '' !== trim( (string) $value ) && ! is_email( $email ) ) {
						/* translators: %s: the address typed. */
						return new WP_Error( 'mmr_mail_address', sprintf( __( '"%s" is not a valid e-mail address.', 'mm-register' ), $value ) );
					}
					$out[ $key ] = $email;
					break;
				case 'header_image':
					$out[ $key ] = esc_url_raw( trim( (string) $value ) );
					break;
				case 'request_body':
				case 'reminder_body':
				case 'thanks_body':
				case 'signature':
				case 'payment_details':
					$out[ $key ] = sanitize_textarea_field( (string) $value );
					break;
				default:
					$out[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		update_option( self::OPTION, $out, false );
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Recipients
	 * ------------------------------------------------------------------ */

	/**
	 * Who receives the emails for each event.
	 *
	 * @param int[] $event_ids Event IDs.
	 * @return array event ID => [ 'to' => [ [ name, email ] … ], 'reason' => string ]
	 */
	public static function recipients( array $event_ids ) {
		global $wpdb;
		$event_ids = array_values( array_unique( array_filter( array_map( 'absint', $event_ids ) ) ) );
		$out = array();
		foreach ( $event_ids as $id ) {
			$out[ $id ] = array(
				'to'     => array(),
				'reason' => __( 'No class on this event — nobody to e-mail.', 'mm-register' ),
			);
		}
		if ( empty( $event_ids ) ) {
			return $out;
		}

		$ec = MMR_DB::table( 'event_classes' );
		$c = MMR_DB::table( 'classes' );
		$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		$links = $wpdb->get_results( $wpdb->prepare(
			"SELECT ec.event_id, c.id, c.name, c.company_id, c.contact_name, c.contact_email
			 FROM {$ec} ec JOIN {$c} c ON c.id = ec.class_id
			 WHERE ec.event_id IN ({$placeholders})
			 ORDER BY c.name ASC",
			$event_ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$class_ids = array_values( array_unique( array_map( 'intval', wp_list_pluck( $links, 'id' ) ) ) );
		$members = array();
		if ( $class_ids ) {
			$m = MMR_DB::table( 'class_members' );
			$s = MMR_DB::table( 'students' );
			$ph = implode( ',', array_fill( 0, count( $class_ids ), '%d' ) );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT cm.class_id, st.name, st.email, st.email_2
				 FROM {$m} cm JOIN {$s} st ON st.id = cm.student_id
				 WHERE cm.class_id IN ({$ph})",
				$class_ids
			) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $rows as $row ) {
				$members[ (int) $row->class_id ][] = $row;
			}
		}

		$found = array();
		foreach ( $links as $link ) {
			$event_id = (int) $link->event_id;
			$reasons = isset( $found[ $event_id ]['reasons'] ) ? $found[ $event_id ]['reasons'] : array();
			$to = isset( $found[ $event_id ]['to'] ) ? $found[ $event_id ]['to'] : array();
			$class_members = isset( $members[ (int) $link->id ] ) ? $members[ (int) $link->id ] : array();

			if ( is_email( (string) $link->contact_email ) ) {
				$name = '' !== trim( (string) $link->contact_name ) ? $link->contact_name : $link->name;
				$to[ strtolower( $link->contact_email ) ] = array( 'name' => $name, 'email' => $link->contact_email );
			} elseif ( $link->company_id ) {
				/* translators: %s: class name. */
				$reasons[] = sprintf( __( '%s is billed to a company — add a payment contact to the class.', 'mm-register' ), $link->name );
			} elseif ( 1 === count( $class_members ) ) {
				$student = $class_members[0];
				$email = is_email( (string) $student->email ) ? $student->email : ( is_email( (string) $student->email_2 ) ? $student->email_2 : '' );
				if ( '' !== $email ) {
					$to[ strtolower( $email ) ] = array( 'name' => $student->name, 'email' => $email );
				} else {
					/* translators: %s: student name. */
					$reasons[] = sprintf( __( 'No e-mail for %s.', 'mm-register' ), $student->name );
				}
			} elseif ( count( $class_members ) > 1 ) {
				/* translators: %s: class name. */
				$reasons[] = sprintf( __( '%s is a group — add a payment contact to the class.', 'mm-register' ), $link->name );
			} else {
				/* translators: %s: class name. */
				$reasons[] = sprintf( __( '%s has no members.', 'mm-register' ), $link->name );
			}
			$found[ $event_id ] = array( 'to' => $to, 'reasons' => $reasons );
		}

		foreach ( $found as $event_id => $data ) {
			$out[ $event_id ] = array(
				'to'     => array_values( $data['to'] ),
				'reason' => implode( ' ', $data['reasons'] ),
			);
		}

		// A member's own event (source_kind `student`, 2.14 "members pay
		// separately") belongs to that member: their e-mail, never the class
		// contact — each member of the group gets their own message.
		$e = MMR_DB::table( 'events' );
		$s = MMR_DB::table( 'students' );
		$members_own = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.id AS event_id, st.name, st.email, st.email_2
			 FROM {$e} e JOIN {$s} st ON st.id = e.source_id
			 WHERE e.source_kind = 'student' AND e.id IN ({$placeholders})",
			$event_ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $members_own as $member ) {
			$email = is_email( (string) $member->email ) ? $member->email : ( is_email( (string) $member->email_2 ) ? $member->email_2 : '' );
			$out[ (int) $member->event_id ] = '' !== $email
				? array(
					'to'     => array( array( 'name' => $member->name, 'email' => $email ) ),
					'reason' => '',
				)
				: array(
					'to'     => array(),
					/* translators: %s: student name. */
					'reason' => sprintf( __( 'No e-mail for %s — add it to the student.', 'mm-register' ), $member->name ),
				);
		}
		return $out;
	}

	/**
	 * First name for a greeting: "Justyna Leniec" → "Justyna".
	 *
	 * @param string $name Full name.
	 * @return string
	 */
	public static function first_name( $name ) {
		$parts = preg_split( '/\s+/', trim( (string) $name ) );
		$first = $parts ? $parts[0] : '';
		// "KWIATKOWSKA ALEKSANDRA" style names stay as they are.
		if ( function_exists( 'mb_strtoupper' ) && mb_strtoupper( $first, 'UTF-8' ) === $first && mb_strlen( $first, 'UTF-8' ) > 1 ) {
			return mb_convert_case( trim( (string) $name ), MB_CASE_TITLE, 'UTF-8' );
		}
		return $first;
	}

	/* ---------------------------------------------------------------------
	 * Log
	 * ------------------------------------------------------------------ */

	/**
	 * Email history per event: reminders (count, last) and thanks (last).
	 *
	 * @param int[] $event_ids Event IDs.
	 * @return array event ID => requested, reminders, last_reminder, thanked,
	 *               failed, dismissed (kind => last date skipped, 2.18).
	 */
	public static function history( array $event_ids ) {
		global $wpdb;
		$event_ids = array_values( array_unique( array_filter( array_map( 'absint', $event_ids ) ) ) );
		if ( empty( $event_ids ) ) {
			return array();
		}
		$table = MMR_DB::table( 'event_emails' );
		$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT event_id, kind, ok, MAX(sent_at) AS last_at, COUNT(DISTINCT DATE(sent_at)) AS times
			 FROM {$table} WHERE event_id IN ({$placeholders})
			 GROUP BY event_id, kind, ok",
			$event_ids
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out = array();
		foreach ( $rows as $row ) {
			$id = (int) $row->event_id;
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array( 'requested' => '', 'reminders' => 0, 'last_reminder' => '', 'thanked' => '', 'failed' => '', 'dismissed' => array() );
			}
			// ok = 2 (2.18): skipped by the owner ("not needed"), nothing sent.
			if ( 2 === (int) $row->ok ) {
				$out[ $id ]['dismissed'][ $row->kind ] = (string) $row->last_at;
				continue;
			}
			if ( ! (int) $row->ok ) {
				$out[ $id ]['failed'] = max( $out[ $id ]['failed'], (string) $row->last_at );
			} elseif ( 'reminder' === $row->kind ) {
				$out[ $id ]['reminders'] = (int) $row->times;
				$out[ $id ]['last_reminder'] = (string) $row->last_at;
			} elseif ( 'thanks' === $row->kind ) {
				$out[ $id ]['thanked'] = (string) $row->last_at;
			} elseif ( 'request' === $row->kind ) {
				$out[ $id ]['requested'] = (string) $row->last_at;
			}
		}
		return $out;
	}

	/**
	 * One-line history label for the Events list, or ''.
	 *
	 * @param array|null $history Row from history().
	 * @return string
	 */
	public static function history_label( $history ) {
		if ( empty( $history ) ) {
			return '';
		}
		$parts = array();
		if ( $history['requested'] ) {
			/* translators: %s: date. */
			$parts[] = sprintf( __( 'Requested %s', 'mm-register' ), mmr_date_label( substr( $history['requested'], 0, 10 ) ) );
		}
		if ( $history['reminders'] ) {
			$parts[] = sprintf(
				/* translators: 1: number of reminders, 2: date. */
				__( 'Reminded %1$d× · last %2$s', 'mm-register' ),
				$history['reminders'],
				mmr_date_label( substr( $history['last_reminder'], 0, 10 ) )
			);
		}
		if ( $history['thanked'] ) {
			/* translators: %s: date. */
			$parts[] = sprintf( __( 'Thanked %s', 'mm-register' ), mmr_date_label( substr( $history['thanked'], 0, 10 ) ) );
		}
		if ( $history['failed'] && $history['failed'] > max( $history['thanked'], $history['last_reminder'], $history['requested'] ) ) {
			/* translators: %s: date. */
			$parts[] = sprintf( __( 'E-mail failed %s', 'mm-register' ), mmr_date_label( substr( $history['failed'], 0, 10 ) ) );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Skip an e-mail for an event (2.18): it leaves the list without being
	 * sent. Logged as ok = 2, so restore() can bring it back.
	 *
	 * @param string $kind     request | reminder | thanks.
	 * @param int    $event_id Event ID.
	 */
	public static function dismiss( $kind, $event_id ) {
		if ( ! in_array( $kind, array( 'request', 'reminder', 'thanks' ), true ) || ! MMR_Data::event( (int) $event_id ) ) {
			return;
		}
		global $wpdb;
		$wpdb->insert(
			MMR_DB::table( 'event_emails' ),
			array(
				'event_id'  => (int) $event_id,
				'kind'      => $kind,
				'recipient' => '',
				'ok'        => 2,
				'sent_at'   => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%d', '%s' )
		);
	}

	/**
	 * Undo dismiss(): the e-mail is back on its list.
	 *
	 * @param string $kind     request | reminder | thanks.
	 * @param int    $event_id Event ID.
	 */
	public static function restore( $kind, $event_id ) {
		global $wpdb;
		$wpdb->delete(
			MMR_DB::table( 'event_emails' ),
			array( 'event_id' => (int) $event_id, 'kind' => (string) $kind, 'ok' => 2 ),
			array( '%d', '%s', '%d' )
		);
	}

	/**
	 * Record one attempt per event.
	 *
	 * @param int[]  $event_ids Event IDs.
	 * @param string $kind      reminder | thanks.
	 * @param string $recipient Address.
	 * @param bool   $ok        Sent.
	 */
	protected static function log( array $event_ids, $kind, $recipient, $ok ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		foreach ( $event_ids as $event_id ) {
			$wpdb->insert(
				MMR_DB::table( 'event_emails' ),
				array(
					'event_id'  => (int) $event_id,
					'kind'      => $kind,
					'recipient' => substr( (string) $recipient, 0, 190 ),
					'ok'        => $ok ? 1 : 0,
					'sent_at'   => $now,
				),
				array( '%d', '%s', '%s', '%d', '%s' )
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Candidates
	 * ------------------------------------------------------------------ */

	/**
	 * Unpaid, issued events old enough for a reminder, each with its
	 * amount still due, recipients and history. `due` is true when the
	 * event has not been reminded within the last `remind_every` days.
	 *
	 * @return array[]
	 */
	public static function reminder_candidates() {
		global $wpdb;
		$settings = self::settings();
		$cutoff = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . (int) $settings['remind_after'] . ' days' ) );
		$table = MMR_DB::table( 'events' );
		$events = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table}
			 WHERE paid = 0 AND is_draft = 0 AND type IN ('invoice','revolut','cash') AND issue_date <= %s
			 ORDER BY issue_date ASC, id ASC",
			$cutoff
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return self::decorate( $events, 'reminder' );
	}

	/**
	 * Issued, unpaid events from the last 60 days whose payment request has
	 * not been sent yet (2.13) — typically the month's invoices right after
	 * settlement.
	 *
	 * @return array[]
	 */
	public static function request_candidates() {
		global $wpdb;
		$since = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -60 days' ) );
		$table = MMR_DB::table( 'events' );
		$log = MMR_DB::table( 'event_emails' );
		$events = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.* FROM {$table} e
			 WHERE e.paid = 0 AND e.is_draft = 0 AND e.type IN ('invoice','revolut','cash') AND e.issue_date >= %s
			   AND NOT EXISTS ( SELECT 1 FROM {$log} l WHERE l.event_id = e.id AND l.kind = 'request' AND l.ok = 1 )
			 ORDER BY e.issue_date DESC, e.id DESC",
			$since
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return self::decorate( $events, 'request' );
	}

	/**
	 * Events paid in the last 60 days that have not been thanked.
	 *
	 * @return array[]
	 */
	public static function thanks_candidates() {
		global $wpdb;
		$since = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -60 days' ) );
		$table = MMR_DB::table( 'events' );
		$log = MMR_DB::table( 'event_emails' );
		$events = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.* FROM {$table} e
			 WHERE e.paid = 1 AND e.type IN ('invoice','revolut','cash') AND e.paid_date >= %s
			   AND NOT EXISTS ( SELECT 1 FROM {$log} l WHERE l.event_id = e.id AND l.kind = 'thanks' AND l.ok = 1 )
			 ORDER BY e.paid_date DESC, e.id DESC",
			$since
		) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return self::decorate( $events, 'thanks' );
	}

	/**
	 * Add due amount, recipients and history to event rows.
	 *
	 * @param object[] $events Event rows.
	 * @param string   $kind   reminder | thanks.
	 * @return array[]
	 */
	protected static function decorate( array $events, $kind ) {
		$ids = array_map( 'intval', wp_list_pluck( $events, 'id' ) );
		$recipients = self::recipients( $ids );
		$history = self::history( $ids );
		$partials = MMR_Bank::partial_totals();
		$every = (int) self::settings()['remind_every'];
		$recent = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -' . $every . ' days' ) );

		$out = array();
		foreach ( $events as $event ) {
			$id = (int) $event->id;
			$amount = (int) MMR_Bank::to_cents( $event->amount );
			$paid_part = isset( $partials[ $id ] ) ? $partials[ $id ] : 0;
			$hist = isset( $history[ $id ] ) ? $history[ $id ] : null;
			$out[] = array(
				'event'      => $event,
				'amount'     => $amount,
				'due_amount' => 'thanks' !== $kind ? $amount - $paid_part : $amount,
				'paid_part'  => 'thanks' !== $kind ? $paid_part : 0,
				'to'         => $recipients[ $id ]['to'],
				'reason'     => $recipients[ $id ]['reason'],
				'history'    => $hist,
				'due'        => 'reminder' !== $kind || ! $hist || '' === $hist['last_reminder'] || $hist['last_reminder'] <= $recent,
				// Skipped by the owner (2.18). A skipped reminder only holds for
				// one "remind every" cycle — if the invoice is still unpaid after
				// that, it comes back. Skipped requests / thank-yous stay skipped.
				'dismissed'  => ! empty( $hist['dismissed'][ $kind ] )
					&& ( 'reminder' !== $kind || $hist['dismissed'][ $kind ] > $recent ),
			);
		}
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Sending
	 * ------------------------------------------------------------------ */

	/**
	 * Send reminders or thank-yous for a set of events. Events going to the
	 * same address are combined into one message.
	 *
	 * @param string $kind      request | reminder | thanks.
	 * @param int[]  $event_ids Event IDs.
	 * @param string $paid_on   For thanks from a bank line: the bank date.
	 * @return array sent (messages), events (count), skipped[] (messages), failed[] (addresses).
	 */
	public static function send_for_events( $kind, array $event_ids, $paid_on = '' ) {
		$report = array( 'sent' => 0, 'events' => 0, 'skipped' => array(), 'failed' => array() );
		if ( 'thanks' === $kind ) {
			$candidates = self::thanks_rows( $event_ids );
		} elseif ( 'request' === $kind ) {
			$candidates = self::request_rows( $event_ids );
		} else {
			$candidates = self::reminder_rows( $event_ids );
		}

		$groups = array();
		foreach ( $candidates as $row ) {
			$label = self::doc_label( $row['event'] );
			if ( empty( $row['to'] ) ) {
				$report['skipped'][] = $label . ': ' . $row['reason'];
				continue;
			}
			foreach ( $row['to'] as $recipient ) {
				$key = strtolower( $recipient['email'] );
				$groups[ $key ]['to'] = $recipient;
				$groups[ $key ]['rows'][] = $row;
			}
		}

		foreach ( $groups as $group ) {
			$message = self::render( $kind, $group['to']['name'], $group['rows'], $paid_on );
			$ok = self::deliver( $group['to'], $message );
			$ids = array_map( function ( $row ) {
				return (int) $row['event']->id;
			}, $group['rows'] );
			self::log( $ids, $kind, $group['to']['email'], $ok );
			if ( $ok ) {
				$report['sent']++;
				$report['events'] += count( $ids );
			} else {
				$report['failed'][] = $group['to']['email'];
			}
		}
		return $report;
	}

	/**
	 * Reminder rows for chosen events, re-checked: still unpaid and issued.
	 *
	 * @param int[] $event_ids Event IDs.
	 * @return array[]
	 */
	protected static function reminder_rows( array $event_ids ) {
		$events = array();
		foreach ( array_unique( array_map( 'absint', $event_ids ) ) as $id ) {
			$event = MMR_Data::event( $id );
			if ( $event && ! (int) $event->paid && ! (int) $event->is_draft && in_array( $event->type, array( 'invoice', 'revolut', 'cash' ), true ) ) {
				$events[] = $event;
			}
		}
		return self::decorate( $events, 'reminder' );
	}

	/**
	 * Payment-request rows for chosen events, re-checked: still unpaid,
	 * issued, and no request sent yet.
	 *
	 * @param int[] $event_ids Event IDs.
	 * @return array[]
	 */
	protected static function request_rows( array $event_ids ) {
		$event_ids = array_unique( array_map( 'absint', $event_ids ) );
		$history = self::history( $event_ids );
		$events = array();
		foreach ( $event_ids as $id ) {
			$event = MMR_Data::event( $id );
			if ( $event && ! (int) $event->paid && ! (int) $event->is_draft && in_array( $event->type, array( 'invoice', 'revolut', 'cash' ), true ) && empty( $history[ $id ]['requested'] ) ) {
				$events[] = $event;
			}
		}
		return self::decorate( $events, 'request' );
	}

	/**
	 * Thank-you rows for chosen events, re-checked: paid and not yet thanked.
	 *
	 * @param int[] $event_ids Event IDs.
	 * @return array[]
	 */
	protected static function thanks_rows( array $event_ids ) {
		$event_ids = array_unique( array_map( 'absint', $event_ids ) );
		$history = self::history( $event_ids );
		$events = array();
		foreach ( $event_ids as $id ) {
			$event = MMR_Data::event( $id );
			if ( $event && (int) $event->paid && in_array( $event->type, array( 'invoice', 'revolut', 'cash' ), true ) && empty( $history[ $id ]['thanked'] ) ) {
				$events[] = $event;
			}
		}
		return self::decorate( $events, 'thanks' );
	}

	/**
	 * Hand one message to wp_mail(), with a plain-text part alongside the
	 * HTML (better for spam filters and plain-text readers).
	 *
	 * @param array $to      name, email.
	 * @param array $message subject, html, text.
	 * @return bool
	 */
	protected static function deliver( array $to, array $message ) {
		$settings = self::settings();
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( '' !== $settings['from_email'] ) {
			$headers[] = 'From: ' . self::header_name( $settings['from_name'] ) . ' <' . $settings['from_email'] . '>';
		}
		if ( '' !== $settings['reply_to'] ) {
			$headers[] = 'Reply-To: ' . self::header_name( $settings['from_name'] ) . ' <' . $settings['reply_to'] . '>';
		}
		$from_name = function () use ( $settings ) {
			return $settings['from_name'];
		};
		$alt = function ( $phpmailer ) use ( $message ) {
			$phpmailer->AltBody = $message['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		};
		add_filter( 'wp_mail_from_name', $from_name, 20 );
		add_action( 'phpmailer_init', $alt );
		$address = '' !== trim( $to['name'] ) ? self::header_name( $to['name'] ) . ' <' . $to['email'] . '>' : $to['email'];
		$ok = wp_mail( $address, $message['subject'], $message['html'], $headers );
		remove_action( 'phpmailer_init', $alt );
		remove_filter( 'wp_mail_from_name', $from_name, 20 );
		return (bool) $ok;
	}

	/**
	 * A display name safe for a mail header. PHPMailer quotes and encodes
	 * it itself, so only characters that could break the header are removed.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	protected static function header_name( $name ) {
		return trim( str_replace( array( '"', "\r", "\n", '<', '>', ',' ), '', (string) $name ) );
	}

	/**
	 * Send a sample of one template to an address.
	 *
	 * @param string $kind  request | reminder | thanks.
	 * @param string $email Address.
	 * @return bool
	 */
	public static function send_test( $kind, $email ) {
		$message = self::render( $kind, 'Justyna Sample', self::sample_rows( $kind ) );
		$message['subject'] = '[TEST] ' . $message['subject'];
		return self::deliver( array( 'name' => '', 'email' => $email ), $message );
	}

	/**
	 * Made-up rows for previews and tests.
	 *
	 * @param string $kind reminder | thanks.
	 * @return array[]
	 */
	public static function sample_rows( $kind ) {
		$event = (object) array(
			'id'         => 0,
			'source_period' => gmdate( 'Y-m', strtotime( current_time( 'Y-m-01' ) . ' -1 month' ) ),
			'doc_number' => 'eFA/2026/11/02/17/KSeF',
			'payer_label' => 'Sample',
			'issue_date' => current_time( 'Y-m-d' ),
			'paid_date'  => current_time( 'Y-m-d' ),
		);
		return array(
			array(
				'event'      => $event,
				'amount'     => 52500,
				'due_amount' => 'reminder' === $kind ? 22500 : 52500,
				'paid_part'  => 'reminder' === $kind ? 30000 : 0,
			),
		);
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Document label for an event.
	 *
	 * @param object $event Event row.
	 * @return string
	 */
	protected static function doc_label( $event ) {
		$doc = trim( (string) $event->doc_number );
		return '' !== $doc ? $doc : (string) $event->payer_label;
	}

	/**
	 * Build subject, HTML and plain text for one recipient.
	 *
	 * @param string  $kind    request | reminder | thanks.
	 * @param string  $name    Recipient's full name.
	 * @param array[] $rows    Rows: event, amount, due_amount, paid_part.
	 * @param string  $paid_on Bank date for thanks ('' = each event's paid date).
	 * @return array subject, html, text.
	 */
	public static function render( $kind, $name, array $rows, $paid_on = '' ) {
		$s = self::settings();
		// Requests and reminders both ask for money: amount due, How to pay.
		$is_reminder = ( 'thanks' !== $kind );
		$total = 0;
		$docs = array();
		foreach ( $rows as $row ) {
			$total += $is_reminder ? $row['due_amount'] : $row['amount'];
			$docs[] = self::doc_label( $row['event'] );
		}
		$first = $rows[0]['event'];
		$months = array();
		foreach ( $rows as $row ) {
			$period = isset( $row['event']->source_period ) ? mmr_sanitize_period( (string) $row['event']->source_period ) : null;
			if ( $period ) {
				$months[ $period ] = mmr_period_label( $period );
			}
		}
		ksort( $months );
		$vars = array(
			'{name}'       => self::first_name( $name ),
			'{full_name}'  => trim( (string) $name ),
			'{document}'   => 1 === count( $docs ) ? $docs[0] : sprintf( /* translators: %d: count. */ __( '%d invoices', 'mm-register' ), count( $docs ) ),
			'{amount}'     => MMR_Bank::money( $total ),
			'{issue_date}' => mmr_date_label( $first->issue_date ),
			'{paid_date}'  => mmr_date_label( '' !== $paid_on ? $paid_on : (string) $first->paid_date ),
			// Pay-by date: the issue date plus the "remind after" days, so the
			// first reminder never comes before the date the e-mail promised.
			'{due_date}'   => mmr_date_label( gmdate( 'Y-m-d', strtotime( $first->issue_date . ' +' . (int) $s['remind_after'] . ' days' ) ) ),
			'{month}'      => implode( ', ', $months ),
		);

		$subject = strtr( $s[ $kind . '_subject' ], $vars );
		$heading = strtr( $s[ $kind . '_heading' ], $vars );
		$body = strtr( $s[ $kind . '_body' ], $vars );
		$signature = strtr( $s['signature'], $vars );

		// Details table.
		$lines = array();
		foreach ( $rows as $row ) {
			$event = $row['event'];
			$label = self::doc_label( $event );
			if ( $is_reminder ) {
				$detail = sprintf( /* translators: %s: date. */ __( 'issued %s', 'mm-register' ), mmr_date_label( $event->issue_date ) );
				$period = isset( $event->source_period ) ? mmr_sanitize_period( (string) $event->source_period ) : null;
				if ( $period ) {
					/* translators: %s: month, e.g. "November 2026". */
					$detail .= ' · ' . sprintf( __( 'lessons in %s', 'mm-register' ), mmr_period_label( $period ) );
				}
				if ( $row['paid_part'] > 0 ) {
					$detail .= ' · ' . sprintf( /* translators: 1: paid so far, 2: full amount. */ __( '%1$s of %2$s already paid', 'mm-register' ), MMR_Bank::money( $row['paid_part'] ), MMR_Bank::money( $row['amount'] ) );
				}
				$lines[] = array( $label, $detail, MMR_Bank::money( $row['due_amount'] ) );
			} else {
				$date = '' !== $paid_on ? $paid_on : (string) $event->paid_date;
				$lines[] = array( $label, sprintf( /* translators: %s: date. */ __( 'paid %s', 'mm-register' ), mmr_date_label( $date ) ), MMR_Bank::money( $row['amount'] ) );
			}
		}
		$table_title = $is_reminder ? __( 'Payment details', 'mm-register' ) : __( 'Your payment', 'mm-register' );
		$total_label = $is_reminder ? __( 'To pay', 'mm-register' ) : __( 'Total received', 'mm-register' );
		$how_to_pay = $is_reminder ? trim( $s['payment_details'] ) : '';

		return array(
			'subject' => $subject,
			'html'    => self::html( $s, $subject, $heading, $body, $table_title, $lines, $total_label, MMR_Bank::money( $total ), $how_to_pay, $signature ),
			'text'    => self::text( $heading, $body, $table_title, $lines, $total_label, MMR_Bank::money( $total ), $how_to_pay, $signature, $s['footer'] ),
		);
	}

	/**
	 * Paragraphs from plain text: blank line = new paragraph, line break kept.
	 *
	 * @param string $text  Text.
	 * @param string $style Inline style for each <p>.
	 * @return string HTML.
	 */
	protected static function paragraphs( $text, $style ) {
		$out = '';
		foreach ( preg_split( '/\n\s*\n/', trim( str_replace( "\r", '', (string) $text ) ) ) as $para ) {
			if ( '' === trim( $para ) ) {
				continue;
			}
			$out .= '<p style="' . $style . '">' . nl2br( esc_html( trim( $para ) ), false ) . '</p>';
		}
		return $out;
	}

	/**
	 * The HTML email. Table layout and inline styles only, so it holds up
	 * in Gmail, Outlook and phone mail apps.
	 *
	 * @return string
	 */
	protected static function html( $s, $subject, $heading, $body, $table_title, $lines, $total_label, $total, $how_to_pay, $signature ) {
		$font = "font-family:Arial,Helvetica,sans-serif;";
		$blue = '#0859C6';
		$text = '#1F3A4D';
		$rule = 'border-top:1px dashed #DDE3EC;';

		$rows_html = '';
		foreach ( $lines as $line ) {
			$rows_html .= '<tr>'
				. '<td style="' . $font . $rule . 'padding:12px 0;font-size:15px;color:' . $text . ';">'
				. '<strong>' . esc_html( $line[0] ) . '</strong><br>'
				. '<span style="font-size:13px;color:#6B7A89;">' . esc_html( $line[1] ) . '</span></td>'
				. '<td align="right" style="' . $font . $rule . 'padding:12px 0;font-size:15px;color:' . $text . ';white-space:nowrap;vertical-align:top;">' . esc_html( $line[2] ) . '</td>'
				. '</tr>';
		}
		$rows_html .= '<tr>'
			. '<td style="' . $font . 'border-top:2px solid ' . $blue . ';padding:12px 0;font-size:16px;font-weight:bold;color:' . $text . ';">' . esc_html( $total_label ) . '</td>'
			. '<td align="right" style="' . $font . 'border-top:2px solid ' . $blue . ';padding:12px 0;font-size:16px;font-weight:bold;color:' . $text . ';white-space:nowrap;">' . esc_html( $total ) . '</td>'
			. '</tr>';

		$pay_html = '';
		if ( '' !== $how_to_pay ) {
			$pay_html = '<tr><td style="padding:8px 40px 8px;">'
				. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#EEF4FD;border-left:4px solid ' . $blue . ';border-radius:4px;">'
				. '<tr><td style="' . $font . 'padding:14px 18px;font-size:14px;line-height:1.6;color:' . $text . ';">'
				. '<strong style="color:' . $blue . ';">' . esc_html__( 'How to pay', 'mm-register' ) . '</strong><br>'
				. nl2br( esc_html( $how_to_pay ), false )
				. '</td></tr></table></td></tr>';
		}

		$p_style = $font . 'margin:0 0 14px;font-size:16px;line-height:1.6;color:' . $text . ';';
		$header = '' !== $s['header_image']
			? '<img src="' . esc_url( $s['header_image'] ) . '" width="560" alt="The Blue Tree — The Place Where People Grow" style="display:block;width:100%;max-width:560px;height:auto;border:0;">'
			: '<div style="' . $font . 'font-size:24px;font-weight:bold;color:' . $blue . ';">The Blue Tree</div>';

		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#F3F5F9;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F5F9;"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:100%;max-width:640px;background:#FFFFFF;border-radius:8px;">'
			. '<tr><td style="padding:24px 40px 0;">' . $header . '</td></tr>'
			. '<tr><td align="center" style="' . $font . 'padding:32px 40px 12px;font-size:22px;font-weight:bold;line-height:1.3;color:' . $blue . ';">' . esc_html( $heading ) . '</td></tr>'
			. '<tr><td style="padding:8px 40px 4px;">' . self::paragraphs( $body, $p_style ) . '</td></tr>'
			. '<tr><td style="padding:8px 40px 4px;">'
			. '<div style="' . $font . 'font-size:13px;font-weight:bold;letter-spacing:.06em;text-transform:uppercase;color:#6B7A89;padding-bottom:6px;">' . esc_html( $table_title ) . '</div>'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows_html . '</table>'
			. '</td></tr>'
			. $pay_html
			. '<tr><td style="padding:20px 40px 32px;">' . self::paragraphs( $signature, $p_style ) . '</td></tr>'
			. '</table>'
			. '<p style="' . $font . 'margin:16px 0 0;font-size:12px;color:#8A96A3;">' . esc_html( $s['footer'] ) . '</p>'
			. '</td></tr></table></body></html>';
	}

	/**
	 * Plain-text version of the same message.
	 *
	 * @return string
	 */
	protected static function text( $heading, $body, $table_title, $lines, $total_label, $total, $how_to_pay, $signature, $footer ) {
		$out = $heading . "\n\n" . trim( $body ) . "\n\n" . strtoupper( $table_title ) . "\n";
		foreach ( $lines as $line ) {
			$out .= '- ' . $line[0] . ' (' . $line[1] . '): ' . $line[2] . "\n";
		}
		$out .= $total_label . ': ' . $total . "\n";
		if ( '' !== $how_to_pay ) {
			$out .= "\n" . __( 'How to pay', 'mm-register' ) . ":\n" . $how_to_pay . "\n";
		}
		$out .= "\n" . trim( $signature ) . "\n\n--\n" . $footer . "\n";
		return str_replace( "\xc2\xa0", ' ', $out );
	}
}
