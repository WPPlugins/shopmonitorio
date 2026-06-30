<?php
/**
 * Security plugins: request-scoped whitelist for worker IP (Wordfence, Defender, AIOWPS, Solid Security).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Security / firewall integration.
 */
class ShopMonitor_Security_Whitelist_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'security_whitelist' ) ) {
			return;
		}
		add_filter( 'itsec_white_ips', array( __CLASS__, 'itsec_append_worker_ip' ), 999 );
		add_filter( 'aiowps_ip_whitelist_list', array( __CLASS__, 'aiowps_append' ), 999 );
		add_filter( 'wordfence_ls_whitelist', array( __CLASS__, 'wordfence_append' ), 999 );
		add_filter( 'wd_ip_lockout_whitelist_ips', array( __CLASS__, 'defender_append' ), 999 );
	}

	/**
	 * Solid Security / iThemes.
	 *
	 * @param string[] $ips IPs.
	 * @return string[]
	 */
	public static function itsec_append_worker_ip( $ips ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'security_whitelist' ) ) {
			return $ips;
		}
		return self::append_ip( $ips );
	}

	/**
	 * All-In-One WP Security.
	 *
	 * @param string[]|mixed $ips IPs.
	 * @return string[]|mixed
	 */
	public static function aiowps_append( $ips ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'security_whitelist' ) ) {
			return $ips;
		}
		if ( ! is_array( $ips ) ) {
			$ips = array();
		}
		return self::append_ip( $ips );
	}

	/**
	 * Wordfence Live Traffic / WAF (filter name may vary by version).
	 *
	 * @param string[] $ips IPs.
	 * @return string[]
	 */
	public static function wordfence_append( $ips ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'security_whitelist' ) ) {
			return $ips;
		}
		return self::append_ip( is_array( $ips ) ? $ips : array() );
	}

	/**
	 * Defender Pro IP lockout whitelist.
	 *
	 * @param string[] $ips IPs.
	 * @return string[]
	 */
	public static function defender_append( $ips ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'security_whitelist' ) ) {
			return $ips;
		}
		return self::append_ip( is_array( $ips ) ? $ips : array() );
	}

	/**
	 * @param string[] $ips List.
	 * @return string[]
	 */
	protected static function append_ip( $ips ) {
		$ip = ShopMonitor_IP_Whitelist::get_visitor_ip_if_worker();
		if ( '' === $ip ) {
			return $ips;
		}
		if ( ! in_array( $ip, $ips, true ) ) {
			$ips[] = $ip;
		}
		return $ips;
	}
}
