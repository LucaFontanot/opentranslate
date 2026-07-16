<?php
/**
 * PHPUnit bootstrap for WP OpenTranslate.
 *
 * Requires the WordPress PHPUnit test suite.
 * Install: composer require --dev wp-phpunit/wp-phpunit
 *
 * Set WP_TESTS_DIR environment variable or define below.
 */

// Path to WordPress test environment.
$_tests_dir = getenv('WP_TESTS_DIR');

if (!$_tests_dir) {
    // Common locations.
    $candidates = array(
        dirname(__DIR__) . '/wp/vendor/wp-phpunit/wp-phpunit',
        '/tmp/wordpress-tests-lib',
        '/tmp/wordpress-tests/phpunit',
    );
    foreach ($candidates as $candidate) {
        if (file_exists($candidate . '/includes/functions.php')) {
            $_tests_dir = $candidate;
            break;
        }
    }
}

if (!$_tests_dir) {
    die("ERROR: WordPress test environment not found. Set WP_TESTS_DIR environment variable.\n");
}

// Load the WordPress test functions.
require_once $_tests_dir . '/includes/functions.php';

/**
 * Manually load our plugin.
 */
function _manually_load_plugin()
{
    require_once dirname(__DIR__) . '/wp-opentranslate.php';
}

tests_add_filter('muplugins_loaded', '_manually_load_plugin');

// Bootstrap WordPress tests.
require_once $_tests_dir . '/includes/bootstrap.php';

// Ensure our tables exist.
\WPOpenTranslate\DB::create_tables();
