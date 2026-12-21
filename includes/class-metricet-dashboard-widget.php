<?php
/**
 * The wp-admin Dashboard widget: today,
 * last 7 days, online now, top source, plan bar. The part that keeps people
 * coming back, so it must be fast: the box renders empty and admin.js fills
 * it after the page has loaded.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Metricet box on the WordPress dashboard.
 */
class Metricet_Dashboard_Widget {

	const ID = 'metricet_dashboard_widget';

	/**
	 * Hooks into WordPress.
	 */
	public function register() {
		add_action( 'wp_dashboard_setup', array( $this, 'add' ) );
	}

	/**
	 * Adds the box for users who may see the numbers.
	 */
	public function add() {
		if ( ! Metricet_Options::current_user_can_view() ) {
			return;
		}
		wp_add_dashboard_widget( self::ID, __( 'Metricet', 'metricet' ), array( $this, 'render' ) );
	}

	/**
	 * Prints the box; the numbers are loaded afterwards.
	 */
	public function render() {
		if ( ! Metricet_Options::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect this site to Metricet to see its numbers here.', 'metricet' ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p><a class="button button-primary" href="' . esc_url( Metricet_Connect::page_url() ) . '">' . esc_html__( 'Connect to Metricet', 'metricet' ) . '</a></p>';
			}
			return;
		}
		?>
		<div class="metricet-widget" data-metricet-widget>
			<?php
			if ( current_user_can( 'manage_options' ) ) {
				echo Metricet_Admin::tracking_alert_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
			}
			?>
			<div class="mtp-notice-slot" data-metricet-planbar></div>
			<div class="mtp-kpis" data-metricet-cards><span class="mtp-skel mtp-skel-lg"></span></div>
			<p class="metricet-top-source" data-metricet-top-source></p>
			<p class="metricet-widget-links">
				<a href="<?php echo esc_url( add_query_arg( 'page', Metricet_Admin::SUMMARY_SLUG, admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Summary', 'metricet' ); ?></a> ·
				<a href="<?php echo esc_url( Metricet_Admin::full_url() ); ?>"><?php esc_html_e( 'Full dashboard', 'metricet' ); ?></a>
			</p>
		</div>
		<?php
	}
}
