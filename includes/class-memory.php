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
	 * Option with the changes of the default language that are not finished: old code, new code, step.
	 */
	const REFILE = 'opentranslate_refile';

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
		if ( ! $this->is_filed() ) {
			return array();
		}
		$hashes = array();
		$texts  = array();
		foreach ( $sources as $source ) {
			$hashes[ self::key( $source, $from ) ] = Segmenter::hash( $source );
			$texts[ Segmenter::hash( $source ) ]   = $source;
		}
		$found = array();
		foreach ( array_chunk( array_map( 'strval', array_keys( $hashes ) ), 500 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT hash, target, machine FROM ' . Install::table( 'memory' ) . " WHERE lang = %s AND hash IN ($in)", array_merge( array( $lang ), $chunk ) ) ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $row ) {
				if ( $row->machine && ! Machine::has_same_shortcodes( $texts[ $hashes[ $row->hash ] ], $row->target ) ) {
					continue; // Stored before the attributes of shortcodes were compared.
				}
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
		if ( ! $this->is_filed() ) {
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
		$old = is_array( $old ) ? (array) reset( $old ) : array();
		$new = is_array( $new ) ? (array) reset( $new ) : array();
		if ( empty( $old['code'] ) || empty( $new['code'] ) || $old['code'] === $new['code'] || ( $old['locale'] ?? '' ) === ( $new['locale'] ?? '' ) ) {
			return; // The same language, perhaps with another code.
		}
		// Written down first: whatever interrupts the work, the next use of the memory goes on with it.
		$changes   = (array) get_option( self::REFILE, array() );
		$changes[] = array( $old['code'], $new['code'], 'out' );
		update_option( self::REFILE, $changes, true );
		$this->is_filed();
	}

	/**
	 * Whether every sentence is filed under the present default language. Finishes what is left to do.
	 *
	 * @return bool False when it cannot be finished now. The memory must not be used then.
	 */
	private function is_filed() {
		global $wpdb;
		if ( empty( wp_load_alloptions()[ self::REFILE ] ) ) {
			return true;
		}
		// The database frees the lock when the process that holds it dies.
		$lock = 'ot_' . md5( DB_NAME . Install::table( 'memory' ) );
		if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ) ) { // phpcs:ignore WordPress.DB
			return false;
		}
		try {
			// Another process may have finished it while this one waited.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::REFILE, 'options' );
			$changes = (array) get_option( self::REFILE, array() );
			while ( $changes ) {
				list( $old, $new, $step ) = $changes[0];
				if ( ! $this->refile( $step, $old, $new ) ) {
					return false;
				}
				// First out, then in: a sentence can be written the same in both languages.
				if ( 'out' === $step ) {
					$changes[0][2] = 'in';
				} else {
					array_shift( $changes );
				}
				if ( $changes ) {
					update_option( self::REFILE, $changes, true );
				} else {
					delete_option( self::REFILE );
				}
			}
			return true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * One step of a change of the default language. It can be repeated: rows that are done are left alone.
	 *
	 * @param string $step "out" for the sentences of the old language, "in" for those of the new one.
	 * @param string $old  Language code.
	 * @param string $new  Language code.
	 * @return bool
	 */
	private function refile( $step, $old, $new ) {
		global $wpdb;
		$table = Install::table( 'memory' );
		$last  = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, hash, source FROM %i WHERE id > %d ORDER BY id LIMIT 500', $table, $last ) ); // phpcs:ignore WordPress.DB
			if ( $wpdb->last_error || ! is_array( $rows ) ) {
				return false;
			}
			$more = 500 === count( $rows );
			$case = '';
			$ids  = array();
			foreach ( $rows as $row ) {
				$last  = (int) $row->id;
				$plain = Segmenter::hash( $row->source );
				if ( ( 'out' === $step ? $plain : self::foreign( $plain, $new ) ) === $row->hash ) {
					$ids[ $last ] = $row->hash;
					$case        .= $wpdb->prepare( ' WHEN %d THEN %s', $last, 'out' === $step ? self::foreign( $plain, $old ) : $plain );
				}
			}
			if ( $ids ) {
				$in = implode( ',', array_keys( $ids ) );
				if ( false === $wpdb->query( "UPDATE IGNORE $table SET hash = CASE id$case END WHERE id IN ($in)" ) ) { // phpcs:ignore WordPress.DB
					return false;
				}
				if ( 'out' === $step ) {
					// What could not move is there twice. It must not stay and answer for the new language.
					$hashes = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
					if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE id IN ($in) AND hash IN ($hashes)", array_values( $ids ) ) ) ) { // phpcs:ignore WordPress.DB
						return false;
					}
				}
			}
		} while ( $more );
		return true;
	}
}
