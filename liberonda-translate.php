<?php
/**
 * Plugin Name:       Liberonda Translate – Multilingual Sites
 * Description:       Free and open multilingual plugin. Translate page by page in the native editor or sentence by sentence, with translated URLs, SEO, WooCommerce and optional machine translation.
 * Version:           2.3.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Luca Fontanot
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       liberonda-translate
 * Domain Path:       /languages
 *
 * @package Liberonda\Translate
 */

defined( 'ABSPATH' ) || exit;

define( 'LIBERONDA_TRANSLATE_VERSION', '2.3.0' );
define( 'LIBERONDA_TRANSLATE_DB_VERSION', '1' );
define( 'LIBERONDA_TRANSLATE_FILE', __FILE__ );
define( 'LIBERONDA_TRANSLATE_PATH', plugin_dir_path( __FILE__ ) );
define( 'LIBERONDA_TRANSLATE_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'Liberonda\\Translate\\' ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class_name, 20 ) );
		$name  = 'class-' . strtolower( str_replace( '_', '-', array_pop( $parts ) ) ) . '.php';
		$dir   = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$file  = LIBERONDA_TRANSLATE_PATH . 'includes/' . $dir . $name;
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

require LIBERONDA_TRANSLATE_PATH . 'includes/functions.php';

register_activation_hook( __FILE__, array( 'Liberonda\\Translate\\Install', 'activate' ) );

add_action( 'plugins_loaded', array( 'Liberonda\\Translate\\Plugin', 'boot' ), 1 );
