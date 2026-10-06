<?php
/**
 * CleanTalk: skip spam checks and optional API allowlist for worker IP.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CleanTalk integration.
 */
class ShopMonitor_CleanTalk_Integration {

	const TRANSIENT_PREFIX = 'shopmonitor_ct_allow_';

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'cleantalk' )
			&& ! ShopMonitor_Test_Context::integration_enabled( 'gravityforms' ) ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'maybe_set_executed_sentinel' ), 1 );
		if ( ShopMonitor_Test_Context::integration_enabled( 'cleantalk' ) ) {
			add_filter( 'apbct_skip_spam_check', array( __CLASS__, 'maybe_skip_spam_check' ), 10, 2 );
			add_action( 'shutdown', array( __CLASS__, 'maybe_remote_allow_ip' ), 0 );
		}
	}

	/**
	 * Set CleanTalk's internal skip sentinel early on bot requests.
	 *
	 * CleanTalk's GF integration deletes leads inline when spam; the sentinel
	 * makes apbct_form__gravityForms__isSkippedRequest() return true.
	 *
	 * @return void
	 */
	public static function maybe_set_executed_sentinel() {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'cleantalk' )
			|| ShopMonitor_Test_Context::should_bypass_module( 'gravityforms' ) ) {
			$GLOBALS['cleantalk_executed'] = true;
		}
	}

	/**
	 * @param bool  $skip   Skip spam check.
	 * @param mixed $params Plugin-specific params.
	 * @return bool
	 */
	public static function maybe_skip_spam_check( $skip, $params ) {
		unset( $params );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'cleantalk' ) ) {
			return true;
		}
		return $skip;
	}

	/**
	 * Best-effort remote allowlist (anti-spam + firewall) when API key is available.
	 *
	 * @return void
	 */
	public static function maybe_remote_allow_ip() {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'cleantalk' ) ) {
			return;
		}

		/**
		 * Disable remote CleanTalk API allow_ip calls (local skip only).
		 *
		 * @since 1.0.7
		 *
		 * @param bool $do_remote Default true.
		 */
		if ( ! apply_filters( 'shopmonitor_cleantalk_remote_allow_ip', true ) ) {
			return;
		}

		$ip = ShopMonitor_IP_Whitelist::get_visitor_ip_if_worker();
		if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return;
		}

		$key = self::get_cleantalk_auth_key();
		if ( '' === $key ) {
			return;
		}

		$tkey = self::TRANSIENT_PREFIX . md5( $key . '|' . $ip );
		if ( get_transient( $tkey ) ) {
			return;
		}

		$url = add_query_arg(
			array(
				'method_name' => 'allow_ip',
				'auth_key'    => $key,
				'ip'          => $ip,
			),
			'https://api.cleantalk.org/'
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 8,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return;
		}

		set_transient( $tkey, 1, HOUR_IN_SECONDS );
	}

	/**
	 * @return string
	 */
	protected static function get_cleantalk_auth_key() {
		$data = get_option( 'cleantalk_data' );
		if ( is_array( $data ) && ! empty( $data['api_key'] ) && is_string( $data['api_key'] ) ) {
			return trim( $data['api_key'] );
		}
		$alt = get_option( 'cleantalk_options' );
		if ( is_array( $alt ) && ! empty( $alt['apikey'] ) && is_string( $alt['apikey'] ) ) {
			return trim( $alt['apikey'] );
		}
		return '';
	}
}
