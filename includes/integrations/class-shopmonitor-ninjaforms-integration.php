<?php
/**
 * Ninja Forms: spam bypass for ShopMonitor test runs.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ninja Forms integration.
 */
class ShopMonitor_NinjaForms_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! class_exists( 'Ninja_Forms' ) ) {
			return;
		}
		add_action( 'ninja_forms_loaded', array( __CLASS__, 'register' ) );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'ninjaforms' ) ) {
			return;
		}
		add_filter( 'ninja_forms_spam_check', array( __CLASS__, 'maybe_not_spam' ), 999, 2 );
		add_action( 'ninja_forms_after_submission', array( __CLASS__, 'on_after_submission' ), 99, 1 );
	}

	/**
	 * @param array $form_data Form data.
	 * @return void
	 */
	public static function on_after_submission( $form_data ) {
		$form_id = '';
		if ( is_array( $form_data ) && isset( $form_data['form_id'] ) ) {
			$form_id = (string) $form_data['form_id'];
		}
		ShopMonitor_Form_Submission::record_if_bot_request( 'ninjaforms', $form_id );
	}

	/**
	 * @param bool $is_spam Is spam.
	 * @param int  $form_id Form id.
	 * @return bool
	 */
	public static function maybe_not_spam( $is_spam, $form_id ) {
		unset( $form_id );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'ninjaforms' ) ) {
			return false;
		}
		return $is_spam;
	}
}
