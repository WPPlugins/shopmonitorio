<?php
/**
 * Ninja Forms: spam / action bypass for ShopMonitor test runs.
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
	 * Action types kept active during bot submissions.
	 *
	 * @var string[]
	 */
	const ALLOWED_ACTIONS = array( 'email', 'successmessage', 'save' );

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
		add_filter( 'ninja_forms_action_recaptcha__verify_response', array( __CLASS__, 'maybe_pass_recaptcha' ), 99 );
		add_filter( 'ninja_forms_submission_actions', array( __CLASS__, 'maybe_deactivate_nonessential_actions' ), 99, 3 );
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

	/**
	 * @param mixed $result reCAPTCHA verify result.
	 * @return mixed
	 */
	public static function maybe_pass_recaptcha( $result ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'ninjaforms' ) ) {
			return true;
		}
		return $result;
	}

	/**
	 * Deactivate non-essential NF actions so submission completes (reCAPTCHA,
	 * webhooks, payment, CRM). Keep email / successmessage / save.
	 *
	 * @param array $form_cache_actions Form actions.
	 * @param array $form_cache         Form cache.
	 * @param array $form_data          Form data.
	 * @return array
	 */
	public static function maybe_deactivate_nonessential_actions( $form_cache_actions, $form_cache, $form_data ) {
		unset( $form_cache, $form_data );

		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'ninjaforms' ) ) {
			return $form_cache_actions;
		}

		if ( ! is_array( $form_cache_actions ) ) {
			return $form_cache_actions;
		}

		$allowed = self::ALLOWED_ACTIONS;
		/**
		 * NF action types kept active during ShopMonitor bot submissions.
		 *
		 * @since 1.2.0
		 *
		 * @param string[] $allowed Action type slugs.
		 */
		$allowed = apply_filters( 'shopmonitor_ninjaforms_allowed_actions', $allowed );

		foreach ( $form_cache_actions as $key => $action ) {
			if ( ! is_array( $action ) ) {
				continue;
			}
			$type = '';
			if ( isset( $action['settings']['type'] ) ) {
				$type = (string) $action['settings']['type'];
			}
			if ( '' === $type || in_array( $type, (array) $allowed, true ) ) {
				continue;
			}
			$form_cache_actions[ $key ]['settings']['active'] = 0;
		}

		return $form_cache_actions;
	}
}
