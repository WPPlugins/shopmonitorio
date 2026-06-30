<?php
/**
 * Contact Form 7: spam/captcha bypass for ShopMonitor test runs.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CF7 integration.
 */
class ShopMonitor_CF7_Integration {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		$has_token = defined( 'SHOPMONITOR_CF7_TOKEN' ) && '' !== SHOPMONITOR_CF7_TOKEN;
		if ( ! ShopMonitor_Test_Context::integration_enabled( 'cf7' ) && ! $has_token ) {
			return;
		}
		add_filter( 'wpcf7_spam', array( __CLASS__, 'bypass_spam' ), 999, 2 );
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'on_mail_sent' ), 99, 1 );
		add_action( 'wpcf7_mail_failed', array( __CLASS__, 'on_mail_failed' ), 99, 1 );
	}

	/**
	 * @param WPCF7_ContactForm|object $contact_form Form instance.
	 * @return void
	 */
	public static function on_mail_sent( $contact_form ) {
		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'id' ) ) {
			return;
		}
		ShopMonitor_Form_Submission::record_if_bot_request( 'cf7', (string) $contact_form->id(), 'success' );
	}

	/**
	 * @param WPCF7_ContactForm|object $contact_form Form instance.
	 * @return void
	 */
	public static function on_mail_failed( $contact_form ) {
		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'id' ) ) {
			return;
		}
		ShopMonitor_Form_Submission::record_if_bot_request( 'cf7', (string) $contact_form->id(), 'failed' );
	}

	/**
	 * Clear spam flag when test context is valid.
	 *
	 * @param bool                          $spam       Spam flag.
	 * @param WPCF7_Submission|object|null $submission Submission.
	 * @return bool
	 */
	public static function bypass_spam( $spam, $submission ) {
		unset( $submission );
		if ( ShopMonitor_Test_Context::is_bot_request() ) {
			return false;
		}
		return $spam;
	}
}
