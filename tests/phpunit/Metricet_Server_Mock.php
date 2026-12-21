<?php
/**
 * Answers the plugin's requests in place of Metricet and remembers them.
 *
 * @package Metricet
 */

/**
 * For WP_UnitTestCase and WP_Ajax_UnitTestCase classes.
 */
trait Metricet_Server_Mock {

	/** @var array<int, array{url: string, args: array}> Every request made. */
	protected $requests = array();

	/** @var array<string, array{0: int, 1: mixed}> Part of the URL => status, body. */
	protected $answers = array();

	protected function mock_server() {
		$this->requests = array();
		$this->answers  = array();
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	public function answer( $reply, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		foreach ( $this->answers as $part => $answer ) {
			if ( false !== strpos( $url, $part ) ) {
				return array(
					'headers'  => array(),
					'body'     => is_string( $answer[1] ) ? $answer[1] : wp_json_encode( $answer[1] ),
					'response' => array(
						'code'    => $answer[0],
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		}
		return new WP_Error( 'no_answer', $url );
	}

	/** Requests whose URL contains $part. */
	protected function requests_to( $part ) {
		return array_values(
			array_filter(
				$this->requests,
				function ( $r ) use ( $part ) {
					return false !== strpos( $r['url'], $part );
				}
			)
		);
	}

	protected static function key() {
		return 'mtk_' . str_repeat( 'a1B2', 9 );
	}

	/** Connected, with tracking on. */
	protected function connect( $tracking = true ) {
		Metricet_Options::save_connection(
			array(
				'site_id'        => 5,
				'matomo_site_id' => 42,
				'matomo_url'     => 'https://stats.metricet.test/',
			),
			self::key()
		);
		Metricet_Options::update_settings( array( 'tracking_enabled' => $tracking ) );
	}

	/** The database is copied to another address, e.g. a staging site. */
	protected function become_a_copy() {
		update_option( 'home', 'https://staging.shop.example' );
		$this->assertTrue( Metricet_Options::address_changed(), 'The copy must be noticed.' );
	}

	/** Runs something that ends in a redirect and exit; returns the address. */
	protected function redirect_of( callable $run ) {
		$stop = function ( $location ) {
			throw new RuntimeException( $location );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			$run();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
		$this->fail( 'No redirect.' );
	}
}
