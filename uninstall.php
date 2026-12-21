<?php
/**
 * Deleting the plugin: tell Metricet to revoke the key (best effort), then
 * remove everything the plugin stored. Deactivating keeps the connection;
 * only deleting forgets it.
 *
 * @package Metricet
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$metricet_connection = get_option( 'metricet_connection' );
if ( is_array( $metricet_connection ) && ! empty( $metricet_connection['plugin_key'] ) ) {
	$metricet_base = defined( 'METRICET_API_BASE' ) ? METRICET_API_BASE : 'https://www.metricet.com';
	wp_remote_post(
		rtrim( $metricet_base, '/' ) . '/api/wp/v1/disconnect',
		array(
			'timeout'  => 3,
			'blocking' => false,
			'headers'  => array(
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $metricet_connection['plugin_key'],
			),
		)
	);
}

delete_option( 'metricet_connection' );
delete_option( 'metricet_settings' );
delete_option( 'metricet_health_local' );
delete_option( 'metricet_manual_code' );
// WP-94: without the secret, the hashes already in Metricet point at nobody on this site any more.
delete_option( 'metricet_identity_secret' );
delete_site_transient( 'metricet_update_info' );
wp_clear_scheduled_hook( 'metricet_daily_health' );

// Caches and one-shot state are transients named metricet_*.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup, no API lists transients by prefix.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_metricet_' ) . '%', $wpdb->esc_like( '_transient_timeout_metricet_' ) . '%' ) );
