<?php
/**
 * Perfmatters: allow ShopMonitor REST namespace when REST API is restricted.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Perfmatters REST exception for SaaS JWT routes.
 */
class ShopMonitor_Perfmatters_Integration {

	/**
	 * @return void
	 */
	public static function init() {
		add_filter( 'perfmatters_rest_api_exceptions', array( __CLASS__, 'add_shopmonitor_namespace' ), 10, 1 );
	}

	/**
	 * @param string[]|mixed $exceptions Route/namespace exceptions.
	 * @return string[]
	 */
	public static function add_shopmonitor_namespace( $exceptions ) {
		if ( ! is_array( $exceptions ) ) {
			$exceptions = array();
		}
		if ( ! in_array( 'shopmonitor/v1', $exceptions, true ) ) {
			$exceptions[] = 'shopmonitor/v1';
		}
		return $exceptions;
	}
}
