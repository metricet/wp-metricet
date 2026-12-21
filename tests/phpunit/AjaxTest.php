<?php
/**
 * Who may call the AJAX actions.
 *
 * @package Metricet
 */

/**
 * @covers Metricet_Admin
 */
class AjaxTest extends WP_Ajax_UnitTestCase {

	use Metricet_Server_Mock;

	public function set_up() {
		parent::set_up();
		$this->mock_server();
		// _handleAjax() runs admin_init, where WordPress looks for updates on wordpress.org.
		foreach ( array( 'core', 'plugins', 'themes' ) as $what ) {
			remove_action( 'admin_init', '_maybe_update_' . $what );
		}
		( new Metricet_Admin() )->register();
		$this->connect();
		$this->answers = array(
			'wp/v1/status'      => array( 200, array( 'plan' => array( 'name' => 'Free' ), 'site_token' => 'secret-token' ) ),
			'wp/v1/summary'     => array( 200, array( 'visits' => 3 ) ),
			'wp/v1/health'      => array( 200, array( 'ok' => true ) ),
			'wp/v1/settings'    => array( 200, array( 'ok' => true ) ),
			'wp/v1/embed-token' => array( 200, array( 'url' => 'https://metricet.test/embed?t=1' ) ),
			'metricet_check'    => array( 200, '' ),
		);
		$this->requests = array();
	}

	/** Calls an action as a role and returns the decoded answer. */
	private function call( $action, $role, $nonce = true, array $post = array() ) {
		$this->_last_response = '';
		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
		// _handleAjax() makes $_REQUEST from these.
		$_GET  = array();
		$_POST = $post + array( 'nonce' => $nonce ? wp_create_nonce( 'metricet_ajax' ) : 'wrong' );
		try {
			$this->_handleAjax( 'metricet_' . $action );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}
		return json_decode( $this->_last_response, true );
	}

	public function actions() {
		return array(
			// Action, may a viewer role use it?
			array( 'summary', true ),
			array( 'refresh_status', true ),
			array( 'embed_token', true ),
			array( 'health', false ),
			array( 'toggle', false ),
		);
	}

	/**
	 * @dataProvider actions
	 */
	public function test_who_may_call( $action, $viewers ) {
		if ( 'embed_token' === $action && ! class_exists( 'Metricet_Embed' ) ) {
			$this->assertFalse( has_action( 'wp_ajax_metricet_embed_token' ) );
			return;
		}
		$post = 'toggle' === $action ? array(
			'field' => 'heatmap_enabled',
			'on'    => '1',
		) : array();

		$this->assertFalse( $this->call( $action, 'administrator', false, $post )['success'], 'Wrong nonce.' );
		$this->assertStringContainsString( 'not allowed', $this->call( $action, 'editor', true, $post )['data']['message'], 'Role not chosen.' );
		$this->assertSame( array(), $this->requests, 'A refused call must not reach Metricet.' );

		Metricet_Options::update_settings( array( 'viewer_roles' => array( 'editor' ) ) );
		$this->assertSame( $viewers, $this->call( $action, 'editor', true, $post )['success'], 'Viewer.' );
		$this->assertTrue( $this->call( $action, 'administrator', true, $post )['success'], 'Administrator.' );
		$this->assertFalse( has_action( 'wp_ajax_nopriv_metricet_' . $action ), 'Never for visitors.' );
	}

	public function test_toggle_takes_two_fields_only() {
		$this->assertFalse( $this->call( 'toggle', 'administrator', true, array( 'field' => 'plan' ) )['success'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_tokens_stay_on_the_server() {
		$this->call( 'summary', 'administrator' );
		$this->assertStringNotContainsString( 'secret-token', $this->_last_response );
		$this->assertStringNotContainsString( self::key(), $this->_last_response );
	}
}
