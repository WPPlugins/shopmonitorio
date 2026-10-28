<?php
/**
 * ShopMonitor test payment gateway (classic checkout).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
	return;
}

/**
 * Dummy gateway for automated ShopMonitor checkout tests - completes orders without real payment.
 */
class ShopMonitor_Payment_Gateway extends WC_Payment_Gateway {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = ShopMonitor_Woo::GATEWAY_ID;
		$this->icon               = '';
		$this->has_fields         = false;
		$this->method_title       = __( 'ShopMonitor Testing', 'shopmonitorio' );
		$this->method_description = __( 'Completes orders for ShopMonitor automated tests only.', 'shopmonitorio' );
		$this->title              = __( 'ShopMonitor Testing', 'shopmonitorio' );
		$this->description        = __( 'Pay with ShopMonitor test gateway', 'shopmonitorio' );
		$this->enabled            = 'yes';
		$this->supports[]         = 'products';
		$this->init_settings();
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Keep enabled for tests.
	 */
	public function init_settings() {
		parent::init_settings();
		$this->enabled = 'yes';
	}

	/**
	 * @return void
	 */
	public function payment_fields() {
		echo '<p>' . esc_html( $this->description ) . '</p>';
	}

	/**
	 * Mark order paid, tag for cleanup, empty cart.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string,string>
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! ShopMonitor_Woo::can_expose_test_gateway() ) {
			return array(
				'result'   => 'failure',
				'redirect' => '',
			);
		}

		$order->set_payment_method( ShopMonitor_Woo::GATEWAY_ID );
		ShopMonitor_Woo::apply_test_order_markers( $order );
		$order->payment_complete();
		$order->update_status( 'completed' );

		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
