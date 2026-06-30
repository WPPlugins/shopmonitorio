<?php
/**
 * Intercept wp_mail during ShopMonitor test runs (worker IP + test id) using HTTP headers from Playwright.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block or reroute shop emails when X-ShopMonitor-Email-* headers are set on bot requests.
 */
class ShopMonitor_Email_Interceptor {

	/**
	 * @return void
	 */
	public static function init() {
		add_filter( 'pre_wp_mail', array( __CLASS__, 'filter_pre_wp_mail' ), 5, 2 );
		add_filter( 'wp_mail', array( __CLASS__, 'filter_wp_mail' ), 5, 1 );
	}

	/**
	 * Short-circuit mail send when routing is "block" (treated as success, no PHPMailer).
	 *
	 * @param mixed $pre  Short-circuit value.
	 * @param array $atts Mail attributes.
	 * @return mixed|null
	 */
	public static function filter_pre_wp_mail( $pre, $atts ) {
		unset( $atts );
		if ( null !== $pre ) {
			return $pre;
		}
		if ( ! ShopMonitor_Test_Context::is_bot_request() ) {
			return null;
		}
		$routing = ShopMonitor_Test_Context::get_email_routing_from_request();
		if ( 'block' !== $routing ) {
			return null;
		}
		return true;
	}

	/**
	 * Rewrite recipients when routing is "reroute" to the ShopMonitor notification address.
	 *
	 * @param array<string,mixed> $args wp_mail args (to, subject, message, headers, attachments).
	 * @return array<string,mixed>
	 */
	public static function filter_wp_mail( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		if ( ! ShopMonitor_Test_Context::is_bot_request() ) {
			return $args;
		}
		$routing = ShopMonitor_Test_Context::get_email_routing_from_request();
		if ( 'reroute' !== $routing ) {
			return $args;
		}
		$target = ShopMonitor_Test_Context::get_email_target_from_request();
		if ( '' === $target || ! is_email( $target ) ) {
			return $args;
		}
		$args['to'] = $target;
		// Avoid duplicate copies to shop addresses via Cc/Bcc during reroute-only sends.
		if ( isset( $args['headers'] ) && '' !== $args['headers'] ) {
			$args['headers'] = self::strip_cc_bcc_from_headers( $args['headers'] );
		}
		return $args;
	}

	/**
	 * Remove Cc/Bcc lines from a string or array of header lines.
	 *
	 * @param string|string[] $headers Headers for wp_mail.
	 * @return string|string[]
	 */
	private static function strip_cc_bcc_from_headers( $headers ) {
		if ( is_array( $headers ) ) {
			$out = array();
			foreach ( $headers as $line ) {
				if ( ! is_string( $line ) ) {
					continue;
				}
				$trim = ltrim( $line );
				if ( 0 === stripos( $trim, 'cc:' ) || 0 === stripos( $trim, 'bcc:' ) ) {
					continue;
				}
				$out[] = $line;
			}
			return $out;
		}
		$lines = explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
		$kept    = array();
		foreach ( $lines as $line ) {
			$trim = ltrim( $line );
			if ( '' === $trim ) {
				$kept[] = $line;
				continue;
			}
			if ( 0 === stripos( $trim, 'cc:' ) || 0 === stripos( $trim, 'bcc:' ) ) {
				continue;
			}
			$kept[] = $line;
		}
		return implode( "\n", $kept );
	}
}
