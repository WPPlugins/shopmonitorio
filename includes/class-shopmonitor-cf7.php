<?php
/**
 * Contact Form 7 (legacy shim): logic lives in ShopMonitor_CF7_Integration via ShopMonitor_Test_Context.
 *
 * @package ShopMonitor
 * @deprecated 1.0.7 Use ShopMonitor_CF7_Integration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backward compatibility — hooks are registered from ShopMonitor_Test_Context::load_integrations().
 */
class ShopMonitor_CF7 {

	/**
	 * No-op: integration loads centrally.
	 *
	 * @return void
	 */
	public static function init() {}
}
