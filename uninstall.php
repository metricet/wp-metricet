<?php
/**
 * Deleting the plugin: tell Metricet to revoke the key (best effort), then
 * remove everything the plugin stored, on every site of a network.
 * Deactivating keeps the connection; only deleting forgets it.
 *
 * @package Metricet
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-metricet-server.php';
require_once __DIR__ . '/includes/class-metricet-options.php';
require_once __DIR__ . '/includes/class-metricet-identity.php';
require_once __DIR__ . '/includes/class-metricet-health.php';
require_once __DIR__ . '/includes/class-metricet-woo.php';

/**
 * Cleans the current site.
 */
function metricet_uninstall_site() {
	global $wpdb;

	$key = Metricet_Options::plugin_key();
	// A copy (staging, local) shares the real site's key, so it must not revoke it.
	if ( '' !== $key && ! Metricet_Options::address_changed() ) {
		$base = defined( 'METRICET_API_BASE' ) ? METRICET_API_BASE : Metricet_Server::base_from_file( __DIR__ . '/server.php' );
		wp_remote_post(
			rtrim( $base, '/' ) . '/api/wp/v1/disconnect',
			array(
				'timeout'  => 3,
				'blocking' => false,
				'headers'  => array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $key,
				),
			)
		);
	}

	// Without metricet_identity_secret, the ids already in Metricet point at nobody on this site any more (WP-94).
	foreach ( array( 'connection', 'settings', 'health_local', 'manual_code', 'identity_secret' ) as $name ) {
		delete_option( 'metricet_' . $name );
	}
	wp_unschedule_hook( Metricet_Health::CRON_HOOK );
	wp_unschedule_hook( Metricet_Woo::RETRY_HOOK );

	// What the plugin kept on orders: post meta, and WooCommerce's own table when it is there.
	$orders_meta = $wpdb->prefix . 'wc_orders_meta';
	$has_table   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta ) ) ) === $orders_meta; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall cleanup.
	foreach ( array( Metricet_Woo::META_VISITOR, Metricet_Woo::META_SENT, Metricet_Woo::META_ATTEMPTS, Metricet_Identity::META_ORDER ) as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
		if ( $has_table ) {
			$wpdb->delete( $orders_meta, array( 'meta_key' => $meta_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- uninstall cleanup.
		}
	}

	// Caches and one-shot state are transients named metricet_*.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall cleanup, no API lists transients by prefix.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_metricet_' ) . '%', $wpdb->esc_like( '_transient_timeout_metricet_' ) . '%' ) );
}

if ( is_multisite() ) {
	$metricet_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $metricet_sites as $metricet_site ) {
		switch_to_blog( $metricet_site );
		metricet_uninstall_site();
		restore_current_blog();
	}
} else {
	metricet_uninstall_site();
}
delete_site_transient( 'metricet_update_info' );
