<?php
/**
 * Loads integrations with other plugins.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Compat.
 */
class Compat {

	/**
	 * Loads each integration only when its plugin is active.
	 */
	public function hooks() {
		add_action(
			'plugins_loaded',
			static function () {
				$list = array(
					Compat\Woocommerce::class => class_exists( 'WooCommerce' ),
					Compat\Seo_Plugins::class => defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) || defined( 'SEOPRESS_VERSION' ),
					Compat\Elementor::class   => defined( 'ELEMENTOR_VERSION' ),
				);
				foreach ( $list as $class_name => $active ) {
					if ( $active && class_exists( $class_name ) ) {
						( new $class_name() )->hooks();
					}
				}
			},
			20
		);
	}
}
