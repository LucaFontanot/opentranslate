<?php
/**
 * Public API for other plugins and themes.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * API. The only class other code should use: its methods keep working between versions.
 *
 * Available from the action "liberonda_translate_loaded". $type is "post", for every post type, "term",
 * for every taxonomy, or the key of a source: content of another plugin, see register_source().
 * The original is the post or term itself, in the default language: change it with the functions
 * of WordPress. Texts are given and returned without slashes.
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
	 * Content of other plugins.
	 */

	/**
	 * Makes objects of another plugin translatable, in the overview and sentence by sentence. Call it
	 * in the action "liberonda_translate_register_sources". The texts stay with that plugin: it is asked for
	 * them, and is given the translations. IDs are integers above 0, languages are codes of the site.
	 *
	 * @param string $key  1 to 20 characters among a-z, 0-9, _ and -. Not "post", "term", or the name of
	 *                     a post type or taxonomy.
	 * @param array  $args {
	 *     Description of the source.
	 *
	 *     @type string   $label    Name of the content, for example "Forms".
	 *     @type string   $singular Name of one object, for example "Form". Default: the label.
	 *     @type bool     $live     Whether visitors see what "save" stores at once. Automatic texts are then
	 *                              held back as suggestions, unless the settings say to publish them. Default true.
	 *     @type callable $items    ( array $query ): array{items: array[], total: int}. The query has search, page,
	 *                              per_page (up to 100) and ids (when not empty, only these). An item has id,
	 *                              title, edit_url, language (code of its original) and status: by language code
	 *                              "missing" (nothing is translated), "pending" (something is left, or its original
	 *                              changed), "draft" (complete, but visitors do not see it yet) or "done". Return
	 *                              only what the current user may see, and do not query for each item.
	 *     @type callable $texts    ( int $id ): array[]. Originals by path, in order: text, label, html (bool).
	 *     @type callable $language ( int $id ): string. Code of the language of the original.
	 *     @type callable $get      ( int $id, string $lang ): array[]. Translations by path: text, pending (bool,
	 *                              its original changed).
	 *     @type callable $save     ( int $id, string $lang, array $texts, array $sources ): true|\WP_Error. Both arrays
	 *                              are texts by path. $sources has the originals that were translated, exactly as
	 *                              "texts" gave them: refuse the text when the original is another one by now.
	 *                              An empty text removes a translation. What is not in the array stays.
	 *     @type callable $can      ( int $id ): bool. Whether the current user may translate the object. Asked
	 *                              every time, and only true counts.
	 * }
	 * @return bool False if it was refused. The reason is in the log of WordPress when WP_DEBUG is on.
	 */
	public static function register_source( $key, array $args ) {
		$problem = Plugin::get( 'sources' )->register( $key, $args );
		if ( '' !== $problem ) {
			_doing_it_wrong( __METHOD__, esc_html( $problem ), '2.2.0' );
		}
		return '' === $problem;
	}

	/**
	 * Translates any texts with the memory first, then with the service chosen in the settings.
	 * The result is not stored anywhere but in the memory, as not reviewed by a person.
	 *
	 * The current user must have the capability "liberonda_translate_translate", because a service can cost
	 * money. The result can hold markup when a text does: filter it like any text that people write.
	 *
	 * @param string   $lang  Language code to translate into. It can be the default language.
	 * @param string[] $texts Texts, any keys.
	 * @param string   $from  Language code of the texts. Empty: the default language.
	 * @return string[]|\WP_Error Same keys. A text that could not be translated is missing.
	 */
	public static function translate_texts( $lang, array $texts, $from = '' ) {
		$error = self::check_pair( $lang, $from );
		if ( $error ) {
			return $error;
		}
		if ( ! self::is_system() && ! current_user_can( 'liberonda_translate_translate' ) ) {
			return self::cannot_spend();
		}
		return Plugin::get( 'machine' )->translate( $lang, self::only_texts( $texts ), (string) $from, true );
	}

	/**
	 * Looks for texts in the memory. It never calls a service.
	 *
	 * @param string   $lang  Language code of the translations.
	 * @param string[] $texts Texts, any keys.
	 * @param string   $from  Language code of the texts. Empty: the default language.
	 * @return array[] Same keys, only for the texts that are known with the same tags and placeholders: text, and machine (true: not reviewed by a person).
	 */
	public static function find_translations( $lang, array $texts, $from = '' ) {
		$list = array();
		if ( self::check_pair( $lang, $from ) ) {
			return $list;
		}
		$texts = self::only_texts( $texts );
		$known = Plugin::get( 'memory' )->find( $lang, $texts, (string) $from );
		foreach ( $texts as $key => $text ) {
			$hit = $known[ Segmenter::hash( $text ) ] ?? null;
			if ( $hit && Machine::has_same_markup( $text, $hit['t'] ) ) {
				$list[ $key ] = array(
					'text'    => $hit['t'],
					'machine' => (bool) $hit['m'],
				);
			}
		}
		return $list;
	}

	/**
	 * Teaches the memory. What a person wrote also fills the same sentence on pages, so the current
	 * user must have the capability "liberonda_translate_translate", and markup is filtered.
	 *
	 * @param string  $lang    Language code of the translations.
	 * @param array[] $pairs   List of source and target.
	 * @param string  $from    Language code of the sources. Empty: the default language.
	 * @param bool    $machine Whether no person has reviewed them. They never replace reviewed ones.
	 * @return bool False if nothing was stored.
	 */
	public static function remember( $lang, array $pairs, $from = '', $machine = false ) {
		if ( self::check_pair( $lang, $from ) || ( ! self::is_system() && ! current_user_can( 'liberonda_translate_translate' ) ) ) {
			return false;
		}
		$list = array();
		foreach ( $pairs as $pair ) {
			$source = is_array( $pair ) ? self::only_texts( array( $pair['source'] ?? null ) ) : array();
			$target = is_array( $pair ) ? self::only_texts( array( $pair['target'] ?? null ) ) : array();
			if ( $source && $target ) {
				// Plain text is safe as it is, and "a < b" must not become "a &lt; b".
				$text   = Sources::strip( $target[0] ) === $target[0] ? trim( $target[0] ) : Plugin::get( 'linked' )->clean( $target[0] );
				$list[] = array( $source[0], $text, $machine );
			}
		}
		return $list && Plugin::get( 'memory' )->store( $lang, $list, (string) $from, true );
	}

	/*
	 * Reading.
	 */

	/**
	 * Whether the current user may translate an object.
	 *
	 * @param int    $id   Object ID.
	 * @param string $type "post", "term" or the key of a source.
	 * @return bool
	 */
	public static function can_translate( $id, $type = 'post' ) {
		return self::is_system() ? null !== self::get_original( $id, $type ) : Plugin::can_translate( $type, (int) $id );
	}

	/**
	 * Original texts of an object, whatever the current language is.
	 *
	 * @param int    $id   Object ID.
	 * @param string $type "post", "term" or the key of a source.
	 * @return array|null title, content, excerpt, slug, meta (translatable fields that have a text), source_hash.
	 *                    For a source: title, language, texts (by path) and source_hash.
	 */
	public static function get_original( $id, $type = 'post' ) {
		if ( ! self::is_native( $type ) ) {
			$sources = Plugin::get( 'sources' );
			$item    = $sources->item( $type, (int) $id );
			$texts   = $item ? $sources->texts( $type, (int) $id ) : null;
			return ! is_array( $texts ) ? null : array(
				'title'       => $item['title'],
				'language'    => $item['language'],
				'texts'       => array_map(
					static function ( $text ) {
						return $text['text'];
					},
					$texts
				),
				'source_hash' => Sources::hash( $texts ),
			);
		}
		$source = Linked::source( $type, (int) $id );
		return $source ? array_merge( self::stored( $id, $type, $source ), array( 'source_hash' => Linked::hash( $source ) ) ) : null;
	}

	/**
	 * One translation, published or not.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type "post", "term" or the key of a source.
	 * @return array|null Null if there is none. title, content, excerpt, slug and meta, where an
	 *                    empty text means that visitors see the original; status ("publish" or "draft");
	 *                    mode ("linked" to the sentences of the original, or "free"); pending (what is
	 *                    left to do); source_hash of the current original; url.
	 *                    For a source: id, type, lang, texts (by path, only those that are translated),
	 *                    pending and source_hash.
	 */
	public static function get_translation( $id, $lang, $type = 'post' ) {
		if ( ! self::is_native( $type ) ) {
			$view = self::is_target( $id, $lang, $type ) ? Plugin::get( 'sources' )->view( $type, (int) $id, $lang ) : null;
			return is_array( $view ) && $view['exists'] ? self::from_view( $view ) : null;
		}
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
	 * @param string $type "post", "term" or the key of a source.
	 * @return array[] Keyed by language, without the default one: state ("missing", "pending", "draft" or "done"), status, mode, pending.
	 *                 For a source: without the language of its original, and only the state.
	 */
	public static function get_status( $id, $type = 'post' ) {
		if ( ! self::is_native( $type ) ) {
			$item = Plugin::get( 'sources' )->item( $type, (int) $id );
			return $item ? self::item_status( $item ) : array();
		}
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
	 * @param string $type "post", "term" or the key of a source.
	 * @return array[]|\WP_Error List of key, source, target (empty: not translated), stale (its original changed),
	 *                           machine (not reviewed by a person). A "free" translation only has its fields here.
	 *                           For a source, the key is the path, and there are also label and html.
	 */
	public static function get_sentences( $id, $lang, $type = 'post' ) {
		$is_native = self::is_native( $type );
		if ( ! $is_native && ! Plugin::get( 'sources' )->is_source( $type ) ) {
			return self::missing();
		}
		if ( ! self::is_target( $id, $lang, $type ) ) {
			return self::unknown_language();
		}
		$view = Plugin::get( $is_native ? 'linked' : 'sources' )->view( $type, (int) $id, $lang );
		if ( is_wp_error( $view ) ) {
			return $view;
		}
		$keys = array_flip( array( 'key', 'source', 'target', 'stale', 'machine', 'label', 'html' ) );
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
	 * @param string $type "post", "term" or the key of a source.
	 * @return string Empty if there is none. Sources have none.
	 */
	public static function get_url( $id, $lang, $type = 'post' ) {
		if ( ! self::is_native( $type ) ) {
			return '';
		}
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
	 *                       For a source: sentences, machine and source_hash. Each sentence needs its
	 *                       source, or the source_hash must be there.
	 * @param string $type   "post", "term" or the key of a source.
	 * @return array|\WP_Error Same as get_translation(), and rejected: sentences that are not in the original. For a source also refused: path => reason.
	 */
	public static function save_translation( $id, $lang, array $fields, $type = 'post' ) {
		$id    = (int) $id;
		$error = self::check( $id, $lang, $type );
		if ( ! $error && ! self::is_native( $type ) ) {
			return self::save_source( $id, $lang, $type, $fields );
		}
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
	 * @param string $type "post", "term" or the key of a source.
	 * @return true|\WP_Error
	 */
	public static function delete_translation( $id, $lang, $type = 'post' ) {
		$error = self::check( (int) $id, $lang, $type );
		if ( $error ) {
			return $error;
		}
		if ( ! self::is_native( $type ) ) {
			return new \WP_Error( 'liberonda_translate_unsupported', __( 'This content belongs to another plugin. Delete its translation there, or save its sentences as empty texts.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		if ( ! Plugin::versions()->get( $type, (int) $id, $lang ) ) {
			return new \WP_Error( 'liberonda_translate_missing', __( 'There is no translation in this language.', 'liberonda-translate' ), array( 'status' => 404 ) );
		}
		Plugin::versions()->delete( $type, (int) $id, $lang );
		return true;
	}

	/**
	 * Translates what is missing with the service chosen in the settings. It never replaces a translation.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type "post", "term" or the key of a source.
	 * @return array|\WP_Error Same as get_translation(), and warning: a text when something was left out.
	 */
	public static function machine_translate( $id, $lang, $type = 'post' ) {
		$error = self::check( (int) $id, $lang, $type );
		if ( $error ) {
			return $error;
		}
		if ( ! self::is_system() && ! current_user_can( 'liberonda_translate_translate' ) ) {
			return self::cannot_spend();
		}
		$done = Plugin::get( 'rest' )->machine_object( $type, (int) $id, $lang, true );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		if ( ! self::is_native( $type ) ) {
			return self::from_view( $done ) + array( 'warning' => $done['warning'] );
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
	 * Whether a type belongs to WordPress and not to another plugin.
	 *
	 * @param string $type Object type.
	 * @return bool
	 */
	private static function is_native( $type ) {
		return 'post' === $type || 'term' === $type;
	}

	/**
	 * Whether an object can be translated into a language.
	 *
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param string $type Object type.
	 * @return bool
	 */
	private static function is_target( $id, $lang, $type ) {
		return isset( ( self::is_native( $type ) ? Plugin::languages()->secondary() : Plugin::get( 'sources' )->targets( $type, (int) $id ) )[ $lang ] );
	}

	/**
	 * State of an item of a source in every language.
	 *
	 * @internal
	 *
	 * @param array $item Item of Sources.
	 * @return array[] Keyed by language: state.
	 */
	public static function item_status( array $item ) {
		$list = array();
		foreach ( array_diff( $item['status'], array( 'original' ) ) as $code => $state ) {
			$list[ $code ] = array( 'state' => $state );
		}
		return $list;
	}

	/**
	 * Translation of an object of a source.
	 *
	 * @param array $view Result of Sources::view().
	 * @return array
	 */
	private static function from_view( array $view ) {
		$texts   = array();
		$pending = 0;
		foreach ( $view['rows'] as $row ) {
			if ( '' !== $row['target'] ) {
				$texts[ $row['key'] ] = $row['target'];
			}
			$pending += '' === $row['target'] || $row['stale'] ? 1 : 0;
		}
		return array(
			'id'          => $view['id'],
			'type'        => $view['type'],
			'lang'        => $view['lang'],
			'texts'       => $texts,
			'pending'     => $pending,
			'source_hash' => $view['hash'],
		);
	}

	/**
	 * Hands translations to the plugin that owns the object.
	 *
	 * @param int    $id     Object ID.
	 * @param string $lang   Language code.
	 * @param string $type   Key of the source.
	 * @param array  $fields Fields of save_translation().
	 * @return array|\WP_Error
	 */
	private static function save_source( $id, $lang, $type, array $fields ) {
		$unknown = array_diff( array_keys( $fields ), array( 'sentences', 'machine', 'source_hash' ) );
		if ( $unknown ) {
			/* translators: %s: names of fields. */
			return self::invalid( sprintf( __( 'This content is translated sentence by sentence, without: %s', 'liberonda-translate' ), implode( ', ', $unknown ) ) );
		}
		$hash = $fields['source_hash'] ?? '';
		$rows = $fields['sentences'] ?? null;
		foreach ( is_array( $rows ) && $rows && is_string( $hash ) ? $rows : array( null ) as $row ) {
			if ( ! self::is_sentence( $row ) || ( '' === $hash && '' === ( $row['source'] ?? '' ) ) ) {
				return self::invalid( __( 'Each sentence needs a target, and its source or the source_hash of the original.', 'liberonda-translate' ) );
			}
		}
		$sources = Plugin::get( 'sources' );
		if ( '' !== $hash ) {
			$texts = $sources->texts( $type, $id );
			if ( is_wp_error( $texts ) ) {
				return $texts;
			}
			if ( Sources::hash( $texts ) !== $hash ) {
				return self::conflict();
			}
		}
		foreach ( $rows as &$row ) {
			$row['machine'] = ! empty( $fields['machine'] );
		}
		unset( $row );
		$view = $sources->save( $type, $id, $lang, $rows, $hash );
		if ( is_wp_error( $view ) ) {
			return $view;
		}
		if ( $view['refused'] && ! $view['saved'] ) {
			$reasons = array();
			foreach ( $view['refused'] as $path => $reason ) {
				$reasons[] = "$path: $reason";
			}
			return new \WP_Error(
				'liberonda_translate_refused',
				__( 'Nothing was saved.', 'liberonda-translate' ) . ' ' . implode( ' ', $reasons ),
				array(
					'status' => 400,
					'paths'  => $view['refused'],
				)
			);
		}
		return self::from_view( $view ) + array(
			'rejected' => $view['rejected'],
			'refused'  => $view['refused'],
		);
	}

	/**
	 * Whether a value is a sentence of save_translation().
	 *
	 * @param mixed $row Value.
	 * @return bool
	 */
	private static function is_sentence( $row ) {
		return is_array( $row ) && is_string( $row['target'] ?? null ) && is_string( $row['key'] ?? '' ) && is_string( $row['source'] ?? '' ) && '' !== ( $row['key'] ?? '' ) . ( $row['source'] ?? '' );
	}

	/**
	 * Checks two languages.
	 *
	 * @param string $lang Language code to translate into.
	 * @param string $from Language code of the texts, or empty.
	 * @return \WP_Error|null
	 */
	private static function check_pair( $lang, $from ) {
		$languages = Plugin::languages();
		$from      = '' === (string) $from ? $languages->default_code() : $from;
		return $lang !== $from && $languages->get( $lang ) && $languages->get( $from ) ? null : self::unknown_language();
	}

	/**
	 * Only what is a text that can be used. Broken characters would make different texts look the same.
	 *
	 * @param array $texts Values.
	 * @return string[] Same keys.
	 */
	private static function only_texts( array $texts ) {
		return array_filter(
			$texts,
			static function ( $text ) {
				return is_string( $text ) && '' !== trim( $text ) && '' !== wp_check_invalid_utf8( $text );
			}
		);
	}

	/**
	 * Error for people who may not use a service.
	 *
	 * @return \WP_Error
	 */
	private static function cannot_spend() {
		return new \WP_Error( 'liberonda_translate_forbidden', __( 'You are not allowed to use automatic translation.', 'liberonda-translate' ), array( 'status' => 403 ) );
	}

	/**
	 * Error for an object that does not exist.
	 *
	 * @return \WP_Error
	 */
	private static function missing() {
		return new \WP_Error( 'liberonda_translate_missing', __( 'The original could not be found.', 'liberonda-translate' ), array( 'status' => 404 ) );
	}

	/**
	 * Error for an original that moved on.
	 *
	 * @return \WP_Error
	 */
	private static function conflict() {
		return new \WP_Error( 'liberonda_translate_conflict', __( 'The original has changed since it was read. Read it again. Nothing was saved.', 'liberonda-translate' ), array( 'status' => 409 ) );
	}

	/**
	 * Error for fields that cannot be used.
	 *
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private static function invalid( $message ) {
		return new \WP_Error( 'liberonda_translate_invalid', $message, array( 'status' => 400 ) );
	}

	/**
	 * Error for a language that cannot be used.
	 *
	 * @return \WP_Error
	 */
	private static function unknown_language() {
		return new \WP_Error( 'liberonda_translate_language', __( 'This is not one of the languages to translate into.', 'liberonda-translate' ), array( 'status' => 400 ) );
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
		if ( ! self::is_native( $type ) && ! Plugin::get( 'sources' )->is_source( $type ) ) {
			return self::missing();
		}
		if ( ! self::is_target( $id, $lang, $type ) ) {
			return self::unknown_language();
		}
		if ( self::is_native( $type ) && ! Linked::source( $type, $id ) ) {
			return self::missing();
		}
		if ( ! self::can_translate( $id, $type ) ) {
			return new \WP_Error( 'liberonda_translate_forbidden', __( 'You are not allowed to translate this content into this language.', 'liberonda-translate' ), array( 'status' => 403 ) );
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
		$texts   = array( 'title', 'content', 'excerpt', 'slug', 'status', 'source_hash' );
		$unknown = array_diff( array_keys( $fields ), $texts, array( 'meta', 'sentences', 'machine' ) );
		if ( $unknown ) {
			/* translators: %s: names of fields. */
			return self::invalid( sprintf( __( 'Unknown field: %s', 'liberonda-translate' ), implode( ', ', $unknown ) ) );
		}
		foreach ( array_intersect_key( $fields, array_flip( $texts ) ) as $key => $value ) {
			if ( ! is_string( $value ) ) {
				/* translators: %s: name of a field. */
				return self::invalid( sprintf( __( 'This field must be a text: %s', 'liberonda-translate' ), $key ) );
			}
		}
		if ( isset( $fields['status'] ) && ! in_array( $fields['status'], array( 'publish', 'draft' ), true ) ) {
			return self::invalid( __( 'The status must be "publish" or "draft".', 'liberonda-translate' ) );
		}
		$source = Linked::source( $type, $id );
		if ( ! empty( $fields['source_hash'] ) && Linked::hash( $source ) !== $fields['source_hash'] ) {
			return self::conflict();
		}
		if ( isset( $fields['content'] ) && isset( $fields['sentences'] ) ) {
			return self::invalid( __( 'Send the content or the sentences, not both.', 'liberonda-translate' ) );
		}
		if ( isset( $fields['content'] ) && Linked::has_builder( $type, $id ) ) {
			return self::invalid( __( 'This page is made with a page builder. Translate it sentence by sentence.', 'liberonda-translate' ) );
		}
		if ( isset( $fields['sentences'] ) ) {
			$version = Plugin::versions()->get( $type, $id, $lang );
			if ( $version && 'free' === $version->mode ) {
				return self::invalid( __( 'This translation has a content of its own and no longer follows the original. Send its content.', 'liberonda-translate' ) );
			}
			foreach ( is_array( $fields['sentences'] ) ? $fields['sentences'] : array( null ) as $row ) {
				if ( ! self::is_sentence( $row ) ) {
					return self::invalid( __( 'Each sentence needs a target, and a key or a source.', 'liberonda-translate' ) );
				}
			}
		}
		$meta = $fields['meta'] ?? array();
		foreach ( is_array( $meta ) ? $meta : array( '' => null ) as $key => $value ) {
			if ( ! is_string( $value ) || ! Plugin::versions()->is_translatable_meta( $key ) ) {
				/* translators: %s: name of a custom field. */
				return self::invalid( sprintf( __( 'This custom field cannot be translated: %s', 'liberonda-translate' ), $key ) );
			}
			if ( in_array( $key, array( '_elementor_data', 'footnotes' ), true ) || Linked::is_json( $key, $value ) || Linked::is_json( $key, $source['meta'][ $key ] ?? '' ) ) {
				/* translators: %s: name of a custom field. */
				return self::invalid( sprintf( __( 'This custom field is translated sentence by sentence: %s', 'liberonda-translate' ), $key ) );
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
