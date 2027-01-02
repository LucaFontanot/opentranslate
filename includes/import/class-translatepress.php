<?php
/**
 * Imports from TranslatePress.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate\Import;

use Liberonda\Translate\Linked;
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Segmenter;

defined( 'ABSPATH' ) || exit;

/**
 * TranslatePress has no translated pages: it keeps a dictionary of the texts it found in the
 * HTML. Each segment of the originals is looked up there, and a linked version is built for
 * every post and term with at least one match.
 */
class Translatepress extends Base {

	/**
	 * Fewer than usual: each post brings many texts.
	 */
	const STEP = 25;

	/**
	 * Dictionary of the current step by normalised text: t (translation), m (machine made).
	 *
	 * @var array[]
	 */
	private $dictionary = array();

	/**
	 * Key.
	 *
	 * @return string
	 */
	public function key() {
		return 'translatepress';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label() {
		return 'TranslatePress';
	}

	/**
	 * Whether there is data.
	 *
	 * @return bool
	 */
	public function is_available() {
		foreach ( array_keys( array_slice( $this->languages(), 1, null, true ) ) as $locale ) {
			if ( $this->has_table( $this->table( $locale ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Languages by locale. The code is the one used in addresses.
	 *
	 * @return array[]
	 */
	protected function languages() {
		$settings = self::option( 'trp_settings' );
		$default  = $settings['default-language'] ?? '';
		$rows     = array();
		if ( ! is_string( $default ) || '' === $default ) {
			return $rows;
		}
		foreach ( array_merge( array( $default ), (array) ( $settings['translation-languages'] ?? array() ) ) as $locale ) {
			if ( is_string( $locale ) && '' !== $locale ) {
				$slug            = $settings['url-slugs'][ $locale ] ?? '';
				$rows[ $locale ] = array(
					'code'   => is_string( $slug ) && '' !== $slug ? $slug : $locale,
					'locale' => $locale,
				);
			}
		}
		return $rows;
	}

	/**
	 * Name of a dictionary table, without the site prefix.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	private function table( $locale ) {
		return 'trp_dictionary_' . strtolower( (string) key( $this->languages() ) . '_' . $locale );
	}

	/**
	 * Phases: each kind of object for each language, then the strings of each language.
	 *
	 * @return array[]
	 */
	protected function phases() {
		$phases = array();
		foreach ( array_keys( $this->codes ) as $locale ) {
			if ( $this->is_target( $locale ) && $this->has_table( $this->table( $locale ) ) ) {
				$phases[] = array( 'step_objects', 'post', $locale );
				$phases[] = array( 'step_objects', 'term', $locale );
			}
			if ( $this->is_target( $locale ) && $this->has_table( 'trp_gettext_' . strtolower( $locale ) ) ) {
				$phases[] = array( 'step_strings', $locale );
			}
		}
		return $phases;
	}

	/**
	 * Posts or terms in one language.
	 *
	 * @param string $type    "post" or "term".
	 * @param string $locale  Locale.
	 * @param int    $cursor  Last object ID handled.
	 * @param bool   $dry_run Whether to count only.
	 * @return int|null
	 */
	protected function step_objects( $type, $locale, $cursor, $dry_run ) {
		global $wpdb;
		$lang  = $this->codes[ $locale ];
		$kinds = 'post' === $type ? Plugin::post_types() : Plugin::taxonomies();
		if ( ! $kinds ) {
			return null;
		}
		$sql = 'post' === $type
			? "SELECT ID FROM {$wpdb->posts} WHERE post_type IN (" . self::in( $kinds, '%s' ) . ") AND post_status NOT IN ('trash','auto-draft','inherit') AND ID > %d ORDER BY ID LIMIT %d"
			: "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN (" . self::in( $kinds, '%s' ) . ') AND term_id > %d ORDER BY term_id LIMIT %d';
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, array_merge( $kinds, array( $cursor, static::STEP ) ) ) ) ); // phpcs:ignore WordPress.DB
		if ( ! $ids ) {
			return null;
		}
		'post' === $type ? _prime_post_caches( $ids, false, true ) : update_termmeta_cache( $ids );
		Plugin::versions()->prime( $type, $ids, $lang );

		$sources = array();
		$texts   = array();
		foreach ( $ids as $id ) {
			if ( Plugin::versions()->get( $type, $id, $lang ) ) {
				$this->count( 'skipped' );
				continue;
			}
			$source = Linked::source( $type, $id );
			if ( $source ) {
				$sources[ $id ] = array(
					'slug'  => $source['slug'],
					'texts' => self::texts( $source ),
				);
				$texts          = array_merge( $texts, array_values( $sources[ $id ]['texts'] ) );
			}
		}
		$this->load( $locale, $texts );
		$slugs = $this->slugs( $type, $locale, array_column( $sources, 'slug' ), array_keys( $sources ) );

		foreach ( $sources as $id => $source ) {
			$rows    = array();
			$matched = false;
			foreach ( $source['texts'] as $key => $text ) {
				$hit = $this->translate( $text );
				if ( $hit ) {
					$rows[]  = array(
						'key'     => $key,
						'target'  => $hit['t'],
						'machine' => $hit['m'],
					);
					$matched = $matched || self::normalize( $hit['t'] ) !== self::normalize( $text );
				}
			}
			if ( ! $matched ) {
				continue;
			}
			if ( ! $dry_run ) {
				$data  = array(
					'rows'   => $rows,
					'slug'   => $slugs[ 'i:' . $id ] ?? $slugs[ 's:' . $source['slug'] ] ?? '',
					'status' => 'publish',
				);
				$saved = Plugin::get( 'linked' )->save( $type, $id, $lang, $data );
				if ( is_wp_error( $saved ) ) {
					$this->count( 'errors' );
					continue;
				}
			}
			$this->count( 'post' === $type ? 'posts' : 'terms' );
			$this->count( 'segments', count( $rows ) );
			$this->count( 'segments_missing', count( $source['texts'] ) - count( $rows ) );
		}
		return count( $ids ) < static::STEP ? null : end( $ids );
	}

	/**
	 * Texts of an object, keyed as Linked::save() expects.
	 *
	 * @param array $source Result of Linked::source().
	 * @return string[]
	 */
	private static function texts( array $source ) {
		$texts = array();
		foreach ( array( 'title', 'excerpt' ) as $field ) {
			if ( '' !== trim( $source[ $field ] ) ) {
				$texts[ $field ] = $source[ $field ];
			}
		}
		$texts += Segmenter::extract( $source['content'] );
		foreach ( $source['meta'] as $key => $value ) {
			if ( is_array( json_decode( $value, true ) ) ) {
				$texts += Segmenter::extract( $value, true );
			} else {
				$texts[ 'meta:' . $key ] = $value;
			}
		}
		return $texts;
	}

	/*
	 * Dictionary.
	 */

	/**
	 * Splits a text where TranslatePress does: at every tag.
	 *
	 * @param string $text Text.
	 * @return string[] Texts at even positions, tags at odd ones.
	 */
	private static function pieces( $text ) {
		return (array) preg_split( '/(<[^>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	}

	/**
	 * Loads from the dictionary everything that could match some texts.
	 *
	 * @param string   $locale Locale.
	 * @param string[] $texts  Texts.
	 */
	private function load( $locale, array $texts ) {
		global $wpdb;
		$this->dictionary = array();
		$wanted           = array();
		foreach ( $texts as $text ) {
			$parts = array( $text );
			foreach ( self::pieces( $text ) as $i => $piece ) {
				if ( 0 === $i % 2 ) {
					// In classic content a line break becomes a tag.
					$parts = array_merge( $parts, array( $piece ), explode( "\n", $piece ) );
				}
			}
			foreach ( $parts as $part ) {
				$part = trim( $part );
				if ( '' === $part ) {
					continue;
				}
				// The dictionary holds the text as it was printed: with typographic quotes,
				// and with entities in text but not in attributes.
				foreach ( array( $part, wptexturize( $part ), str_replace( "\n", "<br />\n", wptexturize( $part ) ) ) as $form ) {
					$wanted[ $form ] = true;
					$wanted[ html_entity_decode( $form, ENT_QUOTES, 'UTF-8' ) ] = true;
				}
			}
		}
		$table = $this->table( $locale );
		$block = in_array( 'block_type', $this->columns( $table ), true ) ? 'AND block_type <> 2' : '';
		foreach ( array_chunk( array_map( 'strval', array_keys( $wanted ) ), 500 ) as $chunk ) {
			// Reviewed translations (2) come last and replace machine made ones (1).
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT original, translated, status FROM %i WHERE original IN (' . self::in( $chunk, '%s' ) . ") AND status IN (1,2,3) AND translated <> '' $block ORDER BY status = 2, id", array_merge( array( $wpdb->prefix . $table ), $chunk ) ) ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $row ) {
				$key = self::normalize( $row->original );
				if ( 2 === (int) $row->status || empty( $this->dictionary[ $key ] ) || $this->dictionary[ $key ]['m'] ) {
					$this->dictionary[ $key ] = array(
						't' => $row->translated,
						'm' => 1 === (int) $row->status,
					);
				}
			}
		}
	}

	/**
	 * Form in which two texts can be compared, whatever WordPress did to print them.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalize( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' );
		$text = str_replace(
			array( '‘', '’', '‚', '′', '“', '”', '„', '″', '–', '—', '…', '×', "\xC2\xA0", '<br />', '<br/>' ),
			array( "'", "'", "'", "'", '"', '"', '"', '"', '-', '-', '...', 'x', ' ', '<br>', '<br>' ),
			$text
		);
		return trim( (string) preg_replace( array( '/-{2,3}/', '/\s+/u' ), array( '-', ' ' ), $text ) );
	}

	/**
	 * Translates a segment: whole, or piece by piece when it has tags or line breaks. A
	 * sentence is never left half translated.
	 *
	 * @param string $text Segment.
	 * @return array|null t (translation), m (machine made).
	 */
	private function translate( $text ) {
		$hit = $this->find( $text );
		if ( $hit ) {
			return $hit;
		}
		$machine = false;
		$pieces  = self::pieces( $text );
		foreach ( $pieces as $i => $piece ) {
			if ( 1 === $i % 2 || ! self::has_words( $piece ) ) {
				continue;
			}
			$hit = $this->find( $piece );
			if ( ! $hit && false !== strpos( $piece, "\n" ) ) {
				$hit = $this->translate_lines( $piece );
			}
			if ( ! $hit ) {
				return null;
			}
			$pieces[ $i ] = $hit['t'];
			$machine      = $machine || $hit['m'];
		}
		return array(
			't' => implode( '', $pieces ),
			'm' => $machine,
		);
	}

	/**
	 * Translates a text line by line.
	 *
	 * @param string $text Text without tags.
	 * @return array|null
	 */
	private function translate_lines( $text ) {
		$machine = false;
		$lines   = explode( "\n", $text );
		foreach ( $lines as $i => $line ) {
			if ( ! self::has_words( $line ) ) {
				continue;
			}
			$hit = $this->find( $line );
			if ( ! $hit ) {
				return null;
			}
			$lines[ $i ] = $hit['t'];
			$machine     = $machine || $hit['m'];
		}
		return array(
			't' => implode( "\n", $lines ),
			'm' => $machine,
		);
	}

	/**
	 * Whether a text has something to translate.
	 *
	 * @param string $text Text without tags.
	 * @return bool
	 */
	private static function has_words( $text ) {
		return (bool) preg_match( '/\p{L}/u', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Looks a text up, keeping the white space around it.
	 *
	 * @param string $text Text.
	 * @return array|null
	 */
	private function find( $text ) {
		$hit = $this->dictionary[ self::normalize( $text ) ] ?? null;
		if ( ! $hit ) {
			return null;
		}
		$core = trim( $text );
		$new  = trim( $hit['t'] );
		if ( false === strpos( $core, '<' ) && false !== stripos( $core, '&lt;' ) ) {
			$new = str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $new );
		}
		$at       = (int) strpos( $text, $core );
		$hit['t'] = substr( $text, 0, $at ) . $new . substr( $text, $at + strlen( $core ) );
		return $hit;
	}

	/**
	 * Translated slugs, from the tables of recent versions or the meta of older ones.
	 *
	 * @param string   $type   "post" or "term".
	 * @param string   $locale Locale.
	 * @param string[] $slugs  Original slugs.
	 * @param int[]    $ids    Object IDs.
	 * @return string[] Translated slugs, keyed "s:" plus original slug, or "i:" plus object ID.
	 */
	private function slugs( $type, $locale, array $slugs, array $ids ) {
		global $wpdb;
		$list = array();
		if ( ! $ids ) {
			return $list;
		}
		// phpcs:disable WordPress.DB
		if ( $this->has_table( 'trp_slug_originals' ) && $this->has_table( 'trp_slug_translations' ) ) {
			$wanted = array();
			foreach ( $slugs as $slug ) {
				$wanted[ urldecode( $slug ) ] = $slug;
				$wanted[ $slug ]              = $slug;
			}
			$keys = array_map( 'strval', array_keys( $wanted ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT o.original, t.translated FROM %i o JOIN %i t ON t.original_id = o.id WHERE o.type = %s AND t.language = %s AND t.status <> 0 AND t.translated <> '' AND o.original IN (" . self::in( $keys, '%s' ) . ')', array_merge( array( $wpdb->prefix . 'trp_slug_originals', $wpdb->prefix . 'trp_slug_translations', $type, $locale ), $keys ) ) );
			foreach ( (array) $rows as $row ) {
				if ( isset( $wanted[ $row->original ] ) ) {
					$list[ 's:' . $wanted[ $row->original ] ] = $row->translated;
				}
			}
		}
		$table = 'post' === $type ? $wpdb->postmeta : $wpdb->termmeta;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT {$type}_id AS id, meta_value FROM $table WHERE meta_key IN (%s,%s) AND meta_value <> '' AND {$type}_id IN (" . self::in( $ids ) . ') ORDER BY meta_key = %s', array_merge( array( '_trp_automatically_translated_slug_' . $locale, '_trp_translated_slug_' . $locale ), $ids, array( '_trp_translated_slug_' . $locale ) ) ) );
		// phpcs:enable
		foreach ( (array) $rows as $row ) {
			$list[ 'i:' . $row->id ] = $row->meta_value;
		}
		return $list;
	}

	/*
	 * Strings.
	 */

	/**
	 * Theme and plugin strings translated by people or machines. Those that come from
	 * language files are left out: WordPress already loads them.
	 *
	 * @param string $locale  Locale.
	 * @param int    $cursor  Last row handled.
	 * @param bool   $dry_run Whether to count only.
	 * @return int|null
	 */
	protected function step_strings( $locale, $cursor, $dry_run ) {
		global $wpdb;
		$table   = 'trp_gettext_' . strtolower( $locale );
		$own     = $this->columns( $table );
		$origins = in_array( 'original_id', $own, true ) && $this->has_table( 'trp_gettext_original_strings' ) ? $this->columns( 'trp_gettext_original_strings' ) : array();
		$select  = 'g.original, g.domain, NULL AS context, NULL AS plural, 0 AS form';
		$join    = '';
		if ( $origins ) {
			$select = 'COALESCE(o.original, g.original) AS original, COALESCE(o.domain, g.domain) AS domain, o.context, '
				. ( in_array( 'original_plural', $origins, true ) ? 'o.original_plural' : 'NULL' ) . ' AS plural, '
				. ( in_array( 'plural_form', $own, true ) ? 'COALESCE(g.plural_form, 0)' : '0' ) . ' AS form';
			$join   = $wpdb->prepare( 'LEFT JOIN %i o ON o.id = g.original_id', $wpdb->prefix . 'trp_gettext_original_strings' );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT g.id, g.translated, $select FROM %i g $join WHERE g.id > %d AND g.status IN (1,2) AND g.translated <> '' ORDER BY g.id LIMIT %d", $wpdb->prefix . $table, $cursor, self::STRINGS ) ); // phpcs:ignore WordPress.DB
		$list = array();
		foreach ( $rows as $row ) {
			// Only two forms exist here: one, and any other number.
			$text = 0 === (int) $row->form ? $row->original : ( 1 === (int) $row->form ? $row->plural : null );
			if ( $text ) {
				$list[] = array( $text, (string) $row->domain, 'trp_context' === $row->context ? '' : (string) $row->context, $row->translated );
			}
		}
		$this->add_strings( $this->codes[ $locale ], $list, $dry_run );
		return count( $rows ) < self::STRINGS ? null : (int) end( $rows )->id;
	}

	/**
	 * Closing notes.
	 */
	protected function finish() {
		$this->notes[] = __( 'TranslatePress stores loose sentences, not pages. Those that were not found in the content, for example because a block or shortcode produces them, are marked as missing in each page: review the pages that still have missing sentences.', 'liberonda-translate' );
		if ( 'yes' === ( self::option( 'trp_settings' )['add-subdirectory-to-default-language'] ?? '' ) ) {
			$this->note_addresses( __( 'the default language has a prefix too', 'liberonda-translate' ) );
		}
	}
}
