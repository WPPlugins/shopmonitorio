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
	const TEST_ID_META        = 'shopmonitor_test_id';
	const USER_META_FLAG      = 'shopmonitor_test_user';
	const OPTION_TEST_PRODUCT = 'shopmonitor_woo_test_product_id';
	const OPTION_TEST_USER    = 'shopmonitor_test_user';

	const TEST_PRODUCT_NAME = 'ShopMonitor Testing Product';
	const CRON_ROTATE_USER  = 'shopmonitor_rotate_test_user_password';
	const CRON_CLEANUP_ORPHANS = 'shopmonitor_cleanup_orphan_test_orders';
	const ORPHAN_MIN_AGE_SECONDS = 1800;

	/**
	 * Early stamp so Mailchimp / webhooks see payment_made_by before they run.
	 *
	 * @var int
	 */
	const STAMP_PRIORITY = 1;

	/**
	 * Transient prefix for deleted test orders (order.deleted webhook suppression).
	 *
	 * @var string
	 */
	const DELETED_ORDER_TRANSIENT_PREFIX = 'shopmonitor_deleted_test_order_';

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

		add_filter( 'woocommerce_webhook_should_deliver', array( __CLASS__, 'filter_webhook_should_deliver' ), 10, 3 );
		add_filter( 'mailchimp_should_push_order', array( __CLASS__, 'filter_mailchimp_should_push_order' ), 10, 1 );
		add_action( 'init', array( __CLASS__, 'mailchimp_killswitch' ), 99 );

		add_filter( 'woocommerce_rest_orders_prepare_object_query', array( __CLASS__, 'filter_rest_orders_query' ), 10, 2 );
		add_filter( 'woocommerce_rest_shop_order_object_query', array( __CLASS__, 'filter_rest_orders_query' ), 10, 2 );

		add_filter( 'query_loop_block_query_vars', array( __CLASS__, 'filter_exclude_test_product_query' ), 10, 1 );
		add_filter( 'qi_addons_for_elementor_filter_query_params', array( __CLASS__, 'filter_exclude_test_product_query' ), 10, 1 );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_admin_product_list' ) );
		add_filter( 'wp_count_posts', array( __CLASS__, 'filter_admin_product_counts' ), 10, 3 );
		add_filter( 'woocommerce_json_search_found_products', array( __CLASS__, 'filter_json_product_search' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_normalize_stored_test_product' ) );

		add_action( 'woocommerce_new_order', array( __CLASS__, 'stamp_order_meta' ), self::STAMP_PRIORITY, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'stamp_order_meta' ), self::STAMP_PRIORITY, 1 );

		foreach ( array( 'new_order', 'cancelled_order', 'failed_order' ) as $email_id ) {
			add_filter( 'woocommerce_email_recipient_' . $email_id, array( __CLASS__, 'filter_admin_email_recipient' ), 10, 2 );
			add_filter( 'woocommerce_email_enabled_' . $email_id, array( __CLASS__, 'filter_admin_email_enabled' ), 10, 2 );
		}

		add_action( self::CRON_ROTATE_USER, array( __CLASS__, 'cron_rotate_password' ) );
		add_action( self::CRON_CLEANUP_ORPHANS, array( __CLASS__, 'cron_cleanup_orphans' ) );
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
		if ( ! wp_next_scheduled( self::CRON_CLEANUP_ORPHANS ) ) {
			wp_schedule_event( time(), 'hourly', self::CRON_CLEANUP_ORPHANS );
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
		$orphan_ts = wp_next_scheduled( self::CRON_CLEANUP_ORPHANS );
		if ( $orphan_ts ) {
			wp_unschedule_event( $orphan_ts, self::CRON_CLEANUP_ORPHANS );
		}
	}

	/**
	 * Delete tagged test orders older than the orphan age.
	 *
	 * @return void
	 */
	public static function cron_cleanup_orphans() {
		self::cleanup_orders( null, false, null, self::ORPHAN_MIN_AGE_SECONDS );
	}

	/**
	 * Whether the test payment gateway may be exposed for this request.
	 *
	 * REST JWT store routes stay open without a browser bot UUID.
	 * A verified run token (X-ShopMonitor-Auth plus matching test id) exposes the
	 * gateway without the master switch or a worker-IP match.
	 * The legacy browser path still requires bot context plus a valid UUID test id.
	 *
	 * @return bool
	 */
	public static function can_expose_test_gateway() {
		if ( ShopMonitor_Test_Context::is_shopmonitor_plugin_rest_request() ) {
			return true;
		}
		if ( ShopMonitor_Test_Context::has_valid_run_token() ) {
			return true;
		}
		if ( ! ShopMonitor_Test_Context::is_bot_request() ) {
			return false;
		}
		return '' !== ShopMonitor_Test_Context::get_test_id();
	}

	/**
	 * @param string[] $methods Gateway class names.
	 * @return string[]
	 */
	public static function add_payment_gateway( $methods ) {
		if ( ! self::can_expose_test_gateway() ) {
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
		if ( ! self::can_expose_test_gateway() ) {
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
	 * Empty Woo admin-mail recipients for tagged test orders.
	 *
	 * @param string     $recipient Recipients.
	 * @param object|null $order    Order.
	 * @return string
	 */
	public static function filter_admin_email_recipient( $recipient, $order = null ) {
		if ( $order && self::is_shopmonitor_order( $order ) ) {
			$hook = current_filter();
			if ( is_string( $hook ) && preg_match( '/woocommerce_email_recipient_(.+)/', $hook, $matches ) ) {
				ShopMonitor_Shop_Email::maybe_record_owner_withheld(
					$order,
					isset( $matches[1] ) ? (string) $matches[1] : '',
					$recipient,
					null
				);
			}
			return '';
		}
		return $recipient;
	}

	/**
	 * Disable Woo admin mails for tagged test orders.
	 *
	 * @param bool        $enabled Whether the email is enabled.
	 * @param object|null $order   Order.
	 * @return bool
	 */
	public static function filter_admin_email_enabled( $enabled, $order = null ) {
		if ( $order && self::is_shopmonitor_order( $order ) ) {
			return false;
		}
		return (bool) $enabled;
	}

	/**
	 * Whether a tagged order belongs in this cleanup pass.
	 *
	 * @param object      $order              Order-like object.
	 * @param string      $test_id            Optional run UUID. Empty skips this filter.
	 * @param int|null    $older_than_seconds Optional min age.
	 * @param int|null    $now                Optional now timestamp.
	 * @return bool
	 */
	public static function should_include_order_in_cleanup( $order, $test_id = '', $older_than_seconds = null, $now = null ) {
		if ( ! self::is_shopmonitor_order( $order ) ) {
			return false;
		}
		$test_id = is_string( $test_id ) ? trim( $test_id ) : '';
		if ( '' !== $test_id ) {
			$on_order = '';
			if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
				$on_order = (string) $order->get_meta( self::TEST_ID_META );
			}
			if ( $on_order !== $test_id ) {
				return false;
			}
		}
		if ( null !== $older_than_seconds && (int) $older_than_seconds > 0 ) {
			$created = self::order_created_timestamp( $order );
			$now_ts  = null !== $now ? (int) $now : time();
			if ( $created <= 0 || ( $now_ts - $created ) < (int) $older_than_seconds ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param object $order Order-like object.
	 * @return int
	 */
	private static function order_created_timestamp( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_date_created' ) ) {
			return 0;
		}
		$created = $order->get_date_created();
		if ( is_int( $created ) || is_float( $created ) ) {
			return (int) $created;
		}
		if ( is_object( $created ) && method_exists( $created, 'getTimestamp' ) ) {
			return (int) $created->getTimestamp();
		}
		return 0;
	}

	/**
	 * Highest deleted id that can safely reuse AUTO_INCREMENT.
	 *
	 * @param int[] $deleted_ids      Deleted order IDs.
	 * @param int   $max_remaining_id Current max remaining order id.
	 * @return int Zero when reset is unsafe.
	 */
	public static function highest_resettable_order_id( array $deleted_ids, $max_remaining_id ) {
		$max_deleted = 0;
		foreach ( $deleted_ids as $id ) {
			$id = (int) $id;
			if ( $id > $max_deleted ) {
				$max_deleted = $id;
			}
		}
		$max_remaining_id = (int) $max_remaining_id;
		if ( $max_deleted > 0 && $max_remaining_id < $max_deleted ) {
			return $max_deleted;
		}
		return 0;
	}

	/**
	 * Transient key for a deleted ShopMonitor test order.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public static function deleted_order_transient_key( $order_id ) {
		return self::DELETED_ORDER_TRANSIENT_PREFIX . (int) $order_id;
	}

	/**
	 * Mark an order ID as a ShopMonitor-driven deletion (for order.deleted webhooks).
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function mark_deleted_test_order( $order_id ) {
		$order_id = (int) $order_id;
		if ( $order_id <= 0 || ! function_exists( 'set_transient' ) ) {
			return;
		}
		$ttl = defined( 'DAY_IN_SECONDS' ) ? ( 3 * DAY_IN_SECONDS ) : ( 3 * 86400 );
		set_transient( self::deleted_order_transient_key( $order_id ), 1, $ttl );
	}

	/**
	 * Whether webhook delivery should be suppressed for a ShopMonitor test order.
	 *
	 * Pure helper: pass `$deleted_transient` explicitly in unit tests to avoid WP transient I/O.
	 *
	 * @param object|null $order             Order-like object, or null when already deleted.
	 * @param string      $topic             Webhook topic (e.g. order.created, order.deleted).
	 * @param int         $arg               Order/subscription ID from the webhook.
	 * @param bool|null   $deleted_transient Optional override for deleted-order transient presence.
	 * @return bool True when delivery must be blocked.
	 */
	public static function should_suppress_webhook_for_order( $order, $topic, $arg = 0, $deleted_transient = null ) {
		$topic = (string) $topic;
		if ( 0 !== strpos( $topic, 'order.' ) && 0 !== strpos( $topic, 'subscription.' ) ) {
			return false;
		}

		if ( $order && self::is_shopmonitor_order( $order ) ) {
			return true;
		}

		if ( ! $order && 'order.deleted' === $topic ) {
			if ( null === $deleted_transient ) {
				$deleted_transient = function_exists( 'get_transient' )
					? (bool) get_transient( self::deleted_order_transient_key( (int) $arg ) )
					: false;
			}
			return (bool) $deleted_transient;
		}

		return false;
	}

	/**
	 * Filter: woocommerce_webhook_should_deliver.
	 *
	 * @param bool   $should_deliver Whether to deliver.
	 * @param object $webhook        WC_Webhook-like object.
	 * @param mixed  $arg            Resource ID (order id for order.* topics).
	 * @return bool
	 */
	public static function filter_webhook_should_deliver( $should_deliver, $webhook, $arg ) {
		$topic = ( is_object( $webhook ) && method_exists( $webhook, 'get_topic' ) )
			? (string) $webhook->get_topic()
			: '';
		$order = null;
		if ( ! empty( $arg ) && function_exists( 'wc_get_order' ) ) {
			$maybe = wc_get_order( $arg );
			if ( $maybe ) {
				$order = $maybe;
			}
		}
		if ( self::should_suppress_webhook_for_order( $order, $topic, (int) $arg ) ) {
			return false;
		}
		return $should_deliver;
	}

	/**
	 * Filter: mailchimp_should_push_order - block Single_Order enqueue for test orders.
	 *
	 * @param mixed $order_id Order ID, or false if already blocked.
	 * @return mixed
	 */
	public static function filter_mailchimp_should_push_order( $order_id ) {
		if ( false === $order_id ) {
			return $order_id;
		}
		if ( function_exists( 'wc_get_order' ) && self::is_shopmonitor_order_id( (int) $order_id ) ) {
			return false;
		}
		return $order_id;
	}

	/**
	 * Strip Mailchimp for WooCommerce push hooks during an active bot request.
	 *
	 * @return void
	 */
	public static function mailchimp_killswitch() {
		if ( ! ShopMonitor_Test_Context::is_bot_request() ) {
			return;
		}

		add_filter( 'mailchimp_allowed_to_use_cookie', '__return_false', PHP_INT_MAX );

		$hooks = array(
			'woocommerce_store_api_checkout_order_processed',
			'woocommerce_store_api_checkout_update_order_from_request',
			'woocommerce_checkout_order_processed',
			'woocommerce_new_order',
			'woocommerce_order_status_changed',
		);
		$static_callbacks = array(
			array( 'Mailchimp_Woocommerce_Newsletter_Blocks_Integration', 'order_processed' ),
			array( 'Mailchimp_Woocommerce_Sms_Blocks_Integration', 'order_processed' ),
			array( 'MailChimp_WooCommerce_Single_Order', 'enqueue' ),
		);

		foreach ( $static_callbacks as $callback ) {
			if ( ! class_exists( $callback[0] ) ) {
				continue;
			}
			foreach ( $hooks as $hook ) {
				if ( ! function_exists( 'has_action' ) || ! function_exists( 'remove_action' ) ) {
					continue;
				}
				$priority = has_action( $hook, $callback );
				if ( false !== $priority ) {
					remove_action( $hook, $callback, (int) $priority );
				}
			}
		}
	}

	/**
	 * Merge REST / WC_Order_Query args so ShopMonitor test orders are excluded.
	 *
	 * Adds a meta_query that drops payment_made_by=shopmonitor, and merges
	 * `$exclude_ids` into both `post__not_in` (legacy) and `exclude` (HPOS).
	 *
	 * @param array<string,mixed> $args        Query args.
	 * @param int[]               $exclude_ids Optional order IDs to exclude (gateway + meta).
	 * @return array<string,mixed>
	 */
	public static function exclude_test_orders_from_rest_query( array $args, array $exclude_ids = array() ) {
		$clause = array(
			'relation' => 'OR',
			array(
				'key'     => 'payment_made_by',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => 'payment_made_by',
				'value'   => self::PAYMENT_META_VALUE,
				'compare' => '!=',
			),
		);

		$existing = ( isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) )
			? $args['meta_query']
			: array();

		if ( empty( $existing ) ) {
			$args['meta_query'] = array(
				'relation' => 'AND',
				$clause,
			);
		} else {
			// Nest existing meta_query so its relation is preserved and our exclusion is ANDed.
			$args['meta_query'] = array(
				'relation' => 'AND',
				$existing,
				$clause,
			);
		}

		$exclude_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $exclude_ids )
				)
			)
		);
		if ( ! empty( $exclude_ids ) ) {
			foreach ( array( 'post__not_in', 'exclude' ) as $key ) {
				$existing_ids = ( isset( $args[ $key ] ) && is_array( $args[ $key ] ) ) ? $args[ $key ] : array();
				$args[ $key ] = array_values(
					array_unique(
						array_merge( array_map( 'intval', $existing_ids ), $exclude_ids )
					)
				);
			}
		}

		return $args;
	}

	/**
	 * Filter: Woo REST order list queries (Shippo et al.).
	 *
	 * @param array<string,mixed> $args    Query args.
	 * @param mixed               $request REST request (unused).
	 * @return array<string,mixed>
	 */
	public static function filter_rest_orders_query( $args, $request = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! is_array( $args ) ) {
			$args = array();
		}
		$ids = function_exists( 'wc_get_orders' ) ? self::get_shopmonitor_order_ids() : array();
		return self::exclude_test_orders_from_rest_query( $args, $ids );
	}

	/**
	 * Hide the test product from block / Elementor product loops.
	 *
	 * @param array<string,mixed> $query_vars Query vars.
	 * @param int|null            $product_id Optional explicit product ID (unit tests).
	 * @return array<string,mixed>
	 */
	public static function exclude_test_product_from_query_vars( array $query_vars, $product_id = null ) {
		if ( null === $product_id ) {
			$product_id = (int) get_option( self::OPTION_TEST_PRODUCT, 0 );
		}
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return $query_vars;
		}

		$existing = isset( $query_vars['post__not_in'] ) ? $query_vars['post__not_in'] : array();
		if ( function_exists( 'wp_parse_id_list' ) ) {
			$existing = wp_parse_id_list( $existing );
		} else {
			$existing = array_map( 'intval', (array) $existing );
		}
		$existing[]                     = $product_id;
		$query_vars['post__not_in']     = array_values( array_unique( $existing ) );
		return $query_vars;
	}

	/**
	 * Filter wrapper for query_loop_block_query_vars / qi_addons query params.
	 *
	 * @param array<string,mixed> $query_vars Query vars.
	 * @return array<string,mixed>
	 */
	public static function filter_exclude_test_product_query( $query_vars ) {
		if ( ! is_array( $query_vars ) ) {
			return $query_vars;
		}
		$product_id = self::get_test_product_id();
		if ( $product_id <= 0 ) {
			return $query_vars;
		}
		return self::exclude_test_product_from_query_vars( $query_vars, $product_id );
	}

	/**
	 * Whether the WordPress products screen should omit the test product.
	 *
	 * A direct ID lookup stays untouched so the stored product can still be loaded.
	 *
	 * @param string $post_type     Query post type.
	 * @param bool   $is_main_query Whether this is the main admin query.
	 * @param bool   $lookup_by_id  True when the query asks for one post by ID.
	 * @return bool
	 */
	public static function admin_product_list_should_exclude( $post_type, $is_main_query, $lookup_by_id ) {
		return 'product' === $post_type && (bool) $is_main_query && ! $lookup_by_id;
	}

	/**
	 * Hide the test product from the wp-admin products list.
	 *
	 * @param WP_Query $query Main query.
	 * @return void
	 */
	public static function filter_admin_product_list( $query ) {
		if ( ! is_admin() || ! is_object( $query ) || ! method_exists( $query, 'is_main_query' ) ) {
			return;
		}
		if ( ! method_exists( $query, 'get' ) || ! method_exists( $query, 'set' ) ) {
			return;
		}
		$post_type = $query->get( 'post_type' );
		$lookup    = (int) $query->get( 'p' ) > 0;
		if ( ! self::admin_product_list_should_exclude( is_string( $post_type ) ? $post_type : '', $query->is_main_query(), $lookup ) ) {
			return;
		}
		$product_id = (int) get_option( self::OPTION_TEST_PRODUCT, 0 );
		if ( $product_id <= 0 ) {
			return;
		}
		$vars = self::exclude_test_product_from_query_vars(
			array( 'post__not_in' => $query->get( 'post__not_in' ) ),
			$product_id
		);
		$query->set( 'post__not_in', $vars['post__not_in'] );
	}

	/**
	 * Drop one product from a wp_count_posts result without mutating the cached object.
	 *
	 * @param object $counts         Counts keyed by post status.
	 * @param string $product_status Status of the product to hide.
	 * @return object
	 */
	public static function adjust_admin_product_counts( $counts, $product_status ) {
		if ( ! is_object( $counts ) || ! is_string( $product_status ) || '' === $product_status || ! isset( $counts->$product_status ) ) {
			return $counts;
		}
		$copy                   = clone $counts;
		$copy->$product_status  = (string) max( 0, (int) $copy->$product_status - 1 );
		return $copy;
	}

	/**
	 * Keep the Products screen counts in line with the hidden test product.
	 *
	 * @param object $counts Counts by status.
	 * @param string $type   Post type.
	 * @param string $perm   Permission filter (unused).
	 * @return object
	 */
	public static function filter_admin_product_counts( $counts, $type, $perm ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( 'product' !== $type || ! is_admin() || ! is_object( $counts ) ) {
			return $counts;
		}
		$product_id = (int) get_option( self::OPTION_TEST_PRODUCT, 0 );
		if ( $product_id <= 0 || ! function_exists( 'get_post_status' ) ) {
			return $counts;
		}
		$status = get_post_status( $product_id );
		if ( ! is_string( $status ) ) {
			return $counts;
		}
		return self::adjust_admin_product_counts( $counts, $status );
	}

	/**
	 * Remove the test product from an admin product search map.
	 *
	 * @param array<int|string,string> $products   Product id => label.
	 * @param int                      $product_id Test product id.
	 * @return array<int|string,string>
	 */
	public static function exclude_test_product_from_search_results( array $products, $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return $products;
		}
		$out = $products;
		unset( $out[ $product_id ] );
		return $out;
	}

	/**
	 * Filter: WooCommerce admin product JSON search.
	 *
	 * @param array<int|string,string> $products Product id => label.
	 * @return array<int|string,string>
	 */
	public static function filter_json_product_search( $products ) {
		if ( ! is_array( $products ) ) {
			return $products;
		}
		return self::exclude_test_product_from_search_results( $products, (int) get_option( self::OPTION_TEST_PRODUCT, 0 ) );
	}

	/**
	 * A managed or sold-out test product must be corrected before the next purchase.
	 *
	 * @param string $manage_stock Stored _manage_stock value (yes/no).
	 * @param string $stock_status Stored _stock_status value.
	 * @return bool
	 */
	public static function test_product_needs_stock_fix( $manage_stock, $stock_status ) {
		return 'no' !== (string) $manage_stock || 'instock' !== (string) $stock_status;
	}

	/**
	 * Keep the test product purchasable without a finite stock count, and hidden from the catalog.
	 *
	 * @param object $product WC_Product-like object.
	 * @return object
	 */
	public static function normalize_test_product( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_manage_stock' ) || ! method_exists( $product, 'set_manage_stock' ) ) {
			return $product;
		}
		$dirty = false;
		if ( $product->get_manage_stock() ) {
			$product->set_manage_stock( false );
			$dirty = true;
		}
		if ( method_exists( $product, 'get_stock_status' ) && method_exists( $product, 'set_stock_status' ) && 'instock' !== $product->get_stock_status() ) {
			$product->set_stock_status( 'instock' );
			$dirty = true;
		}
		if ( method_exists( $product, 'get_catalog_visibility' ) && method_exists( $product, 'set_catalog_visibility' ) && 'hidden' !== $product->get_catalog_visibility() ) {
			$product->set_catalog_visibility( 'hidden' );
			$dirty = true;
		}
		if ( $dirty && method_exists( $product, 'save' ) ) {
			$product->save();
		}
		return $product;
	}

	/**
	 * Correct an existing test product once wp-admin loads.
	 *
	 * @return void
	 */
	public static function maybe_normalize_stored_test_product() {
		if ( ! is_admin() || ! function_exists( 'wc_get_product' ) || ! function_exists( 'get_post_meta' ) ) {
			return;
		}
		$product_id = (int) get_option( self::OPTION_TEST_PRODUCT, 0 );
		if ( $product_id <= 0 ) {
			return;
		}
		$manage         = (string) get_post_meta( $product_id, '_manage_stock', true );
		$status         = (string) get_post_meta( $product_id, '_stock_status', true );
		$visibility_ok  = function_exists( 'has_term' )
			&& has_term( 'exclude-from-catalog', 'product_visibility', $product_id )
			&& has_term( 'exclude-from-search', 'product_visibility', $product_id );
		if ( ! self::test_product_needs_stock_fix( $manage, $status ) && $visibility_ok ) {
			return;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}
		self::normalize_test_product( $product );
	}

	/**
	 * Stamp payment_made_by on bot-created orders when the gateway did not.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function stamp_order_meta( $order_id ) {
		if ( ! ShopMonitor_Test_Context::is_bot_request() ) {
			return;
		}
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order ) {
			return;
		}
		self::apply_test_order_markers( $order );
		$order->save();
	}

	/**
	 * Tag an order as a ShopMonitor test order and attach the run UUID when present.
	 *
	 * @param object $order WC_Order-like object.
	 * @return void
	 */
	public static function apply_test_order_markers( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}
		$order->update_meta_data( 'payment_made_by', self::PAYMENT_META_VALUE );
		if ( class_exists( 'ShopMonitor_Test_Context' ) ) {
			$test_id = ShopMonitor_Test_Context::get_test_id();
			if ( '' !== $test_id ) {
				$order->update_meta_data( self::TEST_ID_META, $test_id );
			}
			$claims = ShopMonitor_Test_Context::get_email_control_claims();
			if ( is_array( $claims ) ) {
				$order->update_meta_data(
					ShopMonitor_Shop_Email::META_EMAIL_CHECK,
					! empty( $claims['emailCheck'] ) ? '1' : '0'
				);
				$order->update_meta_data(
					ShopMonitor_Shop_Email::META_EMAIL_BLOCKING,
					! empty( $claims['emailBlocking'] ) ? '1' : '0'
				);
			}
		}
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
	 * IDs of ShopMonitor orders stamped with a run UUID.
	 *
	 * @param string $test_id Run UUID.
	 * @return int[]
	 */
	public static function get_shopmonitor_order_ids_by_test_id( $test_id ) {
		$test_id = is_string( $test_id ) ? trim( $test_id ) : '';
		if ( '' === $test_id ) {
			return array();
		}
		return self::collect_order_ids(
			array(
				'type'       => 'shop_order',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Passed to wc_get_orders() (Woo CRUD API), bounded/paged in collect_order_ids().
				'meta_key'   => self::TEST_ID_META,
				'meta_value' => $test_id,
			)
		);
	}

	/**
	 * Reset AUTO_INCREMENT when a deleted test order was still the latest id.
	 *
	 * @param int[] $deleted_ids Deleted order IDs.
	 * @return void
	 */
	public static function maybe_reset_order_id_sequence( array $deleted_ids ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		$max_remaining = self::get_max_order_id();
		$reset_to      = self::highest_resettable_order_id( $deleted_ids, $max_remaining );
		if ( $reset_to <= 0 ) {
			return;
		}
		$table = self::order_id_table_name();
		if ( '' === $table ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from prefix/HPOS; id is intval.
		$wpdb->query( 'ALTER TABLE `' . str_replace( '`', '', $table ) . '` AUTO_INCREMENT = ' . (int) $reset_to );
	}

	/**
	 * @return int
	 */
	public static function get_max_order_id() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		if ( self::uses_hpos_orders() ) {
			$table = $wpdb->prefix . 'wc_orders';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from prefix.
			$max = $wpdb->get_var( 'SELECT MAX(id) FROM `' . str_replace( '`', '', $table ) . '`' );
			return (int) $max;
		}
		if ( empty( $wpdb->posts ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Order id sequence; no user input.
		$max = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type IN (%s, %s)",
				'shop_order',
				'shop_order_refund'
			)
		);
		return (int) $max;
	}

	/**
	 * @return string
	 */
	private static function order_id_table_name() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return '';
		}
		if ( self::uses_hpos_orders() ) {
			return $wpdb->prefix . 'wc_orders';
		}
		return isset( $wpdb->posts ) ? (string) $wpdb->posts : '';
	}

	/**
	 * @return bool
	 */
	private static function uses_hpos_orders() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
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
	 * Ensure test product exists (published, hidden from catalog and the products list, no stock count).
	 *
	 * @return \WC_Product|false
	 */
	public static function ensure_test_product() {
		$p = self::get_test_product();
		if ( $p ) {
			return self::normalize_test_product( $p );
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
		$product->set_manage_stock( false );
		$product->set_stock_status( 'instock' );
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
	 * Put reduced stock and any checkout hold back before a test order is hard-deleted.
	 *
	 * WooCommerce restores stock on cancelled, pending, and failed. A hard delete does not.
	 * The increase no-ops unless this order reduced stock. The product save then sets
	 * availability from the restored quantity.
	 *
	 * @param object        $order          WC_Order-like object.
	 * @param callable|null $increase_stock Optional stand-in for wc_maybe_increase_stock_levels.
	 * @param callable|null $release_hold   Optional stand-in for wc_release_stock_for_order.
	 * @return void
	 */
	public static function restore_stock_for_deleted_test_order( $order, $increase_stock = null, $release_hold = null ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}
		$order_id = (int) $order->get_id();
		if ( $order_id <= 0 ) {
			return;
		}
		if ( null === $increase_stock && function_exists( 'wc_maybe_increase_stock_levels' ) ) {
			$increase_stock = 'wc_maybe_increase_stock_levels';
		}
		if ( is_callable( $increase_stock ) ) {
			$increase_stock( $order_id );
		}
		if ( null === $release_hold && function_exists( 'wc_release_stock_for_order' ) ) {
			$release_hold = 'wc_release_stock_for_order';
		}
		if ( is_callable( $release_hold ) ) {
			$release_hold( $order );
		}
	}

	/**
	 * @param int|null    $single_order_id     Optional single order.
	 * @param bool        $delete_customer     Delete managed test customer if no orders left.
	 * @param string|null $test_id             Optional run UUID.
	 * @param int|null    $older_than_seconds  Optional min age for orphan cleanup.
	 * @return array{deletedOrderIds:int[],skippedOrderIds:int[],deletedCustomerIds:int[],errors:string[]}
	 */
	public static function cleanup_orders( $single_order_id = null, $delete_customer = false, $test_id = null, $older_than_seconds = null ) {
		$deleted_order_ids = array();
		$skipped_order_ids = array();
		$deleted_customer_ids = array();
		$errors = array();

		$test_id = is_string( $test_id ) ? trim( $test_id ) : '';

		if ( null !== $single_order_id && (int) $single_order_id > 0 ) {
			$ids = array( (int) $single_order_id );
		} elseif ( function_exists( 'wc_get_orders' ) ) {
			if ( '' !== $test_id ) {
				$ids = self::get_shopmonitor_order_ids_by_test_id( $test_id );
			} else {
				$ids = self::get_shopmonitor_order_ids();
			}
		} else {
			$ids = array();
		}

		foreach ( $ids as $oid ) {
			$order = wc_get_order( $oid );
			if ( ! $order ) {
				$skipped_order_ids[] = (int) $oid;
				continue;
			}
			if ( ! self::should_include_order_in_cleanup( $order, $test_id, $older_than_seconds ) ) {
				$skipped_order_ids[] = (int) $oid;
				continue;
			}
			self::restore_stock_for_deleted_test_order( $order );
			self::mark_deleted_test_order( (int) $oid );
			if ( $order->delete( true ) ) {
				$deleted_order_ids[] = (int) $oid;
			} else {
				$errors[] = sprintf( 'Order %d could not be deleted.', (int) $oid );
			}
		}

		self::maybe_reset_order_id_sequence( $deleted_order_ids );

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

		if ( '' !== $test_id ) {
			ShopMonitor_Shop_Email::delete_by_test_id( $test_id );
		}

		return array(
			'deletedOrderIds'  => $deleted_order_ids,
			'skippedOrderIds'   => $skipped_order_ids,
			'deletedCustomerIds' => $deleted_customer_ids,
			'errors'            => $errors,
		);
	}
}
