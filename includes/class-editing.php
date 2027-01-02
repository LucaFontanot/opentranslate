<?php
/**
 * Editing a post in a language with the normal WordPress editor.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * While a post is edited in a language, reads return the stored version and writes are
 * diverted to it. The original post is never touched.
 */
class Editing {

	/**
	 * Depth of raw().
	 *
	 * @var int
	 */
	private $raw = 0;

	/**
	 * Editing context: id and lang. False when there is none, null when not yet known.
	 *
	 * @var array|false|null
	 */
	private $context = null;

	/**
	 * Fields sent by the REST request being handled.
	 *
	 * @var array|null
	 */
	private $sent = null;

	/**
	 * Whether the user was found to be allowed. Nothing is read or diverted before that.
	 *
	 * @var bool
	 */
	private $allowed = false;

	/**
	 * Whether the address of the REST request was already looked at.
	 *
	 * @var bool
	 */
	private $is_checked = false;

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_filter( 'liberonda_translate_served_version', array( $this, 'serve_preview' ), 10, 4 );
		add_action( 'init', array( $this, 'start' ), 99 );
	}

	/**
	 * Adds the diverting hooks only when a post is being edited in a language.
	 *
	 * REST users can still be unknown at this point, so permission is checked later, in
	 * check_request(). A request that names a language is refused when anything is wrong with
	 * it: it must never fall through and overwrite the original.
	 */
	public function start() {
		$header = ! empty( $_SERVER['HTTP_X_LIBERONDA_TRANSLATE'] );
		if ( $header ) {
			add_filter( 'rest_pre_dispatch', array( $this, 'check_request' ), 1 );
		} else {
			add_filter( 'rest_pre_dispatch', array( $this, 'check_language' ), 1, 3 );
		}
		if ( ! $this->context() ) {
			return;
		}
		if ( ! $header ) {
			$this->allowed = $this->is_allowed();
			if ( ! $this->allowed ) {
				wp_die( esc_html__( 'You are not allowed to translate this content into this language.', 'liberonda-translate' ), 403 );
			}
		}
		$this->listen();
		add_action( 'load-post.php', array( $this, 'classic_preview' ), 1 );
		add_action( 'edit_form_top', array( $this, 'classic_read' ), 1 );
		add_action( 'edit_form_top', array( $this, 'print_field' ) );
		add_action( 'block_editor_meta_box_hidden_fields', array( $this, 'print_field' ) );
		add_action(
			'admin_enqueue_scripts',
			static function () {
				$screen = get_current_screen();
				if ( $screen && ! $screen->is_block_editor() ) {
					wp_dequeue_script( 'autosave' );
				}
			},
			99
		);
		add_filter(
			'redirect_post_location',
			function ( $url ) {
				return add_query_arg( 'liberonda_translate_lang', $this->context['lang'], $url );
			}
		);
	}

	/**
	 * Diverts reads and writes of the post being edited.
	 */
	private function listen() {
		$type = get_post_type( $this->context['id'] );
		add_filter( "rest_prepare_{$type}", array( $this, 'rest_read' ), 99, 3 );
		add_filter( "rest_pre_insert_{$type}", array( $this, 'rest_write' ), 99, 2 );
		add_filter( 'rest_pre_dispatch', array( $this, 'rest_autosave' ), 5, 3 );
		add_filter( 'wp_insert_post_data', array( $this, 'divert' ), 999, 2 );
		add_filter( 'get_post_metadata', array( $this, 'read_meta' ), 1, 4 );
		add_filter( 'update_post_metadata', array( $this, 'write_meta' ), 1, 4 );
		add_filter( 'add_post_metadata', array( $this, 'write_meta' ), 1, 4 );
		add_filter( 'delete_post_metadata', array( $this, 'erase_meta' ), 1, 3 );
		add_filter( 'update_post_metadata_by_mid', array( $this, 'write_meta_row' ), 1, 3 );
		add_filter( 'delete_post_metadata_by_mid', array( $this, 'erase_meta_row' ), 1, 2 );
		// The Custom Fields box reads the rows of the original directly, so it cannot show a translation.
		add_action(
			'add_meta_boxes',
			static function ( $type ) {
				remove_meta_box( 'postcustom', $type, 'normal' );
			},
			99
		);
	}

	/**
	 * What is being edited.
	 *
	 * @return array|false id and lang.
	 */
	public function context() {
		if ( null !== $this->context ) {
			return $this->context;
		}
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Selects a view. Core verifies the nonce of the save itself.
		$id     = 0;
		$lang   = '';
		$draft  = false;
		$source = '';
		if ( ! empty( $_SERVER['HTTP_X_LIBERONDA_TRANSLATE'] ) ) {
			list( $lang, $id, $status, $source ) = array_pad( explode( ':', (string) wp_unslash( $_SERVER['HTTP_X_LIBERONDA_TRANSLATE'] ) ), 4, '' );
			$draft                               = 'draft' === $status;
		} elseif ( is_admin() && ! empty( $_REQUEST['liberonda_translate_lang'] ) && 'post.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			$lang   = (string) wp_unslash( $_REQUEST['liberonda_translate_lang'] );
			$id     = $_POST['post_ID'] ?? $_GET['post'] ?? 0;
			$source = is_string( $_POST['liberonda_translate_source'] ?? '' ) ? $_POST['liberonda_translate_source'] ?? '' : '';
		} elseif ( wp_doing_ajax() && ! empty( $_SERVER['HTTP_REFERER'] ) && false !== strpos( (string) $_SERVER['HTTP_REFERER'], 'liberonda_translate_lang=' ) ) {
			wp_parse_str( (string) wp_parse_url( (string) wp_unslash( $_SERVER['HTTP_REFERER'] ), PHP_URL_QUERY ), $query );
			$lang = is_string( $query['liberonda_translate_lang'] ?? '' ) ? $query['liberonda_translate_lang'] : '';
			$id   = $query['post'] ?? 0;
		}
		// phpcs:enable
		if ( ! did_action( 'init' ) && ! doing_action( 'init' ) ) {
			return false;
		}
		$id            = is_scalar( $id ) ? (int) $id : 0;
		$lang          = Languages::sanitize_code( $lang );
		$this->context = '' !== $lang && Plugin::languages()->default_code() !== $lang
			? array(
				'id'     => $id,
				'lang'   => $lang,
				'draft'  => $draft,
				// Hash of the original that was on screen when the editor was opened.
				'source' => sanitize_key( $source ),
			)
			: false;
		return $this->context;
	}

	/**
	 * Whether the current user may edit this post in this language.
	 *
	 * @return bool
	 */
	private function is_allowed() {
		return Plugin::languages()->get( $this->context['lang'] ) && current_user_can( 'edit_post', $this->context['id'] ) && Plugin::can_translate( 'post', $this->context['id'] );
	}

	/**
	 * Refuses REST requests that name a language they cannot use.
	 *
	 * @param mixed $result Result.
	 * @return mixed
	 */
	public function check_request( $result ) {
		$this->allowed = $this->context() && $this->is_allowed();
		if ( ! $this->allowed ) {
			return new \WP_Error( 'liberonda_translate_forbidden', __( 'You are not allowed to translate this content into this language.', 'liberonda-translate' ), array( 'status' => 403 ) );
		}
		return $result;
	}

	/**
	 * REST requests that name a language in their address: ?lang=it, or a prefix or domain.
	 *
	 * Such a request reads the translation, so it must write it too. What has no meaning for one
	 * language is refused, because WordPress would do it to the original.
	 *
	 * @param mixed            $result  Result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function check_language( $result, $server, $request ) {
		// Only the request of the client: code that runs inside it can call others.
		if ( $this->is_checked || null !== $result || ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return $result;
		}
		$this->is_checked = true;
		$languages        = Plugin::languages();
		$named            = isset( $_GET['lang'] ) && is_string( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Selects a language.
		$lang             = $languages->current();
		$is_unknown       = '' !== $named && ! $languages->get( $named );
		if ( $languages->default_code() === $lang && ! $is_unknown ) {
			return $result;
		}
		$route    = untrailingslashit( $request->get_route() );
		$is_write = ! in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true );
		$id       = 0;
		$is_ours  = (bool) preg_match( '~^/(batch/v1$|wc/v\d+/products(/|$))~', $route );
		foreach ( Plugin::post_types() as $type ) {
			$base = rest_get_route_for_post_type_items( $type );
			if ( '' !== $base && preg_match( '~^' . preg_quote( $base, '~' ) . '(?:/(\d+)(?:/autosaves)?)?$~', $route, $match ) ) {
				$is_ours = true;
				$id      = (int) ( $match[1] ?? 0 );
				$id      = get_post_type( $id ) === $type ? $id : 0;
				break;
			}
		}
		foreach ( $is_ours ? array() : Plugin::taxonomies() as $taxonomy ) {
			$base    = rest_get_route_for_taxonomy_items( $taxonomy );
			$is_ours = $is_ours || ( '' !== $base && preg_match( '~^' . preg_quote( $base, '~' ) . '(/\d+)?$~', $route ) );
		}
		if ( ! $is_ours || ( ! $is_write && ( ! $id || $is_unknown || 'edit' !== $request['context'] ) ) ) {
			return $result;
		}
		if ( $is_unknown ) {
			return new \WP_Error( 'liberonda_translate_language', __( 'This language does not exist on this site. Nothing was changed.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		if ( ! $id || 'DELETE' === $request->get_method() ) {
			// A form on a translated page can create content. Only a language asked for by name is a mistake.
			return '' === $named ? $result : new \WP_Error( 'liberonda_translate_not_for_language', __( 'This request would change the original, not the translation. Nothing was changed. Use the liberonda-translate/v1 routes for translations, or leave out "lang" to work on the original.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		$this->context = array(
			'id'     => $id,
			'lang'   => $lang,
			'draft'  => true,
			'source' => '',
			'client' => true,
		);
		$this->allowed = $this->is_allowed();
		if ( $this->allowed ) {
			$this->listen();
			return $result;
		}
		$this->context = false;
		return $is_write ? new \WP_Error( 'liberonda_translate_forbidden', __( 'You are not allowed to translate this content into this language.', 'liberonda-translate' ), array( 'status' => rest_authorization_required_code() ) ) : $result;
	}

	/**
	 * Whether reads must return the original.
	 *
	 * @return bool
	 */
	public function is_raw() {
		return $this->raw > 0;
	}

	/**
	 * Runs a callback without any translation.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	public function raw( callable $callback ) {
		++$this->raw;
		try {
			return $callback();
		} finally {
			--$this->raw;
		}
	}

	/**
	 * Whether a post is the one being edited in a language.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private function is_target( $id ) {
		return ! $this->raw && $this->allowed && $this->context && $this->context['id'] === (int) $id;
	}

	/**
	 * Version being edited.
	 *
	 * @return object|null
	 */
	private function version() {
		return Plugin::versions()->get( 'post', $this->context['id'], $this->context['lang'] );
	}

	/**
	 * Post data sent to the block editor.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_Post          $post     Post.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_REST_Response
	 */
	public function rest_read( $response, $post, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $this->is_target( $post->ID ) || ( 'edit' !== $request['context'] && 'GET' === $request->get_method() ) ) {
			return $response;
		}
		$lang    = $this->context['lang'];
		$version = $this->version();
		$data    = $response->get_data();
		if ( $version ) {
			foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
				if ( isset( $data[ $field ] ) && '' !== $version->$field ) {
					$data[ $field ]['raw']      = $version->$field;
					$data[ $field ]['rendered'] = empty( $this->context['client'] ) || 'content' !== $field ? $version->$field : apply_filters( 'the_content', $version->content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core filter.
				}
			}
			if ( isset( $data['status'] ) && ! empty( $this->context['client'] ) ) {
				$data['status'] = $version->status;
			}
			if ( isset( $data['slug'] ) && '' !== $version->slug ) {
				$data['slug'] = $version->slug;
			}
		}
		$urls = Plugin::get( 'urls' );
		if ( isset( $data['link'] ) ) {
			$data['link'] = 'publish' === $post->post_status ? liberonda_translate_get_permalink( $post->ID, $lang ) : $urls->convert( $data['link'], $lang );
		}
		if ( isset( $data['permalink_template'] ) ) {
			$data['permalink_template'] = $urls->convert( $data['permalink_template'], $lang );
		}
		$response->set_data( $data );
		// These revisions belong to the original. A version has its own history.
		$response->remove_link( 'version-history' );
		$response->remove_link( 'predecessor-version' );
		return $response;
	}

	/**
	 * Remembers which fields the block editor sent.
	 *
	 * @param object           $prepared Post about to be saved.
	 * @param \WP_REST_Request $request  Request.
	 * @return object|\WP_Error
	 */
	public function rest_write( $prepared, $request ) {
		if ( ! is_object( $prepared ) || empty( $prepared->ID ) || ! $this->is_target( $prepared->ID ) ) {
			return $prepared;
		}
		$this->sent = array(
			'title'   => isset( $prepared->post_title ),
			'content' => isset( $prepared->post_content ),
			'excerpt' => isset( $prepared->post_excerpt ),
			'slug'    => isset( $request['slug'] ) ? sanitize_title( $request['slug'] ) : null,
		);
		unset( $prepared->post_name );
		if ( ! empty( $this->context['client'] ) ) {
			if ( isset( $request['status'] ) ) {
				// The status of the translation. The original keeps its own.
				$this->sent['status'] = 'publish' === $request['status'] ? 'publish' : 'draft';
				unset( $prepared->post_status );
			}
			if ( isset( $prepared->post_content ) && Linked::has_builder( 'post', $prepared->ID ) ) {
				return new \WP_Error( 'liberonda_translate_builder', __( 'This page is made with a page builder. Translate it sentence by sentence.', 'liberonda-translate' ), array( 'status' => 400 ) );
			}
		}
		return $prepared;
	}

	/**
	 * Moves the text being saved into the version and puts the original back.
	 *
	 * @param array $data    Slashed, sanitised post data.
	 * @param array $postarr Raw post array.
	 * @return array
	 */
	public function divert( $data, $postarr ) {
		$id = (int) ( $postarr['ID'] ?? 0 );
		if ( ! $id || 'revision' === $data['post_type'] || ! $this->is_target( $id ) ) {
			return $data;
		}
		$original = \WP_Post::get_instance( $id );
		if ( ! $original ) {
			return $data;
		}
		if ( null === $this->sent && ! isset( $_POST['liberonda_translate_lang'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- Verified by core before saving.
			// A save started by other code: keep the original text, nothing to store.
			return $this->restore( $data, $original );
		}
		$sent = $this->sent;
		if ( null === $sent ) {
			// A form of the editor. WordPress has checked its nonce already, and it is checked again
			// before what it sent is stored.
			$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'update-post_' . $id ) || ! current_user_can( 'edit_post', $id ) ) {
				return $this->restore( $data, $original );
			}
			$sent = array(
				// Meta boxes of the block editor are posted without the text.
				'title'   => isset( $_POST['post_title'] ), // phpcs:ignore WordPress.Security.NonceVerification
				'content' => isset( $_POST['content'] ), // phpcs:ignore WordPress.Security.NonceVerification
				'excerpt' => isset( $_POST['excerpt'] ), // phpcs:ignore WordPress.Security.NonceVerification
				'slug'    => isset( $_POST['liberonda_translate_slug'] ) ? sanitize_title( wp_unslash( $_POST['liberonda_translate_slug'] ) ) : null, // phpcs:ignore WordPress.Security.NonceVerification
			);
		}
		$this->sent = null;
		$version    = $this->version();
		$fields     = array();
		foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
			if ( $sent[ $field ] ) {
				$fields[ $field ] = str_replace( "\r\n", "\n", wp_unslash( $data[ 'post_' . $field ] ) );
			}
		}
		if ( null !== $sent['slug'] && ( ( $version && '' !== $version->slug ) || $sent['slug'] !== $original->post_name ) ) {
			$fields['slug'] = $sent['slug'];
		}
		$status = $sent['status'] ?? null;
		if ( ! $version && null === $status ) {
			$status = $this->context['draft'] ? 'draft' : 'publish';
		}
		if ( ! Plugin::can_publish( 'post', $id ) ) {
			$status = 'draft';
		}
		if ( $fields ) {
			$first = array(
				'title'   => $original->post_title,
				'content' => $original->post_content,
				'excerpt' => $original->post_excerpt,
			);
			Plugin::get( 'linked' )->save_page( 'post', $id, $this->context['lang'], $fields, $first, $status, $this->context['source'] );
			delete_transient( $this->autosave_key() );
		} elseif ( $version && isset( $sent['status'] ) ) {
			Plugin::versions()->save( 'post', $id, $this->context['lang'], array( 'status' => $status ) );
		}
		return $this->restore( $data, $original );
	}

	/**
	 * Puts the original text back into post data.
	 *
	 * @param array    $data     Slashed post data.
	 * @param \WP_Post $original Original post.
	 * @return array
	 */
	private function restore( array $data, $original ) {
		foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_content_filtered' ) as $field ) {
			$data[ $field ] = wp_slash( $original->$field );
		}
		return $data;
	}

	/**
	 * Transient that holds the autosave of the current user.
	 *
	 * @return string
	 */
	private function autosave_key() {
		return 'liberonda_translate_auto_' . $this->context['id'] . '_' . $this->context['lang'] . '_' . get_current_user_id();
	}

	/**
	 * Autosaves of a language never reach the autosaves of the original.
	 *
	 * @param mixed            $result  Result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function rest_autosave( $result, $server, $request ) {
		if ( null !== $result || ! preg_match( '~/' . (int) $this->context['id'] . '/autosaves/?$~', $request->get_route() ) ) {
			return $result;
		}
		if ( 'POST' !== $request->get_method() ) {
			return rest_ensure_response( array() );
		}
		$id      = $this->context['id'];
		$version = $this->version();
		$post    = \WP_Post::get_instance( $id );
		$data    = array(
			// The ID of the post would mean that the post itself was saved: the editor would forget its changes.
			'id'     => 0,
			'parent' => $id,
			'author' => get_current_user_id(),
			'date'   => current_time( 'c' ),
		);
		$text    = array();
		foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
			$value = $request[ $field ];
			$value = is_array( $value ) ? ( $value['raw'] ?? null ) : $value;
			if ( is_string( $value ) ) {
				$value = wp_unslash( sanitize_post_field( 'post_' . $field, wp_slash( $value ), $id, 'db' ) );
			} else {
				$value = $version && '' !== $version->$field ? $version->$field : $post->{'post_' . $field};
			}
			$text[ $field ] = $value;
			$data[ $field ] = array(
				'raw'      => $value,
				'rendered' => $value,
			);
		}
		$data['preview_link'] = $this->keep_autosave( $text );
		return rest_ensure_response( $data );
	}

	/**
	 * Stores an autosave of the current user.
	 *
	 * @param array $text title, content, excerpt.
	 * @return string Address of its preview.
	 */
	private function keep_autosave( array $text ) {
		$id    = $this->context['id'];
		$text += array(
			'time'   => time(),
			'source' => $this->context['source'],
		);
		set_transient( $this->autosave_key(), $text, DAY_IN_SECONDS );
		return add_query_arg(
			array(
				'preview'                     => 'true',
				'liberonda_translate_preview' => '1',
			),
			Plugin::languages()->in(
				$this->context['lang'],
				static function () use ( $id ) {
					return (string) get_permalink( $id );
				}
			)
		);
	}

	/**
	 * Text that the current user typed and never saved, when it is newer than the version.
	 *
	 * @return array|null title, content, excerpt, and source: hash of the original it was typed against.
	 */
	public function unsaved() {
		$auto = $this->context && $this->allowed ? get_transient( $this->autosave_key() ) : null;
		if ( ! is_array( $auto ) || empty( $auto['time'] ) ) {
			return null;
		}
		$version = $this->version();
		if ( $version && ( strtotime( $version->updated_at . ' UTC' ) > $auto['time'] || ( $version->title === $auto['title'] && $version->content === $auto['content'] && $version->excerpt === $auto['excerpt'] ) ) ) {
			return null;
		}
		unset( $auto['time'] );
		return $auto;
	}

	/**
	 * Preview button of the classic editor. WordPress would store the text as an autosave of
	 * the original.
	 */
	public function classic_preview() {
		$action = isset( $_POST['wp-preview'] ) && 'dopreview' === $_POST['wp-preview'] ? 'preview' : ( $_REQUEST['action'] ?? '' ); // phpcs:ignore WordPress.Security -- Compared with a fixed value. The nonce is checked below.
		if ( 'preview' !== $action || ! $this->allowed ) {
			return;
		}
		$id = $this->context['id'];
		check_admin_referer( 'update-post_' . $id );
		$version = $this->version();
		$post    = \WP_Post::get_instance( $id );
		$text    = array();
		foreach ( array(
			'title'   => 'post_title',
			'content' => 'content',
			'excerpt' => 'excerpt',
		) as $field => $name ) {
			$text[ $field ] = isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] )
				? wp_unslash( sanitize_post_field( 'post_' . $field, $_POST[ $name ], $id, 'db' ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Sanitised as post content.
				: ( $version && '' !== $version->$field ? $version->$field : $post->{'post_' . $field} );
		}
		wp_safe_redirect( $this->keep_autosave( $text ) );
		exit;
	}

	/**
	 * Shows drafts and autosaves in previews, to people who may translate the post.
	 *
	 * @param object|null $version Version.
	 * @param string      $type    Object type.
	 * @param int         $id      Object ID.
	 * @param string      $lang    Language code.
	 * @return object|null
	 */
	public function serve_preview( $version, $type, $id, $lang ) {
		// phpcs:disable WordPress.Security.NonceVerification -- Read only, permission checked.
		if ( 'post' !== $type || empty( $_GET['preview'] ) || is_admin() || ! did_action( 'init' ) || ! Plugin::can_translate( 'post', $id ) ) {
			return $version;
		}
		$draft = Plugin::versions()->get( $type, $id, $lang );
		if ( ! empty( $_GET['liberonda_translate_preview'] ) ) {
			$auto = get_transient( 'liberonda_translate_auto_' . (int) $id . '_' . $lang . '_' . get_current_user_id() );
			if ( is_array( $auto ) ) {
				$draft = (object) array_merge(
					$draft ? (array) $draft : array(
						'slug'   => '',
						'status' => 'draft',
						'mode'   => 'free',
					),
					$auto
				);
			}
		}
		// phpcs:enable
		return $draft;
	}

	/**
	 * Fills the classic editor.
	 *
	 * @param \WP_Post $post Post being edited.
	 */
	public function classic_read( $post ) {
		$version = $this->is_target( $post->ID ) ? $this->version() : null;
		foreach ( $version ? array( 'title', 'content', 'excerpt' ) : array() as $field ) {
			if ( '' !== $version->$field ) {
				// WordPress has already prepared the fields of this object for the form.
				$post->{'post_' . $field} = sanitize_post_field( 'post_' . $field, $version->$field, $post->ID, 'edit' );
			}
		}
	}

	/**
	 * Hidden field that keeps the language through a classic save or a meta box save.
	 */
	public function print_field() {
		if ( $this->context ) {
			$source = Linked::source( 'post', $this->context['id'] );
			printf( '<input type="hidden" name="liberonda_translate_lang" value="%s" /><input type="hidden" name="liberonda_translate_source" value="%s" />', esc_attr( $this->context['lang'] ), esc_attr( $source ? Linked::hash( $source ) : '' ) );
		}
	}

	/**
	 * Meta read while editing.
	 *
	 * @param mixed  $value  Value.
	 * @param int    $id     Post ID.
	 * @param string $key    Meta key.
	 * @param bool   $single Whether one value is wanted.
	 * @return mixed
	 */
	public function read_meta( $value, $id, $key, $single ) {
		if ( null === $value && '' === (string) $key && $this->is_target( $id ) ) {
			return $this->read_all_meta( $id );
		}
		if ( null !== $value || ! $this->is_target( $id ) || ! Plugin::versions()->is_translatable_meta( $key ) ) {
			return $value;
		}
		$meta = Plugin::versions()->meta( 'post', $id, $this->context['lang'] );
		if ( ! array_key_exists( $key, $meta ) ) {
			return $value;
		}
		return $single && ! is_array( $meta[ $key ] ) ? $meta[ $key ] : array( $meta[ $key ] );
	}

	/**
	 * All meta at once, which is how some plugins fill their fields. Only while a screen is
	 * shown: during a save, plugins copy these values into tables about the original.
	 *
	 * @param int $id Post ID.
	 * @return array|null
	 */
	private function read_all_meta( $id ) {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		$meta   = 'get' === $method ? Plugin::versions()->meta( 'post', $id, $this->context['lang'] ) : array();
		if ( ! $meta ) {
			return null;
		}
		$all = (array) $this->raw(
			static function () use ( $id ) {
				return get_post_meta( $id );
			}
		);
		foreach ( $meta as $key => $value ) {
			if ( Plugin::versions()->is_translatable_meta( $key ) ) {
				$all[ $key ] = array( maybe_serialize( $value ) );
			}
		}
		return $all;
	}

	/**
	 * Meta written while editing.
	 *
	 * @param bool|null $check Short circuit.
	 * @param int       $id    Post ID.
	 * @param string    $key   Meta key.
	 * @param mixed     $value Unslashed, sanitised value.
	 * @return bool|null
	 */
	public function write_meta( $check, $id, $key, $value ) {
		if ( null !== $check || ! $this->is_target( $id ) || ! Plugin::versions()->is_translatable_meta( $key ) ) {
			return $check;
		}
		// WordPress does not filter custom fields, and themes print some of them as they are.
		$value    = Linked::clean_value( $value );
		$original = $this->raw(
			static function () use ( $id, $key ) {
				return get_post_meta( $id, $key, true );
			}
		);
		$stored   = Plugin::versions()->meta( 'post', $id, $this->context['lang'] );
		if ( array_key_exists( $key, $stored ) && $stored[ $key ] === $value ) {
			// Forms send every field. This one was not touched, so nothing new is known about it.
			return true;
		}
		if ( array_key_exists( $key, $stored ) || $original !== $value ) {
			Plugin::versions()->set_meta( 'post', $id, $this->context['lang'], $key, $value );
			Plugin::get( 'linked' )->adopt_meta( $id, $this->context['lang'], $key, $value, $this->context['source'] );
		}
		return true;
	}

	/**
	 * Meta deleted while editing.
	 *
	 * @param bool|null $check Short circuit.
	 * @param int       $id    Post ID.
	 * @param string    $key   Meta key.
	 * @return bool|null
	 */
	public function erase_meta( $check, $id, $key ) {
		if ( null !== $check || ! $this->is_target( $id ) || ! Plugin::versions()->is_translatable_meta( $key ) ) {
			return $check;
		}
		if ( array_key_exists( $key, Plugin::versions()->meta( 'post', $id, $this->context['lang'] ) ) ) {
			Plugin::versions()->set_meta( 'post', $id, $this->context['lang'], $key, null );
			Plugin::get( 'linked' )->adopt_meta( $id, $this->context['lang'], $key, '', $this->context['source'] );
		}
		return true;
	}

	/**
	 * Meta that WordPress addresses by row, as in the Custom Fields box and its requests.
	 *
	 * @param bool|null $check   Short circuit.
	 * @param int       $meta_id Row.
	 * @param mixed     $value   Unslashed value.
	 * @return bool|null
	 */
	public function write_meta_row( $check, $meta_id, $value ) {
		$row = null === $check ? get_metadata_by_mid( 'post', $meta_id ) : false;
		return $row ? $this->write_meta( $check, $row->post_id, $row->meta_key, $value ) : $check;
	}

	/**
	 * The same for deletions.
	 *
	 * @param bool|null $check   Short circuit.
	 * @param int       $meta_id Row.
	 * @return bool|null
	 */
	public function erase_meta_row( $check, $meta_id ) {
		$row = null === $check ? get_metadata_by_mid( 'post', $meta_id ) : false;
		return $row ? $this->erase_meta( $check, $row->post_id, $row->meta_key ) : $check;
	}
}
