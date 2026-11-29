<?php
/**
 * Events → Emails (2.12): payment requests (2.13), reminders, thank-yous
 * and their settings.
 *
 * Nothing goes out without a click. Reminders list unpaid events older than
 * the "remind after" setting; rows not reminded within "remind every" days
 * start ticked. Thank-yous list events paid in the last 60 days that were not
 * thanked yet (for payments ticked by hand — the bank statement sends its
 * own when Apply is pressed).
 *
 * @package MM_Register
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$user_id = get_current_user_id();
$report = get_transient( 'mmr_email_result_' . $user_id );
if ( $report ) {
	delete_transient( 'mmr_email_result_' . $user_id );
}
$settings = MMR_Mail::settings();
$requests = MMR_Mail::request_candidates();
$reminders = MMR_Mail::reminder_candidates();
$thanks = MMR_Mail::thanks_candidates();
$me = wp_get_current_user();
$test_to = '' !== $settings['reply_to'] ? $settings['reply_to'] : $me->user_email;

// Previews: the first real candidate with a recipient, else a sample.
$preview_for = function ( $kind, $rows ) {
	foreach ( $rows as $row ) {
		if ( ! empty( $row['to'] ) ) {
			return MMR_Mail::render( $kind, $row['to'][0]['name'], array( $row ) );
		}
	}
	return MMR_Mail::render( $kind, 'Justyna Sample', MMR_Mail::sample_rows( $kind ) );
};
$previews = array(
	'request'  => $preview_for( 'request', $requests ),
	'reminder' => $preview_for( 'reminder', $reminders ),
	'thanks'   => $preview_for( 'thanks', $thanks ),
);

$today = current_time( 'Y-m-d' );

/**
 * Split candidates into those with someone to e-mail and the rest, so the
 * rest can be folded away instead of crowding the list.
 *
 * @param array[] $rows Candidates.
 * @return array [ with, without ]
 */
$split = function ( array $rows ) {
	$with = array();
	$without = array();
	foreach ( $rows as $row ) {
		if ( empty( $row['to'] ) ) {
			$without[] = $row;
		} else {
			$with[] = $row;
		}
	}
	return array( $with, $without );
};

/**
 * Folded list of invoices nobody can be e-mailed about, with the reason.
 *
 * @param array[] $rows Candidates without a recipient.
 */
$nobody_list = function ( array $rows ) {
	if ( empty( $rows ) ) {
		return;
	}
	?>
	<details class="mmr-email-nobody">
		<summary>
			<?php
			/* translators: %d: number of invoices. */
			echo esc_html( sprintf( _n( '%d invoice with nobody to e-mail', '%d invoices with nobody to e-mail', count( $rows ), 'mm-register' ), count( $rows ) ) );
			?>
			<span class="mmr-muted"><?php esc_html_e( '— add a payment contact to the class, or the student’s e-mail', 'mm-register' ); ?></span>
		</summary>
		<ul>
			<?php foreach ( $rows as $row ) : ?>
				<li>
					<strong><?php echo esc_html( '' !== (string) $row['event']->doc_number ? $row['event']->doc_number : $row['event']->payer_label ); ?></strong>
					· <?php echo esc_html( $row['event']->payer_label ); ?>
					· <?php echo esc_html( MMR_Bank::money( $row['due_amount'] ) ); ?>
					— <span class="mmr-email-none"><?php echo esc_html( $row['reason'] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	</details>
	<?php
};
list( $requests_to, $requests_nobody ) = $split( $requests );
list( $reminders_to, $reminders_nobody ) = $split( $reminders );
list( $thanks_to, $thanks_nobody ) = $split( $thanks );

/**
 * Recipient cell: names and addresses, or why there is none.
 *
 * @param array $row Candidate row.
 * @return string HTML.
 */
$recipient_cell = function ( array $row ) {
	if ( empty( $row['to'] ) ) {
		return '<span class="mmr-email-none">' . esc_html( $row['reason'] ) . '</span>';
	}
	$out = array();
	foreach ( $row['to'] as $to ) {
		$out[] = '<strong>' . esc_html( $to['name'] ) . '</strong> <span class="mmr-muted">' . esc_html( $to['email'] ) . '</span>';
	}
	return implode( '<br>', $out );
};
?>
<div class="mmr-wrap mmr-emails">
	<h1 class="mmr-page-title"><?php esc_html_e( 'Events', 'mm-register' ); ?>
		<span class="mmr-week-range"><?php esc_html_e( 'Payment e-mails', 'mm-register' ); ?></span>
	</h1>
	<p><a href="<?php echo esc_url( mmr_page_url( 'events' ) ); ?>">&larr; <?php esc_html_e( 'Back to Events', 'mm-register' ); ?></a></p>

	<?php if ( is_array( $report ) && ( $report['skipped'] || $report['failed'] ) ) : ?>
		<div class="mmr-tool-card mmr-email-report">
			<?php if ( $report['failed'] ) : ?>
				<p class="mmr-inline-warning">
					<?php
					/* translators: %s: addresses. */
					echo esc_html( sprintf( __( 'Could not send to: %s. Check the site’s mail setup (an SMTP plugin is recommended).', 'mm-register' ), implode( ', ', $report['failed'] ) ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( $report['skipped'] ) : ?>
				<p><strong><?php esc_html_e( 'Not sent — nobody to e-mail:', 'mm-register' ); ?></strong></p>
				<ul class="mmr-warnings">
					<?php foreach ( $report['skipped'] as $message ) : ?>
						<li><?php echo esc_html( $message ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<?php /* ------------------------------------------------ Payment requests (2.13) */ ?>
	<h2><?php esc_html_e( 'New payment requests', 'mm-register' ); ?></h2>
	<p class="mmr-hint mmr-muted"><?php esc_html_e( 'Issued, unpaid invoices from the last 60 days whose payment request has not been sent yet — send these after the month’s settlement. Several invoices for the same person go in one e-mail.', 'mm-register' ); ?></p>
	<?php if ( empty( $requests ) ) : ?>
		<p><?php esc_html_e( 'No new invoices waiting for a payment request.', 'mm-register' ); ?></p>
	<?php elseif ( empty( $requests_to ) ) : ?>
		<p><?php esc_html_e( 'None of the new invoices has someone to e-mail yet.', 'mm-register' ); ?></p>
	<?php else : ?>
		<form method="post" class="mmr-email-form" data-confirm="<?php esc_attr_e( 'Send the ticked payment requests now?', 'mm-register' ); ?>">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="email_send">
			<input type="hidden" name="kind" value="request">
			<table class="widefat striped mmr-table mmr-email-table">
				<thead>
					<tr>
						<th class="mmr-check-col"><span class="screen-reader-text"><?php esc_html_e( 'Send', 'mm-register' ); ?></span></th>
						<th><?php esc_html_e( 'Invoice', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Who', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Issued', 'mm-register' ); ?></th>
						<th class="mmr-num"><?php esc_html_e( 'To pay', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Send to', 'mm-register' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $requests_to as $row ) :
					$event = $row['event'];
					?>
					<tr>
						<td class="mmr-check-cell">
							<input type="checkbox" name="event_ids[]" value="<?php echo esc_attr( $event->id ); ?>" checked
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: payer. */ __( 'Send payment request to %s', 'mm-register' ), $event->payer_label ) ); ?>">
						</td>
						<td><?php echo esc_html( '' !== (string) $event->doc_number ? $event->doc_number : '—' ); ?></td>
						<td>
							<?php echo esc_html( $event->payer_label ); ?>
							<?php $period = mmr_sanitize_period( (string) $event->source_period ); ?>
							<?php if ( $period ) : ?>
								<span class="mmr-muted mmr-small"><?php echo esc_html( mmr_period_label( $period ) ); ?></span>
							<?php endif; ?>
						</td>
						<td class="mmr-nowrap"><?php echo esc_html( mmr_date_label( $event->issue_date ) ); ?></td>
						<td class="mmr-num mmr-nowrap"><strong><?php echo esc_html( MMR_Bank::money( $row['due_amount'] ) ); ?></strong></td>
						<td><?php echo $recipient_cell( $row ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Send ticked payment requests', 'mm-register' ); ?></button></p>
		</form>
	<?php endif; ?>
	<?php $nobody_list( $requests_nobody ); ?>

	<?php /* ------------------------------------------------ Reminders */ ?>
	<h2><?php esc_html_e( 'Payment reminders', 'mm-register' ); ?></h2>
	<p class="mmr-hint mmr-muted">
		<?php
		echo esc_html( sprintf(
			/* translators: 1: days after issue, 2: days between reminders. */
			__( 'Unpaid invoices issued at least %1$d days ago. Rows not reminded in the last %2$d days start ticked. Several invoices for the same person go in one e-mail.', 'mm-register' ),
			(int) $settings['remind_after'],
			(int) $settings['remind_every']
		) );
		?>
	</p>
	<?php if ( empty( $reminders ) ) : ?>
		<p><?php esc_html_e( 'Nothing to remind — every invoice old enough is paid.', 'mm-register' ); ?></p>
	<?php elseif ( empty( $reminders_to ) ) : ?>
		<p><?php esc_html_e( 'None of the unpaid invoices has someone to e-mail yet.', 'mm-register' ); ?></p>
	<?php else : ?>
		<form method="post" class="mmr-email-form" data-confirm="<?php esc_attr_e( 'Send the ticked reminders now?', 'mm-register' ); ?>">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="email_send">
			<input type="hidden" name="kind" value="reminder">
			<table class="widefat striped mmr-table mmr-email-table">
				<thead>
					<tr>
						<th class="mmr-check-col"><span class="screen-reader-text"><?php esc_html_e( 'Send', 'mm-register' ); ?></span></th>
						<th><?php esc_html_e( 'Invoice', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Who', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Issued', 'mm-register' ); ?></th>
						<th class="mmr-num"><?php esc_html_e( 'Still to pay', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Send to', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Sent so far', 'mm-register' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $reminders_to as $row ) :
					$event = $row['event'];
					$days = (int) floor( ( strtotime( $today ) - strtotime( $event->issue_date ) ) / DAY_IN_SECONDS );
					$can = ! empty( $row['to'] );
					?>
					<tr class="<?php echo $can ? '' : 'mmr-email-row--none'; ?>">
						<td class="mmr-check-cell">
							<?php if ( $can ) : ?>
								<input type="checkbox" name="event_ids[]" value="<?php echo esc_attr( $event->id ); ?>" <?php checked( $row['due'] ); ?>
									aria-label="<?php echo esc_attr( sprintf( /* translators: %s: payer. */ __( 'Remind %s', 'mm-register' ), $event->payer_label ) ); ?>">
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( '' !== (string) $event->doc_number ? $event->doc_number : '—' ); ?></td>
						<td><?php echo esc_html( $event->payer_label ); ?></td>
						<td class="mmr-nowrap">
							<?php echo esc_html( mmr_date_label( $event->issue_date ) ); ?>
							<span class="mmr-muted mmr-small"><?php echo esc_html( sprintf( /* translators: %d: days. */ _n( '%d day ago', '%d days ago', $days, 'mm-register' ), $days ) ); ?></span>
						</td>
						<td class="mmr-num mmr-nowrap">
							<strong><?php echo esc_html( MMR_Bank::money( $row['due_amount'] ) ); ?></strong>
							<?php if ( $row['paid_part'] ) : ?>
								<span class="mmr-muted mmr-small"><?php echo esc_html( sprintf( /* translators: %s: amount. */ __( 'of %s', 'mm-register' ), MMR_Bank::money( $row['amount'] ) ) ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo $recipient_cell( $row ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td class="mmr-small"><?php echo esc_html( MMR_Mail::history_label( $row['history'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Send ticked reminders', 'mm-register' ); ?></button></p>
		</form>
	<?php endif; ?>
	<?php $nobody_list( $reminders_nobody ); ?>

	<?php /* ------------------------------------------------ Thank-yous */ ?>
	<h2><?php esc_html_e( 'Thank-you e-mails not sent yet', 'mm-register' ); ?></h2>
	<p class="mmr-hint mmr-muted"><?php esc_html_e( 'Payments from the last 60 days without a thank-you — for example ones ticked PAID by hand. The bank statement sends its own when you press Apply.', 'mm-register' ); ?></p>
	<?php if ( empty( $thanks ) ) : ?>
		<p><?php esc_html_e( 'Everyone who paid recently has been thanked.', 'mm-register' ); ?></p>
	<?php elseif ( empty( $thanks_to ) ) : ?>
		<p><?php esc_html_e( 'Nobody to thank by e-mail among the recent payments.', 'mm-register' ); ?></p>
	<?php else : ?>
		<form method="post" class="mmr-email-form" data-confirm="<?php esc_attr_e( 'Send the ticked thank-you e-mails now?', 'mm-register' ); ?>">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="email_send">
			<input type="hidden" name="kind" value="thanks">
			<table class="widefat striped mmr-table mmr-email-table">
				<thead>
					<tr>
						<th class="mmr-check-col"><span class="screen-reader-text"><?php esc_html_e( 'Send', 'mm-register' ); ?></span></th>
						<th><?php esc_html_e( 'Invoice', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Who', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Paid', 'mm-register' ); ?></th>
						<th class="mmr-num"><?php esc_html_e( 'Amount', 'mm-register' ); ?></th>
						<th><?php esc_html_e( 'Send to', 'mm-register' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $thanks_to as $row ) :
					$event = $row['event'];
					$can = ! empty( $row['to'] );
					?>
					<tr class="<?php echo $can ? '' : 'mmr-email-row--none'; ?>">
						<td class="mmr-check-cell">
							<?php if ( $can ) : ?>
								<input type="checkbox" name="event_ids[]" value="<?php echo esc_attr( $event->id ); ?>"
									aria-label="<?php echo esc_attr( sprintf( /* translators: %s: payer. */ __( 'Thank %s', 'mm-register' ), $event->payer_label ) ); ?>">
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( '' !== (string) $event->doc_number ? $event->doc_number : '—' ); ?></td>
						<td><?php echo esc_html( $event->payer_label ); ?></td>
						<td class="mmr-nowrap"><?php echo esc_html( mmr_date_label( $event->paid_date ) ); ?></td>
						<td class="mmr-num mmr-nowrap"><?php echo esc_html( MMR_Bank::money( $row['amount'] ) ); ?></td>
						<td><?php echo $recipient_cell( $row ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Send ticked thank-yous', 'mm-register' ); ?></button></p>
		</form>
	<?php endif; ?>
	<?php $nobody_list( $thanks_nobody ); ?>

	<?php /* ------------------------------------------------ Settings */ ?>
	<h2><?php esc_html_e( 'E-mail texts and settings', 'mm-register' ); ?></h2>
	<p class="mmr-hint mmr-muted"><?php esc_html_e( 'Placeholders: {name} (first name), {full_name}, {document}, {amount}, {month} (lessons’ month), {issue_date}, {due_date} (issue date + "remind after" days), {paid_date}. A blank line starts a new paragraph. The invoice table and "How to pay" box are added automatically.', 'mm-register' ); ?></p>

	<div class="mmr-email-settings">
		<form method="post" class="mmr-tool-card mmr-email-settings-form">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="email_settings">

			<h3><?php esc_html_e( 'Payment request', 'mm-register' ); ?></h3>
			<label><?php esc_html_e( 'Subject', 'mm-register' ); ?><input type="text" name="request_subject" value="<?php echo esc_attr( $settings['request_subject'] ); ?>" class="large-text"></label>
			<label><?php esc_html_e( 'Heading', 'mm-register' ); ?><input type="text" name="request_heading" value="<?php echo esc_attr( $settings['request_heading'] ); ?>" class="large-text"></label>
			<label><?php esc_html_e( 'Message', 'mm-register' ); ?><textarea name="request_body" rows="4" class="large-text"><?php echo esc_textarea( $settings['request_body'] ); ?></textarea></label>

			<h3><?php esc_html_e( 'Reminder', 'mm-register' ); ?></h3>
			<label><?php esc_html_e( 'Subject', 'mm-register' ); ?><input type="text" name="reminder_subject" value="<?php echo esc_attr( $settings['reminder_subject'] ); ?>" class="large-text"></label>
			<label><?php esc_html_e( 'Heading', 'mm-register' ); ?><input type="text" name="reminder_heading" value="<?php echo esc_attr( $settings['reminder_heading'] ); ?>" class="large-text"></label>
			<label><?php esc_html_e( 'Message', 'mm-register' ); ?><textarea name="reminder_body" rows="5" class="large-text"><?php echo esc_textarea( $settings['reminder_body'] ); ?></textarea></label>
			<label><?php esc_html_e( 'How to pay (shown in requests and reminders)', 'mm-register' ); ?><textarea name="payment_details" rows="3" class="large-text" placeholder="<?php esc_attr_e( "Bank transfer to: Mariusz Mirecki\nAccount: …\nTitle: the invoice number", 'mm-register' ); ?>"><?php echo esc_textarea( $settings['payment_details'] ); ?></textarea></label>
			<div class="mmr-email-inline">
				<label><?php esc_html_e( 'Remind after (days from issue)', 'mm-register' ); ?><input type="number" min="1" max="365" name="remind_after" value="<?php echo esc_attr( $settings['remind_after'] ); ?>"></label>
				<label><?php esc_html_e( 'Then again every (days)', 'mm-register' ); ?><input type="number" min="1" max="365" name="remind_every" value="<?php echo esc_attr( $settings['remind_every'] ); ?>"></label>
			</div>

			<h3><?php esc_html_e( 'Thank-you', 'mm-register' ); ?></h3>
			<label><?php esc_html_e( 'Subject', 'mm-register' ); ?><input type="text" name="thanks_subject" value="<?php echo esc_attr( $settings['thanks_subject'] ); ?>" class="large-text"></label>
			<label><?php esc_html_e( 'Heading', 'mm-register' ); ?><input type="text" name="thanks_heading" value="<?php echo esc_attr( $settings['thanks_heading'] ); ?>" class="large-text"></label>
			<label><?php esc_html_e( 'Message', 'mm-register' ); ?><textarea name="thanks_body" rows="4" class="large-text"><?php echo esc_textarea( $settings['thanks_body'] ); ?></textarea></label>

			<h3><?php esc_html_e( 'Both', 'mm-register' ); ?></h3>
			<label><?php esc_html_e( 'Signature', 'mm-register' ); ?><textarea name="signature" rows="3" class="large-text"><?php echo esc_textarea( $settings['signature'] ); ?></textarea></label>
			<label><?php esc_html_e( 'Footer line', 'mm-register' ); ?><input type="text" name="footer" value="<?php echo esc_attr( $settings['footer'] ); ?>" class="large-text"></label>
			<div class="mmr-email-inline">
				<label><?php esc_html_e( 'From name', 'mm-register' ); ?><input type="text" name="from_name" value="<?php echo esc_attr( $settings['from_name'] ); ?>"></label>
				<label><?php esc_html_e( 'From address', 'mm-register' ); ?><input type="email" name="from_email" value="<?php echo esc_attr( $settings['from_email'] ); ?>" placeholder="<?php esc_attr_e( 'site default', 'mm-register' ); ?>"></label>
				<label><?php esc_html_e( 'Replies go to', 'mm-register' ); ?><input type="email" name="reply_to" value="<?php echo esc_attr( $settings['reply_to'] ); ?>" placeholder="hi@thebluetree.pl"></label>
			</div>
			<label><?php esc_html_e( 'Header image URL', 'mm-register' ); ?><input type="url" name="header_image" value="<?php echo esc_attr( $settings['header_image'] ); ?>" class="large-text"></label>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save e-mail settings', 'mm-register' ); ?></button></p>
		</form>

		<div class="mmr-email-previews">
			<?php foreach ( array( 'request' => __( 'Payment request preview', 'mm-register' ), 'reminder' => __( 'Reminder preview', 'mm-register' ), 'thanks' => __( 'Thank-you preview', 'mm-register' ) ) as $kind => $title ) : ?>
				<div class="mmr-email-preview">
					<div class="mmr-email-preview__head">
						<strong><?php echo esc_html( $title ); ?></strong>
						<span class="mmr-muted mmr-small"><?php echo esc_html( $previews[ $kind ]['subject'] ); ?></span>
						<form method="post" class="mmr-inline-form">
							<?php wp_nonce_field( 'mmr_form' ); ?>
							<input type="hidden" name="mmr_action" value="email_test">
							<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
							<button type="submit" class="button button-small">
								<?php
								/* translators: %s: address. */
								echo esc_html( sprintf( __( 'Send a test to %s', 'mm-register' ), $test_to ) );
								?>
							</button>
						</form>
					</div>
					<iframe class="mmr-email-frame" title="<?php echo esc_attr( $title ); ?>" sandbox="" srcdoc="<?php echo htmlspecialchars( $previews[ $kind ]['html'], ENT_QUOTES, 'UTF-8', true ); // Encode everything, entities included, so the frame gets the exact HTML. ?>"></iframe>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
</div>
