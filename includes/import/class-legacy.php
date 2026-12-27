<?php
/**
 * Imports from WP OpenTranslate, the earlier plugin.
 *
 * @package OpenTranslate
 */

namespace OpenTranslate\Import;

use OpenTranslate\Linked;
use OpenTranslate\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The earlier plugin already kept complete versions in its own wpot_* tables. Terms and SEO
 * texts were strings with a context such as "term:8:name".
 */
class Legacy extends Base {

	/**
	 * Key.
	 *
	 * @return string
	 */
	public function key() {
		return 'legacy';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label() {
		return 'WP OpenTranslate';
	}

	/**
	 * Whether there is data.
	 *
	 * @return bool
	 */
	public function is_available() {
		return $this->has_table( 'wpot_languages' ) && count( $this->languages() ) > 1;
	}

	/**
	 * Languages by ID.
	 *
	 * @return array[]
	 */
	protected function languages() {
		global $wpdb;
		$rows = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, code, locale, name, is_rtl AS rtl FROM %i ORDER BY is_default DESC, sort_order, id', $wpdb->prefix . 'wpot_languages' ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB
			$rows[ $row['id'] ] = $row;
		}
		return $rows;
	}

	/**
	 * Phases. The oldest versions did not have every table.
	 *
	 * @return array[]
	 */
	protected function phases() {
		$slugs   = $this->has_table( 'wpot_slugs' );
		$strings = $this->has_table( 'wpot_strings' ) && $this->has_table( 'wpot_translations' );
		$phases  = array();
		if ( $this->has_table( 'wpot_content' ) ) {
			$phases[] = array( 'step_posts', $slugs );
		}
		if ( $strings ) {
			$phases[] = array( 'step_terms', $slugs );
		}
		if ( $slugs ) {
			$phases[] = array( 'step_slugs' );
		}
		if ( $strings ) {
			$phases[] = array( 'step_strings' );
		}
		return $phases;
	}

	/**
	 * Complete versions of posts.
	 *
	 * @param bool $has_slugs Whether the table of slugs exists.
	 * @param int  $cursor    Last row handled.
	 * @param bool $dry_run   Whether to count only.
	 * @return int|null
	 */
	protected function step_posts( $has_slugs, $cursor, $dry_run ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, object_id, language_id, title, content, excerpt FROM %i WHERE id > %d ORDER BY id LIMIT %d', $wpdb->prefix . 'wpot_content', $cursor, self::STEP ) ); // phpcs:ignore WordPress.DB
		if ( ! $rows ) {
			return null;
		}
		$ids   = array_map( 'intval', array_column( $rows, 'object_id' ) );
		$slugs = $has_slugs ? $this->slugs( 'post', $ids ) : array();
		_prime_post_caches( $ids, false, true );
		foreach ( $rows as $row ) {
			$post = get_post( (int) $row->object_id );
			if ( ! $post || ! $this->is_target( $row->language_id ) || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
				$this->count( 'no_original' );
				continue;
			}
			$this->add_version(
				'post',
				$post->ID,
				$this->codes[ $row->language_id ],
				array(
					'title'   => (string) $row->title,
					// The earlier plugin showed the original where a text was missing.
					'content' => '' === trim( (string) $row->content ) ? $post->post_content : $row->content,
					'excerpt' => (string) $row->excerpt,
					'slug'    => $slugs[ $post->ID ][ $row->language_id ] ?? '',
					'status'  => 'publish',
				),
				$dry_run
			);
		}
		return count( $rows ) < self::STEP ? null : (int) end( $rows )->id;
	}

	/**
	 * Names and descriptions of terms.
	 *
	 * @param bool $has_slugs Whether the table of slugs exists.
	 * @param int  $cursor    Last term handled.
	 * @param bool $dry_run   Whether to count only.
	 * @return int|null
	 */
	protected function step_terms( $has_slugs, $cursor, $dry_run ) {
		global $wpdb;
		$strings      = $wpdb->prefix . 'wpot_strings';
		$translations = $wpdb->prefix . 'wpot_translations';
		// phpcs:disable WordPress.DB
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT s.object_id FROM %i s JOIN %i t ON t.string_id = s.id AND t.status = 'translated' WHERE s.context LIKE 'term:%%' AND s.object_id > %d ORDER BY s.object_id LIMIT %d", $strings, $translations, $cursor, self::STEP ) ) );
		if ( ! $ids ) {
			return null;
		}
		// Older rows of the same text come first and are replaced by the newer ones.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.object_id, s.context, t.language_id, t.translated_text FROM %i s JOIN %i t ON t.string_id = s.id AND t.status = 'translated' WHERE s.context LIKE 'term:%%' AND s.object_id IN (" . self::in( $ids ) . ') ORDER BY s.id', array_merge( array( $strings, $translations ), $ids ) ) );
		// phpcs:enable
		$list = array();
		foreach ( $rows as $row ) {
			$field = substr( (string) strrchr( $row->context, ':' ), 1 );
			$list[ (int) $row->object_id ][ $row->language_id ][ $field ] = (string) $row->translated_text;
		}
		$slugs = $has_slugs ? $this->slugs( 'term', $ids ) : array();
		foreach ( $list as $id => $languages ) {
			$term = Linked::source( 'term', $id );
			foreach ( $languages as $language => $texts ) {
				if ( ! $term || ! $this->is_target( $language ) ) {
					$this->count( 'no_original' );
					continue;
				}
				$this->add_version(
					'term',
					$id,
					$this->codes[ $language ],
					array(
						'title'   => $texts['name'] ?? '',
						'content' => $texts['description'] ?? $term['content'],
						'slug'    => $slugs[ $id ][ $language ] ?? '',
						'status'  => 'publish',
					),
					$dry_run
				);
			}
		}
		return count( $ids ) < self::STEP ? null : end( $ids );
	}

	/**
	 * Slugs of objects without any translated text. They become drafts, so that the work is
	 * kept but an untranslated page is not announced as a translation.
	 *
	 * @param int  $cursor  Last row handled.
	 * @param bool $dry_run Whether to count only.
	 * @return int|null
	 */
	protected function step_slugs( $cursor, $dry_run ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, object_id, object_type, language_id, translated_slug FROM %i WHERE id > %d AND translated_slug <> '' ORDER BY id LIMIT %d", $wpdb->prefix . 'wpot_slugs', $cursor, self::STEP ) ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $row ) {
			$type = 'term' === $row->object_type || taxonomy_exists( $row->object_type ) ? 'term' : 'post';
			$id   = (int) $row->object_id;
			if ( ! $this->is_target( $row->language_id ) || Plugin::versions()->get( $type, $id, $this->codes[ $row->language_id ] ) ) {
				continue;
			}
			$source = Linked::source( $type, $id );
			// In a dry run the version may be missing only because nothing was written.
			if ( ! $source || ( $dry_run && $this->has_text( $type, $id, (int) $row->language_id ) ) ) {
				continue;
			}
			$fields = array(
				'content' => $source['content'],
				'slug'    => $row->translated_slug,
				'status'  => 'draft',
			);
			if ( $this->add_version( $type, $id, $this->codes[ $row->language_id ], $fields, $dry_run ) ) {
				$this->count( 'slug_only_drafts' );
			}
		}
		return count( $rows ) < self::STEP ? null : (int) end( $rows )->id;
	}

	/**
	 * Whether an earlier phase imports this object.
	 *
	 * @param string $type     Object type.
	 * @param int    $id       Object ID.
	 * @param int    $language Language ID.
	 * @return bool
	 */
	private function has_text( $type, $id, $language ) {
		global $wpdb;
		// phpcs:disable WordPress.DB
		if ( 'post' === $type ) {
			return $this->has_table( 'wpot_content' ) && $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE object_id = %d AND language_id = %d', $wpdb->prefix . 'wpot_content', $id, $language ) );
		}
		return $this->has_table( 'wpot_strings' ) && $wpdb->get_var( $wpdb->prepare( "SELECT s.id FROM %i s JOIN %i t ON t.string_id = s.id AND t.status = 'translated' WHERE s.object_id = %d AND s.context LIKE 'term:%%' AND t.language_id = %d LIMIT 1", $wpdb->prefix . 'wpot_strings', $wpdb->prefix . 'wpot_translations', $id, $language ) );
		// phpcs:enable
	}

	/**
	 * Theme and plugin strings, menu labels and SEO texts.
	 *
	 * @param int  $cursor  Last translation handled.
	 * @param bool $dry_run Whether to count only.
	 * @return int|null
	 */
	protected function step_strings( $cursor, $dry_run ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.id, t.language_id, t.translated_text, s.original_text, s.context, s.source_type, s.domain FROM %i t JOIN %i s ON s.id = t.string_id WHERE t.id > %d AND t.status = 'translated' AND t.translated_text <> '' AND s.context NOT LIKE 'term:%%' ORDER BY t.id LIMIT %d", $wpdb->prefix . 'wpot_translations', $wpdb->prefix . 'wpot_strings', $cursor, self::STRINGS ) ); // phpcs:ignore WordPress.DB
		$list = array();
		foreach ( $rows as $row ) {
			if ( ! $this->is_target( $row->language_id ) ) {
				continue;
			}
			$lang = $this->codes[ $row->language_id ];
			if ( 'gettext' === $row->source_type ) {
				// "gettext:domain", "gettext:domain:context" and, for plurals, ":singular" or ":plural" at the end.
				$context         = (string) substr( $row->context, strlen( 'gettext:' . $row->domain . ':' ) );
				$context         = preg_replace( '/(?:^|:)(?:singular|plural)$/', '', $context );
				$list[ $lang ][] = array( $row->original_text, (string) $row->domain, $context, $row->translated_text );
			} elseif ( 'seo_meta' === $row->source_type ) {
				$this->add_seo( $row, $lang, $dry_run );
			} elseif ( in_array( $row->source_type, array( 'menu', 'widget', 'option' ), true ) ) {
				$list[ $lang ][] = array( $row->original_text, $row->source_type, '', $row->translated_text );
			} else {
				$this->count( 'strings_unplaced' );
			}
		}
		foreach ( $list as $lang => $strings ) {
			$this->add_strings( $lang, $strings, $dry_run );
		}
		return count( $rows ) < self::STRINGS ? null : (int) end( $rows )->id;
	}

	/**
	 * Adds an SEO text to the version of its post.
	 *
	 * @param object $row     String with its translation.
	 * @param string $lang    Language code.
	 * @param bool   $dry_run Whether to count only.
	 */
	private function add_seo( $row, $lang, $dry_run ) {
		$names = array(
			'seo:yoast_title' => '_yoast_wpseo_title',
			'seo:yoast_desc'  => '_yoast_wpseo_metadesc',
			'seo:rank_title'  => 'rank_math_title',
			'seo:rank_desc'   => 'rank_math_description',
		);
		if ( ! preg_match( '/^post:(\d+):(.+)$/', $row->context, $m ) ) {
			return;
		}
		$id       = (int) $m[1];
		$key      = $names[ $m[2] ] ?? $m[2];
		$versions = Plugin::versions();
		if ( ! $versions->is_translatable_meta( $key ) || isset( $versions->meta( 'post', $id, $lang )[ $key ] ) ) {
			$this->count( 'skipped' );
			return;
		}
		if ( ! $dry_run ) {
			if ( ! $versions->get( 'post', $id, $lang ) ) {
				$this->count( 'seo_without_version' );
				return;
			}
			$versions->set_meta( 'post', $id, $lang, $key, $row->translated_text );
		}
		$this->count( 'seo' );
	}

	/**
	 * Slugs of some objects.
	 *
	 * @param string $type "post" or "term". The table holds post types, "term" or taxonomies.
	 * @param int[]  $ids  Object IDs.
	 * @return array[] Slugs by language ID, by object ID.
	 */
	private function slugs( $type, array $ids ) {
		global $wpdb;
		$list = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, object_type, language_id, translated_slug FROM %i WHERE object_id IN (' . self::in( $ids ) . ')', array_merge( array( $wpdb->prefix . 'wpot_slugs' ), $ids ) ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $row ) {
			if ( ( 'term' === $row->object_type || taxonomy_exists( $row->object_type ) ) === ( 'term' === $type ) ) {
				$list[ (int) $row->object_id ][ $row->language_id ] = $row->translated_slug;
			}
		}
		return $list;
	}

	/**
	 * Closing notes.
	 */
	protected function finish() {
		if ( 'subdomain' === get_option( 'wpot_url_mode' ) ) {
			$this->note_addresses( __( 'one domain or subdomain for each language', 'opentranslate' ) );
		} elseif ( ! get_option( 'wpot_hide_default_prefix', 1 ) ) {
			$this->note_addresses( __( 'the default language has a prefix too', 'opentranslate' ) );
		}
	}
}
