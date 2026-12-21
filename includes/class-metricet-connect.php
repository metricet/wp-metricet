<?php
/**
 * Connecting this WordPress site to a Metricet site.
 *
 * 1. "Connect to Metricet" (admin-post metricet_connect) makes a PKCE pair
 *    and sends the admin to Metricet's /wp/connect.
 * 2. Metricet sends them back to the plugin page with metricet_code + state.
 * 3. The code is traded for the site key, server to server.
 *
 * Fallback: paste a key made in the Metricet panel (metricet_paste_key).
 * Nothing is tracked until the admin agrees (metricet_consent).
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connects the site to a Metricet account and disconnects it.
 */
class Metricet_Connect {

	const PAGE          = 'metricet';
	const STATE_TTL     = 600;
	const KEY_PATTERN   = '/^mtk_[A-Za-z0-9]{36}$/';
	const NOTICE_PREFIX = 'metricet_notice_';

	/**
	 * Hooks the admin forms.
	 */
	public function register() {
		add_action( 'admin_post_metricet_connect', array( $this, 'start' ) );
		add_action( 'admin_post_metricet_paste_key', array( $this, 'paste_key' ) );
		add_action( 'admin_post_metricet_consent', array( $this, 'consent' ) );
		add_action( 'admin_post_metricet_disconnect', array( $this, 'disconnect' ) );
		add_action( 'admin_post_metricet_recheck', array( $this, 'recheck' ) );
		add_action( 'admin_post_metricet_address_same', array( $this, 'address_same' ) );
		add_action( 'admin_post_metricet_address_copy', array( $this, 'address_copy' ) );
		add_action( 'admin_init', array( $this, 'maybe_finish' ) );
	}

	/**
	 * RFC 7636 S256.
	 *
	 * @param string $verifier PKCE verifier kept on this site.
	 */
	public static function challenge( $verifier ) {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE, not obfuscation.
	}

	/**
	 * URL of the settings page.
	 *
	 * @param array $args Extra query parameters.
	 */
	public static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * The Metricet URL the "Connect" button leads to, for this user.
	 *
	 * @param string $state    State that belongs to this connect attempt.
	 * @param string $verifier PKCE verifier kept on this site.
	 * @param int[]  $found    Metricet site ids already on the page.
	 */
	public static function connect_url( $state, $verifier, array $found = array() ) {
		$args = array(
			'site_url'       => rawurlencode( home_url() ),
			'state'          => rawurlencode( $state ),
			'code_challenge' => rawurlencode( self::challenge( $verifier ) ),
			'return'         => rawurlencode( self::page_url() ),
		);
		// Metricet code already on the home page: Metricet offers that very site (WP-112).
		$found = array_slice( array_filter( array_map( 'intval', $found ) ), 0, 5 );
		if ( $found ) {
			$args['found'] = implode( ',', $found );
		}
		return add_query_arg( $args, Metricet_Api_Client::url( 'wp/connect' ) );
	}

	/**
	 * Sends the admin to Metricet to approve the connection.
	 */
	public function start() {
		$this->guard( 'metricet_connect' );

		$state    = wp_generate_password( 32, false, false );
		$verifier = wp_generate_password( 64, false, false );
		set_transient(
			self::state_key(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			self::STATE_TTL
		);

		// External on purpose: wp_safe_redirect would refuse the Metricet host.
		wp_redirect( self::connect_url( $state, $verifier, Metricet_Health::home_page_site_ids() ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Back from Metricet: ?page=metricet&metricet_code=…&state=…
	 */
	public function maybe_finish() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the PKCE state is the CSRF check here.
		if ( ! isset( $_GET['page'], $_GET['metricet_code'], $_GET['state'] ) || self::PAGE !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$code  = sanitize_text_field( wp_unslash( $_GET['metricet_code'] ) );
		$state = sanitize_text_field( wp_unslash( $_GET['state'] ) );
		// phpcs:enable

		$result = $this->finish( $code, $state );
		$this->leave( $result );
	}

	/**
	 * Ends the connect flow after Metricet sent the admin back.
	 *
	 * @param string $code  Connect code from Metricet.
	 * @param string $state State that belongs to this connect attempt.
	 * @return true|WP_Error
	 */
	public function finish( $code, $state ) {
		$saved = get_transient( self::state_key() );
		delete_transient( self::state_key() );

		$expired = new WP_Error( 'metricet_state', __( 'The connection link expired or did not come from this site. Please press "Connect to Metricet" again.', 'metricet' ) );
		if ( ! is_array( $saved ) || empty( $saved['state'] ) || ! hash_equals( (string) $saved['state'], (string) $state ) ) {
			return $expired;
		}

		$result = Metricet_Api_Client::exchange( $code, $saved['verifier'] );
		if ( is_wp_error( $result ) ) {
			// Metricet refuses a code that is used, old or made up.
			return 'metricet_bad_request' === $result->get_error_code() ? $expired : $result;
		}
		if ( empty( $result['plugin_key'] ) ) {
			return new WP_Error( 'metricet_exchange', __( 'Metricet did not return a key. Please try again.', 'metricet' ) );
		}

		Metricet_Options::save_connection( $result, $result['plugin_key'] );
		Metricet_Health::schedule();
		return true;
	}

	/**
	 * Ends a connect attempt: says how it went and goes to the page for what comes next.
	 *
	 * @param true|WP_Error $result What the attempt gave.
	 */
	private function leave( $result ) {
		if ( is_wp_error( $result ) ) {
			self::notice( 'error', $result->get_error_message() );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		// Someone reconnecting may have tracking on already.
		self::notice(
			'success',
			Metricet_Options::settings()['tracking_enabled']
				? __( 'Connected to Metricet. Tracking is on.', 'metricet' )
				: __( 'Connected to Metricet. One last step: turn tracking on below.', 'metricet' )
		);
		wp_safe_redirect( admin_url( 'admin.php?page=metricet-settings' ) ); // where the tracking switch is.
		exit;
	}

	/**
	 * Handles the connection key form.
	 */
	public function paste_key() {
		$this->guard( 'metricet_paste_key' );

		$key    = isset( $_POST['metricet_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['metricet_key'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard() (check_admin_referer).
		$result = $this->connect_with_key( $key );

		$this->leave( $result );
	}

	/**
	 * Connects with a key, once Metricet has accepted it.
	 *
	 * @param string $key Plugin key the admin pasted.
	 * @return true|WP_Error
	 */
	public function connect_with_key( $key ) {
		if ( ! preg_match( self::KEY_PATTERN, $key ) ) {
			return new WP_Error( 'metricet_key_format', __( 'That does not look like a Metricet plugin key. It starts with mtk_ and is 40 characters long.', 'metricet' ) );
		}

		$result = ( new Metricet_Api_Client( $key ) )->bootstrap();
		if ( is_wp_error( $result ) ) {
			if ( 'metricet_invalid_key' === $result->get_error_code() ) {
				// The client marked the stored connection disconnected; there was none to keep.
				Metricet_Options::forget_connection();
				return new WP_Error( 'metricet_invalid_key', __( 'Metricet did not accept this key. Make a new one in the Metricet panel and try again.', 'metricet' ) );
			}
			return $result;
		}

		Metricet_Options::save_connection( $result, $key );
		Metricet_Health::schedule();
		return true;
	}

	/** "Check again" after removing the older copy of the code (WP-112). */
	public function recheck() {
		$this->guard( 'metricet_recheck' );
		// A cached home page still shows the code that was just removed (WP-98).
		Metricet_Compat::purge_page_caches();
		$local = Metricet_Health::refresh_local();
		if ( ! $local['reachable'] ) {
			self::notice( 'error', __( 'WordPress could not open your home page to check it. Try again in a minute.', 'metricet' ) );
		} elseif ( Metricet_Health::manual_code_present() ) {
			self::notice( 'error', __( 'The older copy of the code is still on your home page. If you removed it, clear your site\'s cache and check again.', 'metricet' ) );
		} else {
			self::notice( 'success', __( 'The older copy is gone. The plugin now adds the code itself; nothing was lost.', 'metricet' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=metricet-settings' ) );
		exit;
	}

	/** The admin agrees that visits are sent to Metricet; only then the tracker is added. */
	public function consent() {
		$this->guard( 'metricet_consent' );

		$enable = ! empty( $_POST['metricet_enable_tracking'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		Metricet_Options::update_settings( array( 'tracking_enabled' => $enable && Metricet_Options::is_connected() ) );
		Metricet_Options::flush_cache();

		if ( $enable ) {
			// An older copy of the code on the site? Then the plugin waits for it (WP-112).
			Metricet_Health::refresh_local();
		}
		if ( $enable && Metricet_Health::manual_code_present() ) {
			self::notice( 'error', __( 'Tracking is on, but an older copy of the Metricet code is still on your site. Remove it as shown below; until then visits are counted by that copy.', 'metricet' ) );
		} else {
			// Cached pages still have the old HTML: clear them so the change shows everywhere now (WP-98).
			$note = self::purged_note( Metricet_Compat::purge_page_caches() );
			self::notice( 'success', ( $enable ? __( 'Tracking is on. Visits will show in Metricet within a few minutes.', 'metricet' ) : __( 'Tracking is off.', 'metricet' ) ) . $note );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=metricet-settings' ) );
		exit;
	}

	/** WP-97: "this is the real site, at its new address": keep tracking here. */
	public function address_same() {
		$this->guard( 'metricet_address' );
		Metricet_Options::accept_address();
		Metricet_Options::flush_cache();
		self::notice( 'success', __( 'Got it: tracking goes on at this address.', 'metricet' ) . self::purged_note( Metricet_Compat::purge_page_caches() ) );
		wp_safe_redirect( admin_url( 'admin.php?page=metricet-settings' ) );
		exit;
	}

	/**
	 * WP-97: "this is a copy" (staging, local). Forget the connection here
	 * only; the key is not revoked, because the real site still uses it.
	 */
	public function address_copy() {
		$this->guard( 'metricet_address' );
		Metricet_Options::forget_connection();
		Metricet_Options::update_settings( array( 'tracking_enabled' => false ) );
		Metricet_Health::unschedule();
		self::notice( 'success', __( 'This copy is no longer connected. Your real site keeps working as before.', 'metricet' ) );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * " Cleared the cache of: WP Rocket." or a hint to clear it by hand (WP-98).
	 *
	 * @param string[] $purged Names of the cache plugins that were cleared.
	 */
	public static function purged_note( array $purged ) {
		if ( $purged ) {
			/* translators: %s: cache plugin names, comma-separated */
			return ' ' . sprintf( __( 'Cleared the page cache of: %s.', 'metricet' ), implode( ', ', $purged ) );
		}
		return ' ' . __( 'If your site uses a cache or a CDN (Cloudflare, ArvanCloud), clear it so every page gets the change.', 'metricet' );
	}

	/**
	 * Handles the Disconnect form.
	 */
	public function disconnect() {
		$this->guard( 'metricet_disconnect' );

		// A copy (staging, local) shares the real site's key: forget it here, never revoke it.
		if ( Metricet_Options::plugin_key() && ! Metricet_Options::address_changed() ) {
			( new Metricet_Api_Client() )->disconnect(); // best effort; the key is forgotten either way.
		}
		Metricet_Options::forget_connection();
		Metricet_Options::update_settings( array( 'tracking_enabled' => false ) );
		Metricet_Health::unschedule();

		self::notice( 'success', __( 'Disconnected from Metricet. Tracking is off.', 'metricet' ) );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Administrators only, with a valid nonce for this action.
	 *
	 * @param string $action Nonce action.
	 */
	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'metricet' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Transient that holds the connect attempt of the current user.
	 */
	private static function state_key() {
		return 'metricet_connect_' . get_current_user_id();
	}

	/**
	 * One-shot admin notice for the current user.
	 *
	 * @param string $type    Notice type: success, error, warning or info.
	 * @param string $message Notice text.
	 */
	public static function notice( $type, $message ) {
		set_transient(
			self::NOTICE_PREFIX . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
	}

	/**
	 * The notice kept for the current user; it is shown once.
	 *
	 * @return array{type: string, message: string}|null
	 */
	public static function pull_notice() {
		$key    = self::NOTICE_PREFIX . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		return is_array( $notice ) ? $notice : null;
	}
}
