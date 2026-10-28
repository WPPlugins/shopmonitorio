<?php
/**
 * Intercept wp_mail during ShopMonitor test runs using a server-signed RS256 token.
 *
 * Email blocking is sourced from cryptographically verified JWT claims
 * (X-ShopMonitor-Auth header). Raw request headers never influence mail delivery.
 *
 * Security-critical WordPress emails (password reset, email change) are exempt.
 *
 * @package ShopMonitor
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block shop emails when Email Blocking is active for the run.
 */
class ShopMonitor_Email_Interceptor {

	/**
	 * In-request flag: set to true when WordPress is sending a security-critical email.
	 *
	 * @var bool
	 */
	private static $sending_security_email = false;

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'lostpassword_post', array( __CLASS__, 'mark_security_email' ) );
		add_action( 'retrieve_password', array( __CLASS__, 'mark_security_email' ) );
		add_action( 'send_email_change_email', array( __CLASS__, 'mark_security_email' ) );
		add_action( 'send_password_change_email', array( __CLASS__, 'mark_security_email' ) );

		add_filter( 'pre_wp_mail', array( __CLASS__, 'filter_pre_wp_mail' ), 5, 2 );
	}

	/**
	 * @return bool
	 */
	public static function is_security_email_in_flight() {
		return self::$sending_security_email;
	}

	/**
	 * @return void
	 */
	public static function mark_security_email() {
		self::$sending_security_email = true;
	}

	/**
	 * Whether Email Blocking is active for this mail (JWT or deferred order meta).
	 *
	 * @param array<string,mixed> $atts wp_mail attributes.
	 * @return bool
	 */
	private static function should_block_shop_mail( array $atts ) {
		$order = ShopMonitor_Shop_Email::order_from_wc_email( ShopMonitor_Shop_Email::get_current_wc_email_for_interceptor() );
		$ctx   = ShopMonitor_Shop_Email::resolve_run_context( $order );
		if ( null === $ctx || ! $ctx['email_blocking'] ) {
			return false;
		}
		if ( ! ShopMonitor_Shop_Email::mail_belongs_to_run( $ctx, $order ) ) {
			return false;
		}

		$kind = ShopMonitor_Shop_Email::classify_mail( $atts, ShopMonitor_Shop_Email::get_current_wc_email_for_interceptor() );
		if ( ShopMonitor_Shop_Email::is_owner_kind( $kind ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Short-circuit mail send when Email Blocking applies (treated as success).
	 *
	 * @param mixed $pre  Short-circuit value.
	 * @param array $atts Mail attributes.
	 * @return mixed|null
	 */
	public static function filter_pre_wp_mail( $pre, $atts ) {
		if ( null !== $pre ) {
			return $pre;
		}
		if ( self::$sending_security_email ) {
			return null;
		}
		if ( ! is_array( $atts ) ) {
			return null;
		}

		if ( self::should_block_shop_mail( $atts ) ) {
			ShopMonitor_Shop_Email::maybe_record_blocked_withheld( $atts );
			return true;
		}

		return null;
	}
}
