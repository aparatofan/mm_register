<?php
/**
 * Events → Emails (2.12): payment requests (2.13), reminders, thank-yous
 * and their settings — as folded categories with Skip / Restore (2.18).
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

	<?php
	/*
	 * 2.18: the three lists are folded categories at the top, each with its
	 * counts in the summary; open one to see and send its e-mails. Any row
	 * can be skipped ("Skip" — not needed, e.g. you contacted them another
	 * way): it leaves the list unsent and can be restored from "Skipped".
	 * The category acted on last stays open after the page reloads.
	 */
	$open = isset( $_GET['open'] ) ? sanitize_key( wp_unslash( $_GET['open'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

	$categories = array(
		'request'  => array(
			'title'  => __( 'New payment requests', 'mm-register' ),
			'hint'   => __( 'Issued, unpaid invoices from the last 60 days whose payment request has not been sent yet — send these after the month’s settlement.', 'mm-register' ),
			'rows'   => $requests,
			'button' => __( 'Send ticked payment requests', 'mm-register' ),
			'ask'    => __( 'Send the ticked payment requests now?', 'mm-register' ),
			'empty'  => __( 'No new invoices waiting for a payment request.', 'mm-register' ),
		),
		'reminder' => array(
			'title'  => __( 'Payment reminders', 'mm-register' ),
			'hint'   => sprintf(
				/* translators: 1: days after issue, 2: days between reminders. */
				__( 'Unpaid invoices issued at least %1$d days ago. Rows not reminded in the last %2$d days start ticked. A skipped reminder comes back after %2$d days if the invoice is still unpaid.', 'mm-register' ),
				(int) $settings['remind_after'],
				(int) $settings['remind_every']
			),
			'rows'   => $reminders,
			'button' => __( 'Send ticked reminders', 'mm-register' ),
			'ask'    => __( 'Send the ticked reminders now?', 'mm-register' ),
			'empty'  => __( 'Nothing to remind — every invoice old enough is paid.', 'mm-register' ),
		),
		'thanks'   => array(
			'title'  => __( 'Thank-you e-mails', 'mm-register' ),
			'hint'   => __( 'Payments from the last 60 days without a thank-you — for example ones ticked PAID by hand. The bank statement sends its own when you press Apply.', 'mm-register' ),
			'rows'   => $thanks,
			'button' => __( 'Send ticked thank-yous', 'mm-register' ),
			'ask'    => __( 'Send the ticked thank-you e-mails now?', 'mm-register' ),
			'empty'  => __( 'Everyone who paid recently has been thanked.', 'mm-register' ),
		),
	);

	$doc_of = function ( $event ) {
		return '' !== (string) $event->doc_number ? $event->doc_number : '—';
	};
	?>

	<div class="mmr-email-cats">
	<?php foreach ( $categories as $kind => $cat ) :
		$ready = array();
		$nobody = array();
		$skipped = array();
		foreach ( $cat['rows'] as $row ) {
			if ( ! empty( $row['dismissed'] ) ) {
				$skipped[] = $row;
			} elseif ( empty( $row['to'] ) ) {
				$nobody[] = $row;
			} else {
				$ready[] = $row;
			}
		}
		$dismiss_form = 'mmr-email-dismiss-' . $kind;
		?>
		<?php /* Skip / restore buttons in the rows submit this small form (HTML form attribute), so they never trigger the send. */ ?>
		<form method="post" id="<?php echo esc_attr( $dismiss_form ); ?>" class="mmr-email-dismiss-form">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="email_dismiss">
			<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
		</form>

		<details class="mmr-email-cat mmr-email-cat--<?php echo esc_attr( $kind ); ?>"<?php echo $open === $kind ? ' open' : ''; ?>>
			<summary>
				<span class="mmr-email-cat__title"><?php echo esc_html( $cat['title'] ); ?></span>
				<span class="mmr-email-cat__counts">
					<?php if ( $ready ) : ?>
						<span class="mmr-email-count mmr-email-count--ready"><?php echo esc_html( sprintf( /* translators: %d: number of e-mails. */ _n( '%d to send', '%d to send', count( $ready ), 'mm-register' ), count( $ready ) ) ); ?></span>
					<?php endif; ?>
					<?php if ( $nobody ) : ?>
						<span class="mmr-email-count mmr-email-count--nobody"><?php echo esc_html( sprintf( /* translators: %d: number of invoices. */ _n( '%d nobody to e-mail', '%d nobody to e-mail', count( $nobody ), 'mm-register' ), count( $nobody ) ) ); ?></span>
					<?php endif; ?>
					<?php if ( $skipped ) : ?>
						<span class="mmr-email-count"><?php echo esc_html( sprintf( /* translators: %d: number of e-mails. */ _n( '%d skipped', '%d skipped', count( $skipped ), 'mm-register' ), count( $skipped ) ) ); ?></span>
					<?php endif; ?>
					<?php if ( ! $ready && ! $nobody && ! $skipped ) : ?>
						<span class="mmr-email-count"><?php esc_html_e( 'nothing waiting', 'mm-register' ); ?></span>
					<?php endif; ?>
				</span>
			</summary>

			<div class="mmr-email-cat__body">
				<p class="mmr-hint mmr-muted"><?php echo esc_html( $cat['hint'] ); ?></p>

				<?php if ( ! $ready && ! $nobody && ! $skipped ) : ?>
					<p><?php echo esc_html( $cat['empty'] ); ?></p>
				<?php endif; ?>

				<?php if ( $ready ) : ?>
					<form method="post" class="mmr-email-form" data-confirm="<?php echo esc_attr( $cat['ask'] ); ?>">
						<?php wp_nonce_field( 'mmr_form' ); ?>
						<input type="hidden" name="mmr_action" value="email_send">
						<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
						<table class="widefat striped mmr-table mmr-email-table">
							<thead>
								<tr>
									<th class="mmr-check-col"><span class="screen-reader-text"><?php esc_html_e( 'Send', 'mm-register' ); ?></span></th>
									<th><?php esc_html_e( 'Invoice', 'mm-register' ); ?></th>
									<th><?php esc_html_e( 'Who', 'mm-register' ); ?></th>
									<th><?php echo esc_html( 'thanks' === $kind ? __( 'Paid', 'mm-register' ) : __( 'Issued', 'mm-register' ) ); ?></th>
									<th class="mmr-num"><?php echo esc_html( 'thanks' === $kind ? __( 'Amount', 'mm-register' ) : __( 'To pay', 'mm-register' ) ); ?></th>
									<th><?php esc_html_e( 'Send to', 'mm-register' ); ?></th>
									<?php if ( 'reminder' === $kind ) : ?>
										<th><?php esc_html_e( 'Sent so far', 'mm-register' ); ?></th>
									<?php endif; ?>
									<th class="mmr-email-skip-col"><span class="screen-reader-text"><?php esc_html_e( 'Skip', 'mm-register' ); ?></span></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $ready as $row ) :
								$event = $row['event'];
								$ticked = 'request' === $kind || ( 'reminder' === $kind && $row['due'] );
								?>
								<tr>
									<td class="mmr-check-cell">
										<input type="checkbox" name="event_ids[]" value="<?php echo esc_attr( $event->id ); ?>" <?php checked( $ticked ); ?>
											aria-label="<?php echo esc_attr( sprintf( /* translators: %s: payer. */ __( 'Send to %s', 'mm-register' ), $event->payer_label ) ); ?>">
									</td>
									<td><?php echo esc_html( $doc_of( $event ) ); ?></td>
									<td>
										<?php echo esc_html( $event->payer_label ); ?>
										<?php $period = mmr_sanitize_period( (string) $event->source_period ); ?>
										<?php if ( $period && 'thanks' !== $kind ) : ?>
											<span class="mmr-muted mmr-small"><?php echo esc_html( mmr_period_label( $period ) ); ?></span>
										<?php endif; ?>
									</td>
									<td class="mmr-nowrap">
										<?php if ( 'thanks' === $kind ) : ?>
											<?php echo esc_html( mmr_date_label( $event->paid_date ) ); ?>
										<?php else : ?>
											<?php echo esc_html( mmr_date_label( $event->issue_date ) ); ?>
											<?php if ( 'reminder' === $kind ) :
												$days = (int) floor( ( strtotime( $today ) - strtotime( $event->issue_date ) ) / DAY_IN_SECONDS ); ?>
												<span class="mmr-muted mmr-small"><?php echo esc_html( sprintf( /* translators: %d: days. */ _n( '%d day ago', '%d days ago', $days, 'mm-register' ), $days ) ); ?></span>
											<?php endif; ?>
										<?php endif; ?>
									</td>
									<td class="mmr-num mmr-nowrap">
										<strong><?php echo esc_html( MMR_Bank::money( $row['due_amount'] ) ); ?></strong>
										<?php if ( ! empty( $row['paid_part'] ) ) : ?>
											<span class="mmr-muted mmr-small"><?php echo esc_html( sprintf( /* translators: %s: amount. */ __( 'of %s', 'mm-register' ), MMR_Bank::money( $row['amount'] ) ) ); ?></span>
										<?php endif; ?>
									</td>
									<td><?php echo $recipient_cell( $row ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
									<?php if ( 'reminder' === $kind ) : ?>
										<td class="mmr-small"><?php echo esc_html( MMR_Mail::history_label( $row['history'] ) ); ?></td>
									<?php endif; ?>
									<td class="mmr-email-skip-cell">
										<button type="submit" form="<?php echo esc_attr( $dismiss_form ); ?>" name="event_id" value="<?php echo esc_attr( $event->id ); ?>" class="button-link mmr-email-skip"
											title="<?php esc_attr_e( 'Not needed — remove from this list without sending', 'mm-register' ); ?>"><?php esc_html_e( 'Skip', 'mm-register' ); ?></button>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<p><button type="submit" class="button button-primary"><?php echo esc_html( $cat['button'] ); ?></button></p>
					</form>
				<?php endif; ?>

				<?php if ( $nobody ) : ?>
					<details class="mmr-email-nobody">
						<summary>
							<?php echo esc_html( sprintf( /* translators: %d: number of invoices. */ _n( '%d invoice with nobody to e-mail', '%d invoices with nobody to e-mail', count( $nobody ), 'mm-register' ), count( $nobody ) ) ); ?>
							<span class="mmr-muted"><?php esc_html_e( '— add a payment contact to the class, or the student’s e-mail; or skip it', 'mm-register' ); ?></span>
						</summary>
						<ul>
							<?php foreach ( $nobody as $row ) : ?>
								<li>
									<strong><?php echo esc_html( '' !== (string) $row['event']->doc_number ? $row['event']->doc_number : $row['event']->payer_label ); ?></strong>
									· <?php echo esc_html( $row['event']->payer_label ); ?>
									· <?php echo esc_html( MMR_Bank::money( $row['due_amount'] ) ); ?>
									— <span class="mmr-email-none"><?php echo esc_html( $row['reason'] ); ?></span>
									<button type="submit" form="<?php echo esc_attr( $dismiss_form ); ?>" name="event_id" value="<?php echo esc_attr( $row['event']->id ); ?>" class="button-link mmr-email-skip"><?php esc_html_e( 'Skip', 'mm-register' ); ?></button>
								</li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endif; ?>

				<?php if ( $skipped ) : ?>
					<details class="mmr-email-nobody mmr-email-skipped">
						<summary><?php echo esc_html( sprintf( /* translators: %d: number of e-mails. */ _n( '%d skipped — not sent', '%d skipped — not sent', count( $skipped ), 'mm-register' ), count( $skipped ) ) ); ?></summary>
						<ul>
							<?php foreach ( $skipped as $row ) : ?>
								<li>
									<strong><?php echo esc_html( '' !== (string) $row['event']->doc_number ? $row['event']->doc_number : $row['event']->payer_label ); ?></strong>
									· <?php echo esc_html( $row['event']->payer_label ); ?>
									· <?php echo esc_html( MMR_Bank::money( $row['due_amount'] ) ); ?>
									<button type="submit" form="<?php echo esc_attr( $dismiss_form ); ?>" name="restore_id" value="<?php echo esc_attr( $row['event']->id ); ?>" class="button-link"><?php esc_html_e( 'Restore', 'mm-register' ); ?></button>
								</li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endif; ?>
			</div>
		</details>
	<?php endforeach; ?>
	</div>

	<details class="mmr-email-cat mmr-email-cat--settings"<?php echo 'settings' === $open ? ' open' : ''; ?>>
		<summary><span class="mmr-email-cat__title"><?php esc_html_e( 'E-mail texts and settings', 'mm-register' ); ?></span></summary>
		<div class="mmr-email-cat__body">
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
	</details>
</div>
