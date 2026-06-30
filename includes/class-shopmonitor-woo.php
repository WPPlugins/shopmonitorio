<?php
/**
 * WooCommerce helpers: test gateway, test product, test user, order tagging.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce integration for ShopMonitor REST and checkout tests.
 */
class ShopMonitor_Woo {

	const GATEWAY_ID          = 'shopmonitor_test';
	const PAYMENT_META_VALUE  = 'shopmonitor';
	const USER_META_FLAG      = 'shopmonitor_test_user';
	const OPTION_TEST_PRODUCT = 'shopmonitor_woo_test_product_id';
	const OPTION_TEST_USER    = 'shopmonitor_test_user';

	const TEST_PRODUCT_NAME = 'ShopMonitor Testing Product';
	const CRON_ROTATE_USER  = 'shopmonitor_rotate_test_user_password';

	/**
	 * Bootstrap Woo hooks when WooCommerce is active.
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		require_once SHOPMONITOR_PLUGIN_DIR . 'includes/woocommerce/class-shopmonitor-payment-gateway.php';
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'add_payment_gateway' ), 20, 1 );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_blocks_integration' ) );
		
		add_action( self::CRON_ROTATE_USER, array( __CLASS__, 'cron_rotate_password' ) );
	}

	/**
	 * Cron callback to rotate test user password daily.
	 *
	 * @return void
	 */
	public static function cron_rotate_password() {
		$opt = self::get_test_user_option();
		if ( is_array( $opt ) && ! empty( $opt['userId'] ) ) {
			self::create_or_rotate_test_user( true );
		}
	}

	/**
	 * Schedule password rotation cron.
	 *
	 * @return void
	 */
	public static function schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_ROTATE_USER ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_ROTATE_USER );
		}
	}

	/**
	 * Unschedule password rotation cron.
	 *
	 * @return void
	 */
	public static function unschedule_cron() {
		$ts = wp_next_scheduled( self::CRON_ROTATE_USER );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_ROTATE_USER );
		}
	}

	/**
	 * @param string[] $methods Gateway class names.
	 * @return string[]
	 */
	public static function add_payment_gateway( $methods ) {
		if ( ! ShopMonitor_Test_Context::is_bot_request() && ! ShopMonitor_Test_Context::is_shopmonitor_plugin_rest_request() ) {
			return $methods;
		}
		$methods[] = 'ShopMonitor_Payment_Gateway';
		return $methods;
	}

	/**
	 * @return void
	 */
	public static function register_blocks_integration() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( ! ShopMonitor_Test_Context::is_bot_request() ) {
			return;
		}
		require_once SHOPMONITOR_PLUGIN_DIR . 'includes/woocommerce/class-shopmonitor-blocks-payment-gateway.php';
		if ( ! class_exists( 'ShopMonitor_Blocks_Payment_Gateway', false ) ) {
			return;
		}
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				if ( ! $registry || ! method_exists( $registry, 'register' ) ) {
					return;
				}
				$registry->register( new ShopMonitor_Blocks_Payment_Gateway() );
			}
		);
	}

	/**
	 * @return bool
	 */
	public static function is_available() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function is_shopmonitor_order( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_payment_method' ) ) {
			return false;
		}
		if ( self::GATEWAY_ID === $order->get_payment_method() ) {
			return true;
		}
		$by = $order->get_meta( 'payment_made_by' );
		return self::PAYMENT_META_VALUE === $by;
	}

	/**
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public static function is_shopmonitor_order_id( $order_id ) {
		$order = wc_get_order( (int) $order_id );
		return $order ? self::is_shopmonitor_order( $order ) : false;
	}

	/**
	 * Collect order IDs in pages to avoid unbounded Woo queries.
	 *
	 * @param array<string,mixed> $args Base wc_get_orders args.
	 * @return int[]
	 */
	private static function collect_order_ids( array $args ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$ids      = array();
		$page     = 1;
		$per_page = 100;
		$max_loop = 500;

		while ( $page <= $max_loop ) {
			$result = wc_get_orders(
				array_merge(
					$args,
					array(
						'limit'    => $per_page,
						'page'     => $page,
						'paginate' => true,
						'return'   => 'ids',
					)
				)
			);

			$batch     = array();
			$max_pages = 0;
			if ( is_object( $result ) && isset( $result->orders ) && is_array( $result->orders ) ) {
				$batch     = $result->orders;
				$max_pages = isset( $result->max_num_pages ) ? (int) $result->max_num_pages : 0;
			} elseif ( is_array( $result ) ) {
				$batch = $result;
			}

			if ( empty( $batch ) ) {
				break;
			}

			$ids = array_merge( $ids, array_map( 'intval', $batch ) );

			if ( $max_pages > 0 && $page >= $max_pages ) {
				break;
			}
			if ( count( $batch ) < $per_page ) {
				break;
			}

			++$page;
		}

		return $ids;
	}

	/**
	 * IDs of orders created by ShopMonitor (meta flag or dedicated gateway).
	 *
	 * @return int[]
	 */
	public static function get_shopmonitor_order_ids() {
		$by_meta = self::collect_order_ids(
			array(
				'type'       => 'shop_order',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Passed to wc_get_orders() (Woo CRUD API), bounded/paged in collect_order_ids().
				'meta_key'   => 'payment_made_by',
				'meta_value' => self::PAYMENT_META_VALUE,
			)
		);
		$by_gateway = self::collect_order_ids(
			array(
				'type'           => 'shop_order',
				'payment_method' => self::GATEWAY_ID,
			)
		);

		return array_values(
			array_unique(
				array_merge( $by_meta, $by_gateway )
			)
		);
	}

	/**
	 * Find or create the hidden test product.
	 *
	 * @return \WC_Product|false
	 */
	public static function get_test_product() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return false;
		}
		$product_id = (int) get_option( self::OPTION_TEST_PRODUCT, 0 );
		if ( $product_id > 0 ) {
			$p = wc_get_product( $product_id );
			if ( $p && $p->get_id() ) {
				return $p;
			}
		}
		$existing = wc_get_products(
			array(
				'name'   => self::TEST_PRODUCT_NAME,
				'status' => array( 'publish', 'draft', 'trash' ),
				'limit'  => 1,
				'return' => 'objects',
			)
		);
		if ( ! empty( $existing ) ) {
			$p = $existing[0];
			if ( $p->get_status() === 'trash' ) {
				wp_untrash_post( $p->get_id() );
			}
			update_option( self::OPTION_TEST_PRODUCT, $p->get_id(), true );
			return wc_get_product( $p->get_id() );
		}
		return false;
	}

	/**
	 * Ensure test product exists (published by default, hidden catalog).
	 *
	 * @return \WC_Product|false
	 */
	public static function ensure_test_product() {
		$p = self::get_test_product();
		if ( $p ) {
			return $p;
		}
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return false;
		}
		$product = new WC_Product_Simple();
		$product->set_status( 'publish' );
		$product->set_name( self::TEST_PRODUCT_NAME );
		$product->set_short_description( __( 'Automated testing product for ShopMonitor.', 'shopmonitorio' ) );
		$product->set_regular_price( '1.00' );
		$product->set_price( '1.00' );
		$product->set_stock_status( 'instock' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 99 );
		$product->set_catalog_visibility( 'hidden' );
		$id = $product->save();
		if ( $id ) {
			update_option( self::OPTION_TEST_PRODUCT, $id, true );
			return wc_get_product( $id );
		}
		return false;
	}

	/**
	 * @return int
	 */
	public static function get_test_product_id() {
		$p = self::get_test_product();
		return $p ? (int) $p->get_id() : 0;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get_test_user_option() {
		$raw = get_option( self::OPTION_TEST_USER, null );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		return $raw;
	}

	/**
	 * @param array<string,mixed> $data User row.
	 * @return void
	 */
	protected static function save_test_user_option( $data ) {
		update_option( self::OPTION_TEST_USER, $data, false );
	}

	/**
	 * @return void
	 */
	public static function clear_test_user_option() {
		delete_option( self::OPTION_TEST_USER );
	}

	/**
	 * @param string $email Email.
	 * @return bool
	 */
	public static function is_managed_test_user_email( $email ) {
		$email = sanitize_email( (string) $email );
		if ( '' === $email ) {
			return false;
		}
		$opt = self::get_test_user_option();
		return is_array( $opt ) && isset( $opt['email'] ) && strtolower( (string) $opt['email'] ) === strtolower( $email );
	}

	/**
	 * @param bool $rotate_password Whether to rotate password.
	 * @return array{userId:int,email:string,username:string,password:string,rotatedAt:string}|\WP_Error
	 */
	public static function create_or_rotate_test_user( $rotate_password = false ) {
		if ( ! self::is_available() ) {
			return new \WP_Error( 'shopmonitor_woo_inactive', __( 'WooCommerce is not active.', 'shopmonitorio' ), array( 'status' => 503 ) );
		}
		$opt = self::get_test_user_option();

		if ( is_array( $opt ) && ! empty( $opt['userId'] ) ) {
			$user = get_user_by( 'id', (int) $opt['userId'] );
			if ( $user ) {
				if ( $rotate_password || empty( $opt['password'] ) || ! is_string( $opt['password'] ) ) {
					$password = wp_generate_password( 24, true, true );
					wp_set_password( $password, $user->ID );
				} else {
					$password = (string) $opt['password'];
				}
				$rotated = gmdate( 'c' );
				$row     = array(
					'userId'    => (int) $user->ID,
					'email'     => $user->user_email,
					'username'  => $user->user_login,
					'password'  => $password,
					'rotatedAt' => $rotated,
				);
				self::save_test_user_option( $row );
				return array(
					'userId'    => (int) $user->ID,
					'email'     => $row['email'],
					'username'  => $row['username'],
					'password'  => $password,
					'rotatedAt' => $rotated,
				);
			}
			self::clear_test_user_option();
		}

		$slug = 'shopmonitor_test_' . wp_generate_password( 8, false, false );
		$email = $slug . '@shopmonitor.invalid';
		$password = wp_generate_password( 24, true, true );
		$uid = wp_create_user( $slug, $password, $email );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}
		$user = new \WP_User( $uid );
		$user->set_role( 'customer' );
		update_user_meta( $uid, self::USER_META_FLAG, '1' );

		$rotated = gmdate( 'c' );
		$row = array(
			'userId'     => (int) $uid,
			'email'      => $email,
			'username'   => $slug,
			'password'   => $password,
			'rotatedAt'  => $rotated,
		);
		self::save_test_user_option( $row );
		return array(
			'userId'     => (int) $uid,
			'email'      => $email,
			'username'   => $slug,
			'password'   => $password,
			'rotatedAt'  => $rotated,
		);
	}

	/**
	 * @return array{email:string,username:string,password:string,rotatedAt:string}|\WP_Error
	 */
	public static function get_test_user_credentials() {
		$opt = self::get_test_user_option();
		if ( ! is_array( $opt ) || empty( $opt['userId'] ) ) {
			return new \WP_Error( 'shopmonitor_no_test_user', __( 'No ShopMonitor test user.', 'shopmonitorio' ), array( 'status' => 404 ) );
		}
		$user = get_user_by( 'id', (int) $opt['userId'] );
		if ( ! $user ) {
			self::clear_test_user_option();
			return new \WP_Error( 'shopmonitor_no_test_user', __( 'No ShopMonitor test user.', 'shopmonitorio' ), array( 'status' => 404 ) );
		}
		$password = isset( $opt['password'] ) && is_string( $opt['password'] ) ? $opt['password'] : '';
		if ( '' === $password ) {
			$password = wp_generate_password( 24, true, true );
			wp_set_password( $password, $user->ID );
			$opt['password']  = $password;
			$opt['rotatedAt'] = gmdate( 'c' );
			self::save_test_user_option( $opt );
		}
		return array(
			'email'      => $user->user_email,
			'username'   => $user->user_login,
			'password'   => $password,
			'rotatedAt'  => isset( $opt['rotatedAt'] ) ? (string) $opt['rotatedAt'] : gmdate( 'c' ),
		);
	}

	/**
	 * @param string $user_email Email.
	 * @return array{exists:bool,userId:int|null,email:string,roles:string[]}
	 */
	public static function verify_test_user( $user_email ) {
		$email = sanitize_email( (string) $user_email );
		if ( '' === $email ) {
			return array(
				'exists' => false,
				'userId' => null,
				'email'  => '',
				'roles'  => array(),
			);
		}
		if ( ! self::is_managed_test_user_email( $email ) ) {
			return array(
				'exists' => false,
				'userId' => null,
				'email'  => $email,
				'roles'  => array(),
			);
		}
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'exists' => false,
				'userId' => null,
				'email'  => $email,
				'roles'  => array(),
			);
		}
		return array(
			'exists'   => true,
			'userId'   => (int) $user->ID,
			'email'    => $user->user_email,
			'roles'    => array_values( $user->roles ),
		);
	}

	/**
	 * @param string $user_email Email.
	 * @return array{deleted:bool,userId:int|null}|\WP_Error
	 */
	public static function delete_test_user( $user_email ) {
		$email = sanitize_email( (string) $user_email );
		if ( '' === $email ) {
			return new \WP_Error( 'shopmonitor_bad_request', __( 'userEmail is required.', 'shopmonitorio' ), array( 'status' => 400 ) );
		}
		if ( ! self::is_managed_test_user_email( $email ) ) {
			return new \WP_Error( 'shopmonitor_forbidden', __( 'Not a ShopMonitor test user.', 'shopmonitorio' ), array( 'status' => 403 ) );
		}
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			self::clear_test_user_option();
			return array( 'deleted' => false, 'userId' => null );
		}
		$uid = (int) $user->ID;
		if ( '1' !== (string) get_user_meta( $uid, self::USER_META_FLAG, true ) ) {
			return new \WP_Error( 'shopmonitor_forbidden', __( 'Not a ShopMonitor test user.', 'shopmonitorio' ), array( 'status' => 403 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
		self::clear_test_user_option();
		return array( 'deleted' => true, 'userId' => $uid );
	}

	/**
	 * @param int|null    $single_order_id Optional single order.
	 * @param bool        $delete_customer Delete managed test customer if no orders left.
	 * @return array{deletedOrderIds:int[],skippedOrderIds:int[],deletedCustomerIds:int[],errors:string[]}
	 */
	public static function cleanup_orders( $single_order_id = null, $delete_customer = false ) {
		$deleted_order_ids = array();
		$skipped_order_ids = array();
		$deleted_customer_ids = array();
		$errors = array();

		if ( null !== $single_order_id && (int) $single_order_id > 0 ) {
			$ids = array( (int) $single_order_id );
		} elseif ( function_exists( 'wc_get_orders' ) ) {
			$ids = self::get_shopmonitor_order_ids();
		} else {
			$ids = array();
		}

		foreach ( $ids as $oid ) {
			$order = wc_get_order( $oid );
			if ( ! $order ) {
				$skipped_order_ids[] = (int) $oid;
				continue;
			}
			if ( ! self::is_shopmonitor_order( $order ) ) {
				$skipped_order_ids[] = (int) $oid;
				continue;
			}
			if ( $order->delete( true ) ) {
				$deleted_order_ids[] = (int) $oid;
			} else {
				$errors[] = sprintf( 'Order %d could not be deleted.', (int) $oid );
			}
		}

		$opt_for_cust = self::get_test_user_option();
		$cust_email   = ( is_array( $opt_for_cust ) && isset( $opt_for_cust['email'] ) ) ? (string) $opt_for_cust['email'] : '';
		if ( $delete_customer && '' !== $cust_email && self::is_managed_test_user_email( $cust_email ) ) {
			$opt = self::get_test_user_option();
			$email = isset( $opt['email'] ) ? (string) $opt['email'] : '';
			$user = get_user_by( 'email', $email );
			if ( $user && '1' === (string) get_user_meta( $user->ID, self::USER_META_FLAG, true ) ) {
				$remaining = wc_get_orders(
					array(
						'limit'    => 1,
						'type'     => 'shop_order',
						'customer' => $user->ID,
						'return'   => 'ids',
					)
				);
				if ( empty( $remaining ) ) {
					require_once ABSPATH . 'wp-admin/includes/user.php';
					wp_delete_user( $user->ID );
					$deleted_customer_ids[] = (int) $user->ID;
					self::clear_test_user_option();
				}
			}
		}

		return array(
			'deletedOrderIds'  => $deleted_order_ids,
			'skippedOrderIds'   => $skipped_order_ids,
			'deletedCustomerIds' => $deleted_customer_ids,
			'errors'            => $errors,
		);
	}
}
