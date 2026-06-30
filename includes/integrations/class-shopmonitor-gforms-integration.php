<?php
/**
 * Gravity Forms: validation bypass for ShopMonitor test runs.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gravity Forms integration.
 */
class ShopMonitor_GForms_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'gform_loaded', array( __CLASS__, 'register' ), 20 );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'gravityforms' ) ) {
			return;
		}
		add_filter( 'gform_validation', array( __CLASS__, 'maybe_pass_validation' ) );
		add_filter( 'gform_recaptcha_score', array( __CLASS__, 'maybe_ignore_recaptcha_score' ), 10, 4 );
		add_action( 'gform_after_submission', array( __CLASS__, 'on_after_submission' ), 99, 2 );
	}

	/**
	 * @param array $entry Form entry.
	 * @param array $form  Form config.
	 * @return void
	 */
	public static function on_after_submission( $entry, $form ) {
		unset( $entry );
		$form_id = '';
		if ( is_array( $form ) && function_exists( 'rgar' ) ) {
			$form_id = (string) rgar( $form, 'id' );
		}
		ShopMonitor_Form_Submission::record_if_bot_request( 'gravityforms', $form_id );
	}

	/**
	 * @param array $validation_result Validation state.
	 * @return array
	 */
	public static function maybe_pass_validation( $validation_result ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'gravityforms' ) ) {
			return $validation_result;
		}
		if ( is_array( $validation_result ) ) {
			$validation_result['is_valid'] = true;
			if ( isset( $validation_result['form'] ) ) {
				$validation_result['form']['failed_validation'] = false;
			}
		}
		return $validation_result;
	}

	/**
	 * @param float  $score    Score.
	 * @param string $form_id  Form id.
	 * @param string $field_id Field id.
	 * @param array  $form     Form.
	 * @return float
	 */
	public static function maybe_ignore_recaptcha_score( $score, $form_id, $field_id, $form ) {
		unset( $form_id, $field_id, $form );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'gravityforms' ) ) {
			return 1.0;
		}
		return $score;
	}
}
