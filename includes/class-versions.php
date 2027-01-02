<?php
/**
 * Stored language versions of posts and terms.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * The only class that reads and writes the versions, meta and history tables.
 */
class Versions {

	/**
	 * What pages need of a version: everything but the segment map.
	 */
	const COLUMNS = 'id, object_type, object_id, lang, status, mode, title, content, excerpt, slug, source_hash, pending, updated_at, updated_by';

	/**
	 * Objects loaded together, by type and language. When the meta of one is needed, the others follow.
	 *
	 * @var array[]
	 */
	private $lists = array();

	const GROUP         = 'liberonda_translate';
	const HISTORY_LIMIT = 10;

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action(
			'deleted_post',
			function ( $id ) {
				$this->delete( 'post', $id );
			}
		);
		add_action(
			'delete_term',
			function ( $id ) {
				$this->delete( 'term', $id );
			}
		);
	}

	/**
	 * Cache key.
	 *
	 * @param string $kind Kind of entry.
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language.
	 * @return string
	 */
	private function key( $kind, $type, $id, $lang = '' ) {
		return $kind . ':' . $type . ':' . (int) $id . ':' . $lang;
	}

	/**
	 * Returns a version, whatever its status.
	 *
	 * @param string $type "post" or "term".
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return object|null
	 */
	public function get( $type, $id, $lang ) {
		$this->prime( $type, array( $id ), $lang );
		$row = wp_cache_get( $this->key( 'v', $type, $id, $lang ), self::GROUP );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Returns a version with its segment map, always from the database. Only for code that
	 * translates: the map is as large as the content and no page needs it.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return object|null
	 */
	public function whole( $type, $id, $lang ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s AND object_id = %d AND lang = %s', Install::table( 'versions' ), $type, $id, $lang ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Returns a version only if it is published.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return object|null
	 */
	public function published( $type, $id, $lang ) {
		$row = $this->get( $type, $id, $lang );
		/**
		 * Filters the version served to visitors. Used for previews.
		 *
		 * @param object|null $served Version, or null to serve the original.
		 * @param string      $type   Object type.
		 * @param int         $id     Object ID.
		 * @param string      $lang   Language code.
		 */
		return apply_filters( 'liberonda_translate_served_version', $row && 'publish' === $row->status && Plugin::languages()->is_visible( $lang ) ? $row : null, $type, $id, $lang );
	}

	/**
	 * Loads several versions with one query.
	 *
	 * @param string $type Object type.
	 * @param int[]  $ids  Object IDs.
	 * @param string $lang Language code.
	 */
	public function prime( $type, array $ids, $lang ) {
		global $wpdb;
		$missing = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id > 0 && false === wp_cache_get( $this->key( 'v', $type, $id, $lang ), self::GROUP ) ) {
				$missing[ $id ] = 0;
			}
		}
		if ( ! $missing ) {
			return;
		}
		if ( count( $missing ) > 1 ) {
			$this->lists[ get_current_blog_id() . ":$type:$lang" ][] = array_keys( $missing );
		}
		$in   = implode( ',', array_keys( $missing ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . " FROM %i WHERE object_type = %s AND lang = %s AND object_id IN ($in)", Install::table( 'versions' ), $type, $lang ) ); // phpcs:ignore WordPress.DB -- Integers only.
		foreach ( (array) $rows as $row ) {
			$missing[ (int) $row->object_id ] = $row;
		}
		foreach ( $missing as $id => $row ) {
			wp_cache_set( $this->key( 'v', $type, $id, $lang ), $row, self::GROUP, DAY_IN_SECONDS );
		}
	}

	/**
	 * Translated slug of a published version, or an empty string. Addresses are needed in every
	 * language, texts in one: unless the version is already loaded, only the summary is read.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return string
	 */
	public function slug( $type, $id, $lang ) {
		if ( false !== wp_cache_get( $this->key( 'v', $type, $id, $lang ), self::GROUP ) ) {
			$row = $this->published( $type, $id, $lang );
		} else {
			$row = $this->summary( $type, $id )[ $lang ] ?? null;
			$row = $row && 'publish' === $row->status && Plugin::languages()->is_visible( $lang ) ? $row : null;
			/** This filter is documented in published(). The version has no texts here. */
			$row = apply_filters( 'liberonda_translate_served_version', $row, $type, $id, $lang );
		}
		return $row ? (string) $row->slug : '';
	}

	/**
	 * Loads what slug() needs for several objects with one query.
	 *
	 * @param string $type Object type.
	 * @param int[]  $ids  Object IDs.
	 * @param string $lang Language code.
	 */
	public function prime_slugs( $type, array $ids, $lang ) {
		$missing = array();
		foreach ( $ids as $id ) {
			if ( false === wp_cache_get( $this->key( 'v', $type, $id, $lang ), self::GROUP ) ) {
				$missing[] = $id;
			}
		}
		$this->prime_summary( $type, $missing );
	}

	/**
	 * Status of each language for an object.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @return object[] Keyed by language: status, mode, pending, slug, source_hash, updated_at.
	 */
	public function summary( $type, $id ) {
		$this->prime_summary( $type, array( $id ) );
		return (array) wp_cache_get( $this->key( 's', $type, $id ), self::GROUP );
	}

	/**
	 * Loads several summaries with one query.
	 *
	 * @param string $type Object type.
	 * @param int[]  $ids  Object IDs.
	 */
	public function prime_summary( $type, array $ids ) {
		global $wpdb;
		$missing = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id > 0 && false === wp_cache_get( $this->key( 's', $type, $id ), self::GROUP ) ) {
				$missing[ $id ] = array();
			}
		}
		if ( ! $missing ) {
			return;
		}
		$in   = implode( ',', array_keys( $missing ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, lang, status, mode, pending, slug, source_hash, updated_at FROM %i WHERE object_type = %s AND object_id IN ($in)", Install::table( 'versions' ), $type ) ); // phpcs:ignore WordPress.DB -- Integers only.
		foreach ( (array) $rows as $row ) {
			$missing[ (int) $row->object_id ][ $row->lang ] = $row;
		}
		foreach ( $missing as $id => $list ) {
			wp_cache_set( $this->key( 's', $type, $id ), $list, self::GROUP, DAY_IN_SECONDS );
		}
	}

	/**
	 * Languages in which an object is available to visitors, default included.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @return string[]
	 */
	public function available( $type, $id ) {
		$languages = Plugin::languages();
		$codes     = array( $languages->default_code() );
		$summary   = $this->summary( $type, $id );
		foreach ( $languages->live() as $code => $language ) {
			if ( isset( $summary[ $code ] ) && 'publish' === $summary[ $code ]->status ) {
				$codes[] = $code;
			}
		}
		return array_values( array_unique( $codes ) );
	}

	/**
	 * Creates or updates a version. Omitted fields keep their stored value.
	 *
	 * @param string $type   Object type.
	 * @param int    $id     Object ID.
	 * @param string $lang   Language code.
	 * @param array  $fields Any of: title, content, excerpt, slug, status, mode, segments, source_hash, pending.
	 * @return object|\WP_Error Stored version.
	 */
	public function save( $type, $id, $lang, array $fields ) {
		global $wpdb;
		$languages = Plugin::languages();
		if ( ! $languages->get( $lang ) || $lang === $languages->default_code() ) {
			return new \WP_Error( 'liberonda_translate_language', __( 'This language cannot store a version.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		$old  = $this->whole( $type, $id, $lang );
		$base = $old ? (array) $old : array(
			'status'      => 'draft',
			'mode'        => 'free',
			'title'       => '',
			'content'     => '',
			'excerpt'     => '',
			'slug'        => '',
			'segments'    => '',
			'source_hash' => '',
			'pending'     => 0,
		);
		$keys = array( 'status', 'mode', 'title', 'content', 'excerpt', 'slug', 'segments', 'source_hash', 'pending' );
		$row  = array();
		foreach ( $keys as $key ) {
			$row[ $key ] = array_key_exists( $key, $fields ) && null !== $fields[ $key ] ? $fields[ $key ] : $base[ $key ];
		}
		$row['status']  = 'publish' === $row['status'] ? 'publish' : 'draft';
		$row['mode']    = 'linked' === $row['mode'] ? 'linked' : 'free';
		$row['pending'] = (int) $row['pending'];
		// An address that is already in use by this version never changes on its own.
		if ( ! $old || $old->slug !== $row['slug'] ) {
			$row['slug'] = $this->unique_slug( $type, $id, $lang, (string) $row['slug'] );
		}

		if ( $old ) {
			$changed = false;
			foreach ( $keys as $key ) {
				$changed = $changed || (string) $row[ $key ] !== (string) $old->$key;
			}
			if ( ! $changed ) {
				return $old;
			}
			if ( $old->title !== $row['title'] || $old->content !== $row['content'] || $old->excerpt !== $row['excerpt'] ) {
				$this->remember( $type, $id, $lang, $old );
			}
		}

		$row += array(
			'object_type' => $type,
			'object_id'   => (int) $id,
			'lang'        => $lang,
			'updated_at'  => current_time( 'mysql', true ),
			'updated_by'  => get_current_user_id(),
		);
		// phpcs:disable WordPress.DB
		$columns = array_keys( $row );
		$holders = array();
		$updates = array();
		foreach ( $columns as $column ) {
			$holders[] = in_array( $column, array( 'pending', 'object_id', 'updated_by' ), true ) ? '%d' : '%s';
			if ( ! in_array( $column, array( 'object_type', 'object_id', 'lang' ), true ) ) {
				$updates[] = "$column = VALUES($column)";
			}
		}
		// One atomic statement: two people saving at once cannot create duplicates.
		$sql    = 'INSERT INTO ' . Install::table( 'versions' ) . ' (' . implode( ',', $columns ) . ') VALUES (' . implode( ',', $holders ) . ') ON DUPLICATE KEY UPDATE ' . implode( ',', $updates );
		$result = $wpdb->query( $wpdb->prepare( $sql, array_values( $row ) ) );
		// phpcs:enable
		$this->clean( $type, $id );
		if ( false === $result ) {
			return new \WP_Error( 'liberonda_translate_db', __( 'The translation could not be saved.', 'liberonda-translate' ), array( 'status' => 500 ) );
		}
		/**
		 * Fires after a version is saved.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 */
		do_action( 'liberonda_translate_version_saved', $type, $id, $lang );
		return $this->get( $type, $id, $lang );
	}

	/**
	 * Deletes the versions of an object.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Only this language, or empty for all.
	 */
	public function delete( $type, $id, $lang = '' ) {
		global $wpdb;
		$where = array(
			'object_type' => $type,
			'object_id'   => (int) $id,
		);
		if ( $lang ) {
			$where['lang'] = $lang;
		}
		foreach ( array( 'versions', 'meta', 'history' ) as $table ) {
			$wpdb->delete( Install::table( $table ), $where ); // phpcs:ignore WordPress.DB
		}
		$this->clean( $type, $id );
		do_action( 'liberonda_translate_version_deleted', $type, $id, $lang );
	}

	/**
	 * Clears cached data for an object.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 */
	public function clean( $type, $id ) {
		wp_cache_delete( $this->key( 's', $type, $id ), self::GROUP );
		foreach ( Plugin::languages()->all() as $code => $language ) {
			wp_cache_delete( $this->key( 'v', $type, $id, $code ), self::GROUP );
			wp_cache_delete( $this->key( 'm', $type, $id, $code ), self::GROUP );
		}
		wp_cache_set_last_changed( self::GROUP );
		if ( 'post' === $type ) {
			clean_post_cache( $id );
		}
	}

	/**
	 * Makes a slug unique among the objects it could be confused with.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $slug Wanted slug.
	 * @return string
	 */
	public function unique_slug( $type, $id, $lang, $slug ) {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return '';
		}
		$base = $slug;
		$n    = 2;
		while ( $this->slug_taken( $type, $id, $lang, $slug ) ) {
			$suffix = '-' . $n;
			$cut    = function_exists( 'wp_truncate_slug' ) ? 'wp_truncate_slug' : '_truncate_post_slug'; // The old name is deprecated since WordPress 7.2.
			$slug   = $cut( $base, 200 - strlen( $suffix ) ) . $suffix;
			++$n;
		}
		return $slug;
	}

	/**
	 * Whether another object already answers to a slug in a language.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $slug Slug.
	 * @return bool
	 */
	private function slug_taken( $type, $id, $lang, $slug ) {
		global $wpdb;
		$table = Install::table( 'versions' );
		// phpcs:disable WordPress.DB
		if ( 'term' === $type ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				return false;
			}
			$from  = "{$wpdb->terms} o JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = o.term_id";
			$key   = 'o.term_id';
			$name  = 'o.slug';
			$where = $wpdb->prepare( 'tt.taxonomy = %s AND o.term_id <> %d', $term->taxonomy, $id );
		} else {
			$post = get_post( $id );
			if ( ! $post ) {
				return false;
			}
			// Posts and pages share the root of the site, so they must not collide.
			$types = in_array( $post->post_type, array( 'post', 'page' ), true ) ? array( 'post', 'page' ) : array( $post->post_type );
			$from  = "{$wpdb->posts} o";
			$key   = 'o.ID';
			$name  = 'o.post_name';
			$where = $wpdb->prepare( 'o.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND o.ID <> %d AND o.post_parent = %d AND o.post_status NOT IN ('trash','auto-draft','inherit')", array_merge( $types, array( $id, is_post_type_hierarchical( $post->post_type ) ? (int) $post->post_parent : 0 ) ) );
		}
		// Two queries, each with its own index: with OR, the whole table would be read.
		return $wpdb->get_var( $wpdb->prepare( "SELECT $key FROM $table v JOIN $from ON $key = v.object_id WHERE v.object_type = %s AND v.lang = %s AND v.slug = %s AND ", $type, $lang, $slug ) . $where . ' LIMIT 1' )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT $key FROM $from LEFT JOIN $table v ON v.object_type = %s AND v.object_id = $key AND v.lang = %s WHERE $name = %s AND COALESCE(v.slug,'') = '' AND ", $type, $lang, $slug ) . $where . ' LIMIT 1' );
		// phpcs:enable
	}

	/**
	 * Whether the slug of an original already leads to the translation of another object.
	 *
	 * @param string $type   Object type.
	 * @param int    $id     Object ID, 0 for a new one.
	 * @param string $kind   Post type or taxonomy.
	 * @param int    $above  Parent.
	 * @param string $slug   Slug.
	 * @return bool
	 */
	public function is_translated_slug( $type, $id, $kind, $above, $slug ) {
		global $wpdb;
		$table = Install::table( 'versions' );
		// phpcs:disable WordPress.DB
		if ( 'term' === $type ) {
			$join  = "JOIN {$wpdb->term_taxonomy} o ON o.term_id = v.object_id";
			$where = $wpdb->prepare( 'o.taxonomy = %s', $kind );
		} else {
			$types = in_array( $kind, array( 'post', 'page' ), true ) ? array( 'post', 'page' ) : array( $kind );
			$join  = "JOIN {$wpdb->posts} o ON o.ID = v.object_id";
			$where = $wpdb->prepare( 'o.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND o.post_parent = %d AND o.post_status NOT IN ('trash','auto-draft','inherit')", array_merge( $types, array( is_post_type_hierarchical( $kind ) ? (int) $above : 0 ) ) );
		}
		$codes = array_map( 'strval', array_keys( Plugin::languages()->all() ) );
		$langs = $codes ? $wpdb->get_col( $wpdb->prepare( "SELECT v.lang FROM $table v $join WHERE v.lang IN (" . implode( ',', array_fill( 0, count( $codes ), '%s' ) ) . ') AND v.object_type = %s AND v.slug = %s AND v.object_id <> %d AND ', array_merge( $codes, array( $type, $slug, $id ) ) ) . $where ) : array();
		// phpcs:enable
		foreach ( $langs as $lang ) {
			$own = $id ? $this->get( $type, $id, $lang ) : null;
			if ( ! $own || '' === $own->slug ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Published posts that can answer to a slug in a language.
	 *
	 * @param string $lang Language code.
	 * @param string $slug Slug.
	 * @return int[]
	 */
	public function posts_by_slug( $lang, $slug ) {
		global $wpdb;
		return array_map(
			'intval',
			array_merge(
				$wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM %i WHERE object_type = 'post' AND lang = %s AND slug = %s AND status = 'publish' LIMIT 20", Install::table( 'versions' ), $lang, $slug ) ), // phpcs:ignore WordPress.DB
				$wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' LIMIT 20", $slug ) ) // phpcs:ignore WordPress.DB
			)
		);
	}

	/*
	 * Meta.
	 */

	/**
	 * Translated meta of an object.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return array Values by key.
	 */
	public function meta( $type, $id, $lang ) {
		global $wpdb;
		$meta = wp_cache_get( $this->key( 'm', $type, $id, $lang ), self::GROUP );
		if ( is_array( $meta ) ) {
			return $meta;
		}
		$found = array( (int) $id => array() );
		foreach ( $this->lists[ get_current_blog_id() . ":$type:$lang" ] ?? array() as $list ) {
			if ( ! in_array( (int) $id, $list, true ) ) {
				continue;
			}
			foreach ( $list as $other ) {
				if ( ! is_array( wp_cache_get( $this->key( 'm', $type, $other, $lang ), self::GROUP ) ) ) {
					$found[ $other ] = array();
				}
			}
		}
		$in   = implode( ',', array_keys( $found ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, meta_key, meta_value FROM %i WHERE object_type = %s AND lang = %s AND object_id IN ($in)", Install::table( 'meta' ), $type, $lang ) ); // phpcs:ignore WordPress.DB -- Integers only.
		foreach ( (array) $rows as $row ) {
			$found[ (int) $row->object_id ][ $row->meta_key ] = maybe_unserialize( $row->meta_value );
		}
		foreach ( $found as $other => $meta ) {
			wp_cache_set( $this->key( 'm', $type, $other, $lang ), $meta, self::GROUP, DAY_IN_SECONDS );
		}
		return $found[ (int) $id ];
	}

	/**
	 * Stores one translated meta value.
	 *
	 * @param string $type  Object type.
	 * @param int    $id    Object ID.
	 * @param string $lang  Language code.
	 * @param string $key   Meta key.
	 * @param mixed  $value Value, or null to delete it.
	 */
	public function set_meta( $type, $id, $lang, $key, $value ) {
		global $wpdb;
		$table = Install::table( 'meta' );
		// phpcs:disable WordPress.DB
		if ( null === $value ) {
			$wpdb->delete(
				$table,
				array(
					'object_type' => $type,
					'object_id'   => (int) $id,
					'lang'        => $lang,
					'meta_key'    => $key,
				)
			);
		} else {
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (object_type,object_id,lang,meta_key,meta_value) VALUES (%s,%d,%s,%s,%s) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)',
					$table,
					$type,
					$id,
					$lang,
					$key,
					maybe_serialize( $value )
				)
			);
		}
		// phpcs:enable
		wp_cache_delete( $this->key( 'm', $type, $id, $lang ), self::GROUP );
	}

	/**
	 * Whether a meta key holds text that can differ by language.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public function is_translatable_meta( $key ) {
		static $all = array();
		$site       = get_current_blog_id();
		$patterns   = $all[ $site ] ?? null;
		if ( null === $patterns || did_action( 'liberonda_translate_reset_meta' ) ) {
			$list = array(
				'_yoast_wpseo_title',
				'_yoast_wpseo_metadesc',
				'_yoast_wpseo_focuskw',
				'_yoast_wpseo_opengraph-title',
				'_yoast_wpseo_opengraph-description',
				'_yoast_wpseo_twitter-title',
				'_yoast_wpseo_twitter-description',
				'_yoast_wpseo_bctitle',
				'rank_math_title',
				'rank_math_description',
				'rank_math_focus_keyword',
				'rank_math_facebook_title',
				'rank_math_facebook_description',
				'rank_math_twitter_title',
				'rank_math_twitter_description',
				'rank_math_breadcrumb_title',
				'_seopress_titles_title',
				'_seopress_titles_desc',
				'_seopress_social_fb_title',
				'_seopress_social_fb_desc',
				'_seopress_social_twitter_title',
				'_seopress_social_twitter_desc',
				'_elementor_data',
				'footnotes',
				'_purchase_note',
				'_button_text',
			);
			$list = array_merge( $list, preg_split( '/[\s,]+/', (string) Plugin::setting( 'meta_keys' ), -1, PREG_SPLIT_NO_EMPTY ) );
			/**
			 * Filters the meta keys that can be translated. "*" matches any characters.
			 *
			 * @param string[] $list Meta keys.
			 */
			$list         = (array) apply_filters( 'liberonda_translate_meta_keys', $list );
			$patterns     = $list ? '/^(?:' . implode(
				'|',
				array_map(
					static function ( $item ) {
						return str_replace( '\*', '.*', preg_quote( $item, '/' ) );
					},
					$list
				)
			) . ')$/' : '/^$/';
			$all[ $site ] = $patterns;
		}
		return (bool) preg_match( $patterns, (string) $key );
	}

	/*
	 * History.
	 */

	/**
	 * Keeps a copy of a version before it changes.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param object $row  Version.
	 */
	private function remember( $type, $id, $lang, $row ) {
		global $wpdb;
		// phpcs:disable WordPress.DB
		$table = Install::table( 'history' );
		$wpdb->insert(
			$table,
			array(
				'object_type' => $type,
				'object_id'   => (int) $id,
				'lang'        => $lang,
				'data'        => wp_json_encode(
					array(
						'title'       => $row->title,
						'content'     => $row->content,
						'excerpt'     => $row->excerpt,
						'mode'        => $row->mode,
						'segments'    => $row->segments,
						'source_hash' => $row->source_hash,
					)
				),
				'created_at'  => $row->updated_at,
				'created_by'  => (int) $row->updated_by,
			)
		);
		$old = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE object_type = %s AND object_id = %d AND lang = %s ORDER BY id DESC LIMIT 100 OFFSET %d', $table, $type, $id, $lang, self::HISTORY_LIMIT ) );
		if ( $old ) {
			$wpdb->query( "DELETE FROM $table WHERE id IN (" . implode( ',', array_map( 'intval', $old ) ) . ')' );
		}
		// phpcs:enable
	}

	/**
	 * Earlier copies of a version, newest first.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return array[]
	 */
	public function history( $type, $id, $lang ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, data, created_at, created_by FROM %i WHERE object_type = %s AND object_id = %d AND lang = %s ORDER BY id DESC', Install::table( 'history' ), $type, $id, $lang ) ); // phpcs:ignore WordPress.DB
		$list = array();
		foreach ( (array) $rows as $row ) {
			$user   = get_userdata( $row->created_by );
			$list[] = array(
				'id'     => (int) $row->id,
				'date'   => get_date_from_gmt( $row->created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
				'author' => $user ? $user->display_name : '',
				'data'   => (array) json_decode( $row->data, true ),
			);
		}
		return $list;
	}

	/**
	 * Hash used to tell whether the original changed after it was translated.
	 *
	 * @param string $title   Title.
	 * @param string $content Content.
	 * @param string $excerpt Excerpt.
	 * @return string
	 */
	public static function source_hash( $title, $content, $excerpt ) {
		return md5( trim( $title ) . "\0" . trim( $content ) . "\0" . trim( $excerpt ) );
	}
}
