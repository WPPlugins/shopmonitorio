<?php
/**
 * Fluent Forms: spam/captcha bypass for ShopMonitor test runs.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fluent Forms integration.
 */
class ShopMonitor_FluentForms_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 25 );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! defined( 'FLUENTFORM' ) ) {
			return;
		}
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'fluentforms' ) ) {
			return;
		}
		add_filter( 'fluentform/is_spam', array( __CLASS__, 'maybe_not_spam' ), 10, 3 );
		add_filter( 'fluentform/recaptcha_verify', array( __CLASS__, 'maybe_skip_recaptcha' ), 10, 3 );
		add_action( 'fluentform/submission_inserted', array( __CLASS__, 'on_submission_inserted' ), 99, 3 );
	}

	/**
	 * @param int   $entry_id  Entry id.
	 * @param mixed $form_data Form data.
	 * @param mixed $form      Form model.
	 * @return void
	 */
	public static function on_submission_inserted( $entry_id, $form_data, $form ) {
		unset( $entry_id, $form_data );
		$form_id = '';
		if ( is_object( $form ) && isset( $form->id ) ) {
			$form_id = (string) $form->id;
		} elseif ( is_array( $form ) && isset( $form['id'] ) ) {
			$form_id = (string) $form['id'];
		}
		ShopMonitor_Form_Submission::record_if_bot_request( 'fluentforms', $form_id );
	}

	/**
	 * @param bool  $is_spam Is spam.
	 * @param int   $form_id Form id.
	 * @param mixed $data    Data.
	 * @return bool
	 */
	public static function maybe_not_spam( $is_spam, $form_id, $data ) {
		unset( $form_id, $data );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'fluentforms' ) ) {
			return false;
		}
		return $is_spam;
	}

	/**
	 * @param bool|mixed $result Result.
	 * @param mixed      $form   Form.
	 * @param mixed      $data   Submission.
	 * @return bool|mixed
	 */
	public static function maybe_skip_recaptcha( $result, $form, $data ) {
		unset( $form, $data );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'fluentforms' ) ) {
			return true;
		}
		return $result;
	}
}
