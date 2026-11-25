<?php
/**
 * PHPUnit bootstrap.
 *
 * WordPress, the WordPress test library, and BuddyPress are all installed by
 * Composer. See tests/README.md.
 */

$bpges_root = dirname( __DIR__ );

if ( ! file_exists( $bpges_root . '/vendor/wp-phpunit/wp-phpunit/includes/functions.php' ) ) {
	echo "Test dependencies not found. Run `composer install` first.\n";
	exit( 1 );
}

require_once $bpges_root . '/vendor/autoload.php';

/*
 * These are environment variables because WordPress and BuddyPress are each
 * installed in a separate PHP process. WP_TESTS_DIR is set unconditionally, so
 * that a value meant for another project's test suite is not picked up.
 */
putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );
putenv( 'WP_TESTS_DIR=' . $bpges_root . '/vendor/wp-phpunit/wp-phpunit' );

define( 'BP_TESTS_DIR', $bpges_root . '/vendor/buddypress/buddypress-src/tests/phpunit/' );

require_once BP_TESTS_DIR . 'includes/define-constants.php';
require_once WP_TESTS_DIR . '/includes/functions.php';

function _bootstrap_plugins() {
	require BP_TESTS_DIR . 'includes/loader.php';
	require dirname( __DIR__ ) . '/bp-activity-subscription.php';
	require __DIR__ . '/includes/ges-mock-mailer.php';

	require dirname( __DIR__ ) . '/admin.php';
	bpges_install_subscription_table();
	bpges_install_queued_items_table();
}
tests_add_filter( 'muplugins_loaded', '_bootstrap_plugins' );

require WP_TESTS_DIR . '/includes/bootstrap.php';

require BP_TESTS_DIR . 'includes/testcase.php';
