<?php
/**
 * Everest Forms: captcha/spam bypass for ShopMonitor test runs.
 *
 * Does not delete Everest Forms entries — only records via
 * ShopMonitor_Form_Submission::record_if_bot_request().
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everest Forms integration.
 */
class ShopMonitor_Everest_Forms_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 30 );
	}

	/**
	 * @return bool
	 */
	public static function is_plugin_present() {
		return defined( 'EVF_VERSION' ) || class_exists( 'EverestForms' );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! self::is_plugin_present() ) {
			return;
		}
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'everestforms' ) ) {
			return;
		}

		add_filter( 'everest_forms_recaptcha_disabled', array( __CLASS__, 'maybe_disable_recaptcha' ), 10, 1 );
		add_filter( 'evf_bypass_form_nonce_validation', array( __CLASS__, 'maybe_bypass_nonce' ), 10, 2 );
		add_filter( 'everest_forms_process_honeypot', array( __CLASS__, 'maybe_bypass_honeypot' ), 10, 1 );
		add_filter( 'akismet_get_api_key', array( __CLASS__, 'maybe_null_akismet_key' ), -10, 1 );
		add_filter( 'hcap_activate', array( __CLASS__, 'maybe_deactivate_hcaptcha' ), 10, 1 );
		add_filter( 'cfturnstile_whitelisted', array( __CLASS__, 'maybe_whitelist_turnstile' ), 999, 1 );
		add_action( 'everest_forms_process_complete', array( __CLASS__, 'on_process_complete' ), 99, 4 );
	}

	/**
	 * @param bool $disabled Whether reCAPTCHA is disabled.
	 * @return bool
	 */
	public static function maybe_disable_recaptcha( $disabled ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'everestforms' ) ) {
			return true;
		}
		return $disabled;
	}

	/**
	 * @param bool  $bypass Whether to bypass nonce validation.
	 * @param mixed $form   Form data (unused).
	 * @return bool
	 */
	public static function maybe_bypass_nonce( $bypass, $form = null ) {
		unset( $form );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'everestforms' ) ) {
			return true;
		}
		return $bypass;
	}

	/**
	 * Everest Forms honeypot: returning false means "not spam".
	 *
	 * @param mixed $result Honeypot result.
	 * @return mixed
	 */
	public static function maybe_bypass_honeypot( $result ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'everestforms' ) ) {
			return false;
		}
		return $result;
	}

	/**
	 * @param mixed $key Akismet API key.
	 * @return mixed
	 */
	public static function maybe_null_akismet_key( $key ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'everestforms' ) ) {
			return null;
		}
		return $key;
	}

	/**
	 * @param mixed $active Whether hCaptcha is active.
	 * @return mixed
	 */
	public static function maybe_deactivate_hcaptcha( $active ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'everestforms' ) ) {
			return false;
		}
		return $active;
	}

	/**
	 * @param mixed $whitelisted Previous value.
	 * @return mixed
	 */
	public static function maybe_whitelist_turnstile( $whitelisted ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'everestforms' ) ) {
			return true;
		}
		return $whitelisted;
	}

	/**
	 * @param array $fields    Processed fields.
	 * @param array $entry     Raw entry.
	 * @param array $form_data Form config.
	 * @param int   $entry_id  Entry id.
	 * @return void
	 */
	public static function on_process_complete( $fields, $entry, $form_data, $entry_id ) {
		unset( $fields, $entry, $entry_id );
		$form_id = '';
		if ( is_array( $form_data ) && isset( $form_data['id'] ) ) {
			$form_id = (string) $form_data['id'];
		}
		ShopMonitor_Form_Submission::record_if_bot_request( 'everestforms', $form_id );
	}
}
