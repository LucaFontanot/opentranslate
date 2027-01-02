<?php
/**
 * Serves published versions to visitors.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Frontend.
 */
class Frontend {

	/**
	 * Terms whose versions were already loaded, by language and ID.
	 *
	 * @var bool[]
	 */
	private $loaded_terms = array();

	/**
	 * Term being saved, as stored before.
	 *
	 * @var \WP_Term|null
	 */
	private $saving = null;

	/**
	 * How many times without_names() is running.
	 *
	 * @var int
	 */
	private $paused = 0;

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_filter( 'the_posts', array( $this, 'filter_posts' ), 5 );
		add_action( 'the_post', array( $this, 'filter_post' ), 5 );
		add_action( 'wp', array( $this, 'filter_queried_object' ), 5 );
		add_filter( 'the_title', array( $this, 'filter_title' ), 5, 2 );
		add_filter( 'single_post_title', array( $this, 'filter_single_title' ), 5, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'filter_excerpt' ), 5, 2 );
		add_filter( 'the_content', array( $this, 'filter_content' ), 1 );
		add_filter( 'get_calendar_args', array( $this, 'filter_calendar' ) );
		add_filter( 'widget_display_callback', array( $this, 'refresh_calendar' ), 10, 2 );
		add_filter( 'get_term', array( $this, 'filter_term' ), 5 );
		add_filter( 'wp_update_term_data', array( $this, 'keep_term_name' ), 5, 3 );
		add_action( 'edited_term_taxonomy', array( $this, 'keep_term_description' ), 5 );
		add_filter( 'terms_pre_query', array( $this, 'watch_terms' ), 5, 2 );
		add_filter( 'the_content', array( $this, 'filter_links' ), 50 );
		add_filter( 'render_block_core/navigation', array( $this, 'filter_links' ), 50 );
		add_filter( 'render_block_core/button', array( $this, 'filter_links' ), 50 );
		foreach ( array( 'site-title', 'site-logo', 'home-link' ) as $block ) {
			add_filter( "render_block_core/$block", array( $this, 'filter_home_link' ), 50 );
		}
		add_filter( 'wp_setup_nav_menu_item', array( $this, 'filter_menu_item' ), 20 );
		add_filter( 'wp_get_nav_menu_items', array( $this, 'filter_menu_items' ), 5 );
		add_filter( 'posts_search', array( $this, 'filter_search' ), 20, 2 );
		add_filter( 'pre_render_block', array( $this, 'render_synced_pattern' ), 10, 2 );
		add_filter( 'body_class', array( $this, 'filter_body_class' ) );
		foreach ( array( 'post', 'term' ) as $type ) {
			add_filter(
				"get_{$type}_metadata",
				function ( $value, $id, $key, $single ) use ( $type ) {
					return $this->filter_meta( $value, $type, $id, $key, $single );
				},
				5,
				4
			);
			add_filter(
				"update_{$type}_metadata_cache",
				function ( $check, $ids ) use ( $type ) {
					$this->prime( $type, $ids );
					return $check;
				},
				5,
				2
			);
		}
	}

	/**
	 * Whether versions must be served now.
	 *
	 * @return bool
	 */
	public function is_serving() {
		if ( Plugin::languages()->is_default() || Plugin::get( 'editing' )->is_raw() ) {
			return false;
		}
		if ( ! Plugin::languages()->is_visible( Plugin::languages()->current() ) ) {
			return false;
		}
		// Writes made through a prefixed REST URL must see the original.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : 'get';
		return ! ( defined( 'REST_REQUEST' ) && REST_REQUEST && ! in_array( $method, array( 'get', 'head' ), true ) && isset( $_SERVER['REQUEST_URI'] ) && false !== strpos( rawurldecode( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ), '/wp/v2/' ) );
	}

	/**
	 * Runs code that reads terms only for their slugs, without loading their names.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	public function without_names( callable $callback ) {
		++$this->paused;
		try {
			return $callback();
		} finally {
			--$this->paused;
		}
	}

	/**
	 * Whether a post can have versions. Menus, global styles and the like never do.
	 *
	 * @param int|\WP_Post $post Post or ID.
	 * @return bool True as well when the post is not in memory.
	 */
	private function is_translatable( $post ) {
		$post = $post instanceof \WP_Post ? $post : wp_cache_get( (int) $post, 'posts' );
		return ! isset( $post->post_type ) || in_array( $post->post_type, Plugin::post_types(), true );
	}

	/**
	 * Loads the versions of a list at once. WordPress loads the meta of every list this way,
	 * including those that skip query filters, such as get_posts() and get_pages().
	 *
	 * @param string $type "post" or "term".
	 * @param int[]  $ids  Object IDs.
	 */
	private function prime( $type, $ids ) {
		if ( count( (array) $ids ) > 1 && $this->is_serving() ) {
			$ids = 'post' === $type ? array_filter( (array) $ids, array( $this, 'is_translatable' ) ) : (array) $ids;
			Plugin::versions()->prime( $type, $ids, Plugin::languages()->current() );
		}
	}

	/**
	 * Swaps the text of a post object.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool Whether something changed.
	 */
	public function apply( $post ) {
		$version = $this->is_translatable( $post ) ? Plugin::versions()->published( 'post', $post->ID, Plugin::languages()->current() ) : null;
		if ( ! $version ) {
			return false;
		}
		// Versions are sanitised when they are saved, by what their author may write (Linked::is_trusted()),
		// as WordPress does with posts. Titles and excerpts are short texts and are filtered again here.
		// The content is not: this runs before blocks, shortcodes and embeds, and wp_kses_post() would
		// remove the frames and scripts that an administrator is allowed to put in a page.
		if ( '' !== $version->title ) {
			$post->post_title = wp_kses_post( $version->title );
		}
		if ( '' !== $version->content ) {
			$post->post_content = $version->content;
		}
		if ( '' !== $version->excerpt ) {
			$post->post_excerpt = wp_kses_post( $version->excerpt );
		}
		return true;
	}

	/**
	 * Post queries.
	 *
	 * @param \WP_Post[] $posts Posts.
	 * @return \WP_Post[]
	 */
	public function filter_posts( $posts ) {
		if ( ! $posts || ! $this->is_serving() ) {
			return $posts;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && $this->is_translatable( $post ) ) {
				$ids[] = $post->ID;
			}
		}
		Plugin::versions()->prime( 'post', $ids, Plugin::languages()->current() );
		foreach ( $posts as $i => $post ) {
			if ( $post instanceof \WP_Post ) {
				// WordPress stores these objects in its cache as originals, so only copies can change.
				$posts[ $i ] = clone $post;
				$this->apply( $posts[ $i ] );
				Plugin::get( 'links' )->queue( $posts[ $i ]->post_content );
			}
		}
		return $posts;
	}

	/**
	 * Posts set up without a filtered query, for example get_posts() followed by setup_postdata().
	 *
	 * @param \WP_Post $post Post.
	 */
	public function filter_post( $post ) {
		if ( ! $post instanceof \WP_Post || ! $this->is_serving() ) {
			return;
		}
		$copy = clone $post;
		if ( ! $this->apply( $copy ) ) {
			return;
		}
		// Templates read the global post. The object of the caller could be saved later, so it stays as it is.
		if ( ( $GLOBALS['post'] ?? null ) === $post ) {
			$GLOBALS['post'] = $copy; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Only its text differs.
		}
		if ( $copy->post_content !== $post->post_content ) {
			$content = str_replace( array( "\n<!--nextpage-->\n", "\n<!--nextpage-->", "<!--nextpage-->\n" ), '<!--nextpage-->', $copy->post_content );
			$content = preg_replace( '/<!--\s+\/?wp:nextpage\s+-->/', '', $content );
			$pages   = explode( '<!--nextpage-->', 0 === strpos( $content, '<!--nextpage-->' ) ? substr( $content, 15 ) : $content );
			// phpcs:disable WordPress.WP.GlobalVariablesOverride -- Same values setup_postdata() computes.
			$GLOBALS['pages']     = $pages;
			$GLOBALS['numpages']  = count( $pages );
			$GLOBALS['multipage'] = count( $pages ) > 1 ? 1 : 0;
			// phpcs:enable
		}
	}

	/**
	 * The queried object can be a different instance from the one in the loop.
	 */
	public function filter_queried_object() {
		global $wp_query;
		if ( $this->is_serving() && isset( $wp_query->queried_object ) && $wp_query->queried_object instanceof \WP_Post ) {
			$wp_query->queried_object = clone $wp_query->queried_object;
			$this->apply( $wp_query->queried_object );
		}
	}

	/**
	 * Titles requested by ID.
	 *
	 * @param string          $title Title.
	 * @param int|string|null $id    Post ID.
	 * @return string
	 */
	public function filter_title( $title, $id = 0 ) {
		$id = $id instanceof \WP_Post ? $id->ID : (int) $id;
		if ( ! $id || ! $this->is_serving() || ! $this->is_translatable( $id ) ) {
			return $title;
		}
		$version = Plugin::versions()->published( 'post', $id, Plugin::languages()->current() );
		return $version && '' !== $version->title ? wp_kses_post( $version->title ) : $title;
	}

	/**
	 * Document title of a single post.
	 *
	 * @param string   $title Title.
	 * @param \WP_Post $post  Post.
	 * @return string
	 */
	public function filter_single_title( $title, $post ) {
		return $post instanceof \WP_Post ? $this->filter_title( $title, $post->ID ) : $title;
	}

	/**
	 * A copy of a post in the current language. The original object is never touched, because
	 * WordPress may hold it in its cache.
	 *
	 * @param int|object|null $post Post or ID.
	 * @return \WP_Post|null Null if there is nothing to translate.
	 */
	public function translated( $post ) {
		$post = is_object( $post ) ? ( $post->ID ?? 0 ) : (int) $post;
		$post = $post && $this->is_serving() ? get_post( $post ) : null;
		if ( ! $post ) {
			return null;
		}
		$copy = clone $post;
		return $this->apply( $copy ) ? $copy : null;
	}

	/**
	 * Excerpts requested by ID, as the blocks of WordPress do.
	 *
	 * @param string   $excerpt Excerpt.
	 * @param \WP_Post $post    Post.
	 * @return string
	 */
	public function filter_excerpt( $excerpt, $post = null ) {
		$copy = $this->translated( $post );
		if ( ! $copy ) {
			return $excerpt;
		}
		return '' !== $copy->post_excerpt ? $copy->post_excerpt : wp_trim_excerpt( '', $copy );
	}

	/**
	 * Content that was read from a post without a query, as the REST API does for one post.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public function filter_content( $content ) {
		$post = $GLOBALS['post'] ?? null;
		$copy = $post instanceof \WP_Post && '' !== $content ? $this->translated( $post ) : null;
		return $copy && get_post( $post->ID )->post_content === $content ? $copy->post_content : $content;
	}

	/**
	 * WordPress keeps the finished calendar, with its links, under a name made from these arguments.
	 *
	 * @param array $args Arguments.
	 * @return array
	 */
	public function filter_calendar( $args ) {
		return Plugin::languages()->is_default() ? $args : (array) $args + array( 'liberonda_translate' => Plugin::languages()->current() );
	}

	/**
	 * Before WordPress 6.8 the calendar has no arguments, so the stored one is dropped instead.
	 *
	 * @param mixed  $value  Returned as it is.
	 * @param object $widget Widget about to be displayed.
	 * @return mixed
	 */
	public function refresh_calendar( $value, $widget = null ) {
		if ( $widget instanceof \WP_Widget_Calendar && ! is_wp_version_compatible( '6.8' ) && count( Plugin::languages()->all() ) > 1 ) {
			wp_cache_delete( 'get_calendar', 'calendar' );
		}
		return $value;
	}

	/**
	 * Term name and description. The slug stays the original: code relies on it.
	 *
	 * @param \WP_Term $term Term.
	 * @return \WP_Term
	 */
	public function filter_term( $term ) {
		if ( $this->paused || ! $term instanceof \WP_Term || ! $this->is_serving() || ! in_array( $term->taxonomy, Plugin::taxonomies(), true ) ) {
			return $term;
		}
		$this->prime_term_list( $term->term_id );
		$version = Plugin::versions()->published( 'term', $term->term_id, Plugin::languages()->current() );
		if ( $version ) {
			$term = clone $term;
			if ( '' !== $version->title ) {
				$term->name = wp_kses_post( $version->title );
			}
			if ( '' !== $version->content ) {
				$term->description = wp_kses_post( $version->content );
			}
		}
		return $term;
	}

	/**
	 * Wp_update_term() completes missing fields with what get_term() returns. In a second
	 * language that is the translation, which must not replace the original.
	 *
	 * @param array  $data     Columns to save.
	 * @param int    $id       Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return array
	 */
	public function keep_term_name( $data, $id, $taxonomy ) {
		$this->saving = null;
		$version      = $this->is_serving() ? Plugin::versions()->published( 'term', $id, Plugin::languages()->current() ) : null;
		$stored       = $version ? \WP_Term::get_instance( $id, $taxonomy ) : null;
		if ( $stored instanceof \WP_Term ) {
			$this->saving = $stored;
			if ( wp_kses_post( $version->title ) === $data['name'] ) {
				$data['name'] = $stored->name;
			}
		}
		return $data;
	}

	/**
	 * The same for the description, which WordPress saves without a filter.
	 *
	 * @param int $tt_id Term taxonomy ID.
	 */
	public function keep_term_description( $tt_id ) {
		global $wpdb;
		$stored       = $this->saving;
		$this->saving = null;
		if ( ! $stored || (int) $stored->term_taxonomy_id !== (int) $tt_id ) {
			return;
		}
		$version = Plugin::versions()->published( 'term', $stored->term_id, Plugin::languages()->current() );
		if ( $version && '' !== $version->content ) {
			$where = array(
				'term_taxonomy_id' => $tt_id,
				'description'      => wp_kses_post( $version->content ),
			);
			$wpdb->update( $wpdb->term_taxonomy, array( 'description' => $stored->description ), $where ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Loads the versions of a whole term list. WordPress has no hook for it: it reads the terms
	 * one by one right after the query, so the rest of the list is still in the last result.
	 *
	 * @param int $id Term being read.
	 */
	private function prime_term_list( $id ) {
		$lang = Plugin::languages()->current();
		$rows = $GLOBALS['wpdb']->last_result;
		if ( isset( $this->loaded_terms[ "$lang:$id" ] ) || ! is_array( $rows ) || ! isset( $rows[1]->term_id ) ) {
			return;
		}
		$ids = wp_list_pluck( $rows, 'term_id' );
		$this->prime( 'term', $ids );
		foreach ( $ids as $term_id ) {
			$this->loaded_terms[ "$lang:$term_id" ] = true;
		}
	}

	/**
	 * Loads the versions of all terms of a post list at once, before they are read one by one.
	 *
	 * @param array|null     $terms Terms.
	 * @param \WP_Term_Query $query Query.
	 * @return array|null
	 */
	public function watch_terms( $terms, $query ) {
		if ( null === $terms && $this->is_serving() && ! empty( $query->query_vars['include'] ) ) {
			Plugin::versions()->prime( 'term', wp_parse_id_list( $query->query_vars['include'] ), Plugin::languages()->current() );
		}
		return $terms;
	}

	/**
	 * Translated meta.
	 *
	 * @param mixed  $value  Value from other filters.
	 * @param string $type   Object type.
	 * @param int    $id     Object ID.
	 * @param string $key    Meta key.
	 * @param bool   $single Whether one value is wanted.
	 * @return mixed
	 */
	private function filter_meta( $value, $type, $id, $key, $single ) {
		$versions = Plugin::versions();
		if ( null !== $value || '' === (string) $key || ! $versions->is_translatable_meta( $key ) || ! $this->is_serving() ) {
			return $value;
		}
		$lang = Plugin::languages()->current();
		if ( ( 'post' === $type && ! $this->is_translatable( $id ) ) || ! $versions->published( $type, $id, $lang ) ) {
			return $value;
		}
		$meta = $versions->meta( $type, $id, $lang );
		if ( ! array_key_exists( $key, $meta ) || '' === $meta[ $key ] ) {
			return $value;
		}
		// Array values must be wrapped even for single reads: core takes element 0.
		return $single && ! is_array( $meta[ $key ] ) ? $meta[ $key ] : array( $meta[ $key ] );
	}

	/**
	 * Points internal links to the current language.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public function filter_links( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, 'href=' ) || ! $this->is_serving() || ! Plugin::setting( 'localize_links' ) ) {
			return $html;
		}
		$tags  = new \WP_HTML_Tag_Processor( $html );
		$links = Plugin::get( 'links' );
		$links->queue( $html );
		while ( $tags->next_tag( 'a' ) ) {
			$href = $tags->get_attribute( 'href' );
			// The switcher already points where it should.
			if ( is_string( $href ) && null === $tags->get_attribute( 'hreflang' ) ) {
				$new = $links->localize( $href );
				if ( $new !== $href ) {
					$tags->set_attribute( 'href', $new );
				}
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Blocks print home_url() without its final slash: /it would cost a redirect to /it/.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public function filter_home_link( $html ) {
		$home = home_url();
		return wp_parse_url( $home, PHP_URL_PATH ) ? str_replace( 'href="' . esc_url( $home ) . '"', 'href="' . esc_url( home_url( '/' ) ) . '"', $html ) : $html;
	}

	/**
	 * Menu items.
	 *
	 * @param object $item Item.
	 * @return object
	 */
	public function filter_menu_item( $item ) {
		if ( ! is_object( $item ) || ! $this->is_serving() ) {
			return $item;
		}
		$strings = Plugin::get( 'strings' );
		foreach ( array( 'title', 'attr_title', 'description' ) as $field ) {
			if ( ! empty( $item->$field ) ) {
				$item->$field = $strings->get( $item->$field, 'menu' );
			}
		}
		return $item;
	}

	/**
	 * Addresses typed by hand in a menu.
	 *
	 * @param object[] $items Items.
	 * @return object[]
	 */
	public function filter_menu_items( $items ) {
		if ( ! is_array( $items ) || ! $this->is_serving() ) {
			return $items;
		}
		$links  = Plugin::get( 'links' );
		$custom = array_filter(
			$items,
			static function ( $item ) {
				return 'custom' === ( $item->type ?? '' ) && ! empty( $item->url );
			}
		);
		$links->look_up( wp_list_pluck( $custom, 'url' ) );
		foreach ( $custom as $item ) {
			$item->url = $links->localize( $item->url );
		}
		return $items;
	}

	/**
	 * Searches translated text, falling back to the original for untranslated posts.
	 *
	 * @param string    $search SQL.
	 * @param \WP_Query $query  Query.
	 * @return string
	 */
	public function filter_search( $search, $query ) {
		global $wpdb;
		$terms = $query->get( 'search_terms' );
		if ( '' === $search || ! $terms || ! $this->is_serving() ) {
			return $search;
		}
		$own = array();
		foreach ( (array) $terms as $term ) {
			$not = '-' === $term[0] && strlen( $term ) > 1;
			if ( $not ) {
				continue;
			}
			$like  = '%' . $wpdb->esc_like( $term ) . '%';
			$own[] = $wpdb->prepare( '( otv.title LIKE %s OR otv.content LIKE %s OR otv.excerpt LIKE %s )', $like, $like, $like );
		}
		if ( ! $own ) {
			return $search;
		}
		$guard = is_user_logged_in() ? '' : " AND {$wpdb->posts}.post_password = ''";
		$match = $wpdb->prepare( 'SELECT ( ' . implode( ' AND ', $own ) . "$guard ) FROM %i otv WHERE otv.object_type = 'post' AND otv.object_id = {$wpdb->posts}.ID AND otv.lang = %s AND otv.status = 'publish'", Install::table( 'versions' ), Plugin::languages()->current() ); // phpcs:ignore WordPress.DB -- Prepared above.
		$inner = preg_replace( '/^\s*AND\s+/i', '', $search );
		// One look at the version of each post. The original is searched only when there is none.
		return " AND COALESCE( ( $match ), ( $inner ) ) ";
	}

	/**
	 * Synced patterns are read by WordPress without any filter.
	 *
	 * @param string|null $html  Output.
	 * @param array       $block Block.
	 * @return string|null
	 */
	public function render_synced_pattern( $html, $block ) {
		static $running = array();
		if ( 'core/calendar' === ( $block['blockName'] ?? '' ) && ! is_wp_version_compatible( '6.8' ) ) {
			wp_cache_delete( 'get_calendar', 'calendar' );
		}
		$id = (int) ( $block['attrs']['ref'] ?? 0 );
		if ( null !== $html || 'core/block' !== ( $block['blockName'] ?? '' ) || ! $id || ! empty( $block['attrs']['content'] ) || isset( $running[ $id ] ) || ! $this->is_serving() || ! $this->is_public_pattern( $id ) ) {
			return $html;
		}
		$version = Plugin::versions()->published( 'post', $id, Plugin::languages()->current() );
		if ( ! $version || '' === $version->content ) {
			return $html;
		}
		$running[ $id ] = true;
		$html           = do_blocks( $version->content );
		unset( $running[ $id ] );
		return $html;
	}

	/**
	 * The same conditions WordPress applies before it renders a synced pattern.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private function is_public_pattern( $id ) {
		$post = get_post( $id );
		return $post && 'wp_block' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password;
	}

	/**
	 * Adds the language to the body classes.
	 *
	 * @param string[] $classes Classes.
	 * @return string[]
	 */
	public function filter_body_class( $classes ) {
		$classes[] = 'lang-' . sanitize_html_class( Plugin::languages()->current() );
		return $classes;
	}
}
