<?php
/**
 * One-time nonce storage for JWT replay protection.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Nonce table and cleanup.
 */
class ShopMonitor_Nonce {

	const CRON_HOOK = 'shopmonitor_cleanup_used_nonces';

	/**
	 * Table name without prefix.
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'sm_used_nonces';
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
			nonce varchar(64) NOT NULL,
			used_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY nonce (nonce),
			KEY used_at (used_at)
		) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Whether nonce already exists.
	 *
	 * @param string $nonce Nonce UUID.
	 * @return bool
	 */
	public static function exists( $nonce ) {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Replay-protection lookup against a custom table; must not be cached.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix; value is bound via prepare().
				"SELECT COUNT(*) FROM `{$table}` WHERE nonce = %s",
				$nonce
			)
		);
		return (int) $count > 0;
	}

	/**
	 * Insert nonce (must not exist).
	 *
	 * @param string $nonce Nonce UUID.
	 * @return bool
	 */
	public static function insert( $nonce ) {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Replay-protection insert into a custom table; must not be cached.
		$ok    = $wpdb->insert(
			$table,
			array( 'nonce' => $nonce ),
			array( '%s' )
		);
		return false !== $ok;
	}

	/**
	 * Delete nonces older than 24 hours.
	 *
	 * @return void
	 */
	public static function cleanup_expired() {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Scheduled cleanup of a custom table; table name from $wpdb->prefix, no user input.
		$wpdb->query(
			"DELETE FROM `{$table}` WHERE used_at < DATE_SUB( NOW(), INTERVAL 24 HOUR )"
		);
		if ( class_exists( 'ShopMonitor_Form_Submission', false ) ) {
			ShopMonitor_Form_Submission::cleanup_expired();
		}
	}

	/**
	 * Register cron hook callback.
	 *
	 * @return void
	 */
	public static function register_cron() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cleanup_expired' ) );
	}

	/**
	 * Schedule hourly cleanup.
	 *
	 * @return void
	 */
	public static function schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Unschedule cleanup.
	 *
	 * @return void
	 */
	public static function unschedule_cron() {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
		}
	}
}
