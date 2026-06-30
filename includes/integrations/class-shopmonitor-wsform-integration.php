<?php
/**
 * WS Form: spam bypass for ShopMonitor test runs.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WS Form integration.
 */
class ShopMonitor_WSForm_Integration {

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
		if ( ! class_exists( 'WS_Form' ) && ! defined( 'WS_FORM_VERSION' ) ) {
			return;
		}
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'wsform' ) ) {
			return;
		}
		add_filter( 'wsf_submit_spam', array( __CLASS__, 'maybe_not_spam' ), 999, 4 );
		add_action( 'wsf_submit_post_complete', array( __CLASS__, 'on_submit_post_complete' ), 99, 1 );
	}

	/**
	 * @param object $form_data Submit object.
	 * @return void
	 */
	public static function on_submit_post_complete( $form_data ) {
		$form_id = '';
		if ( is_object( $form_data ) && isset( $form_data->form_id ) ) {
			$form_id = (string) $form_data->form_id;
		}
		ShopMonitor_Form_Submission::record_if_bot_request( 'wsform', $form_id );
	}

	/**
	 * @param bool  $spam      Spam flag.
	 * @param int   $form_id   Form id.
	 * @param int   $submit_id Submit id.
	 * @param array $fields    Fields.
	 * @return bool
	 */
	public static function maybe_not_spam( $spam, $form_id, $submit_id, $fields ) {
		unset( $form_id, $submit_id, $fields );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'wsform' ) ) {
			return false;
		}
		return $spam;
	}
}
