<?php
/**
 * Formidable Forms: validation bypass for ShopMonitor test runs.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formidable integration.
 */
class ShopMonitor_Formidable_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! class_exists( 'FrmAppHelper' ) ) {
			return;
		}
		add_action( 'frm_loaded', array( __CLASS__, 'register' ) );
	}

	/**
	 * @return void
	 */
	public static function register() {
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'formidable' ) ) {
			return;
		}
		add_filter( 'frm_validate_entry', array( __CLASS__, 'maybe_pass_entry' ), 999, 2 );
		add_action( 'frm_after_create_entry', array( __CLASS__, 'on_after_create_entry' ), 99, 2 );
	}

	/**
	 * @param int $entry_id Entry id.
	 * @param int $form_id  Form id.
	 * @return void
	 */
	public static function on_after_create_entry( $entry_id, $form_id ) {
		unset( $entry_id );
		ShopMonitor_Form_Submission::record_if_bot_request( 'formidable', (string) $form_id );
	}

	/**
	 * @param array $errors Errors.
	 * @param array $values Values.
	 * @return array
	 */
	public static function maybe_pass_entry( $errors, $values ) {
		unset( $values );
		if ( ShopMonitor_Test_Context::should_bypass_module( 'formidable' ) ) {
			return array();
		}
		return $errors;
	}
}
