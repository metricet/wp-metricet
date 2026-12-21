<?php
/**
 * Keeps cache and optimisation plugins from combining, delaying or minifying
 * the tracker. A delayed tracker misses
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

/**
 * Keeps cache and optimizer plugins from breaking the tracker.
 */
class Metricet_Compat {

	/** Strings that identify the tracker in inline and external script lists. */
	const PATTERNS = array( 'metricet-tracker', 'matomo.js', '_paq' );

	/**
	 * Hooks into the optimizer plugins.
	 */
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
	 * Adds our patterns to a list of exclusions.
	 *
	 * @param mixed $patterns Array of exclusion patterns.
	 * @return array
	 */
	public function add_patterns( $patterns ) {
		$patterns = is_array( $patterns ) ? $patterns : ( $patterns ? array( $patterns ) : array() );
		return array_values( array_unique( array_merge( $patterns, self::PATTERNS ) ) );
	}

	/**
	 * Adds our patterns to a comma-separated list of exclusions.
	 *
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
		$functions = array(
			'WP Rocket'      => 'rocket_clean_domain',
			'W3 Total Cache' => 'w3tc_flush_all',
			'WP Super Cache' => 'wp_cache_clear_cache',
			'SiteGround'     => 'sg_cachepress_purge_cache',
			'WP-Optimize'    => 'wpo_cache_flush',
			'Autoptimize'    => array( 'autoptimizeCache', 'clearall' ),
		);
		// Plugins that listen to an action instead: is it active, and which action.
		$actions = array(
			'LiteSpeed Cache'  => array( defined( 'LSCWP_V' ), 'litespeed_purge_all' ),
			'WP Fastest Cache' => array( class_exists( 'WpFastestCache' ), 'wpfc_clear_all_cache' ),
			'Cache Enabler'    => array( class_exists( 'Cache_Enabler' ), 'cache_enabler_clear_complete_cache' ),
			'Breeze'           => array( class_exists( 'Breeze_Admin' ), 'breeze_clear_all_cache' ),
			'Hummingbird'      => array( class_exists( 'WP_Hummingbird' ), 'wphb_clear_page_cache' ),
			'Nginx Helper'     => array( class_exists( 'Nginx_Helper' ), 'rt_nginx_helper_purge_all' ),
		);

		$done = array();
		foreach ( $functions + $actions as $name => $purge ) {
			try {
				if ( isset( $functions[ $name ] ) && is_callable( $purge ) ) {
					call_user_func( $purge );
					$done[] = $name;
				} elseif ( isset( $actions[ $name ] ) && $purge[0] ) {
					do_action( $purge[1] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The cache plugins' own actions, listed above.
					$done[] = $name;
				}
			} catch ( \Throwable $e ) {
				continue; // A cache plugin's failure must not break saving our settings.
			}
		}
		return $done;
	}

	/**
	 * W3TC: leave our tag alone.
	 *
	 * @param bool   $minify     Would W3TC minify this script?.
	 * @param string $script_tag The script tag.
	 * @param string $file       The script file.
	 */
	public function w3tc_skip( $minify, $script_tag, $file ) {
		unset( $file );
		return false !== strpos( (string) $script_tag, 'metricet-tracker' ) ? false : $minify;
	}
}
