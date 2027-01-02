<?php
/**
 * Search engine signals.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Seo.
 */
class Seo {

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action( 'wp_head', array( $this, 'print_alternates' ), 2 );
		add_filter( 'get_canonical_url', array( $this, 'filter_canonical' ), 20, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'mark_sitemap' ) );
		add_filter( 'posts_where', array( $this, 'filter_sitemap' ), 10, 2 );
	}

	/**
	 * Languages in which the current page exists.
	 *
	 * @return string[] URLs by language code.
	 */
	public function alternates() {
		$languages = Plugin::languages();
		if ( count( $languages->live() ) < 2 || is_404() || is_search() || is_preview() ) {
			return array();
		}
		$codes  = array_keys( $languages->live() );
		$object = get_queried_object();
		if ( is_singular() && $object instanceof \WP_Post ) {
			$codes = Plugin::versions()->available( 'post', $object->ID );
		}
		$list = array();
		foreach ( $codes as $code ) {
			$url           = Plugin::get( 'links' )->current_in( $code );
			$list[ $code ] = get_option( 'permalink_structure' ) ? strtok( $url, '?' ) : $url;
		}
		/**
		 * Filters the alternate URLs of the current page.
		 *
		 * @param string[] $list URLs by language code.
		 */
		return (array) apply_filters( 'liberonda_translate_alternates', $list );
	}

	/**
	 * Prints hreflang links and Open Graph locales.
	 */
	public function print_alternates() {
		$languages = Plugin::languages();
		$list      = $this->alternates();
		// Pages that search engines must not index have no alternates to announce.
		if ( count( $list ) < 2 || ! empty( apply_filters( 'wp_robots', array() )['noindex'] ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core filter.
			return;
		}
		$tags = array();
		foreach ( $list as $code => $url ) {
			// Variants such as de_DE and de_DE_formal share a tag, which can be used only once.
			$tags += array( $languages->tag( $code ) => $url );
		}
		foreach ( $tags as $tag => $url ) {
			printf( "<link rel=\"alternate\" hreflang=\"%s\" href=\"%s\" />\n", esc_attr( $tag ), esc_url( $url ) );
		}
		$default = $languages->default_code();
		if ( isset( $list[ $default ] ) ) {
			printf( "<link rel=\"alternate\" hreflang=\"x-default\" href=\"%s\" />\n", esc_url( $list[ $default ] ) );
		}
		foreach ( $list as $code => $url ) {
			// Open Graph accepts only the language_TERRITORY form.
			if ( $code !== $languages->current() && preg_match( '/^[a-z]{2,3}_[A-Z]{2}/', $languages->get( $code )['locale'], $m ) ) {
				printf( "<meta property=\"og:locale:alternate\" content=\"%s\" />\n", esc_attr( $m[0] ) );
			}
		}
	}

	/**
	 * Untranslated pages repeat the original, so they point to it.
	 *
	 * @param string   $url  URL.
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public function filter_canonical( $url, $post ) {
		if ( ! $this->is_fallback( $post ) ) {
			return $url;
		}
		return Plugin::languages()->in(
			Plugin::languages()->default_code(),
			static function () use ( $post ) {
				return wp_get_canonical_url( $post );
			}
		);
	}

	/**
	 * Marks the queries of post sitemaps.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public function mark_sitemap( $args ) {
		$args['liberonda_translate_sitemap'] = true;
		return $args;
	}

	/**
	 * Leaves untranslated posts out of the sitemap of a language: their canonical address is
	 * the original one.
	 *
	 * @param string    $where SQL.
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public function filter_sitemap( $where, $query ) {
		global $wpdb;
		$languages = Plugin::languages();
		if ( ! $query->get( 'liberonda_translate_sitemap' ) || $languages->is_default() ) {
			return $where;
		}
		return $where . $wpdb->prepare( " AND EXISTS ( SELECT 1 FROM %i ots WHERE ots.object_type = 'post' AND ots.object_id = {$wpdb->posts}.ID AND ots.lang = %s AND ots.status = 'publish' )", Install::table( 'versions' ), $languages->current() ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Whether the original is being shown because no version is published.
	 *
	 * @param \WP_Post|null $post Post.
	 * @return bool
	 */
	public function is_fallback( $post ) {
		$languages = Plugin::languages();
		return $post instanceof \WP_Post && ! $languages->is_default() && ! Plugin::versions()->published( 'post', $post->ID, $languages->current() );
	}
}
