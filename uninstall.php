<?php
/**
 * Removes the plugin's table and options. Products and feeds are never touched.
 *
 * @package FeedMismatchChecker
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'rsfmc_items' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own table on uninstall.
delete_option( 'rsfmc_job' );
delete_option( 'rsfmc_settings' );
delete_option( 'rsfmc_db_version' );

delete_option( 'rsfmc_scan_lock' );
delete_option( 'rsfmc_import' );
wp_clear_scheduled_hook( 'rsfmc_expire_import' );
