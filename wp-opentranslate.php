<?php
/**
 * WP OpenTranslate — 100% free and open source multilingual plugin for WordPress.
 *
 * @package           WPOpenTranslate
 * @author            OpenTranslate Contributors
 * @license           GPL-2.0-or-later
 * @link              https://github.com/opentranslate/wp-opentranslate
 *
 * @wordpress-plugin
 * Plugin Name:       WP OpenTranslate
 * Plugin URI:        https://github.com/opentranslate/wp-opentranslate
 * Description:       Unlimited multilingual translations for WordPress — visual editor, string-based architecture, no content duplication, complete SEO support. 100% free forever.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            OpenTranslate Contributors
 * Author URI:        https://opentranslate.org
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-opentranslate
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Detect HTTPS behind reverse proxies (nginx, Hestia, Cloudflare, etc).
 *
 * Many hosting panels terminate TLS at the proxy and forward plain HTTP
 * to PHP-FPM.  Without this fix, is_ssl() returns false, the siteurl
 * option may be http://, cookies lack the Secure flag, and generated
 * URLs use the wrong scheme.  We set $_SERVER['HTTPS'] early so every
 * WordPress function that relies on it behaves correctly.
 */
if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] ) {
	$_SERVER['HTTPS'] = 'on';
} elseif ( isset( $_SERVER['HTTP_X_FORWARDED_SSL'] ) && 'on' === $_SERVER['HTTP_X_FORWARDED_SSL'] ) {
	$_SERVER['HTTPS'] = 'on';
} elseif ( isset( $_SERVER['HTTP_CF_VISITOR'] ) ) {
	// Cloudflare: "{\"scheme\":\"https\"}"
	$cf = json_decode( stripslashes( $_SERVER['HTTP_CF_VISITOR'] ), true );
	if ( ! empty( $cf['scheme'] ) && 'https' === $cf['scheme'] ) {
		$_SERVER['HTTPS'] = 'on';
	}
}

/**
 * Current plugin version.
 */
define( 'WPOT_VERSION', '0.1.0' );

/**
 * Database schema version — bump when tables change.
 */
define( 'WPOT_DB_VERSION', '1.0.0' );

/**
 * Absolute path to the plugin directory.
 */
define( 'WPOT_PATH', plugin_dir_path( __FILE__ ) );

/**
 * URL to the plugin directory.
 */
define( 'WPOT_URL', plugin_dir_url( __FILE__ ) );

/**
 * Plugin base name (used for plugin action links etc).
 */
define( 'WPOT_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Minimum PHP version required.
 */
define( 'WPOT_MIN_PHP', '7.4' );

/**
 * Minimum WordPress version required.
 */
define( 'WPOT_MIN_WP', '6.0' );

/**
 * Autoloader — simple PSR-4-ish loader for our namespace.
 */
spl_autoload_register( 'wpot_autoload' );

function wpot_autoload( $class ) {
	// Only autoload our own classes.
	if ( 0 !== strpos( $class, 'WPOpenTranslate\\' ) ) {
		return;
	}

	// Strip base namespace.
	$relative_class = substr( $class, strlen( 'WPOpenTranslate\\' ) );

	// Replace namespace separators with directory separators.
	$relative_class = str_replace( '\\', '/', $relative_class );

	// Convert underscores to hyphens in class names for WordPress-style filenames.
	// e.g. String_Extractor -> class-wpot-string-extractor.php
	$parts = explode( '/', $relative_class );
	$class_name = array_pop( $parts );
	$class_name = str_replace( '_', '-', $class_name );
	$class_name = strtolower( $class_name );

	// Determine subdirectory prefix for non-standard namespaces.
	$subdir = '';
	if ( ! empty( $parts ) ) {
		$subdir = strtolower( implode( '/', $parts ) ) . '/';
	}

	$filename = 'class-wpot-' . $subdir . $class_name . '.php';

	$file = WPOT_PATH . 'includes/' . $filename;

	if ( file_exists( $file ) ) {
		require_once $file;
	}
}

/**
 * Load the plugin core.
 */
require_once WPOT_PATH . 'includes/class-wpot-core.php';

/**
 * Boot the plugin on plugins_loaded.
 */
function wpot_init() {
	// Check requirements.
	if ( version_compare( PHP_VERSION, WPOT_MIN_PHP, '<' ) ) {
		add_action( 'admin_notices', 'wpot_php_version_notice' );
		return;
	}
	if ( version_compare( $GLOBALS['wp_version'], WPOT_MIN_WP, '<' ) ) {
		add_action( 'admin_notices', 'wpot_wp_version_notice' );
		return;
	}

	WPOpenTranslate\Core::instance()->boot();
}
add_action( 'plugins_loaded', 'wpot_init', 5 );

function wpot_php_version_notice() {
	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		sprintf(
			/* translators: 1: required PHP version, 2: current PHP version */
			esc_html__( 'WP OpenTranslate requires PHP %1$s or higher. Your server runs PHP %2$s.', 'wp-opentranslate' ),
			esc_html( WPOT_MIN_PHP ),
			esc_html( PHP_VERSION )
		)
	);
}

function wpot_wp_version_notice() {
	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		sprintf(
			/* translators: 1: required WP version, 2: current WP version */
			esc_html__( 'WP OpenTranslate requires WordPress %1$s or higher. You are running WordPress %2$s.', 'wp-opentranslate' ),
			esc_html( WPOT_MIN_WP ),
			esc_html( $GLOBALS['wp_version'] )
		)
	);
}

/**
 * Activation hook — create DB tables, flush rewrite rules.
 */
register_activation_hook( __FILE__, 'wpot_activate' );
function wpot_activate() {
	require_once WPOT_PATH . 'includes/class-wpot-db.php';
	\WPOpenTranslate\DB::create_tables();
	set_transient( 'wpot_activation_notice', true, 30 );

	// Flag a one-time backfill so content that already existed becomes
	// translatable without a manual re-save. Handled on the next admin
	// request by String_Extractor::maybe_backfill_existing_content().
	update_option( 'wpot_backfill_pending', 1 );

	flush_rewrite_rules();
}

/**
 * Deactivation hook — flush rewrite rules only.
 */
register_deactivation_hook( __FILE__, 'wpot_deactivate' );
function wpot_deactivate() {
	flush_rewrite_rules();
}
