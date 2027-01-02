<?php
/**
 * Shared code for importers.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate\Import;

use Liberonda\Translate\Install;
use Liberonda\Translate\Languages;
use Liberonda\Translate\Linked;
use Liberonda\Translate\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * An importer reads another plugin's data and never changes or deletes it. Running it twice
 * is safe: versions, meta and strings that already exist are skipped.
 *
 * The work is split into phases and each phase into steps. The offset given to step() is an
 * opaque cursor: the phase number times SPAN, plus the last database ID handled.
 */
abstract class Base {

	/**
	 * Objects handled by each step.
	 */
	const STEP = 50;

	/**
	 * Strings handled by each step.
	 */
	const STRINGS = 200;

	/**
	 * Distance between phases in the cursor. Fits the exact integers of JavaScript.
	 */
	const SPAN = 1000000000000;

	/**
	 * Counts of the current step.
	 *
	 * @var int[]
	 */
	protected $counts = array();

	/**
	 * Messages for the user.
	 *
	 * @var string[]
	 */
	protected $notes = array();

	/**
	 * Language codes of this site, by language key of the other plugin. Default first.
	 *
	 * @var string[]
	 */
	protected $codes = array();

	/**
	 * Language key of the default language in the other plugin.
	 *
	 * @var string
	 */
	protected $source_default = '';

	/**
	 * Key used in commands.
	 *
	 * @return string
	 */
	abstract public function key();

	/**
	 * Name shown to users.
	 *
	 * @return string
	 */
	abstract public function label();

	/**
	 * Whether there is data to import. Must work when the other plugin is not active.
	 *
	 * @return bool
	 */
	abstract public function is_available();

	/**
	 * Languages of the other plugin.
	 *
	 * @return array[] Rows of code, locale, name, keyed by the other plugin's own language key. Default first.
	 */
	abstract protected function languages();

	/**
	 * Phases, in order.
	 *
	 * @return array[] Method name followed by its first arguments. Each method then receives
	 *                 the cursor and $dry_run, and returns the next cursor or null.
	 */
	abstract protected function phases();

	/**
	 * Called once, after the last step. Adds the closing notes.
	 */
	protected function finish() {}

	/**
	 * Original objects of translated ones. Needed by plugins that keep one post per language.
	 *
	 * @param int[] $ids Post IDs.
	 * @return int[] Original ID by translated ID.
	 */
	protected function originals( array $ids ) {
		return array();
	}

	/**
	 * Runs one step.
	 *
	 * @param int  $offset  Cursor: 0, or "next" of the previous step.
	 * @param bool $dry_run Whether to count only.
	 * @return array done, next, counts, notes.
	 */
	public function step( $offset, $dry_run ) {
		$this->counts = array();
		$this->notes  = array();
		$next         = $this->import( (int) $offset, (bool) $dry_run );
		// Long imports in one process must not keep every post in memory.
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		return array(
			'done'   => null === $next,
			'next'   => (int) $next,
			'counts' => $this->counts,
			'notes'  => $this->notes,
		);
	}

	/**
	 * Imports from a cursor. The first step also adds missing languages.
	 *
	 * @param int  $offset  Cursor.
	 * @param bool $dry_run Whether to count only.
	 * @return int|null Next cursor, or null when finished.
	 */
	protected function import( $offset, $dry_run ) {
		if ( ! $this->prepare_languages( 0 === $offset, $dry_run ) ) {
			return null;
		}
		$phases = $this->phases();
		$phase  = intdiv( $offset, self::SPAN );
		if ( isset( $phases[ $phase ] ) ) {
			$method = array_shift( $phases[ $phase ] );
			$next   = $this->$method( ...array_merge( $phases[ $phase ], array( $offset % self::SPAN, $dry_run ) ) );
			if ( null !== $next ) {
				return $phase * self::SPAN + (int) $next;
			}
			if ( isset( $phases[ $phase + 1 ] ) ) {
				return ( $phase + 1 ) * self::SPAN;
			}
		}
		$this->finish();
		return null;
	}

	/**
	 * Counts something.
	 *
	 * @param string $key    Key.
	 * @param int    $number How many.
	 */
	protected function count( $key, $number = 1 ) {
		if ( $number > 0 ) {
			$this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + $number;
		}
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $name Name without prefix.
	 * @return bool
	 */
	protected function has_table( $name ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $name ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Column names of a table, which differ between versions of the other plugin.
	 *
	 * @param string $name Name without prefix. The table must exist.
	 * @return string[]
	 */
	protected function columns( $name ) {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . $name ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Unserialises data without ever creating objects.
	 *
	 * @param mixed $value Value.
	 * @return mixed The value itself when it is not serialised, null when it is damaged or holds objects.
	 */
	protected static function decode( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}
		$data  = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP -- Objects are not allowed, damaged data is expected.
		$clean = false !== $data || 'b:0;' === trim( $value );
		$check = array( $data );
		array_walk_recursive(
			$check,
			static function ( $item ) use ( &$clean ) {
				$clean = $clean && ! is_object( $item );
			}
		);
		return $clean ? $data : null;
	}

	/**
	 * Reads an option that holds an array, without creating objects.
	 *
	 * @param string $name Option name.
	 * @return array
	 */
	protected static function option( $name ) {
		global $wpdb;
		$value = self::decode( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ); // phpcs:ignore WordPress.DB
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Placeholders for a list of integers or strings.
	 *
	 * @param array  $values Values.
	 * @param string $type   Placeholder.
	 * @return string
	 */
	protected static function in( array $values, $type = '%d' ) {
		return implode( ',', array_fill( 0, count( $values ), $type ) );
	}

	/*
	 * Languages.
	 */

	/**
	 * Matches the languages of the two plugins, by code and then by locale. On the first step
	 * the missing ones are added, hidden from visitors until the owner shows them.
	 *
	 * @param bool $first   Whether this is the first step.
	 * @param bool $dry_run Whether to count only.
	 * @return bool False when the default languages differ, so nothing can be imported.
	 */
	private function prepare_languages( $first, $dry_run ) {
		$languages = Plugin::languages();
		$rows      = $this->languages();
		$list      = $languages->all();
		if ( ! $rows ) {
			return false;
		}
		$this->source_default = (string) key( $rows );
		$this->codes          = $this->match_languages( $rows, $list );
		// The only language of a new installation is a guess: the other plugin knows better.
		if ( 1 === count( $list ) && ! isset( $this->codes[ $this->source_default ] ) ) {
			$list        = array();
			$this->codes = array();
		}
		$added = 0;
		foreach ( $rows as $key => $row ) {
			$code = Languages::sanitize_code( $row['code'] );
			if ( isset( $this->codes[ $key ] ) || '' === $code || isset( $list[ $code ] ) || ( ! $first && ! $dry_run ) ) {
				continue;
			}
			$new = array_merge( Languages::from_locale( $row['locale'] ), array( 'code' => $code ) );
			if ( ! empty( $row['name'] ) ) {
				$new['name'] = $row['name'];
			}
			$new['rtl']          = $new['rtl'] || ! empty( $row['rtl'] );
			$new['live']         = ! $list;
			$list[ $code ]       = $new;
			$this->codes[ $key ] = $code;
			++$added;
		}
		if ( (string) key( $list ) !== ( $this->codes[ $this->source_default ] ?? null ) ) {
			/* translators: 1: other plugin, 2: its default language, 3: default language in Liberonda Translate. */
			$this->notes[] = sprintf( __( 'Nothing was imported: the default language of %1$s is "%2$s", but in Liberonda Translate it is "%3$s". Make them the same and try again.', 'liberonda-translate' ), $this->label(), $rows[ $this->source_default ]['code'], key( $list ) );
			$this->count( 'errors' );
			return false;
		}
		if ( $first && $added ) {
			$this->count( 'languages', $added );
			if ( ! $dry_run ) {
				$languages->save( array_values( $list ) );
			}
			$this->notes[] = __( 'Languages added by the import are hidden from visitors until you show them in the language settings.', 'liberonda-translate' );
		}
		return true;
	}

	/**
	 * Finds the languages both plugins have.
	 *
	 * @param array[] $rows Languages of the other plugin.
	 * @param array[] $list Languages of this site by code.
	 * @return string[] Codes by language key of the other plugin.
	 */
	private function match_languages( array $rows, array $list ) {
		$found = array();
		foreach ( $rows as $key => $row ) {
			$code = Languages::sanitize_code( $row['code'] );
			if ( isset( $list[ $code ] ) ) {
				$found[ $key ] = $code;
			}
		}
		foreach ( array_diff_key( $rows, $found ) as $key => $row ) {
			foreach ( array_diff_key( $list, array_flip( $found ) ) as $code => $language ) {
				if ( $language['locale'] === $row['locale'] ) {
					$found[ $key ] = $code;
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Whether a language of the other plugin can hold versions here.
	 *
	 * @param string $key Language key of the other plugin.
	 * @return bool
	 */
	protected function is_target( $key ) {
		return isset( $this->codes[ $key ] ) && (string) $key !== $this->source_default;
	}

	/*
	 * Posts and terms.
	 */

	/**
	 * Stores an imported version, unless one exists.
	 *
	 * @param string $type    "post" or "term".
	 * @param int    $id      Original object ID.
	 * @param string $lang    Language code.
	 * @param array  $fields  title, content, excerpt, slug, status.
	 * @param bool   $dry_run Whether to count only.
	 * @param array  $meta    Translated meta by key.
	 * @param int    $old_id  Separate object that held this translation, if any.
	 * @return bool Whether it was (or would be) stored.
	 */
	protected function add_version( $type, $id, $lang, array $fields, $dry_run, array $meta = array(), $old_id = 0 ) {
		$versions = Plugin::versions();
		if ( $versions->get( $type, $id, $lang ) ) {
			$this->count( 'skipped' );
			return false;
		}
		if ( ! $dry_run ) {
			// The other plugin stored what its own users wrote. Who imports may not be allowed all of it.
			foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
				if ( isset( $fields[ $field ] ) ) {
					$fields[ $field ] = Linked::clean_value( (string) $fields[ $field ] );
				}
			}
			$meta = (array) Linked::clean_value( $meta );
			// Meta goes first: if the process stops here, the next run does this object again.
			foreach ( $meta as $key => $value ) {
				$versions->set_meta( $type, $id, $lang, $key, $value );
			}
			$fields += Plugin::get( 'linked' )->adopt( $type, $id, $lang, $fields );
			$saved   = $versions->save( $type, $id, $lang, $fields );
			if ( is_wp_error( $saved ) ) {
				$this->count( 'errors' );
				return false;
			}
			if ( $old_id ) {
				$this->keep_slug( $type, $id, $lang, (string) ( $fields['slug'] ?? '' ), $saved->slug, $old_id );
			}
		}
		$this->count( 'post' === $type ? 'posts' : 'terms' );
		return true;
	}

	/**
	 * Gives a version the exact slug of the separate post it comes from, so that its address
	 * does not change. Versions::save() adds a number because that post still exists, but the
	 * two cannot be confused: in this language the version always wins. A slug that belongs
	 * to any other object keeps its number.
	 *
	 * @param string $type   Object type.
	 * @param int    $id     Original object ID.
	 * @param string $lang   Language code.
	 * @param string $wanted Slug of the old object.
	 * @param string $stored Slug that was stored.
	 * @param int    $old_id Old object ID.
	 */
	private function keep_slug( $type, $id, $lang, $wanted, $stored, $old_id ) {
		global $wpdb;
		$wanted = sanitize_title( $wanted );
		if ( '' === $wanted || $wanted === $stored ) {
			return;
		}
		$table = Install::table( 'versions' );
		// phpcs:disable WordPress.DB -- Table names and placeholders only.
		if ( 'term' === $type ) {
			$from  = "{$wpdb->terms} o JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = o.term_id";
			$key   = 'o.term_id';
			$name  = 'o.slug';
			$where = $wpdb->prepare( 'tt.taxonomy = %s AND o.term_id NOT IN (%d,%d)', get_term( $id )->taxonomy, $id, $old_id );
		} else {
			$post  = get_post( $id );
			$types = in_array( $post->post_type, array( 'post', 'page' ), true ) ? array( 'post', 'page' ) : array( $post->post_type );
			$from  = "{$wpdb->posts} o";
			$key   = 'o.ID';
			$name  = 'o.post_name';
			$where = $wpdb->prepare( 'o.post_type IN (' . self::in( $types, '%s' ) . ") AND o.ID NOT IN (%d,%d) AND o.post_parent = %d AND o.post_status NOT IN ('trash','auto-draft','inherit')", array_merge( $types, array( $id, $old_id, is_post_type_hierarchical( $post->post_type ) ? $post->post_parent : 0 ) ) );
		}
		// Two queries, each with its own index: with OR, the whole table would be read for every object.
		$taken = $wpdb->get_var( $wpdb->prepare( "SELECT $key FROM $table v JOIN $from ON $key = v.object_id WHERE v.object_type = %s AND v.lang = %s AND v.slug = %s AND ", $type, $lang, $wanted ) . $where . ' LIMIT 1' )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT $key FROM $from LEFT JOIN $table v ON v.object_type = %s AND v.object_id = $key AND v.lang = %s WHERE $name = %s AND COALESCE(v.slug,'') = '' AND ", $type, $lang, $wanted ) . $where . ' LIMIT 1' );
		if ( ! $taken ) {
			$wpdb->update(
				$table,
				array( 'slug' => $wanted ),
				array(
					'object_type' => $type,
					'object_id'   => $id,
					'lang'        => $lang,
				)
			);
			Plugin::versions()->clean( $type, $id );
		}
		// phpcs:enable
	}

	/**
	 * Imports groups of posts or terms that are translations of each other.
	 *
	 * @param string  $type    "post" or "term".
	 * @param array[] $groups  Object IDs by language key of the other plugin.
	 * @param bool    $dry_run Whether to count only.
	 */
	protected function import_groups( $type, array $groups, $dry_run ) {
		$ids = array();
		foreach ( $groups as $i => $group ) {
			$groups[ $i ] = array_filter( array_map( 'intval', array_filter( $group, 'is_numeric' ) ) );
			$ids          = array_merge( $ids, array_values( $groups[ $i ] ) );
		}
		$objects  = 'post' === $type ? $this->load_posts( $ids ) : $this->load_terms( $ids );
		$allowed  = 'post' === $type ? Plugin::post_types() : Plugin::taxonomies();
		$versions = Plugin::versions();
		$pending  = array();
		$orphans  = array();
		foreach ( $groups as $group ) {
			$original = $group[ $this->source_default ] ?? 0;
			foreach ( $group as $key => $id ) {
				if ( ! $this->is_target( $key ) || ! isset( $objects[ $id ] ) || $id === $original ) {
					continue;
				}
				if ( ! in_array( $objects[ $id ]['kind'], $allowed, true ) ) {
					// Media are shared by all languages here.
					$this->count( 'attachment' === $objects[ $id ]['kind'] ? 'media_skipped' : 'type_not_translatable' );
				} elseif ( ! isset( $objects[ $original ] ) || $objects[ $original ]['kind'] !== $objects[ $id ]['kind'] ) {
					$orphans[] = $id;
				} else {
					$pending[ $this->codes[ $key ] ][ $id ] = $original;
				}
			}
		}
		$this->note_orphans( $type, $orphans );

		$todo = $pending ? array_keys( array_replace( ...array_values( $pending ) ) ) : array();
		$meta = $this->load_meta( $type, $todo );
		$refs = 'post' === $type ? $this->pattern_originals( array_intersect_key( $objects, array_flip( $todo ) ) ) : array();
		foreach ( $pending as $lang => $list ) {
			$versions->prime( $type, $list, $lang );
			foreach ( $list as $id => $original ) {
				$fields = $objects[ $id ]['fields'];
				if ( $refs ) {
					$fields['content'] = self::replace_patterns( $fields['content'], $refs );
				}
				// A password protects only the old post: its text must not become public here.
				if ( $objects[ $id ]['locked'] && ! $objects[ $original ]['locked'] ) {
					$fields['status'] = 'draft';
				}
				$own = array();
				foreach ( $meta[ $id ] ?? array() as $key => $value ) {
					if ( ( $meta[ $original ][ $key ] ?? null ) !== $value ) {
						$own[ $key ] = $value;
					}
				}
				$this->add_version( $type, $original, $lang, $fields, $dry_run, $own, $id );
			}
		}
	}

	/**
	 * Tells which translations have no original in the default language.
	 *
	 * @param string $type "post" or "term".
	 * @param int[]  $ids  Object IDs.
	 */
	protected function note_orphans( $type, array $ids ) {
		if ( ! $ids ) {
			return;
		}
		$this->count( 'no_original', count( $ids ) );
		$list = '#' . implode( ', #', $ids );
		if ( 'post' === $type ) {
			/* translators: %s: list of IDs. */
			$this->notes[] = sprintf( __( 'Not imported, because they have no version in the default language: posts %s. They remain as normal posts. To keep one as a translation, write its original first and add the translation there.', 'liberonda-translate' ), $list );
			return;
		}
		/* translators: %s: list of IDs. */
		$this->notes[] = sprintf( __( 'Not imported, because they have no version in the default language: categories, tags or other terms %s.', 'liberonda-translate' ), $list );
	}

	/**
	 * What to do with the separate posts of the other plugin.
	 *
	 * @param int $total Number of posts that have an original.
	 */
	protected function note_old_posts( $total ) {
		if ( $total > 0 ) {
			/* translators: 1: number of posts, 2: other plugin. */
			$this->notes[] = sprintf( __( '%1$d separate posts made by %2$s for the other languages still exist. The import never deletes them, but visitors would now find them twice: in lists, and at an address without the language. Check the imported pages, then make a backup. To remove the old posts, turn Liberonda Translate off and %2$s on for a moment, filter each list by language, move the imported posts to the trash, and switch back. Do the same with categories and tags. Keep the posts listed as not imported, and all media files. Do not leave both plugins on: visitors would get redirect errors.', 'liberonda-translate' ), $total, $this->label() );
		}
	}

	/**
	 * Warns that addresses had another form.
	 *
	 * @param string $form Description of the form.
	 */
	protected function note_addresses( $form ) {
		/* translators: 1: other plugin, 2: form of the addresses. */
		$this->notes[] = sprintf( __( 'Addresses will change unless you choose the same form in the settings. In %1$s: %2$s.', 'liberonda-translate' ), $this->label(), $form );
	}

	/**
	 * Loads posts with one query. Posts in the trash do not count.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array[] kind, locked, fields by ID.
	 */
	private function load_posts( array $ids ) {
		global $wpdb;
		$list = array();
		if ( ! $ids ) {
			return $list;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status, post_password, post_title, post_content, post_excerpt, post_name FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft') AND ID IN (" . self::in( $ids ) . ')', $ids ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $row ) {
			$list[ (int) $row->ID ] = array(
				'kind'   => $row->post_type,
				'locked' => '' !== $row->post_password,
				'fields' => array(
					'title'   => $row->post_title,
					'content' => $row->post_content,
					'excerpt' => $row->post_excerpt,
					'slug'    => $row->post_name,
					'status'  => 'publish' === $row->post_status ? 'publish' : 'draft',
				),
			);
		}
		return $list;
	}

	/**
	 * Loads terms with one query.
	 *
	 * @param int[] $ids Term IDs.
	 * @return array[] kind, locked, fields by ID.
	 */
	private function load_terms( array $ids ) {
		global $wpdb;
		$list = array();
		if ( ! $ids ) {
			return $list;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id, t.name, t.slug, tt.taxonomy, tt.description FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.term_id IN (" . self::in( $ids ) . ')', $ids ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $row ) {
			$list[ (int) $row->term_id ] = array(
				'kind'   => $row->taxonomy,
				'locked' => false,
				'fields' => array(
					'title'   => $row->name,
					'content' => $row->description,
					'excerpt' => '',
					'slug'    => $row->slug,
					'status'  => 'publish',
				),
			);
		}
		return $list;
	}

	/**
	 * Loads the translatable meta of some objects.
	 *
	 * @param string $type "post" or "term".
	 * @param int[]  $ids  Object IDs.
	 * @return array[] Values by key, by ID.
	 */
	private function load_meta( $type, array $ids ) {
		global $wpdb;
		$list = array();
		if ( ! $ids ) {
			return $list;
		}
		$table = 'post' === $type ? $wpdb->postmeta : $wpdb->termmeta;
		$field = $type . '_id';
		// phpcs:disable WordPress.DB
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM $table WHERE $field IN (" . self::in( $ids ) . ')', $ids ) );
		$keys = array_values( array_filter( $keys, array( Plugin::versions(), 'is_translatable_meta' ) ) );
		$rows = $keys ? $wpdb->get_results( $wpdb->prepare( "SELECT $field AS id, meta_key, meta_value FROM $table WHERE $field IN (" . self::in( $ids ) . ') AND meta_key IN (' . self::in( $keys, '%s' ) . ') ORDER BY meta_id DESC', array_merge( $ids, $keys ) ) ) : array();
		// phpcs:enable
		foreach ( (array) $rows as $row ) {
			$value = self::decode( $row->meta_value );
			if ( null !== $value && '' !== $value ) {
				$list[ (int) $row->id ][ $row->meta_key ] = $value;
			}
		}
		return $list;
	}

	/**
	 * Originals of the synced patterns used in translated posts. Without this the pages would
	 * depend on the old copies, and break when those are deleted.
	 *
	 * @param array[] $objects Result of load_posts().
	 * @return int[] Original ID by translated ID.
	 */
	private function pattern_originals( array $objects ) {
		$ids = array();
		foreach ( $objects as $object ) {
			if ( preg_match_all( '/<!-- wp:block \{"ref":(\d+)/', $object['fields']['content'], $m ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $m[1] ) );
			}
		}
		return $ids ? $this->originals( array_values( array_unique( $ids ) ) ) : array();
	}

	/**
	 * Points synced patterns to their original.
	 *
	 * @param string $content Content.
	 * @param int[]  $refs    Original ID by translated ID.
	 * @return string
	 */
	private static function replace_patterns( $content, array $refs ) {
		return (string) preg_replace_callback(
			'/(<!-- wp:block \{"ref":)(\d+)/',
			static function ( $m ) use ( $refs ) {
				return $m[1] . ( $refs[ (int) $m[2] ] ?? $m[2] );
			},
			$content
		);
	}

	/*
	 * Strings.
	 */

	/**
	 * Stores translated strings, unless they already have a translation.
	 *
	 * @param string  $lang    Language code.
	 * @param array[] $rows    Lists of original, domain, context, translation.
	 * @param bool    $dry_run Whether to count only.
	 */
	protected function add_strings( $lang, array $rows, $dry_run ) {
		$list = array();
		foreach ( $rows as $row ) {
			if ( is_string( $row[0] ) && is_string( $row[3] ) && '' !== trim( $row[0] ) && '' !== trim( $row[3] ) && $row[0] !== $row[3] ) {
				$row[2] = mb_substr( (string) $row[2], 0, 190 );
				$list  += array( md5( $row[1] . "\0" . $row[2] . "\0" . $row[0] ) => $row );
			}
		}
		$strings = Plugin::get( 'strings' );
		foreach ( array_chunk( $list, self::STRINGS, true ) as $chunk ) {
			$known = $this->find_strings( $lang, array_keys( $chunk ) );
			foreach ( $known as $hash => $row ) {
				if ( $row->done ) {
					unset( $chunk[ $hash ] );
					$this->count( 'skipped' );
				}
			}
			if ( ! $chunk || $dry_run ) {
				$this->count( 'strings', count( $chunk ) );
				continue;
			}
			$strings->add( array_values( $chunk ) );
			foreach ( $this->find_strings( $lang, array_keys( $chunk ) ) as $hash => $row ) {
				// Refused translations have placeholders or markup that could break a page.
				$this->count( $strings->translate( (int) $row->id, $lang, $chunk[ $hash ][3] ) ? 'strings' : 'strings_refused' );
			}
		}
	}

	/**
	 * Finds stored strings.
	 *
	 * @param string   $lang   Language code.
	 * @param string[] $hashes Hashes, as computed by Strings::add().
	 * @return object[] id and done, by hash.
	 */
	private function find_strings( $lang, array $hashes ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.hash, s.id, t.id AS done FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE s.hash IN (' . self::in( $hashes, '%s' ) . ')', array_merge( array( Install::table( 'strings' ), Install::table( 'string_translations' ), $lang ), $hashes ) ) ); // phpcs:ignore WordPress.DB
		return array_column( (array) $rows, null, 'hash' );
	}

	/**
	 * Domain of a site text whose origin the other plugin did not record.
	 *
	 * @param string $text Original.
	 * @return string "option", "widget", or empty when unknown.
	 */
	protected static function site_domain( $text ) {
		static $widgets = null;
		if ( in_array( $text, array( get_option( 'blogname' ), get_option( 'blogdescription' ) ), true ) ) {
			return 'option';
		}
		if ( null === $widgets ) {
			global $wpdb;
			$widgets = array();
			foreach ( (array) $wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE 'widget\\_%'" ) as $value ) { // phpcs:ignore WordPress.DB
				foreach ( (array) self::decode( $value ) as $widget ) {
					if ( is_array( $widget ) && ! empty( $widget['title'] ) && is_string( $widget['title'] ) ) {
						$widgets[ $widget['title'] ] = true;
					}
				}
			}
		}
		return isset( $widgets[ $text ] ) ? 'widget' : '';
	}

	/**
	 * Says that some strings could not be placed.
	 *
	 * @param int $total Number of strings.
	 */
	protected function note_unplaced( $total ) {
		if ( $total > 0 ) {
			$this->count( 'strings_unplaced', $total );
			/* translators: %d: number of strings. */
			$this->notes[] = sprintf( __( 'Translated strings not imported, because it is not known which theme or plugin prints them: %d. Scan your theme and plugins in Translations > Site texts and translate them there.', 'liberonda-translate' ), $total );
		}
	}
}
