<?php
/**
 * Central test-run context: worker IP + test id (UUID) and optional CF7 token.
 * All spam/captcha bypasses must consult {@see ShopMonitor_Test_Context::is_bot_request()}.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gatekeeper for automated ShopMonitor browser runs.
 */
class ShopMonitor_Test_Context {

	const POST_TEST_ID   = 'shopmonitor_test_id';
	const HEADER_TEST_ID = 'HTTP_X_SHOPMONITOR_TEST_ID';
	const COOKIE_TEST_ID = 'shopmonitor_test_id';
	/**
	 * Playwright extra HTTP header carrying the RS256 email-control JWT.
	 * Email routing and target are read ONLY from verified claims in this token.
	 *
	 * @since 1.2.0
	 */
	const HEADER_AUTH = 'HTTP_X_SHOPMONITOR_AUTH';

	/**
	 * Default: integrations are off except CF7 (backward compatible).
	 *
	 * @var array<string,bool>
	 */
	protected static $default_integration_enabled = array(
		'cf7'                 => true,
		'wpforms'             => false,
		'gravityforms'        => false,
		'fluentforms'         => false,
		'ninjaforms'          => false,
		'formidable'          => false,
		'forminator'          => false,
		'wsform'              => false,
		'elementor'           => false,
		'everestforms'        => false,
		'cleantalk'           => false,
		'security_whitelist'  => false,
		'woo_captcha'         => false,
		'hcaptcha'            => false,
		'force_login'         => false,
	);

	/**
	 * Per-request cache for {@see self::has_valid_run_token()}.
	 *
	 * @var array{key:string,valid:bool}|null
	 */
	private static $run_token_decision = null;

	/**
	 * Whether any bypass logic is allowed (master switch).
	 *
	 * Defaults to false since 1.2.0 - bypass logic only activates when
	 * a valid signed token is present (or an opt-in filter is set).
	 * Pre-1.2.0 sites that relied on the default-true behaviour can
	 * re-enable via: add_filter( 'shopmonitor_test_context_enabled', '__return_true' );
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		/**
		 * Master switch for ShopMonitor test-context bypasses.
		 *
		 * @since 1.0.7
		 * @since 1.2.0 Default changed from true to false.
		 *
		 * @param bool $enabled Default false.
		 */
		return (bool) apply_filters( 'shopmonitor_test_context_enabled', false );
	}

	/**
	 * Per-module integration flag (conservative defaults; enable via filter).
	 *
	 * @param string $module Slug: cf7, wpforms, gravityforms, ….
	 * @return bool
	 */
	public static function integration_enabled( $module ) {
		$module = sanitize_key( (string) $module );
		$def    = isset( self::$default_integration_enabled[ $module ] )
			? self::$default_integration_enabled[ $module ]
			: false;

		/**
		 * Enable a specific ShopMonitor integration module.
		 *
		 * @since 1.0.7
		 *
		 * @param bool   $enabled Default from internal map.
		 * @param string $module  Module slug.
		 */
		return (bool) apply_filters( 'shopmonitor_integration_' . $module . '_enabled', $def, $module );
	}

	/**
	 * Read test id from current request (POST, GET, header, cookie, referer query).
	 *
	 * @return string Empty if absent.
	 */
	public static function get_test_id() {
		$source = '';
		return self::resolve_test_id( $source );
	}

	/**
	 * Resolve UUID v4 test id and set which source matched first.
	 *
	 * @param string $resolved_source Output: post|get|header_x_shopmonitor_test_id|cookie|referer_query or empty.
	 * @return string Empty if absent or invalid.
	 */
	private static function resolve_test_id( &$resolved_source ) {
		$resolved_source = '';
		$pairs           = array();

		// ShopMonitor automated runs authenticate via one-time JWT, worker-IP allowlist or
		// the CF7 token (see is_bot_request()); WP form nonces do not apply. The test id is
		// additionally validated against a strict UUID v4 pattern below.
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		if ( isset( $_POST[ self::POST_TEST_ID ] ) ) {
			$pairs[] = array( 'post', sanitize_text_field( wp_unslash( $_POST[ self::POST_TEST_ID ] ) ) );
		}
		if ( isset( $_GET[ self::POST_TEST_ID ] ) ) {
			$pairs[] = array( 'get', sanitize_text_field( wp_unslash( $_GET[ self::POST_TEST_ID ] ) ) );
		}
		if ( isset( $_SERVER[ self::HEADER_TEST_ID ] ) ) {
			$pairs[] = array( 'header_x_shopmonitor_test_id', sanitize_text_field( wp_unslash( $_SERVER[ self::HEADER_TEST_ID ] ) ) );
		}
		if ( isset( $_COOKIE[ self::COOKIE_TEST_ID ] ) ) {
			$pairs[] = array( 'cookie', sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE_TEST_ID ] ) ) );
		}

		if ( isset( $_SERVER['HTTP_REFERER'] ) ) {
			$ref = sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
			if ( is_string( $ref ) && '' !== $ref ) {
				$q = wp_parse_url( $ref, PHP_URL_QUERY );
				if ( is_string( $q ) && '' !== $q ) {
					parse_str( $q, $pairs_ref );
					if ( ! empty( $pairs_ref[ self::POST_TEST_ID ] ) ) {
						$pairs[] = array( 'referer_query', $pairs_ref[ self::POST_TEST_ID ] );
					}
				}
			}
		}

		foreach ( $pairs as $pair ) {
			list( $src, $raw ) = $pair;
			if ( ! is_string( $raw ) ) {
				continue;
			}
			$id = trim( $raw );
			if ( '' !== $id && ShopMonitor_JWT::is_valid_uuid( $id ) ) {
				$resolved_source = $src;
				return $id;
			}
		}

		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		return '';
	}

	/**
	 * Whether the visitor IP is on the worker whitelist (best-effort).
	 *
	 * @return bool
	 */
	public static function is_worker_ip() {
		return '' !== ShopMonitor_IP_Whitelist::get_visitor_ip_if_worker();
	}

	/**
	 * Whether this request carries a verified run token for the current test id.
	 *
	 * True only when `X-ShopMonitor-Auth` validates and its `testId` claim equals
	 * the test id on this request. Does not consult the master switch or worker IP.
	 * An empty auth header returns false without a signature check.
	 *
	 * @return bool
	 */
	public static function has_valid_run_token() {
		if ( ! isset( $_SERVER[ self::HEADER_AUTH ] ) ) {
			return false;
		}
		$raw = sanitize_text_field( wp_unslash( $_SERVER[ self::HEADER_AUTH ] ) );
		if ( '' === trim( $raw ) ) {
			return false;
		}

		$test_id = self::get_test_id();
		$key     = hash( 'sha256', $raw . '|' . $test_id );
		if ( is_array( self::$run_token_decision ) && self::$run_token_decision['key'] === $key ) {
			return (bool) self::$run_token_decision['valid'];
		}

		$claims = self::get_email_control_claims();
		$valid  = is_array( $claims )
			&& isset( $claims['testId'] )
			&& is_string( $claims['testId'] )
			&& '' !== $claims['testId']
			&& $claims['testId'] === $test_id;

		self::$run_token_decision = array(
			'key'   => $key,
			'valid' => $valid,
		);

		return $valid;
	}

	/**
	 * Posted CF7 secret (legacy).
	 *
	 * @return string
	 */
	public static function get_cf7_token_from_request() {
		// Authenticated via the shared CF7 token itself (hash_equals); WP form nonces do not apply.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['_shopmonitor_token'] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return sanitize_text_field( wp_unslash( $_POST['_shopmonitor_token'] ) );
	}

	/**
	 * Single decision point for bypassing spam/captcha layers.
	 *
	 * True when: master enabled AND (worker IP + valid UUID) OR (valid CF7 token with optional IP rule).
	 *
	 * @return bool
	 */
	public static function is_bot_request() {
		if ( ! self::is_enabled() ) {
			self::maybe_record_bot_request_debug(
				false,
				array(
					'path'            => 'disabled_master',
					'master_enabled'  => false,
					'request_method'  => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '',
					'request_uri'     => self::debug_request_uri(),
				)
			);
			return false;
		}

		$worker_ok         = self::is_worker_ip();
		$test_id_source    = '';
		$test_id           = self::resolve_test_id( $test_id_source );
		$uuid_ok           = '' !== $test_id && ShopMonitor_JWT::is_valid_uuid( $test_id );
		$cf7_configured    = defined( 'SHOPMONITOR_CF7_TOKEN' ) && '' !== SHOPMONITOR_CF7_TOKEN;
		$posted_token      = self::get_cf7_token_from_request();
		$cf7_posted_nonempty = '' !== $posted_token;
		$cf7_hash_match    = $cf7_configured && $cf7_posted_nonempty && hash_equals( SHOPMONITOR_CF7_TOKEN, $posted_token );
		/**
		 * When true, CF7 token bypass also requires a worker IP match.
		 *
		 * @since 1.0.7
		 *
		 * @param bool $require Default false (legacy behaviour).
		 */
		$require_ip = (bool) apply_filters( 'shopmonitor_cf7_token_requires_worker_ip', false );

		if ( $worker_ok && $uuid_ok ) {
			self::maybe_record_bot_request_debug(
				true,
				array(
					'path'                 => 'worker_ip_uuid',
					'master_enabled'     => true,
					'worker_ip_match'    => true,
					'test_id_source'     => $test_id_source,
					'uuid_valid'         => true,
					'cf7_configured'     => $cf7_configured,
					'cf7_token_posted'   => $cf7_posted_nonempty,
					'cf7_token_matches'  => $cf7_hash_match,
					'cf7_requires_ip'    => $require_ip,
					'request_method'     => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '',
					'request_uri'        => self::debug_request_uri(),
				)
			);
			return true;
		}

		if ( $cf7_configured ) {
			if ( '' !== $posted_token && hash_equals( SHOPMONITOR_CF7_TOKEN, $posted_token ) ) {
				$ok = $require_ip ? $worker_ok : true;
				self::maybe_record_bot_request_debug(
					$ok,
					array(
						'path'                => $ok ? 'cf7_token' : 'none',
						'master_enabled'      => true,
						'worker_ip_match'     => $worker_ok,
						'test_id_source'      => $test_id_source,
						'uuid_valid'          => $uuid_ok,
						'cf7_configured'      => true,
						'cf7_token_posted'    => true,
						'cf7_token_matches'   => true,
						'cf7_requires_ip'     => $require_ip,
						'cf7_blocked_by_ip'   => $require_ip && ! $worker_ok,
						'request_method'      => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '',
						'request_uri'         => self::debug_request_uri(),
					)
				);
				return $ok;
			}
		}

		self::maybe_record_bot_request_debug(
			false,
			array(
				'path'                => 'none',
				'master_enabled'      => true,
				'worker_ip_match'     => $worker_ok,
				'test_id_source'      => $test_id_source,
				'uuid_valid'          => $uuid_ok,
				'cf7_configured'      => $cf7_configured,
				'cf7_token_posted'    => $cf7_posted_nonempty,
				'cf7_token_matches'   => $cf7_hash_match,
				'cf7_requires_ip'     => $require_ip,
				'request_method'      => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '',
				'request_uri'         => self::debug_request_uri(),
			)
		);
		return false;
	}

	/**
	 * Sanitized request URI for debug (no query string secrets beyond length cap).
	 *
	 * @return string
	 */
	private static function debug_request_uri() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		$uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		if ( strlen( $uri ) > 200 ) {
			return substr( $uri, 0, 197 ) . '…';
		}
		return $uri;
	}

	/**
	 * @param bool                $decision Final is_bot_request result.
	 * @param array<string,mixed> $payload  Sanitized fields (no secrets).
	 * @return void
	 */
	private static function maybe_record_bot_request_debug( $decision, array $payload ) {
		if ( ! class_exists( 'ShopMonitor_Debug', false ) || ! ShopMonitor_Debug::is_debug_enabled() ) {
			return;
		}
		$payload['decision'] = (bool) $decision;
		ShopMonitor_Debug::record_test_context_event( $payload );
	}

	/**
	 * Whether this HTTP request is a dispatched ShopMonitor REST route.
	 *
	 * Uses the route WordPress actually serves, not a substring of REQUEST_URI.
	 * Browser checkout uses {@see self::is_bot_request()} only. SaaS calls
	 * `/shopmonitor/v1/...` with a one-time JWT and must still see `shopmonitor_test`
	 * in `GET …/store/active-gateways` after permission passes.
	 *
	 * @return bool
	 */
	public static function is_shopmonitor_plugin_rest_request() {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return false;
		}
		if ( ! class_exists( 'ShopMonitor_Rest', false ) ) {
			return false;
		}
		return ShopMonitor_Rest::is_shopmonitor_rest_request();
	}

	/**
	 * Convenience: integration on AND bot request.
	 *
	 * @param string $module Module slug.
	 * @return bool
	 */
	public static function should_bypass_module( $module ) {
		return self::integration_enabled( $module ) && self::is_bot_request();
	}

	/**
	 * Validate the X-ShopMonitor-Auth RS256 token and return email-control claims.
	 *
	 * Returns an array with keys 'emailRouting', 'emailTarget', 'testId' on success,
	 * or null when the header is absent or the token fails validation. All routing/
	 * target information MUST be sourced from this method - never from raw headers.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string,string>|null
	 */
	public static function get_email_control_claims() {
		if ( ! isset( $_SERVER[ self::HEADER_AUTH ] ) ) {
			return null;
		}
		$raw = sanitize_text_field( wp_unslash( $_SERVER[ self::HEADER_AUTH ] ) );
		if ( '' === trim( $raw ) ) {
			return null;
		}
		$result = ShopMonitor_JWT::validate_email_control_token( trim( $raw ) );
		if ( ! is_array( $result ) ) {
			return null;
		}
		return $result;
	}

	public static function load_integrations() {
		$dir = SHOPMONITOR_PLUGIN_DIR . 'includes/integrations/';
		$files = array(
			'class-shopmonitor-perfmatters-integration.php',
			'class-shopmonitor-cf7-integration.php',
			'class-shopmonitor-wpforms-integration.php',
			'class-shopmonitor-gforms-integration.php',
			'class-shopmonitor-fluentforms-integration.php',
			'class-shopmonitor-ninjaforms-integration.php',
			'class-shopmonitor-formidable-integration.php',
			'class-shopmonitor-forminator-integration.php',
			'class-shopmonitor-wsform-integration.php',
			'class-shopmonitor-elementor-integration.php',
			'class-shopmonitor-everest-forms-integration.php',
			'class-shopmonitor-cleantalk-integration.php',
			'class-shopmonitor-security-whitelist-integration.php',
			'class-shopmonitor-woo-captcha-integration.php',
			'class-shopmonitor-hcaptcha-integration.php',
			'class-shopmonitor-force-login-integration.php',
		);

		foreach ( $files as $file ) {
			$path = $dir . $file;
			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}

		if ( class_exists( 'ShopMonitor_Perfmatters_Integration', false ) ) {
			ShopMonitor_Perfmatters_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_CF7_Integration', false ) ) {
			ShopMonitor_CF7_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_WPForms_Integration', false ) ) {
			ShopMonitor_WPForms_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_GForms_Integration', false ) ) {
			ShopMonitor_GForms_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_FluentForms_Integration', false ) ) {
			ShopMonitor_FluentForms_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_NinjaForms_Integration', false ) ) {
			ShopMonitor_NinjaForms_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_Formidable_Integration', false ) ) {
			ShopMonitor_Formidable_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_Forminator_Integration', false ) ) {
			ShopMonitor_Forminator_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_WSForm_Integration', false ) ) {
			ShopMonitor_WSForm_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_Elementor_Integration', false ) ) {
			ShopMonitor_Elementor_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_Everest_Forms_Integration', false ) ) {
			ShopMonitor_Everest_Forms_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_CleanTalk_Integration', false ) ) {
			ShopMonitor_CleanTalk_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_Security_Whitelist_Integration', false ) ) {
			ShopMonitor_Security_Whitelist_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_Woo_Captcha_Integration', false ) ) {
			ShopMonitor_Woo_Captcha_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_HCaptcha_Integration', false ) ) {
			ShopMonitor_HCaptcha_Integration::init();
		}
		if ( class_exists( 'ShopMonitor_Force_Login_Integration', false ) ) {
			ShopMonitor_Force_Login_Integration::init();
		}
	}
}
