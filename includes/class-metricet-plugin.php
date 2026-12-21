<?php
/**
 * Wires the parts together.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

final class Metricet_Plugin {

	/** @var Metricet_Plugin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot() {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		( new Metricet_Tracker() )->register();
		( new Metricet_Compat() )->register();
		( new Metricet_Health() )->register();
		// Also outside wp-admin: WordPress checks and auto-updates from wp-cron.
		if ( class_exists( 'Metricet_Updater' ) ) {
			( new Metricet_Updater() )->register();
		}

		// WooCommerce loads after us; hook in once all plugins are loaded.
		Metricet_Woo::declare_compatibility();
		add_action(
			'plugins_loaded',
			function () {
				( new Metricet_Woo() )->register();
			},
			20
		);

		if ( is_admin() ) {
			( new Metricet_Connect() )->register();
			( new Metricet_Admin() )->register();
			( new Metricet_Dashboard_Widget() )->register();
			add_filter( 'plugin_action_links_' . plugin_basename( METRICET_FILE ), array( $this, 'action_links' ) );
		}

		/**
		 * Fires after the plugin is set up, for add-ons (WooCommerce).
		 */
		do_action( 'metricet_loaded' );
	}

	/** Needed while the plugin ships its own fa_IR files outside wordpress.org (own site, Zhaket). */
	public function load_textdomain() {
		load_plugin_textdomain( 'metricet', false, dirname( plugin_basename( METRICET_FILE ) ) . '/languages' );
	}

	public function action_links( $links ) {
		$label = Metricet_Options::is_connected() ? __( 'Settings', 'metricet' ) : __( 'Connect', 'metricet' );
		$url   = Metricet_Options::is_connected() ? admin_url( 'admin.php?page=' . Metricet_Admin::SETTINGS_SLUG ) : Metricet_Connect::page_url();
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' );
		return $links;
	}

	public static function activate() {
		Metricet_Identity::secret(); // WP-94
		if ( Metricet_Options::is_connected() ) {
			Metricet_Health::schedule();
		}
	}

	/** Deactivating stops tracking (nothing hooks wp_head any more) but keeps the key. */
	public static function deactivate() {
		Metricet_Health::unschedule();
	}
}
