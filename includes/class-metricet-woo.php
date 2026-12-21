<?php
/**
 * WooCommerce.
 *
 * In the browser: product and category views, and the cart after every
 * change (also the AJAX add-to-cart that does not reload the page).
 * From the server: each paid order, once. Iranian payment gateways take the
 * buyer away and many never come back to the thank-you page, so a browser
 * "purchase" event would miss them; the order is therefore never recorded in
 * the browser, only here, and never twice.
 *
 * Runs only when WooCommerce is active, the site is connected and the admin
 * turned tracking on.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce products, carts and orders.
 */
class Metricet_Woo {

	const META_VISITOR  = '_metricet_visitor_id';
	const META_SENT     = '_metricet_order_sent';
	const META_ATTEMPTS = '_metricet_order_attempts';
	const RETRY_HOOK    = 'metricet_retry_order';
	const MAX_ATTEMPTS  = 5;
	const CART_ID       = 'metricet-cart';

	/** In place of the visitor id: the buyer did not agree, so the order goes without them. */
	const NO_CONSENT = 'no-consent';

	/** Declared before WooCommerce loads, so it must not wait for it. */
	public static function declare_compatibility() {
		add_action(
			'before_woocommerce_init',
			function () {
				if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', METRICET_FILE, true );
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', METRICET_FILE, true );
				}
			}
		);
	}

	/**
	 * Is WooCommerce running?
	 */
	public static function woo_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Hooks into WooCommerce.
	 */
	public function register() {
		if ( ! self::woo_active() ) {
			return;
		}
		add_filter( 'metricet_tracker_commands', array( $this, 'page_commands' ) );
		add_action( 'wp_footer', array( $this, 'print_cart_sync' ), 20 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'cart_fragment' ) );

		add_action( 'woocommerce_checkout_create_order', array( $this, 'remember_visitor' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'remember_visitor' ) );

		add_action( 'woocommerce_order_status_processing', array( $this, 'send_order' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'send_order' ) );
		add_action( self::RETRY_HOOK, array( $this, 'send_order' ) );
	}

	/**
	 * Orders are sent only for a connected site whose admin agreed to tracking,
	 * and never from a copy on another address (staging, local; WP-97).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return Metricet_Options::is_connected() && Metricet_Options::settings()['tracking_enabled'] && ! Metricet_Options::address_changed();
	}

	// ------------------------------------------------------------ browser (WP-40)

	/**
	 * Ecommerce commands for this page, before trackPageView.
	 *
	 * @param array $commands Commands from other parts.
	 * @return array
	 */
	public function page_commands( $commands ) {
		$commands = is_array( $commands ) ? $commands : array();

		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( get_queried_object_id() ) : null;
			if ( $product ) {
				$commands[] = array( 'setEcommerceView', self::sku( $product ), self::plain( $product->get_name() ), self::category( $product->get_id() ), Metricet_Currency::to_toman( $product->get_price() ) );
			}
		} elseif ( function_exists( 'is_product_category' ) && is_product_category() ) {
			$term = get_queried_object();
			if ( $term && isset( $term->name ) ) {
				$commands[] = array( 'setEcommerceView', false, false, self::plain( $term->name ) );
			}
		} elseif ( function_exists( 'is_checkout' ) && is_checkout() && ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			$cart       = self::cart();
			$commands[] = array( 'trackEvent', 'Ecommerce', 'checkout_start', '', $cart['total'] );
		}

		return $commands;
	}

	/**
	 * The cart as the tracker needs it.
	 *
	 * @return array{items: array<int, array{0: string, 1: string, 2: string, 3: float, 4: int}>, total: float}
	 */
	public static function cart() {
		$out = array(
			'items' => array(),
			'total' => 0.0,
		);
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $out;
		}
		foreach ( WC()->cart->get_cart() as $line ) {
			$product = isset( $line['data'] ) ? $line['data'] : null;
			if ( ! $product ) {
				continue;
			}
			$qty            = max( 1, (int) $line['quantity'] );
			$out['items'][] = array( self::sku( $product ), self::plain( $product->get_name() ), self::category( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ), Metricet_Currency::to_toman( (float) $line['line_total'] / $qty ), $qty );
		}
		$out['total'] = Metricet_Currency::to_toman( WC()->cart->get_cart_contents_total() );
		return $out;
	}

	/** Hidden element carrying the cart; admin.js-free, read by the inline sync script. */
	public static function cart_element() {
		$cart = self::cart();
		$json = wp_json_encode( $cart );
		return '<div id="' . self::CART_ID . '" hidden data-hash="' . esc_attr( md5( (string) $json ) ) . '" data-cart="' . esc_attr( (string) $json ) . '"></div>';
	}

	/**
	 * WooCommerce replaces this element after AJAX cart changes.
	 *
	 * @param array $fragments HTML fragments by selector.
	 */
	public function cart_fragment( $fragments ) {
		if ( self::enabled() ) {
			$fragments[ 'div#' . self::CART_ID ] = self::cart_element();
		}
		return $fragments;
	}

	/**
	 * Prints the script that reports cart changes made without a page load.
	 */
	public function print_cart_sync() {
		if ( ! Metricet_Tracker::should_track() ) {
			return;
		}
		echo self::cart_element(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr in cart_element().
		// The order emptied the cart, not the buyer: reported, it would count as one more abandoned cart.
		$bought = function_exists( 'is_order_received_page' ) && is_order_received_page();
		wp_print_inline_script_tag(
			( $bought ? "try{sessionStorage.removeItem('metricet_cart');}catch(e){}" : '' ) . self::cart_script(),
			array(
				'id'               => 'metricet-cart-sync',
				'data-no-optimize' => '1',
				'data-cfasync'     => 'false',
			)
		);
	}

	/** Sends the cart to Matomo when it changed since the last time this browser tab saw it. */
	public static function cart_script() {
		return "(function(){function sync(){if(window.metricetConsent&&!window.metricetConsent())return;var el=document.getElementById('" . self::CART_ID . "');if(!el)return;"
			. "var h=el.getAttribute('data-hash'),last=null;try{last=sessionStorage.getItem('metricet_cart');}catch(e){}"
			. "if(h===last)return;var c;try{c=JSON.parse(el.getAttribute('data-cart'));}catch(e){return;}"
			. "if(last===null&&!c.items.length){try{sessionStorage.setItem('metricet_cart',h);}catch(e){}return;}"
			. "var q=window._paq=window._paq||[];q.push(['clearEcommerceCart']);"
			. "c.items.forEach(function(i){q.push(['addEcommerceItem',i[0],i[1],i[2],i[3],i[4]]);});"
			. "q.push(['trackEcommerceCartUpdate',c.total]);try{sessionStorage.setItem('metricet_cart',h);}catch(e){}}"
			. "sync();document.addEventListener('DOMContentLoaded',sync);document.addEventListener('wp_listen_for_consent_change',function(){setTimeout(sync,0);});if(window.jQuery){jQuery(document.body).on('added_to_cart removed_from_cart updated_cart_totals wc_fragments_refreshed',function(){setTimeout(sync,0);});}})();";
	}

	// ------------------------------------------------------------ server (WP-41)

	/**
	 * Saves the buyer's Matomo visitor id on the order, so the server-side
	 * purchase joins their visit. Read from Matomo's own first-party cookie.
	 * A buyer who refused statistics (WP Consent API) is remembered as that:
	 * the order is sent later, from a gateway or wp-admin, where nobody can
	 * be asked any more.
	 *
	 * @param WC_Order $order Order being created.
	 */
	public function remember_visitor( $order ) {
		if ( ! self::enabled() ) {
			return;
		}
		if ( ! Metricet_Privacy::visitor_agreed() ) {
			$order->update_meta_data( self::META_VISITOR, self::NO_CONSENT );
			return;
		}
		$id = self::visitor_id_from_cookies( $_COOKIE ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated as 16 hex chars inside.
		if ( $id ) {
			$order->update_meta_data( self::META_VISITOR, $id );
		}
	}

	/**
	 * Matomo sets _pk_id.{idsite}.{hash} = "{16 hex}.{time}"; PHP turns the dots
	 * of cookie names into underscores.
	 *
	 * @param array $cookies The request cookies.
	 */
	public static function visitor_id_from_cookies( array $cookies ) {
		$site = (int) ( isset( Metricet_Options::connection()['matomo_site_id'] ) ? Metricet_Options::connection()['matomo_site_id'] : 0 );
		if ( ! $site ) {
			return null;
		}
		foreach ( $cookies as $name => $value ) {
			if ( preg_match( '/^_pk_id[._]' . $site . '[._][0-9a-f]+$/', (string) $name ) && is_string( $value ) && preg_match( '/^([0-9a-f]{16})\./', $value, $m ) ) {
				return $m[1];
			}
		}
		return null;
	}

	/**
	 * Sends a paid order once. Repeated status changes and retries are safe:
	 * the order is marked sent, and Metricet also drops repeats.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public function send_order( $order_id ) {
		if ( ! self::enabled() || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( self::META_SENT ) ) {
			return;
		}

		$result = ( new Metricet_Api_Client() )->request( 'POST', 'api/wp/v1/ecommerce/order', self::payload( $order ) );

		if ( ! is_wp_error( $result ) ) {
			$order->update_meta_data( self::META_SENT, (string) time() );
			$order->save();
			return;
		}

		// A request Metricet refuses will not get better by repeating it.
		$attempts = (int) $order->get_meta( self::META_ATTEMPTS ) + 1;
		$order->update_meta_data( self::META_ATTEMPTS, (string) $attempts );
		$order->save();
		if ( 'metricet_bad_request' !== $result->get_error_code() && 'metricet_invalid_key' !== $result->get_error_code() && $attempts < self::MAX_ATTEMPTS ) {
			wp_schedule_single_event( time() + 600 * $attempts, self::RETRY_HOOK, array( (int) $order_id ) );
		}
	}

	/**
	 * What Metricet gets about an order.
	 *
	 * @param WC_Order $order Paid order.
	 * @return array
	 */
	public static function payload( $order ) {
		// Amounts go to Metricet in toman, whatever the store (or this order) uses.
		$currency = method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : null;
		$items    = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$qty     = max( 1, (int) $item->get_quantity() );
			$items[] = array(
				'sku'      => $product ? self::sku( $product ) : (string) $item->get_product_id(),
				'name'     => self::plain( $item->get_name() ),
				'category' => self::category( (int) $item->get_product_id() ),
				'price'    => Metricet_Currency::to_toman( (float) $item->get_total() / $qty, $currency ),
				'quantity' => $qty,
			);
		}
		$created = $order->get_date_created();
		$visitor = (string) $order->get_meta( self::META_VISITOR );
		$agreed  = self::NO_CONSENT !== $visitor;

		return array_filter(
			array(
				'order_id'   => (string) $order->get_order_number(),
				'revenue'    => Metricet_Currency::to_toman( $order->get_total(), $currency ),
				'subtotal'   => Metricet_Currency::to_toman( $order->get_subtotal(), $currency ),
				'tax'        => Metricet_Currency::to_toman( $order->get_total_tax(), $currency ),
				'shipping'   => Metricet_Currency::to_toman( $order->get_shipping_total(), $currency ),
				'discount'   => Metricet_Currency::to_toman( $order->get_discount_total(), $currency ),
				'items'      => $items,
				'visitor_id' => $agreed ? $visitor : '',
				// WP-94: the buyer as a hash made on this host; never name, e-mail or phone.
				'user_id'    => $agreed ? Metricet_Identity::for_order( $order ) : '',
				// WP-99: the buyer's browser, so an order without a matching visit still has a device.
				'user_agent' => $agreed ? substr( (string) $order->get_customer_user_agent(), 0, 500 ) : '',
				'ip'         => $agreed ? (string) $order->get_customer_ip_address() : '',
				'created_at' => $created ? $created->getTimestamp() : null,
				// Without ?key=: the order key opens the order (name, address) to anyone holding it.
				'url'        => (string) remove_query_arg( 'key', $order->get_checkout_order_received_url() ),
			),
			function ( $v ) {
				return null !== $v && '' !== $v;
			}
		);
	}

	/**
	 * SKU of a product, or its id.
	 *
	 * @param WC_Product $product A product.
	 */
	private static function sku( $product ) {
		$sku = (string) $product->get_sku();
		return '' !== $sku ? $sku : (string) $product->get_id();
	}

	/**
	 * First category of a product.
	 *
	 * @param int $product_id Product id.
	 */
	private static function category( $product_id ) {
		$terms = get_the_terms( (int) $product_id, 'product_cat' );
		return is_array( $terms ) && $terms ? self::plain( reset( $terms )->name ) : '';
	}

	/**
	 * A name as people read it. WordPress keeps "Shoes & Bags" as
	 * "Shoes &amp; Bags"; sent like that, it counts as another category.
	 *
	 * @param string $name Product or category name.
	 */
	private static function plain( $name ) {
		return html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
	}
}
