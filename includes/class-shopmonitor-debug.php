<?php
/**
 * Development-only diagnostics for ShopMonitor test-context (no secrets logged).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records sanitized snapshots when SHOPMONITOR_DEBUG is on and site is local/development.
 */
class ShopMonitor_Debug {

	const OPTION_EVENTS = 'shopmonitor_debug_test_context_events';
	const MAX_EVENTS    = 40;

	/**
	 * Whether debug UI and recording are allowed.
	 *
	 * Hard-off in production environment; requires explicit constant and local/dev WP environment.
	 *
	 * @return bool
	 */
	public static function is_debug_enabled() {
		$env = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
		if ( 'production' === $env ) {
			return false;
		}
		if ( ! in_array( $env, array( 'local', 'development' ), true ) ) {
			return false;
		}
		if ( ! defined( 'SHOPMONITOR_DEBUG' ) || ! SHOPMONITOR_DEBUG ) {
			return false;
		}
		/**
		 * Override debug enablement (still never runs in production env above).
		 *
		 * @since 1.0.10
		 *
		 * @param bool $enabled Default from constant + env.
		 */
		return (bool) apply_filters( 'shopmonitor_debug_enabled', true );
	}

	/**
	 * Record a test-context decision snapshot (no PII beyond request path).
	 *
	 * @param array<string,mixed> $payload Sanitized key-value pairs.
	 * @return void
	 */
	public static function record_test_context_event( array $payload ) {
		if ( ! self::is_debug_enabled() ) {
			return;
		}

		$entry = array(
			'ts'   => time(),
			'data' => self::sanitize_payload( $payload ),
		);

		$list = get_option( self::OPTION_EVENTS, array() );
		if ( ! is_array( $list ) ) {
			$list = array();
		}
		$list[] = $entry;
		if ( count( $list ) > self::MAX_EVENTS ) {
			$list = array_slice( $list, -self::MAX_EVENTS );
		}
		update_option( self::OPTION_EVENTS, $list, false );
	}

	/**
	 * @return array<int,array{ts:int,data:array<string,mixed>}>
	 */
	public static function get_events() {
		$list = get_option( self::OPTION_EVENTS, array() );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Clear stored events (e.g. from admin).
	 *
	 * @return void
	 */
	public static function clear_events() {
		delete_option( self::OPTION_EVENTS );
	}

	/**
	 * @param array<string,mixed> $payload Raw payload.
	 * @return array<string,mixed>
	 */
	private static function sanitize_payload( array $payload ) {
		$out = array();
		foreach ( $payload as $key => $value ) {
			$k = sanitize_key( (string) $key );
			if ( '' === $k ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$out[ $k ] = $value;
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$out[ $k ] = $value;
			} elseif ( is_string( $value ) ) {
				$s = wp_strip_all_tags( $value );
				if ( strlen( $s ) > 200 ) {
					$s = substr( $s, 0, 197 ) . '…';
				}
				$out[ $k ] = $s;
			} elseif ( is_array( $value ) ) {
				$out[ $k ] = self::sanitize_payload( $value );
			}
		}
		return $out;
	}
}
