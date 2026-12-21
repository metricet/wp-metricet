<?php
/**
 * The wp-admin pages and their settings form.
 *
 * @package Metricet
 */

/**
 * @covers Metricet_Admin
 * @covers Metricet_Privacy
 * @covers Metricet_Updater
 */
class AdminTest extends WP_UnitTestCase {

	use Metricet_Server_Mock;

	/** @var Metricet_Admin */
	private $admin;

	public function set_up() {
		parent::set_up();
		$this->mock_server();
		$this->admin = new Metricet_Admin();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'toplevel_page_metricet' );
		$this->admin->assets( 'toplevel_page_metricet' ); // As WordPress does before a page renders.
	}

	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		set_current_screen( 'front' );
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		parent::tear_down();
	}

	public function test_nothing_is_loaded_on_other_screens() {
		$this->connect();
		$this->assertTrue( wp_script_is( 'metricet-admin' ) );
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		$this->admin->assets( 'edit.php' );
		$this->assertFalse( wp_script_is( 'metricet-admin' ) );
		$this->assertFalse( wp_style_is( 'metricet-admin' ) );
	}

	public function test_pages_render_without_a_connection() {
		foreach ( array( 'render_summary', 'render_full', 'render_settings' ) as $page ) {
			$html = get_echo( array( $this->admin, $page ) );
			$this->assertStringContainsString( 'metricet_connect', $html, $page );
		}
		$this->assertSame( array(), $this->requests, 'Nothing is sent before the admin connects.' );
	}

	public function test_pages_never_show_the_key() {
		$this->connect();
		$this->answers = array(
			'wp/v1/status'      => array( 200, array( 'plan' => array( 'name' => '<img src=x onerror=alert(1)>' ) ) ),
			'wp/v1/embed-token' => array( 200, array( 'url' => 'https://metricet.test/embed?t=1' ) ),
			'wp/v1/health'      => array( 200, array() ),
			'metricet_check'    => array( 200, '' ),
		);
		foreach ( array( 'render_summary', 'render_full', 'render_settings' ) as $page ) {
			$html = get_echo( array( $this->admin, $page ) );
			$this->assertStringNotContainsString( self::key(), $html, $page );
			$this->assertStringNotContainsString( '<img src=x', $html, $page );
		}
	}

	public function test_links_lead_to_pages_the_panel_has() {
		$html = get_echo( array( $this->admin, 'render_full' ) );
		$this->assertStringContainsString( 'href="https://metricet.test/panel/sites"', $html, 'Where a key is made.' );

		$this->connect();
		$html = get_echo( array( $this->admin, 'render_settings' ) );
		$this->assertStringContainsString( 'href="https://metricet.test/panel/matomo/dashboard?site_id=5"', $html, 'This very site, not the one last opened in the panel.' );
		$this->assertStringNotContainsString( '/panel"', $html, 'There is no such page.' );
		$this->assertStringContainsString( 'href="https://wp.metricet.com/support/"', $html, 'Help in English.' );

		Metricet_Options::save_connection( array(), self::key() );
		$this->assertSame( 'https://metricet.test/panel/dashboard', Metricet_Api_Client::panel_url() );
	}

	public function test_the_full_dashboard_is_only_framed_from_metricet() {
		if ( ! class_exists( 'Metricet_Embed' ) ) {
			$this->markTestSkipped( 'Not in this build.' );
		}
		$this->connect();
		$this->answers = array( 'embed-token' => array( 200, array( 'url' => 'https://evil.example/embed' ) ) );
		$this->assertStringNotContainsString( 'evil.example', get_echo( array( $this->admin, 'render_full' ) ) );
		$this->answers = array( 'embed-token' => array( 200, array( 'url' => 'https://metricet.test/embed?t=1' ) ) );
		$this->assertStringContainsString( '<iframe', get_echo( array( $this->admin, 'render_full' ) ) );
	}

	/**
	 * @dataProvider urls
	 */
	public function test_only_metricet_addresses_are_trusted( $url, $expected ) {
		$this->assertSame( $expected, Metricet_Admin::is_api_url( $url ) );
	}

	public function urls() {
		return array(
			array( 'https://metricet.test/upgrade', true ),
			array( 'https://www.metricet.test/upgrade', true ),
			array( 'http://metricet.test/upgrade', false ),
			array( 'https://metricet.test.evil.example/', false ),
			array( 'https://metricet.test:8443/', false ),
			array( 'javascript://metricet.test/%0aalert(1)', false ),
			array( '//metricet.test/', false ),
			array( '', false ),
		);
	}

	public function test_saving_settings() {
		$_POST = array(
			'excluded_roles' => array( 'editor', 'nonsense', '<b>' ),
			'viewer_roles'   => array( 'editor', 'administrator' ),
			'currency_unit'  => 'BTC',
		);

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'metricet_save_settings' );
		$this->redirect_of( array( $this->admin, 'save_settings' ) );
		$settings = Metricet_Options::settings();
		$this->assertSame( array( 'editor' ), $settings['excluded_roles'] );
		$this->assertSame( array( 'editor' ), $settings['viewer_roles'] );
		$this->assertSame( 'auto', $settings['currency_unit'] );
		$this->assertFalse( $settings['tracking_enabled'], 'Only the consent form turns tracking on.' );
	}

	public function test_saving_settings_needs_an_administrator_and_a_nonce() {
		$_POST = array( 'viewer_roles' => array( 'subscriber' ) );
		foreach ( array( 'administrator', 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$_REQUEST['_wpnonce'] = 'editor' === $role ? wp_create_nonce( 'metricet_save_settings' ) : 'wrong';
			try {
				$this->admin->save_settings();
				$this->fail( "$role got through." );
			} catch ( WPDieException $e ) {
				$this->assertSame( array(), Metricet_Options::settings()['viewer_roles'] );
			}
		}
	}

	public function test_only_chosen_roles_see_the_numbers() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( Metricet_Options::current_user_can_view() );
		Metricet_Options::update_settings( array( 'viewer_roles' => array( 'editor' ) ) );
		$this->assertTrue( Metricet_Options::current_user_can_view() );
	}

	public function test_privacy_policy_text_is_offered() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		remove_all_actions( 'admin_init' ); // WordPress looks for updates there.
		( new Metricet_Privacy() )->register();
		do_action( 'admin_init' );
		$texts = wp_list_pluck( WP_Privacy_Policy_Content::get_suggested_policy_text(), 'policy_text', 'plugin_name' );
		$this->assertStringContainsString( 'https://wp.metricet.com/privacy/', $texts['Metricet'] );
		$this->assertStringContainsString( 'storage', $texts['Metricet'], 'Funnels keep a second id there.' );
		$this->assertStringContainsString( 'what you type on it, except passwords', $texts['Metricet'] );
	}

	/**
	 * Metricet's recorder hides passwords only.
	 */
	public function test_nothing_promises_that_payment_fields_are_not_recorded() {
		$this->connect();
		$html = get_echo( array( $this->admin, 'render_settings' ) );
		$this->assertStringContainsString( 'Passwords are hidden', $html );
		$this->assertStringNotContainsString( 'payment fields', $html );
	}

	public function test_consent_plugins_hear_about_everything_kept_in_the_browser() {
		if ( ! function_exists( 'wp_get_cookie_info' ) ) {
			$this->markTestSkipped( 'Needs the WP Consent API.' );
		}
		( new Metricet_Privacy() )->describe_cookies();
		$kept = wp_get_cookie_info();
		$this->assertSame( 'LOCALSTORAGE', $kept['metricet_*']['type'] );
		$this->assertSame( Metricet_Privacy::CATEGORY, $kept['metricet_*']['category'] );
		foreach ( array( '_pk_id.*', '_pk_ses.*', '_pk_ref.*', 'mtm_consent_removed' ) as $cookie ) {
			$this->assertArrayHasKey( $cookie, $kept );
		}
		$this->assertSame( 'functional', $kept['mtm_consent_removed']['category'], 'Set by a refusal, so it cannot need a yes.' );
	}

	public function test_the_logo_is_the_one_of_metricet() {
		$html = get_echo( array( $this->admin, 'render_summary' ) );
		$this->assertStringContainsString( METRICET_URL . 'assets/icon.svg', $html );
		$mark = file_get_contents( METRICET_DIR . 'assets/icon.svg' );
		$this->assertStringContainsString( '#077bff', $mark );

		$this->admin->menus();
		$prefix = 'data:image/svg+xml;base64,';
		$icon   = array_column( $GLOBALS['menu'], 6, 2 )['metricet'];
		$this->assertStringStartsWith( $prefix, $icon );
		$svg = base64_decode( substr( $icon, strlen( $prefix ) ) );
		$this->assertNotFalse( simplexml_load_string( $svg ) );
		$this->assertStringNotContainsString( 'stroke', $svg, 'WordPress does not recolour strokes.' );
		preg_match_all( '/<circle[^>]+>/', $mark, $dots );
		$this->assertCount( 4, $dots[0] );
		$this->assertStringContainsString( implode( '', $dots[0] ), $svg, 'The same mark in the menu.' );
	}

	public function test_the_connect_screen_links_to_the_terms_and_the_privacy_policy() {
		$html = get_echo( array( $this->admin, 'render_summary' ) );
		$this->assertStringContainsString( 'href="https://wp.metricet.com/terms/"', $html );
		$this->assertStringContainsString( 'href="https://wp.metricet.com/privacy/"', $html );
	}

	public function test_updates_come_only_from_metricet_and_match_their_checksum() {
		if ( ! class_exists( 'Metricet_Updater' ) ) {
			$this->markTestSkipped( 'Not in this build.' );
		}
		$this->assertTrue( Metricet_Updater::same_server( 'https://metricet.test/m.zip' ) );
		$this->assertFalse( Metricet_Updater::same_server( 'http://metricet.test/m.zip' ) );
		$this->assertFalse( Metricet_Updater::same_server( 'https://metricet.test@evil.example/m.zip' ) );

		$package = 'https://metricet.test/m.zip';
		set_site_transient(
			Metricet_Updater::CACHE,
			array(
				'version' => '9.9.9',
				'package' => $package,
				'sha256'  => hash( 'sha256', 'the real zip' ),
			)
		);
		$this->answers = array( 'm.zip' => array( 200, 'another zip' ) );
		$result        = ( new Metricet_Updater() )->verified_download( false, $package );
		$this->assertSame( 'metricet_bad_package', $result->get_error_code() );
	}

	public function test_update_notice_only_on_our_pages_and_for_those_who_can_update() {
		if ( ! class_exists( 'Metricet_Updater' ) ) {
			$this->markTestSkipped( 'Not in this build.' );
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		set_site_transient(
			Metricet_Updater::CACHE,
			array(
				'version'      => '9.9.9',
				'package'      => 'https://metricet.test/m.zip',
				'requires'     => '6.0',
				'requires_php' => '7.4',
				'tested'       => '6.9',
				'released'     => '2026-12-21',
				'changelog'    => array( 'en' => array( '<script>new' ) ),
			)
		);
		$offer = array( Metricet_Updater::plugin_file() => (object) array( 'new_version' => '9.9.9' ) );
		set_site_transient( 'update_plugins', (object) array( 'response' => $offer ) );

		$shown = function ( $user, $screen ) {
			wp_set_current_user( $user );
			set_current_screen( $screen );
			return get_echo( array( new Metricet_Updater(), 'notice' ) );
		};
		$ours  = $shown( $admin, 'toplevel_page_metricet' );
		$this->assertStringContainsString( '9.9.9', $ours );
		$this->assertStringContainsString( '&lt;script&gt;new', $ours );
		$details = ( new Metricet_Updater() )->details( false, 'plugin_information', (object) array( 'slug' => 'metricet' ) );
		$this->assertSame( 'https://wp.metricet.com/', $details->homepage );
		$this->assertSame( '', $shown( $admin, 'dashboard' ) );
		$this->assertSame( '', $shown( self::factory()->user->create( array( 'role' => 'editor' ) ), 'toplevel_page_metricet' ) );
	}
}
