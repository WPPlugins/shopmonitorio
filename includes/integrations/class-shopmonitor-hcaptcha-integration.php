<?php
/**
 * hCaptcha for WordPress: bypass for ShopMonitor test runs (CheckView parity).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * hCaptcha plugin integration (hcap_* filters).
 */
class ShopMonitor_HCaptcha_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'hcaptcha' ) ) {
			return;
		}
		add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 50 );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'hcaptcha' ) ) {
			return;
		}
		add_filter( 'hcap_activate', array( __CLASS__, 'maybe_deactivate_for_bot' ), 10, 1 );
		add_filter( 'hcap_whitelist_ip', array( __CLASS__, 'maybe_append_worker_ip' ), 10, 1 );
	}

	/**
	 * @param bool|string $active Plugin active flag from hCaptcha.
	 * @return bool|string
	 */
	public static function maybe_deactivate_for_bot( $active ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'hcaptcha' ) ) {
			return false;
		}
		return $active;
	}

	/**
	 * @param string[] $ips Whitelisted IPs.
	 * @return string[]
	 */
	public static function maybe_append_worker_ip( $ips ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'hcaptcha' ) ) {
			return is_array( $ips ) ? $ips : array();
		}
		if ( ! is_array( $ips ) ) {
			$ips = array();
		}
		$ip = ShopMonitor_IP_Whitelist::get_visitor_ip_if_worker();
		if ( '' !== $ip && ! in_array( $ip, $ips, true ) ) {
			$ips[] = $ip;
		}
		return $ips;
	}
}
