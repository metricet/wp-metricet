<?php
/**
 * Visitor consent and personal data: the WP Consent API, the text for the
 * site's privacy policy, and WooCommerce's personal data export and erasure.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Consent, privacy policy text, export and erasure.
 */
class Metricet_Privacy {

	/** The WP Consent API category Metricet belongs to. */
	const CATEGORY = 'statistics';

	/**
	 * Hooks into WordPress, the WP Consent API and WooCommerce.
	 */
	public function register() {
		add_filter( 'wp_consent_api_registered_' . plugin_basename( METRICET_FILE ), '__return_true' );
		add_action( 'init', array( $this, 'describe_cookies' ), 20 );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
		add_filter( 'woocommerce_privacy_export_order_personal_data_meta', array( $this, 'export_order_meta' ) );
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( $this, 'erase_order_meta' ) );
	}

	/**
	 * Is the WP Consent API here to say what each visitor agreed to?
	 *
	 * @return bool
	 */
	public static function has_consent_api() {
		return function_exists( 'wp_has_consent' );
	}

	/**
	 * Did the visitor making this request agree to statistics? Always true
	 * without the WP Consent API: then the site owner decides, in the settings.
	 *
	 * @return bool
	 */
	public static function visitor_agreed() {
		return ! self::has_consent_api() || (bool) wp_has_consent( self::CATEGORY );
	}

	/**
	 * The browser's side of consent. Decided there and not in PHP, so a page
	 * from a page cache follows the visitor who opens it. Matomo's script is
	 * loaded only after a yes: loading it is a request too, and when it runs
	 * before it hears the yes it deletes the visitor's cookies, which makes
	 * every page a new visitor.
	 *
	 * @param string $load JavaScript that loads the tracker.
	 * @return string JavaScript.
	 */
	public static function consent_script( $load ) {
		// waitfor_consent_hook: the banner is still finding out which rules apply to this visitor.
		return "window.metricetConsent=function(){return !(window.waitfor_consent_hook&&!window.wp_consent_type)&&typeof window.wp_has_consent==='function'&&window.wp_has_consent('" . self::CATEGORY . "');};\n"
			. "(function(){var given=false,loaded=false;function sync(){var ok=window.metricetConsent();if(ok===given)return;given=ok;window._paq.push([ok?'setConsentGiven':'forgetConsentGiven']);if(ok&&!loaded){loaded=true;" . $load . "}}\n"
			. "document.addEventListener('DOMContentLoaded',sync);['wp_listen_for_consent_change','wp_consent_type_defined'].forEach(function(n){document.addEventListener(n,function(){setTimeout(sync,0);});});})();";
	}

	/**
	 * Tells consent plugins what the tracker keeps in the browser.
	 */
	public function describe_cookies() {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		wp_add_cookie_info( '_pk_id.*', 'Metricet', self::CATEGORY, __( '13 months', 'metricet' ), __( 'Recognises a returning visitor by a random id.', 'metricet' ), __( 'A random visitor id', 'metricet' ) );
		wp_add_cookie_info( '_pk_ses.*', 'Metricet', self::CATEGORY, __( '30 minutes', 'metricet' ), __( 'Keeps the pages of one visit together.', 'metricet' ), '' );
		wp_add_cookie_info( '_pk_ref.*', 'Metricet', self::CATEGORY, __( '6 months', 'metricet' ), __( 'Remembers which site or campaign the visitor came from.', 'metricet' ), '' );
		wp_add_cookie_info( 'mtm_consent_removed', 'Metricet', 'functional', __( '30 years, or the longest the browser allows', 'metricet' ), __( 'Remembers that the visitor withdrew consent.', 'metricet' ), '' );
		wp_add_cookie_info( 'metricet_*', 'Metricet', self::CATEGORY, __( 'Until the browser data is cleared', 'metricet' ), __( 'Recognises a returning visitor by a random id, and keeps what is not sent yet.', 'metricet' ), __( 'A random visitor id', 'metricet' ), false, false, 'LOCALSTORAGE' );
	}

	/**
	 * Suggested text for Settings → Privacy.
	 */
	public function policy_text() {
		$paragraphs = array(
			__( 'We use Metricet to see how our site is used. When you open a page, your browser sends Metricet the page address and title, the page you came from, your browser, device, screen size and language, and random visitor ids kept in a cookie and in the storage of your browser. Metricet works out your approximate location from your IP address.', 'metricet' ),
			__( 'If you are logged in, an id made from your account number is sent as well. It does not contain your name or e-mail address.', 'metricet' ),
			__( 'If heatmaps or session recordings are on, your clicks, scrolling and movements on the page are sent too, with what the page shows and what you type on it, except passwords.', 'metricet' ),
		);
		if ( Metricet_Woo::woo_active() ) {
			$paragraphs[] = __( 'When you buy something, our server sends Metricet the order number, the items and amounts, the time, and, to connect the order to your visit, your IP address, your browser and an id made from your account, e-mail address or phone number. Your name, address, e-mail address and phone number themselves are not sent.', 'metricet' );
		}
		$html = '<p class="privacy-policy-tutorial">' . esc_html__( 'Change this text to match how you use Metricet: whether you ask for consent, and whether heatmaps and session recordings are on.', 'metricet' ) . '</p>';
		foreach ( $paragraphs as $text ) {
			$html .= '<p>' . esc_html( $text ) . '</p>';
		}
		$html .= '<p><a href="https://wp.metricet.com/privacy/">' . esc_html__( 'Metricet privacy policy', 'metricet' ) . '</a></p>';
		wp_add_privacy_policy_content( 'Metricet', $html );
	}

	/**
	 * Adds what the plugin keeps on an order to WooCommerce's export.
	 *
	 * @param array $meta Meta key => label.
	 * @return array
	 */
	public function export_order_meta( $meta ) {
		$meta = is_array( $meta ) ? $meta : array();

		$meta[ Metricet_Woo::META_VISITOR ]    = __( 'Metricet visitor id', 'metricet' );
		$meta[ Metricet_Identity::META_ORDER ] = __( 'Metricet buyer id', 'metricet' );
		return $meta;
	}

	/**
	 * Removes both ids when WooCommerce erases an order's personal data;
	 * WooCommerce saves the order right after this. An order still waiting
	 * for a retry is then sent without its buyer.
	 *
	 * @param WC_Order $order Order being erased.
	 */
	public function erase_order_meta( $order ) {
		$order->delete_meta_data( Metricet_Identity::META_ORDER );
		$order->update_meta_data( Metricet_Woo::META_VISITOR, Metricet_Woo::NO_CONSENT );
	}
}
