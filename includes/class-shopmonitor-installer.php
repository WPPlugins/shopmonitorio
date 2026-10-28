<?php
/**
 * Activation / deactivation hooks.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Install and uninstall routines.
 */
class ShopMonitor_Installer {

	/**
	 * Plugin activation.
	 *
	 * @return void
	 */
	public static function activate() {
		ShopMonitor_Nonce::create_table();
		ShopMonitor_Form_Submission::create_table();
		ShopMonitor_Shop_Email::create_table();
		ShopMonitor_Nonce::schedule_cron();
		if ( class_exists( 'ShopMonitor_Woo' ) ) {
			ShopMonitor_Woo::schedule_cron();
		}
	}

	/**
	 * Plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		ShopMonitor_Nonce::unschedule_cron();
		if ( class_exists( 'ShopMonitor_Woo' ) ) {
			ShopMonitor_Woo::unschedule_cron();
		}
	}

	/**
	 * Ensure DB table exists (e.g. after plugin update without re-activation).
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		global $wpdb;

		$table  = ShopMonitor_Nonce::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check for a custom table on upgrade; not cacheable.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			self::activate();
			return;
		}

		$sub_table = ShopMonitor_Form_Submission::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check for a custom table on upgrade; not cacheable.
		$sub_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sub_table ) );
		if ( $sub_exists !== $sub_table ) {
			ShopMonitor_Form_Submission::create_table();
		}

		$shop_email_table = ShopMonitor_Shop_Email::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check for a custom table on upgrade; not cacheable.
		$shop_email_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $shop_email_table ) );
		if ( $shop_email_exists !== $shop_email_table ) {
			ShopMonitor_Shop_Email::create_table();
		}

		ShopMonitor_Form_Submission::maybe_upgrade_schema();

		if ( ! wp_next_scheduled( ShopMonitor_Nonce::CRON_HOOK ) ) {
			ShopMonitor_Nonce::schedule_cron();
		}
		if ( class_exists( 'ShopMonitor_Woo' ) && ( ! wp_next_scheduled( ShopMonitor_Woo::CRON_ROTATE_USER ) || ! wp_next_scheduled( ShopMonitor_Woo::CRON_CLEANUP_ORPHANS ) ) ) {
			ShopMonitor_Woo::schedule_cron();
		}
	}
}
