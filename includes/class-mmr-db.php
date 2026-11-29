<?php
/**
 * Database schema, upgrades & table-name helpers.
 *
 * @package MM_Register
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles table creation (dbDelta), version upgrades and prefixed table names.
 */
class MMR_DB {

	/**
	 * Cache of resolved table names.
	 *
	 * @var array
	 */
	protected static $tables = array();

	/**
	 * Get a fully-qualified table name.
	 *
	 * @param string $key Logical table key (without prefix), e.g. 'students'.
	 * @return string
	 */
	public static function table( $key ) {
		global $wpdb;
		if ( ! isset( self::$tables[ $key ] ) ) {
			self::$tables[ $key ] = $wpdb->prefix . 'mmr_' . $key;
		}
		return self::$tables[ $key ];
	}

	/**
	 * Activation entry point: run pending upgrades, then create tables.
	 */
	public static function activate() {
		self::upgrade_legacy();
		self::upgrade_v21();
		self::install();
	}

	/**
	 * Run on plugin load: upgrade + dbDelta when the stored version is behind.
	 * Idempotent — does nothing once mmr_db_version matches MMR_DB_VERSION.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'mmr_db_version' ) === MMR_DB_VERSION ) {
			return;
		}
		self::upgrade_legacy();
		self::upgrade_v21();
		self::install();
	}

	/**
	 * v1 → v2 upgrade: back up the legacy tables to a JSON file, then drop them.
	 *
	 * The backup is best effort — if the uploads directory cannot be written,
	 * the failure is logged and the upgrade continues. Only tables that
	 * actually exist are dumped/dropped, so re-running is harmless.
	 */
	protected static function upgrade_legacy() {
		global $wpdb;

		$existing = array();
		foreach ( self::legacy_keys() as $key ) {
			$table = self::table( $key );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $found === $table ) {
				$existing[ $key ] = $table;
			}
		}
		if ( empty( $existing ) ) {
			return;
		}

		// 1. Backup first.
		$dump = array(
			'reason'      => 'pre-v2 upgrade — these tables were dropped by MM Register 2.0',
			'exported_at' => current_time( 'mysql' ),
			'tables'      => array(),
		);
		foreach ( $existing as $key => $table ) {
			$dump['tables'][ $key ] = $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		}
		self::write_backup( $dump );

		// 2. Then drop.
		foreach ( $existing as $table ) {
			// Table names come from the fixed whitelist above; safe to interpolate.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * v2 → v2.1 upgrade: the classes table loses `venue` and `sort_name`.
	 * dbDelta never drops columns, so this backs up mmr_classes first (best
	 * effort) and then drops whichever of the two columns still exist. New
	 * columns (student phone/email_2/level, class company_id) and the new
	 * companies table are added by install()/dbDelta, not here.
	 *
	 * Idempotent: if neither column is present, it does nothing.
	 */
	protected static function upgrade_v21() {
		global $wpdb;

		$classes = self::table( 'classes' );
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $classes ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $found !== $classes ) {
			return; // Fresh install — install() will create the current schema.
		}

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$classes}" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$to_drop = array_values( array_intersect( array( 'venue', 'sort_name' ), (array) $columns ) );
		if ( empty( $to_drop ) ) {
			return;
		}

		// 1. Backup mmr_classes first.
		$dump = array(
			'reason'      => 'pre-v2.1 upgrade — the classes columns venue and sort_name were dropped',
			'exported_at' => current_time( 'mysql' ),
			'dropped'     => $to_drop,
			'tables'      => array(
				'classes' => $wpdb->get_results( "SELECT * FROM {$classes}", ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
			),
		);
		self::write_backup( $dump, 'pre-v2.1' );

		// 2. Then drop. Column names come from the fixed whitelist above.
		foreach ( $to_drop as $column ) {
			$wpdb->query( "ALTER TABLE {$classes} DROP COLUMN {$column}" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Write the pre-drop dump into wp-content/uploads/mm-register-backups/.
	 * Best effort: logs and returns on any failure instead of aborting.
	 *
	 * @param array  $dump   Backup payload.
	 * @param string $prefix Filename prefix, e.g. 'pre-v2' or 'pre-v2.1'.
	 */
	protected static function write_backup( $dump, $prefix = 'pre-v2' ) {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			error_log( 'MM Register: pre-v2 backup skipped — ' . $uploads['error'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'mm-register-backups';
		if ( ! wp_mkdir_p( $dir ) ) {
			error_log( 'MM Register: pre-v2 backup skipped — could not create ' . $dir ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return;
		}
		// Keep the directory out of casual listings.
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore
		}
		$file = $dir . '/' . $prefix . '-' . gmdate( 'Ymd-His' ) . '.json';
		$json = wp_json_encode( $dump, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
		if ( false === @file_put_contents( $file, $json ) ) { // phpcs:ignore
			error_log( 'MM Register: ' . $prefix . ' backup skipped — could not write ' . $file ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/**
	 * Create / upgrade the plugin tables.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$students = self::table( 'students' );
		$classes = self::table( 'classes' );
		$members = self::table( 'class_members' );
		$lessons = self::table( 'lessons' );
		$companies = self::table( 'companies' );
		$events = self::table( 'events' );
		$event_classes = self::table( 'event_classes' );
		$class_credits = self::table( 'class_credits' );
		$bank_lines = self::table( 'bank_lines' );
		$event_emails = self::table( 'event_emails' );

		$sql = array();

		$sql[] = "CREATE TABLE {$students} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(190) NOT NULL,
			email VARCHAR(190) NULL DEFAULT NULL,
			email_2 VARCHAR(190) NULL DEFAULT NULL,
			phone VARCHAR(40) NULL DEFAULT NULL,
			level VARCHAR(20) NULL DEFAULT NULL,
			tbt_monthly_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
			notes TEXT NULL,
			status ENUM('active','archived') NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY status (status),
			KEY name (name)
		) {$charset_collate};";

		// `pay_per_member` (v2.4): each member of the class is billed on their
		// own — the Settlement page offers one billable line per member instead
		// of one for the class. Default 0 keeps every existing class as it was.
		// `prepay_method` (v2.7 / plugin 2.10): how a rozliczenie class's
		// prepayments are paid — invoice|revolut|cash; NULL = invoice. No data
		// migration: existing rows stay NULL.
		// `contact_name` / `contact_email` (v2.9 / plugin 2.12): who receives
		// payment emails for the class — set for group classes, where no single
		// member is the payer. NULL = use the only member's own e-mail.
		// `company2_id` (v2.11 / plugin 2.16): a second company paying half
		// of the class — Settlement then bills it as two lines, 50/50, one
		// invoice per company. NULL (every existing row) = one payer as before.
		$sql[] = "CREATE TABLE {$classes} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(190) NOT NULL,
			fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
			client_type VARCHAR(60) NULL DEFAULT NULL,
			settle_method VARCHAR(60) NULL DEFAULT NULL,
			prepay_method VARCHAR(10) NULL DEFAULT NULL,
			company_id BIGINT UNSIGNED NULL DEFAULT NULL,
			company2_id BIGINT UNSIGNED NULL DEFAULT NULL,
			pay_per_member TINYINT(1) NOT NULL DEFAULT 0,
			contact_name VARCHAR(190) NULL DEFAULT NULL,
			contact_email VARCHAR(190) NULL DEFAULT NULL,
			notes TEXT NULL,
			status ENUM('active','archived') NOT NULL DEFAULT 'active',
			PRIMARY KEY  (id),
			KEY status (status),
			KEY name (name),
			KEY company_id (company_id)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$companies} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(190) NOT NULL,
			address TEXT NULL,
			nip VARCHAR(20) NULL DEFAULT NULL,
			notes TEXT NULL,
			status ENUM('active','archived') NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY status (status),
			KEY name (name)
		) {$charset_collate};";

		// `settle_method` / `company_id` (v2.10 / plugin 2.14): a member's own
		// way of paying, for "Members pay separately" classes where one member
		// pays by Revolut and another gets an invoice for their company. NULL =
		// the class's settle method / no company of their own. dbDelta adds the
		// columns; existing rows get NULL, so every class bills as before.
		$sql[] = "CREATE TABLE {$members} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			class_id BIGINT UNSIGNED NOT NULL,
			student_id BIGINT UNSIGNED NOT NULL,
			share_per_lesson DECIMAL(10,2) NULL DEFAULT NULL,
			settle_method VARCHAR(60) NULL DEFAULT NULL,
			company_id BIGINT UNSIGNED NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY class_id (class_id),
			KEY student_id (student_id)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$lessons} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lesson_date DATE NOT NULL,
			slot TINYINT UNSIGNED NOT NULL DEFAULT 1,
			class_id BIGINT UNSIGNED NOT NULL,
			fee_snapshot DECIMAL(10,2) NOT NULL DEFAULT 0.00,
			shares_snapshot TEXT NULL,
			note VARCHAR(190) NULL DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY lesson_date (lesson_date),
			KEY class_id (class_id),
			KEY date_slot (lesson_date, slot)
		) {$charset_collate};";

		// Events — the receivables register (v2.2). NOTE: this is deliberately
		// NOT the v1 `mmr_settlements` table, which upgrade_legacy() still
		// drops; `events` must never appear in legacy_keys().
		//
		// v2.4 (drafts from Settlement): `is_draft` marks an event created by
		// the Settlement page that has not been issued yet — left out of the
		// Issued / Received / Outstanding totals and refreshable to the live
		// settlement. Existing rows default to 0: they are real documents.
		// `lines_total` is the settlement figure the event was drafted from —
		// compared with the live settlement to flag drift; never copied into
		// `amount` once the event is issued. NULL (every manual and pre-2.4
		// event) means no drift check at all.
		$sql[] = "CREATE TABLE {$events} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			type VARCHAR(20) NOT NULL DEFAULT 'invoice',
			doc_number VARCHAR(190) NULL DEFAULT NULL,
			issue_date DATE NOT NULL,
			payer_label VARCHAR(190) NOT NULL,
			who_text VARCHAR(190) NULL DEFAULT NULL,
			amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
			ksef TINYINT(1) NOT NULL DEFAULT 0,
			sent TINYINT(1) NOT NULL DEFAULT 0,
			paid TINYINT(1) NOT NULL DEFAULT 0,
			paid_date DATE NULL DEFAULT NULL,
			notes TEXT NULL,
			source_kind VARCHAR(10) NULL DEFAULT NULL,
			source_id BIGINT UNSIGNED NULL DEFAULT NULL,
			source_period CHAR(7) NULL DEFAULT NULL,
			is_draft TINYINT(1) NOT NULL DEFAULT 0,
			lines_total DECIMAL(10,2) NULL DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY issue_date (issue_date),
			KEY paid (paid),
			KEY type (type),
			KEY source (source_kind, source_id),
			KEY source_period (source_period)
		) {$charset_collate};";

		// Who an event is for (v2.3): one row per selected class, so events stay
		// queryable by class. `payer_label` keeps the readable snapshot and
		// `who_text` the free-text remainder; neither is the reference.
		$sql[] = "CREATE TABLE {$event_classes} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id BIGINT UNSIGNED NOT NULL,
			class_id BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_class (event_id, class_id),
			KEY class_id (class_id)
		) {$charset_collate};";

		// Prepaid credit (v2.5): payments into a rozliczenie class's prepaid
		// credit — the first payment is the credit, later ones are top-ups.
		// The earliest `credit_date` starts the countdown: lessons on or after
		// it draw the balance down. The balance itself is computed from the
		// lessons' fee snapshots and is never stored here.
		//
		// v2.6 (per-member credit): `student_id` records who paid. In
		// per-member mode (rozliczenie + Members pay separately + ≥ 2 current
		// members) each member has their own balance, drawn from their share
		// in each lesson's shares_snapshot. NULL means unassigned, or a pot
		// class where the payer does not matter. Switching modes never
		// rewrites it. dbDelta adds the column; existing rows get NULL.
		$sql[] = "CREATE TABLE {$class_credits} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			class_id BIGINT UNSIGNED NOT NULL,
			student_id BIGINT UNSIGNED NULL DEFAULT NULL,
			credit_date DATE NOT NULL,
			amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
			note VARCHAR(190) NULL DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY class_id (class_id),
			KEY class_date (class_id, credit_date),
			KEY class_student (class_id, student_id)
		) {$charset_collate};";

		// Bank statement lines already processed (v2.8): an import log, so a
		// statement overlapping an earlier one never applies a payment twice.
		// `line_key` identifies the bank line (hash of date, amount, sender
		// account and description, plus an occurrence number). `outcome` is
		// paid / partial / ignored and `event_ids` the events it settled; a
		// partial row's amount is what has been received towards that single
		// event, which is how the next payment's "still due" is computed.
		// Event amounts themselves are never changed — this only records money
		// in. No account numbers are stored. dbDelta adds the table; nothing
		// existing changes.
		$sql[] = "CREATE TABLE {$bank_lines} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			line_key VARCHAR(64) NOT NULL,
			op_date DATE NOT NULL,
			amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
			counterparty VARCHAR(190) NULL DEFAULT NULL,
			title VARCHAR(255) NULL DEFAULT NULL,
			outcome VARCHAR(10) NOT NULL DEFAULT 'paid',
			event_ids VARCHAR(190) NULL DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY line_key (line_key),
			KEY outcome (outcome)
		) {$charset_collate};";

		// Payment emails sent (v2.9): one row per message attempt — a
		// reminder or a thank-you for an event — so the register can show
		// "Reminded 2× · last 20 Nov" and never thank twice. `ok` = 0 records a
		// failed send. Nothing existing changes.
		$sql[] = "CREATE TABLE {$event_emails} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id BIGINT UNSIGNED NOT NULL,
			kind VARCHAR(10) NOT NULL,
			recipient VARCHAR(190) NOT NULL,
			ok TINYINT(1) NOT NULL DEFAULT 1,
			sent_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY event_kind (event_id, kind)
		) {$charset_collate};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		update_option( 'mmr_db_version', MMR_DB_VERSION );
	}

	/**
	 * Return the list of logical table keys.
	 *
	 * @return string[]
	 */
	public static function all_keys() {
		return array(
			'students',
			'classes',
			'class_members',
			'lessons',
			'companies',
			'events',
			'event_classes',
			'class_credits',
			'bank_lines',
			'event_emails',
		);
	}

	/**
	 * Logical keys of the v1 tables removed in v2.
	 *
	 * `settlements` here is the v1 Receivables table, unrelated to the v2.2
	 * `events` table — never add `events` to this list, it is dropped on every
	 * version bump.
	 *
	 * @return string[]
	 */
	public static function legacy_keys() {
		return array(
			'settlements',
			'budget_items',
			'recurring_expenses',
			'expense_payments',
			'projections',
		);
	}

	/**
	 * Drop every plugin table and delete options. Danger-zone use only.
	 */
	public static function wipe() {
		global $wpdb;
		foreach ( self::all_keys() as $key ) {
			$table = self::table( $key );
			// Table name comes from a fixed whitelist above; safe to interpolate.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		delete_option( 'mmr_db_version' );
		delete_option( 'mmr_bank_ignored_accounts' );
		delete_option( 'mmr_bank_ignored_names' );
		delete_option( 'mmr_email_settings' );
	}

	/**
	 * True if every plugin table is empty. Used by the importer guard.
	 *
	 * @return bool
	 */
	public static function is_empty() {
		global $wpdb;
		foreach ( array( 'students', 'classes', 'class_members', 'lessons', 'companies', 'events' ) as $key ) {
			$table = self::table( $key );
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $count > 0 ) {
				return false;
			}
		}
		return true;
	}
}
