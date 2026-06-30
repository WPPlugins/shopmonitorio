<?php
/**
 * Dashboard widget: connection + form integrations.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ShopMonitor_Widget
 */
class ShopMonitor_Widget {

	/**
	 * Widget id.
	 */
	const WIDGET_ID = 'shopmonitor_dashboard_widget';

	/**
	 * Singleton.
	 *
	 * @var ShopMonitor_Widget|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return ShopMonitor_Widget
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'wp_dashboard_setup', array( $this, 'register_widget' ) );
	}

	/**
	 * Register dashboard widget.
	 */
	public function register_widget() {
		if ( ! ShopMonitor_Admin::can_view() ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'ShopMonitor', 'shopmonitorio' ),
			array( $this, 'render_widget' )
		);
	}

	/**
	 * Widget content.
	 */
	public function render_widget() {
		if ( ! ShopMonitor_Admin::can_view() ) {
			return;
		}

		$app        = ShopMonitor_API::instance();
		$logo       = SHOPMONITOR_PLUGIN_URL . 'assets/img/logo.png';
		$overview   = admin_url( 'admin.php?page=' . ShopMonitor_Admin::MENU_SLUG );
		$form_names = ShopMonitor_Helper_Capabilities::get_active_form_integration_names();

		echo '<div class="shopmonitor-widget-inner shopmonitor-widget-inner--connected">';
		echo '<div class="shopmonitor-widget-brand">';
		echo '<img src="' . esc_url( $logo ) . '" width="24" height="24" alt="" />';
		echo '<span class="shopmonitor-widget-title">' . esc_html__( 'ShopMonitor', 'shopmonitorio' ) . '</span>';
		echo '</div>';

		echo '<p class="shopmonitor-widget-connected"><span class="shopmonitor-widget-connected__dot" aria-hidden="true"></span> ';
		echo esc_html__( 'Connected', 'shopmonitorio' );
		echo '</p>';

		if ( empty( $form_names ) ) {
			echo '<p class="shopmonitor-widget-muted">' . esc_html__( 'No active form integrations.', 'shopmonitorio' ) . '</p>';
		} else {
			echo '<p class="shopmonitor-widget-sub">' . esc_html__( 'Form integrations', 'shopmonitorio' ) . '</p>';
			echo '<ul class="shopmonitor-widget-chips">';
			foreach ( $form_names as $name ) {
				echo '<li>' . esc_html( $name ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<p class="shopmonitor-widget-links">';
		echo '<a href="' . esc_url( $overview ) . '">' . esc_html__( 'Details', 'shopmonitorio' ) . '</a>';
		echo '&nbsp;|&nbsp;';
		echo '<a href="' . esc_url( $app->app_link( '' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open ShopMonitor.io', 'shopmonitorio' ) . '</a>';
		echo '</p>';
		echo '</div>';
	}
}
