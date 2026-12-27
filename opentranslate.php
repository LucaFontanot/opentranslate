<?php
/**
 * Plugin Name:       OpenTranslate
 * Description:       Free and open multilingual plugin. Translate page by page in the native editor or sentence by sentence, with translated URLs, SEO, WooCommerce and optional machine translation.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            OpenTranslate Contributors
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       opentranslate
 * Domain Path:       /languages
 *
 * @package OpenTranslate
 */

defined( 'ABSPATH' ) || exit;

define( 'OPENTRANSLATE_VERSION', '1.0.0' );
define( 'OPENTRANSLATE_DB_VERSION', '2' );
define( 'OPENTRANSLATE_FILE', __FILE__ );
define( 'OPENTRANSLATE_PATH', plugin_dir_path( __FILE__ ) );
define( 'OPENTRANSLATE_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'OpenTranslate\\' ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class_name, 14 ) );
		$name  = 'class-' . strtolower( str_replace( '_', '-', array_pop( $parts ) ) ) . '.php';
		$dir   = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$file  = OPENTRANSLATE_PATH . 'includes/' . $dir . $name;
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

require OPENTRANSLATE_PATH . 'includes/functions.php';

register_activation_hook( __FILE__, array( 'OpenTranslate\\Install', 'activate' ) );

add_action( 'plugins_loaded', array( 'OpenTranslate\\Plugin', 'boot' ), 1 );
