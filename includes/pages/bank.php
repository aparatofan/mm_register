<?php
/**
 * Events → Bank statement: upload a bank export, review how each incoming
 * payment matches the unpaid Events, apply the ticked rows.
 *
 * Nothing is written until Apply. The matching is re-run on every view
 * against the live register, so a payment marked paid by hand in the
 * meantime simply drops out of the proposals.
 *
 * @package MM_Register
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$user_id = get_current_user_id();
$preview = get_transient( MMR_Bank::PREVIEW_KEY . $user_id );
$report = get_transient( MMR_Bank::RESULT_KEY . $user_id );
if ( $report ) {
	delete_transient( MMR_Bank::RESULT_KEY . $user_id );
}
$ignored_accounts = MMR_Bank::ignored_accounts();
$ignored_names = MMR_Bank::ignored_names();

$rows = array();
$events = array();
if ( is_array( $preview ) ) {
	$review = MMR_Bank::review( $preview );
	$rows = $review['rows'];
	$events = $review['events'];
}

$status_labels = array(
	'match'   => __( 'Matched', 'mm-register' ),
	'suggest' => __( 'Suggested', 'mm-register' ),
	'check'   => __( 'Check', 'mm-register' ),
	'ignored' => __( 'Ignored', 'mm-register' ),
	'done'    => __( 'Imported', 'mm-register' ),
);
$counts = array_fill_keys( array_keys( $status_labels ), 0 );
foreach ( $rows as $row ) {
	$counts[ $row['status'] ]++;
}

// Unpaid events for the "pick another" lists, newest first.
$open_events = array_filter( $events, array( 'MMR_Bank', 'is_open' ) );
uasort( $open_events, function ( $a, $b ) {
	return strcmp( $b['issue_date'], $a['issue_date'] ) ?: $b['id'] - $a['id'];
} );

/**
 * One-line label of an event for the review.
 *
 * @param array $event Matcher event.
 * @return string
 */
$event_label = function ( array $event ) {
	$parts = array();
	if ( '' !== $event['doc_number'] ) {
		$parts[] = $event['doc_number'];
	}
	$parts[] = $event['payer_label'];
	$due = MMR_Bank::money( $event['remaining'] );
	if ( $event['remaining'] < $event['amount'] ) {
		/* translators: 1: still due, 2: full amount. */
		$due = sprintf( __( '%1$s due of %2$s', 'mm-register' ), $due, MMR_Bank::money( $event['amount'] ) );
	}
	$parts[] = $due;
	$parts[] = mmr_date_label( $event['issue_date'] );
	return implode( ' · ', $parts );
};

// Order: what needs attention after what is ready, imported last.
$order = array( 'match' => 0, 'suggest' => 1, 'check' => 2, 'ignored' => 3, 'done' => 4 );
$sorted = $rows;
uasort( $sorted, function ( $a, $b ) use ( $order ) {
	return ( $order[ $a['status'] ] - $order[ $b['status'] ] ) ?: strcmp( $a['date'], $b['date'] );
} );
?>
<div class="mmr-wrap mmr-bank">
	<h1 class="mmr-page-title"><?php esc_html_e( 'Events', 'mm-register' ); ?>
		<span class="mmr-week-range"><?php esc_html_e( 'Bank statement', 'mm-register' ); ?></span>
	</h1>
	<p><a href="<?php echo esc_url( mmr_page_url( 'events' ) ); ?>">&larr; <?php esc_html_e( 'Back to Events', 'mm-register' ); ?></a></p>

	<div class="mmr-tool-card mmr-bank-upload">
		<form method="post" enctype="multipart/form-data">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="bank_preview">
			<label for="mmr-bank-file"><strong><?php esc_html_e( 'Bank statement (CSV)', 'mm-register' ); ?></strong></label>
			<input type="file" id="mmr-bank-file" name="statement" accept=".csv,text/csv" required>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Read statement', 'mm-register' ); ?></button>
		</form>
		<p class="mmr-hint mmr-muted"><?php esc_html_e( 'mBank: export the account history as CSV. Only incoming payments are read. Nothing changes until you review the matches below and press Apply; a statement that overlaps an earlier one is safe — lines already imported are skipped.', 'mm-register' ); ?></p>
	</div>

	<?php if ( is_array( $report ) && ( $report['done'] || $report['errors'] ) ) : ?>
		<div class="mmr-tool-card mmr-bank-report">
			<h2><?php esc_html_e( 'Last apply', 'mm-register' ); ?></h2>
			<?php if ( $report['errors'] ) : ?>
				<ul class="mmr-warnings">
					<?php foreach ( $report['errors'] as $message ) : ?>
						<li class="mmr-inline-warning"><?php echo esc_html( $message ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $report['done'] ) : ?>
				<ul>
					<?php foreach ( $report['done'] as $message ) : ?>
						<li><?php echo esc_html( $message ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<?php if ( is_array( $preview ) ) : ?>
		<div class="mmr-toolbar mmr-bank-toolbar">
			<div class="mmr-totals">
				<?php foreach ( $status_labels as $key => $label ) :
					if ( ! $counts[ $key ] ) {
						continue;
					} ?>
					<span class="mmr-total-chip mmr-bank-chip--<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?>: <strong><?php echo (int) $counts[ $key ]; ?></strong></span>
				<?php endforeach; ?>
				<?php if ( ! empty( $preview['outgoing'] ) ) : ?>
					<span class="mmr-muted">
						<?php
						/* translators: %d: number of outgoing transactions. */
						echo esc_html( sprintf( _n( '%d outgoing payment skipped', '%d outgoing payments skipped', (int) $preview['outgoing'], 'mm-register' ), (int) $preview['outgoing'] ) );
						?>
					</span>
				<?php endif; ?>
			</div>
			<span class="mmr-muted"><?php echo esc_html( $preview['file'] ); ?></span>
		</div>

		<?php if ( empty( $rows ) || count( $rows ) === $counts['done'] ) : ?>
			<p><?php echo esc_html( empty( $rows ) ? __( 'No incoming payments in this statement.', 'mm-register' ) : __( 'Every payment in this statement has been imported already.', 'mm-register' ) ); ?></p>
		<?php else : ?>
		<form method="post" class="mmr-bank-form" data-confirm="<?php esc_attr_e( 'Apply the ticked rows? Events are marked paid on the bank date.', 'mm-register' ); ?>">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="bank_apply">
			<table class="widefat mmr-table mmr-bank-table">
				<thead>
					<tr>
						<th class="mmr-check-col"><span class="screen-reader-text"><?php esc_html_e( 'Apply', 'mm-register' ); ?></span></th>
						<th class="mmr-bank-col-date"><?php esc_html_e( 'Date', 'mm-register' ); ?></th>
						<th class="mmr-bank-col-from"><?php esc_html_e( 'From', 'mm-register' ); ?></th>
						<th class="mmr-num mmr-bank-col-amount"><?php esc_html_e( 'Amount', 'mm-register' ); ?></th>
						<th class="mmr-bank-col-match"><?php esc_html_e( 'Match', 'mm-register' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $sorted as $i => $row ) :
					// Lines imported from an earlier statement are only counted.
					if ( 'done' === $row['status'] ) {
						continue;
					}
					$name = "lines[{$i}]";
					$status = $row['status'];
					$editable = in_array( $status, array( 'match', 'suggest', 'check' ), true );
					$who = '' !== $row['counterparty'] ? $row['counterparty'] : __( '(no name)', 'mm-register' );
					?>
					<tr class="mmr-bank-row mmr-bank-row--<?php echo esc_attr( $status ); ?>" data-status="<?php echo esc_attr( $status ); ?>">
						<td class="mmr-check-cell">
							<?php if ( $editable ) : ?>
								<input type="checkbox" class="mmr-bank-apply" name="<?php echo esc_attr( $name ); ?>[apply]" value="1" <?php checked( $row['apply'] ); ?>
									aria-label="<?php echo esc_attr( sprintf( /* translators: 1: payer, 2: amount. */ __( 'Apply %1$s, %2$s', 'mm-register' ), $who, MMR_Bank::money( $row['amount'] ) ) ); ?>">
							<?php endif; ?>
						</td>
						<td class="mmr-nowrap"><?php echo esc_html( mmr_date_label( $row['date'] ) ); ?></td>
						<td class="mmr-bank-from">
							<strong title="<?php echo esc_attr( $row['description'] ); ?>"><?php echo esc_html( $who ); ?></strong>
							<?php if ( '' !== $row['title'] ) : ?>
								<span class="mmr-muted mmr-small mmr-bank-title"><?php echo esc_html( $row['title'] ); ?></span>
							<?php endif; ?>
						</td>
						<td class="mmr-num mmr-nowrap"><strong><?php echo esc_html( MMR_Bank::money( $row['amount'] ) ); ?></strong>
							<?php if ( 'PLN' !== $row['currency'] ) : ?>
								<span class="mmr-muted"><?php echo esc_html( $row['currency'] ); ?></span>
							<?php endif; ?>
						</td>
						<td class="mmr-bank-match">
							<span class="mmr-status-chip mmr-bank-chip--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $status_labels[ $status ] ); ?></span>
							<span class="mmr-bank-reason"><?php echo esc_html( $row['reason'] ); ?></span>

							<?php if ( $editable ) : ?>
								<?php if ( $row['events'] ) : ?>
									<ul class="mmr-bank-events">
										<?php foreach ( $row['events'] as $event_id ) :
											if ( ! isset( $events[ $event_id ] ) ) {
												continue;
											} ?>
											<li><label>
												<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[events][]" value="<?php echo esc_attr( $event_id ); ?>" checked>
												<?php echo esc_html( $event_label( $events[ $event_id ] ) ); ?>
											</label></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>
								<?php if ( 'partial' === $row['mode'] ) : ?>
									<p class="mmr-muted mmr-small"><?php esc_html_e( 'Partial: applying adds a note and leaves the event unpaid.', 'mm-register' ); ?></p>
								<?php endif; ?>
								<?php /* Ready rows keep the extra choices folded away; a row to check shows them. */ ?>
								<details class="mmr-bank-more"<?php echo 'check' === $status ? ' open' : ''; ?>>
								<summary><?php esc_html_e( 'Change…', 'mm-register' ); ?></summary>
								<div class="mmr-bank-controls">
									<label class="screen-reader-text" for="mmr-bank-pick-<?php echo esc_attr( $i ); ?>"><?php esc_html_e( 'Add another unpaid event', 'mm-register' ); ?></label>
									<select id="mmr-bank-pick-<?php echo esc_attr( $i ); ?>" class="mmr-bank-pick" name="<?php echo esc_attr( $name ); ?>[pick]">
										<option value=""><?php echo esc_html( $row['events'] ? __( '+ add another unpaid event…', 'mm-register' ) : __( 'Pick the unpaid event this pays…', 'mm-register' ) ); ?></option>
										<?php foreach ( $open_events as $event_id => $event ) :
											if ( in_array( $event_id, $row['events'], true ) ) {
												continue;
											} ?>
											<option value="<?php echo esc_attr( $event_id ); ?>"><?php echo esc_html( $event_label( $event ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<label class="mmr-check"><input type="checkbox" class="mmr-bank-ignore" name="<?php echo esc_attr( $name ); ?>[ignore]" value="1"> <?php esc_html_e( 'Not a client payment', 'mm-register' ); ?></label>
									<?php if ( '' !== $row['account'] ) : ?>
										<label class="mmr-check"><input type="checkbox" class="mmr-bank-ignore" name="<?php echo esc_attr( $name ); ?>[ignore_account]" value="1">
											<?php
											/* translators: %s: last four digits of the account. */
											echo esc_html( sprintf( __( 'Always ignore account …%s', 'mm-register' ), substr( $row['account'], -4 ) ) );
											?>
										</label>
									<?php elseif ( '' !== $row['counterparty'] ) : ?>
										<label class="mmr-check"><input type="checkbox" class="mmr-bank-ignore" name="<?php echo esc_attr( $name ); ?>[ignore_name]" value="1">
											<?php
											/* translators: %s: payer name. */
											echo esc_html( sprintf( __( 'Always ignore %s', 'mm-register' ), $row['counterparty'] ) );
											?>
										</label>
									<?php endif; ?>
								</div>
								</details>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="mmr-bank-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Apply ticked rows', 'mm-register' ); ?></button>
				<?php /* 2.12: thank-you e-mails for the payments marked paid. */ ?>
				<label class="mmr-check"><input type="checkbox" name="send_thanks" value="1" checked> <?php esc_html_e( 'Send thank-you e-mails', 'mm-register' ); ?></label>
				<?php if ( $counts['suggest'] ) : ?>
					<button type="button" class="button mmr-bank-tick-suggested"><?php esc_html_e( 'Tick all suggestions', 'mm-register' ); ?></button>
				<?php endif; ?>
				<span class="mmr-muted mmr-small"><?php esc_html_e( 'Unticked rows are left for later — they will show again next time.', 'mm-register' ); ?></span>
			</p>
		</form>
		<?php endif; ?>

		<form method="post" class="mmr-bank-discard">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="bank_discard">
			<button type="submit" class="button-link"><?php esc_html_e( 'Close this statement', 'mm-register' ); ?></button>
		</form>
	<?php endif; ?>

	<?php if ( $ignored_accounts || $ignored_names ) : ?>
		<details class="mmr-bank-ignored">
			<summary><?php echo esc_html( sprintf( /* translators: %d: number of accounts and payers. */ _n( '%d account or payer always ignored', '%d accounts or payers always ignored', count( $ignored_accounts ) + count( $ignored_names ), 'mm-register' ), count( $ignored_accounts ) + count( $ignored_names ) ) ); ?></summary>
			<ul>
				<?php foreach ( $ignored_names as $payer ) : ?>
					<li>
						<span><?php echo esc_html( $payer ); ?></span>
						<form method="post" class="mmr-inline-form">
							<?php wp_nonce_field( 'mmr_form' ); ?>
							<input type="hidden" name="mmr_action" value="bank_unignore">
							<input type="hidden" name="payer" value="<?php echo esc_attr( $payer ); ?>">
							<button type="submit" class="button-link"><?php esc_html_e( 'Stop ignoring', 'mm-register' ); ?></button>
						</form>
					</li>
				<?php endforeach; ?>
				<?php foreach ( $ignored_accounts as $account ) : ?>
					<li>
						<code><?php echo esc_html( trim( chunk_split( $account, 4, ' ' ) ) ); ?></code>
						<form method="post" class="mmr-inline-form">
							<?php wp_nonce_field( 'mmr_form' ); ?>
							<input type="hidden" name="mmr_action" value="bank_unignore">
							<input type="hidden" name="account" value="<?php echo esc_attr( $account ); ?>">
							<button type="submit" class="button-link"><?php esc_html_e( 'Stop ignoring', 'mm-register' ); ?></button>
						</form>
					</li>
				<?php endforeach; ?>
			</ul>
		</details>
	<?php endif; ?>
</div>
