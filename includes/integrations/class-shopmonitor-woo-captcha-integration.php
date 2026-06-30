<?php
/**
 * WooCommerce checkout/login captcha plugins: bypass for ShopMonitor test runs.
 *
 * Targets: Enhanced Cloudflare Turnstile, Koala reCAPTCHA for WooCommerce, i13 reCAPTCHA for WooCommerce.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce captcha integration.
 */
class ShopMonitor_Woo_Captcha_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'woo_captcha' ) ) {
			return;
		}
		add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 50 );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'woo_captcha' ) ) {
			return;
		}

		// Simple Cloudflare Turnstile (cf-turnstile plugin): global whitelist + exclude ShopMonitor gateway.
		add_filter( 'cfturnstile_whitelisted', array( __CLASS__, 'pass_cfturnstile_whitelist' ), 999, 1 );
		add_filter( 'option_cfturnstile_selected_payment_methods', array( __CLASS__, 'strip_shopmonitor_gateway_from_turnstile_option' ), 10, 1 );

		// Enhanced Cloudflare Turnstile for WooCommerce.
		add_filter( 'ect_validate_turnstile_checkout', array( __CLASS__, 'pass_turnstile' ), 999, 1 );
		add_filter( 'ect_validate_turnstile_register', array( __CLASS__, 'pass_turnstile' ), 999, 1 );
		add_filter( 'ect_validate_turnstile_login', array( __CLASS__, 'pass_turnstile' ), 999, 1 );

		// Koala Google reCAPTCHA for WooCommerce.
		add_filter( 'ka_recaptcha_validate_checkout', array( __CLASS__, 'pass_generic' ), 999, 1 );
		add_filter( 'ka_recaptcha_validate_register', array( __CLASS__, 'pass_generic' ), 999, 1 );

		// i13 WooCommerce reCAPTCHA.
		add_filter( 'i13_woo_recaptcha_validate_checkout', array( __CLASS__, 'pass_generic' ), 999, 1 );
		add_filter( 'i13_woo_recaptcha_validate_registration', array( __CLASS__, 'pass_generic' ), 999, 1 );
	}

	/**
	 * @param mixed $result Previous validation result.
	 * @return mixed
	 */
	public static function pass_turnstile( $result ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'woo_captcha' ) ) {
			return true;
		}
		return $result;
	}

	/**
	 * Simple Turnstile plugin: treat ShopMonitor test traffic as whitelisted (CheckView parity).
	 *
	 * @param mixed $whitelisted Previous value.
	 * @return mixed
	 */
	public static function pass_cfturnstile_whitelist( $whitelisted ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'woo_captcha' ) ) {
			return true;
		}
		return $whitelisted;
	}

	/**
	 * Remove ShopMonitor test gateway from Turnstile “selected payment methods” so checkout tests are not blocked.
	 *
	 * @param mixed $value Option value (array of gateway ids).
	 * @return mixed
	 */
	public static function strip_shopmonitor_gateway_from_turnstile_option( $value ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'woo_captcha' ) ) {
			return $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$gateway_id = ShopMonitor_Woo::GATEWAY_ID;
		return array_values( array_diff( $value, array( $gateway_id ) ) );
	}

	/**
	 * @param mixed $result Previous validation result.
	 * @return mixed
	 */
	public static function pass_generic( $result ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'woo_captcha' ) ) {
			return true;
		}
		return $result;
	}
}
