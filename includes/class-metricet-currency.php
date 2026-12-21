<?php
/**
 * Store currency → toman.
 *
 * Every amount Metricet receives from WooCommerce (product price, cart,
 * order) is converted to toman first, so a rial store and a toman store
 * both show the same numbers in the dashboard, which reads amounts as toman.
 *
 * Iranian stores mark their unit in four ways:
 * - the code: IRR (WooCommerce), IRT (WooCommerce 4.x+), and IRHR / IRHT
 *   ("thousand rial" / "thousand toman", added by Persian WooCommerce);
 * - a renamed symbol: many stores keep the code IRR and change only the
 *   symbol to «تومان» with the woocommerce_currency_symbol filter, while all
 *   their prices are in toman. The symbol is therefore read before the code.
 * When neither is right, the admin picks the unit on the settings page.
 *
 * Non-Iranian currencies are sent unchanged.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Store amounts in the unit Metricet uses.
 */
class Metricet_Currency {

	/** Units the admin can pick, and how many toman one of each is. */
	const UNITS = array(
		'IRR'  => 0.1,
		'IRT'  => 1,
		'IRHR' => 100,
		'IRHT' => 1000,
	);

	/** Settings value meaning "work it out from WooCommerce". */
	const AUTO = 'auto';

	/**
	 * How many toman one unit of the store's currency is.
	 *
	 * @param string|null $code Currency of an order; null for the store currency.
	 * @return float
	 */
	public static function factor( $code = null ) {
		$unit   = self::unit( $code );
		$factor = null === $unit ? 1.0 : (float) self::UNITS[ $unit ];

		/**
		 * Filters the multiplier that turns store amounts into what Metricet records.
		 *
		 * @param float       $factor Multiplier.
		 * @param string|null $unit   Detected Iranian unit (IRR, IRT, IRHR, IRHT), or null.
		 * @param string      $code   WooCommerce currency code.
		 */
		$filtered = apply_filters( 'metricet_currency_factor', $factor, $unit, self::code( $code ) );

		return is_numeric( $filtered ) && $filtered > 0 ? (float) $filtered : $factor;
	}

	/**
	 * Store amount → toman, rounded the way Matomo stores money.
	 *
	 * @param mixed       $amount Amount in the store's currency.
	 * @param string|null $code   Currency of an order; null for the store currency.
	 * @return float
	 */
	public static function to_toman( $amount, $code = null ) {
		return round( (float) $amount * self::factor( $code ), 2 );
	}

	/**
	 * The Iranian unit amounts are in, or null for a non-Iranian currency.
	 *
	 * @param string|null $code Currency of an order; null for the store currency.
	 * @return string|null
	 */
	public static function unit( $code = null ) {
		$code    = self::code( $code );
		$setting = self::setting();
		$iranian = isset( self::UNITS[ $code ] );

		// The admin's choice wins, but only for a rial/toman store: a store
		// that also sells in dollars must not have its dollar orders divided.
		if ( self::AUTO !== $setting && ( $iranian || '' === $code ) ) {
			return $setting;
		}
		return $iranian ? self::unit_auto_for( $code ) : null;
	}

	/**
	 * The unit of an Iranian currency code, going by its symbol first.
	 *
	 * @param string $code An Iranian currency code.
	 * @return string
	 */
	private static function unit_auto_for( $code ) {
		$from_symbol = self::unit_from_symbol( self::symbol( $code ) );
		return null !== $from_symbol ? $from_symbol : $code;
	}

	/**
	 * What "automatic" resolves to for the store currency, ignoring the admin's choice.
	 *
	 * @return string|null
	 */
	public static function unit_auto() {
		$code = self::code( null );
		return isset( self::UNITS[ $code ] ) ? self::unit_auto_for( $code ) : null;
	}

	/**
	 * Reads the unit from a symbol text: «هزار تومان», «تومان», «هزار ریال», «ریال», or the Latin spellings.
	 *
	 * @param string $symbol Currency symbol as WooCommerce shows it.
	 * @return string|null
	 */
	public static function unit_from_symbol( $symbol ) {
		$s = strtolower( trim( html_entity_decode( wp_strip_all_tags( (string) $symbol ), ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' === $s ) {
			return null;
		}
		$thousand = false !== strpos( $s, 'هزار' ) || false !== strpos( $s, 'thousand' );
		if ( false !== strpos( $s, 'تومان' ) || false !== strpos( $s, 'toman' ) ) {
			return $thousand ? 'IRHT' : 'IRT';
		}
		if ( false !== strpos( $s, 'ریال' ) || false !== strpos( $s, 'rial' ) || false !== strpos( $s, '﷼' ) ) {
			return $thousand ? 'IRHR' : 'IRR';
		}
		return null;
	}

	/**
	 * Unit name for the settings page.
	 *
	 * @param string|null $unit IRR, IRT, IRHR, IRHT or null.
	 * @return string
	 */
	public static function label( $unit ) {
		switch ( $unit ) {
			case 'IRR':
				return __( 'Rial', 'metricet' );
			case 'IRT':
				return __( 'Toman', 'metricet' );
			case 'IRHR':
				return __( 'Thousand rial', 'metricet' );
			case 'IRHT':
				return __( 'Thousand toman', 'metricet' );
		}
		return self::code( null );
	}

	/** The admin's choice on the settings page. */
	public static function setting() {
		$value = Metricet_Options::settings()['currency_unit'];
		return isset( self::UNITS[ $value ] ) ? $value : self::AUTO;
	}

	/**
	 * Currency code in capitals.
	 *
	 * @param string|null $code Explicit code, or null for the store currency.
	 * @return string
	 */
	private static function code( $code ) {
		if ( null === $code || '' === $code ) {
			$code = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		}
		return strtoupper( (string) $code );
	}

	/**
	 * The symbol after every filter, which is where renamed units show up.
	 *
	 * @param string $code Currency code.
	 * @return string
	 */
	private static function symbol( $code ) {
		return function_exists( 'get_woocommerce_currency_symbol' ) ? (string) get_woocommerce_currency_symbol( $code ) : '';
	}
}
