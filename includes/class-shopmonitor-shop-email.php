<?php
/**
 * Shop Email rows for Email Check (observation on the shop).
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Table sm_shop_emails: many rows per test_id (UUID).
 */
class ShopMonitor_Shop_Email {

	const META_EMAIL_CHECK    = 'shopmonitor_email_check';
	const META_EMAIL_BLOCKING = 'shopmonitor_email_blocking';

	/**
	 * WC email object for the mail currently being sent (deferred / async path).
	 *
	 * @var object|null
	 */
	private static $current_wc_email = null;

	/**
	 * Snapshot for wp_mail_succeeded / wp_mail_failed (in-request path).
	 *
	 * @var array<string,mixed>|null
	 */
	private static $pending_mail = null;

	/**
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'sm_shop_emails';
	}

	/**
	 * @return void
	 */
	public static function create_table() {
		global $wpdb;

		$table_name = self::table_name();
		$charset    = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			test_id varchar(36) NOT NULL,
			kind varchar(32) NOT NULL,
			recipient varchar(255) NOT NULL DEFAULT '',
			subject varchar(255) NOT NULL DEFAULT '',
			outcome varchar(16) NOT NULL,
			error text NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY test_id (test_id),
			KEY created_at (created_at)
		) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_email', array( __CLASS__, 'on_woocommerce_email' ), 1, 1 );
		add_filter( 'wp_mail', array( __CLASS__, 'filter_wp_mail_capture' ), 15, 1 );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'on_wp_mail_succeeded' ), 10, 1 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_wp_mail_failed' ), 10, 1 );
	}

	/**
	 * @param object $email WC_Email-like.
	 * @return void
	 */
	public static function on_woocommerce_email( $email ) {
		self::$current_wc_email = is_object( $email ) ? $email : null;
	}

	/**
	 * @return void
	 */
	public static function clear_wc_email_context() {
		self::$current_wc_email = null;
	}

	/**
	 * WC email context for the interceptor (same request as wp_mail).
	 *
	 * @return object|null
	 */
	public static function get_current_wc_email_for_interceptor() {
		return self::$current_wc_email;
	}

	/**
	 * @param array<string,mixed> $args wp_mail args.
	 * @return array<string,mixed>
	 */
	public static function filter_wp_mail_capture( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}

		$order = self::order_from_wc_email( self::$current_wc_email );
		$ctx   = self::resolve_run_context( $order );
		if ( null === $ctx || ! $ctx['email_check'] ) {
			return $args;
		}
		if ( ! self::mail_belongs_to_run( $ctx, $order ) ) {
			return $args;
		}
		if ( ShopMonitor_Email_Interceptor::is_security_email_in_flight() ) {
			return $args;
		}

		$kind = self::classify_mail( $args, self::$current_wc_email );
		if ( self::is_owner_kind( $kind ) ) {
			return $args;
		}

		self::$pending_mail = array(
			'test_id'   => $ctx['test_id'],
			'kind'      => $kind,
			'recipient' => self::normalize_recipient( isset( $args['to'] ) ? $args['to'] : '' ),
			'subject'   => isset( $args['subject'] ) ? (string) $args['subject'] : '',
		);

		return $args;
	}

	/**
	 * @param mixed $mail_data Unused.
	 * @return void
	 */
	public static function on_wp_mail_succeeded( $mail_data ) {
		unset( $mail_data );
		if ( null === self::$pending_mail ) {
			return;
		}
		$row = self::$pending_mail;
		self::$pending_mail = null;
		self::insert_row(
			$row['test_id'],
			$row['kind'],
			$row['recipient'],
			$row['subject'],
			'sent',
			''
		);
		self::clear_wc_email_context();
	}

	/**
	 * @param \WP_Error $error Error from PHPMailer.
	 * @return void
	 */
	public static function on_wp_mail_failed( $error ) {
		if ( null === self::$pending_mail ) {
			return;
		}
		$row = self::$pending_mail;
		self::$pending_mail = null;

		$message = '';
		if ( is_wp_error( $error ) ) {
			$message = $error->get_error_message();
		}

		self::insert_row(
			$row['test_id'],
			$row['kind'],
			$row['recipient'],
			$row['subject'],
			'failed',
			$message
		);
		self::clear_wc_email_context();
	}

	/**
	 * Record a withheld owner mail when Woo suppresses admin notifications.
	 *
	 * @param object      $order     WC_Order.
	 * @param string      $email_id  Woo email id (new_order, …).
	 * @param string      $recipient Intended recipient before suppression.
	 * @param string|null $subject   Optional subject.
	 * @return void
	 */
	public static function maybe_record_owner_withheld( $order, $email_id, $recipient, $subject = null ) {
		$ctx = self::resolve_run_context( $order );
		if ( null === $ctx || ! $ctx['email_check'] ) {
			return;
		}
		if ( ! self::mail_belongs_to_run( $ctx, $order ) ) {
			return;
		}

		$kind = self::kind_from_wc_email_id( $email_id );
		if ( ! self::is_owner_kind( $kind ) ) {
			return;
		}

		if ( null === $subject && is_object( self::$current_wc_email ) && isset( self::$current_wc_email->subject ) ) {
			$subject = (string) self::$current_wc_email->subject;
		}
		if ( null === $subject ) {
			$subject = '';
		}

		self::insert_row(
			$ctx['test_id'],
			$kind,
			self::normalize_recipient( $recipient ),
			(string) $subject,
			'withheld',
			''
		);
	}

	/**
	 * Record withheld when Email Blocking stops a non-owner shop mail.
	 *
	 * @param array<string,mixed> $atts wp_mail attributes.
	 * @return void
	 */
	public static function maybe_record_blocked_withheld( array $atts ) {
		$order = self::order_from_wc_email( self::$current_wc_email );
		$ctx   = self::resolve_run_context( $order );
		if ( null === $ctx || ! $ctx['email_check'] || ! $ctx['email_blocking'] ) {
			return;
		}
		if ( ! self::mail_belongs_to_run( $ctx, $order ) ) {
			return;
		}

		$kind = self::classify_mail( $atts, self::$current_wc_email );
		if ( self::is_owner_kind( $kind ) ) {
			return;
		}

		self::insert_row(
			$ctx['test_id'],
			$kind,
			self::normalize_recipient( isset( $atts['to'] ) ? $atts['to'] : '' ),
			isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
			'withheld',
			''
		);
	}

	/**
	 * @param string $test_id UUID.
	 * @return object[]
	 */
	public static function list_by_test_id( $test_id ) {
		global $wpdb;

		if ( ! ShopMonitor_JWT::is_valid_uuid( $test_id ) ) {
			return array();
		}

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table read; table from prefix.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT kind, recipient, subject, outcome, error FROM `{$table}` WHERE test_id = %s ORDER BY id ASC",
				$test_id
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param string $test_id UUID.
	 * @return int Rows deleted.
	 */
	public static function delete_by_test_id( $test_id ) {
		global $wpdb;

		if ( ! ShopMonitor_JWT::is_valid_uuid( $test_id ) ) {
			return 0;
		}

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table delete; table from prefix.
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$table}` WHERE test_id = %s",
				$test_id
			)
		);
	}

	/**
	 * @param string $test_id   UUID.
	 * @param string $kind      Row kind.
	 * @param string $recipient Recipient.
	 * @param string $subject   Subject.
	 * @param string $outcome   sent|failed|withheld.
	 * @param string $error     Error text when failed.
	 * @return bool
	 */
	public static function insert_row( $test_id, $kind, $recipient, $subject, $outcome, $error ) {
		global $wpdb;

		if ( ! ShopMonitor_JWT::is_valid_uuid( $test_id ) ) {
			return false;
		}

		$allowed_kinds = array(
			'customer_confirmation',
			'owner_new_order',
			'owner_cancelled',
			'owner_failed',
			'form_notification',
			'other',
		);
		$kind = sanitize_key( (string) $kind );
		if ( ! in_array( $kind, $allowed_kinds, true ) ) {
			$kind = 'other';
		}

		$allowed_outcomes = array( 'sent', 'failed', 'withheld' );
		$outcome          = sanitize_key( (string) $outcome );
		if ( ! in_array( $outcome, $allowed_outcomes, true ) ) {
			return false;
		}

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
		$inserted = $wpdb->insert(
			$table,
			array(
				'test_id'   => $test_id,
				'kind'      => $kind,
				'recipient' => sanitize_text_field( (string) $recipient ),
				'subject'   => sanitize_text_field( (string) $subject ),
				'outcome'   => $outcome,
				'error'     => 'failed' === $outcome ? sanitize_text_field( (string) $error ) : '',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return false !== $inserted;
	}

	/**
	 * @param object|null $order WC_Order.
	 * @return array{test_id:string,email_check:bool,email_blocking:bool}|null
	 */
	public static function resolve_run_context( $order = null ) {
		$claims = ShopMonitor_Test_Context::get_email_control_claims();
		if ( is_array( $claims ) && '' !== $claims['testId'] && ShopMonitor_JWT::is_valid_uuid( $claims['testId'] ) ) {
			return array(
				'test_id'         => $claims['testId'],
				'email_check'     => ! empty( $claims['emailCheck'] ),
				'email_blocking'  => ! empty( $claims['emailBlocking'] ),
			);
		}

		if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
			$test_id = (string) $order->get_meta( ShopMonitor_Woo::TEST_ID_META );
			if ( '' !== $test_id && ShopMonitor_JWT::is_valid_uuid( $test_id ) ) {
				return array(
					'test_id'        => $test_id,
					'email_check'    => '1' === (string) $order->get_meta( self::META_EMAIL_CHECK ),
					'email_blocking' => '1' === (string) $order->get_meta( self::META_EMAIL_BLOCKING ),
				);
			}
		}

		return null;
	}

	/**
	 * @param array{test_id:string,email_check:bool,email_blocking:bool} $ctx   Run context.
	 * @param object|null                                                $order Optional order.
	 * @return bool
	 */
	public static function mail_belongs_to_run( array $ctx, $order = null ) {
		if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
			$order_test = (string) $order->get_meta( ShopMonitor_Woo::TEST_ID_META );
			if ( $order_test === $ctx['test_id'] ) {
				return true;
			}
		}

		if ( ShopMonitor_Test_Context::is_bot_request() ) {
			$req_test = ShopMonitor_Test_Context::get_test_id();
			if ( $req_test === $ctx['test_id'] ) {
				return true;
			}
		}

		$claims = ShopMonitor_Test_Context::get_email_control_claims();
		if ( is_array( $claims ) && isset( $claims['testId'] ) && $claims['testId'] === $ctx['test_id'] ) {
			return true;
		}

		return false;
	}

	/**
	 * @param array<string,mixed> $atts     Mail args.
	 * @param object|null         $wc_email WC_Email.
	 * @return string
	 */
	public static function classify_mail( array $atts, $wc_email = null ) {
		if ( is_object( $wc_email ) && isset( $wc_email->id ) && is_string( $wc_email->id ) ) {
			return self::kind_from_wc_email_id( $wc_email->id );
		}

		if ( ShopMonitor_Test_Context::is_bot_request() ) {
			return 'form_notification';
		}

		return 'other';
	}

	/**
	 * @param string $email_id WooCommerce email id.
	 * @return string
	 */
	public static function kind_from_wc_email_id( $email_id ) {
		$email_id = sanitize_key( (string) $email_id );
		switch ( $email_id ) {
			case 'customer_processing_order':
			case 'customer_on_hold_order':
			case 'customer_completed_order':
				return 'customer_confirmation';
			case 'new_order':
				return 'owner_new_order';
			case 'cancelled_order':
				return 'owner_cancelled';
			case 'failed_order':
				return 'owner_failed';
			default:
				return 'other';
		}
	}

	/**
	 * @param string $kind Kind slug.
	 * @return bool
	 */
	public static function is_owner_kind( $kind ) {
		return in_array(
			$kind,
			array( 'owner_new_order', 'owner_cancelled', 'owner_failed' ),
			true
		);
	}

	/**
	 * @param object|null $wc_email WC_Email.
	 * @return object|null
	 */
	public static function order_from_wc_email( $wc_email ) {
		if ( ! is_object( $wc_email ) || ! isset( $wc_email->object ) ) {
			return null;
		}
		$obj = $wc_email->object;
		if ( is_object( $obj ) && method_exists( $obj, 'get_meta' ) ) {
			return $obj;
		}
		return null;
	}

	/**
	 * @param mixed $to wp_mail to field.
	 * @return string
	 */
	public static function normalize_recipient( $to ) {
		if ( is_array( $to ) ) {
			$parts = array();
			foreach ( $to as $addr ) {
				$parts[] = sanitize_email( (string) $addr );
			}
			return implode( ', ', array_filter( $parts ) );
		}
		return sanitize_email( (string) $to );
	}

	/**
	 * @param string $test_id UUID.
	 * @return void
	 */
	public static function cleanup_expired_for_test_id( $test_id ) {
		self::delete_by_test_id( $test_id );
	}
}
