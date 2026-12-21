<?php
/**
 * Updates for copies installed from a Metricet server (WP-65).
 *
 * WordPress itself only checks wordpress.org. The "Update URI" header in
 * metricet.php keeps wordpress.org out of it (no other plugin called
 * "metricet" can ever be offered as our update) and makes WordPress ask
 * this class instead, through update_plugins_{hostname}. From there on
 * WordPress does everything the usual way: the "new version available"
 * row on the plugins screen, Dashboard → Updates, the update button and
 * automatic updates when the site owner turned them on.
 *
 * The answer comes from the server this copy connects to (Metricet_Server),
 * so a staging copy updates from staging. Before installing, the zip's
 * sha256 is checked against what that server said.
 *
 * The wordpress.org build leaves this file out (bin/build-zip.sh --target=wporg):
 * there, wordpress.org itself delivers updates.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks Metricet for a newer release and hands it to WordPress.
 */
class Metricet_Updater {

	/** The hostname in the "Update URI" header; WordPress builds the filter name from it. */
	const UPDATE_HOST = 'www.metricet.com';

	/** Our own cache of the last answer, so the plugins screen never waits on Metricet. */
	const CACHE = 'metricet_update_info';

	/** Seconds. WordPress checks every 12 hours; a failed check is retried sooner. */
	const TTL       = 21600;
	const ERROR_TTL = 1800;

	/**
	 * Hooks into the WordPress update system.
	 */
	public function register() {
		add_filter( 'update_plugins_' . self::UPDATE_HOST, array( $this, 'offer' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'verified_download' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'forget' ), 10, 0 );
		add_action( 'admin_notices', array( $this, 'notice' ), 11 ); // After Metricet_Admin's own.
	}

	/** The main file as WordPress names it, e.g. "metricet/metricet.php". */
	public static function plugin_file() {
		return plugin_basename( METRICET_FILE );
	}

	/**
	 * The latest release, from cache or Metricet; null when Metricet has none
	 * for this copy (not open for the account yet, unreachable…).
	 *
	 * @param bool $fresh Skip the cache ("Check again" on Dashboard → Updates).
	 * @return array|null
	 */
	public static function latest( $fresh = false ) {
		$cached = get_site_transient( self::CACHE );
		if ( ! $fresh && is_array( $cached ) ) {
			return empty( $cached['version'] ) ? null : $cached;
		}

		$key    = Metricet_Options::plugin_key();
		$result = ( new Metricet_Api_Client() )->request(
			'GET',
			'api/wp/v1/update',
			array( 'v' => METRICET_VERSION ),
			'' !== $key ? array( 'Authorization' => 'Bearer ' . $key ) : array(),
			false
		);

		$info = is_wp_error( $result ) ? null : self::clean( $result );
		set_site_transient( self::CACHE, $info ? $info : array(), $info ? self::TTL : self::ERROR_TTL );

		return $info;
	}

	/**
	 * Only what we use, checked: a version string, and a package link on the
	 * very server this copy talks to, over the same scheme.
	 *
	 * @param array $data Metricet's answer.
	 * @return array|null
	 */
	public static function clean( array $data ) {
		$version = isset( $data['version'] ) ? (string) $data['version'] : '';
		$package = isset( $data['package'] ) ? (string) $data['package'] : '';
		$sha256  = isset( $data['sha256'] ) ? strtolower( (string) $data['sha256'] ) : '';
		if ( ! preg_match( '/^\d+\.\d+(\.\d+)?$/', $version ) || ! preg_match( '/^[0-9a-f]{64}$/', $sha256 ) || ! self::same_server( $package ) ) {
			return null;
		}

		$log = array();
		foreach ( array( 'en', 'fa' ) as $lang ) {
			$items        = isset( $data['changelog'][ $lang ] ) && is_array( $data['changelog'][ $lang ] ) ? $data['changelog'][ $lang ] : array();
			$log[ $lang ] = array_slice( array_map( 'sanitize_text_field', array_map( 'strval', $items ) ), 0, 30 );
		}

		return array(
			'version'      => $version,
			'package'      => $package,
			'sha256'       => $sha256,
			'requires'     => isset( $data['requires'] ) ? sanitize_text_field( (string) $data['requires'] ) : '',
			'tested'       => isset( $data['tested'] ) ? sanitize_text_field( (string) $data['tested'] ) : '',
			'requires_php' => isset( $data['requires_php'] ) ? sanitize_text_field( (string) $data['requires_php'] ) : '',
			'released'     => isset( $data['released'] ) ? sanitize_text_field( (string) $data['released'] ) : '',
			'changelog'    => $log,
		);
	}

	/**
	 * An URL on the scheme, host and port of Metricet_Api_Client::base(), nothing else.
	 *
	 * @param string $url URL to check.
	 */
	public static function same_server( $url ) {
		$want = wp_parse_url( Metricet_Api_Client::base() );
		$got  = wp_parse_url( (string) $url );
		if ( ! is_array( $want ) || ! is_array( $got ) || empty( $got['host'] ) || isset( $got['user'] ) ) {
			return false;
		}
		$want_scheme = isset( $want['scheme'] ) ? strtolower( $want['scheme'] ) : '';
		return isset( $got['scheme'] )
			&& strtolower( $got['scheme'] ) === $want_scheme
			&& ( 'https' === $want_scheme || 'http' === $want_scheme )
			&& strtolower( $got['host'] ) === strtolower( isset( $want['host'] ) ? $want['host'] : '' )
			&& ( isset( $got['port'] ) ? $got['port'] : null ) === ( isset( $want['port'] ) ? $want['port'] : null );
	}

	/** A newer release than this copy, or null. */
	public static function available() {
		$info = self::latest();
		return ( $info && version_compare( $info['version'], METRICET_VERSION, '>' ) ) ? $info : null;
	}

	/**
	 * Filter update_plugins_{hostname}: what WordPress puts in its update list.
	 *
	 * @param array|false $update      Another filter's answer.
	 * @param array       $plugin_data Header of the plugin being checked.
	 * @param string      $plugin_file Its basename.
	 * @return array|false
	 */
	public function offer( $update, $plugin_data, $plugin_file ) {
		if ( self::plugin_file() !== $plugin_file ) {
			return $update;
		}
		// "Check again" on Dashboard → Updates means now, not from our cache.
		$fresh = isset( $_GET['force-check'] ) && current_user_can( 'update_plugins' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, mirrors core.
		$info  = self::latest( $fresh );
		if ( ! $info ) {
			return $update;
		}

		// Same version → WordPress lists it as "up to date", which also keeps
		// the "Enable auto-updates" link working.
		return array(
			'id'           => self::plugin_file(),
			'slug'         => 'metricet',
			'plugin'       => self::plugin_file(),
			'version'      => $info['version'],
			'url'          => Metricet_Api_Client::base() . '/wordpress',
			'package'      => $info['package'],
			'requires'     => $info['requires'],
			'tested'       => $info['tested'],
			'requires_php' => $info['requires_php'],
			'icons'        => array( 'svg' => METRICET_URL . 'assets/icon.svg' ),
		);
	}

	/**
	 * Filter plugins_api: the "View version x details" window.
	 *
	 * @param false|object|array $result Another filter's answer.
	 * @param string             $action Such as plugin_information.
	 * @param object             $args   Has ->slug.
	 * @return false|object|array
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || 'metricet' !== $args->slug ) {
			return $result;
		}
		$info = self::latest();
		if ( ! $info ) {
			return $result;
		}

		return (object) array(
			'name'          => 'Metricet',
			'slug'          => 'metricet',
			'version'       => $info['version'],
			'author'        => '<a href="https://www.metricet.com">Metricet</a>',
			'homepage'      => Metricet_Api_Client::base() . '/wordpress',
			'requires'      => $info['requires'],
			'tested'        => $info['tested'],
			'requires_php'  => $info['requires_php'],
			'last_updated'  => $info['released'],
			'download_link' => $info['package'],
			'sections'      => array(
				'changelog' => self::changelog_html( $info ),
			),
		);
	}

	/**
	 * The changelog in the admin's language, as a list.
	 *
	 * @param array $info Update information from Metricet.
	 */
	public static function changelog_html( array $info ) {
		$items = self::changelog( $info );
		if ( ! $items ) {
			return '';
		}
		$html = '<h4>' . esc_html( $info['version'] ) . '</h4><ul>';
		foreach ( $items as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * The changelog lines in the admin's language.
	 *
	 * @param array $info Update information from Metricet.
	 * @return string[]
	 */
	public static function changelog( array $info ) {
		$fa  = 0 === strpos( (string) get_user_locale(), 'fa' );
		$log = $info['changelog'];
		return $fa && ! empty( $log['fa'] ) ? $log['fa'] : $log['en'];
	}

	/**
	 * Filter upgrader_pre_download: download our package ourselves and refuse it
	 * unless its sha256 is what Metricet announced. Other packages pass.
	 *
	 * @param bool|WP_Error|string $reply      Another filter's answer.
	 * @param string               $package    URL WordPress is about to fetch.
	 * @return bool|WP_Error|string File path, error, or $reply untouched.
	 */
	public function verified_download( $reply, $package ) {
		if ( false !== $reply ) {
			return $reply;
		}
		$info = get_site_transient( self::CACHE );
		if ( ! is_array( $info ) || empty( $info['package'] ) || $info['package'] !== $package ) {
			return $reply;
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = download_url( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! hash_equals( $info['sha256'], (string) hash_file( 'sha256', $file ) ) ) {
			wp_delete_file( $file );
			return new WP_Error( 'metricet_bad_package', __( 'The Metricet update did not match its checksum, so it was not installed. Try again later.', 'metricet' ) );
		}
		return $file;
	}

	/** After any update, ask again next time instead of trusting the old answer. */
	public function forget() {
		delete_site_transient( self::CACHE );
	}

	/**
	 * "Version x is out" on Metricet's own pages (WP-65), from the same list
	 * WordPress uses for the plugins screen, so the button here and the one
	 * there always agree. Nothing when up to date or the user cannot update.
	 */
	public function notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'metricet' ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$file    = self::plugin_file();
		$updates = get_site_transient( 'update_plugins' );
		if ( ! is_object( $updates ) || empty( $updates->response[ $file ] ) ) {
			return;
		}
		$offer   = (object) $updates->response[ $file ];
		$version = isset( $offer->new_version ) ? (string) $offer->new_version : '';
		if ( '' === $version || ! version_compare( $version, METRICET_VERSION, '>' ) ) {
			return;
		}

		$info  = self::latest();
		$items = ( $info && $info['version'] === $version ) ? array_slice( self::changelog( $info ), 0, 5 ) : array();
		$list  = '';
		foreach ( $items as $item ) {
			$list .= '<li>' . esc_html( $item ) . '</li>';
		}

		$auto = function_exists( 'wp_is_auto_update_enabled_for_type' ) && wp_is_auto_update_enabled_for_type( 'plugin' )
			&& in_array( $file, (array) get_site_option( 'auto_update_plugins', array() ), true );
		$url  = wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ) ), 'upgrade-plugin_' . $file );

		printf(
			'<div class="notice notice-info metricet-update"><p><strong>%1$s</strong> %2$s</p>%3$s<p><a class="button button-primary" href="%4$s">%5$s</a></p></div>',
			/* translators: 1: new version, 2: installed version */
			esc_html( sprintf( __( 'Metricet %1$s is available (you have %2$s).', 'metricet' ), $version, METRICET_VERSION ) ),
			esc_html( $auto ? __( 'Automatic updates are on, so WordPress will install it by itself within a few hours.', 'metricet' ) : __( 'Your settings and numbers stay as they are.', 'metricet' ) ),
			$list ? '<ul class="metricet-update-log">' . $list . '</ul>' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			esc_url( $url ),
			esc_html__( 'Update now', 'metricet' )
		);
	}
}
