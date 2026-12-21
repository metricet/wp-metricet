<?php
/**
 * Server-to-server calls to the Metricet API (/api/wp/v1/*).
 *
 * The plugin key goes in the Authorization header and is never printed into
 * a page or sent to a browser. Calls time out fast so a slow Metricet never
 * slows wp-admin; GET results are cached and the last good value is kept as a
 * fallback.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calls to the Metricet API, from this server only.
 */
class Metricet_Api_Client {

	const TIMEOUT = 5;

	/**
	 * The summary asks Matomo for several reports; for a big site whose
	 * reports are not built yet that can take longer (e2e test, 2026-11-24).
	 * It is fetched by admin-ajax, so a longer wait never blocks a page.
	 */
	const SUMMARY_TIMEOUT = 15;

	/** Cache lifetimes in seconds. */
	const TTL = array(
		'status'  => 300,
		'summary' => 300,
		'health'  => 3600,
	);

	/** How long a "last good" copy is kept to fall back on. */
	const STALE_TTL = 604800; // 7 days

	/**
	 * Override for tests.
	 *
	 * @var string|null Override for tests.
	 */
	private $key;

	/**
	 * Uses the saved key unless one is given.
	 *
	 * @param string|null $key Plugin key; null for the saved one.
	 */
	public function __construct( $key = null ) {
		$this->key = $key;
	}

	/**
	 * Address of Metricet, without a slash at the end.
	 */
	public static function base() {
		return untrailingslashit( (string) METRICET_API_BASE );
	}

	/**
	 * Full URL of an API path.
	 *
	 * @param string $path API path.
	 */
	public static function url( $path ) {
		return self::base() . '/' . ltrim( $path, '/' );
	}

	/** This site's dashboard in the Metricet panel. */
	public static function panel_url() {
		$c = Metricet_Options::connection();
		return self::url( empty( $c['site_id'] ) ? 'panel/dashboard' : 'panel/matomo/dashboard?site_id=' . (int) $c['site_id'] );
	}

	/**
	 * GET /status, cached.
	 *
	 * @param bool $fresh Skip the cache (after a purchase).
	 * @return array|WP_Error
	 */
	public function status( $fresh = false ) {
		return $this->cached_get( 'status', 'api/wp/v1/status', array(), self::TTL['status'], $fresh );
	}

	/**
	 * GET /summary, cached.
	 *
	 * @param string $range today | 7d | 30d, or (premium) 90d | custom.
	 * @param bool   $fresh Skip this site's cached copy.
	 * @param string $from  custom: first day, YYYY-MM-DD.
	 * @param string $to    custom: last day, YYYY-MM-DD.
	 * @param bool   $force Ask Metricet to skip its caches too (WP-106, "Refresh").
	 * @return array|WP_Error
	 */
	public function summary( $range = '7d', $fresh = false, $from = '', $to = '', $force = false ) {
		$range = in_array( $range, array( 'today', '7d', '30d', '90d', 'custom' ), true ) ? $range : '7d';
		$query = array( 'range' => $range );
		$name  = 'summary_' . $range;
		if ( 'custom' === $range ) {
			if ( ! self::is_day( $from ) || ! self::is_day( $to ) ) {
				return new WP_Error( 'metricet_invalid_dates', __( 'Choose a start and an end date.', 'metricet' ) );
			}
			$query += array(
				'from' => $from,
				'to'   => $to,
			);
			$name  .= '_' . str_replace( '-', '', $from . $to );
		}
		if ( $force ) {
			$query['force'] = '1';
			$fresh          = true;
		}
		return $this->cached_get( $name, 'api/wp/v1/summary', $query, self::TTL['summary'], $fresh, array(), self::SUMMARY_TIMEOUT );
	}

	/**
	 * YYYY-MM-DD and a real date.
	 *
	 * @param mixed $value Date to check.
	 */
	public static function is_day( $value ) {
		return is_string( $value ) && (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * GET /health with what the plugin does with the tracker.
	 *
	 * @param string $tracker   injected | manual | off.
	 * @param bool   $duplicate Snippet seen twice on the home page.
	 * @param bool   $fresh     Skip the cached answer.
	 * @return array|WP_Error
	 */
	public function health( $tracker, $duplicate, $fresh = false ) {
		$headers = array(
			'X-Metricet-Tracker'   => $tracker,
			'X-Metricet-Duplicate' => $duplicate ? '1' : '0',
		);
		return $this->cached_get( 'health', 'api/wp/v1/health', array(), self::TTL['health'], $fresh, $headers );
	}

	/**
	 * Does the key still work?
	 *
	 * @return array|WP_Error
	 */
	public function ping() {
		return $this->request( 'GET', 'api/wp/v1/ping' );
	}

	/**
	 * Site, plan and tracking code of the key.
	 *
	 * @return array|WP_Error
	 */
	public function bootstrap() {
		return $this->request( 'GET', 'api/wp/v1/bootstrap', array( 'wp_site_url' => home_url() ) );
	}

	/**
	 * One-time ticket for the panel frame.
	 *
	 * @param string $page         Panel page to open.
	 * @param string $wp_user_hash Hash of the WordPress user.
	 * @return array|WP_Error
	 */
	public function embed_token( $page, $wp_user_hash ) {
		return $this->request(
			'POST',
			'api/wp/v1/embed-token',
			array(
				'page'         => $page,
				'wp_user_hash' => $wp_user_hash,
			)
		);
	}

	/**
	 * Saves site settings at Metricet.
	 *
	 * @param array $changes Settings to change.
	 * @return array|WP_Error
	 */
	public function settings( array $changes ) {
		$result = $this->request( 'POST', 'api/wp/v1/settings', $changes );
		if ( ! is_wp_error( $result ) ) {
			Metricet_Options::flush_cache();
		}
		return $result;
	}

	/**
	 * Tells Metricet to stop accepting the key.
	 *
	 * @return array|WP_Error
	 */
	public function disconnect() {
		return $this->request( 'POST', 'api/wp/v1/disconnect' );
	}

	/**
	 * Trades the connect code for a key. No key yet, so no Authorization.
	 *
	 * @param string $code     Connect code from Metricet.
	 * @param string $verifier PKCE verifier kept on this site.
	 * @return array|WP_Error
	 */
	public static function exchange( $code, $verifier ) {
		$client = new self( '' );
		return $client->request(
			'POST',
			'api/wp/v1/connect/exchange',
			array(
				'code'          => $code,
				'code_verifier' => $verifier,
			),
			array(),
			false
		);
	}

	/** How long an answer with nothing in it yet is kept (WP-104). */
	const EMPTY_TTL = 60;

	/**
	 * A summary with no visits, or a health check still waiting for the first
	 * visit, is kept only a minute: right after connecting, the first visit
	 * must show up quickly, not after the usual lifetime of a cached zero.
	 *
	 * @param string $name   Cache name (status, summary_7d, health).
	 * @param array  $result Metricet's answer.
	 * @param int    $ttl    Usual lifetime.
	 * @return int
	 */
	public static function ttl_for( $name, array $result, $ttl ) {
		$no_visits = 0 === strpos( $name, 'summary' ) && empty( $result['totals']['visits'] );
		$waiting   = 'health' === $name && isset( $result['state'] ) && in_array( $result['state'], array( 'no_data_yet', 'unknown' ), true );

		return ( $no_visits || $waiting ) ? min( $ttl, self::EMPTY_TTL ) : $ttl;
	}

	/**
	 * GET with the answer kept in a transient.
	 *
	 * @param string   $name    Name of the cached answer.
	 * @param string   $path    API path.
	 * @param array    $query   Query parameters.
	 * @param int      $ttl     Seconds to keep the answer.
	 * @param bool     $fresh   Skip the cached answer.
	 * @param array    $headers Extra request headers.
	 * @param int|null $timeout Seconds to wait; null for the default.
	 * @return array|WP_Error
	 */
	private function cached_get( $name, $path, array $query, $ttl, $fresh, array $headers = array(), $timeout = null ) {
		$cache_key = Metricet_Options::cache_key( $name );
		if ( ! $fresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$result = $this->request( 'GET', $path, $query, $headers, true, $timeout );
		if ( ! is_wp_error( $result ) ) {
			set_transient( $cache_key, $result, self::ttl_for( $name, $result, $ttl ) );
			set_transient( $cache_key . '_stale', $result, self::STALE_TTL );
			return $result;
		}

		// Metricet down or slow: the last good copy, flagged, beats an empty widget.
		$stale = get_transient( $cache_key . '_stale' );
		if ( is_array( $stale ) && in_array( $result->get_error_code(), array( 'metricet_unavailable', 'metricet_rate_limited' ), true ) ) {
			$stale['stale'] = true;
			return $stale;
		}

		return $result;
	}

	/**
	 * One HTTP call. Maps Metricet's error answers to WP_Error codes:
	 * metricet_invalid_key, metricet_premium_required, metricet_rate_limited,
	 * metricet_unavailable, metricet_bad_request.
	 *
	 * @param string   $method  HTTP method.
	 * @param string   $path    API path.
	 * @param array    $data    Query (GET) or JSON body.
	 * @param array    $headers Extra request headers.
	 * @param bool     $auth    Send the plugin key.
	 * @param int|null $timeout Seconds to wait; null for the default.
	 * @return array|WP_Error
	 */
	public function request( $method, $path, array $data = array(), array $headers = array(), $auth = true, $timeout = null ) {
		$key = null === $this->key ? Metricet_Options::plugin_key() : $this->key;
		if ( $auth && '' === $key ) {
			return new WP_Error( 'metricet_not_connected', __( 'This site is not connected to Metricet yet.', 'metricet' ) );
		}

		global $wp_version;
		$headers = array_merge(
			array(
				'Accept'                    => 'application/json',
				'X-Metricet-Plugin-Version' => METRICET_VERSION,
				'X-WP-Version'              => (string) $wp_version,
				'X-PHP-Version'             => PHP_VERSION,
				// WP-110: Metricet answers its texts in the admin's language.
				'X-Metricet-Locale'         => Metricet_Options::admin_locale(),
			),
			defined( 'WC_VERSION' ) ? array( 'X-Woo-Version' => (string) WC_VERSION ) : array(),
			$auth ? array( 'Authorization' => 'Bearer ' . $key ) : array(),
			$headers
		);

		$url  = self::url( $path );
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout ? (int) $timeout : self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers,
			'user-agent'  => 'Metricet-WordPress/' . METRICET_VERSION,
		);
		if ( 'GET' === $method ) {
			$url = $data ? add_query_arg( array_map( 'rawurlencode', $data ), $url ) : $url;
		} else {
			$args['body'] = $data;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'metricet_unavailable', __( 'Metricet could not be reached. Please try again in a few minutes.', 'metricet' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();

		if ( $code >= 200 && $code < 300 ) {
			return $body;
		}

		$error = isset( $body['error'] ) ? (string) $body['error'] : '';
		if ( 401 === $code && $auth ) {
			// The key was revoked in the Metricet panel, or the site was deleted.
			Metricet_Options::mark_disconnected();
			return new WP_Error( 'metricet_invalid_key', __( 'This site was disconnected from Metricet. Please connect again.', 'metricet' ) );
		}
		if ( 403 === $code && 'not_enabled' === $error ) {
			return new WP_Error( 'metricet_not_enabled', __( 'The WordPress plugin is not open for your Metricet account yet. Contact Metricet to try it.', 'metricet' ) );
		}
		if ( 409 === $code && 'site_mismatch' === $error ) {
			return new WP_Error(
				'metricet_site_mismatch',
				/* translators: %s: the domain the key belongs to */
				sprintf( __( 'This key belongs to another site (%s). Make a key for this site in the Metricet panel, or use "Connect to Metricet".', 'metricet' ), isset( $body['site_host'] ) ? sanitize_text_field( (string) $body['site_host'] ) : '' )
			);
		}
		if ( 403 === $code && 'premium_required' === $error ) {
			return new WP_Error( 'metricet_premium_required', __( 'This needs a Metricet premium plan.', 'metricet' ) );
		}
		if ( 429 === $code ) {
			return new WP_Error( 'metricet_rate_limited', __( 'Too many requests to Metricet. Please wait a minute.', 'metricet' ) );
		}
		if ( $code >= 500 || 0 === $code ) {
			return new WP_Error( 'metricet_unavailable', __( 'Metricet could not be reached. Please try again in a few minutes.', 'metricet' ) );
		}

		return new WP_Error(
			'metricet_bad_request',
			__( 'Metricet did not accept the request.', 'metricet' ),
			array(
				'status' => $code,
				'error'  => $error,
			)
		);
	}
}
