<?php
/**
 * Forminator: captcha/spam bypass for ShopMonitor test runs.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Forminator integration.
 */
class ShopMonitor_Forminator_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 30 );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! class_exists( 'Forminator' ) ) {
			return;
		}
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'forminator' ) ) {
			return;
		}
		add_filter( 'forminator_cform_submit_errors', array( __CLASS__, 'maybe_clear_errors' ), 999, 2 );
		add_action( 'forminator_custom_form_submit_before_set_fields', array( __CLASS__, 'on_before_set_fields' ), 99, 3 );
	}

	/**
	 * @param object $entry        Entry model.
	 * @param int    $module_id    Form id.
	 * @param array  $form_fields  Fields.
	 * @return void
	 */
	public static function on_before_set_fields( $entry, $module_id, $form_fields ) {
		unset( $entry, $form_fields );
		ShopMonitor_Form_Submission::record_if_bot_request( 'forminator', (string) $module_id );
	}

	/**
	 * @param array $errors Field errors.
	 * @param int   $form_id Form id.
	 * @return array
	 */
	public static function maybe_clear_errors( $errors, $form_id ) {
		unset( $form_id );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'forminator' ) ) {
			return array();
		}
		return $errors;
	}
}
