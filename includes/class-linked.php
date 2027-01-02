<?php
/**
 * Versions whose structure follows the original.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Segments view: reads, saves and refreshes linked versions.
 */
class Linked {

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action( 'wp_after_insert_post', array( $this, 'refresh_post' ), 20 );
		add_action( 'edited_term', array( $this, 'refresh_term' ), 20 );
	}

	/**
	 * Original texts of an object.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @return array|null title, content, excerpt, slug, meta.
	 */
	public static function source( $type, $id ) {
		if ( 'term' === $type ) {
			global $wpdb;
			$term = $wpdb->get_row( $wpdb->prepare( "SELECT t.name, t.slug, tt.description FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.term_id = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB -- The unfiltered original is needed.
			if ( ! $term ) {
				return null;
			}
			$source = array(
				'title'   => $term->name,
				'content' => $term->description,
				'excerpt' => '',
				'slug'    => $term->slug,
			);
		} else {
			$post = \WP_Post::get_instance( $id );
			if ( ! $post ) {
				return null;
			}
			$source = array(
				'title'   => $post->post_title,
				'content' => $post->post_content,
				'excerpt' => $post->post_excerpt,
				'slug'    => $post->post_name,
			);
		}
		$source['meta'] = array();
		$versions       = Plugin::versions();
		$all            = Plugin::get( 'editing' )->raw(
			static function () use ( $type, $id ) {
				return get_metadata( $type, $id );
			}
		);
		foreach ( (array) $all as $key => $values ) {
			$value = maybe_unserialize( $values[0] ?? '' );
			if ( is_string( $value ) && '' !== trim( $value ) && $versions->is_translatable_meta( $key ) ) {
				$source['meta'][ $key ] = $value;
			}
		}
		/**
		 * Filters the texts of the original that translations are made from.
		 *
		 * @param array  $source title, content, excerpt, slug, meta.
		 * @param string $type   Object type.
		 * @param int    $id     Object ID.
		 */
		return (array) apply_filters( 'liberonda_translate_source', $source, $type, $id );
	}

	/**
	 * Hash of the original, meta included.
	 *
	 * @param array $source Result of source().
	 * @return string
	 */
	public static function hash( array $source ) {
		return Versions::source_hash( $source['title'], $source['content'], $source['excerpt'] . "\0" . wp_json_encode( $source['meta'] ) );
	}

	/**
	 * Whether a meta value is page builder JSON.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Value.
	 * @return bool
	 */
	public static function is_json( $key, $value ) {
		return '_elementor_data' === $key || ( isset( $value[1] ) && in_array( $value[0], array( '[', '{' ), true ) && is_array( json_decode( $value, true ) ) );
	}

	/**
	 * Whether the text of an object lives in a page builder and not in its content.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @return bool
	 */
	public static function has_builder( $type, $id ) {
		$source = self::source( $type, $id );
		return isset( $source['meta']['_elementor_data'] );
	}

	/**
	 * Data for the Segments view.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return array|\WP_Error
	 */
	public function view( $type, $id, $lang ) {
		$source = self::source( $type, $id );
		if ( ! $source ) {
			return new \WP_Error( 'liberonda_translate_missing', __( 'The original could not be found.', 'liberonda-translate' ), array( 'status' => 404 ) );
		}
		$versions = Plugin::versions();
		$version  = $versions->whole( $type, $id, $lang );
		$linked   = ! $version || 'linked' === $version->mode;
		$map      = $version ? (array) json_decode( $version->segments, true ) : array();
		$meta     = $versions->meta( $type, $id, $lang );
		$rows     = array();

		$rows[] = $this->row( 'title', $source['title'], $version->title ?? '', $map );
		if ( '' !== trim( $source['excerpt'] ) ) {
			$rows[] = $this->row( 'excerpt', $source['excerpt'], $version->excerpt ?? '', $map );
		}
		$segments = Segmenter::extract( $source['content'] );
		$texts    = array();
		foreach ( $source['meta'] as $key => $value ) {
			if ( self::is_json( $key, $value ) ) {
				$segments += Segmenter::extract( $value, true );
			} else {
				$rows[] = $this->row( 'meta:' . $key, $value, isset( $meta[ $key ] ) && is_string( $meta[ $key ] ) ? $meta[ $key ] : '', $map );
			}
		}
		if ( $linked ) {
			foreach ( $segments as $hash => $text ) {
				$rows[] = array(
					'field'   => 'segment',
					'key'     => $hash,
					'source'  => $text,
					'target'  => $map[ $hash ]['t'] ?? '',
					'machine' => ! empty( $map[ $hash ]['m'] ),
					'stale'   => false,
				);
			}
		}
		foreach ( $rows as $row ) {
			if ( '' === $row['target'] ) {
				$texts[] = $row['source'];
			}
		}
		$known = $texts ? Plugin::get( 'memory' )->find( $lang, $texts ) : array();
		foreach ( $rows as &$row ) {
			$hit                 = '' === $row['target'] ? ( $known[ Segmenter::hash( $row['source'] ) ] ?? null ) : null;
			$row['suggestion']   = $hit ? $hit['t'] : '';
			$row['from_machine'] = $hit ? (bool) $hit['m'] : false;
		}
		unset( $row );

		return array(
			'type'     => $type,
			'id'       => (int) $id,
			'lang'     => $lang,
			'exists'   => (bool) $version,
			'mode'     => $linked ? 'linked' : 'free',
			'status'   => $version ? $version->status : 'draft',
			'hash'     => self::hash( $source ),
			'outdated' => $version && $version->source_hash && self::hash( $source ) !== $version->source_hash,
			'slug'     => array(
				'source' => urldecode( $source['slug'] ),
				'target' => $version ? urldecode( $version->slug ) : '',
			),
			'rows'     => $rows,
		);
	}

	/**
	 * One field row.
	 *
	 * @param string $field  Field.
	 * @param string $source Original.
	 * @param string $target Translation.
	 * @param array  $map    Segment map, which also remembers machine made fields.
	 * @return array
	 */
	private function row( $field, $source, $target, array $map ) {
		return array(
			'field'   => $field,
			'key'     => $field,
			'source'  => $source,
			'target'  => (string) $target,
			'machine' => ! empty( $map[ $field ]['m'] ),
			'stale'   => self::is_stale( $field, $source, (string) $target, $map ),
		);
	}

	/**
	 * Whether the original of a field changed after it was translated.
	 *
	 * @param string $field  Field.
	 * @param string $source Original.
	 * @param string $target Translation.
	 * @param array  $map    Segment map. "s" is the hash of the text that was translated.
	 * @return bool
	 */
	private static function is_stale( $field, $source, $target, array $map ) {
		return '' !== trim( $target ) && isset( $map[ $field ]['s'] ) && Segmenter::hash( $source ) !== $map[ $field ]['s'];
	}

	/**
	 * Segment map as it is stored.
	 *
	 * @param array $map Segment map.
	 * @return string
	 */
	private static function encode( array $map ) {
		return $map ? wp_json_encode( $map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '{}';
	}

	/**
	 * All sentences of an original: content and page builder data.
	 *
	 * @param array $source Result of source().
	 * @return string[] Keyed by hash.
	 */
	private static function segments( array $source ) {
		$segments = Segmenter::extract( $source['content'] );
		foreach ( $source['meta'] as $key => $value ) {
			if ( self::is_json( $key, $value ) ) {
				$segments += Segmenter::extract( $value, true );
			}
		}
		return $segments;
	}

	/**
	 * Counts what is left to do, and remembers which original each field was made from.
	 *
	 * @param array $source Original.
	 * @param array $map    Segment map, completed.
	 * @param array $fields Translated title and excerpt.
	 * @param array $meta   Translated meta.
	 * @return int
	 */
	private function count_pending( array $source, array &$map, array $fields, array $meta ) {
		$pending = '' === trim( (string) ( $fields['title'] ?? '' ) ) && '' !== trim( $source['title'] ) ? 1 : 0;
		$texts   = array(
			'title'   => array( $source['title'], $fields['title'] ?? '' ),
			'excerpt' => array( $source['excerpt'], $fields['excerpt'] ?? '' ),
		);
		foreach ( $source['meta'] as $key => $value ) {
			if ( ! self::is_json( $key, $value ) ) {
				$texts[ 'meta:' . $key ] = array( $value, is_string( $meta[ $key ] ?? null ) ? $meta[ $key ] : '' );
			}
		}
		foreach ( $texts as $field => $pair ) {
			if ( '' === trim( (string) $pair[1] ) ) {
				unset( $map[ $field ] );
			} elseif ( ! isset( $map[ $field ]['s'] ) ) {
				$map[ $field ]['s'] = Segmenter::hash( $pair[0] );
			} elseif ( self::is_stale( $field, $pair[0], $pair[1], $map ) ) {
				++$pending;
			}
		}
		foreach ( self::segments( $source ) as $hash => $text ) {
			$pending += empty( $map[ $hash ]['t'] ) ? 1 : 0;
		}
		return $pending;
	}

	/**
	 * Adds sentences that a person has already translated elsewhere.
	 *
	 * @param string $lang   Language code.
	 * @param array  $source Original.
	 * @param array  $map    Segment map.
	 * @return array
	 */
	private function fill( $lang, array $source, array $map ) {
		$missing = array_diff_key( self::segments( $source ), $map );
		foreach ( $missing ? Plugin::get( 'memory' )->find( $lang, $missing ) : array() as $key => $hit ) {
			if ( ! $hit['m'] ) {
				$map[ $key ] = array( 't' => $hit['t'] );
			}
		}
		return $map;
	}

	/**
	 * Saves work done in the Segments view.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param array  $data rows (list of key, target, machine, source), slug, status, relink, reviewed.
	 * @return array|\WP_Error Fresh view data. "rejected" lists the sentences that are no longer in the original.
	 */
	public function save( $type, $id, $lang, array $data ) {
		$source = self::source( $type, $id );
		if ( ! $source ) {
			return new \WP_Error( 'liberonda_translate_missing', __( 'The original could not be found.', 'liberonda-translate' ), array( 'status' => 404 ) );
		}
		$versions = Plugin::versions();
		$version  = $versions->whole( $type, $id, $lang );
		$linked   = ! $version || 'linked' === $version->mode || ! empty( $data['relink'] );
		$map      = $version ? (array) json_decode( $version->segments, true ) : array();
		$segments = self::segments( $source );
		$fields   = array();
		$pairs    = array();
		$rejected = array();
		foreach ( (array) ( $data['rows'] ?? array() ) as $row ) {
			$key     = (string) ( $row['key'] ?? '' );
			$machine = ! empty( $row['machine'] );
			$target  = (string) ( $row['target'] ?? '' );
			$text    = null;
			if ( 'title' === $key || 'excerpt' === $key ) {
				$text           = $source[ $key ];
				$target         = $this->clean( $target );
				$fields[ $key ] = $target;
			} elseif ( 0 === strpos( $key, 'meta:' ) ) {
				$meta_key = substr( $key, 5 );
				if ( ! isset( $source['meta'][ $meta_key ] ) || self::is_json( $meta_key, $source['meta'][ $meta_key ] ) ) {
					continue;
				}
				$text   = $source['meta'][ $meta_key ];
				$target = $this->clean( $target );
				$versions->set_meta( $type, $id, $lang, $meta_key, '' === $target ? null : $target );
			} elseif ( isset( $segments[ $key ] ) ) {
				$text   = $segments[ $key ];
				$target = $this->clean( $target );
				if ( '' === $target ) {
					unset( $map[ $key ] );
				} else {
					$map[ $key ] = array( 't' => $target );
				}
			}
			if ( null === $text ) {
				// The original changed meanwhile. The memory keeps the work, the screen reports it.
				$target = $this->clean( $target );
				if ( '' !== $target ) {
					$rejected[] = $key;
					$text       = (string) ( $row['source'] ?? '' );
					if ( Segmenter::hash( $text ) === $key ) {
						$pairs[] = array( $text, $target, $machine );
					}
				}
				continue;
			}
			if ( ! isset( $segments[ $key ] ) ) {
				// Typed against an older original: it belongs to that text, and is reported as outdated.
				$text = isset( $row['source'] ) && '' !== $row['source'] ? (string) $row['source'] : $text;
				if ( '' === $target ) {
					unset( $map[ $key ] );
				} else {
					$map[ $key ] = array( 's' => Segmenter::hash( $text ) );
				}
			}
			if ( $machine && '' !== $target ) {
				$map[ $key ]['m'] = 1;
			} elseif ( isset( $map[ $key ]['m'] ) ) {
				unset( $map[ $key ]['m'] );
			}
			if ( '' !== $target ) {
				$pairs[] = array( $text, $target, $machine );
			}
		}
		Plugin::get( 'memory' )->store( $lang, $pairs );

		if ( isset( $data['slug'] ) ) {
			$fields['slug'] = sanitize_title( $data['slug'] );
		}
		if ( isset( $data['status'] ) ) {
			$fields['status'] = $data['status'];
		}
		if ( $linked ) {
			if ( $version && 'free' === $version->mode ) {
				$map = $this->fill( $lang, $source, (array) self::clean_value( $map ) );
			}
			$fields += $this->compile(
				$type,
				$id,
				$lang,
				$source,
				$map,
				$fields + array(
					'title'   => $version->title ?? '',
					'excerpt' => $version->excerpt ?? '',
				)
			);
		} else {
			$fields['segments'] = self::encode( $map );
			if ( ! empty( $data['reviewed'] ) ) {
				$fields['source_hash'] = self::hash( $source );
				$fields['pending']     = 0;
				$originals             = array(
					'title'   => $source['title'],
					'excerpt' => $source['excerpt'],
				);
				foreach ( $source['meta'] as $meta_key => $value ) {
					$originals[ 'meta:' . $meta_key ] = $value;
				}
				foreach ( array_intersect_key( $originals, $map ) as $field => $text ) {
					$map[ $field ]['s'] = Segmenter::hash( $text );
				}
				$fields['segments'] = self::encode( $map );
			}
		}
		$saved = $versions->save( $type, $id, $lang, $fields );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$view = $this->view( $type, $id, $lang );
		return is_wp_error( $view ) ? $view : $view + array( 'rejected' => $rejected );
	}

	/**
	 * Brings back an earlier copy. A linked one is built again on the current original.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param array  $copy Data from the history, and status when it must change.
	 * @return array|\WP_Error Fresh view data.
	 */
	public function restore( $type, $id, $lang, array $copy ) {
		$source = self::source( $type, $id );
		if ( ! $source ) {
			return new \WP_Error( 'liberonda_translate_missing', __( 'The original could not be found.', 'liberonda-translate' ), array( 'status' => 404 ) );
		}
		$fields = array_intersect_key( $copy, array_flip( array( 'title', 'content', 'excerpt', 'mode', 'segments', 'status' ) ) );
		// The copy can be the work of someone who may write more than who brings it back.
		foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
			if ( isset( $fields[ $field ] ) ) {
				$fields[ $field ] = self::clean_html( (string) $fields[ $field ] );
			}
		}
		// Copies do not hold the custom fields, so what is known about those stays as it is now.
		$is_meta = static function ( $key ) {
			return 0 === strpos( $key, 'meta:' );
		};
		$current = $this->old_map( $type, $id, $lang );
		$map     = array_filter( $current, $is_meta, ARRAY_FILTER_USE_KEY );
		foreach ( (array) self::clean_value( (array) json_decode( (string) ( $copy['segments'] ?? '' ), true ) ) as $key => $entry ) {
			if ( ! $is_meta( $key ) ) {
				$map[ $key ] = $entry;
			}
		}
		$fields['segments'] = self::encode( $map );
		if ( 'linked' === ( $copy['mode'] ?? '' ) ) {
			$fields = array_merge( $fields, $this->compile( $type, $id, $lang, $source, $map + array_intersect_key( $current, self::segments( $source ) ), $fields ) );
		} else {
			$fields['source_hash'] = (string) ( $copy['source_hash'] ?? '' );
			$fields['pending']     = self::hash( $source ) === $fields['source_hash'] ? 0 : 1;
		}
		$saved = Plugin::versions()->save( $type, $id, $lang, $fields );
		return is_wp_error( $saved ) ? $saved : $this->view( $type, $id, $lang );
	}

	/**
	 * Builds the complete content of a linked version.
	 *
	 * @param string $type   Object type.
	 * @param int    $id     Object ID.
	 * @param string $lang   Language code.
	 * @param array  $source Original.
	 * @param array  $map    Segment map.
	 * @param array  $fields Translated title and excerpt, used to count what is missing.
	 * @return array Fields for Versions::save().
	 */
	private function compile( $type, $id, $lang, array $source, array $map, array $fields ) {
		$versions = Plugin::versions();
		foreach ( $source['meta'] as $key => $value ) {
			if ( self::is_json( $key, $value ) ) {
				$versions->set_meta( $type, $id, $lang, $key, Segmenter::extract( $value, true ) ? Segmenter::apply( $value, $map, true ) : null );
			}
		}
		$pending = $this->count_pending( $source, $map, $fields, $versions->meta( $type, $id, $lang ) );
		// Unused segments are dropped: the translation memory still knows them.
		$keep = array_flip( array( 'title', 'excerpt' ) ) + self::segments( $source );
		foreach ( array_keys( $map ) as $key ) {
			if ( ! isset( $keep[ $key ] ) && 0 !== strpos( $key, 'meta:' ) ) {
				unset( $map[ $key ] );
			}
		}
		return array(
			'mode'        => 'linked',
			'content'     => Segmenter::apply( $source['content'], $map ),
			'segments'    => self::encode( $map ),
			'source_hash' => self::hash( $source ),
			'pending'     => $pending,
		);
	}

	/**
	 * Saves a version that was written as a whole page.
	 *
	 * @param string      $type   Object type.
	 * @param int         $id     Object ID.
	 * @param string      $lang   Language code.
	 * @param array       $fields Unslashed, sanitised. Any of: title, content, excerpt, slug.
	 * @param array       $first  Original as it is stored: title, content, excerpt.
	 * @param string|null $status New status, or null to keep the one it has.
	 * @param string      $known  Hash of the original that was on screen, if known.
	 * @return object|\WP_Error Stored version.
	 */
	public function save_page( $type, $id, $lang, array $fields, array $first, $status, $known = '' ) {
		$version = Plugin::versions()->whole( $type, $id, $lang );
		$full    = array();
		foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
			$stored         = $version ? $version->$field : '';
			$full[ $field ] = $fields[ $field ] ?? $stored;
			if ( 'content' === $field ) {
				// First save: an untouched text is what the editor was showing, the original.
				$full[ $field ] = '' === $full[ $field ] && ! isset( $fields[ $field ] ) ? $first['content'] : $full[ $field ];
			} elseif ( Segmenter::hash( $full[ $field ] ) === Segmenter::hash( $first[ $field ] ) && $full[ $field ] !== $stored ) {
				// Not translated. A copy would not follow the original.
				$full[ $field ] = '';
			}
		}
		$fields = array_merge( $fields, $full, $this->adopt( $type, $id, $lang, $full, $known ) );
		if ( null !== $status ) {
			$fields['status'] = $status;
		}
		return Plugin::versions()->save( $type, $id, $lang, $fields );
	}

	/**
	 * Decides whether a version edited as a page can stay linked, and learns from it.
	 *
	 * @param string $type   Object type.
	 * @param int    $id     Object ID.
	 * @param string $lang   Language code.
	 * @param array  $fields Fields being saved: title, content, excerpt.
	 * @param string $known  Hash of the original when the editor was opened, if known.
	 * @return array Extra fields for Versions::save().
	 */
	public function adopt( $type, $id, $lang, array $fields, $known = '' ) {
		$source = self::source( $type, $id );
		if ( ! $source ) {
			return array(
				'mode'        => 'free',
				'segments'    => '',
				'pending'     => 0,
				'source_hash' => '',
			);
		}
		$versions = Plugin::versions();
		$version  = $versions->whole( $type, $id, $lang );
		$old      = $version ? (array) json_decode( $version->segments, true ) : array();
		$hash     = self::hash( $source );
		$moved_on = '' !== $known && $known !== $hash;
		// The map is kept for the day the page follows its original again.
		$free = array(
			'mode'        => 'free',
			'segments'    => self::encode( $old ),
			'pending'     => $moved_on ? 1 : 0,
			'source_hash' => $moved_on ? $known : $hash,
		);
		if ( $version && 'free' === $version->mode && $version->pending ) {
			// The original changed. Only a person can say that this text has caught up.
			$free['pending']     = 1;
			$free['source_hash'] = $version->source_hash;
			return $free;
		}

		$learn = array();
		$map   = array();
		foreach ( array( 'title', 'excerpt' ) as $field ) {
			$text = (string) ( $fields[ $field ] ?? '' );
			if ( '' === $text ) {
				continue;
			}
			if ( $version && $version->$field === $text && isset( $old[ $field ] ) ) {
				$map[ $field ] = $old[ $field ];
				continue;
			}
			// Without knowing which original was on screen, the field has to be checked.
			$map[ $field ] = array( 's' => $moved_on ? '' : Segmenter::hash( $source[ $field ] ) );
			if ( ! $moved_on && Segmenter::hash( $text ) !== Segmenter::hash( $source[ $field ] ) ) {
				$learn[] = array( $source[ $field ], $text );
			}
		}
		foreach ( $old as $key => $entry ) {
			if ( 0 === strpos( $key, 'meta:' ) ) {
				$map[ $key ] = $entry;
			}
		}

		$content = isset( $fields['content'] ) ? self::plain_breaks( $fields['content'] ) : null;
		$extra   = array();
		if ( $version && 'linked' === $version->mode && $version->source_hash === $hash && self::plain_breaks( $version->content ) === $content ) {
			// Only other fields were edited.
			$map  += $old;
			$pairs = array();
		} else {
			$pairs = null;
			if ( null !== $content && ! isset( $source['meta']['_elementor_data'] ) ) {
				$filled = Segmenter::complete( $source['content'], $content, $old );
				if ( $filled !== $content ) {
					$extra['content'] = $filled;
				}
				$pairs = Segmenter::align( $source['content'], $filled );
				// A translation can move a tag or a number, and then its structure is not the one of the original.
				$pairs = null === $pairs && ! $moved_on ? Segmenter::realign( $source['content'], $filled, $old ) : $pairs;
			}
		}
		if ( null === $pairs || self::is_moved( $pairs, $old ) ) {
			Plugin::get( 'memory' )->store( $lang, $learn );
			$free['segments'] = self::encode( $map + $old );
			return $free;
		}
		foreach ( $pairs as $pair ) {
			$key = Segmenter::hash( $pair[0] );
			if ( ( $old[ $key ]['t'] ?? null ) === $pair[1] ) {
				// Untouched: what a machine wrote stays marked as such.
				$map[ $key ] = $old[ $key ];
			} elseif ( Segmenter::hash( $pair[0] ) !== Segmenter::hash( $pair[1] ) ) {
				if ( $moved_on && ! isset( $old[ $key ] ) ) {
					// Written for a sentence that has changed since. Nobody knows if it still fits.
					return $free;
				}
				$map[ $key ] = array( 't' => $pair[1] );
				$learn[]     = $pair;
			}
		}
		$meta = $versions->meta( $type, $id, $lang );
		foreach ( $source['meta'] as $key => $value ) {
			if ( self::is_json( $key, $value ) ) {
				$map += array_intersect_key( $old, Segmenter::extract( $value, true ) );
				$map += self::meta_map( $value, $meta[ $key ] ?? '' );
			}
		}
		Plugin::get( 'memory' )->store( $lang, $learn );
		$pending = $this->count_pending( $source, $map, $fields, $meta );
		return $extra + array(
			'mode'        => 'linked',
			'segments'    => self::encode( $map ),
			'pending'     => $pending,
			'source_hash' => $hash,
		);
	}

	/**
	 * Browsers send Windows line breaks, WordPress stores both kinds.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function plain_breaks( $text ) {
		return str_replace( "\r\n", "\n", (string) $text );
	}

	/**
	 * Whether sentences were moved around: a translation now stands where another sentence is
	 * in the original, and that other sentence has a new text.
	 *
	 * @param array[] $pairs Pairs of original and translation.
	 * @param array   $old   Segment map before the change.
	 * @return bool
	 */
	private static function is_moved( array $pairs, array $old ) {
		$before = array();
		$after  = array();
		foreach ( $pairs as $pair ) {
			$key            = Segmenter::hash( $pair[0] );
			$before[ $key ] = $old[ $key ]['t'] ?? $pair[0];
			$after[ $key ]  = $pair[1];
		}
		$left = array();
		foreach ( $before as $key => $text ) {
			if ( $after[ $key ] !== $text ) {
				$left[ $text ] = $key;
			}
		}
		foreach ( $after as $key => $text ) {
			if ( isset( $left[ $text ] ) && $left[ $text ] !== $key ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Segment map of a JSON meta value and its translation.
	 *
	 * @param string $source Original.
	 * @param mixed  $target Translation.
	 * @return array
	 */
	private static function meta_map( $source, $target ) {
		$map = array();
		foreach ( is_string( $target ) && '' !== $target ? (array) Segmenter::align( $source, $target, true ) : array() as $pair ) {
			if ( $pair[0] !== $pair[1] ) {
				$map[ Segmenter::hash( $pair[0] ) ] = array( 't' => $pair[1] );
			}
		}
		return $map;
	}

	/**
	 * Learns from JSON meta, such as footnotes, saved by a native editor after the text.
	 *
	 * @param int    $id    Post ID.
	 * @param string $lang  Language code.
	 * @param string $key   Meta key.
	 * @param mixed  $value Translation.
	 * @param string $known Hash of the original when the editor was opened, if known.
	 */
	public function adopt_meta( $id, $lang, $key, $value, $known = '' ) {
		$version = Plugin::versions()->whole( 'post', $id, $lang );
		$source  = self::source( 'post', $id );
		if ( ! $version || 'linked' !== $version->mode || ! $source || ! isset( $source['meta'][ $key ] ) ) {
			return;
		}
		$old = (array) json_decode( $version->segments, true );
		$map = $old;
		// The original changed while the editor was open: what was typed has to be checked.
		$moved_on = '' !== $known && self::hash( $source ) !== $known;
		if ( self::is_json( $key, $source['meta'][ $key ] ) ) {
			foreach ( $moved_on ? array() : self::meta_map( $source['meta'][ $key ], $value ) as $hash => $entry ) {
				if ( ( $old[ $hash ]['t'] ?? null ) !== $entry['t'] ) {
					$map[ $hash ] = $entry;
				}
			}
		} else {
			$map[ 'meta:' . $key ] = array( 's' => $moved_on ? '' : Segmenter::hash( $source['meta'][ $key ] ) );
		}
		$pending = $this->count_pending( $source, $map, (array) $version, Plugin::versions()->meta( 'post', $id, $lang ) );
		Plugin::versions()->save(
			'post',
			$id,
			$lang,
			array(
				'segments' => self::encode( $map ),
				'pending'  => $pending,
			)
		);
	}

	/**
	 * Stored segment map.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return array
	 */
	private function old_map( $type, $id, $lang ) {
		$version = Plugin::versions()->whole( $type, $id, $lang );
		return $version ? (array) json_decode( $version->segments, true ) : array();
	}

	/**
	 * Rebuilds the linked versions of a post after its original changes.
	 *
	 * @param int $id Post ID.
	 */
	public function refresh_post( $id ) {
		if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) ) {
			return;
		}
		$this->refresh( 'post', $id );
	}

	/**
	 * Rebuilds the linked versions of a term after its original changes.
	 *
	 * @param int $id Term ID.
	 */
	public function refresh_term( $id ) {
		$this->refresh( 'term', $id );
	}

	/**
	 * Rebuilds linked versions. New sentences are filled from the translation memory when
	 * a person has already translated them elsewhere, and are otherwise counted as pending.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 */
	public function refresh( $type, $id ) {
		$versions = Plugin::versions();
		$summary  = $versions->summary( $type, $id );
		if ( ! $summary ) {
			return;
		}
		$source = self::source( $type, $id );
		if ( ! $source ) {
			return;
		}
		$hash = self::hash( $source );
		foreach ( $summary as $lang => $info ) {
			if ( ! Plugin::languages()->get( $lang ) ) {
				continue;
			}
			if ( 'linked' !== $info->mode ) {
				// Its text is independent: only tell translators that the original moved on.
				$versions->save( $type, $id, $lang, array( 'pending' => $info->source_hash && $info->source_hash !== $hash ? 1 : 0 ) );
				continue;
			}
			if ( $info->source_hash === $hash ) {
				continue;
			}
			$version = $versions->whole( $type, $id, $lang );
			$map     = (array) json_decode( $version->segments, true );
			$map     = $this->fill( $lang, $source, $map );
			$versions->save( $type, $id, $lang, $this->compile( $type, $id, $lang, $source, $map, (array) $version ) );
		}
	}

	/**
	 * Removes markup the current user may not publish.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public function clean( $text ) {
		$text = trim( wp_check_invalid_utf8( $text ) );
		return self::is_trusted() ? $text : wp_kses_post( $text );
	}

	/**
	 * Whether the markup written now is kept as it is. As in WordPress, that depends on who writes it,
	 * and it is decided when the text is saved. WP-CLI without a user is the owner of the server.
	 *
	 * @return bool
	 */
	public static function is_trusted() {
		return ! API::is_forced() && ( current_user_can( 'unfiltered_html' ) || ( defined( 'WP_CLI' ) && WP_CLI && ! get_current_user_id() ) );
	}

	/**
	 * Removes from HTML, such as a title or a content, what the current user may not publish.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function clean_html( $html ) {
		return self::is_trusted() ? $html : wp_kses_post( $html );
	}

	/**
	 * Removes markup the current user may not publish from a custom field or another value that can be
	 * a list, an object, or JSON such as the data of a page builder.
	 *
	 * JSON of an untrusted writer is always written again from what was filtered, never kept as it was
	 * sent: escapes, repeated keys and the like cannot hide anything then. What cannot be read or
	 * written safely becomes empty.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function clean_value( $value ) {
		if ( self::is_trusted() ) {
			return $value;
		}
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $key => $item ) {
				$clean[ is_string( $key ) ? self::clean_text( $key ) : $key ] = self::clean_value( $item );
			}
			return $clean;
		}
		if ( $value instanceof \stdClass ) {
			$clean = new \stdClass();
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$key         = self::clean_text( (string) $key );
				$clean->$key = self::clean_value( $item );
			}
			return $clean;
		}
		if ( is_object( $value ) ) {
			$clean = clone $value;
			foreach ( get_object_vars( $clean ) as $key => $item ) {
				$clean->$key = self::clean_value( $item );
			}
			return $clean;
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}
		// Whoever reads JSON skips leading space and resolves escapes such as \u003c, so look inside.
		$start = substr( ltrim( $value ), 0, 1 );
		if ( '[' !== $start && '{' !== $start && '"' !== $start ) {
			return self::clean_plain( $value );
		}
		// Objects stay objects, or an empty one would come back as a list. Some keys only fit in a list.
		$data = json_decode( $value );
		if ( JSON_ERROR_INVALID_PROPERTY_NAME === json_last_error() ) {
			$data = json_decode( $value, true );
		}
		if ( JSON_ERROR_SYNTAX === json_last_error() ) {
			return self::clean_plain( $value ); // Text such as "[gallery]", not JSON.
		}
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return '';
		}
		$clean = wp_json_encode( self::clean_value( $data ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return false === $clean ? '' : $clean;
	}

	/**
	 * Filters a string that is not JSON. Removing a tag can leave JSON behind, as in "<x>{...}", so what
	 * changed is looked at again.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function clean_plain( $text ) {
		$clean = self::clean_text( $text );
		return $clean === $text ? $text : self::clean_value( $clean );
	}

	/**
	 * Filters a text that may hold markup. A text without any stays as it is.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function clean_text( $text ) {
		return false === strpos( $text, '<' ) ? $text : wp_kses_post( $text );
	}
}
