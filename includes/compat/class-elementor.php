<?php
/**
 * Elementor.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate\Compat;

use Liberonda\Translate\Admin;
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Segmenter;

defined( 'ABSPATH' ) || exit;

/**
 * Elementor keeps a page in the "_elementor_data" meta, which the Segments view translates and
 * visitors receive like any other translated meta. This class keeps what Elementor generates
 * from it, and what it writes back, out of the wrong language.
 *
 * The Elementor editor works on the original only. It saves through admin-ajax.php and keeps
 * its own autosaves and revisions of the post, so there is no safe way to divert its writes.
 */
class Elementor {

	/**
	 * Meta that holds the page.
	 */
	const DATA = '_elementor_data';

	/**
	 * Meta that holds rendered text, one copy for each post.
	 */
	const CACHES = array( '_elementor_element_cache', '_elementor_markdown_cache' );

	/**
	 * Languages to go back to after a CSS file is generated.
	 *
	 * @var string[]
	 */
	private $css = array();

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_filter( 'liberonda_translate_text_attributes', array( $this, 'add_text_settings' ) );
		add_filter( 'liberonda_translate_source', array( $this, 'filter_source' ), 10, 3 );
		add_filter( 'get_post_metadata', array( $this, 'skip_cache' ), 6, 4 );
		add_filter( 'update_post_metadata', array( $this, 'protect_original' ), 6, 3 );
		add_filter( 'add_post_metadata', array( $this, 'protect_original' ), 6, 3 );
		add_action( 'elementor/css-file/before_enqueue', array( $this, 'before_css' ), 0 );
		add_action( 'elementor/css-file/after_enqueue', array( $this, 'after_css' ), 999 );
		add_filter( 'elementor/document/load/data', array( $this, 'migrate_original' ), 5, 2 );
		add_action( 'elementor/document/after_migrate', array( $this, 'refresh' ) );
		add_action( 'load-post.php', array( $this, 'open_segments' ), 20 );
	}

	/**
	 * Settings of the Elementor widgets that hold text and are not known by the segmenter.
	 *
	 * @param string[] $keys Names.
	 * @return string[]
	 */
	public function add_text_settings( $keys ) {
		return array_merge( $keys, array( 'paragraph', 'bio_heading', 'bio_title', 'bio_description', 'cta_link_text', 'cta_text', 'announcement_text', 'accessible_name', 'chat_aria_label', 'top_bar_title', 'top_bar_subtitle', 'message_bubble_name', 'message_bubble_body', 'send_button_text' ) );
	}

	/**
	 * Elementor fills the content of the post with rendered markup, used by searches and feeds
	 * only. Its texts are replaced by those of the page itself, so that each is translated once.
	 *
	 * @param array  $source Original texts.
	 * @param string $type   Object type.
	 * @param int    $id     Object ID.
	 * @return array
	 */
	public function filter_source( $source, $type, $id ) {
		if ( 'post' !== $type || ! isset( $source['meta'][ self::DATA ] ) ) {
			return $source;
		}
		if ( ! self::is_built( $id ) ) {
			// Left behind by a page that went back to the WordPress editor.
			unset( $source['meta'][ self::DATA ] );
			return $source;
		}
		$texts             = Segmenter::extract( $source['meta'][ self::DATA ], true );
		$source['content'] = $texts ? '<p>' . implode( "</p>\n<p>", $texts ) . '</p>' : '';
		return $source;
	}

	/**
	 * Whether a post is shown with its Elementor data.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function is_built( $id ) {
		return 'builder' === get_post_meta( $id, '_elementor_edit_mode', true );
	}

	/**
	 * The rendered copies belong to the default language. Others are rendered every time.
	 *
	 * @param mixed  $value  Value from other filters.
	 * @param int    $id     Post ID.
	 * @param string $key    Meta key.
	 * @param bool   $single Whether one value is wanted.
	 * @return mixed
	 */
	public function skip_cache( $value, $id, $key, $single ) {
		if ( null !== $value || ! in_array( $key, self::CACHES, true ) || Plugin::languages()->is_default() ) {
			return $value;
		}
		return $single ? '' : array();
	}

	/**
	 * Discards what Elementor writes while a page is shown in a language.
	 *
	 * @param bool|null $check Short circuit.
	 * @param int       $id    Post ID.
	 * @param string    $key   Meta key.
	 * @return bool|null
	 */
	public function protect_original( $check, $id, $key ) {
		if ( null !== $check || Plugin::languages()->is_default() || ( self::DATA !== $key && ! in_array( $key, self::CACHES, true ) ) ) {
			return $check;
		}
		return true;
	}

	/**
	 * There is one CSS file for each page. It is always made from the original, which has the
	 * same elements as its translations.
	 */
	public function before_css() {
		$languages   = Plugin::languages();
		$this->css[] = $languages->current();
		$languages->set( $languages->default_code() );
	}

	/**
	 * Goes back to the language of the request.
	 */
	public function after_css() {
		if ( $this->css ) {
			Plugin::languages()->set( array_pop( $this->css ) );
		}
	}

	/**
	 * After an update Elementor converts a page the first time it is read, and only once. The
	 * original must be converted first, even when a translation is the first to be visited.
	 *
	 * @param array                         $data     Elements.
	 * @param \Elementor\Core\Base\Document $document Document.
	 * @return array
	 */
	public function migrate_original( $data, $document ) {
		$languages = Plugin::languages();
		if ( $languages->is_default() || ! Plugin::get( 'frontend' )->is_serving() ) {
			return $data;
		}
		$languages->in(
			$languages->default_code(),
			static function () use ( $document ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Elementor filter.
				apply_filters( 'elementor/document/load/data', $document->get_json_meta( self::DATA ), $document );
			}
		);
		$new = $document->get_json_meta( self::DATA );
		return $new ? $new : $data;
	}

	/**
	 * Rebuilds the translations of a page that Elementor has just converted.
	 *
	 * @param \Elementor\Core\Base\Document $document Document.
	 */
	public function refresh( $document ) {
		Plugin::get( 'linked' )->refresh_post( $document->get_post()->ID );
	}

	/**
	 * Opens the Segments view in place of an editor that cannot change this page in a language.
	 */
	public function open_segments() {
		$context = Plugin::get( 'editing' )->context();
		// phpcs:disable WordPress.Security.NonceVerification -- Chooses a screen.
		if ( ! $context || $_POST ) {
			return;
		}
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : '';
		// phpcs:enable
		if ( 'elementor' === $action || ( 'edit' === $action && self::is_built( $context['id'] ) ) ) {
			wp_safe_redirect( Admin::segments_url( 'post', $context['id'], $context['lang'] ) );
			exit;
		}
	}
}
