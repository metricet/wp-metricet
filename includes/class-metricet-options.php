<?php
/**
 * Everything the plugin stores, in two options.
 *
 * - metricet_connection: what Metricet returned when the site was connected
 *   (the plugin key is here and never leaves the server).
 * - metricet_settings: the admin's choices.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Everything the plugin keeps in wp_options.
 */
class Metricet_Options {

	const CONNECTION = 'metricet_connection';
	const SETTINGS   = 'metricet_settings';

	/** Transients used as caches; all start with this prefix (uninstall clears them). */
	const CACHE_PREFIX = 'metricet_cache_';

	/**
	 * The saved connection.
	 *
	 * @return array{plugin_key?: string, site_id?: int, matomo_site_id?: int, site_token?: string, tracking_code?: string, matomo_url?: string, connected_at?: int, status?: string, home?: string}
	 */
	public static function connection() {
		$value = get_option( self::CONNECTION, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Is there a connection with a working key?
	 */
	public static function is_connected() {
		$c = self::connection();
		return ! empty( $c['plugin_key'] ) && ( isset( $c['status'] ) ? 'connected' === $c['status'] : true );
	}

	/** Connected once, then the key stopped working (revoked in the Metricet panel). */
	public static function is_disconnected_remotely() {
		$c = self::connection();
		return ! empty( $c['plugin_key'] ) && isset( $c['status'] ) && 'disconnected' === $c['status'];
	}

	/**
	 * The saved plugin key, or an empty string.
	 */
	public static function plugin_key() {
		$c = self::connection();
		return isset( $c['plugin_key'] ) ? (string) $c['plugin_key'] : '';
	}

	/**
	 * Saves the data Metricet returns from connect/exchange or bootstrap.
	 *
	 * @param array  $data Response body.
	 * @param string $key  The plugin key (exchange returns it; bootstrap does not).
	 */
	public static function save_connection( array $data, $key ) {
		update_option(
			self::CONNECTION,
			array(
				'plugin_key'     => (string) $key,
				'site_id'        => isset( $data['site_id'] ) ? (int) $data['site_id'] : 0,
				'matomo_site_id' => isset( $data['matomo_site_id'] ) ? (int) $data['matomo_site_id'] : 0,
				'site_token'     => isset( $data['site_token'] ) ? (string) $data['site_token'] : '',
				'tracking_code'  => isset( $data['tracking_code'] ) ? (string) $data['tracking_code'] : '',
				'matomo_url'     => isset( $data['matomo_url'] ) ? esc_url_raw( (string) $data['matomo_url'] ) : '',
				'connected_at'   => time(),
				'status'         => 'connected',
				'home'           => self::address_key( home_url( '/' ) ),
			),
			true // autoloaded: every front-end page reads it for the tracker.
		);
		self::flush_cache();
	}

	/**
	 * The site address as compared for WP-97: host without "www." plus the
	 * path of a subdirectory install; scheme does not matter.
	 *
	 * @param string $url Home URL.
	 * @return string e.g. "shop.ir" or "shop.ir/blog".
	 */
	public static function address_key( $url ) {
		$parts = wp_parse_url( (string) $url );
		$host  = strtolower( isset( $parts['host'] ) ? $parts['host'] : '' );
		$host  = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		$path  = isset( $parts['path'] ) ? trim( $parts['path'], '/' ) : '';
		return '' === $path ? $host : $host . '/' . $path;
	}

	/** The address this connection was made on; '' for connections older than WP-97. */
	public static function connected_address() {
		$c = self::connection();
		return isset( $c['home'] ) ? (string) $c['home'] : '';
	}

	/**
	 * Has the site moved to another address since connecting, e.g. a copy on a
	 * staging or local domain (WP-97)? Then nothing is sent until an admin
	 * says which it is, so a copy's visits and orders never land in the real
	 * site's numbers. Connections from before WP-97 adopt the current address.
	 */
	public static function address_changed() {
		if ( ! self::is_connected() ) {
			return false;
		}
		$saved = self::connected_address();
		$now   = self::address_key( home_url( '/' ) );
		if ( '' === $saved ) {
			self::accept_address();
			return false;
		}
		return $saved !== $now;
	}

	/** "This is the real site now": the current address becomes the connected one. */
	public static function accept_address() {
		$c = self::connection();
		if ( $c ) {
			$c['home'] = self::address_key( home_url( '/' ) );
			update_option( self::CONNECTION, $c, true );
		}
	}

	/**
	 * Metricet refused the key: keep the connection but stop using it.
	 */
	public static function mark_disconnected() {
		$c = self::connection();
		if ( $c ) {
			$c['status'] = 'disconnected';
			update_option( self::CONNECTION, $c, true );
		}
		self::flush_cache();
	}

	/**
	 * Deletes the connection and the cached answers.
	 */
	public static function forget_connection() {
		delete_option( self::CONNECTION );
		self::flush_cache();
	}

	/**
	 * The settings, with defaults filled in.
	 *
	 * @return array{tracking_enabled: bool, excluded_roles: string[], viewer_roles: string[], currency_unit: string}
	 */
	public static function settings() {
		$defaults = array(
			// Off until the admin agrees (wordpress.org guideline 7: no tracking without consent).
			'tracking_enabled' => false,
			'excluded_roles'   => array( 'administrator' ),
			// Who may see the widget and pages besides administrators.
			'viewer_roles'     => array(),
			// WooCommerce unit: worked out from the store, or picked by the admin (Metricet_Currency).
			'currency_unit'    => 'auto',
		);
		$value = get_option( self::SETTINGS, array() );
		$value = is_array( $value ) ? array_merge( $defaults, $value ) : $defaults;

		$value['tracking_enabled'] = (bool) $value['tracking_enabled'];
		$value['excluded_roles']   = array_values( array_filter( array_map( 'sanitize_key', (array) $value['excluded_roles'] ) ) );
		$value['viewer_roles']     = array_values( array_filter( array_map( 'sanitize_key', (array) $value['viewer_roles'] ) ) );
		$value['currency_unit']    = in_array( $value['currency_unit'], array( 'auto', 'IRR', 'IRT', 'IRHR', 'IRHT' ), true ) ? $value['currency_unit'] : 'auto';

		return $value;
	}

	/**
	 * Saves some settings and keeps the others.
	 *
	 * @param array $changes Settings to change.
	 */
	public static function update_settings( array $changes ) {
		update_option( self::SETTINGS, array_merge( self::settings(), $changes ), true );
	}

	/**
	 * Deletes the cached answers of Metricet.
	 */
	public static function flush_cache() {
		foreach ( array( 'status', 'summary_today', 'summary_7d', 'summary_30d', 'health' ) as $name ) {
			foreach ( array( '', '_fa', '_en' ) as $lang ) {
				delete_transient( self::CACHE_PREFIX . $name . $lang );
				delete_transient( self::CACHE_PREFIX . $name . $lang . '_stale' );
			}
		}
	}

	/**
	 * Language of the current wp-admin user, as Metricet answers it (WP-110):
	 * "fa" for a Persian admin, "en" for anything else.
	 */
	public static function admin_lang() {
		return 0 === strpos( self::admin_locale(), 'fa' ) ? 'fa' : 'en';
	}

	/** The current wp-admin user's locale, e.g. fa_IR or en_US. */
	public static function admin_locale() {
		if ( function_exists( 'get_user_locale' ) ) {
			return (string) get_user_locale();
		}
		return function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
	}

	/**
	 * Transient key of a cached Metricet answer; per language, since the texts in it are.
	 *
	 * @param string $name Name of the cached answer.
	 */
	public static function cache_key( $name ) {
		return self::CACHE_PREFIX . $name . '_' . self::admin_lang();
	}

	/** May the current user see Metricet numbers? Administrators always; others by role. */
	public static function current_user_can_view() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$user = wp_get_current_user();
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		return (bool) array_intersect( (array) $user->roles, self::settings()['viewer_roles'] );
	}
}
