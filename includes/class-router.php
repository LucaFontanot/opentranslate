<?php
/**
 * Maps translated slugs to the original ones while WordPress parses a request.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Router.
 */
class Router {

	/**
	 * Server variables to restore after parsing.
	 *
	 * @var string[]
	 */
	private $server = array();

	/**
	 * Address this request should have used, when its language prefix is missing or not needed.
	 *
	 * @var string
	 */
	private $moved = '';

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_filter( 'do_parse_request', array( $this, 'before_parse' ), PHP_INT_MAX );
		add_filter( 'request', array( $this, 'filter_request' ), 1 );
		add_action( 'parse_request', array( $this, 'after_parse' ), 0 );
		add_action( 'template_redirect', array( $this, 'guard_hidden' ), 0 );
		add_action( 'template_redirect', array( $this, 'redirect_moved' ), 1 );
		add_action( 'template_redirect', array( $this, 'redirect_original_slug' ), 9 );
	}

	/**
	 * Shows WordPress the original address while it matches rules: no language, and original
	 * page slugs. It checks page paths at that point, before any filter could help.
	 *
	 * @param bool $parse Whether to parse.
	 * @return bool
	 */
	public function before_parse( $parse ) {
		if ( ! $parse || empty( $_SERVER['REQUEST_URI'] ) || ! get_option( 'permalink_structure' ) ) {
			return $parse;
		}
		$urls  = Plugin::get( 'urls' );
		$uri   = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim.
		$path  = (string) preg_replace( '~\?.*$~s', '', $uri );
		$query = (string) substr( $uri, strlen( $path ) );
		$parts = $urls->split( $path );
		if ( ! $parts ) {
			return $parse;
		}
		list( $base, $code, $rest ) = $parts;
		if ( Plugin::languages()->is_default() ) {
			$rest        = $this->without_old_prefix( $rest );
			$moved       = $urls->convert( $base . $rest, Plugin::languages()->current() );
			$this->moved = $moved !== $path ? $moved . $query : '';
		} else {
			$rest = $this->original_path( $rest );
		}
		$urls->set_raw( true );
		$old = substr( $path, strlen( $base ) );
		if ( $old !== $rest ) {
			$info = isset( $_SERVER['PATH_INFO'] ) ? (string) wp_unslash( $_SERVER['PATH_INFO'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim.
			$tail = rawurldecode( $old );
			$this->replace_server( 'REQUEST_URI', $base . $rest . $query );
			if ( '' !== $info && substr( $info, -strlen( $tail ) ) === $tail ) {
				$this->replace_server( 'PATH_INFO', substr( $info, 0, -strlen( $tail ) ) . rawurldecode( $rest ) );
			}
		}
		return $parse;
	}

	/**
	 * Replaces a server variable until the request has been parsed.
	 *
	 * @param string $key   Name.
	 * @param string $value Value.
	 */
	private function replace_server( $key, $value ) {
		$this->server[ $key ] = $_SERVER[ $key ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim.
		$_SERVER[ $key ]      = wp_slash( $value );
	}

	/**
	 * Restores the real request.
	 */
	public function after_parse() {
		foreach ( $this->server as $key => $value ) {
			$_SERVER[ $key ] = $value;
		}
		$this->server = array();
		Plugin::get( 'urls' )->set_raw( false );
	}

	/**
	 * Removes the prefix of the default language, left in old links when the site stops using it.
	 *
	 * @param string $rest Path inside the site.
	 * @return string
	 */
	private function without_old_prefix( $rest ) {
		$code = Plugin::languages()->default_code();
		if ( '' === $code || Plugin::get( 'urls' )->is_domain_mode() || 0 !== strpos( $rest . '/', "/$code/" ) || get_page_by_path( $code, OBJECT, array( 'page', 'post' ) ) ) {
			return $rest;
		}
		$rest = (string) substr( $rest, strlen( $code ) + 1 );
		return '' === $rest ? '/' : $rest;
	}

	/**
	 * Replaces the translated slugs of a page path.
	 *
	 * @param string $rest Path inside the site.
	 * @return string
	 */
	private function original_path( $rest ) {
		$parts = array_values( array_filter( explode( '/', $rest ), 'strlen' ) );
		if ( ! $parts || rest_get_url_prefix() === $parts[0] ) {
			return $rest;
		}
		$found = $this->resolve_path( 'page', $parts );
		if ( ! $found || ! $found['translated'] ) {
			return $rest;
		}
		$parts = array_merge( $found['original'], array_slice( $parts, count( $found['original'] ) ) );
		return '/' . implode( '/', $parts ) . ( '/' === substr( $rest, -1 ) ? '/' : '' );
	}

	/**
	 * Adds the prefix of the default language when the site uses it, or removes an old one.
	 */
	public function redirect_moved() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		if ( '' === $this->moved || is_404() || is_robots() || is_favicon() || ! in_array( $method, array( 'get', 'head' ), true ) ) {
			return;
		}
		$home = wp_parse_url( home_url() );
		// Browsers must not remember it: the setting can be changed back.
		nocache_headers();
		wp_safe_redirect( $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $this->moved, 301, 'Liberonda Translate' );
		exit;
	}

	/**
	 * Finds the longest chain of hierarchical posts that a path starts with.
	 *
	 * @param string   $post_type Post type.
	 * @param string[] $parts     Path segments.
	 * @return array|null original (slugs), translated (bool), id.
	 */
	private function resolve_path( $post_type, array $parts ) {
		global $wpdb;
		$parent     = 0;
		$original   = array();
		$translated = false;
		foreach ( $parts as $part ) {
			$slug = sanitize_title( rawurldecode( $part ) );
			// Two short lists, each with its own index: with OR, all posts of the type would be read.
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB
				$wpdb->prepare(
					"SELECT p.ID, p.post_name, v.slug FROM (
						SELECT object_id AS id FROM %i WHERE object_type = 'post' AND lang = %s AND slug = %s
						UNION SELECT ID FROM {$wpdb->posts} WHERE post_name = %s
					) c
					JOIN {$wpdb->posts} p ON p.ID = c.id
					LEFT JOIN %i v ON v.object_type = 'post' AND v.object_id = p.ID AND v.lang = %s AND v.slug <> '' AND ( v.status = 'publish' OR %d )
					WHERE p.post_type = %s AND p.post_parent = %d AND p.post_status NOT IN ('trash','auto-draft','inherit') AND ( v.slug = %s OR p.post_name = %s )
					ORDER BY ( v.slug = %s ) DESC LIMIT 1",
					Install::table( 'versions' ),
					Plugin::languages()->current(),
					$slug,
					$slug,
					Install::table( 'versions' ),
					Plugin::languages()->current(),
					! empty( $_GET['preview'] ) && ( current_user_can( 'liberonda_translate_translate' ) || current_user_can( 'edit_posts' ) ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification -- Only finds the post; access is checked later.
					$post_type,
					$parent,
					$slug,
					$slug,
					$slug
				)
			);
			if ( ! $row ) {
				break;
			}
			$parent     = (int) $row->ID;
			$original[] = $row->post_name;
			$translated = $translated || ( $row->slug === $slug && $row->post_name !== $slug );
		}
		return $original ? array(
			'original'   => $original,
			'translated' => $translated,
			'id'         => $parent,
		) : null;
	}

	/**
	 * Translates the slugs WordPress found in the request.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function filter_request( $vars ) {
		$this->after_parse();
		if ( Plugin::languages()->is_default() || is_admin() ) {
			return $vars;
		}
		if ( ! empty( $vars['name'] ) && is_string( $vars['name'] ) ) {
			$type  = isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) ? $vars['post_type'] : 'post';
			$found = $this->resolve_path( $type, explode( '/', trim( $vars['name'], '/' ) ) );
			if ( $found && $found['translated'] ) {
				$vars['name'] = implode( '/', $found['original'] );
				$object       = get_post_type_object( $type );
				if ( $object && $object->query_var && isset( $vars[ $object->query_var ] ) ) {
					$vars[ $object->query_var ] = $vars['name'];
				}
			}
		}
		foreach ( Plugin::taxonomies() as $name ) {
			$taxonomy = get_taxonomy( $name );
			$key      = $taxonomy ? $taxonomy->query_var : '';
			if ( $key && ! empty( $vars[ $key ] ) && is_string( $vars[ $key ] ) ) {
				// Visitors can send any length. No real address is this deep.
				$parts = explode( '/', $vars[ $key ], 21 );
				if ( count( $parts ) > 20 ) {
					continue;
				}
				$slugs = $this->term_slugs( $name, $parts );
				foreach ( $parts as $i => $part ) {
					$parts[ $i ] = $slugs[ sanitize_title( rawurldecode( $part ) ) ] ?? $part;
				}
				$vars[ $key ] = implode( '/', $parts );
			}
		}
		return $vars;
	}

	/**
	 * Original slugs of translated term slugs.
	 *
	 * @param string   $taxonomy Taxonomy.
	 * @param string[] $parts    Requested slugs, a few.
	 * @return string[] Keyed by translated slug.
	 */
	private function term_slugs( $taxonomy, array $parts ) {
		global $wpdb;
		$slugs = array();
		foreach ( $parts as $part ) {
			$slugs[] = sanitize_title( rawurldecode( $part ) );
		}
		$holders = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
		// phpcs:disable WordPress.DB -- Only placeholders are added to the query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.slug AS translated, t.slug FROM %i v JOIN {$wpdb->terms} t ON t.term_id = v.object_id JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = %s
				WHERE v.lang = %s AND v.object_type = 'term' AND v.status = 'publish' AND v.slug <> '' AND v.slug IN ($holders)",
				array_merge( array( Install::table( 'versions' ), $taxonomy, Plugin::languages()->current() ), $slugs )
			)
		);
		// phpcs:enable
		return wp_list_pluck( (array) $rows, 'slug', 'translated' );
	}

	/**
	 * Hides languages that are not live yet from visitors.
	 */
	public function guard_hidden() {
		global $wp_query;
		$languages = Plugin::languages();
		if ( $languages->is_visible( $languages->current() ) ) {
			return;
		}
		$wp_query->posts      = array();
		$wp_query->post       = null;
		$wp_query->post_count = 0;
		$wp_query->set_404();
		$wp_query->set( 'sitemap', '' ); // Otherwise the list of translated pages would still be printed.
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Sends /it/about-us/ to /it/chi-siamo/, and untranslated pages home when the site asks for it.
	 */
	public function redirect_original_slug() {
		if ( Plugin::languages()->is_default() || is_preview() || is_404() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$object = get_queried_object();
		if ( $object instanceof \WP_Post && ( is_singular() || is_home() ) ) {
			$type = 'post';
			$ids  = array_merge( array( $object->ID ), get_post_ancestors( $object ) );
			$to   = get_permalink( $object );
		} elseif ( $object instanceof \WP_Term ) {
			$type = 'term';
			$ids  = array_merge( array( $object->term_id ), get_ancestors( $object->term_id, $object->taxonomy, 'taxonomy' ) );
			$to   = get_term_link( $object );
		} else {
			return;
		}
		$uri     = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared, then passed to wp_safe_redirect().
		$path    = (string) preg_replace( '~\?.*$~s', '', $uri );
		$query   = (string) substr( $uri, strlen( $path ) );
		$default = Plugin::languages()->default_code();
		if ( 'post' === $type && 'default' === Plugin::setting( 'untranslated' ) && in_array( $object->post_type, Plugin::post_types(), true ) && ! Plugin::versions()->published( 'post', $object->ID, Plugin::languages()->current() ) ) {
			wp_safe_redirect( strtok( Plugin::get( 'links' )->current_in( $default ), '?' ) . $query, 302, 'Liberonda Translate' );
			exit;
		}
		if ( ! is_string( $to ) ) {
			return;
		}
		$map = array();
		foreach ( $ids as $id ) {
			$slug = Plugin::get( 'links' )->slug( $type, $id );
			$item = '' === $slug ? null : ( 'post' === $type ? get_post( $id ) : get_term( $id ) );
			if ( $item ) {
				$map[ rawurldecode( 'post' === $type ? $item->post_name : $item->slug ) ] = rawurldecode( $slug );
			}
		}
		// Slugs are replaced one by one, so the segments of both paths can be compared by position.
		$here  = explode( '/', trim( $path, '/' ) );
		$there = explode( '/', trim( (string) wp_parse_url( $to, PHP_URL_PATH ), '/' ) );
		if ( count( $here ) < count( $there ) ) {
			return;
		}
		foreach ( $there as $i => $part ) {
			$part = rawurldecode( $part );
			$old  = rawurldecode( $here[ $i ] );
			if ( $old !== $part && isset( $map[ $old ] ) && $map[ $old ] === $part ) {
				$tail = array_slice( $here, count( $there ) );
				$to   = $tail ? trailingslashit( $to ) . user_trailingslashit( implode( '/', $tail ) ) : $to;
				wp_safe_redirect( $to . $query, 301, 'Liberonda Translate' );
				exit;
			}
		}
	}
}
