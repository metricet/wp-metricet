<?php
/**
 * Deleting the plugin.
 *
 * @package Metricet
 */

/**
 * @coversNothing
 */
class UninstallTest extends WP_UnitTestCase {

	use Metricet_Server_Mock;

	public function set_up() {
		parent::set_up();
		$this->mock_server();
	}

	/** Everything the plugin can leave on a site; returns the order with meta. */
	private function use_the_plugin() {
		$this->connect();
		Metricet_Identity::secret();
		update_option( Metricet_Health::LOCAL, array( 'found' => 1 ) );
		update_option( Metricet_Health::MANUAL, 1 );
		set_transient( 'metricet_cache_status_en', array( 'plan' => 1 ), 60 );
		Metricet_Health::schedule();
		wp_schedule_single_event( time() + 600, 'metricet_retry_order', array( 7 ) );
	}

	private function left_behind() {
		global $wpdb;
		wp_cache_flush();
		$options = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%metricet%'" );
		$meta    = $wpdb->get_col( "SELECT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE '%metricet%'" );
		$events  = array_filter( array_merge( ...array_map( 'array_keys', array_values( array_filter( _get_cron_array(), 'is_array' ) ) ) ), function ( $hook ) {
			return 0 === strpos( $hook, 'metricet' );
		} );
		return array_merge( $options, $meta, $events );
	}

	/** Must be the first test here: uninstall.php can be loaded once. */
	public function test_nothing_is_left_on_any_site() {
		global $wpdb;
		$sites = array( get_current_blog_id() );
		if ( is_multisite() ) {
			$sites[] = self::factory()->blog->create();
		}
		foreach ( $sites as $site ) {
			is_multisite() && switch_to_blog( $site );
			$this->use_the_plugin();
			update_post_meta( self::factory()->post->create(), '_metricet_visitor_id', 'abc' );
			$this->assertNotEmpty( $this->left_behind() );
			is_multisite() && restore_current_blog();
		}
		set_site_transient( 'metricet_update_info', array( 1 ), 60 );

		// WooCommerce's own order table; older versions have it, but keep orders in posts.
		$table = $wpdb->prefix . 'wc_orders_meta';
		foreach ( array( '_metricet_uid', '_not_ours' ) as $meta_key ) {
			$this->assertSame( 1, $wpdb->insert( $table, array( 'order_id' => 1, 'meta_key' => $meta_key, 'meta_value' => 'abc' ) ) );
		}

		define( 'WP_UNINSTALL_PLUGIN', 'metricet/metricet.php' );
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		foreach ( $sites as $site ) {
			is_multisite() && switch_to_blog( $site );
			$this->assertSame( array(), $this->left_behind(), "Site $site" );
			is_multisite() && restore_current_blog();
		}
		$this->assertFalse( get_site_transient( 'metricet_update_info' ) );
		$this->assertCount( count( $sites ), $this->requests_to( 'https://metricet.test/api/wp/v1/disconnect' ) );

		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE meta_key LIKE '%metricet%'" ) );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE meta_key = '_not_ours'" ) );
	}

	/**
	 * @depends test_nothing_is_left_on_any_site
	 */
	public function test_deleting_it_from_a_copy_keeps_the_real_site_connected() {
		$this->use_the_plugin();
		$this->become_a_copy();
		metricet_uninstall_site();
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->left_behind() );
	}
}
