<?php
/**
 * WPForms: captcha/spam bypass for ShopMonitor test runs.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WPForms integration.
 */
class ShopMonitor_WPForms_Integration {

	/**
	 * WPForms notification index for the current process (first email allowed during tests).
	 *
	 * @var int
	 */
	private static $email_notification_index = 0;

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! function_exists( 'wpforms' ) ) {
			return;
		}
		add_action( 'wpforms_loaded', array( __CLASS__, 'register' ) );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'wpforms' ) ) {
			return;
		}
		add_filter( 'wpforms_disable_all_captcha', array( __CLASS__, 'maybe_disable_captcha' ) );
		add_filter( 'wpforms_process_before_filter', array( __CLASS__, 'maybe_allow_process' ), 5, 3 );
		add_action( 'wpforms_process_complete', array( __CLASS__, 'on_process_complete' ), 99, 4 );
		add_filter( 'wpforms_load_providers', array( __CLASS__, 'maybe_empty_providers' ), 10, 1 );
		add_filter( 'wpforms_integrations_available', array( __CLASS__, 'maybe_disable_integrations' ), 10, 1 );
		add_filter( 'wpforms_emails_send_email_data', array( __CLASS__, 'maybe_strip_extra_wpforms_emails' ), 10, 2 );
	}

	/**
	 * @param array $fields    Fields.
	 * @param array $entry     Entry.
	 * @param array $form_data Form data.
	 * @param int   $entry_id  Entry id.
	 * @return void
	 */
	public static function on_process_complete( $fields, $entry, $form_data, $entry_id ) {
		unset( $fields, $entry, $entry_id );
		$form_id = '';
		if ( is_array( $form_data ) && isset( $form_data['id'] ) ) {
			$form_id = (string) $form_data['id'];
		}
		ShopMonitor_Form_Submission::record_if_bot_request( 'wpforms', $form_id );
	}

	/**
	 * @param bool $disable Whether captcha is disabled globally.
	 * @return bool
	 */
	public static function maybe_disable_captcha( $disable ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'wpforms' ) ) {
			return true;
		}
		return $disable;
	}

	/**
	 * @param mixed $fields Fields.
	 * @param mixed $entry  Entry.
	 * @param mixed $form   Form data.
	 * @return mixed
	 */
	public static function maybe_allow_process( $fields, $entry, $form ) {
		unset( $entry, $form );
		self::$email_notification_index = 0;
		if ( ShopMonitor_Test_Context::should_bypass_module( 'wpforms' ) ) {
			add_filter( 'wpforms_disable_all_captcha', '__return_true', 99 );
		}
		return $fields;
	}

	/**
	 * Block third-party provider classes during tests (SMTP, CRM feeds, etc.).
	 *
	 * @param mixed $providers Provider map.
	 * @return array
	 */
	public static function maybe_empty_providers( $providers ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'wpforms' ) ) {
			return array();
		}
		return is_array( $providers ) ? $providers : array();
	}

	/**
	 * Disable WPForms marketing/integration modules during tests.
	 *
	 * @param mixed $integrations Available flag or list.
	 * @return bool
	 */
	public static function maybe_disable_integrations( $integrations ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'wpforms' ) ) {
			return false;
		}
		return $integrations;
	}

	/**
	 * Allow only the first notification email; strip subsequent ones (CheckView-style safety).
	 *
	 * @param array $data  Email payload.
	 * @param mixed $email WPForms email object.
	 * @return array
	 */
	public static function maybe_strip_extra_wpforms_emails( $data, $email ) {
		unset( $email );
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'wpforms' ) ) {
			return $data;
		}
		if ( ! is_array( $data ) ) {
			return $data;
		}
		self::$email_notification_index++;
		if ( self::$email_notification_index > 1 ) {
			$data['to']      = '';
			$data['subject'] = '';
			$data['message'] = '';
		}
		return $data;
	}
}
