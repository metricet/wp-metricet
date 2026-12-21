<?php
/**
 * WordPress test library settings. The database is emptied on every run:
 * never point it at a real site. Override with environment variables.
 *
 * @package Metricet
 */

$metricet_env = function ( $name, $fallback ) {
	$value = getenv( $name );
	return false === $value ? $fallback : $value;
};

define( 'ABSPATH', rtrim( $metricet_env( 'WP_TESTS_CORE', dirname( __DIR__ ) . '/.wordpress' ), '/' ) . '/' );
define( 'DB_NAME', $metricet_env( 'WP_TESTS_DB_NAME', 'metricet_tests' ) );
define( 'DB_USER', $metricet_env( 'WP_TESTS_DB_USER', 'root' ) );
define( 'DB_PASSWORD', $metricet_env( 'WP_TESTS_DB_PASSWORD', 'root' ) );
define( 'DB_HOST', $metricet_env( 'WP_TESTS_DB_HOST', '127.0.0.1' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

// The three runs (single site, network, consent API) can go at the same time.
$table_prefix = 'wpt' . ( '1' === getenv( 'WP_MULTISITE' ) ? 'm' : '' ) . ( '1' === getenv( 'METRICET_TEST_CONSENT' ) ? 'c' : '' ) . '_';

define( 'WP_TESTS_DOMAIN', 'shop.example' );
define( 'WP_TESTS_EMAIL', 'admin@shop.example' );
define( 'WP_TESTS_TITLE', 'Metricet tests' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WP_DEBUG', true );

// This plugin, WooCommerce and WP Consent API are folders next to each other.
define( 'WP_PLUGIN_DIR', dirname( __DIR__, 3 ) );
