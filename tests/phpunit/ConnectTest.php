<?php
/**
 * Connecting, disconnecting, the daily check, and copies of a site.
 *
 * @package Metricet
 */

/**
 * @covers Metricet_Connect
 * @covers Metricet_Health
 * @covers Metricet_Api_Client
 */
class ConnectTest extends WP_UnitTestCase {

	use Metricet_Server_Mock;

	/** @var Metricet_Connect */
	private $connect;

	public function set_up() {
		parent::set_up();
		$this->mock_server();
		$this->connect = new Metricet_Connect();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	private function nonce( $action ) {
		$_REQUEST['_wpnonce'] = wp_create_nonce( $action );
	}

	public function test_connecting_with_pkce() {
		$this->nonce( 'metricet_connect' );
		$url = $this->redirect_of( array( $this->connect, 'start' ) );
		wp_parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$saved = get_transient( 'metricet_connect_' . get_current_user_id() );

		$this->assertStringStartsWith( 'https://metricet.test/wp/connect?', $url );
		$this->assertSame( Metricet_Connect::challenge( $saved['verifier'] ), $args['code_challenge'] );
		$this->assertStringNotContainsString( $saved['verifier'], $url, 'The verifier is the secret half.' );

		$this->answers = array( 'connect/exchange' => array( 200, array( 'plugin_key' => self::key(), 'site_id' => 5 ) ) );
		$this->assertTrue( $this->connect->finish( 'code', $args['state'] ) );
		$this->assertTrue( Metricet_Options::is_connected() );
		$this->assertFalse( Metricet_Options::settings()['tracking_enabled'], 'Connecting is not agreeing to tracking.' );
		$this->assertSame( $saved['verifier'], $this->requests_to( 'connect/exchange' )[0]['args']['body']['code_verifier'] );

		$again = $this->connect->finish( 'code', $args['state'] );
		$this->assertSame( 'metricet_state', $again->get_error_code(), 'A link works once.' );
	}

	public function test_a_link_from_elsewhere_is_refused() {
		set_transient(
			'metricet_connect_' . get_current_user_id(),
			array(
				'state'    => 'right',
				'verifier' => 'v',
			)
		);
		$this->assertSame( 'metricet_state', $this->connect->finish( 'code', 'wrong' )->get_error_code() );
		$this->assertSame( array(), $this->requests );
		$this->assertFalse( Metricet_Options::is_connected() );
	}

	public function test_a_refused_code_says_what_to_do() {
		set_transient(
			'metricet_connect_' . get_current_user_id(),
			array(
				'state'    => 'right',
				'verifier' => 'v',
			)
		);
		$this->answers = array( 'connect/exchange' => array( 400, array( 'error' => 'invalid_request' ) ) );
		$this->assertStringContainsString( 'Connect to Metricet', $this->connect->finish( 'code', 'right' )->get_error_message() );
	}

	public function test_a_key_is_checked_before_it_is_saved() {
		$this->assertSame( 'metricet_key_format', $this->connect->connect_with_key( 'mtk_short' )->get_error_code() );
		$this->assertSame( array(), $this->requests );

		$this->answers = array( 'bootstrap' => array( 401, array() ) );
		$this->assertSame( 'metricet_invalid_key', $this->connect->connect_with_key( self::key() )->get_error_code() );
		$this->assertSame( array(), Metricet_Options::connection() );

		$this->answers = array( 'bootstrap' => array( 200, array( 'matomo_site_id' => 42 ) ) );
		$this->assertTrue( $this->connect->connect_with_key( self::key() ) );
		$this->assertNotFalse( wp_next_scheduled( Metricet_Health::CRON_HOOK ) );
	}

	/**
	 * @dataProvider actions
	 */
	public function test_actions_need_an_administrator_and_a_nonce( $method, $nonce ) {
		$this->connect();
		try {
			$this->connect->$method();
			$this->fail( 'No nonce, yet it ran.' );
		} catch ( WPDieException $e ) {
			$this->assertTrue( Metricet_Options::is_connected() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->nonce( $nonce );
		try {
			$this->connect->$method();
			$this->fail( 'An editor could do this.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
		$this->assertSame( array(), $this->requests );
	}

	public function actions() {
		return array(
			array( 'start', 'metricet_connect' ),
			array( 'paste_key', 'metricet_paste_key' ),
			array( 'consent', 'metricet_consent' ),
			array( 'disconnect', 'metricet_disconnect' ),
			array( 'recheck', 'metricet_recheck' ),
			array( 'address_same', 'metricet_address' ),
			array( 'address_copy', 'metricet_address' ),
		);
	}

	public function test_disconnecting_revokes_the_key() {
		$this->connect();
		$this->nonce( 'metricet_disconnect' );
		$this->redirect_of( array( $this->connect, 'disconnect' ) );
		$this->assertCount( 1, $this->requests_to( 'api/wp/v1/disconnect' ) );
		$this->assertSame( array(), Metricet_Options::connection() );
		$this->assertFalse( Metricet_Options::settings()['tracking_enabled'] );
	}

	public function test_a_copy_does_not_revoke_the_real_sites_key() {
		$this->connect();
		$this->become_a_copy();
		$this->nonce( 'metricet_disconnect' );
		$this->redirect_of( array( $this->connect, 'disconnect' ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), Metricet_Options::connection() );
	}

	public function test_a_moved_site_can_go_on() {
		$this->connect();
		$this->become_a_copy();
		$this->nonce( 'metricet_address' );
		$this->redirect_of( array( $this->connect, 'address_same' ) );
		$this->assertFalse( Metricet_Options::address_changed() );
		$this->assertTrue( Metricet_Tracker::configured() );
	}

	public function test_turning_tracking_on_and_off() {
		$this->connect( false );
		$this->answers                     = array( 'metricet_check' => array( 200, '<html></html>' ) );
		$_POST['metricet_enable_tracking'] = '1';
		$this->nonce( 'metricet_consent' );
		$this->redirect_of( array( $this->connect, 'consent' ) );
		$this->assertTrue( Metricet_Options::settings()['tracking_enabled'] );

		$_POST = array();
		$this->redirect_of( array( $this->connect, 'consent' ) );
		$this->assertFalse( Metricet_Options::settings()['tracking_enabled'] );
	}

	public function test_the_daily_check() {
		$this->connect();
		$snippet       = "<script>_paq.push(['setSiteId', '42']);</script>";
		$this->answers = array(
			'metricet_check' => array( 200, $snippet ),
			'wp/v1/health'   => array( 200, array( 'ok' => true ) ),
		);
		do_action( Metricet_Health::CRON_HOOK );
		$this->assertCount( 1, $this->requests_to( 'wp/v1/health' ) );
		$this->assertTrue( Metricet_Health::manual_code_present(), 'Code in the theme is found.' );
	}

	public function test_a_copy_does_not_report_for_the_real_site() {
		$this->connect();
		$this->become_a_copy();
		do_action( Metricet_Health::CRON_HOOK );
		$this->assertSame( array(), $this->requests );
	}

	public function test_reconnecting_does_not_ask_for_tracking_that_is_on() {
		$this->answers         = array( 'bootstrap' => array( 200, array( 'matomo_site_id' => 42 ) ) );
		$_POST['metricet_key'] = self::key();
		foreach ( array( false, true ) as $on ) {
			$this->connect( $on );
			$this->nonce( 'metricet_paste_key' );
			$this->redirect_of( array( $this->connect, 'paste_key' ) );
			$notice = Metricet_Connect::pull_notice();
			$this->assertSame( 'success', $notice['type'] );
			$this->assertSame( ! $on, false !== strpos( $notice['message'], 'turn tracking on' ) );
		}
	}

	public function test_a_revoked_key_stops_tracking() {
		$this->connect();
		$this->answers = array( 'wp/v1/status' => array( 401, array() ) );
		$this->assertWPError( ( new Metricet_Api_Client() )->status( true ) );
		$this->assertTrue( Metricet_Options::is_disconnected_remotely() );
		$this->assertFalse( Metricet_Tracker::configured() );
	}

	public function test_numbers_from_before_are_shown_when_metricet_is_down() {
		$this->connect();
		$client        = new Metricet_Api_Client();
		$this->answers = array( 'wp/v1/status' => array( 200, array( 'plan' => array( 'name' => 'Free' ) ) ) );
		$client->status();
		delete_transient( Metricet_Options::cache_key( 'status' ) );
		$this->answers = array( 'wp/v1/status' => array( 503, '' ) );
		$status        = $client->status();
		$this->assertSame( 'Free', $status['plan']['name'] );
		$this->assertTrue( $status['stale'] );
	}

	public function test_deactivating_keeps_the_connection() {
		$this->connect();
		Metricet_Health::schedule();
		wp_schedule_single_event( time() + 600, Metricet_Woo::RETRY_HOOK, array( 9 ) );
		Metricet_Plugin::deactivate();
		$this->assertFalse( wp_next_scheduled( Metricet_Health::CRON_HOOK ) );
		$this->assertFalse( wp_next_scheduled( Metricet_Woo::RETRY_HOOK, array( 9 ) ) );
		$this->assertTrue( Metricet_Options::is_connected() );
	}

	public function test_activating_calls_nobody() {
		Metricet_Plugin::activate();
		$this->assertSame( array(), $this->requests );
	}
}
