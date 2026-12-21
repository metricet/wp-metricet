<?php
/**
 * Which server gets the connection key.
 *
 * @package Metricet
 */

/**
 * Tests Metricet_Server.
 */
class ServerTest extends WP_UnitTestCase {

	/**
	 * What base_from_file() makes of a server.php that returns $value.
	 *
	 * @param mixed $value Returned by the file.
	 * @return string
	 */
	private function base_for( $value ) {
		$file = wp_tempnam( 'server.php' );
		file_put_contents( $file, '<?php return ' . var_export( $value, true ) . ';' );
		$base = Metricet_Server::base_from_file( $file );
		wp_delete_file( $file );
		return $base;
	}

	public function test_a_download_talks_to_the_server_it_came_from() {
		$this->assertSame( 'https://test.metricet.com', $this->base_for( array( 'api_base' => 'https://test.metricet.com/' ) ) );
	}

	public function test_a_copy_without_the_file_uses_production() {
		$this->assertSame( Metricet_Server::DEFAULT_BASE, Metricet_Server::base_from_file( __DIR__ . '/no-such-file.php' ) );
	}

	/**
	 * @dataProvider unusable
	 *
	 * @param mixed $value Returned by the file.
	 */
	public function test_an_unusable_address_falls_back_to_production( $value ) {
		$this->assertSame( Metricet_Server::DEFAULT_BASE, $this->base_for( $value ) );
	}

	/**
	 * Addresses that must not be used.
	 *
	 * @return array[]
	 */
	public function unusable() {
		return array(
			'not an array'   => array( 'https://test.metricet.com' ),
			'no address'     => array( array() ),
			'not a string'   => array( array( 'api_base' => array( 'https://test.metricet.com' ) ) ),
			'other protocol' => array( array( 'api_base' => 'ftp://test.metricet.com' ) ),
			'login in it'    => array( array( 'api_base' => 'https://metricet.com:x@evil.example' ) ),
			'query in it'    => array( array( 'api_base' => 'https://evil.example/?u=' ) ),
			'fragment in it' => array( array( 'api_base' => 'https://evil.example/#x' ) ),
		);
	}
}
