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
 *
 * Rows do not say which language a sentence comes from. Those of the default language are found
 * by the hash of the sentence, those of another language by a hash that includes its code. So
 * nothing written for one language can answer for another.
 */
class Memory {

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action( 'update_option_' . Languages::OPTION, array( $this, 'follow_default' ), 10, 2 );
	}

	/**
	 * Key of a sentence.
	 *
	 * @param string $text Sentence.
	 * @param string $from Code of its language. Empty: the default one.
	 * @return string
	 */
	private static function key( $text, $from ) {
		$hash = Segmenter::hash( $text );
		return '' === $from || Plugin::languages()->default_code() === $from ? $hash : self::foreign( $hash, $from );
	}

	/**
	 * Key of a sentence in a language that is not the default one.
	 *
	 * @param string $hash Segmenter::hash() of the sentence.
	 * @param string $from Language code.
	 * @return string
	 */
	private static function foreign( $hash, $from ) {
		return md5( $from . "\n" . $hash );
	}

	/**
	 * Finds known translations.
	 *
	 * @param string   $lang    Language code.
	 * @param string[] $sources Source texts.
	 * @param string   $from    Code of the language of the texts. Empty: the default one.
	 * @return array[] Keyed by Segmenter::hash(): t (translation), m (1 when machine made).
	 */
	public function find( $lang, array $sources, $from = '' ) {
		global $wpdb;
		$hashes = array();
		foreach ( $sources as $source ) {
			$hashes[ self::key( $source, $from ) ] = Segmenter::hash( $source );
		}
		$found = array();
		foreach ( array_chunk( array_map( 'strval', array_keys( $hashes ) ), 500 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT hash, target, machine FROM ' . Install::table( 'memory' ) . " WHERE lang = %s AND hash IN ($in)", array_merge( array( $lang ), $chunk ) ) ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $row ) {
				$found[ $hashes[ $row->hash ] ] = array(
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
	 * @param string  $from  Code of the language of the sources. Empty: the default one.
	 * @param bool    $force Whether to skip the check of the current user.
	 */
	public function store( $lang, array $pairs, $from = '', $force = false ) {
		global $wpdb;
		if ( ! $force && get_current_user_id() && ! current_user_can( 'opentranslate_translate' ) ) {
			return;
		}
		$table = Install::table( 'memory' );
		foreach ( array_chunk( $pairs, 200 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $pair ) {
				if ( '' === trim( $pair[0] ) || '' === trim( $pair[1] ) ) {
					continue;
				}
				$values[] = $wpdb->prepare( '(%s,%s,%s,%s,%d)', $lang, self::key( $pair[0], $from ), $pair[0], $pair[1], empty( $pair[2] ) ? 0 : 1 );
			}
			if ( $values ) {
				$wpdb->query( "INSERT INTO $table (lang,hash,source,target,machine) VALUES " . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE target = IF( VALUES(machine) = 1 AND machine = 0, target, VALUES(target) ), machine = LEAST( machine, VALUES(machine) )' ); // phpcs:ignore WordPress.DB
			}
		}
	}

	/**
	 * Files the sentences again when the default language changes, which is possible only as
	 * long as no page is translated. Without this, those of the old one would answer for the new one.
	 *
	 * @param mixed $old Languages before.
	 * @param mixed $new Languages after.
	 */
	public function follow_default( $old, $new ) {
		global $wpdb;
		$old = is_array( $old ) ? (array) reset( $old ) : array();
		$new = is_array( $new ) ? (array) reset( $new ) : array();
		if ( empty( $old['code'] ) || empty( $new['code'] ) || $old['code'] === $new['code'] || ( $old['locale'] ?? '' ) === ( $new['locale'] ?? '' ) ) {
			return; // The same language, perhaps with another code.
		}
		$table = Install::table( 'memory' );
		// First out, then in: a sentence can be written the same in both languages.
		foreach ( array( 'out', 'in' ) as $step ) {
			$last = 0;
			do {
				$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, hash, source FROM %i WHERE id > %d ORDER BY id LIMIT 500', $table, $last ) ); // phpcs:ignore WordPress.DB
				$more = 500 === count( $rows );
				$case = '';
				$ids  = array();
				foreach ( $rows as $row ) {
					$last  = (int) $row->id;
					$plain = Segmenter::hash( $row->source );
					$is    = 'out' === $step ? $plain : self::foreign( $plain, $new['code'] );
					if ( $row->hash === $is ) {
						$ids[] = $last;
						$case .= $wpdb->prepare( ' WHEN %d THEN %s', $last, 'out' === $step ? self::foreign( $plain, $old['code'] ) : $plain );
					}
				}
				if ( $ids ) {
					$wpdb->query( "UPDATE IGNORE $table SET hash = CASE id$case END WHERE id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB
				}
			} while ( $more );
		}
	}
}
