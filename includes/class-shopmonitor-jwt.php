<?php
/**
 * JWT validation for inbound SaaS → WordPress REST (RS256).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * ShopMonitor JWT helpers.
 */
class ShopMonitor_JWT {

	const TRANSIENT_PUBLIC_KEY = 'shopmonitor_saas_pk';
	const PUBLIC_KEY_TTL       = 12 * HOUR_IN_SECONDS;

	/**
	 * Ensure trailing slash for URL comparison.
	 *
	 * @param string $string URL or path.
	 * @return string
	 */
	public static function ensure_trailing_slash( $string ) {
		return rtrim( (string) $string, '/' ) . '/';
	}

	/**
	 * Fetch and cache the API public key (PEM).
	 *
	 * @return string|\WP_Error
	 */
	public static function get_public_key() {
		$cached = get_transient( self::TRANSIENT_PUBLIC_KEY );
		if ( is_string( $cached ) && '' !== trim( $cached ) ) {
			return trim( $cached );
		}

		$api = ShopMonitor_API::instance();
		$url = $api->get_api_url() . '/api/helper/public_key';

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept' => 'text/plain, application/x-pem-file, */*',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 || ! is_string( $body ) || '' === trim( $body ) ) {
			return new \WP_Error(
				'shopmonitor_public_key_http',
				__( 'Could not load ShopMonitor public key from API.', 'shopmonitorio' ),
				array( 'status' => 503 )
			);
		}

		$pem = trim( $body );
		set_transient( self::TRANSIENT_PUBLIC_KEY, $pem, self::PUBLIC_KEY_TTL );

		return $pem;
	}

	/**
	 * Validate an email-control JWT sent by the ShopMonitor worker in the
	 * `X-ShopMonitor-Auth` request header.
	 *
	 * Unlike `validate_bearer_jwt()` this token is NOT one-time: the worker sets it
	 * as a Playwright extra HTTP header reused on every request within a run.
	 * Replay protection is handled by the short `exp` claim (~20-minute TTL).
	 * The claims are verified but NOT consumed from the nonce table.
	 *
	 * Returns an associative array with verified claims on success:
	 *   - emailRouting   (string)  'block' | 'reroute' | 'default' (legacy; reroute behaves as default)
	 *   - emailTarget    (string)  legacy reroute target (ignored)
	 *   - testId         (string)  UUID v4 identifying the run
	 *   - emailCheck     (bool)    observe shop mails for this run
	 *   - emailBlocking  (bool)    withhold non-owner shop mails for this run
	 *
	 * Returns WP_Error or false on any validation failure. Callers MUST treat all
	 * non-array returns as "no interception permitted".
	 *
	 * @since 1.2.0
	 *
	 * @param string $token Raw JWT string (without 'Bearer ' prefix).
	 * @return array<string,string>|\WP_Error|false
	 */
	public static function validate_email_control_token( $token ) {
		if ( ! is_string( $token ) || '' === trim( $token ) ) {
			return false;
		}

		$key = self::get_public_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}

		/**
		 * @since 1.0.6
		 */
		$leeway      = (int) apply_filters( 'shopmonitor_jwt_leeway', 5 );
		JWT::$leeway = max( 0, $leeway );

		$decoded = null;
		try {
			$decoded = JWT::decode( $token, new Key( $key, 'RS256' ) );
		} catch ( \Exception $e ) {
			delete_transient( self::TRANSIENT_PUBLIC_KEY );
			$key = self::get_public_key();
			if ( is_wp_error( $key ) ) {
				return $key;
			}
			try {
				$decoded = JWT::decode( $token, new Key( $key, 'RS256' ) );
			} catch ( \Exception $e2 ) {
				return new \WP_Error(
					'shopmonitor_email_control_token_invalid',
					__( 'Invalid or expired email control token.', 'shopmonitorio' ),
					array( 'status' => 401 )
				);
			}
		}

		$jwt = (array) $decoded;

		if ( empty( $jwt['websiteUrl'] ) || ! is_string( $jwt['websiteUrl'] ) ) {
			return false;
		}

		$default_site_url = self::ensure_trailing_slash( (string) get_bloginfo( 'url' ) );
		/**
		 * @since 1.0.6
		 */
		$site_url = apply_filters( 'shopmonitor_site_url', $default_site_url );

		if ( ! self::origins_match( $site_url, $jwt['websiteUrl'] ) ) {
			return false;
		}

		if ( ! empty( $jwt['exp'] ) && (int) $jwt['exp'] < time() ) {
			return false;
		}

		$allowed_routing = array( 'block', 'reroute', 'default' );
		$email_routing   = isset( $jwt['emailRouting'] ) && is_string( $jwt['emailRouting'] )
			? $jwt['emailRouting']
			: 'default';
		if ( ! in_array( $email_routing, $allowed_routing, true ) ) {
			$email_routing = 'default';
		}

		$email_target = isset( $jwt['emailTarget'] ) && is_string( $jwt['emailTarget'] )
			? sanitize_email( trim( $jwt['emailTarget'] ) )
			: '';

		if ( 'reroute' === $email_routing ) {
			$email_routing = 'default';
		}

		$test_id = isset( $jwt['testId'] ) && is_string( $jwt['testId'] )
			? sanitize_text_field( trim( $jwt['testId'] ) )
			: '';

		$email_check    = self::jwt_bool_claim( $jwt, 'emailCheck' );
		$email_blocking = self::jwt_bool_claim( $jwt, 'emailBlocking' );

		if ( 'block' === $email_routing ) {
			$email_blocking = true;
			$email_check    = false;
		}

		if ( $email_blocking && $email_check ) {
			$email_check = false;
		}

		return array(
			'emailRouting'  => $email_routing,
			'emailTarget'   => $email_target,
			'testId'        => $test_id,
			'emailCheck'    => $email_check,
			'emailBlocking' => $email_blocking,
		);
	}

	/**
	 * Parse a boolean JWT claim (true/false, 1/0, "true"/"false").
	 *
	 * @param array<string,mixed> $jwt   Decoded payload.
	 * @param string              $key   Claim name.
	 * @return bool
	 */
	private static function jwt_bool_claim( array $jwt, $key ) {
		if ( ! array_key_exists( $key, $jwt ) ) {
			return false;
		}
		$value = $jwt[ $key ];
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (int) $value === 1;
		}
		if ( is_string( $value ) ) {
			$norm = strtolower( trim( $value ) );
			return in_array( $norm, array( '1', 'true', 'yes', 'on' ), true );
		}
		return false;
	}

	/**
	 * Whether string is a UUID (v4-style, case-insensitive).
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function is_valid_uuid( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return false;
		}
		return (bool) preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
			$value
		);
	}

	/**
	 * Compare two URLs by origin (scheme, host, port).
	 *
	 * @param string $url1 First URL.
	 * @param string $url2 Second URL.
	 * @return bool
	 */
	public static function origins_match( $url1, $url2 ) {
		$parsed1 = wp_parse_url( $url1 );
		$parsed2 = wp_parse_url( $url2 );

		if ( ! $parsed1 || ! $parsed2 ) {
			return false;
		}

		$scheme1 = isset( $parsed1['scheme'] ) ? strtolower( $parsed1['scheme'] ) : 'http';
		$scheme2 = isset( $parsed2['scheme'] ) ? strtolower( $parsed2['scheme'] ) : 'http';

		$host1 = isset( $parsed1['host'] ) ? strtolower( $parsed1['host'] ) : '';
		$host2 = isset( $parsed2['host'] ) ? strtolower( $parsed2['host'] ) : '';

		$port1 = isset( $parsed1['port'] ) ? $parsed1['port'] : ( 'https' === $scheme1 ? 443 : 80 );
		$port2 = isset( $parsed2['port'] ) ? $parsed2['port'] : ( 'https' === $scheme2 ? 443 : 80 );

		return ( $scheme1 === $scheme2 ) && ( $host1 === $host2 ) && ( $port1 === $port2 );
	}

	/**
	 * Validate Authorization Bearer JWT; return nonce string or WP_Error / false.
	 *
	 * @param string $auth_header Full Authorization header value (e.g. "Bearer ...").
	 * @return string|\WP_Error|false
	 */
	public static function validate_bearer_jwt( $auth_header ) {
		if ( ! is_string( $auth_header ) || '' === $auth_header ) {
			return new \WP_Error(
				'shopmonitor_no_auth',
				__( 'Authorization header missing.', 'shopmonitorio' ),
				array( 'status' => 401 )
			);
		}

		if ( strpos( $auth_header, 'Bearer ' ) !== 0 ) {
			return new \WP_Error(
				'shopmonitor_invalid_auth',
				__( 'Authorization must use Bearer token.', 'shopmonitorio' ),
				array( 'status' => 401 )
			);
		}

		$token = substr( $auth_header, 7 );
		$key   = self::get_public_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}

		/**
		 * Filter: leeway in seconds for JWT `nbf` / `exp` (clock skew).
		 *
		 * @since 1.0.6
		 *
		 * @param int $leeway Seconds.
		 */
		$leeway = (int) apply_filters( 'shopmonitor_jwt_leeway', 5 );
		JWT::$leeway = max( 0, $leeway );

		$decoded = null;
		try {
			$decoded = JWT::decode( $token, new Key( $key, 'RS256' ) );
		} catch ( \Exception $e ) {
			// Signature or expiration failed. Try to refresh the public key once.
			delete_transient( self::TRANSIENT_PUBLIC_KEY );
			$key = self::get_public_key();
			
			if ( is_wp_error( $key ) ) {
				return $key;
			}

			try {
				$decoded = JWT::decode( $token, new Key( $key, 'RS256' ) );
			} catch ( \Exception $e2 ) {
				return new \WP_Error(
					'shopmonitor_jwt_invalid',
					__( 'Invalid or expired token.', 'shopmonitorio' ),
					array( 'status' => 401 )
				);
			}
		}

		$jwt = (array) $decoded;

		$default_site_url = self::ensure_trailing_slash( (string) get_bloginfo( 'url' ) );
		/**
		 * Filter: site URL used for JWT `websiteUrl` binding (multisite / proxies).
		 *
		 * @since 1.0.6
		 *
		 * @param string $default_site_url Home URL with trailing slash.
		 */
		$site_url = apply_filters( 'shopmonitor_site_url', $default_site_url );

		if ( empty( $jwt['websiteUrl'] ) || ! is_string( $jwt['websiteUrl'] ) ) {
			return false;
		}

		if ( ! self::origins_match( $site_url, $jwt['websiteUrl'] ) ) {
			return false;
		}

		if ( ! empty( $jwt['exp'] ) && (int) $jwt['exp'] < time() ) {
			return false;
		}

		if ( empty( $jwt['_shopmonitor_nonce'] ) || ! is_string( $jwt['_shopmonitor_nonce'] ) ) {
			return false;
		}

		return $jwt['_shopmonitor_nonce'];
	}
}
