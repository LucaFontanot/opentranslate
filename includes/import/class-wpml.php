<?php
/**
 * Imports from WPML.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate\Import;

use Liberonda\Translate\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * WPML keeps one post per language. Rows of icl_translations with the same "trid" are
 * translations of each other. For terms, element_id is a term_taxonomy_id.
 */
class Wpml extends Base {

	/**
	 * Key.
	 *
	 * @return string
	 */
	public function key() {
		return 'wpml';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label() {
		return 'WPML';
	}

	/**
	 * Whether there is data.
	 *
	 * @return bool
	 */
	public function is_available() {
		return ! empty( self::option( 'icl_sitepress_settings' )['default_language'] ) && $this->has_table( 'icl_translations' ) && $this->has_table( 'icl_languages' );
	}

	/**
	 * Active languages by code.
	 *
	 * @return array[]
	 */
	protected function languages() {
		global $wpdb;
		// phpcs:disable WordPress.DB
		$locales = $this->has_table( 'icl_locale_map' ) ? array_column( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT code, locale FROM %i', $wpdb->prefix . 'icl_locale_map' ) ), 'locale', 'code' ) : array();
		$names   = $this->has_table( 'icl_languages_translations' ) ? array_column( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT language_code, name FROM %i WHERE language_code = display_language_code', $wpdb->prefix . 'icl_languages_translations' ) ), 'name', 'language_code' ) : array();
		$default = (string) self::option( 'icl_sitepress_settings' )['default_language'];
		$rows    = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT code, english_name, default_locale FROM %i WHERE active = 1 OR code = %s ORDER BY code = %s DESC, id', $wpdb->prefix . 'icl_languages', $default, $default ) ) as $row ) {
			$locale             = ! empty( $locales[ $row->code ] ) ? $locales[ $row->code ] : $row->default_locale;
			$rows[ $row->code ] = array(
				'code'   => $row->code,
				'locale' => $locale ? $locale : $row->code,
				'name'   => $names[ $row->code ] ?? $row->english_name,
			);
		}
		// phpcs:enable
		return isset( $rows[ $default ] ) ? $rows : array();
	}

	/**
	 * Phases.
	 *
	 * @return array[]
	 */
	protected function phases() {
		$phases = array( array( 'step_groups', 'post' ), array( 'step_groups', 'term' ) );
		if ( $this->has_table( 'icl_strings' ) && $this->has_table( 'icl_string_translations' ) ) {
			$phases[] = array( 'step_strings' );
		}
		return $phases;
	}

	/**
	 * Groups of translations that have something in another language.
	 *
	 * @param string $type    "post" or "term".
	 * @param int    $cursor  Last trid handled.
	 * @param bool   $dry_run Whether to count only.
	 * @return int|null
	 */
	protected function step_groups( $type, $cursor, $dry_run ) {
		global $wpdb;
		if ( 'post' === $type && 0 === $cursor ) {
			$this->note_fields();
		}
		$table = $wpdb->prefix . 'icl_translations';
		$like  = $wpdb->esc_like( 'post' === $type ? 'post_' : 'tax_' ) . '%';
		// phpcs:disable WordPress.DB -- Fixed SQL and placeholders.
		$trids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT trid FROM %i WHERE trid > %d AND element_type LIKE %s AND element_type <> 'post_attachment' AND language_code <> %s AND element_id IS NOT NULL ORDER BY trid LIMIT %d", $table, $cursor, $like, $this->source_default, self::STEP ) );
		if ( ! $trids ) {
			return null;
		}
		$id   = 'post' === $type ? 'i.element_id' : 'tt.term_id';
		$join = 'post' === $type ? '' : "JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = i.element_id";
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.trid, i.language_code, $id AS id FROM %i i $join WHERE i.element_type LIKE %s AND i.trid IN (" . self::in( $trids ) . ')', array_merge( array( $table, $like ), $trids ) ) );
		// phpcs:enable
		$list = array();
		foreach ( (array) $rows as $row ) {
			$list[ $row->trid ][ $row->language_code ] = (int) $row->id;
		}
		$this->import_groups( $type, $list, $dry_run );
		return count( $trids ) < self::STEP ? null : (int) end( $trids );
	}

	/**
	 * Tells which custom fields WPML translates but this site does not yet.
	 */
	private function note_fields() {
		$settings = self::option( 'icl_sitepress_settings' );
		$fields   = $settings['translation-management']['custom_fields_translation'] ?? array();
		$missing  = array();
		foreach ( is_array( $fields ) ? $fields : array() as $key => $mode ) {
			// 2 means "translate".
			if ( 2 === (int) $mode && ! Plugin::versions()->is_translatable_meta( $key ) ) {
				$missing[] = $key;
			}
		}
		if ( $missing ) {
			/* translators: %s: list of custom field names. */
			$this->notes[] = sprintf( __( 'WPML also translates these custom fields: %s. Those that hold text are imported only if you add them to the translatable fields in the settings before the import.', 'liberonda-translate' ), implode( ', ', $missing ) );
		}
	}

	/**
	 * Strings. Those of page builders (packages) are already part of the translated posts.
	 *
	 * @param int  $cursor  Last translation ID handled.
	 * @param bool $dry_run Whether to count only.
	 * @return int|null
	 */
	protected function step_strings( $cursor, $dry_run ) {
		global $wpdb;
		$columns = $this->columns( 'icl_strings' );
		$context = in_array( 'gettext_context', $columns, true ) ? 's.gettext_context' : "''";
		$package = in_array( 'string_package_id', $columns, true ) ? 'AND s.string_package_id IS NULL' : '';
		// Status 10 is complete, 3 is complete but the original changed later.
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT t.id, t.language, t.value AS translation, s.value AS original, s.context AS domain, s.name, $context AS context FROM %i t JOIN %i s ON s.id = t.string_id WHERE t.id > %d AND t.status IN (3,10) AND t.value <> '' $package ORDER BY t.id LIMIT %d", $wpdb->prefix . 'icl_string_translations', $wpdb->prefix . 'icl_strings', $cursor, self::STRINGS ) ); // phpcs:ignore WordPress.DB
		$list     = array();
		$unplaced = 0;
		foreach ( (array) $rows as $row ) {
			if ( ! $this->is_target( $row->language ) ) {
				continue;
			}
			$domain = self::domain( $row );
			if ( '' === $domain ) {
				++$unplaced;
				continue;
			}
			$list[ $this->codes[ $row->language ] ][] = array( $row->original, $domain, in_array( $domain, array( 'option', 'widget' ), true ) ? '' : (string) $row->context, $row->translation );
		}
		foreach ( $list as $lang => $strings ) {
			$this->add_strings( $lang, $strings, $dry_run );
		}
		$this->note_unplaced( $unplaced );
		return count( $rows ) < self::STRINGS ? null : (int) end( $rows )->id;
	}

	/**
	 * Domain of a string.
	 *
	 * @param object $row Row with domain, name and original.
	 * @return string Empty when the string is not printed through gettext.
	 */
	private static function domain( $row ) {
		if ( 'WP' === $row->domain ) {
			return in_array( $row->name, array( 'Blog Title', 'Tagline' ), true ) ? 'option' : '';
		}
		if ( 'Widgets' === $row->domain ) {
			return 0 === strpos( $row->name, 'widget title' ) ? 'widget' : '';
		}
		// Gettext strings are named after the hash of their text. Others are options, forms and the like.
		if ( ! preg_match( '/(?:^|\s)[0-9a-f]{32}$/', $row->name ) && $row->name !== $row->original ) {
			return '';
		}
		$domain = preg_replace( '/^(?:theme|plugin)\s+/', '', $row->domain );
		return 'WordPress' === $domain ? 'default' : $domain;
	}

	/**
	 * Originals of translated posts.
	 *
	 * @param int[] $ids Post IDs.
	 * @return int[]
	 */
	protected function originals( array $ids ) {
		global $wpdb;
		$table = $wpdb->prefix . 'icl_translations';
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT t.element_id AS id, o.element_id AS original FROM %i t JOIN %i o ON o.trid = t.trid AND o.language_code = %s AND o.element_type = t.element_type WHERE t.element_type LIKE %s AND t.element_id IN (' . self::in( $ids ) . ')', array_merge( array( $table, $table, $this->source_default, $wpdb->esc_like( 'post_' ) . '%' ), $ids ) ) ); // phpcs:ignore WordPress.DB
		return array_map( 'intval', array_column( (array) $rows, 'original', 'id' ) );
	}

	/**
	 * Closing notes.
	 */
	protected function finish() {
		global $wpdb;
		$table = $wpdb->prefix . 'icl_translations';
		$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) FROM %i i JOIN %i o ON o.trid = i.trid AND o.language_code = %s AND o.element_id IS NOT NULL JOIN {$wpdb->posts} p ON p.ID = i.element_id WHERE i.element_type LIKE %s AND i.element_type <> 'post_attachment' AND i.language_code <> %s AND p.post_status NOT IN ('trash','auto-draft')", $table, $table, $this->source_default, $wpdb->esc_like( 'post_' ) . '%', $this->source_default ) ); // phpcs:ignore WordPress.DB
		$this->note_old_posts( (int) $total );
		$settings = self::option( 'icl_sitepress_settings' );
		$mode     = (int) ( $settings['language_negotiation_type'] ?? 1 );
		if ( 2 === $mode ) {
			$this->note_addresses( __( 'one domain or subdomain for each language', 'liberonda-translate' ) );
		} elseif ( 3 === $mode ) {
			$this->note_addresses( __( 'the language is a parameter (?lang=)', 'liberonda-translate' ) );
		} elseif ( ! empty( $settings['urls']['directory_for_default_language'] ) ) {
			$this->note_addresses( __( 'the default language has a prefix too', 'liberonda-translate' ) );
		}
	}
}
