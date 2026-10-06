<?php
/**
 * Gravity Forms: anti-bot validation bypass for ShopMonitor test runs.
 *
 * Clears only captcha/anti-bot failures (not required/format errors). Unhooks
 * GF reCAPTCHA / Turnstile add-ons when present. Sets CleanTalk sentinel during
 * bot submits so CleanTalk cannot delete the entry via gform_entry_is_spam.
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
	 * Default GF field types treated as anti-bot/captcha.
	 *
	 * @var string[]
	 */
	const DEFAULT_ANTI_BOT_FIELD_TYPES = array(
		'captcha',
		'recaptcha',
		'honeypot',
		'turnstile',
		'hcaptcha',
	);

	/**
	 * Default lowercase substrings matched against validation_message.
	 *
	 * @var string[]
	 */
	const DEFAULT_ANTI_BOT_VALIDATION_MARKERS = array(
		'captcha',
		'recaptcha',
		'are you human',
		'looks like spam',
	);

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

		add_filter( 'gform_validation', array( __CLASS__, 'maybe_clear_anti_bot_validation' ), PHP_INT_MAX );
		add_filter( 'gform_pre_validation', array( __CLASS__, 'on_pre_validation' ), 1 );
		add_filter( 'gform_recaptcha_score', array( __CLASS__, 'maybe_ignore_recaptcha_score' ), 10, 4 );
		add_filter( 'gform_abort_submission_with_confirmation', array( __CLASS__, 'maybe_prevent_honeypot_abort' ), PHP_INT_MAX );
		add_filter( 'gform_is_asynchronous_notifications_enabled', array( __CLASS__, 'maybe_force_sync_notifications' ), 999 );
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
	 * Early bot path: CleanTalk sentinel + unhook captcha add-ons.
	 *
	 * @param array $form Form being validated.
	 * @return array
	 */
	public static function on_pre_validation( $form ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'gravityforms' ) ) {
			return $form;
		}

		self::set_cleantalk_sentinel();
		self::unhook_gf_recaptcha_addon();
		self::unhook_gf_turnstile_addon();

		return $form;
	}

	/**
	 * Clear only anti-bot/captcha validation failures; keep required/format errors.
	 *
	 * @param array $validation_result Validation state.
	 * @return array
	 */
	public static function maybe_clear_anti_bot_validation( $validation_result ) {
		if ( ! ShopMonitor_Test_Context::should_bypass_module( 'gravityforms' ) ) {
			return $validation_result;
		}

		self::set_cleantalk_sentinel();

		if ( ! is_array( $validation_result ) ) {
			return $validation_result;
		}

		if ( ! empty( $validation_result['is_valid'] ) ) {
			return $validation_result;
		}

		if ( empty( $validation_result['form']['fields'] ) || ! is_array( $validation_result['form']['fields'] ) ) {
			return $validation_result;
		}

		$remaining_failures = 0;
		$fields             = $validation_result['form']['fields'];

		foreach ( $fields as $key => $field ) {
			if ( ! is_object( $field ) || empty( $field->failed_validation ) ) {
				continue;
			}

			if ( self::is_anti_bot_failure( $field ) ) {
				$field->failed_validation  = false;
				$field->validation_message = '';
				$fields[ $key ]            = $field;
				continue;
			}

			$remaining_failures++;
		}

		$validation_result['form']['fields'] = $fields;

		if ( 0 === $remaining_failures ) {
			$validation_result['is_valid'] = true;
			if ( isset( $validation_result['form'] ) && is_array( $validation_result['form'] ) ) {
				$validation_result['form']['failed_validation'] = false;
			}
		}

		return $validation_result;
	}

	/**
	 * Filterable anti-bot field types (defaults).
	 *
	 * @return string[]
	 */
	public static function get_anti_bot_field_types() {
		/**
		 * GF field types treated as anti-bot/captcha during ShopMonitor tests.
		 *
		 * @since 1.2.0
		 *
		 * @param string[] $types Lowercase GF field-type identifiers.
		 */
		$types = apply_filters( 'shopmonitor_anti_bot_field_types', self::DEFAULT_ANTI_BOT_FIELD_TYPES );
		return array_values( array_filter( array_map( 'strval', (array) $types ) ) );
	}

	/**
	 * Filterable validation-message markers (lowercase substrings).
	 *
	 * @return string[]
	 */
	public static function get_anti_bot_validation_markers() {
		/**
		 * Substrings matched against validation_message for anti-bot failures.
		 *
		 * @since 1.2.0
		 *
		 * @param string[] $markers Lowercase substring patterns.
		 */
		$markers = apply_filters( 'shopmonitor_anti_bot_validation_markers', self::DEFAULT_ANTI_BOT_VALIDATION_MARKERS );
		return array_values( array_filter( array_map( 'strval', (array) $markers ) ) );
	}

	/**
	 * Whether a field's validation failure is anti-bot/captcha related.
	 *
	 * @param object $field GF field with failed_validation set.
	 * @return bool
	 */
	public static function is_anti_bot_failure( $field ) {
		$type = '';
		if ( is_object( $field ) && isset( $field->type ) ) {
			$type = (string) $field->type;
		}

		if ( in_array( $type, self::get_anti_bot_field_types(), true ) ) {
			return true;
		}

		$message = '';
		if ( is_object( $field ) && isset( $field->validation_message ) ) {
			$message = strtolower( (string) $field->validation_message );
		}
		if ( '' === $message ) {
			return false;
		}

		foreach ( self::get_anti_bot_validation_markers() as $marker ) {
			$marker = strtolower( (string) $marker );
			if ( '' !== $marker && false !== strpos( $message, $marker ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Unhook GF reCAPTCHA Add-On v2 callbacks (idempotent per request).
	 *
	 * @return void
	 */
	public static function unhook_gf_recaptcha_addon() {
		static $attempted = false;
		if ( $attempted ) {
			return;
		}
		$attempted = true;

		if ( ! class_exists( 'GF_RECAPTCHA' ) || ! is_callable( array( 'GF_RECAPTCHA', 'get_instance' ) ) ) {
			return;
		}

		$instance = GF_RECAPTCHA::get_instance();
		if ( ! is_object( $instance ) ) {
			return;
		}

		if ( method_exists( $instance, 'validate_submission' ) ) {
			remove_filter( 'gform_validation', array( $instance, 'validate_submission' ), 10 );
		}
		if ( method_exists( $instance, 'check_for_spam_entry' ) ) {
			remove_filter( 'gform_entry_is_spam', array( $instance, 'check_for_spam_entry' ), 10 );
		}
	}

	/**
	 * Unhook GF Cloudflare Turnstile Add-On callbacks when present (defensive).
	 *
	 * Official Turnstile add-on validates via field type `turnstile` (cleared by
	 * anti-bot scoping). This also tries common add-on instance hooks if loaded.
	 *
	 * @return void
	 */
	public static function unhook_gf_turnstile_addon() {
		static $attempted = false;
		if ( $attempted ) {
			return;
		}
		$attempted = true;

		$class_names = array( 'GF_Turnstile', 'GFTurnstile' );
		foreach ( $class_names as $class_name ) {
			if ( ! class_exists( $class_name ) || ! is_callable( array( $class_name, 'get_instance' ) ) ) {
				continue;
			}

			$instance = call_user_func( array( $class_name, 'get_instance' ) );
			if ( ! is_object( $instance ) ) {
				continue;
			}

			foreach ( array( 'validate_submission', 'check_for_spam_entry', 'reset_turnstile_field_position' ) as $method ) {
				if ( ! method_exists( $instance, $method ) ) {
					continue;
				}
				remove_filter( 'gform_validation', array( $instance, $method ), 10 );
				remove_filter( 'gform_entry_is_spam', array( $instance, $method ), 10 );
			}
			break;
		}

		// Early bootstrap path (initial GET with credentials): prevent add-on load.
		if ( class_exists( 'GF_Turnstile_Bootstrap' ) && is_callable( array( 'GF_Turnstile_Bootstrap', 'load' ) ) ) {
			remove_action( 'gform_loaded', array( 'GF_Turnstile_Bootstrap', 'load' ), 5 );
		}
	}

	/**
	 * CleanTalk GF path reads $cleantalk_executed as skip sentinel.
	 *
	 * @return void
	 */
	public static function set_cleantalk_sentinel() {
		$GLOBALS['cleantalk_executed'] = true;
	}

	/**
	 * Honeypot abort backstop (GF 2.7+).
	 *
	 * @param bool $abort Whether to abort with confirmation.
	 * @return bool
	 */
	public static function maybe_prevent_honeypot_abort( $abort ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'gravityforms' ) ) {
			return false;
		}
		return $abort;
	}

	/**
	 * Force sync notifications during bot tests (GF 2.10+ background queue).
	 *
	 * @param bool $enabled Async enabled.
	 * @return bool
	 */
	public static function maybe_force_sync_notifications( $enabled ) {
		if ( ShopMonitor_Test_Context::should_bypass_module( 'gravityforms' ) ) {
			return false;
		}
		return $enabled;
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
