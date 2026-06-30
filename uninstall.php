<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package ShopMonitor
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'shopmonitor_api_url' );
delete_option( 'shopmonitor_app_url' );

delete_option( 'shopmonitor_api_key' );

delete_transient( 'shopmonitor_bundle_v1' );
delete_transient( 'shopmonitor_saas_pk' );
delete_transient( 'shopmonitor_worker_ips' );

global $wpdb;

$shopmonitor_table = $wpdb->prefix . 'sm_used_nonces';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Drop custom table on uninstall; name built from $wpdb->prefix, no user input.
$wpdb->query( "DROP TABLE IF EXISTS `{$shopmonitor_table}`" );

$shopmonitor_table_sub = $wpdb->prefix . 'sm_form_submissions';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Drop custom table on uninstall; name built from $wpdb->prefix, no user input.
$wpdb->query( "DROP TABLE IF EXISTS `{$shopmonitor_table_sub}`" );
