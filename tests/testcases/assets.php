<?php

/**
 * @group assets
 */
class BPGES_Tests_Assets extends BP_UnitTestCase {
	public function test_options_panel_script_should_be_local() {
		require_once __DIR__ . '/../../screen.php';

		add_filter( 'bpges_use_new_options_panel', '__return_true' );
		do_action( 'bp_enqueue_scripts' );
		remove_filter( 'bpges_use_new_options_panel', '__return_true' );

		$handle = 'bpges-options-panel';
		$this->assertTrue( wp_script_is( $handle, 'enqueued' ) );

		$relative = 'bp-activity-subscription-panel.js';
		$src      = wp_scripts()->registered[ $handle ]->src;
		$this->assertStringEndsWith( $relative, $src );
		$this->assertSame( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( $src, PHP_URL_HOST ) );
		$this->assertFileExists( dirname( dirname( __DIR__ ) ) . '/' . $relative );
	}
}
