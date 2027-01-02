<?php
/**
 * Entry point for importing from other plugins.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Importer.
 */
class Importer {

	/**
	 * Importers whose data was found on this site.
	 *
	 * @return Import\Base[] By key.
	 */
	public static function available() {
		$list = array();
		foreach ( array( Import\Polylang::class, Import\Wpml::class, Import\Translatepress::class ) as $class_name ) {
			if ( class_exists( $class_name ) ) {
				$importer = new $class_name();
				if ( $importer->is_available() ) {
					$list[ $importer->key() ] = $importer;
				}
			}
		}
		return $list;
	}

	/**
	 * Runs one step.
	 *
	 * @param string $source  Importer key.
	 * @param int    $offset  Position to continue from.
	 * @param bool   $dry_run Whether to count only.
	 * @return array|\WP_Error done, next, counts, notes.
	 */
	public static function run( $source, $offset, $dry_run ) {
		$importer = self::available()[ $source ] ?? null;
		if ( ! $importer ) {
			return new \WP_Error( 'liberonda_translate_import', __( 'Nothing to import from this plugin.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		return $importer->step( max( 0, $offset ), $dry_run );
	}
}
