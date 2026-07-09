<?php
/**
 * Intercept wp_mail during ShopMonitor test runs using a server-signed RS256 token.
 *
 * Email routing (block/reroute) and the target address are sourced exclusively from
 * cryptographically verified JWT claims (X-ShopMonitor-Auth header). Raw request
 * headers never influence recipient addresses.
 *
 * Security-critical WordPress emails (password reset, email change) and emails
 * addressed to existing user accounts are unconditionally protected and will never
 * be blocked or rerouted, even when a valid token is present.
 *
 * @package ShopMonitor
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block or reroute shop emails when a valid ShopMonitor email-control JWT is present.
 */
class ShopMonitor_Email_Interceptor {

	/**
	 * In-request flag: set to true when WordPress is sending a security-critical email.
	 * The interceptor refuses to act while this flag is set.
	 *
	 * @var bool
	 */
	private static $sending_security_email = false;

	/**
	 * @return void
	 */
	public static function init() {
		// Mark security-critical WordPress email flows so we can hard-exempt them.
		add_action( 'lostpassword_post', array( __CLASS__, 'mark_security_email' ) );
		add_action( 'retrieve_password', array( __CLASS__, 'mark_security_email' ) );
		add_action( 'send_email_change_email', array( __CLASS__, 'mark_security_email' ) );
		add_action( 'send_password_change_email', array( __CLASS__, 'mark_security_email' ) );

		add_filter( 'pre_wp_mail', array( __CLASS__, 'filter_pre_wp_mail' ), 5, 2 );
		add_filter( 'wp_mail', array( __CLASS__, 'filter_wp_mail' ), 5, 1 );
	}

	/**
	 * Set the security-email flag. Called on hooks that precede password-reset and
	 * email-change emails. Once set within a request, the flag is never cleared.
	 *
	 * @return void
	 */
	public static function mark_security_email() {
		self::$sending_security_email = true;
	}

	/**
	 * Retrieve and validate the email-control claims for the current request.
	 * Returns null when the token is absent, invalid, or a security email is in flight.
	 *
	 * @return array<string,string>|null
	 */
	private static function get_claims() {
		if ( self::$sending_security_email ) {
			return null;
		}
		return ShopMonitor_Test_Context::get_email_control_claims();
	}

	/**
	 * Whether the given email address belongs to an existing WordPress user.
	 * Recipients that are registered users are never rerouted.
	 *
	 * @param string $email Email address.
	 * @return bool
	 */
	private static function is_existing_user_email( $email ) {
		if ( ! is_email( $email ) ) {
			return false;
		}
		return (bool) get_user_by( 'email', $email );
	}

	/**
	 * Short-circuit mail send when routing is "block" (treated as success).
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
		$claims = self::get_claims();
		if ( null === $claims ) {
			return null;
		}
		if ( 'block' !== $claims['emailRouting'] ) {
			return null;
		}
		return true;
	}

	/**
	 * Rewrite recipients to the signed target address when routing is "reroute".
	 *
	 * @param array<string,mixed> $args wp_mail args (to, subject, message, headers, attachments).
	 * @return array<string,mixed>
	 */
	public static function filter_wp_mail( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$claims = self::get_claims();
		if ( null === $claims ) {
			return $args;
		}
		if ( 'reroute' !== $claims['emailRouting'] ) {
			return $args;
		}
		$target = $claims['emailTarget'];
		if ( '' === $target || ! is_email( $target ) ) {
			return $args;
		}

		// Hard-protect existing user accounts even when a valid token is present.
		$original_to = isset( $args['to'] ) ? $args['to'] : '';
		if ( is_array( $original_to ) ) {
			foreach ( $original_to as $addr ) {
				if ( self::is_existing_user_email( (string) $addr ) ) {
					return $args;
				}
			}
		} elseif ( is_string( $original_to ) && self::is_existing_user_email( $original_to ) ) {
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
		$kept  = array();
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
