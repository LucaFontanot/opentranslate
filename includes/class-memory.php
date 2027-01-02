<?php
/**
 * Translation memory.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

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
	 * Option with the default language the plain hashes belong to: code, locale, and done, which is
	 * false while the sentences are filed again.
	 */
	const FILED = 'liberonda_translate_memory_language';

	/**
	 * Lock for databases without GET_LOCK().
	 */
	const LOCK = 'liberonda_translate_memory_lock';

	/**
	 * Whether this request has waited for another process in vain. It does not wait again.
	 *
	 * @var bool
	 */
	private $has_waited = false;

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_filter( 'pre_update_option_' . Languages::OPTION, array( $this, 'keep_default' ), 10, 2 );
		add_action( 'update_option_' . Languages::OPTION, array( $this, 'is_filed' ), 20, 0 );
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
	 * @return bool False if nothing was stored.
	 */
	public function store( $lang, array $pairs, $from = '', $force = false ) {
		global $wpdb;
		if ( ! $force && get_current_user_id() && ! current_user_can( 'liberonda_translate_translate' ) ) {
			return false;
		}
		if ( ! $this->is_filed() ) {
			return false;
		}
		$table  = Install::table( 'memory' );
		$stored = false;
		foreach ( array_chunk( $pairs, 200 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $pair ) {
				if ( '' === trim( $pair[0] ) || '' === trim( $pair[1] ) ) {
					continue;
				}
				$values[] = $wpdb->prepare( '(%s,%s,%s,%s,%d)', $lang, self::key( $pair[0], $from ), $pair[0], $pair[1], empty( $pair[2] ) ? 0 : 1 );
			}
			if ( $values ) {
				$done   = $wpdb->query( "INSERT INTO $table (lang,hash,source,target,machine) VALUES " . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE target = IF( VALUES(machine) = 1 AND machine = 0, target, VALUES(target) ), machine = LEAST( machine, VALUES(machine) )' ); // phpcs:ignore WordPress.DB
				$stored = $stored || false !== $done;
			}
		}
		return $stored;
	}

	/**
	 * Writes down the default language before the list of languages changes, on sites that have not done it yet.
	 *
	 * @param mixed $new Languages after.
	 * @param mixed $old Languages before.
	 * @return mixed Languages after.
	 */
	public function keep_default( $new, $old ) {
		$old = is_array( $old ) ? (array) reset( $old ) : array();
		if ( ! empty( $old['code'] ) && ! get_option( self::FILED ) ) {
			self::file_under( $old );
		}
		return $new;
	}

	/**
	 * Saves the default language the plain hashes belong to.
	 *
	 * @param array $language Language.
	 * @param bool  $done     Whether all its sentences are filed.
	 */
	private static function file_under( array $language, $done = true ) {
		update_option(
			self::FILED,
			array(
				'code'   => $language['code'],
				'locale' => $language['locale'] ?? '',
				'done'   => $done,
			),
			true
		);
	}

	/**
	 * Whether every sentence is filed under the present default language. If not, files them again:
	 * those of the old one would answer for the new one. The default language can change only as long
	 * as no page is translated.
	 *
	 * @return bool False when it cannot be done now. The memory must not be used then.
	 */
	public function is_filed() {
		$languages = Plugin::languages();
		$new       = (array) $languages->get( $languages->default_code() );
		$filed     = get_option( self::FILED );
		if ( empty( $new['code'] ) ) {
			return true;
		}
		if ( ! $filed ) {
			self::file_under( $new );
			return true;
		}
		if ( self::is_same( $filed, $new ) ) {
			return true;
		}
		$lock = $this->lock();
		if ( ! $lock ) {
			return false;
		}
		try {
			// Another process may have finished it while this one waited.
			wp_cache_delete( 'alloptions', 'options' );
			$filed = get_option( self::FILED );
			if ( ( array_column( (array) get_option( Languages::OPTION ), 'code' )[0] ?? '' ) !== $new['code'] ) {
				return false; // The default language has changed since this process read it.
			}
			if ( self::is_same( $filed, $new ) ) {
				return true;
			}
			// Finish or take back what was interrupted. After that only the sentences of this language have plain hashes.
			if ( ! $filed['done'] && ! $this->refile( 'in', $filed['code'] ) ) {
				return false;
			}
			// With the same locale it is the same language with another code.
			if ( $filed['code'] !== $new['code'] && $filed['locale'] !== $new['locale'] ) {
				// First out, then in: a sentence can be written the same in both languages.
				self::file_under( $filed, false );
				if ( ! $this->refile( 'out', $filed['code'] ) ) {
					return false;
				}
				self::file_under( $new, false );
				if ( ! $this->refile( 'in', $new['code'] ) ) {
					return false;
				}
			}
			self::file_under( $new );
			return true;
		} finally {
			$this->unlock( $lock );
		}
	}

	/**
	 * Whether the memory is filed under a language, and completely.
	 *
	 * @param array $filed    Value of the option.
	 * @param array $language Language.
	 * @return bool
	 */
	private static function is_same( array $filed, array $language ) {
		return $filed['done'] && $filed['code'] === $language['code'] && $filed['locale'] === $language['locale'];
	}

	/**
	 * Takes the lock, so that two processes do not file the sentences at the same time.
	 *
	 * @return string What unlock() needs. Empty: another process has it.
	 */
	private function lock() {
		global $wpdb;
		// The database frees this one when the process that holds it dies.
		$name  = 'liberonda_translate_' . md5( DB_NAME . Install::table( 'memory' ) );
		$quiet = $wpdb->suppress_errors( true );
		$got   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $this->has_waited ? 0 : 10 ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $quiet );
		if ( null !== $got ) {
			$this->has_waited = $this->has_waited || ! $got;
			return $got ? $name : '';
		}
		// Not every database has it. Written without add_option(), which can succeed twice at once.
		$token = time() . '.' . wp_generate_password( 12, false );
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $token ) ) ) { // phpcs:ignore WordPress.DB
			return $token;
		}
		$old = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); // phpcs:ignore WordPress.DB
		// The process that held it was interrupted.
		if ( (int) $old < time() - 10 * MINUTE_IN_SECONDS && $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, self::LOCK, $old ) ) ) { // phpcs:ignore WordPress.DB
			return $token;
		}
		return '';
	}

	/**
	 * Gives the lock back.
	 *
	 * @param string $lock Answer of lock().
	 */
	private function unlock( $lock ) {
		global $wpdb;
		if ( 0 === strpos( $lock, 'liberonda_translate_' ) ) {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, $lock ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * One step of a change of the default language. It can be repeated: rows that are done are left alone.
	 *
	 * @param string $step "out" for the sentences of the old language, "in" for those of the new one.
	 * @param string $code Code of that language.
	 * @return bool
	 */
	private function refile( $step, $code ) {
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
				if ( ( 'out' === $step ? $plain : self::foreign( $plain, $code ) ) === $row->hash ) {
					$ids[ $last ] = $row->hash;
					$case        .= $wpdb->prepare( ' WHEN %d THEN %s', $last, 'out' === $step ? self::foreign( $plain, $code ) : $plain );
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
