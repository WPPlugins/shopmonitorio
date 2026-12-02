<?php
/**
 * Plugin Name:       ShopMonitor.io - Automated Checkout & Form Monitoring
 * Plugin URI:        https://www.shopmonitor.io
 * Description:       Shows your ShopMonitor test status in the WordPress dashboard with links to the web app.
 * Version:           1.3.1
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            ShopMonitor.io
 * Author URI:        https://www.winning-solutions.de
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shopmonitorio
 * Domain Path:       /languages
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SHOPMONITOR_VERSION', '1.3.1' );
define( 'SHOPMONITOR_PLUGIN_FILE', __FILE__ );
define( 'SHOPMONITOR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SHOPMONITOR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Local dev default API URL when neither a constant nor getenv is set.
 * - PHP on host (localhost in siteurl): 127.0.0.1:3011
 * - WordPress in Docker: host.docker.internal:3011 (API via pnpm on host)
 *
 * @return string Empty string when no local default applies (production fallback).
 */
function shopmonitor_local_api_url_default() {
	$siteurl = function_exists( 'get_option' ) ? (string) get_option( 'siteurl', '' ) : '';
	if ( '' === $siteurl && isset( $_SERVER['HTTP_HOST'] ) ) {
		$https_raw = isset( $_SERVER['HTTPS'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTPS'] ) ) : '';
		$https = 'on' === strtolower( $https_raw );
		$scheme = $https ? 'https' : 'http';
		$http_host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
		$siteurl = $scheme . '://' . preg_replace( '/[^a-zA-Z0-9.:_-]/', '', $http_host );
	}
	$host = function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( $siteurl, PHP_URL_HOST ) : '';
	if ( '' === $host ) {
		return '';
	}
	$is_local_host = in_array( strtolower( $host ), array( 'localhost', '127.0.0.1' ), true )
		|| (bool) preg_match( '/\.local$/i', $host );
	if ( ! $is_local_host ) {
		return '';
	}
	return file_exists( '/.dockerenv' )
		? 'http://host.docker.internal:3011'
		: 'http://127.0.0.1:3011';
}

/**
 * Same as shopmonitor_local_api_url_default, for app links (frontend dev server).
 *
 * @return string
 */
function shopmonitor_local_app_url_default() {
	$siteurl = function_exists( 'get_option' ) ? (string) get_option( 'siteurl', '' ) : '';
	if ( '' === $siteurl && isset( $_SERVER['HTTP_HOST'] ) ) {
		$https_raw = isset( $_SERVER['HTTPS'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTPS'] ) ) : '';
		$https = 'on' === strtolower( $https_raw );
		$scheme = $https ? 'https' : 'http';
		$http_host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
		$siteurl = $scheme . '://' . preg_replace( '/[^a-zA-Z0-9.:_-]/', '', $http_host );
	}
	$host = function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( $siteurl, PHP_URL_HOST ) : '';
	if ( '' === $host ) {
		return '';
	}
	$is_local_host = in_array( strtolower( $host ), array( 'localhost', '127.0.0.1' ), true )
		|| (bool) preg_match( '/\.local$/i', $host );
	if ( ! $is_local_host ) {
		return '';
	}
	return file_exists( '/.dockerenv' )
		? 'http://host.docker.internal:3000'
		: 'http://127.0.0.1:3000';
}

// Configuration: wp-config.php, environment variables (e.g. Docker), or defaults (see README).
if ( ! defined( 'SHOPMONITOR_API_URL' ) ) {
	$shopmonitor_api_url = getenv( 'SHOPMONITOR_API_URL' );
	if ( is_string( $shopmonitor_api_url ) && '' !== trim( $shopmonitor_api_url ) ) {
		define( 'SHOPMONITOR_API_URL', untrailingslashit( trim( $shopmonitor_api_url ) ) );
	} else {
		$shopmonitor_local_api = shopmonitor_local_api_url_default();
		define(
			'SHOPMONITOR_API_URL',
			'' !== $shopmonitor_local_api ? $shopmonitor_local_api : 'https://api.shopmonitor.io'
		);
	}
}
if ( ! defined( 'SHOPMONITOR_APP_URL' ) ) {
	$shopmonitor_app_url = getenv( 'SHOPMONITOR_APP_URL' );
	if ( is_string( $shopmonitor_app_url ) && '' !== trim( $shopmonitor_app_url ) ) {
		define( 'SHOPMONITOR_APP_URL', untrailingslashit( trim( $shopmonitor_app_url ) ) );
	} else {
		$shopmonitor_local_app = shopmonitor_local_app_url_default();
		define(
			'SHOPMONITOR_APP_URL',
			'' !== $shopmonitor_local_app ? $shopmonitor_local_app : 'https://app.shopmonitor.io'
		);
	}
}
if ( ! defined( 'SHOPMONITOR_CF7_TOKEN' ) ) {
	$shopmonitor_cf7_token = getenv( 'SHOPMONITOR_CF7_TOKEN' );
	define( 'SHOPMONITOR_CF7_TOKEN', is_string( $shopmonitor_cf7_token ) ? trim( $shopmonitor_cf7_token ) : '' );
}

// Development-only: test-context debug panel (requires WP_ENVIRONMENT_TYPE local|development).
if ( ! defined( 'SHOPMONITOR_DEBUG' ) ) {
	$shopmonitor_dbg = getenv( 'SHOPMONITOR_DEBUG' );
	define(
		'SHOPMONITOR_DEBUG',
		is_string( $shopmonitor_dbg ) && in_array( strtolower( trim( $shopmonitor_dbg ) ), array( '1', 'true', 'yes', 'on' ), true )
	);
}

require_once SHOPMONITOR_PLUGIN_DIR . 'includes/vendor/autoload-firebase-jwt.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-api.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-jwt.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-nonce.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-form-submission.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-shop-email.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-ip-whitelist.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-debug.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-test-context.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-email-interceptor.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-helper-capabilities.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-woo.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-store-rest.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-rest.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-installer.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-admin.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-widget.php';
require_once SHOPMONITOR_PLUGIN_DIR . 'includes/class-shopmonitor-cf7.php';

register_activation_hook( SHOPMONITOR_PLUGIN_FILE, array( 'ShopMonitor_Installer', 'activate' ) );
register_deactivation_hook( SHOPMONITOR_PLUGIN_FILE, array( 'ShopMonitor_Installer', 'deactivate' ) );

// Translations are loaded automatically by WordPress (>= 4.6) for the
// 'shopmonitorio' text domain via just-in-time loading; no manual
// load_plugin_textdomain() call is required.
add_action(
	'plugins_loaded',
	static function () {
		ShopMonitor_Installer::maybe_upgrade();
		ShopMonitor_Form_Submission::init();
		ShopMonitor_Shop_Email::init();
		ShopMonitor_Email_Interceptor::init();
		ShopMonitor_Rest::init();
	},
	5
);

add_action( 'plugins_loaded', array( 'ShopMonitor_Woo', 'init' ), 20 );

add_action( 'plugins_loaded', array( 'ShopMonitor_Test_Context', 'load_integrations' ), 20 );

/**
 * Bootstrap admin UI.
 */
function shopmonitor_bootstrap() {
	if ( is_admin() ) {
		ShopMonitor_Admin::instance();
		ShopMonitor_Widget::instance();
	}
}
add_action( 'init', 'shopmonitor_bootstrap' );
