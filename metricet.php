<?php
/**
 * Plugin Name:       Metricet
 * Plugin URI:        https://www.metricet.com/wordpress
 * Description:       Website analytics, heatmaps and session recordings from Metricet, inside your WordPress dashboard. Requires a free Metricet account.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Metricet
 * Author URI:        https://www.metricet.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       metricet
 * Domain Path:       /languages
 * Update URI:        https://www.metricet.com/wordpress
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

define( 'METRICET_VERSION', '1.1.0' );
define( 'METRICET_FILE', __FILE__ );
define( 'METRICET_DIR', plugin_dir_path( __FILE__ ) );
define( 'METRICET_URL', plugin_dir_url( __FILE__ ) );

// The Metricet server: the one this zip was downloaded from (server.php,
// written at download time), else production. Developers may override it
// with METRICET_API_BASE in wp-config.php.
require_once METRICET_DIR . 'includes/class-metricet-server.php';
if ( ! defined( 'METRICET_API_BASE' ) ) {
	define( 'METRICET_API_BASE', Metricet_Server::base_from_file( METRICET_DIR . 'server.php' ) );
}

require_once METRICET_DIR . 'includes/class-metricet-options.php';
require_once METRICET_DIR . 'includes/class-metricet-identity.php';
require_once METRICET_DIR . 'includes/class-metricet-api-client.php';
require_once METRICET_DIR . 'includes/class-metricet-connect.php';
require_once METRICET_DIR . 'includes/class-metricet-tracker.php';
require_once METRICET_DIR . 'includes/class-metricet-compat.php';
require_once METRICET_DIR . 'includes/class-metricet-health.php';
require_once METRICET_DIR . 'includes/class-metricet-dashboard-widget.php';
require_once METRICET_DIR . 'includes/class-metricet-admin.php';
require_once METRICET_DIR . 'includes/class-metricet-currency.php';
require_once METRICET_DIR . 'includes/class-metricet-woo.php';
require_once METRICET_DIR . 'includes/class-metricet-privacy.php';
require_once METRICET_DIR . 'includes/class-metricet-plugin.php';
// Not in the wordpress.org build: updates come from wordpress.org there (WP-65),
// and its guidelines do not allow admin pages in iframes.
foreach ( array( 'updater', 'embed' ) as $metricet_part ) {
	if ( is_readable( METRICET_DIR . 'includes/class-metricet-' . $metricet_part . '.php' ) ) {
		require_once METRICET_DIR . 'includes/class-metricet-' . $metricet_part . '.php';
	}
}
unset( $metricet_part );

register_activation_hook( __FILE__, array( 'Metricet_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Metricet_Plugin', 'deactivate' ) );

Metricet_Plugin::instance()->boot();
