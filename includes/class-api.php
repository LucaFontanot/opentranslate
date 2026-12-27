<?php
/**
 * Public API for other plugins and themes.
 *
 * @package OpenTranslate
 */

namespace OpenTranslate;

defined( 'ABSPATH' ) || exit;

/**
 * API. The only class other code should use: its methods keep working between versions.
 *
 * Available from the action "opentranslate_loaded". $type is always "post", for every post type,
 * or "term", for every taxonomy. The original is the post or term itself, in the default language:
 * change it with the functions of WordPress. Texts are given and returned without slashes.
 *
 * Methods that change something check the current user, and return a WP_Error when that user
 * may not do it. See as_system() for code that runs without a user. Methods that only read
 * do not check anything, like get_post().
 */
final class API {

	/**
	 * Depth of as_system().
	 *
	 * @var int
	 */
	private static $system = 0;

	/**
	 * Languages to go back to.
	 *
	 * @var string[]
	 */
	private static $previous = array();

	/*
	 * Languages.
	 */

	/**
	 * Code of the current language, for example "it".
	 *
	 * @return string
	 */
	public static function get_current_language() {
		return Plugin::languages()->current();
	}

	/**
	 * Code of the default language, the one originals are written in.
	 *
	 * @return string
	 */
	public static function get_default_language() {
		return Plugin::languages()->default_code();
	}

	/**
	 * Languages of the site, default first.
	 *
	 * @return array[] Keyed by code: code, name, locale, tag, rtl, default, live (shown to visitors).
	 */
	public static function get_languages() {
		$languages = Plugin::languages();
		$live      = $languages->live();
		$list      = array();
		foreach ( $languages->all() as $code => $language ) {
			$list[ $code ] = array(
				'code'    => $code,
				'name'    => $language['name'],
				'locale'  => $language['locale'],
				'tag'     => $languages->tag( $code ),
				'rtl'     => (bool) $language['rtl'],
				'default' => $languages->default_code() === $code,
				'live'    => isset( $live[ $code ] ),
			);
		}
		return $list;
	}

	/**
	 * Changes the current language until restore_language() is called. Links, titles, menus and
	 * queries follow it. The locale of WordPress does not: see switch_to_locale().
	 *
	 * @param string $lang Language code.
	 * @return bool False if the site does not have this language. Nothing changes then.
	 */
	public static function switch_language( $lang ) {
		if ( ! Plugin::languages()->get( $lang ) ) {
			return false;
		}
		self::$previous[] = Plugin::languages()->current();
		Plugin::languages()->set( $lang );
		return true;
	}

	/**
	 * Goes back to the language before the last switch_language().
	 *
	 * @return bool False if there was nothing to undo.
	 */
	public static function restore_language() {
		if ( ! self::$previous ) {
			return false;
		}
		Plugin::languages()->set( array_pop( self::$previous ) );
		return true;
	}

	/**
	 * Runs a callback in a language, and goes back even if it throws.
	 *
	 * @param string   $lang     Language code.
	 * @param callable $callback Callback.
	 * @return mixed|\WP_Error Result of the callback.
	 */
	public static function in_language( $lang, callable $callback ) {
		return Plugin::languages()->get( $lang ) ? Plugin::languages()->in( $lang, $callback ) : self::unknown_language();
	}

	/*
	 * Reading.
	 */

	/**
	 * Whether the current user may translate an object.
	 *
	 * @param int    $id   Object ID.
	 * @param string $type "post" or "term".
	 * @return bool
	 */
	public static function can_translate( $id, $type = 'post' ) {
		return self::is_system() ? null !== self::get_original( $id, $type ) : Plugin::can_translate( $type, (int) $id );
	}

	/**
	 * Original texts of an object, whatever the current language is.
	 *
	 * @param int    $id   Object ID.
	 * @param string $type "post" or "term".
	 * @return array|null title, content, excerpt, slug, meta (translatable fields that have a text), source_hash.
	 */
	public static function get_original( $id, $type = 'post' ) {
		$source = Linked::source( $type, (int) $id );
		return $source ? array_merge( self::stored( $id, $type, $source ), array( 'source_hash' => Linked::hash( $source ) ) ) : null;
	}

	/**
	 * One translation, published or not.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type "post" or "term".
	 * @return array|null Null if there is none. title, content, excerpt, slug and meta, where an
	 *                    empty text means that visitors see the original; status ("publish" or "draft");
	 *                    mode ("linked" to the sentences of the original, or "free"); pending (what is
	 *                    left to do); source_hash of the current original; url.
	 */
	public static function get_translation( $id, $lang, $type = 'post' ) {
		$version = Plugin::versions()->get( $type, (int) $id, $lang );
		$source  = $version ? Linked::source( $type, (int) $id ) : null;
		if ( ! $source ) {
			return null;
		}
		return array(
			'id'          => (int) $id,
			'type'        => $type,
			'lang'        => $lang,
			'title'       => $version->title,
			'content'     => $version->content,
			'excerpt'     => $version->excerpt,
			'slug'        => urldecode( $version->slug ),
			'meta'        => Plugin::versions()->meta( $type, (int) $id, $lang ),
			'status'      => $version->status,
			'mode'        => $version->mode,
			'pending'     => (int) $version->pending,
			'source_hash' => Linked::hash( $source ),
			'url'         => self::get_url( $id, $lang, $type ),
		);
	}

	/**
	 * State of every translation of an object.
	 *
	 * @param int    $id   Object ID.
	 * @param string $type "post" or "term".
	 * @return array[] Keyed by language, without the default one: state ("missing", "pending", "draft" or "done"), status, mode, pending.
	 */
	public static function get_status( $id, $type = 'post' ) {
		$summary = Plugin::versions()->summary( $type, (int) $id );
		$list    = array();
		foreach ( Plugin::languages()->secondary() as $code => $language ) {
			$info = $summary[ $code ] ?? null;
			if ( ! $info ) {
				$state = 'missing';
			} elseif ( (int) $info->pending > 0 ) {
				$state = 'pending';
			} else {
				$state = 'publish' === $info->status ? 'done' : 'draft';
			}
			$list[ $code ] = array(
				'state'   => $state,
				'status'  => $info ? $info->status : '',
				'mode'    => $info ? $info->mode : '',
				'pending' => $info ? (int) $info->pending : 0,
			);
		}
		return $list;
	}

	/**
	 * An object sentence by sentence.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type "post" or "term".
	 * @return array[]|\WP_Error List of key, source, target (empty: not translated), stale (its original changed),
	 *                           machine (not reviewed by a person). A "free" translation only has its fields here.
	 */
	public static function get_sentences( $id, $lang, $type = 'post' ) {
		if ( ! isset( Plugin::languages()->secondary()[ $lang ] ) ) {
			return self::unknown_language();
		}
		$view = Plugin::get( 'linked' )->view( $type, (int) $id, $lang );
		if ( is_wp_error( $view ) ) {
			return $view;
		}
		$keys = array_flip( array( 'key', 'source', 'target', 'stale', 'machine' ) );
		return array_map(
			static function ( $row ) use ( $keys ) {
				return array_intersect_key( $row, $keys );
			},
			$view['rows']
		);
	}

	/**
	 * Address of an object in a language.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type "post" or "term".
	 * @return string Empty if there is none.
	 */
	public static function get_url( $id, $lang, $type = 'post' ) {
		$url = self::in_language(
			$lang,
			static function () use ( $id, $type ) {
				return 'term' === $type ? get_term_link( (int) $id ) : get_permalink( (int) $id );
			}
		);
		return is_string( $url ) ? $url : '';
	}

	/*
	 * Writing.
	 */

	/**
	 * Creates or changes a translation. The original is never touched, and what is left out stays as it is.
	 *
	 * With "content" the whole page is written. It keeps following the original when it has the same
	 * structure, and becomes "free" when it does not. With "sentences" it always keeps following it.
	 *
	 * @param int    $id     Object ID.
	 * @param string $lang   Language code, not the default one.
	 * @param array  $fields {
	 *     Any of these.
	 *
	 *     @type string $title       Title, or name of a term.
	 *     @type string $content     Content, or description of a term. Not for pages made with a builder.
	 *     @type string $excerpt     Excerpt.
	 *     @type string $slug        Last part of the address.
	 *     @type array  $meta        Translatable custom fields, by key. An empty text removes the translation.
	 *     @type array  $sentences   List of target and key, or source in place of key. Not together with content.
	 *     @type bool   $machine     Marks the sentences as not reviewed by a person.
	 *     @type string $status      "publish" or "draft". A new translation is a draft.
	 *     @type string $source_hash The one that was read. If the original changed since, nothing is saved.
	 * }
	 * @param string $type   "post" or "term".
	 * @return array|\WP_Error Same as get_translation(), and rejected: sentences that are not in the original.
	 */
	public static function save_translation( $id, $lang, array $fields, $type = 'post' ) {
		$id    = (int) $id;
		$error = self::check( $id, $lang, $type );
		if ( ! $error ) {
			$error = self::check_fields( $id, $lang, $type, $fields );
		}
		if ( $error ) {
			return $error;
		}
		$linked = Plugin::get( 'linked' );
		$source = Linked::source( $type, $id );
		$status = $fields['status'] ?? null;
		if ( ! self::is_system() && ! Plugin::can_publish( $type, $id ) ) {
			$status = 'draft';
		}
		if ( isset( $fields['slug'] ) ) {
			$fields['slug'] = sanitize_title( $fields['slug'] );
		}

		if ( isset( $fields['content'] ) ) {
			$texts = array_intersect_key( $fields, array_flip( array( 'title', 'content', 'excerpt', 'slug' ) ) );
			foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
				if ( isset( $texts[ $field ] ) ) {
					$texts[ $field ] = $linked->clean( str_replace( "\r\n", "\n", $texts[ $field ] ) );
				}
			}
			$saved = $linked->save_page( $type, $id, $lang, $texts, self::stored( $id, $type, $source ), $status );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			unset( $fields['title'], $fields['excerpt'], $fields['slug'] );
			$status = null;
		}

		$rows     = self::rows( $fields, $source );
		$rejected = array();
		if ( $rows || ! isset( $fields['content'] ) ) {
			$data = array( 'rows' => $rows );
			if ( isset( $fields['slug'] ) ) {
				$data['slug'] = $fields['slug'];
			}
			if ( null !== $status ) {
				$data['status'] = $status;
			}
			$saved = $linked->save( $type, $id, $lang, $data );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$lost = array_flip( $saved['rejected'] );
			foreach ( $rows as $row ) {
				if ( isset( $lost[ $row['key'] ] ) ) {
					$rejected[] = '' !== $row['source'] ? $row['source'] : $row['key'];
				}
			}
		}
		foreach ( (array) ( $fields['meta'] ?? array() ) as $key => $value ) {
			// Fields that are empty in the original can still have a text here.
			if ( ! isset( $source['meta'][ $key ] ) ) {
				Plugin::versions()->set_meta( $type, $id, $lang, $key, '' === $value ? null : $linked->clean( $value ) );
			}
		}
		return self::get_translation( $id, $lang, $type ) + array( 'rejected' => $rejected );
	}

	/**
	 * Deletes a translation with its history. Visitors see the original again.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type "post" or "term".
	 * @return true|\WP_Error
	 */
	public static function delete_translation( $id, $lang, $type = 'post' ) {
		$error = self::check( (int) $id, $lang, $type );
		if ( $error ) {
			return $error;
		}
		if ( ! Plugin::versions()->get( $type, (int) $id, $lang ) ) {
			return new \WP_Error( 'opentranslate_missing', __( 'There is no translation in this language.', 'opentranslate' ), array( 'status' => 404 ) );
		}
		Plugin::versions()->delete( $type, (int) $id, $lang );
		return true;
	}

	/**
	 * Translates what is missing with the service chosen in the settings. It never replaces a translation.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type "post" or "term".
	 * @return array|\WP_Error Same as get_translation(), and warning: a text when something was left out.
	 */
	public static function machine_translate( $id, $lang, $type = 'post' ) {
		$error = self::check( (int) $id, $lang, $type );
		if ( $error ) {
			return $error;
		}
		if ( ! self::is_system() && ! current_user_can( 'opentranslate_translate' ) ) {
			return new \WP_Error( 'opentranslate_forbidden', __( 'You are not allowed to use automatic translation.', 'opentranslate' ), array( 'status' => 403 ) );
		}
		$done = Plugin::get( 'rest' )->machine_object( $type, (int) $id, $lang, true );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$problem = Plugin::get( 'machine' )->error;
		return (array) self::get_translation( $id, $lang, $type ) + array( 'warning' => $done['warning'] ?? ( $problem ? $problem->get_error_message() : '' ) );
	}

	/**
	 * Runs a callback without checking the current user, for scheduled tasks and imports.
	 *
	 * Only use it when your own code has decided that the change is allowed. Markup is always
	 * filtered, as WordPress does for a user who may not post unfiltered HTML.
	 *
	 * @param callable $callback Callback.
	 * @return mixed Result of the callback.
	 */
	public static function as_system( callable $callback ) {
		++self::$system;
		try {
			return $callback();
		} finally {
			--self::$system;
		}
	}

	/*
	 * Helpers.
	 */

	/**
	 * Whether the current user is not checked. WP-CLI without a user is trusted, as in the rest of the plugin.
	 *
	 * @internal
	 *
	 * @return bool
	 */
	public static function is_system() {
		return self::$system > 0 || ( defined( 'WP_CLI' ) && WP_CLI && ! get_current_user_id() );
	}

	/**
	 * Whether as_system() is running. Its markup is always filtered.
	 *
	 * @internal
	 *
	 * @return bool
	 */
	public static function is_forced() {
		return self::$system > 0;
	}

	/**
	 * Error for a language that cannot be used.
	 *
	 * @return \WP_Error
	 */
	private static function unknown_language() {
		return new \WP_Error( 'opentranslate_language', __( 'This is not one of the languages to translate into.', 'opentranslate' ), array( 'status' => 400 ) );
	}

	/**
	 * Texts exactly as WordPress stores them. Builders can replace those that are translated.
	 *
	 * @param int    $id     Object ID.
	 * @param string $type   Object type.
	 * @param array  $source Result of Linked::source().
	 * @return array
	 */
	private static function stored( $id, $type, array $source ) {
		$post = 'post' === $type ? \WP_Post::get_instance( $id ) : null;
		if ( $post ) {
			$source['title']   = $post->post_title;
			$source['content'] = $post->post_content;
			$source['excerpt'] = $post->post_excerpt;
		}
		$source['slug'] = urldecode( $source['slug'] );
		return $source;
	}

	/**
	 * Whether the object can be changed in this language.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type Object type.
	 * @return \WP_Error|null
	 */
	private static function check( $id, $lang, $type ) {
		if ( ! isset( Plugin::languages()->secondary()[ $lang ] ) ) {
			return self::unknown_language();
		}
		if ( ! in_array( $type, array( 'post', 'term' ), true ) || ! Linked::source( $type, $id ) ) {
			return new \WP_Error( 'opentranslate_missing', __( 'The original could not be found.', 'opentranslate' ), array( 'status' => 404 ) );
		}
		if ( ! self::can_translate( $id, $type ) ) {
			return new \WP_Error( 'opentranslate_forbidden', __( 'You are not allowed to translate this content into this language.', 'opentranslate' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * Checks everything before anything is saved.
	 *
	 * @param int    $id     Object ID.
	 * @param string $lang   Language code.
	 * @param string $type   Object type.
	 * @param array  $fields Fields of save_translation().
	 * @return \WP_Error|null
	 */
	private static function check_fields( $id, $lang, $type, array $fields ) {
		$invalid = static function ( $message ) {
			return new \WP_Error( 'opentranslate_invalid', $message, array( 'status' => 400 ) );
		};
		$texts   = array( 'title', 'content', 'excerpt', 'slug', 'status', 'source_hash' );
		$unknown = array_diff( array_keys( $fields ), $texts, array( 'meta', 'sentences', 'machine' ) );
		if ( $unknown ) {
			/* translators: %s: names of fields. */
			return $invalid( sprintf( __( 'Unknown field: %s', 'opentranslate' ), implode( ', ', $unknown ) ) );
		}
		foreach ( array_intersect_key( $fields, array_flip( $texts ) ) as $key => $value ) {
			if ( ! is_string( $value ) ) {
				/* translators: %s: name of a field. */
				return $invalid( sprintf( __( 'This field must be a text: %s', 'opentranslate' ), $key ) );
			}
		}
		if ( isset( $fields['status'] ) && ! in_array( $fields['status'], array( 'publish', 'draft' ), true ) ) {
			return $invalid( __( 'The status must be "publish" or "draft".', 'opentranslate' ) );
		}
		$source = Linked::source( $type, $id );
		if ( ! empty( $fields['source_hash'] ) && Linked::hash( $source ) !== $fields['source_hash'] ) {
			return new \WP_Error( 'opentranslate_conflict', __( 'The original has changed since it was read. Read it again. Nothing was saved.', 'opentranslate' ), array( 'status' => 409 ) );
		}
		if ( isset( $fields['content'] ) && isset( $fields['sentences'] ) ) {
			return $invalid( __( 'Send the content or the sentences, not both.', 'opentranslate' ) );
		}
		if ( isset( $fields['content'] ) && Linked::has_builder( $type, $id ) ) {
			return $invalid( __( 'This page is made with a page builder. Translate it sentence by sentence.', 'opentranslate' ) );
		}
		if ( isset( $fields['sentences'] ) ) {
			$version = Plugin::versions()->get( $type, $id, $lang );
			if ( $version && 'free' === $version->mode ) {
				return $invalid( __( 'This translation has a content of its own and no longer follows the original. Send its content.', 'opentranslate' ) );
			}
			foreach ( is_array( $fields['sentences'] ) ? $fields['sentences'] : array( null ) as $row ) {
				if ( ! is_array( $row ) || ! is_string( $row['target'] ?? null ) || ! is_string( $row['key'] ?? '' ) || ! is_string( $row['source'] ?? '' ) || '' === ( $row['key'] ?? '' ) . ( $row['source'] ?? '' ) ) {
					return $invalid( __( 'Each sentence needs a target, and a key or a source.', 'opentranslate' ) );
				}
			}
		}
		$meta = $fields['meta'] ?? array();
		foreach ( is_array( $meta ) ? $meta : array( '' => null ) as $key => $value ) {
			if ( ! is_string( $value ) || ! Plugin::versions()->is_translatable_meta( $key ) ) {
				/* translators: %s: name of a custom field. */
				return $invalid( sprintf( __( 'This custom field cannot be translated: %s', 'opentranslate' ), $key ) );
			}
			if ( in_array( $key, array( '_elementor_data', 'footnotes' ), true ) || Linked::is_json( $key, $value ) || Linked::is_json( $key, $source['meta'][ $key ] ?? '' ) ) {
				/* translators: %s: name of a custom field. */
				return $invalid( sprintf( __( 'This custom field is translated sentence by sentence: %s', 'opentranslate' ), $key ) );
			}
		}
		return null;
	}

	/**
	 * Fields as rows for Linked::save().
	 *
	 * @param array $fields Checked fields.
	 * @param array $source Original.
	 * @return array[]
	 */
	private static function rows( array $fields, array $source ) {
		$rows = array();
		foreach ( array( 'title', 'excerpt' ) as $field ) {
			if ( isset( $fields[ $field ] ) ) {
				$rows[] = array(
					'key'    => $field,
					'target' => $fields[ $field ],
					'source' => '',
				);
			}
		}
		foreach ( array_intersect_key( (array) ( $fields['meta'] ?? array() ), $source['meta'] ) as $key => $value ) {
			$rows[] = array(
				'key'    => 'meta:' . $key,
				'target' => $value,
				'source' => '',
			);
		}
		foreach ( (array) ( $fields['sentences'] ?? array() ) as $row ) {
			$text   = (string) ( $row['source'] ?? '' );
			$key    = (string) ( $row['key'] ?? '' );
			$rows[] = array(
				'key'     => '' !== $key ? $key : Segmenter::hash( $text ),
				'target'  => $row['target'],
				'source'  => $text,
				'machine' => ! empty( $fields['machine'] ),
			);
		}
		return $rows;
	}
}
