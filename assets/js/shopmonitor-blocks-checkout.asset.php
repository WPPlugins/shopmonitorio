<?php
/**
 * Asset dependencies for Woo Blocks checkout script.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'dependencies' => array(
		'wc-blocks-registry',
		'wc-settings',
		'wp-element',
		'wp-html-entities',
		'wp-i18n',
	),
	'version'      => defined( 'SHOPMONITOR_VERSION' ) ? SHOPMONITOR_VERSION : '1.1.1',
);
