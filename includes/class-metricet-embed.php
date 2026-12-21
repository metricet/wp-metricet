<?php
/**
 * The full Metricet dashboard in a frame inside wp-admin.
 *
 * Only in copies from Metricet's own site. The wordpress.org build leaves
 * this file and assets/embed.js out (bin/build-zip.sh --target=wporg),
 * because guideline 8 there does not allow admin pages in iframes: that
 * build has a button that opens the dashboard in a new tab.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Draws the frame and renews its short-lived address.
 */
class Metricet_Embed {

	const PAGES = array( 'dashboard', 'heatmaps', 'recordings', 'events', 'funnels', 'insights', 'ecommerce', 'links' );

	/**
	 * The page asked for, or the dashboard.
	 *
	 * @param string $page Raw name.
	 * @return string
	 */
	private static function page( $page ) {
		return in_array( $page, self::PAGES, true ) ? $page : 'dashboard';
	}

	/**
	 * A one-time dashboard address from Metricet.
	 *
	 * @param string $page One of PAGES.
	 * @return string|WP_Error
	 */
	private static function address( $page ) {
		$token = ( new Metricet_Api_Client() )->embed_token( $page, Metricet_Admin::wp_user_hash() );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		if ( empty( $token['url'] ) || ! Metricet_Admin::is_api_url( $token['url'] ) ) {
			return new WP_Error( 'metricet_bad_response', __( 'The dashboard could not be opened.', 'metricet' ) );
		}
		return (string) $token['url'];
	}

	/**
	 * Prints the frame, or why it could not be opened.
	 */
	public static function render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page choice.
		$page = self::page( isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '' );
		$url  = self::address( $page );
		if ( is_wp_error( $url ) ) {
			echo '<div class="mtp-alert is-bad">' . esc_html( $url->get_error_message() ) . '</div>';
			return;
		}
		wp_enqueue_script( 'metricet-embed', METRICET_URL . 'assets/embed.js', array( 'metricet-admin' ), METRICET_VERSION, true );

		// WP-100: an outline of the dashboard while it loads, instead of a blank frame.
		echo '<div class="mtp-frame-stage is-loading" data-metricet-stage><div class="mtp-frame-skel" aria-hidden="true">';
		echo '<span class="mtp-skel mtp-skel-lg"></span><div class="mtp-frame-skel-row">';
		for ( $i = 0; $i < 4; $i++ ) {
			echo '<span class="mtp-frame-skel-box"><span class="mtp-skel mtp-skel-sm"></span><span class="mtp-skel mtp-skel-lg"></span></span>';
		}
		echo '</div><span class="mtp-frame-skel-chart mtp-skel"></span></div>';
		printf(
			'<iframe class="metricet-frame" data-metricet-frame data-page="%1$s" src="%2$s" title="%3$s" style="height:700px" referrerpolicy="strict-origin-when-cross-origin"></iframe>',
			esc_attr( $page ),
			esc_url( $url ),
			esc_attr__( 'Metricet dashboard', 'metricet' )
		);
		echo '</div>';
	}

	/**
	 * A new address when the one in the frame expired. Metricet_Admin checks
	 * the nonce and the user first.
	 */
	public static function ajax() {
		$url = self::address( self::page( isset( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in Metricet_Admin::ajax_guard().
		if ( is_wp_error( $url ) ) {
			wp_send_json_error( array( 'message' => $url->get_error_message() ) );
		}
		wp_send_json_success( array( 'url' => esc_url_raw( $url ) ) );
	}
}
