<?php
/**
 * WP Force Login: bypass redirect for ShopMonitor bot requests.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Force Login (kevinvess/wp-force-login) integration.
 */
class ShopMonitor_Force_Login_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'force_login' ) ) {
			return;
		}
		add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 50 );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'force_login' ) ) {
			return;
		}

		// Primary hook (WP Force Login ≥5.0).
		add_filter( 'v_forcelogin_bypass', array( __CLASS__, 'maybe_bypass' ), 10, 2 );

		// Alternate / fork-compatible hook names (defensive no-ops if unused).
		add_filter( 'wp_force_login_bypass', array( __CLASS__, 'maybe_bypass' ), 10, 2 );
	}

	/**
	 * @param bool   $bypass      Whether to disable Force Login.
	 * @param string $visited_url Visited URL (optional).
	 * @return bool
	 */
	public static function maybe_bypass( $bypass, $visited_url = '' ) {
		unset( $visited_url );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'force_login' ) ) {
			return true;
		}
		return (bool) $bypass;
	}
}
