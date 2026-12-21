<?php
/**
 * Constants PHPStan cannot see, because metricet.php defines them at run time.
 */
define( 'METRICET_VERSION', '0' );
define( 'METRICET_FILE', '' );
define( 'METRICET_DIR', '' );
define( 'METRICET_URL', '' );
define( 'METRICET_API_BASE', '' );

if ( ! function_exists( 'wp_has_consent' ) ) {
	/**
	 * From the WP Consent API plugin.
	 *
	 * @param string $category Consent category.
	 * @return bool
	 */
	function wp_has_consent( $category ) {
		return '' !== $category;
	}
}
