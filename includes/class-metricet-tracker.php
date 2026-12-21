<?php
/**
 * Adds the Metricet tracker to every front-end page from wp_head, so a theme
 * change or update can no longer remove it.
 *
 * The snippet is built here from the Matomo address and site id (the same
 * template Metricet's panel shows), not printed from a string the server
 * sent: the plugin never outputs remote code. Matomo's own tracker.js then
 * loads Metricet's events, heatmap and session-recording scripts by itself.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints the Metricet tracking code.
 */
class Metricet_Tracker {

	const SCRIPT_ID = 'metricet-tracker';

	/** Query flags page builders use for their editing preview. */
	const BUILDER_FLAGS = array( 'elementor-preview', 'fl_builder', 'et_fb', 'ct_builder', 'brizy-edit-iframe', 'vc_editable', 'tve', 'bricks' );

	/**
	 * Hooks into WordPress.
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'print_tracker' ), 20 );
		add_filter( 'wp_resource_hints', array( $this, 'resource_hints' ), 10, 2 );
	}

	/** Returns injected | off: what the plugin does with the tracker (reported to /health). */
	public static function mode() {
		if ( ! self::configured() ) {
			return 'off';
		}
		// An older copy (theme, another plugin) is doing the tracking until it is removed (WP-112).
		return Metricet_Health::manual_code_present() ? 'manual' : 'injected';
	}

	/** Connected, consented and with a Matomo site to send to. */
	public static function configured() {
		$c = Metricet_Options::connection();
		return Metricet_Options::is_connected()
			&& Metricet_Options::settings()['tracking_enabled']
			&& ! empty( $c['matomo_url'] )
			&& ! empty( $c['matomo_site_id'] )
			// A copy on another address (staging, local) sends nothing (WP-97).
			&& ! Metricet_Options::address_changed();
	}

	/** Should this request get the tracker? */
	public static function should_track() {
		if ( ! self::configured() || is_admin() || is_feed() || is_robots() || is_trackback() ) {
			return false;
		}
		// Never two copies of the code on a page: each visit would count twice (WP-112).
		if ( Metricet_Health::manual_code_present() ) {
			return false;
		}
		if ( is_preview() || is_customize_preview() ) {
			return false;
		}
		foreach ( self::BUILDER_FLAGS as $flag ) {
			if ( isset( $_GET[ $flag ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only presence check.
				return false;
			}
		}
		if ( is_user_logged_in() ) {
			$roles = (array) wp_get_current_user()->roles;
			if ( array_intersect( $roles, Metricet_Options::settings()['excluded_roles'] ) ) {
				return false;
			}
		}
		/**
		 * Last word on whether this page view is tracked.
		 *
		 * @param bool $track
		 */
		return (bool) apply_filters( 'metricet_should_track', true );
	}

	/**
	 * The _paq commands, in order. Other parts of the plugin (WooCommerce)
	 * add theirs through the metricet_tracker_commands filter; they go
	 * before trackPageView so they ride on the same request.
	 *
	 * @return array<int, array>
	 */
	public static function commands() {
		$extra = (array) apply_filters( 'metricet_tracker_commands', array() );
		// WP-94: a logged-in user as a hash made on this host; never the id, name or e-mail.
		$user = Metricet_Identity::current();

		return array_merge(
			// Nothing is loaded or sent and no cookie is set until Metricet_Privacy::consent_script() says yes.
			Metricet_Privacy::has_consent_api() ? array( array( 'requireConsent' ) ) : array(),
			'' !== $user ? array( array( 'setUserId', $user ) ) : array(),
			array_values( array_filter( $extra, 'is_array' ) ),
			array(
				// ?key= opens an order (name, address) or resets a password: not in a page address, nor in a referrer.
				array( 'setExcludedQueryParams', array( 'key' ) ),
				array( 'trackPageView' ),
				array( 'enableLinkTracking' ),
				array( 'alwaysUseSendBeacon' ),
				array( 'setRequestMethod', 'POST' ),
				array( 'enableHeartBeatTimer', 15 ),
			)
		);
	}

	/** The tracker JavaScript, from config only; values are JSON-encoded. */
	public static function script() {
		$c    = Metricet_Options::connection();
		$base = trailingslashit( esc_url_raw( $c['matomo_url'] ) );
		$js   = "var _paq = window._paq = window._paq || [];\n";
		foreach ( self::commands() as $command ) {
			$js .= '_paq.push(' . wp_json_encode( array_values( $command ), JSON_HEX_TAG ) . ");\n";
		}
		$load = '(function(){var u=' . wp_json_encode( $base, JSON_HEX_TAG ) . ";\n"
			. "_paq.push(['setTrackerUrl', u+'matomo.php']);\n"
			. '_paq.push([\'setSiteId\', ' . wp_json_encode( (string) (int) $c['matomo_site_id'] ) . "]);\n"
			. "var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0];\n"
			. "g.async=true; g.defer=true; g.src=u+'matomo.js'; s.parentNode.insertBefore(g,s);})();";

		return $js . ( Metricet_Privacy::has_consent_api() ? Metricet_Privacy::consent_script( $load ) : $load );
	}

	/**
	 * Prints the tracker in the page head, once.
	 */
	public function print_tracker() {
		if ( ! self::should_track() ) {
			return;
		}

		echo "\n<!-- Metricet -->\n";
		// Attributes keep cache/optimizer plugins from moving, merging or delaying it (see Metricet_Compat).
		wp_print_inline_script_tag(
			self::script(),
			array(
				'id'                      => self::SCRIPT_ID,
				'data-no-optimize'        => '1',
				'data-no-defer'           => '1',
				'data-no-minify'          => '1',
				'data-cfasync'            => 'false',
				'data-pagespeed-no-defer' => '',
			)
		);
		echo "<!-- End Metricet -->\n";
	}

	/**
	 * Adds dns-prefetch / preconnect for the Matomo host, the same hints the panel snippet has.
	 *
	 * @param array  $urls     URLs to hint.
	 * @param string $relation Kind of hint, such as dns-prefetch.
	 */
	public function resource_hints( $urls, $relation ) {
		if ( ! in_array( $relation, array( 'dns-prefetch', 'preconnect' ), true ) || ! self::should_track() ) {
			return $urls;
		}
		$host = wp_parse_url( Metricet_Options::connection()['matomo_url'], PHP_URL_HOST );
		if ( $host ) {
			$urls[] = 'preconnect' === $relation ? array(
				'href' => '//' . $host,
				'crossorigin',
			) : '//' . $host;
		}
		return $urls;
	}
}
