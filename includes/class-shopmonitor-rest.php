<?php
/**
 * Inbound REST API for ShopMonitor SaaS (JWT).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers REST routes and auth bypass.
 */
class ShopMonitor_Rest {

	/**
	 * REST namespace.
	 */
	const NAMESPACE = 'shopmonitor/v1';

	/**
	 * Bootstrap hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'bypass_wp_rest_auth_for_namespace' ), PHP_INT_MAX, 1 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_add_csp_and_cache_headers' ), 10, 3 );
		ShopMonitor_Nonce::register_cron();
	}

	/**
	 * CSP + no-store for ShopMonitor REST responses (parity with CheckView; avoids strict WAF defaults blocking SaaS).
	 *
	 * @param \WP_REST_Response|\WP_HTTP_Response $result  Response.
	 * @param \WP_REST_Server                     $server  Server.
	 * @param \WP_REST_Request                    $request Request.
	 * @return \WP_REST_Response|\WP_HTTP_Response
	 */
	public static function rest_add_csp_and_cache_headers( $result, $server, $request ) {
		unset( $server );
		if ( ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		$route = $request->get_route();
		if ( ! is_string( $route ) || strpos( $route, '/shopmonitor/v1' ) !== 0 ) {
			return $result;
		}
		if ( ! $result instanceof \WP_REST_Response ) {
			return $result;
		}
		$csp = implode(
			'; ',
			array(
				"default-src 'self'",
				"connect-src 'self' https://api.shopmonitor.io https://app.shopmonitor.io http://127.0.0.1:3011 http://host.docker.internal:3011",
				"img-src 'self' data: https:",
				"script-src 'self'",
				"style-src 'self' 'unsafe-inline'",
			)
		);
		$result->header( 'Content-Security-Policy', $csp );
		$result->header( 'Cache-Control', 'no-store, no-cache, must-revalidate' );
		return $result;
	}

	/**
	 * Whether a dispatched REST route belongs to the ShopMonitor namespace.
	 *
	 * Matches WordPress dispatch: leading slash required, case-insensitive prefix,
	 * non-strings rejected. Do not read REQUEST_URI here.
	 *
	 * @since 1.2.1
	 * @param mixed $route Route as WordPress would dispatch it.
	 * @return bool
	 */
	public static function is_shopmonitor_route( $route ) {
		if ( ! is_string( $route ) || '' === $route ) {
			return false;
		}

		return 0 === stripos( $route, '/shopmonitor/' );
	}

	/**
	 * Whether the current request is a ShopMonitor REST request.
	 *
	 * Uses `$GLOBALS['wp']->query_vars['rest_route']` only - the value
	 * `rest_api_loaded()` hands to `WP_REST_Server::serve_request()`.
	 *
	 * @return bool
	 */
	public static function is_shopmonitor_rest_request() {
		$route = '';
		if ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$route = $GLOBALS['wp']->query_vars['rest_route'];
		}

		return self::is_shopmonitor_route( $route );
	}

	/**
	 * Allow JWT permission_callback on ShopMonitor routes when WordPress has no user.
	 *
	 * Clears a WP_Error only for logged-out ShopMonitor requests. Leaves true/null
	 * unchanged. Never discards an error while a user is signed in.
	 *
	 * @param mixed $result Previous error, true, or null.
	 * @return mixed
	 */
	public static function bypass_wp_rest_auth_for_namespace( $result ) {
		if ( ! self::is_shopmonitor_rest_request() ) {
			return $result;
		}

		// DONOTCACHE* are de-facto standard constants honoured by caching plugins
		// (WP Super Cache, W3TC, etc.); they are intentionally unprefixed.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin constant.
		}
		if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
			define( 'DONOTCACHEOBJECT', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin constant.
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin constant.
		}

		if ( function_exists( 'wp_using_ext_object_cache' ) ) {
			wp_using_ext_object_cache( false );
		}

		nocache_headers();

		if ( ! is_wp_error( $result ) ) {
			return $result;
		}

		if ( is_user_logged_in() ) {
			return $result;
		}

		return null;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/site-info',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_site_info' ),
				'permission_callback' => array( __CLASS__, 'permission_jwt_nonce' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_status' ),
				'permission_callback' => array( __CLASS__, 'permission_jwt_nonce' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/plugin-version',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_plugin_version' ),
				'permission_callback' => array( __CLASS__, 'permission_jwt_nonce' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/worker-ips',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_worker_ips' ),
				'permission_callback' => array( __CLASS__, 'permission_jwt_nonce' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/helper-capabilities',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_helper_capabilities' ),
				'permission_callback' => array( __CLASS__, 'permission_jwt_nonce' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/form-submission',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_form_submission' ),
				'permission_callback' => array( __CLASS__, 'permission_jwt_nonce' ),
				'args'                => array(
					'test_id' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( __CLASS__, 'validate_uuid_param' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/shop-emails',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_shop_emails' ),
				'permission_callback' => array( __CLASS__, 'permission_jwt_nonce' ),
				'args'                => array(
					'test_id' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( __CLASS__, 'validate_uuid_param' ),
					),
				),
			)
		);

		ShopMonitor_Store_Rest::register_routes( self::NAMESPACE );
	}

	/**
	 * Require HTTPS except local environment.
	 *
	 * @return bool
	 */
	protected static function requires_ssl() {
		if ( function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
			return false;
		}
		return ! is_ssl();
	}

	/**
	 * Validate JWT and consume nonce.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function permission_jwt_nonce( $request ) {
		nocache_headers();

		if ( self::requires_ssl() ) {
			return new \WP_Error(
				'shopmonitor_ssl_required',
				__( 'HTTPS is required for this endpoint.', 'shopmonitorio' ),
				array( 'status' => 403 )
			);
		}

		$auth = $request->get_header( 'authorization' );
		if ( ! is_string( $auth ) || '' === $auth ) {
			$auth = $request->get_header( 'Authorization' );
		}

		$nonce = ShopMonitor_JWT::validate_bearer_jwt( is_string( $auth ) ? $auth : '' );
		if ( is_wp_error( $nonce ) ) {
			return $nonce;
		}
		if ( false === $nonce || ! is_string( $nonce ) ) {
			return new \WP_Error(
				'shopmonitor_jwt_denied',
				__( 'Token validation failed.', 'shopmonitorio' ),
				array( 'status' => 403 )
			);
		}

		if ( ! ShopMonitor_JWT::is_valid_uuid( $nonce ) ) {
			return new \WP_Error(
				'shopmonitor_invalid_nonce',
				__( 'Invalid nonce format.', 'shopmonitorio' ),
				array( 'status' => 403 )
			);
		}

		if ( ShopMonitor_Nonce::exists( $nonce ) ) {
			return new \WP_Error(
				'shopmonitor_nonce_replay',
				__( 'Nonce already used.', 'shopmonitorio' ),
				array( 'status' => 403 )
			);
		}

		if ( ! ShopMonitor_Nonce::insert( $nonce ) ) {
			return new \WP_Error(
				'shopmonitor_nonce_store',
				__( 'Could not store nonce.', 'shopmonitorio' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Site info response.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_site_info( $request ) {
		unset( $request );

		global $wp_version;

		$plugins_active = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = get_plugins();
		foreach ( $all as $path => $data ) {
			if ( is_plugin_active( $path ) ) {
				$plugins_active[ $path ] = isset( $data['Version'] ) ? $data['Version'] : '';
			}
		}

		$wc_version = class_exists( 'WooCommerce' ) && defined( 'WC_VERSION' ) ? WC_VERSION : null;

		return new \WP_REST_Response(
			array(
				'wordpress_version' => $wp_version,
				'plugin_version'    => SHOPMONITOR_VERSION,
				'active_plugins'    => $plugins_active,
				'woocommerce_version' => $wc_version,
				'site_url'          => get_bloginfo( 'url' ),
			),
			200
		);
	}

	/**
	 * Status heartbeat.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_status( $request ) {
		unset( $request );
		return new \WP_REST_Response(
			array(
				'status'  => 'ok',
				'version' => SHOPMONITOR_VERSION,
			),
			200
		);
	}

	/**
	 * Plugin version only.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_plugin_version( $request ) {
		unset( $request );
		return new \WP_REST_Response(
			array(
				'version' => SHOPMONITOR_VERSION,
			),
			200
		);
	}

	/**
	 * Available form/Woo helpers and registered REST paths (read-only).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_worker_ips( $request ) {
		$raw = $request->get_json_params();
		$list = array();
		if ( is_array( $raw ) && isset( $raw['ipAddresses'] ) && is_array( $raw['ipAddresses'] ) ) {
			$list = $raw['ipAddresses'];
		}
		ShopMonitor_IP_Whitelist::store_worker_ips( $list );
		return new \WP_REST_Response(
			array(
				'stored' => count( ShopMonitor_IP_Whitelist::get_worker_ips() ),
			),
			200
		);
	}

	public static function rest_helper_capabilities( $request ) {
		unset( $request );
		return new \WP_REST_Response(
			array(
				'version'                 => SHOPMONITOR_VERSION,
				'websiteType'             => 'wordpress',
				'integrations'            => ShopMonitor_Helper_Capabilities::get_integrations(),
				'woo'                     => ShopMonitor_Helper_Capabilities::get_woo(),
				'routes'                  => ShopMonitor_Helper_Capabilities::get_route_paths(),
				'formSubmissionTracking'  => ShopMonitor_Helper_Capabilities::has_form_submission_tracking(),
				'emailTracking'           => ShopMonitor_Helper_Capabilities::has_email_tracking(),
			),
			200
		);
	}

	/**
	 * Shop Email rows for a test run (Email Check observation).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_shop_emails( $request ) {
		$test_id = sanitize_text_field( (string) $request->get_param( 'test_id' ) );
		$rows    = ShopMonitor_Shop_Email::list_by_test_id( $test_id );

		$emails = array();
		foreach ( $rows as $row ) {
			$emails[] = array(
				'kind'      => isset( $row->kind ) ? (string) $row->kind : 'other',
				'recipient' => isset( $row->recipient ) ? (string) $row->recipient : '',
				'subject'   => isset( $row->subject ) ? (string) $row->subject : '',
				'outcome'   => isset( $row->outcome ) ? (string) $row->outcome : '',
				'error'     => isset( $row->error ) ? (string) $row->error : '',
			);
		}

		return new \WP_REST_Response(
			array(
				'test_id' => $test_id,
				'emails'  => $emails,
			),
			200
		);
	}

	/**
	 * REST arg validate: UUID v4.
	 *
	 * @param string            $value   Value.
	 * @param \WP_REST_Request $request Request.
	 * @param string            $param   Param name.
	 * @return bool|\WP_Error
	 */
	public static function validate_uuid_param( $value, $request, $param ) {
		unset( $request, $param );
		if ( ! is_string( $value ) || '' === $value ) {
			return false;
		}
		return ShopMonitor_JWT::is_valid_uuid( $value );
	}

	/**
	 * Form submission outcome for a test id (server-side confirmation).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_form_submission( $request ) {
		$test_id = sanitize_text_field( (string) $request->get_param( 'test_id' ) );
		$row     = ShopMonitor_Form_Submission::find_by_test_id( $test_id );

		if ( null === $row ) {
			return new \WP_REST_Response(
				array( 'found' => false ),
				200
			);
		}

		$email_sent = null;
		if ( property_exists( $row, 'email_sent' ) && null !== $row->email_sent && '' !== $row->email_sent ) {
			$email_sent = (int) $row->email_sent === 1;
		}

		return new \WP_REST_Response(
			array(
				'found'        => true,
				'status'       => isset( $row->status ) ? (string) $row->status : 'success',
				'form_plugin'  => isset( $row->form_plugin ) ? (string) $row->form_plugin : '',
				'form_id'      => isset( $row->form_id ) ? (string) $row->form_id : '',
				'created_at'   => isset( $row->created_at ) ? (string) $row->created_at : '',
				'email_sent'   => $email_sent,
			),
			200
		);
	}
}
