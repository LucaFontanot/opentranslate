<?php
/**
 * Content of other plugins.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of sources: objects that are neither posts nor terms. Their texts stay with the plugin
 * that owns them, which is asked through callbacks. Nothing it answers is trusted, and a callback
 * that fails is an error of that source only.
 */
class Sources {

	/**
	 * Items of one page of the overview.
	 */
	const PER_PAGE = 30;

	/**
	 * Items that are looked at to count what is translated and to find what is left to do.
	 */
	const LIMIT = 500;

	const CALLBACKS = array( 'items', 'texts', 'language', 'get', 'save', 'can' );

	/**
	 * Sources by key.
	 *
	 * @var array[]
	 */
	private $list = array();

	/**
	 * Whether plugins were asked for their sources: '', 'asking' or 'done'.
	 *
	 * @var string
	 */
	private $state = '';

	/*
	 * Registry.
	 */

	/**
	 * Registered sources. Plugins are asked the first time somebody needs to know, once
	 * WordPress has started: a visit never asks.
	 *
	 * @return array[] Keyed by key: label, singular, live and the callbacks.
	 */
	public function all() {
		if ( '' === $this->state && did_action( 'init' ) && ! doing_action( 'init' ) ) {
			$this->state = 'asking';
			try {
				/**
				 * Fires once, when the sources are needed. Call API::register_source() here.
				 */
				do_action( 'liberonda_translate_register_sources' );
			} catch ( \Throwable $e ) {
				$this->report( 'liberonda_translate_register_sources', '', $e->getMessage() );
			}
			$this->state = 'done';
		}
		return $this->list;
	}

	/**
	 * Adds a source.
	 *
	 * @param string $key  Key.
	 * @param array  $args See API::register_source().
	 * @return string Empty, or what is wrong.
	 */
	public function register( $key, array $args ) {
		if ( 'asking' !== $this->state ) {
			return 'Sources are registered in the action liberonda_translate_register_sources.';
		}
		if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_-]{1,20}$/D', $key ) || in_array( $key, array( 'post', 'term' ), true ) ) {
			return 'The key of a source has 1 to 20 characters among a-z, 0-9, _ and -, and is not "post" or "term".';
		}
		if ( isset( $this->list[ $key ] ) || post_type_exists( $key ) || taxonomy_exists( $key ) ) {
			return "The key \"$key\" is already used by a source, a post type or a taxonomy.";
		}
		foreach ( self::CALLBACKS as $name ) {
			if ( ! is_callable( $args[ $name ] ?? null ) ) {
				return "The source \"$key\" needs the callback \"$name\".";
			}
		}
		$label = self::line( $args['label'] ?? '' );
		if ( '' === $label ) {
			return "The source \"$key\" needs a label.";
		}
		$singular = self::line( $args['singular'] ?? '' );

		$this->list[ $key ] = array(
			'label'    => $label,
			'singular' => '' === $singular ? $label : $singular,
			'live'     => ! isset( $args['live'] ) || (bool) $args['live'],
		) + array_intersect_key( $args, array_flip( self::CALLBACKS ) );
		return '';
	}

	/**
	 * One source.
	 *
	 * @param mixed $key Key.
	 * @return array|null
	 */
	public function get( $key ) {
		return is_string( $key ) ? ( $this->all()[ $key ] ?? null ) : null;
	}

	/**
	 * Whether a type is a source. Posts and terms never ask the other plugins.
	 *
	 * @param mixed $type "post", "term" or a key.
	 * @return bool
	 */
	public function is_source( $type ) {
		return 'post' !== $type && 'term' !== $type && null !== $this->get( $type );
	}

	/*
	 * Answers of the callbacks.
	 */

	/**
	 * Runs a callback of a source.
	 *
	 * @param string $key  Source.
	 * @param string $name Callback.
	 * @param mixed  ...$args Arguments.
	 * @return mixed|\WP_Error
	 */
	private function call( $key, $name, ...$args ) {
		$source = $this->get( $key );
		if ( ! $source ) {
			return self::missing();
		}
		try {
			return call_user_func_array( $source[ $name ], $args );
		} catch ( \Throwable $e ) {
			return $this->failed( $key, $name, $e->getMessage() );
		}
	}

	/**
	 * Error for a source that gave an answer that cannot be used.
	 *
	 * @param string $key    Source.
	 * @param string $name   Callback.
	 * @param string $reason What happened, for the log.
	 * @return \WP_Error
	 */
	private function failed( $key, $name, $reason ) {
		$this->report( $key, $name, $reason );
		$label = $this->list[ $key ]['label'] ?? $key;
		/* translators: %s: kind of content of another plugin, for example "Forms". */
		return new \WP_Error( 'liberonda_translate_source', sprintf( __( 'The plugin that manages this content did not answer correctly: %s', 'liberonda-translate' ), $label ), array( 'status' => 500 ) );
	}

	/**
	 * Tells developers about a mistake of another plugin.
	 *
	 * @param string $key    Source.
	 * @param string $name   Callback.
	 * @param string $reason What happened.
	 */
	private function report( $key, $name, $reason ) {
		wp_trigger_error( '', trim( "Translation source $key $name" ) . ": $reason", E_USER_WARNING );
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
	 * Whether the current user may translate an object. Only a plain "true" counts.
	 *
	 * @param string $key Source.
	 * @param int    $id  Object ID.
	 * @return bool
	 */
	public function can( $key, $id ) {
		return $id > 0 && is_user_logged_in() && $this->get( $key ) && true === $this->call( $key, 'can', (int) $id );
	}

	/**
	 * Language an object is written in.
	 *
	 * @param string $key Source.
	 * @param int    $id  Object ID.
	 * @return string Empty when it is not one of the languages of the site.
	 */
	public function language( $key, $id ) {
		return self::known_language( $this->call( $key, 'language', (int) $id ) );
	}

	/**
	 * A language code of the site, or nothing.
	 *
	 * @param mixed $code Code.
	 * @return string
	 */
	private static function known_language( $code ) {
		return is_string( $code ) && Plugin::languages()->get( $code ) ? $code : '';
	}

	/**
	 * Languages an object can be translated into: all but its own.
	 *
	 * @param string $key Source.
	 * @param int    $id  Object ID.
	 * @return array[] Keyed by code.
	 */
	public function targets( $key, $id ) {
		return array_diff_key( Plugin::languages()->all(), array( $this->language( $key, $id ) => 1 ) );
	}

	/**
	 * Items of a source.
	 *
	 * @param string $key   Source.
	 * @param array  $query search, page, per_page, ids.
	 * @return array|\WP_Error total, and items: list of id, title, edit_url, language, status (by language).
	 */
	private function items( $key, array $query ) {
		$query += array(
			'search'   => '',
			'page'     => 1,
			'per_page' => self::PER_PAGE,
			'ids'      => array(),
		);
		$answer = $this->call( $key, 'items', $query );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( ! is_array( $answer ) || ! is_array( $answer['items'] ?? null ) ) {
			return $this->failed( $key, 'items', 'no list of items' );
		}
		$items = array();
		foreach ( $answer['items'] as $row ) {
			$id = is_array( $row ) && is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0;
			if ( $id < 1 || isset( $items[ $id ] ) ) {
				continue;
			}
			$own    = isset( $row['language'] ) ? self::known_language( $row['language'] ) : $this->language( $key, $id );
			$status = array();
			foreach ( array_keys( Plugin::languages()->all() ) as $code ) {
				$state           = is_array( $row['status'] ?? null ) ? ( $row['status'][ $code ] ?? '' ) : '';
				$status[ $code ] = in_array( $state, array( 'draft', 'pending', 'done' ), true ) ? $state : 'missing';
			}
			if ( '' !== $own ) {
				$status[ $own ] = 'original';
			}
			$items[ $id ] = array(
				'id'       => $id,
				'title'    => self::line( $row['title'] ?? '' ),
				'edit_url' => is_string( $row['edit_url'] ?? null ) ? esc_url_raw( $row['edit_url'] ) : '',
				'language' => $own,
				'status'   => $status,
			);
		}
		$items = array_slice( array_values( $items ), 0, $query['per_page'] );
		return array(
			'items' => $items,
			'total' => max( count( $items ), is_numeric( $answer['total'] ?? null ) ? (int) $answer['total'] : 0 ),
		);
	}

	/**
	 * One item.
	 *
	 * @param string $key Source.
	 * @param int    $id  Object ID.
	 * @return array|null
	 */
	public function item( $key, $id ) {
		$found = $this->items(
			$key,
			array(
				'per_page' => 1,
				'ids'      => array( (int) $id ),
			)
		);
		return ! is_wp_error( $found ) && isset( $found['items'][0] ) && (int) $id === $found['items'][0]['id'] ? $found['items'][0] : null;
	}

	/**
	 * Original texts of an object.
	 *
	 * @param string $key Source.
	 * @param int    $id  Object ID.
	 * @return array[]|\WP_Error Keyed by path: text (clean), raw (as the plugin gave it), label, html.
	 */
	public function texts( $key, $id ) {
		$answer = $this->call( $key, 'texts', (int) $id );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( ! is_array( $answer ) ) {
			return $this->failed( $key, 'texts', 'no list of texts' );
		}
		$texts = array();
		foreach ( $answer as $path => $row ) {
			if ( '' === $path || ! is_array( $row ) || ! is_string( $row['text'] ?? null ) ) {
				continue;
			}
			$text = self::clean( $row['text'], ! empty( $row['html'] ) );
			if ( '' !== trim( $text ) ) {
				$texts[ $path ] = array(
					'text'  => $text,
					'raw'   => $row['text'],
					'label' => self::line( $row['label'] ?? '' ),
					'html'  => ! empty( $row['html'] ),
				);
			}
		}
		return $texts;
	}

	/**
	 * Hash of the original texts.
	 *
	 * @param array[] $texts Result of texts().
	 * @return string
	 */
	public static function hash( array $texts ) {
		return md5( (string) wp_json_encode( array( array_keys( $texts ), array_column( $texts, 'text' ) ) ) );
	}

	/**
	 * Removes what a translation or an original may not contain, whoever wrote it.
	 *
	 * @param mixed $text Text.
	 * @param bool  $html Whether it is HTML and not plain text.
	 * @return string
	 */
	private static function clean( $text, $html ) {
		$text = is_string( $text ) ? wp_check_invalid_utf8( $text ) : '';
		return $html ? wp_kses_post( $text ) : self::strip( $text );
	}

	/**
	 * Removes tags from plain text. A "<" before a number or a space stays: wp_strip_all_tags()
	 * would cut "Age <18" there.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function strip( $text ) {
		$text = (string) preg_replace( '~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $text );
		$text = (string) preg_replace( '~<[a-z/!?][^<>]*>~i', '', $text );
		// What is left is not a tag, or was hidden inside another one.
		return (string) preg_replace( '~<+(?=[a-z/!?])~i', '', $text );
	}

	/**
	 * A title or a label: one line of plain text.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	private static function line( $text ) {
		return is_scalar( $text ) ? trim( (string) preg_replace( '/\s+/', ' ', self::clean( (string) $text, false ) ) ) : '';
	}

	/*
	 * Overview.
	 */

	/**
	 * Items for the overview, only those the current user may translate.
	 *
	 * @param string $key    Source.
	 * @param string $todo   Only what is left to do in this language.
	 * @param string $search Search.
	 * @param int    $page   Page.
	 * @return array|\WP_Error items, total and partial (whether some items were not looked at).
	 */
	public function find( $key, $todo, $search, $page ) {
		if ( '' === $todo ) {
			$found = $this->items(
				$key,
				array(
					'search' => $search,
					'page'   => $page,
				)
			);
		} else {
			// The plugin does not know about states, so its items are looked at here.
			$found = $this->walk( $key, $search );
			if ( ! is_wp_error( $found ) ) {
				$left           = array_filter(
					$found['items'],
					static function ( $item ) use ( $todo ) {
						return ! in_array( $item['status'][ $todo ] ?? 'original', array( 'done', 'original' ), true );
					}
				);
				$found['total'] = count( $left );
				$found['items'] = array_slice( $left, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
			}
		}
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$found['items'] = array_values(
			array_filter(
				$found['items'],
				function ( $item ) use ( $key ) {
					return $this->can( $key, $item['id'] );
				}
			)
		);
		return $found + array( 'partial' => false );
	}

	/**
	 * How much is translated.
	 *
	 * @param string $key Source.
	 * @return array[] Keyed by language: done and total. Empty when it is not known.
	 */
	public function progress( $key ) {
		$found = $this->walk( $key, '' );
		$list  = array();
		if ( is_wp_error( $found ) || $found['partial'] ) {
			return $list;
		}
		foreach ( array_keys( Plugin::languages()->all() ) as $code ) {
			$states        = array_diff( array_column( array_column( $found['items'], 'status' ), $code ), array( 'original' ) );
			$list[ $code ] = array(
				'done'  => count( array_keys( $states, 'done', true ) ),
				'total' => count( $states ),
			);
		}
		return $list;
	}

	/**
	 * Every item up to the limit, 100 at a time.
	 *
	 * @param string $key    Source.
	 * @param string $search Search.
	 * @return array|\WP_Error items, total, partial.
	 */
	private function walk( $key, $search ) {
		$items = array();
		$page  = 0;
		do {
			$found = $this->items(
				$key,
				array(
					'search'   => $search,
					'page'     => ++$page,
					'per_page' => 100,
				)
			);
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			$before = count( $items );
			$items += array_column( $found['items'], null, 'id' );
			$now    = count( $items );
		} while ( $now > $before && $now < min( $found['total'], self::LIMIT ) );

		return array(
			'items'   => array_values( $items ),
			'total'   => $found['total'],
			'partial' => $found['total'] > self::LIMIT,
		);
	}

	/*
	 * One object.
	 */

	/**
	 * Data for the Segments view, with the same names as Linked::view().
	 *
	 * @param string $key  Source.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return array|\WP_Error
	 */
	public function view( $key, $id, $lang ) {
		$texts = $this->texts( $key, $id );
		$known = is_wp_error( $texts ) ? $texts : $this->call( $key, 'get', (int) $id, $lang );
		if ( is_wp_error( $known ) ) {
			return $known;
		}
		if ( ! is_array( $known ) ) {
			return $this->failed( $key, 'get', 'no list of texts' );
		}
		$from   = $this->language( $key, $id );
		$memory = $texts && '' !== $from ? Plugin::get( 'memory' )->find( $lang, array_column( $texts, 'text' ), $from ) : array();
		$rows   = array();
		foreach ( $texts as $path => $text ) {
			$row    = is_array( $known[ $path ] ?? null ) ? $known[ $path ] : array();
			$target = trim( self::clean( $row['text'] ?? '', $text['html'] ) );
			$hit    = $memory[ Segmenter::hash( $text['text'] ) ] ?? array(
				't' => '',
				'm' => 0,
			);
			$offer  = trim( self::clean( $hit['t'], $text['html'] ) );
			$fits   = '' === $target && '' !== $offer && Machine::has_same_markup( $text['text'], $offer );
			$rows[] = array(
				'field'        => 'text',
				'key'          => (string) $path,
				'label'        => $text['label'],
				'html'         => $text['html'],
				'source'       => $text['text'],
				'target'       => $target,
				// The plugin does not know who wrote a text. The memory does.
				'machine'      => '' !== $target && $hit['m'] && $offer === $target,
				'stale'        => '' !== $target && ! empty( $row['pending'] ),
				'suggestion'   => $fits ? $offer : '',
				'from_machine' => $fits && $hit['m'],
			);
		}
		return array(
			'type'     => $key,
			'id'       => (int) $id,
			'lang'     => $lang,
			'exists'   => (bool) array_filter( array_column( $rows, 'target' ), 'strlen' ),
			'mode'     => 'linked',
			'status'   => '',
			'hash'     => self::hash( $texts ),
			'outdated' => false,
			'slug'     => array(
				'source' => '',
				'target' => '',
			),
			'rows'     => $rows,
		);
	}

	/**
	 * Hands translations to the plugin that owns the object. A text whose original is not the one
	 * that was translated is never handed over.
	 *
	 * @param string  $key  Source.
	 * @param int     $id   Object ID.
	 * @param string  $lang Language code.
	 * @param array[] $rows List of target, key, source (the original that was translated), machine.
	 *                      Without a key, every text equal to the source is meant.
	 * @param string  $hash Hash of the original that was read. When it is still right, rows need no source.
	 * @return array|\WP_Error Fresh view data, and: rejected (keys, or sources, whose original is another one by now),
	 *                         refused (reason by key), saved (number of texts the plugin has taken).
	 */
	public function save( $key, $id, $lang, array $rows, $hash = '' ) {
		$texts = $this->texts( $key, $id );
		if ( is_wp_error( $texts ) ) {
			return $texts;
		}
		$is_same  = '' !== $hash && self::hash( $texts ) === $hash;
		$from     = $this->language( $key, $id );
		$targets  = array();
		$sources  = array();
		$pairs    = array();
		$lost     = array();
		$rejected = array();
		$emptied  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_scalar( $row['key'] ?? '' ) || ! is_string( $row['source'] ?? '' ) || ! is_string( $row['target'] ?? null ) ) {
				continue;
			}
			$path  = (string) ( $row['key'] ?? '' );
			$sent  = (string) ( $row['source'] ?? '' );
			$paths = '' !== $path ? array( $path ) : array_keys( $texts );
			$found = false;
			foreach ( $paths as $one ) {
				if ( ! isset( $texts[ $one ] ) || ( '' === $sent ? ! $is_same || '' === $path : Segmenter::hash( $sent ) !== Segmenter::hash( $texts[ $one ]['text'] ) ) ) {
					continue;
				}
				$found           = true;
				$targets[ $one ] = trim( self::clean( $row['target'], $texts[ $one ]['html'] ) );
				$sources[ $one ] = $texts[ $one ]['raw'];
				$pairs[ $one ]   = array( $texts[ $one ]['text'], $targets[ $one ], ! empty( $row['machine'] ) );
				$emptied[ $one ] = '' === $targets[ $one ] && '' !== trim( $row['target'] );
			}
			if ( ! $found ) {
				$rejected[] = '' !== $path ? $path : $sent;
				// The memory keeps the work, the screen reports it.
				$lost[] = array( self::clean( $sent, self::strip( $sent ) !== $sent ), trim( self::clean( $row['target'], self::strip( $row['target'] ) !== $row['target'] ) ), ! empty( $row['machine'] ) );
			}
		}
		$refused = array();
		foreach ( $targets as $path => $target ) {
			if ( $emptied[ $path ] ) {
				// Not a wish to remove the translation.
				$refused[ $path ] = __( 'Nothing is left of it without the tags that this text cannot have.', 'liberonda-translate' );
			} elseif ( $texts[ $path ]['html'] && self::loads_more( $texts[ $path ]['text'], $target ) ) {
				$refused[ $path ] = __( 'It adds an image or other content that is loaded from an address, which the original does not have.', 'liberonda-translate' );
			}
		}
		$targets = array_diff_key( $targets, $refused );
		$taken   = $this->hand_over( $key, $id, $lang, $targets, $sources );
		if ( is_wp_error( $taken ) ) {
			return $taken;
		}
		$refused += $taken;
		$pairs    = array_diff_key( $pairs, $refused );
		if ( '' !== $from ) {
			Plugin::get( 'memory' )->store( $lang, array_merge( array_values( $pairs ), $lost ), $from );
		}
		$view = $this->view( $key, $id, $lang );
		if ( is_wp_error( $view ) ) {
			return $view;
		}
		// The original may have changed in this very moment. The work must not stay beside another text.
		$now = array_column( $view['rows'], 'source', 'key' );
		foreach ( array_keys( $refused ) as $path ) {
			if ( ( $now[ $path ] ?? null ) !== $texts[ $path ]['text'] ) {
				$rejected[] = (string) $path;
				unset( $refused[ $path ] );
			}
		}
		return $view + array(
			'rejected' => $rejected,
			'refused'  => $refused,
			'saved'    => count( $pairs ),
		);
	}

	/**
	 * Calls "save" of the plugin. An error with "paths" in its data refuses those texts, and nothing
	 * has been saved: the others are handed over again without them.
	 *
	 * @param string   $key     Source.
	 * @param int      $id      Object ID.
	 * @param string   $lang    Language code.
	 * @param string[] $targets Translations by path.
	 * @param string[] $sources Originals by path.
	 * @return array|\WP_Error Reasons of the refused texts, by path. The others are saved.
	 */
	private function hand_over( $key, $id, $lang, array $targets, array $sources ) {
		$refused = array();
		for ( $try = 1; $targets; $try++ ) {
			$saved = $this->call( $key, 'save', (int) $id, $lang, $targets, array_intersect_key( $sources, $targets ) );
			if ( true === $saved ) {
				break;
			}
			if ( ! is_wp_error( $saved ) ) {
				return $this->failed( $key, 'save', 'neither true nor an error' );
			}
			$data    = $saved->get_error_data();
			$data    = is_array( $data ) ? $data : array();
			$reasons = array();
			foreach ( is_array( $data['paths'] ?? null ) ? $data['paths'] : array() as $path => $reason ) {
				if ( ! isset( $targets[ $path ] ) && is_int( $path ) && is_scalar( $reason ) ) {
					$path   = (string) $reason; // A list of paths, without reasons.
					$reason = '';
				}
				if ( isset( $targets[ $path ] ) ) {
					$reason           = self::line( $reason );
					$reasons[ $path ] = '' !== $reason ? $reason : self::line( $saved->get_error_message() );
				}
			}
			if ( ! $reasons ) {
				if ( empty( $data['status'] ) ) {
					$saved->add_data( array( 'status' => 400 ) + $data );
				}
				return $saved;
			}
			if ( 5 === $try ) {
				// It refuses them one by one. Enough.
				$reasons += array_fill_keys( array_keys( $targets ), self::line( $saved->get_error_message() ) );
			}
			$refused += $reasons;
			$targets  = array_diff_key( $targets, $reasons );
		}
		return $refused;
	}

	/**
	 * Whether a translation makes the browser load something that the original does not load. Links
	 * are not meant: nothing happens until somebody follows them.
	 *
	 * @param string $source Original HTML.
	 * @param string $target Translated HTML.
	 * @return bool
	 */
	private static function loads_more( $source, $target ) {
		$loads = static function ( $html ) {
			$list = array();
			$tags = new \WP_HTML_Tag_Processor( $html );
			while ( $tags->next_tag() ) {
				$is_link = in_array( $tags->get_tag(), array( 'A', 'AREA' ), true );
				foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
					// Read as browsers read an address: tabs and new lines are not there, nor what comes before it.
					$value = ltrim( str_replace( array( "\t", "\r", "\n" ), '', (string) $tags->get_attribute( $name ) ), "\x00..\x20" );
					if ( in_array( $name, array( 'alt', 'title', 'aria-label', 'cite' ), true ) || ( $is_link && 'href' === $name ) ) {
						continue;
					}
					// Scripts for lazy loading read addresses from attributes with any name. Browsers accept
					// "https:example.com", and read "\\" as "/". A colon alone is no address: "Note:read this".
					if ( in_array( $name, array( 'src', 'srcset', 'poster', 'data', 'background', 'href', 'xlink:href' ), true ) || preg_match( '~//|\\\\|(?:url|image|image-set)\s*\(~i', $value ) || ( ! in_array( $name, array( 'class', 'id', 'style' ), true ) && preg_match( '~(?<![a-z0-9])(?:(?:https?|ftp|blob|file):\S|(?:java|vb)script:|data:\s*(?:[a-z]+/|[;,]))~i', $value ) ) ) {
						$list[] = $name . '=' . $value;
					}
				}
			}
			if ( $tags->paused_at_incomplete_token() ) {
				$list[] = 'open';
			}
			return $list;
		};
		return (bool) array_diff( $loads( $target ), $loads( $source ) );
	}

	/**
	 * Translates what is missing with the configured service. Existing translations are never replaced.
	 *
	 * @param string $key  Source.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param bool   $save Whether to hand the result to the plugin.
	 * @return array|\WP_Error
	 */
	public function machine( $key, $id, $lang, $save ) {
		$view = $this->view( $key, $id, $lang );
		if ( is_wp_error( $view ) ) {
			return $view;
		}
		$from = $this->language( $key, $id );
		if ( '' === $from ) {
			return new \WP_Error( 'liberonda_translate_language', __( 'This content is written in a language that the site does not have.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		$left  = array();
		$texts = array();
		foreach ( $view['rows'] as $row ) {
			if ( '' === $row['target'] ) {
				$left[ $row['key'] ]  = $row;
				$texts[ $row['key'] ] = $row['source'];
			}
		}
		// Visitors would see it before anyone has read it. The memory offers it in the Segments view.
		$is_held = $save && $this->get( $key )['live'] && 'publish' !== Plugin::setting( 'machine_status' );
		$by_hand = false;
		if ( $is_held && $texts ) {
			// The memory never replaces the words of a person. If those do not fit, there is nothing to buy.
			$known = Plugin::get( 'memory' )->find( $lang, $texts, $from );
			foreach ( $texts as $path => $text ) {
				$hit = $known[ Segmenter::hash( $text ) ] ?? null;
				if ( $hit && ! $hit['m'] && ! Machine::has_same_markup( $text, $hit['t'] ) ) {
					$by_hand = true;
					unset( $texts[ $path ] );
				}
			}
		}
		$machine        = Plugin::get( 'machine' );
		$machine->error = null;
		$done           = $texts ? $machine->translate( $lang, $texts, $from, true ) : array();
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$rows = array();
		foreach ( $done as $path => $text ) {
			$done[ $path ] = self::clean( $text, $left[ $path ]['html'] );
			$rows[]        = array(
				'key'     => (string) $path,
				'source'  => $left[ $path ]['source'],
				'target'  => $done[ $path ],
				'machine' => true,
			);
		}
		$warning = $machine->error ? $machine->error->get_error_message() : '';
		if ( ! $save ) {
			return array(
				'translations' => (object) $done,
				'warning'      => $warning,
			);
		}
		if ( $is_held ) {
			$view = $this->view( $key, $id, $lang );
			if ( is_wp_error( $view ) ) {
				return $view;
			}
			$held = count( array_filter( array_column( $view['rows'], 'suggestion' ), 'strlen' ) );
			if ( $by_hand ) {
				$warning = trim( __( 'Some sentences have to be translated by hand: their known translation lacks tags or placeholders of the original.', 'liberonda-translate' ) . ' ' . $warning );
			}
			return $view + array(
				'held'    => $held,
				'warning' => $held ? __( 'Nothing was changed, because visitors would see it at once. The automatic texts wait there as suggestions, sentence by sentence.', 'liberonda-translate' ) . ( $warning ? ' ' . $warning : '' ) : $warning,
			);
		}
		$saved = $this->save( $key, $id, $lang, $rows );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( $saved['refused'] ) {
			$count   = count( $saved['refused'] );
			$warning = trim(
				/* translators: %d: number of sentences. */
				sprintf( _n( '%d sentence was not saved:', '%d sentences were not saved:', $count, 'liberonda-translate' ), $count ) . ' ' . implode( ' ', array_unique( $saved['refused'] ) ) . ' ' . $warning
			);
		}
		return $saved + array( 'warning' => $warning );
	}
}
