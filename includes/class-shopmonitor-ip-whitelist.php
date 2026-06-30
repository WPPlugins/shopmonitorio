<?php
/**
 * Worker IP list from API (cached) and visitor IP detection.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * IP whitelist helpers for future spam/security plugin integration.
 */
class ShopMonitor_IP_Whitelist {

	const TRANSIENT_IPS = 'shopmonitor_worker_ips';
	const IP_CACHE_TTL  = 12 * HOUR_IN_SECONDS;

	/**
	 * Header keys to inspect for client IP (first match wins).
	 *
	 * @return string[]
	 */
	public static function get_header_keys_for_ip() {
		return array(
			'HTTP_CF_CONNECTING_IP',
			'HTTP_X_REAL_IP',
			'HTTP_X_FORWARDED_FOR',
			'HTTP_X_FORWARDED',
			'HTTP_CLIENT_IP',
			'HTTP_X_CLUSTER_CLIENT_IP',
			'HTTP_FORWARDED_FOR',
			'HTTP_FORWARDED',
			'REMOTE_ADDR',
		);
	}

	/**
	 * Get raw server value.
	 *
	 * @param string $key Server key.
	 * @return string
	 */
	public static function get_server_value( $key ) {
		return isset( $_SERVER[ $key ] ) ? wp_strip_all_tags( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	/**
	 * Cached list of worker IPs from API.
	 *
	 * @return string[]|null Null on fetch failure.
	 */
	public static function get_worker_ips() {
		$cached = get_transient( self::TRANSIENT_IPS );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$api = ShopMonitor_API::instance();
		$url = $api->get_api_url() . '/api/helper/whitelist.json';

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 || ! is_string( $body ) ) {
			return null;
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || empty( $data['ipAddresses'] ) || ! is_array( $data['ipAddresses'] ) ) {
			return null;
		}

		$ips = array();
		foreach ( $data['ipAddresses'] as $ip ) {
			if ( ! is_string( $ip ) ) {
				continue;
			}
			$ip = trim( $ip );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				$ips[] = $ip;
			}
		}

		$ips[] = '::1';
		$ips[] = '127.0.0.1';

		$ips = array_values( array_unique( $ips ) );
		set_transient( self::TRANSIENT_IPS, $ips, self::IP_CACHE_TTL );

		return $ips;
	}

	/**
	 * Whether IP is in worker list.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_worker_ip( $ip ) {
		$list = self::get_worker_ips();
		if ( null === $list || ! is_array( $list ) ) {
			return false;
		}
		return in_array( $ip, $list, true );
	}

	/**
	 * Best-effort visitor IP if it matches a worker IP (else last seen candidate or empty string).
	 *
	 * @return string
	 */
	public static function get_visitor_ip_if_worker() {
		$list = self::get_worker_ips();
		if ( null === $list || ! is_array( $list ) ) {
			return '';
		}

		foreach ( self::get_header_keys_for_ip() as $key ) {
			if ( ! isset( $_SERVER[ $key ] ) ) {
				continue;
			}
			$raw = self::get_server_value( $key );
			foreach ( explode( ',', $raw ) as $part ) {
				$ip = trim( $part );
				$ip = preg_replace( '/:\d{1,5}$/', '', $ip );
				if ( $ip && filter_var( $ip, FILTER_VALIDATE_IP ) && in_array( $ip, $list, true ) ) {
					return sanitize_text_field( $ip );
				}
			}
		}

		return '';
	}
}
