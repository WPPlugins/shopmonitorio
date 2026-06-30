<?php
/**
 * Admin pages: ShopMonitor connection status and form integrations.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ShopMonitor_Admin
 */
class ShopMonitor_Admin {

	/**
	 * Menu slug.
	 */
	const MENU_SLUG = 'shopmonitor';

	/**
	 * Singleton.
	 *
	 * @var ShopMonitor_Admin|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return ShopMonitor_Admin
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
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_shopmonitor_clear_debug', array( $this, 'handle_clear_debug_log' ) );
	}

	/**
	 * User can view ShopMonitor pages and widget.
	 *
	 * @return bool
	 */
	public static function can_view() {
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
	}

	/**
	 * User can edit sensitive settings (reserved).
	 *
	 * @return bool
	 */
	public static function can_manage_settings() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Enqueue CSS in wp-admin.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	/**
	 * Clear test-context debug log (manage_options only).
	 *
	 * @return void
	 */
	public function handle_clear_debug_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'shopmonitorio' ) );
		}
		check_admin_referer( 'shopmonitor_clear_debug' );
		if ( class_exists( 'ShopMonitor_Debug', false ) ) {
			ShopMonitor_Debug::clear_events();
		}
		$redirect = isset( $_REQUEST['_wp_http_referer'] ) ? esc_url_raw( wp_unslash( $_REQUEST['_wp_http_referer'] ) ) : '';
		$redirect = $redirect ? esc_url_raw( wp_validate_redirect( $redirect, admin_url( 'admin.php?page=' . self::MENU_SLUG ) ) ) : admin_url( 'admin.php?page=' . self::MENU_SLUG );
		wp_safe_redirect( add_query_arg( 'shopmonitor_debug_cleared', '1', $redirect ) );
		exit;
	}

	public function enqueue_assets( $hook_suffix ) {
		if ( ! self::can_view() ) {
			return;
		}
		wp_enqueue_style(
			'shopmonitor-admin',
			SHOPMONITOR_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			SHOPMONITOR_VERSION
		);
	}

	/**
	 * Register admin menu.
	 */
	public function register_menu() {
		if ( ! self::can_view() ) {
			return;
		}

		$icon_url = SHOPMONITOR_PLUGIN_URL . 'assets/img/logo.png';

		$menu_cap = current_user_can( 'manage_options' ) ? 'manage_options' : 'manage_woocommerce';

		add_menu_page(
			__( 'ShopMonitor', 'shopmonitorio' ),
			__( 'ShopMonitor', 'shopmonitorio' ),
			$menu_cap,
			self::MENU_SLUG,
			array( $this, 'render_overview_page' ),
			$icon_url,
			58
		);
	}

	/**
	 * Overview page: connected status + active form integrations.
	 */
	public function render_overview_page() {
		if ( ! self::can_view() ) {
			wp_die( esc_html__( 'You do not have permission.', 'shopmonitorio' ) );
		}

		$app         = ShopMonitor_API::instance();
		$form_names  = ShopMonitor_Helper_Capabilities::get_active_form_integration_names();
		$woo         = ShopMonitor_Helper_Capabilities::get_woo();
		$woo_active  = ! empty( $woo['available'] );
		$logo_url    = SHOPMONITOR_PLUGIN_URL . 'assets/img/logo.png';
		$dash_url    = $app->app_link( '' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flag set after a redirect; no state change.
		$debug_cleared = isset( $_GET['shopmonitor_debug_cleared'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flag.
			? sanitize_text_field( wp_unslash( $_GET['shopmonitor_debug_cleared'] ) )
			: '';
		if ( '1' === $debug_cleared && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Test-context debug log cleared.', 'shopmonitorio' ) . '</p></div>';
		}

		?>
		<div class="wrap shopmonitor-wrap">
			<div class="shopmonitor-page-header">
				<img src="<?php echo esc_url( $logo_url ); ?>" width="40" height="40" alt="" class="shopmonitor-page-logo" />
				<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			</div>

			<div class="shopmonitor-connected-layout">
				<div class="shopmonitor-connected-hero">
					<div class="shopmonitor-connected-hero__inner">
						<div class="shopmonitor-connected-badge" role="status">
							<span class="shopmonitor-connected-badge__dot" aria-hidden="true"></span>
							<span class="shopmonitor-connected-badge__text"><?php esc_html_e( 'Connected', 'shopmonitorio' ); ?></span>
						</div>
						<p class="shopmonitor-connected-hero__lead">
							<?php esc_html_e( 'ShopMonitor is linked to this site.', 'shopmonitorio' ); ?>
						</p>
						<dl class="shopmonitor-meta-grid">
							<div class="shopmonitor-meta-grid__row">
								<dt><?php esc_html_e( 'Plugin version', 'shopmonitorio' ); ?></dt>
								<dd><code class="shopmonitor-code-pill"><?php echo esc_html( SHOPMONITOR_VERSION ); ?></code></dd>
							</div>
							<div class="shopmonitor-meta-grid__row">
								<dt><?php esc_html_e( 'WooCommerce', 'shopmonitorio' ); ?></dt>
								<dd>
									<?php
									if ( $woo_active ) {
										esc_html_e( 'Active — store test helpers available', 'shopmonitorio' );
									} else {
										esc_html_e( 'Not detected', 'shopmonitorio' );
									}
									?>
								</dd>
							</div>
						</dl>
						<p class="shopmonitor-connected-hero__actions">
							<a class="button button-primary" href="<?php echo esc_url( $dash_url ); ?>" target="_blank" rel="noopener noreferrer">
								<span class="dashicons dashicons-external" style="margin-top:3px;"></span>
								<?php esc_html_e( 'Open ShopMonitor.io', 'shopmonitorio' ); ?>
							</a>
						</p>
					</div>
				</div>

				<div class="shopmonitor-panel shopmonitor-panel--integrations">
					<h2 class="shopmonitor-panel__title"><?php esc_html_e( 'Form integrations', 'shopmonitorio' ); ?></h2>
					<p class="shopmonitor-panel__desc">
						<?php esc_html_e( 'Form plugins detected and enabled for ShopMonitor test runs (names only).', 'shopmonitorio' ); ?>
					</p>
					<?php if ( empty( $form_names ) ) : ?>
						<p class="shopmonitor-panel__empty"><?php esc_html_e( 'No form integrations are active yet.', 'shopmonitorio' ); ?></p>
					<?php else : ?>
						<ul class="shopmonitor-name-chips" aria-label="<?php esc_attr_e( 'Active form integrations', 'shopmonitorio' ); ?>">
							<?php foreach ( $form_names as $name ) : ?>
								<li class="shopmonitor-name-chips__item"><?php echo esc_html( $name ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( class_exists( 'ShopMonitor_Debug', false ) && ShopMonitor_Debug::is_debug_enabled() ) : ?>
				<div class="shopmonitor-panel shopmonitor-panel--debug" style="margin-top:1.5rem;">
					<div class="notice notice-warning inline" style="margin:0 0 12px;">
						<p style="margin:0;">
							<strong><?php esc_html_e( 'Development debug (local/staging only)', 'shopmonitorio' ); ?></strong>
							— <?php esc_html_e( 'Recent ShopMonitor test-context decisions. No secret values are stored.', 'shopmonitorio' ); ?>
						</p>
					</div>
					<h2 class="shopmonitor-panel__title"><?php esc_html_e( 'Test-context debug log', 'shopmonitorio' ); ?></h2>
					<p class="shopmonitor-panel__desc">
						<?php esc_html_e( 'Expected fields from the worker: POST shopmonitor_test_id (UUID), optional POST _shopmonitor_token when using the shared CF7 secret.', 'shopmonitorio' ); ?>
					</p>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:12px;">
							<input type="hidden" name="action" value="shopmonitor_clear_debug" />
							<?php wp_nonce_field( 'shopmonitor_clear_debug' ); ?>
							<input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' ); ?>" />
							<button type="submit" class="button"><?php esc_html_e( 'Clear debug log', 'shopmonitorio' ); ?></button>
						</form>
					<?php endif; ?>
					<?php
					$events = ShopMonitor_Debug::get_events();
					if ( empty( $events ) ) :
						?>
						<p class="shopmonitor-panel__empty"><?php esc_html_e( 'No events yet. Submit a form from a ShopMonitor test run, then refresh this page.', 'shopmonitorio' ); ?></p>
					<?php else : ?>
						<table class="widefat striped" style="max-width:100%;">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Time', 'shopmonitorio' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Decision', 'shopmonitorio' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Path', 'shopmonitorio' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Details', 'shopmonitorio' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								foreach ( array_reverse( $events ) as $row ) :
									$ts   = isset( $row['ts'] ) ? (int) $row['ts'] : 0;
									$data = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
									$dec  = isset( $data['decision'] ) && $data['decision'] ? 'true' : 'false';
									$path = isset( $data['path'] ) ? (string) $data['path'] : '';
									unset( $data['decision'] );
									$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
									if ( ! is_string( $json ) ) {
										$json = '';
									}
									?>
									<tr>
										<td><code><?php echo esc_html( $ts ? gmdate( 'Y-m-d H:i:s', $ts ) . ' UTC' : '—' ); ?></code></td>
										<td><code><?php echo esc_html( $dec ); ?></code></td>
										<td><code><?php echo esc_html( $path ); ?></code></td>
										<td><pre style="white-space:pre-wrap;max-height:200px;overflow:auto;margin:0;font-size:12px;"><?php echo esc_html( $json ); ?></pre></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
