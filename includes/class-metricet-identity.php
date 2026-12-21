<?php
/**
 * Who a visitor is, without telling Metricet (WP-94).
 *
 * A logged-in user and a buyer are sent to Metricet only as an HMAC made
 * with a secret that never leaves this WordPress. So Metricet can put one
 * person's visits and orders together, but neither Metricet nor anyone who
 * reads its data can tell who that person is, and one person has a
 * different hash on every site. Name, e-mail, phone and address are never
 * sent. Deleting the plugin deletes the secret, which cuts every old hash
 * loose from the people on this site for good.
 *
 * The "Customers" and "Users" pages (WP-95, WP-96) hash the same way here
 * and ask Metricet about those hashes only.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hashes that stand in for WordPress users.
 */
class Metricet_Identity {

	/** Option: the 32-byte secret, hex. Autoloaded: every tracked page view needs it. */
	const SECRET = 'metricet_identity_secret';

	/** Order meta: the buyer's hash, kept so a retry sends the same one. */
	const META_ORDER = '_metricet_uid';

	/** The secret, made on first use (activation, or the first page view after an update). */
	public static function secret() {
		$secret = (string) get_option( self::SECRET, '' );
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $secret ) ) {
			$secret = bin2hex( random_bytes( 32 ) );
			update_option( self::SECRET, $secret, true );
		}
		return $secret;
	}

	/**
	 * A 32-hex-character hash of $kind:$value; never the value itself.
	 *
	 * @param string $kind  What is hashed, so equal values of two kinds differ.
	 * @param string $value Value to hash.
	 */
	private static function hash( $kind, $value ) {
		return substr( hash_hmac( 'sha256', $kind . ':' . $value, self::secret() ), 0, 32 );
	}

	/**
	 * The hash for a WordPress user id; '' for no user.
	 *
	 * @param int $user_id WordPress user id.
	 */
	public static function user_hash( $user_id ) {
		$user_id = (int) $user_id;
		return $user_id > 0 ? self::hash( 'u', (string) $user_id ) : '';
	}

	/**
	 * A guest buyer: e-mail first, then mobile, normalised so the same person
	 * typing it differently still matches. '' when neither is usable.
	 *
	 * @param string $email Billing e-mail.
	 * @param string $phone Billing phone.
	 */
	public static function guest_hash( $email, $phone ) {
		$email = strtolower( trim( (string) $email ) );
		if ( '' !== $email && false !== strpos( $email, '@' ) ) {
			return self::hash( 'e', $email );
		}
		$mobile = self::mobile( $phone );
		return '' !== $mobile ? self::hash( 'm', $mobile ) : '';
	}

	/**
	 * Iranian mobile as 09xxxxxxxxx, or '' if it is not one. Persian and
	 * Arabic digits, +98, 0098 and 98 are all accepted. Nothing is guessed.
	 *
	 * @param string $value What the user typed.
	 */
	public static function mobile( $value ) {
		$digits = strtr(
			(string) $value,
			array(
				'۰' => '0',
				'۱' => '1',
				'۲' => '2',
				'۳' => '3',
				'۴' => '4',
				'۵' => '5',
				'۶' => '6',
				'۷' => '7',
				'۸' => '8',
				'۹' => '9',
				'٠' => '0',
				'١' => '1',
				'٢' => '2',
				'٣' => '3',
				'٤' => '4',
				'٥' => '5',
				'٦' => '6',
				'٧' => '7',
				'٨' => '8',
				'٩' => '9',
			)
		);
		$digits = (string) preg_replace( '/\D/', '', $digits );
		if ( 0 === strpos( $digits, '0098' ) ) {
			$digits = '0' . substr( $digits, 4 );
		} elseif ( 0 === strpos( $digits, '98' ) && 12 === strlen( $digits ) ) {
			$digits = '0' . substr( $digits, 2 );
		} elseif ( 0 === strpos( $digits, '9' ) && 10 === strlen( $digits ) ) {
			$digits = '0' . $digits;
		}
		return preg_match( '/^09\d{9}$/', $digits ) ? $digits : '';
	}

	/** The hash for whoever is looking at this page; '' for a visitor who is not logged in. */
	public static function current() {
		return is_user_logged_in() ? self::user_hash( get_current_user_id() ) : '';
	}

	/**
	 * The buyer of an order: the account if there is one, else the guest's
	 * billing e-mail or phone. Remembered on the order.
	 *
	 * @param object $order WC_Order.
	 */
	public static function for_order( $order ) {
		$saved = (string) $order->get_meta( self::META_ORDER );
		if ( preg_match( '/^[0-9a-f]{32}$/', $saved ) ) {
			return $saved;
		}
		$customer = method_exists( $order, 'get_customer_id' ) ? (int) $order->get_customer_id() : 0;
		$hash     = $customer > 0
			? self::user_hash( $customer )
			: self::guest_hash(
				method_exists( $order, 'get_billing_email' ) ? (string) $order->get_billing_email() : '',
				method_exists( $order, 'get_billing_phone' ) ? (string) $order->get_billing_phone() : ''
			);
		if ( '' !== $hash ) {
			$order->update_meta_data( self::META_ORDER, $hash );
		}
		return $hash;
	}
}
