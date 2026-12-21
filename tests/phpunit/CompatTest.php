<?php
/**
 * Cache and optimizer plugins must leave the tracker alone and forget old pages.
 */
class CompatTest extends WP_UnitTestCase {

	public function test_our_patterns_are_added_to_what_is_there() {
		$compat = new Metricet_Compat();

		$this->assertContains( 'theirs.js', $compat->add_patterns( array( 'theirs.js' ) ) );
		$this->assertGreaterThan( 1, count( $compat->add_patterns( array( 'theirs.js' ) ) ) );
		$this->assertSame( $compat->add_patterns( array() ), $compat->add_patterns( null ), 'A broken value from another plugin.' );
		$this->assertStringStartsWith( 'theirs.js, ', $compat->add_patterns_csv( 'theirs.js' ) );
	}

	public function test_only_installed_caches_are_cleared() {
		$this->assertSame( array(), Metricet_Compat::purge_page_caches() );

		$cleared = 0;
		add_action(
			'wpfc_clear_all_cache',
			function () use ( &$cleared ) {
				++$cleared;
			}
		);
		eval( 'class WpFastestCache {} function wpo_cache_flush() { throw new Exception( "broken cache plugin" ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

		$this->assertSame( array( 'WP Fastest Cache' ), Metricet_Compat::purge_page_caches(), 'A cache plugin that fails is skipped, not reported.' );
		$this->assertSame( 1, $cleared );
	}
}
