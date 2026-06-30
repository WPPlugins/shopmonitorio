<?php
/**
 * WooCommerce Blocks integration for ShopMonitor test gateway.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
	return;
}

/**
 * Registers ShopMonitor gateway with the block checkout.
 */
final class ShopMonitor_Blocks_Payment_Gateway extends AbstractPaymentMethodType {

	/**
	 * @var WC_Payment_Gateway|null
	 */
	private $gateway;

	/**
	 * Gateway id (must match {@see ShopMonitor_Woo::GATEWAY_ID}).
	 *
	 * @var string
	 */
	protected $name = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->name = ShopMonitor_Woo::GATEWAY_ID;
	}

	/**
	 * Boot gateway reference.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_' . ShopMonitor_Woo::GATEWAY_ID . '_settings', array() );
		if ( function_exists( 'WC' ) && WC()->payment_gateways ) {
			$gateways = WC()->payment_gateways->payment_gateways();
			$this->gateway = isset( $gateways[ ShopMonitor_Woo::GATEWAY_ID ] )
				? $gateways[ ShopMonitor_Woo::GATEWAY_ID ]
				: null;
		}
	}

	/**
	 * @return bool
	 */
	public function is_active() {
		return true;
	}

	/**
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		$script_path       = '/assets/js/shopmonitor-blocks-checkout.js';
		$script_asset_path = SHOPMONITOR_PLUGIN_DIR . 'assets/js/shopmonitor-blocks-checkout.asset.php';
		$script_asset      = file_exists( $script_asset_path )
			? require $script_asset_path
			: array(
				'dependencies' => array(),
				'version'      => SHOPMONITOR_VERSION,
			);
		$script_url        = SHOPMONITOR_PLUGIN_URL . ltrim( $script_path, '/' );

		wp_register_script(
			'wc-shopmonitor-blocks',
			$script_url,
			$script_asset['dependencies'],
			$script_asset['version'],
			true
		);

		return array( 'wc-shopmonitor-blocks' );
	}

	/**
	 * Data exposed to Blocks script via wcSettings.
	 *
	 * @return array<string,mixed>
	 */
	public function get_payment_method_data() {
		$supports = array();
		if ( $this->gateway && is_array( $this->gateway->supports ) ) {
			foreach ( $this->gateway->supports as $f ) {
				if ( $this->gateway->supports( $f ) ) {
					$supports[] = $f;
				}
			}
		}
		return array(
			'title'       => $this->get_setting( 'title' ),
			'description' => $this->get_setting( 'description' ),
			'supports'    => $supports,
		);
	}
}
