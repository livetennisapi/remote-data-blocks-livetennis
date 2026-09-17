<?php

require_once __DIR__ . '/../vendor/autoload.php';
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', __DIR__ . '/../vendor/yoast/phpunit-polyfills' );
$tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/wordpress-phpunit';
require_once $tests_dir . '/includes/functions.php';
tests_add_filter( 'muplugins_loaded', function () {
	require WP_PLUGIN_DIR . '/remote-data-blocks/remote-data-blocks.php';
	require __DIR__ . '/../remote-data-blocks-livetennis.php';
	require __DIR__ . '/../inc/Query.php';
} );
require $tests_dir . '/includes/bootstrap.php';
