<?php
/**
 * Translation memory.
 *
 * @package OpenTranslate
 */

namespace OpenTranslate;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers every translated sentence so that it is never translated twice.
 */
class Memory {

	/**
	 * Finds known translations.
	 *
	 * @param string   $lang    Language code.
	 * @param string[] $sources Source texts.
	 * @return array[] Keyed by hash: t (translation), m (1 when machine made).
	 */
	public function find( $lang, array $sources ) {
		global $wpdb;
		$hashes = array_values( array_unique( array_map( array( Segmenter::class, 'hash' ), $sources ) ) );
		$found  = array();
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT hash, target, machine FROM ' . Install::table( 'memory' ) . " WHERE lang = %s AND hash IN ($in)", array_merge( array( $lang ), $chunk ) ) ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $row ) {
				$found[ $row->hash ] = array(
					't' => $row->target,
					'm' => (int) $row->machine,
				);
			}
		}
		return $found;
	}

	/**
	 * Stores translations. A machine translation never replaces a human one. Only translators
	 * teach the memory, because it fills new sentences on pages written by other people.
	 *
	 * @param string  $lang  Language code.
	 * @param array[] $pairs List of source, target, machine.
	 */
	public function store( $lang, array $pairs ) {
		global $wpdb;
		if ( get_current_user_id() && ! current_user_can( 'opentranslate_translate' ) ) {
			return;
		}
		$table = Install::table( 'memory' );
		foreach ( array_chunk( $pairs, 200 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $pair ) {
				if ( '' === trim( $pair[0] ) || '' === trim( $pair[1] ) ) {
					continue;
				}
				$values[] = $wpdb->prepare( '(%s,%s,%s,%s,%d)', $lang, Segmenter::hash( $pair[0] ), $pair[0], $pair[1], empty( $pair[2] ) ? 0 : 1 );
			}
			if ( $values ) {
				$wpdb->query( "INSERT INTO $table (lang,hash,source,target,machine) VALUES " . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE target = IF( VALUES(machine) = 1 AND machine = 0, target, VALUES(target) ), machine = LEAST( machine, VALUES(machine) )' ); // phpcs:ignore WordPress.DB
			}
		}
	}
}
