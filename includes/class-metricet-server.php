<?php
/**
 * Which Metricet server this copy of the plugin talks to.
 *
 * A zip downloaded from a Metricet server carries server.php, written by that
 * server at download time, so the plugin connects back to where it came from
 * (metricet.com → production, test.metricet.com → staging) without the site
 * owner doing anything. A copy without the file (e.g. from wordpress.org)
 * uses production. Developers can still override it with METRICET_API_BASE
 * in wp-config.php, which always wins.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the Metricet server address.
 */
class Metricet_Server {

	const DEFAULT_BASE = 'https://www.metricet.com';

	/**
	 * The server named in $file, or production when the file is missing or invalid.
	 *
	 * @param string $file Path to server.php.
	 * @return string Base URL without a trailing slash.
	 */
	public static function base_from_file( $file ) {
		if ( ! is_readable( $file ) ) {
			return self::DEFAULT_BASE;
		}
		$data = include $file;
		$url  = ( is_array( $data ) && isset( $data['api_base'] ) ) ? $data['api_base'] : null;

		return self::is_valid( $url ) ? rtrim( $url, '/' ) : self::DEFAULT_BASE;
	}

	/**
	 * An http(s) origin, optionally with a path; nothing that could smuggle
	 * credentials, a query or a fragment into the API URLs built from it.
	 *
	 * @param mixed $url Candidate base URL.
	 * @return bool
	 */
	public static function is_valid( $url ) {
		if ( ! is_string( $url ) || strlen( $url ) > 255 || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );

		return is_array( $parts )
			&& isset( $parts['scheme'], $parts['host'] )
			&& in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['query'] )
			&& ! isset( $parts['fragment'] );
	}
}
