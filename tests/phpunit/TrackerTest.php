<?php
/**
 * When the tracker is on a page, and what is in it.
 *
 * @package Metricet
 */

/**
 * @covers Metricet_Tracker
 */
class TrackerTest extends WP_UnitTestCase {

	use Metricet_Server_Mock;

	public function set_up() {
		parent::set_up();
		$this->mock_server();
		$this->go_to( home_url( '/' ) );
	}

	private function printed() {
		return get_echo( array( new Metricet_Tracker(), 'print_tracker' ) );
	}

	public function test_nothing_before_connecting_and_agreeing() {
		$this->assertSame( '', $this->printed(), 'Not connected.' );
		$this->connect( false );
		$this->assertSame( '', $this->printed(), 'Connected, but the admin did not turn tracking on.' );
		$this->assertFalse( Metricet_Options::settings()['tracking_enabled'] );
	}

	public function test_printed_from_wp_head_once() {
		$this->connect();
		$html = get_echo( 'wp_head' );
		$this->assertSame( 1, Metricet_Health::count_snippets( $html, 42 ) );
		$this->assertStringContainsString( 'id="metricet-tracker"', $html );
		$this->assertStringContainsString( wp_json_encode( 'https://stats.metricet.test/' ), $html );
		$this->assertSame( array(), $this->requests, 'A page view must not call Metricet from the server.' );
	}

	public function test_not_on_a_copy_of_the_site() {
		$this->connect();
		$this->become_a_copy();
		$this->assertSame( '', $this->printed() );
	}

	public function test_www_and_scheme_are_the_same_site() {
		$this->connect();
		update_option( 'home', 'https://www.shop.example' );
		$this->assertFalse( Metricet_Options::address_changed() );
	}

	public function test_not_beside_an_older_copy_of_the_code() {
		$this->connect();
		update_option( Metricet_Health::MANUAL, 1 );
		$this->assertSame( '', $this->printed() );
		$this->assertSame( 'manual', Metricet_Tracker::mode() );
	}

	public function test_not_for_excluded_roles() {
		$this->connect();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '', $this->printed() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertNotSame( '', $this->printed() );
	}

	public function test_not_in_page_builders_feeds_or_when_filtered_out() {
		$this->connect();
		$_GET['elementor-preview'] = '1';
		$this->assertSame( '', $this->printed() );
		unset( $_GET['elementor-preview'] );

		$this->go_to( get_feed_link() );
		$this->assertSame( '', $this->printed() );

		$this->go_to( home_url( '/' ) );
		$this->assertNotSame( '', $this->printed() );
		add_filter( 'metricet_should_track', '__return_false' );
		$this->assertSame( '', $this->printed() );
	}

	public function test_a_logged_in_user_is_a_hash() {
		$this->connect();
		$id = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_login' => 'maryam',
				'user_email' => 'maryam@example.org',
			)
		);
		wp_set_current_user( $id );
		$html = $this->printed();
		$this->assertMatchesRegularExpression( '/\["setUserId","[0-9a-f]{32}"\]/', $html );
		$this->assertStringNotContainsString( 'maryam', $html );
	}

	public function test_names_cannot_break_out_of_the_script() {
		$this->connect();
		add_filter(
			'metricet_tracker_commands',
			function ( $commands ) {
				$commands[] = array( 'trackEvent', '</script><script>alert(1)</script>' );
				$commands[] = array( 'trackEvent', '<!--<script>' ); // Would swallow the rest of the page.
				return $commands;
			}
		);
		$html = $this->printed();
		$this->assertSame( 1, substr_count( $html, '</script>' ) );
		$this->assertStringNotContainsString( '<script>alert', $html );
		// Newer WordPress versions escape this as well; 6.0 does not.
		$this->assertStringNotContainsString( '<', Metricet_Tracker::script() );
	}

	public function test_order_keys_stay_out_of_page_addresses() {
		$this->connect();
		$this->assertContains( array( 'setExcludedQueryParams', array( 'key' ) ), Metricet_Tracker::commands() );
	}

	public function test_consent_commands_follow_the_consent_api() {
		$this->connect();
		$first = Metricet_Tracker::commands()[0];
		if ( Metricet_Privacy::has_consent_api() ) {
			$this->assertSame( array( 'requireConsent' ), $first, 'Must come before anything is sent.' );
			$js = $this->printed();
			$this->assertStringContainsString( 'window.metricetConsent', $js );
			$this->assertStringContainsString( 'loaded=true;(function(){var u=', $js, 'Loading matomo.js is a request too: only after a yes.' );
		} else {
			$this->assertNotSame( array( 'requireConsent' ), $first, 'Nobody would ever give it.' );
			$this->assertStringNotContainsString( 'metricetConsent=', $this->printed() );
		}
	}
}
