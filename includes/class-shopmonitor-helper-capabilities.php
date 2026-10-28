<?php
/**
 * REST helper-capabilities: form integrations, Woo flags, registered routes.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Capability discovery for ShopMonitor (read-only; used by SaaS / worker).
 */
class ShopMonitor_Helper_Capabilities {

	/**
	 * Integration flags: third-party plugin present AND ShopMonitor module enabled.
	 *
	 * @return array<string,bool>
	 */
	public static function get_integrations() {
		return array(
			'cf7'                => self::integration_on( 'cf7', array( __CLASS__, 'has_cf7' ) ),
			'wpforms'            => self::integration_on( 'wpforms', array( __CLASS__, 'has_wpforms' ) ),
			'gravityforms'       => self::integration_on( 'gravityforms', array( __CLASS__, 'has_gravityforms' ) ),
			'fluentforms'        => self::integration_on( 'fluentforms', array( __CLASS__, 'has_fluentforms' ) ),
			'ninjaforms'         => self::integration_on( 'ninjaforms', array( __CLASS__, 'has_ninjaforms' ) ),
			'formidable'         => self::integration_on( 'formidable', array( __CLASS__, 'has_formidable' ) ),
			'forminator'         => self::integration_on( 'forminator', array( __CLASS__, 'has_forminator' ) ),
			'wsform'             => self::integration_on( 'wsform', array( __CLASS__, 'has_wsform' ) ),
			'elementor'          => self::integration_on( 'elementor', array( __CLASS__, 'has_elementor' ) ),
			'everestforms'       => self::integration_on( 'everestforms', array( __CLASS__, 'has_everest_forms' ) ),
			'cleantalk'          => self::integration_on( 'cleantalk', array( __CLASS__, 'has_cleantalk' ) ),
			'security_whitelist' => self::integration_on( 'security_whitelist', array( __CLASS__, 'has_security_plugin' ) ),
			'woo_captcha'        => self::integration_on( 'woo_captcha', array( __CLASS__, 'has_woo_for_captcha' ) ),
			'hcaptcha'           => self::integration_on( 'hcaptcha', array( __CLASS__, 'has_hcaptcha' ) ),
			'force_login'        => self::integration_on( 'force_login', array( __CLASS__, 'has_force_login' ) ),
		);
	}

	/**
	 * Form-plugin slugs (order used for admin display).
	 *
	 * @return string[]
	 */
	public static function form_integration_slugs() {
		return array( 'cf7', 'wpforms', 'gravityforms', 'fluentforms', 'ninjaforms', 'formidable', 'forminator', 'wsform', 'elementor', 'everestforms' );
	}

	/**
	 * Human-readable labels for form integrations (same keys as REST `integrations`).
	 *
	 * @return array<string,string>
	 */
	public static function get_form_integration_labels() {
		return array(
			'cf7'          => __( 'Contact Form 7', 'shopmonitorio' ),
			'wpforms'      => __( 'WPForms', 'shopmonitorio' ),
			'gravityforms' => __( 'Gravity Forms', 'shopmonitorio' ),
			'fluentforms'  => __( 'Fluent Forms', 'shopmonitorio' ),
			'ninjaforms'   => __( 'Ninja Forms', 'shopmonitorio' ),
			'formidable'   => __( 'Formidable Forms', 'shopmonitorio' ),
			'forminator'   => __( 'Forminator', 'shopmonitorio' ),
			'wsform'       => __( 'WS Form', 'shopmonitorio' ),
			'elementor'    => __( 'Elementor Pro Forms', 'shopmonitorio' ),
			'everestforms' => __( 'Everest Forms', 'shopmonitorio' ),
		);
	}

	/**
	 * Whether the plugin can record Shop Email rows for Email Check.
	 *
	 * @return bool
	 */
	public static function has_email_tracking() {
		return true;
	}

	/**
	 * @return bool
	 */
	public static function has_form_submission_tracking() {
		$integrations = self::get_integrations();
		foreach ( self::form_integration_slugs() as $slug ) {
			if ( ! empty( $integrations[ $slug ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Active form integration display names (plugin present + ShopMonitor module on).
	 *
	 * @return string[]
	 */
	public static function get_active_form_integration_names() {
		$integrations = self::get_integrations();
		$labels       = self::get_form_integration_labels();
		$names        = array();
		foreach ( self::form_integration_slugs() as $slug ) {
			if ( ! empty( $integrations[ $slug ] ) && isset( $labels[ $slug ] ) ) {
				$names[] = $labels[ $slug ];
			}
		}
		return $names;
	}

	/**
	 * @param string   $module Module slug (cf7, wpforms, …).
	 * @param callable $plugin_present Returns whether the target plugin is active.
	 * @return bool
	 */
	protected static function integration_on( $module, $plugin_present ) {
		$present = is_callable( $plugin_present ) ? (bool) call_user_func( $plugin_present ) : false;
		return $present && ShopMonitor_Test_Context::integration_enabled( $module );
	}

	/**
	 * @return bool
	 */
	public static function has_cf7() {
		return defined( 'WPCF7_VERSION' );
	}

	/**
	 * @return bool
	 */
	public static function has_wpforms() {
		return function_exists( 'wpforms' );
	}

	/**
	 * @return bool
	 */
	public static function has_gravityforms() {
		return class_exists( 'GFForms' );
	}

	/**
	 * @return bool
	 */
	public static function has_fluentforms() {
		return defined( 'FLUENTFORM_VERSION' );
	}

	/**
	 * @return bool
	 */
	public static function has_ninjaforms() {
		return class_exists( 'Ninja_Forms' );
	}

	/**
	 * @return bool
	 */
	public static function has_formidable() {
		return class_exists( 'FrmAppHelper' );
	}

	/**
	 * @return bool
	 */
	public static function has_forminator() {
		return class_exists( 'Forminator' );
	}

	/**
	 * @return bool
	 */
	public static function has_wsform() {
		return class_exists( 'WS_Form_Common' ) || defined( 'WS_FORM_VERSION' );
	}

	/**
	 * Elementor Pro Forms.
	 *
	 * @return bool
	 */
	public static function has_elementor() {
		return defined( 'ELEMENTOR_PRO_VERSION' ) || class_exists( '\ElementorPro\Plugin' );
	}

	/**
	 * Everest Forms.
	 *
	 * @return bool
	 */
	public static function has_everest_forms() {
		return defined( 'EVF_VERSION' ) || class_exists( 'EverestForms' );
	}

	/**
	 * @return bool
	 */
	public static function has_cleantalk() {
		return defined( 'APBCT_VERSION' ) || class_exists( 'Cleantalk\Cleantalk' );
	}

	/**
	 * Wordfence, Solid Security, AIOWPS, Defender - at least one active.
	 *
	 * @return bool
	 */
	public static function has_security_plugin() {
		return defined( 'WORDFENCE_VERSION' )
			|| defined( 'ITSEC_CORE_VERSION' )
			|| defined( 'AIOWPSEC_VERSION' )
			|| defined( 'DEFENDER_VERSION' );
	}

	/**
	 * WooCommerce required for woo_captcha integration.
	 *
	 * @return bool
	 */
	public static function has_woo_for_captcha() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * hCaptcha for WordPress plugin (hcap_* hooks).
	 *
	 * @return bool
	 */
	public static function has_hcaptcha() {
		return defined( 'HCAPTCHA_VERSION' );
	}

	/**
	 * WP Force Login (v_forcelogin_* hooks).
	 *
	 * @return bool
	 */
	public static function has_force_login() {
		return function_exists( 'v_forcelogin' );
	}

	/**
	 * WooCommerce store helpers (mutating endpoints come in later phases).
	 *
	 * @return array<string,bool|string>
	 */
	public static function get_woo() {
		$wc = class_exists( 'WooCommerce' );
		if ( ! $wc ) {
			return array(
				'available'             => false,
				'testGateway'           => false,
				'blockGateway'          => false,
				'testProduct'           => false,
				'cartReset'             => false,
				'testUser'              => false,
				'orderCleanup'          => false,
				'guestCheckout'         => false,
				'checkoutLoginRequired' => false,
				'myAccountUrl'          => '',
			);
		}
		$guest_checkout          = ( 'yes' === get_option( 'woocommerce_enable_guest_checkout' ) );
		$blocks                  = class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' );
		$myaccount               = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : '';
		return array(
			'available'             => true,
			'testGateway'           => true,
			'blockGateway'          => $blocks,
			'testProduct'           => true,
			'cartReset'             => true,
			'testUser'              => true,
			'orderCleanup'          => true,
			'guestCheckout'         => $guest_checkout,
			'checkoutLoginRequired' => ! $guest_checkout,
			'myAccountUrl'          => is_string( $myaccount ) ? $myaccount : '',
		);
	}

	/**
	 * Paths relative to /wp-json/ (namespace + route).
	 *
	 * @return string[]
	 */
	public static function get_route_paths() {
		return array(
			'shopmonitor/v1/site-info',
			'shopmonitor/v1/status',
			'shopmonitor/v1/plugin-version',
			'shopmonitor/v1/helper-capabilities',
			'shopmonitor/v1/form-submission',
			'shopmonitor/v1/shop-emails',
			'shopmonitor/v1/store/products',
			'shopmonitor/v1/store/active-gateways',
			'shopmonitor/v1/store/cart-details',
			'shopmonitor/v1/store/order',
			'shopmonitor/v1/store/orders',
			'shopmonitor/v1/store/locations',
			'shopmonitor/v1/store/test-product',
			'shopmonitor/v1/store/test-user/create',
			'shopmonitor/v1/store/test-user/credentials',
			'shopmonitor/v1/store/test-user/verify',
			'shopmonitor/v1/store/test-user',
			'shopmonitor/v1/store/orders/cleanup',
			'shopmonitor/v1/store/test-product/status',
		);
	}
}
