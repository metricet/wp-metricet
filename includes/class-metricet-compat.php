<?php
/**
 * Keeps cache and optimisation plugins from combining, delaying or minifying
 * the tracker (wordpress-plugin/docs/wordpress-plugin.md §9.3). A delayed tracker misses
 * every visitor who leaves before interacting, which looks like "Metricet
 * shows almost no visits".
 *
 * The script tag also carries data-no-optimize / data-no-defer /
 * data-cfasync (Metricet_Tracker); these filters cover plugins that only
 * look at their own exclusion lists. The tracker is async, so excluding it
 * costs nothing in page speed.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

class Metricet_Compat {

	/** Strings that identify the tracker in inline and external script lists. */
	const PATTERNS = array( 'metricet-tracker', 'matomo.js', '_paq' );

	public function register() {
		// WP Rocket.
		add_filter( 'rocket_exclude_js', array( $this, 'add_patterns' ) );
		add_filter( 'rocket_exclude_inline_js', array( $this, 'add_patterns' ) );
		add_filter( 'rocket_delay_js_exclusions', array( $this, 'add_patterns' ) );
		add_filter( 'rocket_exclude_defer_js', array( $this, 'add_patterns' ) );
		// LiteSpeed Cache.
		add_filter( 'litespeed_optimize_js_excludes', array( $this, 'add_patterns' ) );
		add_filter( 'litespeed_optm_js_defer_exc', array( $this, 'add_patterns' ) );
		add_filter( 'litespeed_optm_gm_js_exc', array( $this, 'add_patterns' ) );
		// Autoptimize (comma-separated string).
		add_filter( 'autoptimize_filter_js_exclude', array( $this, 'add_patterns_csv' ) );
		// SiteGround Optimizer.
		add_filter( 'sgo_javascript_combine_excluded_inline_content', array( $this, 'add_patterns' ) );
		add_filter( 'sgo_js_async_exclude', array( $this, 'add_patterns' ) );
		add_filter( 'sgo_js_minify_exclude', array( $this, 'add_patterns' ) );
		// W3 Total Cache.
		add_filter( 'w3tc_minify_js_do_tag_minification', array( $this, 'w3tc_skip' ), 10, 3 );
		// Perfmatters.
		add_filter( 'perfmatters_delay_js_exclusions', array( $this, 'add_patterns' ) );
	}

	/**
	 * @param mixed $patterns Array of exclusion patterns.
	 * @return array
	 */
	public function add_patterns( $patterns ) {
		$patterns = is_array( $patterns ) ? $patterns : ( $patterns ? array( $patterns ) : array() );
		return array_values( array_unique( array_merge( $patterns, self::PATTERNS ) ) );
	}

	/**
	 * @param mixed $csv Comma-separated exclusion string.
	 * @return string
	 */
	public function add_patterns_csv( $csv ) {
		$items = array_filter( array_map( 'trim', explode( ',', (string) $csv ) ) );
		return implode( ', ', array_unique( array_merge( $items, self::PATTERNS ) ) );
	}

	/**
	 * Clears the page cache of whichever cache plugin is installed (WP-98),
	 * after the tracker is turned on or off, so cached pages do not keep the
	 * old HTML for hours. Each call only happens if that plugin is active.
	 *
	 * @return string[] Names of the caches cleared.
	 */
	public static function purge_page_caches() {
		$done  = array();
		$calls = array(
			'WP Rocket'        => function () {
				return function_exists( 'rocket_clean_domain' ) ? ( rocket_clean_domain() || true ) : false;
			},
			'LiteSpeed Cache'  => function () {
				return defined( 'LSCWP_V' ) ? ( do_action( 'litespeed_purge_all' ) || true ) : false;
			},
			'W3 Total Cache'   => function () {
				return function_exists( 'w3tc_flush_all' ) ? ( w3tc_flush_all() || true ) : false;
			},
			'WP Super Cache'   => function () {
				return function_exists( 'wp_cache_clear_cache' ) ? ( wp_cache_clear_cache() || true ) : false;
			},
			'WP Fastest Cache' => function () {
				return class_exists( 'WpFastestCache' ) ? ( do_action( 'wpfc_clear_all_cache' ) || true ) : false;
			},
			'SiteGround'       => function () {
				return function_exists( 'sg_cachepress_purge_cache' ) ? ( sg_cachepress_purge_cache() || true ) : false;
			},
			'WP-Optimize'      => function () {
				return function_exists( 'wpo_cache_flush' ) ? ( wpo_cache_flush() || true ) : false;
			},
			'Cache Enabler'    => function () {
				return class_exists( 'Cache_Enabler' ) ? ( do_action( 'cache_enabler_clear_complete_cache' ) || true ) : false;
			},
			'Breeze'           => function () {
				return class_exists( 'Breeze_Admin' ) ? ( do_action( 'breeze_clear_all_cache' ) || true ) : false;
			},
			'Hummingbird'      => function () {
				return class_exists( 'WP_Hummingbird' ) ? ( do_action( 'wphb_clear_page_cache' ) || true ) : false;
			},
			'Autoptimize'      => function () {
				return class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ? ( autoptimizeCache::clearall() || true ) : false;
			},
			'Nginx Helper'     => function () {
				return class_exists( 'Nginx_Helper' ) ? ( do_action( 'rt_nginx_helper_purge_all' ) || true ) : false;
			},
		);
		foreach ( $calls as $name => $call ) {
			try {
				if ( $call() ) {
					$done[] = $name;
				}
			} catch ( \Throwable $e ) {
				// A cache plugin failing must never break saving the setting.
				unset( $e );
			}
		}
		return $done;
	}

	/** W3TC: leave our tag alone. */
	public function w3tc_skip( $minify, $script_tag, $file ) {
		unset( $file );
		return false !== strpos( (string) $script_tag, 'metricet-tracker' ) ? false : $minify;
	}
}
