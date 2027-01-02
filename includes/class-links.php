<?php
/**
 * Translated permalinks.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Links.
 */
class Links {

	/**
	 * Post contents whose links have not been looked up yet.
	 *
	 * @var string[]
	 */
	private $queue = array();

	/**
	 * Post IDs by site and path, 0 when the path is not a post.
	 *
	 * @var int[]
	 */
	private $ids = array();

	/**
	 * Whether WordPress is looking for a post on behalf of filter_url_to_postid().
	 *
	 * @var bool
	 */
	private $finding = false;

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_filter( 'get_page_uri', array( $this, 'filter_page_uri' ), 10, 2 );
		add_filter( 'post_link', array( $this, 'filter_post_link' ), 10, 2 );
		add_filter( 'post_type_link', array( $this, 'filter_post_link' ), 10, 2 );
		add_filter( 'term_link', array( $this, 'filter_term_link' ), 10, 2 );
		add_filter( 'get_pagenum_link', array( $this, 'filter_pagenum_link' ) );
		add_filter( 'url_to_postid', array( $this, 'filter_url_to_postid' ) );
		add_filter( 'embed_defaults', array( $this, 'filter_embed' ), 10, 2 );
		add_filter( 'wp_unique_post_slug', array( $this, 'filter_post_slug' ), 10, 5 );
		add_filter( 'wp_unique_term_slug', array( $this, 'filter_term_slug' ), 10, 2 );
	}

	/**
	 * Keeps a new original away from an address that already shows a translation.
	 *
	 * @param string $slug   Slug.
	 * @param int    $id     Post ID.
	 * @param string $status Post status.
	 * @param string $type   Post type.
	 * @param int    $parent Parent.
	 * @return string
	 */
	public function filter_post_slug( $slug, $id, $status, $type, $parent ) {
		if ( '' === $slug || ! in_array( $type, Plugin::post_types(), true ) ) {
			return $slug;
		}
		$post = $id ? get_post( $id ) : null;
		if ( $post && $post->post_name === $slug && ! in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			// Public addresses never change by themselves.
			return $slug;
		}
		return Plugin::versions()->is_translated_slug( 'post', $id, $type, $parent, $slug ) ? wp_unique_post_slug( $slug . '-2', $id, $status, $type, $parent ) : $slug;
	}

	/**
	 * The same for categories, tags and other terms.
	 *
	 * @param string $slug Slug.
	 * @param object $term Term being saved.
	 * @return string
	 */
	public function filter_term_slug( $slug, $term ) {
		if ( '' === $slug || empty( $term->taxonomy ) || ! in_array( $term->taxonomy, Plugin::taxonomies(), true ) ) {
			return $slug;
		}
		return Plugin::versions()->is_translated_slug( 'term', (int) ( $term->term_id ?? 0 ), $term->taxonomy, 0, $slug ) ? wp_unique_term_slug( $slug . '-2', $term ) : $slug;
	}

	/**
	 * Lets WordPress recognise the addresses of its own posts in every language, for example to embed them.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public function filter_url_to_postid( $url ) {
		if ( $this->finding || ! is_string( $url ) || preg_match( '~[?&](?:p|page_id|attachment_id)=\d~', $url ) ) {
			return $url;
		}
		$parts = wp_parse_url( $url );
		$host  = ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$urls  = Plugin::get( 'urls' );
		if ( '' === $host || ! $urls->is_own_host( $host ) ) {
			return $url;
		}
		$languages = Plugin::languages();
		$default   = $languages->default_code();
		$code      = $urls->code_from( $host, $parts['path'] ?? '' );
		$code      = '' === $code ? $default : $code;
		if ( $languages->is_default() && $code === $default ) {
			return $url;
		}
		$id = 0;
		if ( $code !== $default && $languages->is_visible( $code ) ) {
			$id = $languages->in(
				$code,
				function () use ( $url, $code ) {
					$key  = $this->path_key( $url );
					$slug = sanitize_title( (string) preg_replace( '~^.*[/|]~s', '', $key ) );
					foreach ( '' === $slug ? array() : Plugin::versions()->posts_by_slug( $code, $slug ) as $id ) {
						if ( $this->path_key( (string) get_permalink( $id ) ) === $key ) {
							return $id;
						}
					}
					return 0;
				}
			);
		}
		if ( ! $id ) {
			$this->finding = true;
			try {
				$id = $languages->in(
					$default,
					static function () use ( $url, $urls, $default ) {
						return url_to_postid( $urls->convert( $url, $default ) );
					}
				);
			} finally {
				$this->finding = false;
			}
		}
		return $id ? home_url( '/?p=' . $id ) : $url;
	}

	/**
	 * WordPress stores finished embeds under a name made from these values. Embeds of the
	 * site itself are different in every language.
	 *
	 * @param array  $defaults Width and height.
	 * @param string $url      Address.
	 * @return array
	 */
	public function filter_embed( $defaults, $url = '' ) {
		$parts = Plugin::languages()->is_default() ? null : wp_parse_url( (string) $url );
		if ( ! empty( $parts['host'] ) && Plugin::get( 'urls' )->is_own_host( $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) ) ) {
			$defaults['liberonda_translate'] = Plugin::languages()->current();
		}
		return $defaults;
	}

	/**
	 * Translated slug of an object in the current language, or an empty string.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @return string
	 */
	public function slug( $type, $id ) {
		return Plugin::versions()->slug( $type, $id, Plugin::languages()->current() );
	}

	/**
	 * Pages that are linked from almost every page, so that they are loaded together.
	 *
	 * @return int[]
	 */
	private static function known_pages() {
		$options = wp_load_alloptions();
		$ids     = array();
		foreach ( array( 'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy', 'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'woocommerce_terms_page_id' ) as $name ) {
			$ids[] = (int) ( $options[ $name ] ?? 0 );
		}
		return array_values( array_filter( $ids ) );
	}

	/**
	 * Path of a page or hierarchical post.
	 *
	 * @param string   $uri  Path.
	 * @param \WP_Post $page Page.
	 * @return string
	 */
	public function filter_page_uri( $uri, $page ) {
		if ( Plugin::languages()->is_default() || ! $page instanceof \WP_Post ) {
			return $uri;
		}
		// Plugins use page paths to register post types and rewrite rules, which are shared by all languages.
		if ( ! did_action( 'wp_loaded' ) || Plugin::get( 'urls' )->is_raw() ) {
			return $uri;
		}
		$parts = array();
		$chain = array_merge( array( $page->ID ), get_post_ancestors( $page ) );
		Plugin::versions()->prime_slugs( 'post', 'page' === $page->post_type ? array_merge( $chain, self::known_pages() ) : $chain, Plugin::languages()->current() );
		foreach ( $chain as $id ) {
			$slug = $this->slug( 'post', $id );
			$post = get_post( $id );
			if ( $post && $post->post_name ) {
				array_unshift( $parts, $slug ? $slug : $post->post_name );
			}
		}
		return implode( '/', $parts );
	}

	/**
	 * Link of a post or custom post type.
	 *
	 * @param string   $link Link.
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public function filter_post_link( $link, $post ) {
		if ( Plugin::languages()->is_default() || ! $post instanceof \WP_Post || false !== strpos( $link, '?' ) ) {
			return $link;
		}
		$map  = array();
		$slug = is_post_type_hierarchical( $post->post_type ) ? '' : $this->slug( 'post', $post->ID );
		if ( $slug ) {
			$map[ $post->post_name ] = $slug;
		}
		// Permalinks can include terms: /%category%/%postname%/, /shop/%product_cat%/.
		global $wp_rewrite;
		$structure = 'post' === $post->post_type ? get_option( 'permalink_structure' ) : $wp_rewrite->get_extra_permastruct( $post->post_type );
		if ( is_string( $structure ) && preg_match_all( '/%([a-z0-9_-]+)%/i', $structure, $tags ) ) {
			foreach ( $tags[1] as $taxonomy ) {
				if ( ! taxonomy_exists( $taxonomy ) ) {
					continue;
				}
				foreach ( (array) get_the_terms( $post->ID, $taxonomy ) as $term ) {
					if ( $term instanceof \WP_Term ) {
						$map += $this->term_map( $term );
					}
				}
			}
		}
		return $map ? $this->replace( $link, $map ) : $link;
	}

	/**
	 * Link of a term.
	 *
	 * @param string   $link Link.
	 * @param \WP_Term $term Term.
	 * @return string
	 */
	public function filter_term_link( $link, $term ) {
		if ( Plugin::languages()->is_default() || false !== strpos( $link, '?' ) ) {
			return $link;
		}
		$map = $this->term_map( $term );
		return $map ? $this->replace( $link, $map ) : $link;
	}

	/**
	 * Original and translated slugs of a term and its ancestors.
	 *
	 * @param \WP_Term $term Term.
	 * @return string[]
	 */
	private function term_map( $term ) {
		return Plugin::get( 'frontend' )->without_names(
			function () use ( $term ) {
				$map   = array();
				$chain = array_merge( array( $term->term_id ), is_taxonomy_hierarchical( $term->taxonomy ) ? get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) : array() );
				Plugin::versions()->prime_slugs( 'term', $chain, Plugin::languages()->current() );
				foreach ( $chain as $id ) {
					$slug = $this->slug( 'term', $id );
					$item = $slug ? get_term( $id, $term->taxonomy ) : null;
					if ( $item instanceof \WP_Term ) {
						$map[ $item->slug ] = $slug;
					}
				}
				return $map;
			}
		);
	}

	/**
	 * Replaces whole path segments, starting from the end.
	 *
	 * @param string   $link Link.
	 * @param string[] $map  Replacements.
	 * @return string
	 */
	private function replace( $link, array $map ) {
		$base = untrailingslashit( home_url() );
		if ( 0 !== strpos( $link, $base . '/' ) ) {
			return $link;
		}
		$parts = explode( '/', substr( $link, strlen( $base ) + 1 ) );
		for ( $i = count( $parts ) - 1; $i >= 0; $i-- ) {
			foreach ( $map as $from => $to ) {
				if ( '' !== $parts[ $i ] && strtolower( rawurldecode( $parts[ $i ] ) ) === strtolower( rawurldecode( $from ) ) ) {
					$parts[ $i ] = $to;
					unset( $map[ $from ] );
					break;
				}
			}
		}
		return $base . '/' . implode( '/', $parts );
	}

	/**
	 * With /index.php/ permalinks, WordPress adds index.php to a home URL that already has it.
	 *
	 * @param string $link Link of a page of results.
	 * @return string
	 */
	public function filter_pagenum_link( $link ) {
		return preg_replace( '~(/index\.php(?:/[^/?]+)?)/index\.php/~', '$1/', $link );
	}

	/**
	 * URL of the page being viewed, in another language.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	public function current_in( $code ) {
		return Plugin::get( 'frontend' )->without_names(
			function () use ( $code ) {
				return Plugin::languages()->in(
					$code,
					function () use ( $code ) {
						return $this->current_url( $code );
					}
				);
			}
		);
	}

	/**
	 * URL of the page being viewed, in a language that is already current.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	private function current_url( $code ) {
		$object = get_queried_object();
		$url    = '';
		if ( is_front_page() && ! is_paged() ) {
			$url = home_url( '/' );
		} elseif ( is_singular() && $object instanceof \WP_Post ) {
			$url  = (string) get_permalink( $object->ID );
			$page = (int) get_query_var( 'page' );
			if ( $page > 1 ) {
				$url = get_option( 'permalink_structure' ) ? trailingslashit( $url ) . user_trailingslashit( $page ) : add_query_arg( 'page', $page, $url );
			}
		} elseif ( ( is_category() || is_tag() || is_tax() ) && $object instanceof \WP_Term ) {
			$url = get_term_link( $object->term_id, $object->taxonomy );
			$url = is_string( $url ) ? $this->paged( $url ) : '';
		} elseif ( is_post_type_archive() && ! is_search() && ! is_date() ) {
			$type = get_query_var( 'post_type' );
			$url  = $this->paged( (string) get_post_type_archive_link( is_array( $type ) ? (string) reset( $type ) : $type ) );
		} elseif ( is_home() && $object instanceof \WP_Post ) {
			$url = $this->paged( (string) get_permalink( $object->ID ) );
		} elseif ( is_404() ) {
			$url = home_url( '/' );
		}
		if ( ! $url ) {
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$url = Plugin::get( 'urls' )->convert( '' === $uri ? $this->root() : $uri, $code );
			if ( '/' === $url[0] ) {
				$parts = wp_parse_url( home_url() );
				$url   = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $url;
			}
		}
		return $url;
	}

	/**
	 * Path of the site, for programs that run without a request.
	 *
	 * @return string
	 */
	private function root() {
		return trailingslashit( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ) );
	}

	/**
	 * Keeps the page number of an archive.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function paged( $url ) {
		global $wp_rewrite;
		$page = (int) get_query_var( 'paged' );
		if ( '' !== $url && $page > 1 && ! get_option( 'permalink_structure' ) ) {
			return add_query_arg( 'paged', $page, $url );
		}
		return '' !== $url && $page > 1 ? trailingslashit( $url ) . user_trailingslashit( $wp_rewrite->pagination_base . '/' . $page, 'paged' ) : $url;
	}

	/**
	 * Converts an internal link found in content to the current language.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public function localize( $url ) {
		static $done = array();
		$languages   = Plugin::languages();
		$code        = $languages->current();
		$key         = get_current_blog_id() . $code . '|' . $url;
		if ( isset( $done[ $key ] ) ) {
			return $done[ $key ];
		}
		$done[ $key ] = $url;
		if ( $languages->is_default() || '' === $url || '#' === $url[0] || '?' === $url[0] ) {
			return $url;
		}
		$urls  = Plugin::get( 'urls' );
		$parts = $this->original_parts( $url );
		if ( ! $parts ) {
			return $url;
		}
		if ( '' === ( $parts['path'] ?? '' ) ) {
			// /it would cost a redirect to /it/.
			$url = preg_replace( '~^([^?#]*)~', '$1/', $url );
		}
		$new = $urls->convert( $url, $code );
		if ( $new === $url || preg_match( '~\.[a-z0-9]{2,5}$~i', $parts['path'] ?? '' ) ) {
			return $url;
		}
		$id = $this->post_id( $url );
		if ( $id ) {
			$query = trim( (string) preg_replace( '~(?:^|&)(?:p|page_id)=\d+~', '', $parts['query'] ?? '' ), '&' );
			$new   = get_permalink( $id ) . ( '' !== $query ? '?' . $query : '' ) . ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
		}
		$done[ $key ] = $new;
		return $new;
	}

	/**
	 * Parts of a URL that leads to this site in the default language.
	 *
	 * @param string $url URL.
	 * @return array|null Null for any other URL.
	 */
	private function original_parts( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ( isset( $parts['scheme'] ) && 0 !== strpos( $parts['scheme'], 'http' ) ) ) {
			return null;
		}
		$urls = Plugin::get( 'urls' );
		$host = ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$own  = '' === $host || $urls->is_own_host( $host );
		return $own && in_array( $urls->code_from( $host, $parts['path'] ?? '' ), array( '', Plugin::languages()->default_code() ), true ) ? $parts : null;
	}

	/**
	 * Remembers content that may be displayed. Its links are looked up together with the
	 * first one that is needed, so a list of posts costs the same as one.
	 *
	 * @param string $html HTML.
	 */
	public function queue( $html ) {
		if ( false !== stripos( $html, 'href=' ) ) {
			$this->queue[] = $html;
		}
	}

	/**
	 * Post an internal URL points to.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	private function post_id( $url ) {
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$id = $query['p'] ?? ( $query['page_id'] ?? '' );
		if ( is_string( $id ) && ctype_digit( $id ) ) {
			return 'publish' === get_post_status( (int) $id ) ? (int) $id : 0;
		}
		$key = $this->path_key( $url );
		if ( ! isset( $this->ids[ $key ] ) ) {
			preg_match_all( '~href=["\']([^"\']+)~i', implode( "\n", $this->queue ), $m );
			$this->queue = array();
			// Links that already have a language and files need no search.
			$others = array_filter(
				array_unique( array_map( 'html_entity_decode', $m[1] ) ),
				function ( $link ) {
					return ! preg_match( '~^[#?]|\.[a-z0-9]{2,5}(?:[?#]|$)~i', $link ) && $this->original_parts( $link );
				}
			);
			$this->look_up( array_merge( array( $url ), $others ) );
		}
		return $this->ids[ $key ] ?? 0;
	}

	/**
	 * Site and path of a URL, without home folder and language.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function path_key( $url ) {
		$parts = Plugin::get( 'urls' )->split( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		return get_current_blog_id() . '|' . ( $parts ? strtolower( trim( rawurldecode( $parts[2] ), '/' ) ) : '' );
	}

	/**
	 * Adds the ancestors of posts, one query for each level: their slugs are part of the address.
	 *
	 * @param int[] $ids Post IDs, already in the cache.
	 * @return int[]
	 */
	private function with_ancestors( array $ids ) {
		$all   = array_map( 'intval', $ids );
		$level = $all;
		while ( $level ) {
			$above = array();
			foreach ( $level as $id ) {
				$post = get_post( $id );
				if ( $post && $post->post_parent && is_post_type_hierarchical( $post->post_type ) ) {
					$above[] = (int) $post->post_parent;
				}
			}
			$level = array_values( array_diff( array_unique( $above ), $all ) );
			if ( $level ) {
				_prime_post_caches( $level, false, false );
				$all = array_merge( $all, $level );
			}
		}
		return $all;
	}

	/**
	 * Finds the posts of several URLs with a fixed number of queries.
	 *
	 * @param string[] $urls URLs. Those of other sites are ignored.
	 */
	public function look_up( array $urls ) {
		global $wpdb;
		$slugs = array();
		foreach ( $urls as $url ) {
			$host = strtolower( (string) preg_replace( '~^(?:(?:https?:)?//([^/?#]+))?.*$~is', '$1', $url ) );
			$key  = $this->path_key( $url );
			if ( isset( $this->ids[ $key ] ) || ( '' !== $host && ! Plugin::get( 'urls' )->is_own_host( $host ) ) ) {
				continue;
			}
			$this->ids[ $key ] = 0;
			$slug              = sanitize_title( (string) preg_replace( '~^.*[/|]~s', '', $key ) );
			if ( '' !== $slug ) {
				$slugs[ $slug ] = $slug;
			}
		}
		if ( ! $slugs ) {
			return;
		}
		$structure = (string) get_option( 'permalink_structure' );
		$types     = array_diff( array_values( get_post_types( array( 'public' => true ) ) ), array( 'attachment' ) );
		$numbers   = false !== strpos( $structure, '%post_id%' ) ? array_filter( $slugs, 'ctype_digit' ) : array();
		$holders   = static function ( $values, $holder ) {
			return implode( ',', array_fill( 0, count( $values ), $holder ) );
		};
		// phpcs:disable WordPress.DB
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN (" . $holders( $types, '%s' ) . ') AND ( post_name IN (' . $holders( $slugs, '%s' ) . ')' . ( $numbers ? ' OR ID IN (' . $holders( $numbers, '%d' ) . ')' : '' ) . ' )',
				array_merge( array_values( $types ), array_values( $slugs ), array_values( $numbers ) )
			)
		);
		// phpcs:enable
		if ( ! $found ) {
			return;
		}
		$with_terms = false !== strpos( $structure, '%category%' );
		_prime_post_caches( $found, $with_terms, false );
		$all = $this->with_ancestors( $found );
		Plugin::versions()->prime_slugs( 'post', $all, Plugin::languages()->current() );
		Plugin::languages()->in(
			Plugin::languages()->default_code(),
			function () use ( $found ) {
				foreach ( $found as $id ) {
					$key = $this->path_key( (string) get_permalink( (int) $id ) );
					if ( isset( $this->ids[ $key ] ) ) {
						$this->ids[ $key ] = (int) $id;
					}
				}
			}
		);
	}
}
