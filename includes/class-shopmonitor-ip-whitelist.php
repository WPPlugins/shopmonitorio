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
	 * Server key list actually used for IP resolution.
	 *
	 * By default only `REMOTE_ADDR` is trusted (proxy headers are client-controlled
	 * and trivially spoofed). Site owners behind a trusted reverse proxy can extend
	 * this list via the `shopmonitor_trusted_proxy_headers` filter.
	 *
	 * The filter receives an empty array and must return a list of `$_SERVER` keys
	 * (e.g. `array( 'HTTP_X_FORWARDED_FOR' )`) that their proxy reliably sets.
	 * REMOTE_ADDR is always appended last and cannot be removed.
	 *
	 * @since 1.2.0 Changed default from "all known proxy headers" to REMOTE_ADDR-only.
	 *
	 * @return string[]
	 */
	public static function get_header_keys_for_ip() {
		/**
		 * Opt-in list of trusted reverse-proxy header keys for worker IP detection.
		 *
		 * @since 1.2.0
		 *
		 * @param string[] $headers Empty by default (REMOTE_ADDR only). Extend with
		 *                          keys such as 'HTTP_X_FORWARDED_FOR' only when a
		 *                          trusted proxy reliably sets that header.
		 */
		$extra = (array) apply_filters( 'shopmonitor_trusted_proxy_headers', array() );

		$allowed = array();
		foreach ( $extra as $key ) {
			if ( is_string( $key ) && '' !== $key ) {
				$allowed[] = strtoupper( sanitize_key( $key ) );
			}
		}

		$allowed[] = 'REMOTE_ADDR';
		return array_values( array_unique( $allowed ) );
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
			// Never add loopback addresses to the remotely-reachable allowlist —
			// an attacker can spoof X-Forwarded-For to '127.0.0.1' and bypass the
			// check. Loopback is only meaningful on REMOTE_ADDR when the worker
			// truly runs on the same host (handled naturally by REMOTE_ADDR).
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) && ! self::is_loopback_ip( $ip ) ) {
				$ips[] = $ip;
			}
		}

		$ips = array_values( array_unique( $ips ) );
		set_transient( self::TRANSIENT_IPS, $ips, self::IP_CACHE_TTL );

		return $ips;
	}

	/**
	 * Whether an IP address is a loopback address (IPv4 or IPv6).
	 *
	 * @param string $ip Validated IP address.
	 * @return bool
	 */
	public static function is_loopback_ip( $ip ) {
		return '127.0.0.1' === $ip
			|| '::1' === $ip
			|| 0 === strpos( $ip, '127.' );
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
	 * Visitor IP if it matches a worker IP, empty string otherwise.
	 *
	 * Only inspects header keys returned by {@see get_header_keys_for_ip()}, which
	 * defaults to REMOTE_ADDR only. Loopback addresses in the request are only
	 * accepted when REMOTE_ADDR itself is a loopback address.
	 *
	 * @return string
	 */
	public static function get_visitor_ip_if_worker() {
		$list = self::get_worker_ips();
		if ( null === $list || ! is_array( $list ) ) {
			return '';
		}

		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] )
			? trim( self::get_server_value( 'REMOTE_ADDR' ) )
			: '';

		foreach ( self::get_header_keys_for_ip() as $key ) {
			if ( ! isset( $_SERVER[ $key ] ) ) {
				continue;
			}
			$raw = self::get_server_value( $key );
			foreach ( explode( ',', $raw ) as $part ) {
				$ip = trim( $part );
				$ip = preg_replace( '/:\d{1,5}$/', '', $ip );
				if ( ! $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					continue;
				}
				if ( self::is_loopback_ip( $ip ) ) {
					// Only accept loopback when REMOTE_ADDR is itself loopback.
					// Prevents X-Forwarded-For: 127.0.0.1 spoofing from a remote host.
					if ( self::is_loopback_ip( $remote_addr ) ) {
						return sanitize_text_field( $ip );
					}
					continue;
				}
				if ( in_array( $ip, $list, true ) ) {
					return sanitize_text_field( $ip );
				}
			}
		}

		return '';
	}
}
