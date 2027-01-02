<?php
/**
 * Yoast SEO, Rank Math and SEOPress.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate\Compat;

use Liberonda\Translate\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Titles, descriptions and social texts are post and term meta, translated by the core of the
 * plugin, and URLs follow the language by themselves. What is left is the text these plugins make
 * from the original post, the canonical address of untranslated pages, the sitemaps and the copy
 * of all this that Yoast keeps in its own table.
 */
class Seo_Plugins {

	/**
	 * Fields of a Yoast indexable and the meta they are copied from.
	 */
	const YOAST_FIELDS = array(
		'title'                  => '_yoast_wpseo_title',
		'description'            => '_yoast_wpseo_metadesc',
		'open_graph_title'       => '_yoast_wpseo_opengraph-title',
		'open_graph_description' => '_yoast_wpseo_opengraph-description',
		'twitter_title'          => '_yoast_wpseo_twitter-title',
		'twitter_description'    => '_yoast_wpseo_twitter-description',
	);

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		// Untranslated pages show the original, so they declare its address.
		foreach ( array( 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical', 'seopress_titles_canonical', 'seopress_social_og_url' ) as $hook ) {
			add_filter( $hook, array( $this, 'filter_canonical' ), 20 );
		}

		// Titles and descriptions made from the title, the excerpt or the content.
		add_filter( 'rank_math/replacements', array( $this, 'filter_rank_math' ), 20, 2 );
		add_filter( 'rank_math/frontend/description', array( $this, 'filter_rank_math_description' ), 5 );
		add_filter( 'seopress_titles_template_variables', array( $this, 'filter_seopress' ), 20 );
		foreach ( array( 'title', 'excerpt', 'content' ) as $field ) {
			add_filter(
				"seopress_get_tag_post_{$field}_value",
				function ( $value, $context ) use ( $field ) {
					return $this->text( $context['post'] ?? null, $field, $value );
				},
				20,
				2
			);
		}

		// Sitemaps of a language list what is translated.
		add_filter( 'wpseo_sitemap_entry', array( $this, 'filter_entry' ), 20, 3 );
		add_filter( 'rank_math/sitemap/entry', array( $this, 'filter_entry' ), 20, 3 );
		add_filter( 'rank_math/sitemap/xml_post_url', array( $this, 'filter_post_url' ), 20, 2 );
		add_filter(
			'seopress_sitemaps_single_url',
			function ( $url, $post ) {
				$url = $this->filter_entry( $url, 'post', $post );
				return $url ? $url : array();
			},
			20,
			2
		);
		foreach ( array( 'wpseo_enable_xml_sitemap_transient_caching', 'rank_math/sitemap/enable_caching' ) as $hook ) {
			add_filter( $hook, array( $this, 'is_cache_allowed' ), 99 );
		}

		// Yoast.
		add_action( 'Yoast\WP\SEO\register_robots_rules', array( $this, 'add_yoast_sitemaps' ) );
		add_filter( 'Yoast\WP\SEO\should_index_indexables', array( $this, 'is_index_allowed' ), 99 );
		add_filter( 'wpseo_dynamic_permalinks_enabled', array( $this, 'use_real_permalinks' ), 99 );
		add_filter( 'wpseo_frontend_presentation', array( $this, 'translate_presentation' ), 5 );
		add_filter( 'wpseo_breadcrumb_indexables', array( $this, 'translate_breadcrumbs' ), 5 );
	}

	/**
	 * Plain text of a translated post.
	 *
	 * @param int|object|null $post     Post or ID.
	 * @param string          $field    "title", "excerpt" or "content".
	 * @param string          $fallback Returned if there is nothing to translate.
	 * @return string
	 */
	private function text( $post, $field, $fallback ) {
		$copy = Plugin::get( 'frontend' )->translated( $post );
		if ( ! $copy || ( 'title' !== $field && post_password_required( $copy ) ) ) {
			return $fallback;
		}
		if ( 'title' === $field ) {
			return esc_attr( wp_strip_all_tags( $copy->post_title ) );
		}
		$text = 'excerpt' === $field && '' !== $copy->post_excerpt ? $copy->post_excerpt : excerpt_remove_blocks( $copy->post_content );
		return esc_attr( wp_trim_words( wp_strip_all_tags( strip_shortcodes( $text ), true ), 50, '' ) );
	}

	/**
	 * Rank Math variables.
	 *
	 * @param array  $values Values by variable.
	 * @param object $post   Object they belong to.
	 * @return array
	 */
	public function filter_rank_math( $values, $post ) {
		$fields = array(
			'%title%'        => 'title',
			'%excerpt%'      => 'excerpt',
			'%excerpt_only%' => 'excerpt',
		);
		// Terms and authors come through here too, without a post type.
		if ( is_array( $values ) && ! empty( $post->ID ) && ! empty( $post->post_type ) ) {
			foreach ( array_intersect_key( $fields, array_filter( $values ) ) as $name => $field ) {
				$values[ $name ] = wp_specialchars_decode( $this->text( $post, $field, $values[ $name ] ), ENT_QUOTES );
			}
		}
		return $values;
	}

	/**
	 * Rank Math prints the excerpt of the original without going through a variable.
	 *
	 * @param string $text Description.
	 * @return string
	 */
	public function filter_rank_math_description( $text ) {
		$post = is_singular() ? get_post( get_queried_object_id() ) : null;
		if ( ! $post || '' === trim( $post->post_excerpt ) || trim( $post->post_excerpt ) !== $text ) {
			return $text;
		}
		return wp_specialchars_decode( $this->text( $post, 'excerpt', $text ), ENT_QUOTES );
	}

	/**
	 * SEOPress variables.
	 *
	 * @param array $variables Variables.
	 * @return array
	 */
	public function filter_seopress( $variables ) {
		$post = $variables['post'] ?? null;
		if ( ! is_singular() || ! $post || ! isset( $variables['seopress_titles_template_variables_array'], $variables['seopress_titles_template_replace_array'] ) ) {
			return $variables;
		}
		$fields = array(
			'%%title%%'        => 'title',
			'%%post_title%%'   => 'title',
			'%%excerpt%%'      => 'excerpt',
			'%%post_excerpt%%' => 'excerpt',
			'%%post_content%%' => 'content',
		);
		foreach ( $variables['seopress_titles_template_variables_array'] as $i => $name ) {
			if ( isset( $fields[ $name ], $variables['seopress_titles_template_replace_array'][ $i ] ) ) {
				$variables['seopress_titles_template_replace_array'][ $i ] = $this->text( $post, $fields[ $name ], $variables['seopress_titles_template_replace_array'][ $i ] );
			}
		}
		return $variables;
	}

	/**
	 * Replaces the address of an untranslated page with that of the original. An address chosen
	 * by hand is kept.
	 *
	 * @param string $url URL, or a tag that holds it.
	 * @return string
	 */
	public function filter_canonical( $url ) {
		$post = is_singular() ? get_queried_object() : null;
		if ( ! is_string( $url ) || ! Plugin::get( 'seo' )->is_fallback( $post ) ) {
			return $url;
		}
		$here     = untrailingslashit( get_permalink( $post ) );
		$original = untrailingslashit( liberonda_translate_get_permalink( $post, Plugin::languages()->default_code() ) );
		return str_replace( array( $here, urldecode( $here ) ), $original, $url );
	}

	/**
	 * Leaves untranslated posts out of the sitemap of a language.
	 *
	 * @param array|false $url  Entry.
	 * @param string      $type "post", "term" or "user".
	 * @param object      $item Object.
	 * @return array|false
	 */
	public function filter_entry( $url, $type, $item ) {
		$post = 'post' === $type && ! empty( $item->ID ) ? get_post( $item->ID ) : null;
		return Plugin::get( 'seo' )->is_fallback( $post ) ? false : $url;
	}

	/**
	 * Rank Math builds links from incomplete posts.
	 *
	 * @param string $url  URL.
	 * @param object $post Post.
	 * @return string
	 */
	public function filter_post_url( $url, $post ) {
		return Plugin::languages()->is_default() || empty( $post->ID ) ? $url : (string) get_permalink( (int) $post->ID );
	}

	/**
	 * Only the sitemaps of the default language are cached: publishing a version does not save the
	 * post, so the SEO plugins would not know that the others changed.
	 *
	 * @param bool $allowed Whether to cache.
	 * @return bool
	 */
	public function is_cache_allowed( $allowed ) {
		return $allowed && Plugin::languages()->is_default();
	}

	/**
	 * Yoast writes the Sitemap line after everybody else.
	 *
	 * @param object $robots Yoast robots.txt helper.
	 */
	public function add_yoast_sitemaps( $robots ) {
		if ( ! class_exists( 'WPSEO_Sitemaps_Router' ) || ! \WPSEO_Options::get( 'enable_xml_sitemap' ) ) {
			return;
		}
		$languages = Plugin::languages();
		foreach ( array_keys( $languages->live() ) as $code ) {
			if ( $code !== $languages->default_code() ) {
				$robots->add_sitemap(
					$languages->in(
						$code,
						static function () {
							return \WPSEO_Sitemaps_Router::get_base_url( 'sitemap_index.xml' );
						}
					)
				);
			}
		}
	}

	/**
	 * The Yoast table has one row for each object. It is never written while a language is
	 * shown or edited, because titles and links would be those of that language.
	 *
	 * @param bool $allowed Whether to write.
	 * @return bool
	 */
	public function is_index_allowed( $allowed ) {
		return $allowed && Plugin::languages()->is_default() && ! Plugin::get( 'editing' )->context();
	}

	/**
	 * Asks WordPress for the links in place of reading them from the Yoast table.
	 *
	 * @param bool $enabled Whether it is enabled.
	 * @return bool
	 */
	public function use_real_permalinks( $enabled ) {
		return $enabled || ! Plugin::languages()->is_default();
	}

	/**
	 * Puts the translated texts in what Yoast is about to print.
	 *
	 * @param object $presentation Yoast presentation.
	 * @return object
	 */
	public function translate_presentation( $presentation ) {
		$model = $presentation->model ?? null;
		if ( ! $model || ! Plugin::get( 'frontend' )->is_serving() || ! in_array( $model->object_type, array( 'post', 'term' ), true ) || ! Plugin::versions()->published( $model->object_type, (int) $model->object_id, Plugin::languages()->current() ) ) {
			return $presentation;
		}
		foreach ( self::YOAST_FIELDS as $field => $key ) {
			// Yoast keeps the texts of terms in one option, so they cannot be translated: the
			// title template, which uses the translated name, is better than another language.
			$text          = 'post' === $model->object_type ? get_post_meta( (int) $model->object_id, $key, true ) : '';
			$model->$field = is_string( $text ) && '' !== $text ? $text : null;
		}
		$copy = 'post' === $model->object_type ? Plugin::get( 'frontend' )->translated( (int) $model->object_id ) : null;
		if ( $copy ) {
			$presentation->source        = $copy;
			$presentation->context->post = $copy;
		}
		return $presentation;
	}

	/**
	 * Translates the breadcrumbs, which Yoast reads from its table.
	 *
	 * @param object[] $items Yoast indexables.
	 * @return object[]
	 */
	public function translate_breadcrumbs( $items ) {
		if ( ! is_array( $items ) || ! Plugin::get( 'frontend' )->is_serving() ) {
			return $items;
		}
		foreach ( $items as $item ) {
			$id = (int) ( $item->object_id ?? 0 );
			if ( $id && 'post' === $item->object_type ) {
				$text                   = get_post_meta( $id, '_yoast_wpseo_bctitle', true );
				$item->breadcrumb_title = is_string( $text ) && '' !== $text ? $text : wp_strip_all_tags( get_the_title( $id ), true );
				$item->permalink        = get_permalink( $id );
			} elseif ( $id && 'term' === $item->object_type ) {
				$term = get_term( $id );
				$link = $term instanceof \WP_Term ? get_term_link( $term ) : '';
				if ( is_string( $link ) && '' !== $link ) {
					$item->breadcrumb_title = $term->name;
					$item->permalink        = $link;
				}
			}
		}
		return $items;
	}
}
