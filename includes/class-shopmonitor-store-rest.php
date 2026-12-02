<?php
/**
 * WooCommerce store REST routes (JWT + nonce).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST handlers under shopmonitor/v1/store/*.
 */
class ShopMonitor_Store_Rest {

	/**
	 * @param string $namespace REST namespace without slash.
	 * @return void
	 */
	public static function register_routes( $namespace ) {
		$routes = array(
			array( '/store/products', \WP_REST_Server::READABLE, 'rest_products' ),
			array( '/store/active-gateways', \WP_REST_Server::READABLE, 'rest_active_gateways' ),
			array( '/store/cart-details', \WP_REST_Server::READABLE, 'rest_cart_details' ),
			array( '/store/order', \WP_REST_Server::READABLE, 'rest_order' ),
			array( '/store/orders', \WP_REST_Server::READABLE, 'rest_orders' ),
			array( '/store/locations', \WP_REST_Server::READABLE, 'rest_locations' ),
			array( '/store/test-product', \WP_REST_Server::READABLE, 'rest_test_product' ),
			array( '/store/test-user/create', \WP_REST_Server::CREATABLE, 'rest_test_user_create' ),
			array( '/store/test-user/credentials', \WP_REST_Server::READABLE, 'rest_test_user_credentials' ),
			array( '/store/test-user/verify', \WP_REST_Server::READABLE, 'rest_test_user_verify' ),
			array( '/store/test-user', \WP_REST_Server::DELETABLE, 'rest_test_user_delete' ),
			array( '/store/orders/cleanup', \WP_REST_Server::CREATABLE, 'rest_orders_cleanup' ),
			array( '/store/test-product/status', \WP_REST_Server::CREATABLE, 'rest_test_product_status' ),
		);

		foreach ( $routes as $r ) {
			register_rest_route(
				$namespace,
				$r[0],
				array(
					'methods'             => $r[1],
					'callback'            => array( __CLASS__, $r[2] ),
					'permission_callback' => array( 'ShopMonitor_Rest', 'permission_jwt_nonce' ),
				)
			);
		}
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_products( $request ) {
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$keyword     = sanitize_text_field( (string) $request->get_param( 'keyword' ) );
		$product_type = sanitize_text_field( (string) $request->get_param( 'productType' ) );
		$limit       = min( 100, max( 1, (int) $request->get_param( 'limit' ) ?: 20 ) );
		$offset      = max( 0, (int) $request->get_param( 'offset' ) );

		$args = array(
			'limit'    => $limit,
			'offset'   => $offset,
			'status'   => 'publish',
			'return'   => 'objects',
			'paginate' => true,
		);
		if ( '' !== $keyword ) {
			$args['s'] = $keyword;
		}
		if ( '' !== $product_type ) {
			$args['type'] = $product_type;
		}

		$result   = wc_get_products( $args );
		$parsed   = self::normalize_wc_products_paginate_result( $result );
		$products = $parsed['products'];
		$total    = $parsed['total'];

		$data = array();
		foreach ( $products as $p ) {
			if ( ! is_object( $p ) || ! method_exists( $p, 'get_id' ) ) {
				continue;
			}
			$img_id = $p->get_image_id();
			$img_url = $img_id ? wp_get_attachment_image_url( $img_id, 'woocommerce_thumbnail' ) : null;
			$data[] = array(
				'id'          => (int) $p->get_id(),
				'name'        => $p->get_name(),
				'type'        => $p->get_type(),
				'sku'         => $p->get_sku() ? $p->get_sku() : null,
				'permalink'   => $p->get_permalink(),
				'price'       => $p->get_price() !== '' ? $p->get_price() : null,
				'stockStatus' => $p->get_stock_status(),
				'imageUrl'    => $img_url ? $img_url : null,
			);
		}

		return new \WP_REST_Response(
			array(
				'data'       => $data,
				'pagination' => array(
					'total'  => $total,
					'limit'  => $limit,
					'offset' => $offset,
				),
			),
			200
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_active_gateways( $request ) {
		unset( $request );
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		$data     = array();
		foreach ( $gateways as $id => $gw ) {
			if ( ! is_object( $gw ) ) {
				continue;
			}
			$supports = array();
			if ( is_array( $gw->supports ) ) {
				foreach ( $gw->supports as $f ) {
					if ( method_exists( $gw, 'supports' ) && $gw->supports( $f ) ) {
						$supports[] = $f;
					}
				}
			}
			$data[] = array(
				'id'      => (string) $id,
				'title'   => isset( $gw->title ) ? wp_strip_all_tags( (string) $gw->title ) : '',
				'enabled' => isset( $gw->enabled ) && 'yes' === $gw->enabled,
				'supports' => $supports,
			);
		}
		return new \WP_REST_Response( array( 'data' => $data ), 200 );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_cart_details( $request ) {
		unset( $request );
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		$cart = WC()->cart;
		$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '';
		$cart_url     = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '';
		if ( ! $cart ) {
			return new \WP_REST_Response(
				array(
					'data' => array(
						'itemCount'   => 0,
						'subtotal'    => null,
						'total'       => null,
						'currency'    => null,
						'items'       => array(),
						'checkoutUrl' => $checkout_url,
						'cartUrl'     => $cart_url,
					),
				),
				200
			);
		}
		$items = array();
		foreach ( $cart->get_cart() as $key => $line ) {
			$product = isset( $line['data'] ) ? $line['data'] : null;
			$name    = $product && is_object( $product ) ? $product->get_name() : '';
			$items[] = array(
				'key'       => (string) $key,
				'productId' => isset( $line['product_id'] ) ? (int) $line['product_id'] : 0,
				'name'      => $name,
				'quantity'  => isset( $line['quantity'] ) ? (int) $line['quantity'] : 0,
				'lineTotal' => isset( $line['line_total'] ) ? wc_format_decimal( $line['line_total'], wc_get_price_decimals() ) : null,
			);
		}

		return new \WP_REST_Response(
			array(
				'data' => array(
					'itemCount'   => $cart->get_cart_contents_count(),
					'subtotal'    => $cart->get_subtotal() ? wc_format_decimal( $cart->get_subtotal(), wc_get_price_decimals() ) : null,
					'total'       => $cart->get_total( 'edit' ) ? wc_format_decimal( $cart->get_total( 'edit' ), wc_get_price_decimals() ) : null,
					'currency'    => get_woocommerce_currency(),
					'items'       => $items,
					'checkoutUrl' => $checkout_url,
					'cartUrl'     => $cart_url,
				),
			),
			200
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_order( $request ) {
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$order_id = (int) $request->get_param( 'orderId' );
		if ( $order_id < 1 ) {
			return new \WP_Error( 'shopmonitor_bad_request', __( 'orderId is required.', 'shopmonitorio' ), array( 'status' => 400 ) );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new \WP_Error( 'shopmonitor_not_found', __( 'Order not found.', 'shopmonitorio' ), array( 'status' => 404 ) );
		}
		if ( ! ShopMonitor_Woo::is_shopmonitor_order( $order ) ) {
			return new \WP_Error( 'shopmonitor_forbidden', __( 'Not a ShopMonitor test order.', 'shopmonitorio' ), array( 'status' => 403 ) );
		}

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'productId' => $item->get_product_id() ? (int) $item->get_product_id() : null,
				'name'      => $item->get_name(),
				'quantity'  => (int) $item->get_quantity(),
				'total'     => $item->get_total() !== '' ? wc_format_decimal( $item->get_total(), wc_get_price_decimals() ) : null,
			);
		}

		return new \WP_REST_Response(
			array(
				'data' => array(
					'id'               => (int) $order->get_id(),
					'status'           => $order->get_status(),
					'paymentMethod'    => $order->get_payment_method() ? $order->get_payment_method() : null,
					'currency'         => $order->get_currency(),
					'total'            => $order->get_total() ? wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) : null,
					'customerEmail'    => $order->get_billing_email() ? $order->get_billing_email() : null,
					'createdAt'        => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : null,
					'orderReceivedUrl' => $order->get_checkout_order_received_url(),
					'paymentUrl'       => $order->get_checkout_payment_url(),
					'items'            => $items,
				),
			),
			200
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_orders( $request ) {
		unset( $request );
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return new \WP_REST_Response(
				array(
					'data'       => array(),
					'pagination' => array( 'total' => 0 ),
				),
				200
			);
		}
		$id_list = ShopMonitor_Woo::get_shopmonitor_order_ids();
		$orders = array();
		foreach ( $id_list as $oid ) {
			$order = wc_get_order( (int) $oid );
			if ( ! $order || ! ShopMonitor_Woo::is_shopmonitor_order( $order ) ) {
				continue;
			}
			$orders[] = $order;
		}
		usort(
			$orders,
			static function ( $a, $b ) {
				$ta = $a->get_date_created() ? $a->get_date_created()->getTimestamp() : 0;
				$tb = $b->get_date_created() ? $b->get_date_created()->getTimestamp() : 0;
				return $tb <=> $ta;
			}
		);
		$data = array();
		foreach ( $orders as $order ) {
			$data[] = array(
				'id'            => (int) $order->get_id(),
				'status'        => $order->get_status(),
				'createdAt'     => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : null,
				'updatedAt'     => $order->get_date_modified() ? $order->get_date_modified()->date( 'c' ) : null,
				'total'         => $order->get_total() ? wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) : null,
				'currency'      => $order->get_currency(),
				'paymentMethod' => $order->get_payment_method() ? $order->get_payment_method() : null,
			);
		}

		return new \WP_REST_Response(
			array(
				'data'       => $data,
				'pagination' => array( 'total' => count( $data ) ),
			),
			200
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_locations( $request ) {
		unset( $request );
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$countries = WC()->countries->get_shipping_countries();
		$allowed   = array();
		foreach ( $countries as $code => $label ) {
			$states = WC()->countries->get_states( $code );
			$state_rows = array();
			if ( is_array( $states ) ) {
				foreach ( $states as $sc => $sl ) {
					$state_rows[] = array(
						'code'  => (string) $sc,
						'label' => (string) $sl,
					);
				}
			}
			$allowed[] = array(
				'code'   => (string) $code,
				'label'  => (string) $label,
				'states' => $state_rows,
			);
		}

		$zones = array();
		if ( class_exists( 'WC_Shipping_Zones' ) ) {
			$raw_zones = WC_Shipping_Zones::get_zones();
			foreach ( $raw_zones as $z ) {
				$zone_id = isset( $z['id'] ) ? (int) $z['id'] : 0;
				$zone    = new WC_Shipping_Zone( $zone_id );
				$methods = array();
				foreach ( $zone->get_shipping_methods( true ) as $m ) {
					$methods[] = array(
						'id'      => isset( $m->id ) ? (string) $m->id : '',
						'title'   => isset( $m->title ) ? (string) $m->title : '',
						'enabled' => isset( $m->enabled ) && 'yes' === $m->enabled,
					);
				}
				$zones[] = array(
					'id'      => $zone_id,
					'name'    => isset( $z['zone_name'] ) ? (string) $z['zone_name'] : '',
					'methods' => $methods,
				);
			}
		}

		return new \WP_REST_Response(
			array(
				'data' => array(
					'allowedCountries' => $allowed,
					'shippingZones'    => $zones,
				),
			),
			200
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_test_product( $request ) {
		unset( $request );
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		// Idempotent: creates the hidden product on first GET only; later calls keep the same product purchasable without a stock count.
		$p = ShopMonitor_Woo::ensure_test_product();
		if ( ! $p ) {
			return new \WP_Error( 'shopmonitor_woo_error', __( 'Could not ensure test product.', 'shopmonitorio' ), array( 'status' => 500 ) );
		}
		return new \WP_REST_Response(
			array(
				'data' => array(
					'id'         => (int) $p->get_id(),
					'name'       => $p->get_name(),
					'status'     => $p->get_status(),
					'permalink'  => $p->get_permalink(),
					'price'      => $p->get_price() !== '' ? $p->get_price() : null,
					'inStock'    => $p->is_in_stock(),
					'visibility' => $p->get_catalog_visibility(),
				),
			),
			200
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_test_user_create( $request ) {
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$body = $request->get_json_params();
		$rotate = isset( $body['rotatePassword'] ) ? (bool) $body['rotatePassword'] : false;
		$out = ShopMonitor_Woo::create_or_rotate_test_user( $rotate );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		return new \WP_REST_Response(
			array(
				'data' => array(
					'userId'     => $out['userId'],
					'email'      => $out['email'],
					'username'   => $out['username'],
					'password'   => $out['password'],
					'rotatedAt'  => $out['rotatedAt'],
				),
			),
			200
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_test_user_credentials( $request ) {
		unset( $request );
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$out = ShopMonitor_Woo::get_test_user_credentials();
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		return new \WP_REST_Response( array( 'data' => $out ), 200 );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_test_user_verify( $request ) {
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$email = sanitize_email( (string) $request->get_param( 'userEmail' ) );
		if ( '' === $email ) {
			return new \WP_Error( 'shopmonitor_bad_request', __( 'userEmail is required.', 'shopmonitorio' ), array( 'status' => 400 ) );
		}
		if ( ! ShopMonitor_Woo::is_managed_test_user_email( $email ) ) {
			return new \WP_Error( 'shopmonitor_forbidden', __( 'Not a ShopMonitor test user.', 'shopmonitorio' ), array( 'status' => 403 ) );
		}
		$out = ShopMonitor_Woo::verify_test_user( $email );
		return new \WP_REST_Response( array( 'data' => $out ), 200 );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_test_user_delete( $request ) {
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$email = sanitize_email( (string) $request->get_param( 'userEmail' ) );
		if ( '' === $email ) {
			return new \WP_Error( 'shopmonitor_bad_request', __( 'userEmail is required.', 'shopmonitorio' ), array( 'status' => 400 ) );
		}
		$out = ShopMonitor_Woo::delete_test_user( $email );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		return new \WP_REST_Response( array( 'data' => $out ), 200 );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_orders_cleanup( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = array();
		}
		$order_id = isset( $body['orderId'] ) ? (int) $body['orderId'] : null;
		$delete_customer = ! empty( $body['deleteCustomer'] );
		$test_id = isset( $body['testId'] ) ? sanitize_text_field( (string) $body['testId'] ) : '';
		if ( '' !== $test_id && ! ShopMonitor_JWT::is_valid_uuid( $test_id ) ) {
			return new \WP_Error( 'shopmonitor_bad_request', __( 'testId must be a UUID.', 'shopmonitorio' ), array( 'status' => 400 ) );
		}

		if ( ! ShopMonitor_Woo::is_available() ) {
			if ( '' !== $test_id ) {
				ShopMonitor_Shop_Email::delete_by_test_id( $test_id );
				return new \WP_REST_Response(
					array(
						'data' => array(
							'deletedOrderIds'    => array(),
							'skippedOrderIds'    => array(),
							'deletedCustomerIds' => array(),
							'errors'             => array(),
						),
					),
					200
				);
			}
			return self::woo_error();
		}

		$out = ShopMonitor_Woo::cleanup_orders( $order_id ? $order_id : null, $delete_customer, '' !== $test_id ? $test_id : null );
		return new \WP_REST_Response( array( 'data' => $out ), 200 );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_test_product_status( $request ) {
		if ( ! ShopMonitor_Woo::is_available() ) {
			return self::woo_error();
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || empty( $body['status'] ) ) {
			return new \WP_Error( 'shopmonitor_bad_request', __( 'status is required.', 'shopmonitorio' ), array( 'status' => 400 ) );
		}
		$status = sanitize_text_field( (string) $body['status'] );
		if ( ! in_array( $status, array( 'publish', 'draft' ), true ) ) {
			return new \WP_Error( 'shopmonitor_bad_request', __( 'status must be publish or draft.', 'shopmonitorio' ), array( 'status' => 400 ) );
		}
		$p = ShopMonitor_Woo::get_test_product();
		if ( ! $p ) {
			return new \WP_Error( 'shopmonitor_not_found', __( 'Test product not found.', 'shopmonitorio' ), array( 'status' => 404 ) );
		}
		$p->set_status( $status );
		$p->save();
		return new \WP_REST_Response(
			array(
				'data' => array(
					'id'     => (int) $p->get_id(),
					'status' => $status,
				),
			),
			200
		);
	}

	/**
	 * Normalize `wc_get_products()` with `paginate => true` (array or object with products/total).
	 *
	 * @param mixed $result Return value from wc_get_products().
	 * @return array{products:array<int,mixed>,total:int}
	 */
	protected static function normalize_wc_products_paginate_result( $result ) {
		$empty = array(
			'products' => array(),
			'total'    => 0,
		);
		if ( null === $result || false === $result ) {
			return $empty;
		}
		if ( is_array( $result ) && array_key_exists( 'products', $result ) ) {
			$raw   = $result['products'];
			$total = isset( $result['total'] ) ? (int) $result['total'] : 0;
		} elseif ( is_object( $result ) && isset( $result->products ) ) {
			$raw   = $result->products;
			$total = isset( $result->total ) ? (int) $result->total : 0;
		} elseif ( is_array( $result ) ) {
			$raw   = $result;
			$total = count( $raw );
		} else {
			return $empty;
		}
		if ( $raw instanceof \Traversable && ! is_array( $raw ) ) {
			$raw = iterator_to_array( $raw, false );
		} elseif ( ! is_array( $raw ) ) {
			$raw = array();
		}
		return array(
			'products' => array_values( $raw ),
			'total'    => $total,
		);
	}

	/**
	 * @return \WP_Error
	 */
	protected static function woo_error() {
		return new \WP_Error(
			'shopmonitor_woo_inactive',
			__( 'WooCommerce is not active.', 'shopmonitorio' ),
			array( 'status' => 503 )
		);
	}
}
