<?php
/**
 * Persists server-side form submission outcomes for ShopMonitor test runs (REST polling).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Table sm_form_submissions: one row per test_id (UUID) for automated runs.
 */
class ShopMonitor_Form_Submission {

	/**
	 * Table name without prefix.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'sm_form_submissions';
	}

	/**
	 * Create or upgrade table.
	 *
	 * @return void
	 */
	public static function create_table() {
		global $wpdb;

		$table_name = self::table_name();
		$charset     = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			test_id varchar(36) NOT NULL,
			form_plugin varchar(32) NOT NULL,
			form_id varchar(64) NOT NULL DEFAULT '',
			status varchar(16) NOT NULL DEFAULT 'success',
			email_sent tinyint(1) NULL DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY test_id (test_id),
			KEY created_at (created_at)
		) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Add email_sent column on plugin upgrade (pre-1.1.1 installs).
	 *
	 * @return void
	 */
	public static function maybe_upgrade_schema() {
		global $wpdb;

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection on a custom table; table name from $wpdb->prefix.
		$col = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}` LIKE 'email_sent'" );
		if ( ! empty( $col ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-time schema upgrade of a custom table; table name from $wpdb->prefix.
		$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN email_sent tinyint(1) NULL DEFAULT NULL AFTER status" );
	}

	/**
	 * Register wp_mail outcome hooks (WordPress 6.0+ for wp_mail_succeeded).
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'on_wp_mail_succeeded' ), 10, 1 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_wp_mail_failed' ), 10, 1 );
	}

	/**
	 * Mark email as sent for the current test run.
	 *
	 * @param mixed $mail_data WP 6.0+ mail context (unused; presence indicates success).
	 * @return void
	 */
	public static function on_wp_mail_succeeded( $mail_data ) {
		unset( $mail_data );
		self::maybe_update_email_sent( true );
	}

	/**
	 * Mark email as failed when still undetermined.
	 *
	 * @param \WP_Error $error Error from PHPMailer.
	 * @return void
	 */
	public static function on_wp_mail_failed( $error ) {
		unset( $error );
		self::maybe_update_email_sent( false );
	}

	/**
	 * Update email_sent for active bot test id: success always wins; failure only when NULL.
	 *
	 * @param bool $success Whether delivery succeeded.
	 * @return void
	 */
	private static function maybe_update_email_sent( $success ) {
		$test_id = ShopMonitor_Test_Context::get_test_id();
		if ( '' === $test_id || ! ShopMonitor_JWT::is_valid_uuid( $test_id ) ) {
			return;
		}
		if ( ! ShopMonitor_Test_Context::is_bot_request() ) {
			return;
		}
		if ( $success ) {
			self::set_email_sent_for_test( $test_id, 1 );
			return;
		}
		self::set_email_sent_failed_if_unknown( $test_id );
	}

	/**
	 * @param string $test_id UUID.
	 * @param int    $value   0 or 1.
	 * @return void
	 */
	private static function set_email_sent_for_test( $test_id, $value ) {
		global $wpdb;

		$table = self::table_name();
		$value = ( 1 === (int) $value ) ? 1 : 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Write to a custom table; table name from $wpdb->prefix, values bound via prepare().
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET email_sent = %d WHERE test_id = %s",
				$value,
				$test_id
			)
		);
	}

	/**
	 * Set email_sent to 0 only when still unknown (NULL).
	 *
	 * @param string $test_id UUID.
	 * @return void
	 */
	private static function set_email_sent_failed_if_unknown( $test_id ) {
		global $wpdb;

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Write to a custom table; table name from $wpdb->prefix, value bound via prepare().
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET email_sent = 0 WHERE test_id = %s AND email_sent IS NULL",
				$test_id
			)
		);
	}

	/**
	 * Record submission when the current request is a ShopMonitor test run with a valid test id.
	 *
	 * @param string $form_plugin Slug e.g. cf7, wpforms.
	 * @param string $form_id     Vendor form identifier.
	 * @param string $status      success|failed.
	 * @return void
	 */
	public static function record_if_bot_request( $form_plugin, $form_id, $status = 'success' ) {
		$test_id = ShopMonitor_Test_Context::get_test_id();
		if ( '' === $test_id ) {
			return;
		}
		if ( ! ShopMonitor_Test_Context::is_bot_request() ) {
			return;
		}
		self::record( $test_id, $form_plugin, $form_id, $status );
	}

	/**
	 * Insert outcome for a test run (first write wins; duplicates ignored).
	 *
	 * @param string $test_id     UUID v4 from shopmonitor_test_id.
	 * @param string $form_plugin Slug e.g. cf7, wpforms.
	 * @param string $form_id     Vendor form identifier.
	 * @param string $status      success|failed.
	 * @return void
	 */
	public static function record( $test_id, $form_plugin, $form_id, $status = 'success' ) {
		global $wpdb;

		$test_id     = sanitize_text_field( (string) $test_id );
		$form_plugin = sanitize_key( (string) $form_plugin );
		$form_id     = sanitize_text_field( (string) $form_id );
		$status      = 'failed' === $status ? 'failed' : 'success';

		if ( '' === $test_id ) {
			return;
		}

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Insert into a custom table; table name from $wpdb->prefix, values bound via prepare().
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO `{$table}` (test_id, form_plugin, form_id, status) VALUES (%s, %s, %s, %s)",
				$test_id,
				$form_plugin,
				$form_id,
				$status
			)
		);
	}

	/**
	 * Fetch row by test id.
	 *
	 * @param string $test_id UUID.
	 * @return object|null
	 */
	public static function find_by_test_id( $test_id ) {
		global $wpdb;

		$test_id = sanitize_text_field( (string) $test_id );
		if ( '' === $test_id ) {
			return null;
		}

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Lookup against a custom table; table name from $wpdb->prefix, value bound via prepare().
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE test_id = %s LIMIT 1",
				$test_id
			)
		);

		return is_object( $row ) ? $row : null;
	}

	/**
	 * Delete rows older than 24 hours.
	 *
	 * @return void
	 */
	public static function cleanup_expired() {
		global $wpdb;

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Scheduled cleanup of a custom table; table name from $wpdb->prefix, no user input.
		$wpdb->query(
			"DELETE FROM `{$table}` WHERE created_at < DATE_SUB( NOW(), INTERVAL 24 HOUR )"
		);
	}
}
