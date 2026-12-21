<?php
/**
 * Is tracking working?
 *
 * Once a day (and on demand from the settings page) the plugin loads its own
 * home page as a visitor would and counts our Matomo snippet: twice means
 * the code was also pasted into the theme by hand, so every visit counts
 * twice. It then asks Metricet whether visits are actually arriving.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks that the tracker is on the site exactly once.
 */
class Metricet_Health {

	const CRON_HOOK = 'metricet_daily_health';
	const LOCAL     = 'metricet_health_local';

	/**
	 * Hooks the daily check.
	 */
	public function register() {
		add_action( self::CRON_HOOK, array( $this, 'daily' ) );
	}

	/**
	 * The daily check; the answer is cached for the settings page.
	 */
	public function daily() {
		$this->run( true );
	}

	/**
	 * Schedules the daily check.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Removes the daily check.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Counts our snippet in a page's HTML: setSiteId with this site's id,
	 * written by the plugin (JSON quotes) or pasted by hand (single quotes).
	 *
	 * @param string $html           HTML of a page.
	 * @param int    $matomo_site_id Id of this site in Matomo.
	 */
	public static function count_snippets( $html, $matomo_site_id ) {
		$id = preg_quote( (string) (int) $matomo_site_id, '/' );
		return (int) preg_match_all( '/setSiteId[\'"]\s*,\s*[\'"]' . $id . '[\'"]/', (string) $html );
	}

	/** Option (autoloaded, read on every page view): an older copy of the code is on the site. */
	const MANUAL = 'metricet_manual_code';

	/**
	 * The page without the plugin's own tracker, so only other copies are left.
	 *
	 * @param string $html HTML of a page.
	 */
	public static function without_own_tracker( $html ) {
		return (string) preg_replace( '#<script[^>]*\bid=["\']' . preg_quote( Metricet_Tracker::SCRIPT_ID, '#' ) . '["\'][^>]*>.*?</script>#is', '', (string) $html );
	}

	/**
	 * Copies of this site's Metricet code that the plugin did not print (theme, another plugin).
	 *
	 * @param string $html           HTML of a page.
	 * @param int    $matomo_site_id Id of this site in Matomo.
	 */
	public static function count_manual( $html, $matomo_site_id ) {
		return self::count_snippets( self::without_own_tracker( $html ), $matomo_site_id );
	}

	/**
	 * Metricet site ids in tracking code already on a page (WP-112), sent when
	 * connecting so Metricet can offer that very site. Only for Metricet's code.
	 *
	 * @param string $html HTML of a page.
	 * @return int[]
	 */
	public static function site_ids_on( $html ) {
		$html = self::without_own_tracker( $html );
		if ( false === stripos( $html, 'metricet' ) ) {
			return array();
		}
		preg_match_all( '/setSiteId[\'"]\s*,\s*[\'"]?(\d{1,9})/', $html, $m );
		return array_slice( array_values( array_unique( array_map( 'intval', $m[1] ) ) ), 0, 5 );
	}

	/**
	 * Metricet site ids in the code on the home page right now; empty if it cannot be read.
	 *
	 * @return int[]
	 */
	public static function home_page_site_ids() {
		$response = wp_remote_get(
			add_query_arg( 'metricet_check', time(), home_url( '/' ) ),
			array(
				'timeout'    => 6,
				'user-agent' => 'Metricet-WordPress-Health/' . METRICET_VERSION,
				'cookies'    => array(),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}
		return self::site_ids_on( wp_remote_retrieve_body( $response ) );
	}

	/** Is an older copy of the code still on the site (so the plugin holds its own back)? */
	public static function manual_code_present() {
		return (bool) get_option( self::MANUAL, false );
	}

	/** Reads the home page again and remembers whether an older copy is still there. */
	public static function refresh_local() {
		$local = self::check_home_page();
		update_option( self::LOCAL, $local, false );
		if ( $local['reachable'] ) {
			update_option( self::MANUAL, $local['manual'] > 0 ? 1 : 0, true );
		}
		return $local;
	}

	/**
	 * Local check, then Metricet's verdict.
	 *
	 * @param bool $fresh Skip the cached answer.
	 * @return array|WP_Error Metricet's health answer plus local findings.
	 */
	public function run( $fresh = true ) {
		if ( ! Metricet_Options::is_connected() ) {
			return new WP_Error( 'metricet_not_connected', __( 'This site is not connected to Metricet yet.', 'metricet' ) );
		}
		// A copy (staging, local) must not report "tracking is off" for the real site.
		if ( Metricet_Options::address_changed() ) {
			return new WP_Error( 'metricet_paused', __( 'Metricet has paused: this site is on a new address.', 'metricet' ) );
		}
		$local = self::refresh_local();

		$mode = Metricet_Tracker::mode();
		if ( 'off' === $mode && $local['found'] > 0 ) {
			$mode = 'manual'; // not ours, but someone put the code in the theme.
		}

		$result = ( new Metricet_Api_Client() )->health( $mode, $local['found'] > 1, $fresh );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $result + array( 'local' => $local );
	}

	/**
	 * Reads the home page as a visitor and counts the tracking codes.
	 *
	 * @return array{found: int, manual: int, checked_at: int, reachable: bool}
	 */
	public static function check_home_page() {
		$c        = Metricet_Options::connection();
		$response = wp_remote_get(
			add_query_arg( 'metricet_check', time(), home_url( '/' ) ),
			array(
				'timeout'    => 10,
				'user-agent' => 'Metricet-WordPress-Health/' . METRICET_VERSION,
				'cookies'    => array(), // As a logged-out visitor.
			)
		);

		$reachable = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
		$html      = $reachable ? wp_remote_retrieve_body( $response ) : '';
		$id        = isset( $c['matomo_site_id'] ) ? $c['matomo_site_id'] : 0;

		return array(
			'found'      => $reachable ? self::count_snippets( $html, $id ) : 0,
			'manual'     => $reachable ? self::count_manual( $html, $id ) : 0,
			'checked_at' => time(),
			'reachable'  => $reachable,
		);
	}

	/**
	 * What the last check of the home page found.
	 *
	 * @return array{found: int, manual: int, checked_at: int, reachable: bool}|null
	 */
	public static function last_local() {
		$value = get_option( self::LOCAL );
		return is_array( $value ) ? $value : null;
	}
}
