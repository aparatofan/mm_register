<?php
/**
 * Classes page — standalone list + add/edit modal with members repeater.
 *
 * @package MM_Register
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification -- read-only GET filters.
$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'active';
$type_filter = isset( $_GET['client_type'] ) ? sanitize_text_field( wp_unslash( $_GET['client_type'] ) ) : '';
$company_filter = isset( $_GET['company_id'] ) ? (int) $_GET['company_id'] : 0;
// phpcs:enable
if ( ! in_array( $status, array( 'active', 'archived', 'all' ), true ) ) {
	$status = 'active';
}

$classes = MMR_Data::classes( array(
	'status'      => $status,
	'search'      => $search,
	'client_type' => $type_filter,
	'company_id'  => $company_filter,
) );
$all_active_students = MMR_Data::students( array( 'status' => 'active' ) );
$client_types = MMR_Data::class_field_values( 'client_type' );
$settle_methods = MMR_Data::class_field_values( 'settle_method' );
$active_companies = MMR_Data::companies( array( 'status' => 'active' ) );
$all_companies = MMR_Data::companies( array( 'status' => 'all' ) );
$company_names = MMR_Data::company_names(); // id => name, all statuses.
// Prepaid-credit payments for every listed class, in one query.
$class_credits = MMR_Data::credits_for_classes( wp_list_pluck( $classes, 'id' ) );
// Names of everyone a payment is assigned to (any status), one query, so a
// former member's payment still shows who paid in the Paid by column.
$credit_payer_ids = array();
foreach ( $class_credits as $credit_list ) {
	foreach ( $credit_list as $credit ) {
		if ( $credit['student_id'] ) {
			$credit_payer_ids[] = $credit['student_id'];
		}
	}
}
$credit_payers = MMR_Data::students_by_ids( $credit_payer_ids );
// Each payment's event (2.10), one query: payment_id => event row.
$credit_events = MMR_Data::credit_events_for_classes( wp_list_pluck( $classes, 'id' ) );

// Filters echoed back by row-action forms so archiving keeps the current view.
$filter_args = array( 's' => $search, 'status' => $status, 'client_type' => $type_filter );
if ( $company_filter ) {
	$filter_args['company_id'] = $company_filter;
}
?>
<div class="mmr-wrap mmr-classes">
	<h1 class="mmr-page-title"><?php esc_html_e( 'Classes', 'mm-register' ); ?></h1>

	<div class="mmr-toolbar">
		<form method="get" class="mmr-filterbar">
			<input type="hidden" name="page" value="mmr-classes">
			<label class="screen-reader-text" for="mmr-class-search"><?php esc_html_e( 'Search classes', 'mm-register' ); ?></label>
			<input type="search" id="mmr-class-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search name…', 'mm-register' ); ?>">
			<select name="client_type">
				<option value=""><?php esc_html_e( 'All client types', 'mm-register' ); ?></option>
				<?php foreach ( $client_types as $ct ) : ?>
					<option value="<?php echo esc_attr( $ct ); ?>" <?php selected( $type_filter, $ct ); ?>><?php echo esc_html( $ct ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="company_id">
				<option value="0"><?php esc_html_e( 'All companies', 'mm-register' ); ?></option>
				<?php foreach ( $all_companies as $co ) : ?>
					<option value="<?php echo esc_attr( $co->id ); ?>" <?php selected( $company_filter, (int) $co->id ); ?>><?php echo esc_html( $co->name ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="status">
				<option value="active" <?php selected( $status, 'active' ); ?>><?php esc_html_e( 'Active', 'mm-register' ); ?></option>
				<option value="archived" <?php selected( $status, 'archived' ); ?>><?php esc_html_e( 'Archived', 'mm-register' ); ?></option>
				<option value="all" <?php selected( $status, 'all' ); ?>><?php esc_html_e( 'All', 'mm-register' ); ?></option>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'mm-register' ); ?></button>
		</form>
		<button type="button" class="button button-primary mmr-open-modal" data-modal="mmr-class-modal" data-reset="1"><?php esc_html_e( '+ Add class', 'mm-register' ); ?></button>
	</div>

	<div class="mmr-quickadd">
		<h3><?php esc_html_e( 'Quick add: new 1-on-1', 'mm-register' ); ?></h3>
		<form method="post" class="mmr-quickadd-form">
			<?php wp_nonce_field( 'mmr_form' ); ?>
			<input type="hidden" name="mmr_action" value="quick_add_1on1">
			<input type="text" name="name" placeholder="<?php esc_attr_e( 'Student / class name', 'mm-register' ); ?>" required>
			<input type="text" name="fee" class="mmr-input-fee" inputmode="decimal" placeholder="<?php esc_attr_e( 'Fee', 'mm-register' ); ?>">
			<input type="text" name="tbt_monthly_fee" class="mmr-input-fee" inputmode="decimal" placeholder="<?php esc_attr_e( 'TBT', 'mm-register' ); ?>">
			<input type="email" name="email" placeholder="<?php esc_attr_e( 'Email (optional)', 'mm-register' ); ?>">
			<input type="text" name="settle_method" list="mmr-settle-methods" placeholder="<?php esc_attr_e( 'Settle', 'mm-register' ); ?>">
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Create student + class', 'mm-register' ); ?></button>
		</form>
	</div>

	<table class="widefat striped mmr-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Name', 'mm-register' ); ?></th>
				<th><?php esc_html_e( 'Fee', 'mm-register' ); ?></th>
				<th><?php esc_html_e( 'Client type', 'mm-register' ); ?></th>
				<th><?php esc_html_e( 'Company', 'mm-register' ); ?></th>
				<th><?php esc_html_e( 'Settle method', 'mm-register' ); ?></th>
				<th><?php esc_html_e( 'Members', 'mm-register' ); ?></th>
				<th><?php esc_html_e( 'Status', 'mm-register' ); ?></th>
				<th></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $classes ) ) : ?>
				<tr><td colspan="8"><?php esc_html_e( 'No classes found.', 'mm-register' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $classes as $class ) :
				$members = MMR_Data::class_members( $class->id );
				$member_names = wp_list_pluck( $members, 'student_name' );
				$is_archived = ( 'archived' === $class->status );
				$company_id = (int) $class->company_id;
				$company_name = ( $company_id && isset( $company_names[ $company_id ] ) ) ? $company_names[ $company_id ] : '';
				$company2_id = (int) $class->company2_id;
				$company2_name = ( $company2_id && isset( $company_names[ $company2_id ] ) ) ? $company_names[ $company2_id ] : '';
				$member_json = array();
				foreach ( $members as $member ) {
					$member_json[] = array(
						'student_id' => (int) $member->student_id,
						'name'       => $member->student_name,
						'share'      => null === $member->share_per_lesson ? '' : $member->share_per_lesson,
						// 2.14: own settle method / company; '' = as the class.
						'settle'     => (string) $member->settle_method,
						'company'    => ( $member->company_id && isset( $company_names[ (int) $member->company_id ] ) ) ? $company_names[ (int) $member->company_id ] : '',
					);
				}
				$credit_json = array();
				foreach ( isset( $class_credits[ (int) $class->id ] ) ? $class_credits[ (int) $class->id ] : array() as $credit ) {
					$credit_event = isset( $credit_events[ $credit['id'] ] ) ? $credit_events[ $credit['id'] ] : null;
					$credit_json[] = array(
						'id'           => (int) $credit['id'],
						'event_id'     => $credit_event ? (int) $credit_event->id : 0,
						'event_type'   => $credit_event ? (string) $credit_event->type : '',
						'event_draft'  => $credit_event ? (int) $credit_event->is_draft : 0,
						'event_doc'    => $credit_event ? (string) $credit_event->doc_number : '',
						'date'         => $credit['credit_date'],
						'student_id'   => $credit['student_id'],
						'student_name' => isset( $credit_payers[ $credit['student_id'] ] ) ? $credit_payers[ $credit['student_id'] ]->name : '',
						'amount'       => $credit['amount'],
						'note'         => $credit['note'],
					);
				}
				$json = wp_json_encode( array(
					'id'            => (int) $class->id,
					'name'          => $class->name,
					'fee'           => $class->fee,
					'client_type'   => $class->client_type,
					'company_id'    => $company_id ? $company_id : '',
					'company'       => $company_name,
					'company_2'     => $company2_name,
					'settle_method' => $class->settle_method,
					'pay_per_member' => (int) $class->pay_per_member,
					'prepay_method' => MMR_Data::prepay_method( $class ),
					'contact_name'  => (string) $class->contact_name,
					'contact_email' => (string) $class->contact_email,
					'notes'         => $class->notes,
					'status'        => $class->status,
					'members'       => $member_json,
					'credits'       => $credit_json,
				) );
				?>
				<tr class="<?php echo $is_archived ? 'mmr-archived' : ''; ?>">
					<td><strong><?php echo esc_html( $class->name ); ?></strong></td>
					<td><?php echo mmr_money_esc( $class->fee ); ?></td>
					<td><?php echo esc_html( $class->client_type ); ?></td>
					<td><?php echo esc_html( '' !== $company2_name ? $company_name . ' + ' . $company2_name : $company_name ); ?></td>
					<td><?php echo esc_html( $class->settle_method ); ?></td>
					<td>
						<span title="<?php echo esc_attr( implode( ', ', $member_names ) ); ?>"><?php echo count( $members ); ?></span>
						<?php if ( $member_names ) : ?>
							<div class="mmr-muted mmr-small"><?php echo esc_html( implode( ', ', $member_names ) ); ?></div>
						<?php endif; ?>
					</td>
					<td><?php echo $is_archived ? esc_html__( 'archived', 'mm-register' ) : esc_html__( 'active', 'mm-register' ); ?></td>
					<td class="mmr-row-actions">
						<button type="button" class="button button-small mmr-open-modal" data-modal="mmr-class-modal" data-json="<?php echo esc_attr( $json ); ?>"><?php esc_html_e( 'Edit', 'mm-register' ); ?></button>
						<form method="post" class="mmr-inline-form">
							<?php wp_nonce_field( 'mmr_form' ); ?>
							<input type="hidden" name="mmr_action" value="toggle_class_status">
							<input type="hidden" name="id" value="<?php echo esc_attr( $class->id ); ?>">
							<input type="hidden" name="status" value="<?php echo $is_archived ? 'active' : 'archived'; ?>">
							<?php foreach ( $filter_args as $fk => $fv ) : ?>
								<input type="hidden" name="filter_<?php echo esc_attr( $fk ); ?>" value="<?php echo esc_attr( $fv ); ?>">
							<?php endforeach; ?>
							<button type="submit" class="button-link"><?php echo $is_archived ? esc_html__( 'Restore', 'mm-register' ) : esc_html__( 'Archive', 'mm-register' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<datalist id="mmr-client-types">
		<?php foreach ( $client_types as $ct ) : ?>
			<option value="<?php echo esc_attr( $ct ); ?>"></option>
		<?php endforeach; ?>
	</datalist>
	<datalist id="mmr-settle-methods">
		<?php foreach ( $settle_methods as $sm ) : ?>
			<option value="<?php echo esc_attr( $sm ); ?>"></option>
		<?php endforeach; ?>
	</datalist>
	<datalist id="mmr-companies">
		<?php foreach ( $active_companies as $co ) : ?>
			<option value="<?php echo esc_attr( $co->name ); ?>"></option>
		<?php endforeach; ?>
	</datalist>
	<?php
	// name (lower-case) => id, so the class modal can keep the hidden company_id
	// in sync as the operator types. Server-side resolution stays authoritative.
	$company_map = array();
	foreach ( $active_companies as $co ) {
		$company_map[ mb_strtolower( $co->name ) ] = (int) $co->id;
	}
	?>
	<script type="application/json" id="mmr-company-map"><?php echo wp_json_encode( $company_map ); ?></script>

	<?php
	// Create draft (2.10): a standalone form outside the class modal (forms
	// cannot nest). Each payment row's "Create draft" button targets it with
	// form="mmr-credit-draft-form" and posts its own credit_id as name/value.
	?>
	<form method="post" id="mmr-credit-draft-form" hidden>
		<?php wp_nonce_field( 'mmr_form' ); ?>
		<input type="hidden" name="mmr_action" value="create_credit_draft">
	</form>

	<!-- Class modal -->
	<div class="mmr-modal-overlay" id="mmr-class-modal" hidden>
		<div class="mmr-modal" role="dialog" aria-modal="true" aria-labelledby="mmr-class-modal-title">
			<div class="mmr-modal__body">
				<h2 class="mmr-modal-title" id="mmr-class-modal-title"><?php esc_html_e( 'Class', 'mm-register' ); ?></h2>
				<form method="post">
					<?php wp_nonce_field( 'mmr_form' ); ?>
					<input type="hidden" name="mmr_action" value="save_class">
					<input type="hidden" name="id" value="0" data-field="id">
					<input type="hidden" name="company_id" value="" data-field="company_id">
					<div class="mmr-form-grid">
						<div class="mmr-field">
							<label for="mmr-class-name"><?php esc_html_e( 'Name', 'mm-register' ); ?> *</label>
							<input type="text" id="mmr-class-name" name="name" data-field="name" required>
						</div>
						<div class="mmr-field">
							<label for="mmr-class-fee"><?php esc_html_e( 'Fee (zł)', 'mm-register' ); ?></label>
							<input type="text" id="mmr-class-fee" name="fee" data-field="fee" inputmode="decimal">
						</div>
						<div class="mmr-field">
							<label for="mmr-class-type"><?php esc_html_e( 'Client type', 'mm-register' ); ?></label>
							<input type="text" id="mmr-class-type" name="client_type" data-field="client_type" list="mmr-client-types">
						</div>
						<div class="mmr-field">
							<label for="mmr-class-company"><?php esc_html_e( 'Company (optional)', 'mm-register' ); ?></label>
							<div class="mmr-text-picker">
								<input type="text" id="mmr-class-company" name="company" data-field="company" class="mmr-text-pick" data-pick-source="companies" autocomplete="off" placeholder="<?php esc_attr_e( 'Type to search companies', 'mm-register' ); ?>">
								<div class="mmr-who-results mmr-text-pick-results" hidden></div>
							</div>
							<a class="mmr-field-link" href="<?php echo esc_url( mmr_page_url( 'companies' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Manage companies →', 'mm-register' ); ?></a>
						</div>
						<?php /* 2.16: a second company paying half — Settlement bills the class as two invoices, 50/50. */ ?>
						<div class="mmr-field">
							<label for="mmr-class-company-2"><?php esc_html_e( 'Second company — pays half (optional)', 'mm-register' ); ?></label>
							<div class="mmr-text-picker">
								<input type="text" id="mmr-class-company-2" name="company_2" data-field="company_2" class="mmr-text-pick" data-pick-source="companies" autocomplete="off" placeholder="<?php esc_attr_e( 'Type to search companies', 'mm-register' ); ?>">
								<div class="mmr-who-results mmr-text-pick-results" hidden></div>
							</div>
							<span class="mmr-hint"><?php esc_html_e( 'Two companies split the class 50/50: Settlement makes one line and one invoice event per company.', 'mm-register' ); ?></span>
						</div>
						<div class="mmr-field">
							<label for="mmr-class-settle"><?php esc_html_e( 'Settle method', 'mm-register' ); ?></label>
							<input type="text" id="mmr-class-settle" name="settle_method" data-field="settle_method" list="mmr-settle-methods" placeholder="invoice / REVOLUT / rozliczenie">
						</div>
						<div class="mmr-field">
							<label for="mmr-class-status"><?php esc_html_e( 'Status', 'mm-register' ); ?></label>
							<select id="mmr-class-status" name="status" data-field="status">
								<option value="active"><?php esc_html_e( 'active', 'mm-register' ); ?></option>
								<option value="archived"><?php esc_html_e( 'archived', 'mm-register' ); ?></option>
							</select>
						</div>
						<?php
						// Prepaid credit (2.8): shown only while the settle method maps to
						// rozliczenie. While hidden, admin.js disables every input in the box —
						// credits_present included — so the server leaves stored payments untouched.
						?>
						<?php
						$prepay_labels = array(
							'invoice' => __( 'Invoice', 'mm-register' ),
							'revolut' => __( 'Revolut', 'mm-register' ),
							'cash'    => __( 'Cash', 'mm-register' ),
						);
						?>
						<div class="mmr-field mmr-field--full mmr-credit-box" id="mmr-credit-box" hidden
							data-today="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>"
							data-add-first="<?php esc_attr_e( '+ Add credit', 'mm-register' ); ?>"
							data-add-more="<?php esc_attr_e( '+ Add top-up', 'mm-register' ); ?>"
							data-type-labels="<?php echo esc_attr( wp_json_encode( $prepay_labels ) ); ?>"
							<?php /* translators: %s: event type, e.g. "Invoice". */ ?>
							data-ev-draft="<?php esc_attr_e( 'Draft %s', 'mm-register' ); ?>"
							data-ev-create="<?php esc_attr_e( 'Create draft', 'mm-register' ); ?>"
							data-ev-create-title="<?php esc_attr_e( 'Unsaved changes in this form are discarded.', 'mm-register' ); ?>"
							data-ev-locked="<?php esc_attr_e( 'Delete the event first', 'mm-register' ); ?>">
							<h3 class="mmr-credit-box__title"><?php esc_html_e( 'Prepaid credit', 'mm-register' ); ?></h3>
							<p class="mmr-hint mmr-credit-hint"
								data-pot="<?php esc_attr_e( 'The first payment is the credit; each later one is a top-up. Lessons from the first payment’s date onwards are drawn from the balance.', 'mm-register' ); ?>"
								data-per-member="<?php esc_attr_e( 'Members pay separately, so each payment belongs to one member. Each member’s balance is what they paid minus their share of every lesson since their own first payment.', 'mm-register' ); ?>"><?php esc_html_e( 'The first payment is the credit; each later one is a top-up. Lessons from the first payment’s date onwards are drawn from the balance.', 'mm-register' ); ?></p>
							<input type="hidden" name="credits_present" value="1">
							<?php /* Prepayments are paid by (2.10): disabled with the rest of the box while it is hidden, so a hidden box never posts it. */ ?>
							<div class="mmr-prepay-method" role="group" aria-labelledby="mmr-prepay-label">
								<span class="mmr-prepay-method__label" id="mmr-prepay-label"><?php esc_html_e( 'Prepayments are paid by', 'mm-register' ); ?></span>
								<div class="mmr-prepay-method__options">
									<?php foreach ( $prepay_labels as $prepay_key => $prepay_label ) : ?>
										<button type="button" class="mmr-prepay-option" data-prepay="<?php echo esc_attr( $prepay_key ); ?>" aria-pressed="<?php echo 'invoice' === $prepay_key ? 'true' : 'false'; ?>"><?php echo esc_html( $prepay_label ); ?></button>
									<?php endforeach; ?>
								</div>
								<input type="hidden" name="prepay_method" value="invoice" class="mmr-prepay-input">
								<span class="mmr-hint"><?php esc_html_e( 'Each payment makes a draft event of this type.', 'mm-register' ); ?></span>
							</div>
							<div class="mmr-credit-row mmr-credit-row--head" aria-hidden="true">
								<span><?php esc_html_e( 'Date', 'mm-register' ); ?></span>
								<span class="mmr-credit-col-payer"><?php esc_html_e( 'Paid by', 'mm-register' ); ?></span>
								<span><?php esc_html_e( 'Amount (zł)', 'mm-register' ); ?></span>
								<span><?php esc_html_e( 'Note', 'mm-register' ); ?></span>
								<span><?php esc_html_e( 'Event', 'mm-register' ); ?></span>
								<span></span>
							</div>
							<div id="mmr-credit-rows"></div>
							<p><button type="button" class="button" id="mmr-add-credit"><?php esc_html_e( '+ Add credit', 'mm-register' ); ?></button></p>
							<template id="mmr-credit-row-template">
								<div class="mmr-credit-row">
									<input type="hidden" name="credit_id[]" class="mmr-credit-id" value="0">
									<input type="date" name="credit_date[]" class="mmr-credit-date" aria-label="<?php esc_attr_e( 'Payment date', 'mm-register' ); ?>">
									<?php /* Hidden but never disabled outside per-member mode, so the stored payer still posts (switching modes never rewrites it). */ ?>
									<select name="credit_student[]" class="mmr-credit-student mmr-credit-col-payer" aria-label="<?php esc_attr_e( 'Paid by', 'mm-register' ); ?>"
										data-former="<?php esc_attr_e( '%s (no longer in class)', 'mm-register' ); ?>">
										<option value="0"><?php esc_html_e( 'Choose…', 'mm-register' ); ?></option>
									</select>
									<input type="text" inputmode="decimal" name="credit_amount[]" class="mmr-credit-amount" aria-label="<?php esc_attr_e( 'Payment amount (zł)', 'mm-register' ); ?>">
									<input type="text" maxlength="190" name="credit_note[]" class="mmr-credit-note" aria-label="<?php esc_attr_e( 'Payment note', 'mm-register' ); ?>">
									<?php /* Event (2.10): admin.js replaces this for a saved payment — Create draft, or its event's chip. */ ?>
									<span class="mmr-credit-event"><span class="mmr-muted"><?php esc_html_e( 'Draft on save', 'mm-register' ); ?></span></span>
									<button type="button" class="button-link mmr-remove-credit" aria-label="<?php esc_attr_e( 'Remove payment', 'mm-register' ); ?>">✕</button>
								</div>
							</template>
						</div>
						<?php /* 2.12: who receives payment reminders and thank-yous. */ ?>
						<div class="mmr-field">
							<label for="mmr-class-contact-name"><?php esc_html_e( 'Payment contact — name', 'mm-register' ); ?></label>
							<input type="text" id="mmr-class-contact-name" name="contact_name" data-field="contact_name" autocomplete="off">
						</div>
						<div class="mmr-field">
							<label for="mmr-class-contact-email"><?php esc_html_e( 'Payment contact — e-mail', 'mm-register' ); ?></label>
							<input type="email" id="mmr-class-contact-email" name="contact_email" data-field="contact_email" autocomplete="off">
						</div>
						<p class="mmr-hint mmr-field--full"><?php esc_html_e( 'Who gets payment e-mails (requests, reminders, thank-yous). Always used when filled in — for a child, put the parent here. Needed for group and company classes; a one-to-one class uses the student’s own e-mail when this is empty. When members pay separately, each member’s invoice goes to that member’s own e-mail instead.', 'mm-register' ); ?></p>
						<div class="mmr-field mmr-field--full">
							<label for="mmr-class-notes"><?php esc_html_e( 'Notes', 'mm-register' ); ?></label>
							<textarea id="mmr-class-notes" name="notes" data-field="notes" rows="2"></textarea>
						</div>
					</div>

					<h3><?php esc_html_e( 'Members', 'mm-register' ); ?></h3>
					<p class="mmr-hint"><?php esc_html_e( 'Add each member student. Leave "share" empty for an equal split of the class fee.', 'mm-register' ); ?></p>
					<p class="mmr-hint"><?php esc_html_e( 'With "Members pay separately", a member can have their own settle method and company — e.g. one pays by Revolut, another gets an invoice for her company. Leave them empty to bill as the class.', 'mm-register' ); ?></p>
					<div class="mmr-member-row mmr-member-row--head">
						<span><?php esc_html_e( 'Student', 'mm-register' ); ?></span>
						<span><?php esc_html_e( 'Share/lesson (zł)', 'mm-register' ); ?></span>
						<span><?php esc_html_e( 'Own settle', 'mm-register' ); ?></span>
						<span><?php esc_html_e( 'Own company', 'mm-register' ); ?></span>
						<span></span>
					</div>
					<div id="mmr-members-rows"></div>
					<p><button type="button" class="button" id="mmr-add-member"><?php esc_html_e( '+ Add member', 'mm-register' ); ?></button></p>
					<p class="mmr-field mmr-pay-per-member">
						<label class="mmr-check"><input type="checkbox" name="pay_per_member" value="1" data-field="pay_per_member" aria-describedby="mmr-pay-per-member-hint"> <?php esc_html_e( 'Members pay separately', 'mm-register' ); ?></label>
						<span class="mmr-hint" id="mmr-pay-per-member-hint"
							data-plain="<?php esc_attr_e( 'Each member gets their own event — an equal share unless a share is set.', 'mm-register' ); ?>"
							data-credit="<?php esc_attr_e( 'Each member gets their own event and their own prepaid balance — an equal share unless a share is set.', 'mm-register' ); ?>"><?php esc_html_e( 'Each member gets their own event — an equal share unless a share is set.', 'mm-register' ); ?></span>
					</p>

					<?php
					// Students offered by the type-to-search member field. The posted
					// value is still the hidden student id; the visible box only finds it.
					$member_students = array();
					foreach ( $all_active_students as $s ) {
						$member_students[] = array(
							'id'    => (int) $s->id,
							'name'  => $s->name,
							'email' => (string) $s->email,
						);
					}
					?>
					<script type="application/json" id="mmr-member-students"><?php echo wp_json_encode( $member_students ); ?></script>
					<?php /* Suggestions for the members' Own settle / Own company pickers (2.15). */ ?>
					<script type="application/json" data-pick-source="companies"><?php echo wp_json_encode( array_values( wp_list_pluck( $active_companies, 'name' ) ) ); ?></script>
					<script type="application/json" data-pick-source="settle"><?php echo wp_json_encode( array_values( $settle_methods ) ); ?></script>

					<template id="mmr-member-row-template">
						<div class="mmr-member-row">
							<div class="mmr-member-picker">
								<input type="text" class="mmr-member-search" autocomplete="off" aria-label="<?php esc_attr_e( 'Student', 'mm-register' ); ?>" placeholder="<?php esc_attr_e( 'Type a student’s name…', 'mm-register' ); ?>">
								<input type="hidden" name="member_student_id[]" class="mmr-member-id" value="0">
								<div class="mmr-who-results mmr-member-results" hidden></div>
							</div>
							<input type="text" name="member_share[]" class="mmr-member-share" inputmode="decimal" placeholder="<?php esc_attr_e( 'equal', 'mm-register' ); ?>">
							<?php /* 2.15: type-to-search pickers (posting the typed name, as before) instead of datalists. */ ?>
							<div class="mmr-member-picker">
								<input type="text" name="member_settle[]" class="mmr-member-settle mmr-text-pick" data-pick-source="settle" autocomplete="off" aria-label="<?php esc_attr_e( 'Own settle method', 'mm-register' ); ?>" placeholder="<?php esc_attr_e( 'as class', 'mm-register' ); ?>">
								<div class="mmr-who-results mmr-text-pick-results" hidden></div>
							</div>
							<div class="mmr-member-picker">
								<input type="text" name="member_company[]" class="mmr-member-company mmr-text-pick" data-pick-source="companies" autocomplete="off" aria-label="<?php esc_attr_e( 'Own company', 'mm-register' ); ?>" placeholder="<?php esc_attr_e( 'Type to search…', 'mm-register' ); ?>">
								<div class="mmr-who-results mmr-text-pick-results" hidden></div>
							</div>
							<button type="button" class="button-link mmr-remove-member" aria-label="<?php esc_attr_e( 'Remove member', 'mm-register' ); ?>">✕</button>
						</div>
					</template>

					<p class="mmr-modal-actions">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'mm-register' ); ?></button>
						<button type="button" class="button mmr-close-modal"><?php esc_html_e( 'Cancel', 'mm-register' ); ?></button>
					</p>
				</form>
			</div>
		</div>
	</div>
</div>
