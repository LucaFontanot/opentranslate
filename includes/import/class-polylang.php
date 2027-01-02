<?php
/**
 * Imports from Polylang.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang keeps one post per language. Groups of translations are terms whose description
 * is a serialised list of IDs by language. Its taxonomies are read with SQL, because they
 * are registered only while Polylang is active.
 */
class Polylang extends Base {

	/**
	 * Key.
	 *
	 * @return string
	 */
	public function key() {
		return 'polylang';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label() {
		return 'Polylang';
	}

	/**
	 * Whether there is data.
	 *
	 * @return bool
	 */
	public function is_available() {
		return self::option( 'polylang' ) && count( $this->language_terms() ) > 1;
	}

	/**
	 * Language terms, in the order chosen by the user.
	 *
	 * @return object[]
	 */
	private function language_terms() {
		global $wpdb;
		return (array) $wpdb->get_results( "SELECT t.term_id, t.slug, t.name, tt.term_taxonomy_id, tt.description FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'language' ORDER BY t.term_group, t.term_id" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Languages by slug.
	 *
	 * @return array[]
	 */
	protected function languages() {
		$rows = array();
		foreach ( $this->language_terms() as $term ) {
			$data                = self::decode( $term->description );
			$rows[ $term->slug ] = array(
				'code'   => $term->slug,
				'locale' => is_array( $data ) && ! empty( $data['locale'] ) ? (string) $data['locale'] : $term->slug,
				'name'   => $term->name,
				'rtl'    => is_array( $data ) && ! empty( $data['rtl'] ),
			);
		}
		$default = (string) ( self::option( 'polylang' )['default_lang'] ?? '' );
		return isset( $rows[ $default ] ) ? array( $default => $rows[ $default ] ) + $rows : $rows;
	}

	/**
	 * Phases.
	 *
	 * @return array[]
	 */
	protected function phases() {
		return array(
			array( 'step_groups', 'post' ),
			array( 'step_single', 'post' ),
			array( 'step_groups', 'term' ),
			array( 'step_single', 'term' ),
			array( 'step_strings' ),
		);
	}

	/**
	 * Groups of translations.
	 *
	 * @param string $type    "post" or "term".
	 * @param int    $cursor  Last term_taxonomy_id handled.
	 * @param bool   $dry_run Whether to count only.
	 * @return int|null
	 */
	protected function step_groups( $type, $cursor, $dry_run ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT term_taxonomy_id AS id, description FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND term_taxonomy_id > %d ORDER BY term_taxonomy_id LIMIT %d", $type . '_translations', $cursor, self::STEP ) ); // phpcs:ignore WordPress.DB
		$list = array();
		foreach ( $rows as $row ) {
			$group  = self::decode( $row->description );
			$list[] = is_array( $group ) ? $group : array();
		}
		$this->import_groups( $type, $list, $dry_run );
		return count( $rows ) < self::STEP ? null : (int) end( $rows )->id;
	}

	/**
	 * Objects in another language that belong to no group. They have no original.
	 *
	 * @param string $type   "post" or "term".
	 * @param int    $cursor Last object ID handled.
	 * @return int|null
	 */
	protected function step_single( $type, $cursor ) {
		global $wpdb;
		$kind = 'post' === $type ? 'language' : 'term_language';
		$slug = 'post' === $type ? $this->source_default : 'pll_' . $this->source_default;
		$join = 'post' === $type
			? "JOIN {$wpdb->posts} o ON o.ID = r.object_id AND o.post_status NOT IN ('trash','auto-draft') AND o.post_type <> 'attachment'"
			: "JOIN {$wpdb->terms} o ON o.term_id = r.object_id";
		// phpcs:disable WordPress.DB -- Fixed SQL and placeholders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT r.object_id FROM {$wpdb->term_relationships} r
				JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = %s
				JOIN {$wpdb->terms} l ON l.term_id = tt.term_id AND l.slug <> %s $join
				WHERE r.object_id > %d AND NOT EXISTS (
					SELECT 1 FROM {$wpdb->term_relationships} g JOIN {$wpdb->term_taxonomy} gt ON gt.term_taxonomy_id = g.term_taxonomy_id AND gt.taxonomy = %s WHERE g.object_id = r.object_id
				) ORDER BY r.object_id LIMIT %d",
				$kind,
				$slug,
				$cursor,
				$type . '_translations',
				self::STEP
			)
		);
		// phpcs:enable
		$this->note_orphans( $type, array_map( 'intval', $ids ) );
		return count( $ids ) < self::STEP ? null : (int) end( $ids );
	}

	/**
	 * Strings, one language per step. Polylang does not record where a string comes from:
	 * only the site title, tagline and widget titles can be recognised.
	 *
	 * @param int  $cursor  Last language term ID handled.
	 * @param bool $dry_run Whether to count only.
	 * @return int|null
	 */
	protected function step_strings( $cursor, $dry_run ) {
		global $wpdb;
		$terms = $this->language_terms();
		usort(
			$terms,
			static function ( $a, $b ) {
				return $a->term_id - $b->term_id;
			}
		);
		foreach ( $terms as $term ) {
			if ( $term->term_id <= $cursor || ! $this->is_target( $term->slug ) ) {
				continue;
			}
			// phpcs:disable WordPress.DB
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key = '_pll_strings_translations'", $term->term_id ) );
			if ( null === $value ) {
				// Before Polylang 3.4.
				$value = $wpdb->get_var( $wpdb->prepare( "SELECT m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = 'polylang_mo' AND p.post_title = %s AND m.meta_key = '_pll_strings_translations'", 'polylang_mo_' . $term->term_id ) );
			}
			// phpcs:enable
			$rows     = array();
			$unplaced = 0;
			foreach ( (array) self::decode( $value ) as $pair ) {
				if ( ! is_array( $pair ) || ! isset( $pair[0], $pair[1] ) || ! is_string( $pair[0] ) || ! is_string( $pair[1] ) || '' === $pair[1] || $pair[0] === $pair[1] ) {
					continue;
				}
				$domain = self::site_domain( $pair[0] );
				if ( '' === $domain ) {
					++$unplaced;
				} else {
					$rows[] = array( $pair[0], $domain, '', $pair[1] );
				}
			}
			$this->add_strings( $this->codes[ $term->slug ], $rows, $dry_run );
			$this->note_unplaced( $unplaced );
			return (int) $term->term_id;
		}
		return null;
	}

	/**
	 * Originals of translated posts.
	 *
	 * @param int[] $ids Post IDs.
	 * @return int[]
	 */
	protected function originals( array $ids ) {
		global $wpdb;
		$list = array();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.object_id, tt.description FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id WHERE tt.taxonomy = 'post_translations' AND r.object_id IN (" . self::in( $ids ) . ')', $ids ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $row ) {
			$group = self::decode( $row->description );
			if ( ! empty( $group[ $this->source_default ] ) ) {
				$list[ (int) $row->object_id ] = (int) $group[ $this->source_default ];
			}
		}
		return $list;
	}

	/**
	 * Closing notes.
	 */
	protected function finish() {
		global $wpdb;
		// Groups that name an original contain, for example, s:2:"en";i:12;.
		$has_original = '%' . $wpdb->esc_like( serialize( $this->source_default ) . 'i:' ) . '%'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- A string, to match stored data.
		// phpcs:disable WordPress.DB
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
				JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = 'language'
				JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug <> %s
				JOIN {$wpdb->term_relationships} g ON g.object_id = p.ID JOIN {$wpdb->term_taxonomy} gt ON gt.term_taxonomy_id = g.term_taxonomy_id AND gt.taxonomy = 'post_translations'
				WHERE gt.description LIKE %s AND p.post_status NOT IN ('trash','auto-draft') AND p.post_type <> 'attachment'",
				$this->source_default,
				$has_original
			)
		);
		// phpcs:enable
		$this->note_old_posts( (int) $total );
		$options = self::option( 'polylang' );
		$mode    = (int) ( $options['force_lang'] ?? 1 );
		if ( $mode > 1 ) {
			$this->note_addresses( __( 'one domain or subdomain for each language', 'liberonda-translate' ) );
		} elseif ( 0 === $mode ) {
			$this->note_addresses( __( 'no language in the address', 'liberonda-translate' ) );
		} elseif ( empty( $options['hide_default'] ) ) {
			$this->note_addresses( __( 'the default language has a prefix too', 'liberonda-translate' ) );
		}
	}
}
