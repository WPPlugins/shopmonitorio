<?php
/**
 * App/API URL helpers (deep links to ShopMonitor.io). No account API keys.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ShopMonitor_API
 */
class ShopMonitor_API {

	/**
	 * Singleton.
	 *
	 * @var ShopMonitor_API|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return ShopMonitor_API
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {}

	/**
	 * Base API URL (no trailing slash).
	 *
	 * @return string
	 */
	public function get_api_url() {
		return $this->sanitize_base_url( SHOPMONITOR_API_URL, 'https://api.shopmonitor.io' );
	}

	/**
	 * App URL for deep links (no trailing slash).
	 *
	 * @return string
	 */
	public function get_app_url() {
		return $this->sanitize_base_url( SHOPMONITOR_APP_URL, 'https://app.shopmonitor.io' );
	}

	/**
	 * Validate and normalize base URL option.
	 *
	 * Intentionally does not use wp_http_validate_url(): only ports 80, 443, 8080
	 * are allowed there (http_allowed_safe_ports filter) — local APIs often use
	 * 3011/3000 and would otherwise be rejected and replaced by the production URL.
	 *
	 * @param mixed  $value Raw option value.
	 * @param string $fallback Default URL.
	 * @return string
	 */
	private function sanitize_base_url( $value, $fallback ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return untrailingslashit( $fallback );
		}

		$sanitized = esc_url_raw( $value );
		if ( '' === $sanitized ) {
			return untrailingslashit( $fallback );
		}

		$parts = wp_parse_url( $sanitized );
		if ( empty( $parts['scheme'] ) || ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return untrailingslashit( $fallback );
		}
		if ( empty( $parts['host'] ) ) {
			return untrailingslashit( $fallback );
		}

		return untrailingslashit( $sanitized );
	}

	/**
	 * Build external app link.
	 *
	 * @param string $path Path after domain, e.g. "websites/1".
	 * @return string
	 */
	public function app_link( $path ) {
		$path = ltrim( (string) $path, '/' );
		return $this->get_app_url() . '/' . $path;
	}
}
