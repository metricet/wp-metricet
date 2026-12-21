<?php
/**
 * Paid WooCommerce orders sent from the server.
 *
 * @package Metricet
 */

/**
 * @covers Metricet_Woo
 * @covers Metricet_Privacy
 * @covers Metricet_Identity
 * @covers Metricet_Currency
 */
class OrdersTest extends WP_UnitTestCase {

	use Metricet_Server_Mock;

	const PATH = 'ecommerce/order';

	public function set_up() {
		parent::set_up();
		$this->mock_server();
		$this->answers = array( self::PATH => array( 200, array( 'ok' => true ) ) );
		update_option( 'woocommerce_currency', 'IRR' );
		$this->connect();
	}

	public function tear_down() {
		$_COOKIE = array();
		parent::tear_down();
	}

	/** An unpaid order from the checkout page, by a guest. */
	private function order() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Saffron' );
		$product->set_sku( wc_get_product_id_by_sku( 'SAF-1' ) ? '' : 'SAF-1' );
		$product->set_regular_price( '500000' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 2 );
		$order->set_billing_first_name( 'Maryam' );
		$order->set_billing_last_name( 'Karimi' );
		$order->set_billing_address_1( 'Valiasr 12' );
		$order->set_billing_email( 'Maryam@Example.org' );
		$order->set_billing_phone( '09121234567' );
		$order->set_customer_ip_address( '203.0.113.7' );
		$order->set_customer_user_agent( 'Mozilla/5.0 Test' );
		$order->calculate_totals();
		do_action( 'woocommerce_checkout_create_order', $order, array() );
		$order->save();
		return $order;
	}

	private function sent_body( $i = 0 ) {
		return $this->requests_to( self::PATH )[ $i ]['args']['body'];
	}

	public function test_a_paid_order_is_sent_once() {
		$order = $this->order();
		$this->assertCount( 0, $this->requests_to( self::PATH ), 'Not paid yet.' );

		$order->update_status( 'processing' );
		$order->update_status( 'completed' );
		( new Metricet_Woo() )->send_order( $order->get_id() );

		$this->assertCount( 1, $this->requests_to( self::PATH ) );
		$this->assertSame( 'Bearer ' . self::key(), $this->requests[0]['args']['headers']['Authorization'] );
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( Metricet_Woo::META_SENT ) );
	}

	public function test_amounts_are_in_toman() {
		$this->order()->update_status( 'processing' );
		$body = $this->sent_body();
		$this->assertEquals( 100000, $body['revenue'], '1,000,000 rial.' );
		$this->assertEquals( 50000, $body['items'][0]['price'] );
		$this->assertSame( 2, $body['items'][0]['quantity'] );
		$this->assertSame( 'SAF-1', $body['items'][0]['sku'] );
	}

	public function test_who_the_buyer_is_stays_here() {
		$order = $this->order();
		$order->update_status( 'processing' );
		$text = strtolower( wp_json_encode( $this->sent_body() ) );
		foreach ( array( 'maryam', 'karimi', 'valiasr', 'example.org', '9121234567', strtolower( $order->get_order_key() ) ) as $private ) {
			$this->assertStringNotContainsString( $private, $text );
		}
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $this->sent_body()['user_id'] );
	}

	public function test_a_copy_of_the_site_sends_nothing() {
		$order = $this->order();
		$this->become_a_copy();
		$order->update_status( 'processing' );
		$this->assertSame( array(), $this->requests );
	}

	public function test_nothing_is_sent_or_stored_when_tracking_is_off() {
		Metricet_Options::update_settings( array( 'tracking_enabled' => false ) );
		$_COOKIE = array( '_pk_id_42_ab12' => '0123456789abcdef.1700000000' );
		$order   = $this->order();
		$order->update_status( 'processing' );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( '', $order->get_meta( Metricet_Woo::META_VISITOR ) );
	}

	public function test_an_unreachable_server_is_tried_again() {
		$this->answers = array( self::PATH => array( 503, '' ) );
		$order         = $this->order();
		$order->update_status( 'processing' );

		$this->assertNotFalse( wp_next_scheduled( Metricet_Woo::RETRY_HOOK, array( $order->get_id() ) ) );
		$this->assertEmpty( wc_get_order( $order->get_id() )->get_meta( Metricet_Woo::META_SENT ) );

		$this->answers = array( self::PATH => array( 200, array( 'ok' => true ) ) );
		do_action( Metricet_Woo::RETRY_HOOK, $order->get_id() );
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( Metricet_Woo::META_SENT ) );
		$this->assertSame( $this->sent_body( 0 )['user_id'], $this->sent_body( 1 )['user_id'] );
	}

	public function test_retries_end() {
		$this->answers = array( self::PATH => array( 503, '' ) );
		$order         = $this->order();
		$order->update_meta_data( Metricet_Woo::META_ATTEMPTS, Metricet_Woo::MAX_ATTEMPTS - 1 );
		$order->save();
		$order->update_status( 'processing' );
		$this->assertFalse( wp_next_scheduled( Metricet_Woo::RETRY_HOOK, array( $order->get_id() ) ) );
	}

	public function test_a_refused_order_is_not_repeated() {
		$this->answers = array( self::PATH => array( 422, array( 'error' => 'invalid' ) ) );
		$order         = $this->order();
		$order->update_status( 'processing' );
		$this->assertFalse( wp_next_scheduled( Metricet_Woo::RETRY_HOOK, array( $order->get_id() ) ) );
	}

	public function test_the_visitor_id_joins_the_order_to_the_visit() {
		if ( Metricet_Privacy::has_consent_api() ) {
			$this->markTestSkipped( 'See the consent tests.' );
		}
		$_COOKIE = array(
			'_pk_id_7_ab12'  => 'ffffffffffffffff.1700000000', // Another Matomo site.
			'_pk_id_42_ab12' => '0123456789abcdef.1700000000',
		);
		$this->order()->update_status( 'processing' );
		$this->assertSame( '0123456789abcdef', $this->sent_body()['visitor_id'] );
	}

	public function test_a_forged_cookie_is_ignored() {
		$this->assertNull( Metricet_Woo::visitor_id_from_cookies( array( '_pk_id_42_ab12' => '<script>.1' ) ) );
		$this->assertNull( Metricet_Woo::visitor_id_from_cookies( array( '_pk_id_42_ab12' => array( 'x' ) ) ) );
	}

	/**
	 * WP Consent API: the buyer refuses, then agrees.
	 */
	public function test_an_order_without_consent_goes_without_its_buyer() {
		if ( ! Metricet_Privacy::has_consent_api() ) {
			$this->markTestSkipped( 'Needs METRICET_TEST_CONSENT=1.' );
		}
		add_filter(
			'wp_get_consent_type',
			function () {
				return 'optin';
			}
		);
		$pk = array( '_pk_id_42_ab12' => '0123456789abcdef.1700000000' );

		$_COOKIE = $pk;
		$order   = $this->order();
		$_COOKIE = array(); // Paid later, from the bank's server.
		$order->update_status( 'processing' );
		$body = $this->sent_body( 0 );
		foreach ( array( 'visitor_id', 'user_id', 'user_agent', 'ip' ) as $field ) {
			$this->assertArrayNotHasKey( $field, $body );
		}
		$this->assertEquals( 100000, $body['revenue'], 'The sale itself still counts.' );

		$_COOKIE = $pk + array( WP_Consent_API::$config->consent_cookie_prefix() . '_statistics' => 'allow' );
		$order   = $this->order();
		$_COOKIE = array();
		$order->update_status( 'processing' );
		$this->assertSame( '0123456789abcdef', $this->sent_body( 1 )['visitor_id'] );
		$this->assertArrayHasKey( 'ip', $this->sent_body( 1 ) );
	}

	public function test_personal_data_export_and_erasure() {
		$this->answers = array( self::PATH => array( 503, '' ) );
		$order         = $this->order();
		$order->update_status( 'processing' );
		$order = wc_get_order( $order->get_id() );
		$hash  = $order->get_meta( Metricet_Identity::META_ORDER );
		$this->assertNotEmpty( $hash );

		$export = WC_Privacy_Exporters::order_data_exporter( 'Maryam@Example.org', 1 );
		$this->assertStringContainsString( $hash, wp_json_encode( $export ) );

		WC_Privacy_Erasers::remove_order_personal_data( $order );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( Metricet_Identity::META_ORDER ) );

		// The retry that was already waiting must not bring the buyer back.
		$this->answers = array( self::PATH => array( 200, array( 'ok' => true ) ) );
		do_action( Metricet_Woo::RETRY_HOOK, $order->get_id() );
		$this->assertArrayNotHasKey( 'user_id', $this->sent_body( 1 ) );
		$this->assertArrayNotHasKey( 'ip', $this->sent_body( 1 ) );
	}

	/**
	 * @dataProvider units
	 */
	public function test_currency_units( $code, $setting, $expected ) {
		update_option( 'woocommerce_currency', $code );
		Metricet_Options::update_settings( array( 'currency_unit' => $setting ) );
		$this->assertEqualsWithDelta( $expected, Metricet_Currency::to_toman( 1000 ), 0.001 );
	}

	public function units() {
		return array(
			'rial'                          => array( 'IRR', 'auto', 100 ),
			'toman'                         => array( 'IRT', 'auto', 1000 ),
			'thousand toman'                => array( 'IRHT', 'auto', 1000000 ),
			'the admin says it is toman'    => array( 'IRR', 'IRT', 1000 ),
			'dollars are left alone'        => array( 'USD', 'auto', 1000 ),
			'dollars, though admin said IRR' => array( 'USD', 'IRR', 1000 ),
		);
	}

	public function test_mobile_numbers_match_however_they_are_typed() {
		foreach ( array( '09121234567', '+98 912 123 4567', '00989121234567', '9121234567', '۰۹۱۲۱۲۳۴۵۶۷' ) as $typed ) {
			$this->assertSame( '09121234567', Metricet_Identity::mobile( $typed ), $typed );
		}
		$this->assertSame( '', Metricet_Identity::mobile( '02188776655' ) );
	}

	public function test_cart_element_and_view_commands() {
		$this->order();
		$product = wc_get_product( wc_get_product_id_by_sku( 'SAF-1' ) );
		$this->go_to( get_permalink( $product->get_id() ) );
		$commands = ( new Metricet_Woo() )->page_commands( array() );
		$this->assertSame( 'setEcommerceView', $commands[0][0] );
		$this->assertSame( 'SAF-1', $commands[0][1] );
		$this->assertEquals( 50000, $commands[0][4] );
		$this->assertStringContainsString( 'id="metricet-cart"', Metricet_Woo::cart_element() );
	}

	public function test_names_are_spelled_the_same_everywhere() {
		$term  = wp_insert_term( 'Shoes & Bags', 'product_cat' );
		$order = $this->order();
		$id    = wc_get_product_id_by_sku( 'SAF-1' );
		wp_set_object_terms( $id, array( $term['term_id'] ), 'product_cat' );
		// How WordPress keeps a name typed by someone who may not write HTML.
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Salt &amp; Pepper',
			)
		);
		foreach ( $order->get_items() as $item ) {
			$item->set_name( 'Salt &amp; Pepper' );
			$item->save();
		}

		$this->go_to( get_permalink( $id ) );
		$this->assertSame( array( 'Salt & Pepper', 'Shoes & Bags' ), array_slice( ( new Metricet_Woo() )->page_commands( array() )[0], 2, 2 ) );
		$this->go_to( get_term_link( $term['term_id'], 'product_cat' ) );
		$this->assertSame( 'Shoes & Bags', ( new Metricet_Woo() )->page_commands( array() )[0][3] );

		wc_load_cart();
		WC()->cart->add_to_cart( $id );
		$this->assertSame( array( 'Salt & Pepper', 'Shoes & Bags' ), array_slice( Metricet_Woo::cart()['items'][0], 1, 2 ) );
		WC()->cart->empty_cart();

		$sent = Metricet_Woo::payload( wc_get_order( $order->get_id() ) )['items'][0];
		$this->assertSame( array( 'Salt & Pepper', 'Shoes & Bags' ), array( $sent['name'], $sent['category'] ) );
	}

	public function test_a_finished_order_is_not_an_emptied_cart() {
		$this->go_to( home_url( '/' ) );
		$forget = "sessionStorage.removeItem('metricet_cart')";
		$this->assertStringNotContainsString( $forget, get_echo( array( new Metricet_Woo(), 'print_cart_sync' ) ) );

		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		$this->assertStringContainsString( $forget, get_echo( array( new Metricet_Woo(), 'print_cart_sync' ) ) );
	}
}
