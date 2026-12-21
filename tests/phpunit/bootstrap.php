<?php
/**
 * Loads WordPress, WooCommerce and the plugin (and WP Consent API when
 * METRICET_TEST_CONSENT=1).
 *
 * @package Metricet
 */

$metricet_root = dirname( __DIR__, 2 );

require_once $metricet_root . '/vendor/autoload.php';
if ( ! getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) ) {
	putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/config.php' );
}
$metricet_lib = getenv( 'WP_PHPUNIT__DIR' );
require_once $metricet_lib . '/includes/functions.php';

$metricet_load = array( dirname( $metricet_root ) . '/woocommerce/woocommerce.php' );
if ( '1' === getenv( 'METRICET_TEST_CONSENT' ) ) {
	$metricet_load[] = dirname( $metricet_root ) . '/wp-consent-api/wp-consent-api.php';
}
foreach ( $metricet_load as $metricet_file ) {
	if ( ! is_readable( $metricet_file ) ) {
		// Stop: skipping the order and consent tests would look like passing them.
		fwrite( STDERR, "Missing $metricet_file\n" );
		exit( 1 );
	}
}
$metricet_load[] = $metricet_root . '/metricet.php';

define( 'METRICET_API_BASE', 'https://metricet.test' );

tests_add_filter(
	'muplugins_loaded',
	function () use ( $metricet_load ) {
		foreach ( $metricet_load as $file ) {
			require_once $file;
		}
	}
);
tests_add_filter(
	'setup_theme',
	function () {
		WC_Install::install();
		// Orders in WooCommerce's own tables, as on every new shop. Made here:
		// tables made during a test are temporary, which WooCommerce's queries cannot use.
		wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		$GLOBALS['wp_roles'] = null; // WooCommerce added roles.
		wp_roles();
	}
);
// Nothing may reach the network, not even while everything loads.
tests_add_filter(
	'pre_http_request',
	function ( $reply ) {
		return false === $reply ? new WP_Error( 'no_network', 'Blocked by the tests.' ) : $reply;
	},
	99
);

require $metricet_lib . '/includes/bootstrap.php';
require_once __DIR__ . '/Metricet_Server_Mock.php';
