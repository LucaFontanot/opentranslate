<?php
/**
 * Adds, removes and reads the language in URLs.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Urls.
 */
class Urls {

	/**
	 * Parsed home URL, unfiltered.
	 *
	 * @var array|null
	 */
	private $home = null;

	/**
	 * While WordPress parses a request, home_url() carries no language.
	 *
	 * @var bool
	 */
	private $raw = false;

	/**
	 * Whether this request is for a page of the site, as opposed to the dashboard, REST, cron or WP-CLI.
	 *
	 * @var bool
	 */
	private $is_page = false;

	/**
	 * Registers hooks and detects the language. Runs at plugins_loaded, before WordPress
	 * loads any translation file.
	 */
	public function hooks() {
		$reset = function () {
			$this->home = null;
		};
		add_action( 'switch_blog', $reset );
		add_action( 'update_option_home', $reset );

		$this->detect();

		add_filter( 'home_url', array( $this, 'filter_home_url' ), 10, 4 );
		add_filter( 'locale', array( $this, 'filter_locale' ), 20 );
		add_filter( 'pre_transient_wp_styles_for_blocks', array( $this, 'read_block_styles' ) );
		add_filter( 'pre_update_option__transient_wp_styles_for_blocks', array( $this, 'write_block_styles' ), 10, 2 );
		add_filter( 'allowed_redirect_hosts', array( $this, 'filter_hosts' ) );
		add_filter( 'robots_txt', array( $this, 'filter_robots' ), 20, 2 );
		add_filter( 'rewrite_rules_array', array( $this, 'filter_rewrite_rules' ), 1 );
		add_filter( 'mod_rewrite_rules', array( $this, 'filter_htaccess' ), 1 );
		add_action( 'after_setup_theme', array( $this, 'set_direction' ), 0 );
		add_action( 'change_locale', array( $this, 'set_direction' ), 0 );
		foreach ( array( 'flat', 'hierarchical', 'attachment' ) as $kind ) {
			add_filter( "wp_unique_post_slug_is_bad_{$kind}_slug", array( $this, 'filter_bad_slug' ), 10, 4 );
		}
		if ( $this->is_domain_mode() ) {
			// Scripts, fonts and forms must come from the domain being visited: browsers block them otherwise.
			foreach ( array( 'site_url', 'admin_url', 'content_url', 'plugins_url' ) as $hook ) {
				add_filter( $hook, array( $this, 'filter_asset_url' ) );
			}
			add_action( 'init', array( $this, 'redirect_dashboard' ), 0 );
		}
	}

	/**
	 * The dashboard opens only on the main domain: a login is valid for one domain.
	 */
	public function redirect_dashboard() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';
		if ( ! is_admin() || wp_doing_ajax() || 'admin-post.php' === $GLOBALS['pagenow'] || '' === $this->code_from( $host, '' ) || $this->home()['host'] === $host ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		if ( 'get' === $method ) {
			wp_safe_redirect( admin_url( $GLOBALS['pagenow'] ), 302, 'Liberonda Translate' );
			exit;
		}
	}

	/**
	 * Whether languages have their own addresses. With plain permalinks there is no path
	 * where a prefix could go.
	 *
	 * @param string $code Language code.
	 * @return bool
	 */
	public function has_address( $code ) {
		$languages = Plugin::languages();
		if ( $languages->default_code() === $code ) {
			return true;
		}
		return $this->is_domain_mode() ? ! empty( $languages->get( $code )['domain'] ) : (bool) get_option( 'permalink_structure' );
	}

	/**
	 * Whether WordPress is parsing a request.
	 *
	 * @return bool
	 */
	public function is_raw() {
		return $this->raw;
	}

	/**
	 * Turns the language of home_url() off while WordPress parses a request.
	 *
	 * @param bool $raw Whether to turn it off.
	 */
	public function set_raw( $raw ) {
		$this->raw = $raw;
	}

	/**
	 * Whether languages use their own domain or subdomain.
	 *
	 * @return bool
	 */
	public function is_domain_mode() {
		return 'domain' === Plugin::setting( 'url_mode' );
	}

	/**
	 * Home URL parts: scheme, host (with port), path without trailing slash.
	 *
	 * @return array
	 */
	private function home() {
		if ( null === $this->home ) {
			$parts      = wp_parse_url( (string) get_option( 'home' ) );
			$this->home = array(
				'host' => strtolower( ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) ),
				'path' => rtrim( $parts['path'] ?? '', '/' ),
			);
		}
		return $this->home;
	}

	/**
	 * Finds the language of this request.
	 */
	private function detect() {
		$languages = Plugin::languages();
		$uri       = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared with known codes.
		$host      = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) wp_unslash( $_SERVER['HTTP_HOST'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared with known hosts.
		if ( '' === $uri || ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return;
		}
		$this->is_page = ! is_admin() && ! $this->is_rest_uri( $uri );
		$is_comment    = '/wp-comments-post.php' === substr( (string) strtok( $uri, '?' ), -21 );
		if ( is_admin() || $is_comment ) {
			// Comments and features that use admin-ajax.php: the page they were called from tells the language.
			$referer = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared with known codes.
			if ( ( ! wp_doing_ajax() && ! $is_comment ) || '' === $referer || false !== strpos( $referer, '/wp-admin/' ) ) {
				return;
			}
			$parts = wp_parse_url( $referer );
			$uri   = $parts['path'] ?? '';
			$host  = strtolower( ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
		}
		$code = $this->code_from( $host, $uri );

		// Headless use: /wp-json/wp/v2/posts?lang=it.
		if ( ! $code && isset( $_GET['lang'] ) && is_string( $_GET['lang'] ) && $this->is_rest_uri( $uri ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- Public read.
			$code = sanitize_key( wp_unslash( $_GET['lang'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( $code ) {
			$languages->set( $code );
		}
	}

	/**
	 * Whether a request path is a REST request.
	 *
	 * @param string $uri Request URI.
	 * @return bool
	 */
	private function is_rest_uri( $uri ) {
		return false !== strpos( $uri, '/' . rest_get_url_prefix() . '/' ) || isset( $_GET['rest_route'] ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Language of a host and path.
	 *
	 * @param string $host Host.
	 * @param string $path Path, with or without a query.
	 * @return string Code or empty.
	 */
	public function code_from( $host, $path ) {
		$languages = Plugin::languages();
		if ( $this->is_domain_mode() ) {
			foreach ( $languages->all() as $code => $language ) {
				if ( '' !== $language['domain'] && $language['domain'] === $host ) {
					return $code;
				}
			}
			return '';
		}
		$parts = $this->split( (string) preg_replace( '~[?#].*$~s', '', $path ) );
		return $parts ? $parts[1] : '';
	}

	/**
	 * Splits a path of this site into its start (home folder and index.php), language and rest.
	 *
	 * @param string $path Path without a query.
	 * @return string[]|null Null when the path is outside the site.
	 */
	public function split( $path ) {
		$base = $this->home()['path'];
		if ( 0 !== stripos( $path . '/', $base . '/' ) ) {
			return null;
		}
		$rest = substr( $path, strlen( $base ) );
		if ( $this->has_index() && 0 === strpos( $rest . '/', '/index.php/' ) ) {
			$base .= '/index.php';
			$rest  = (string) substr( $rest, 10 );
		}
		$code = preg_match( '~^/([^/]+)~', $rest, $m ) ? strtolower( $m[1] ) : '';
		if ( ! Plugin::languages()->get( $code ) || ! $this->has_prefix( $code ) ) {
			return array( $base, '', $rest );
		}
		return array( $base, $code, (string) substr( $rest, strlen( $code ) + 1 ) );
	}

	/**
	 * Whether permalinks look like /index.php/page/, as on servers without URL rewriting.
	 *
	 * @return bool
	 */
	private function has_index() {
		return (bool) preg_match( '~^/*index\.php~', (string) get_option( 'permalink_structure' ) );
	}

	/**
	 * Whether URLs of a language carry its prefix.
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public function has_prefix( $code ) {
		return ! $this->is_domain_mode() && ( Plugin::languages()->default_code() !== $code || Plugin::setting( 'prefix_default' ) );
	}

	/**
	 * Converts a URL of this site to a language. Other URLs are returned untouched.
	 *
	 * @param string $url  URL.
	 * @param string $code Language code.
	 * @return string
	 */
	public function convert( $url, $code ) {
		if ( ! preg_match( '~^((?:https?:)?//([^/?#]+))?([^?#]*)(.*)$~i', (string) $url, $m ) ) {
			return $url;
		}
		list( , $origin, $host, $path, $rest ) = $m;
		$home                                  = $this->home();
		if ( '' !== $origin && ! $this->is_own_host( $host ) ) {
			return $url;
		}
		if ( '' === $origin && ( '' === $path || '/' !== $path[0] ) ) {
			return $url;
		}
		$parts = $this->split( $path );
		if ( ! $parts ) {
			return $url;
		}
		list( $base, $found, $relative ) = $parts;
		if ( preg_match( '~^/(?:wp-(?:admin|content|includes)(?:/|$)|(?:[^/]+/)*[^/]+\.php(?:/|$))~i', $relative ) ) {
			return $url;
		}
		if ( $this->has_prefix( $code ) ) {
			$relative = '/' . $code . $relative;
			$base     = $home['path'] . ( $this->has_index() ? '/index.php' : '' );
		} elseif ( $found && '' === trim( $relative, '/' ) ) {
			$base = $home['path'];
		}
		if ( $this->is_domain_mode() && '' !== $origin ) {
			$origin = $this->swap_host( $origin, $host, $code );
		}
		return $origin . $base . $relative . $rest;
	}

	/**
	 * Replaces the host of an origin with the one of a language.
	 *
	 * @param string $origin Scheme and host.
	 * @param string $host   Host in it.
	 * @param string $code   Language code.
	 * @return string
	 */
	private function swap_host( $origin, $host, $code ) {
		$language = Plugin::languages()->get( $code );
		$target   = $language && '' !== $language['domain'] ? $language['domain'] : $this->home()['host'];
		return substr( $origin, 0, -strlen( $host ) ) . $target;
	}

	/**
	 * Serves scripts, styles and form targets from the domain of the current language.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public function filter_asset_url( $url ) {
		if ( Plugin::languages()->is_default() || ( is_admin() && ! wp_doing_ajax() ) || ! preg_match( '~^((?:https?:)?//([^/?#]+))(.*)$~is', (string) $url, $m ) ) {
			return $url;
		}
		// The dashboard stays where the user is logged in.
		if ( ! $this->is_own_host( $m[2] ) || preg_match( '~/wp-admin/(?!admin-(?:ajax|post)\.php)~', $m[3] ) ) {
			return $url;
		}
		return $this->swap_host( $m[1], $m[2], Plugin::languages()->current() ) . $m[3];
	}

	/**
	 * Whether a host belongs to this site.
	 *
	 * @param string $host Host with port.
	 * @return bool
	 */
	public function is_own_host( $host ) {
		$host = strtolower( $host );
		if ( $host === $this->home()['host'] ) {
			return true;
		}
		return $this->is_domain_mode() && in_array( $host, array_column( Plugin::languages()->all(), 'domain' ), true );
	}

	/**
	 * Filters home_url(). WordPress strips the path of home_url() from the request before it
	 * matches rewrite rules, which is what makes prefixed URLs work everywhere.
	 *
	 * @param string      $url     URL.
	 * @param string      $path    Path.
	 * @param string|null $scheme  Scheme.
	 * @param int|null    $blog_id Site ID.
	 * @return string
	 */
	public function filter_home_url( $url, $path = '', $scheme = null, $blog_id = null ) {
		$languages = Plugin::languages();
		if ( $this->raw || ( $blog_id && get_current_blog_id() !== (int) $blog_id ) ) {
			return $url;
		}
		if ( ! $this->is_domain_mode() && ! get_option( 'permalink_structure' ) ) {
			return $url;
		}
		if ( $languages->is_default() && ! Plugin::setting( 'prefix_default' ) && ! $this->is_domain_mode() ) {
			return $url;
		}
		if ( 'rest' === $scheme && $languages->is_default() && ! $this->is_domain_mode() ) {
			return $url;
		}
		return $this->convert( $url, $languages->current() );
	}

	/**
	 * Serves WordPress, theme and plugin translations for the current language.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	public function filter_locale( $locale ) {
		$languages = Plugin::languages();
		if ( $languages->is_default() ? ! $this->is_page : ( is_admin() && ! wp_doing_ajax() ) ) {
			return $locale;
		}
		return $languages->get( $languages->current() )['locale'] ?? $locale;
	}

	/**
	 * WordPress keeps the styles of blocks in one place and writes them again when the names in
	 * the theme change, which they do with the language. Each language has its own copy, or
	 * visitors who read different languages would write to the database all the time.
	 *
	 * @param mixed $value Value from other filters.
	 * @return mixed
	 */
	public function read_block_styles( $value ) {
		if ( false !== $value || Plugin::languages()->is_default() || wp_using_ext_object_cache() ) {
			return $value;
		}
		$own = get_transient( 'liberonda_translate_styles_' . Plugin::languages()->current() );
		return is_array( $own ) ? $own : array(
			'hash'   => '',
			'blocks' => array(),
		);
	}

	/**
	 * Stores the copy of a language and leaves the one of WordPress as it is.
	 *
	 * @param mixed $value New value.
	 * @param mixed $old   Stored value.
	 * @return mixed
	 */
	public function write_block_styles( $value, $old ) {
		if ( Plugin::languages()->is_default() ) {
			return $value;
		}
		set_transient( 'liberonda_translate_styles_' . Plugin::languages()->current(), $value );
		return $old;
	}

	/**
	 * Sets the text direction, which WordPress only knows when the language pack is installed.
	 *
	 * @param string $locale Locale WordPress has switched to, empty at start.
	 */
	public function set_direction( $locale = '' ) {
		global $wp_locale;
		$language = Plugin::languages()->get( Plugin::languages()->current() );
		if ( $language && $language['rtl'] && $wp_locale && ! is_admin() && ( $locale ? $locale : determine_locale() ) === $language['locale'] ) {
			$wp_locale->text_direction = 'rtl';
		}
	}

	/**
	 * Keeps new pages and posts away from the addresses of languages.
	 *
	 * @param bool   $bad       Whether the slug is refused.
	 * @param string $slug      Slug.
	 * @param string $post_type Post type.
	 * @param int    $parent_id Parent, for hierarchical types.
	 * @return bool
	 */
	public function filter_bad_slug( $bad, $slug, $post_type = 'attachment', $parent_id = 0 ) {
		return $bad || ( ! $parent_id && in_array( $post_type, array( 'post', 'page', 'attachment' ), true ) && Plugin::languages()->get( $slug ) && $this->has_prefix( $slug ) );
	}

	/**
	 * Rules that WordPress leaves out when home_url() has a path, as it does in a language.
	 *
	 * @param string[] $rules Rewrite rules.
	 * @return string[]
	 */
	public function filter_rewrite_rules( $rules ) {
		if ( '' !== $this->home()['path'] || ! is_array( $rules ) ) {
			return $rules;
		}
		return array(
			'robots\.txt$'  => 'index.php?robots=1',
			'favicon\.ico$' => 'index.php?favicon=1',
			'sitemap\.xml'  => 'index.php?sitemap=index',
		) + $rules;
	}

	/**
	 * Rules of .htaccess must point to the folder of WordPress, never to the one of a language.
	 *
	 * @param string $rules Rules.
	 * @return string
	 */
	public function filter_htaccess( $rules ) {
		$wrong = trailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$right = $this->home()['path'] . '/';
		return $wrong === $right ? $rules : preg_replace( '~^(RewriteBase |RewriteRule \S+ )' . preg_quote( $wrong, '~' ) . '~m', '${1}' . $right, $rules );
	}

	/**
	 * Allows safe redirects between the domains of the site.
	 *
	 * @param string[] $hosts Hosts.
	 * @return string[]
	 */
	public function filter_hosts( $hosts ) {
		if ( $this->is_domain_mode() ) {
			// WordPress compares hosts without their port.
			foreach ( array_merge( array( $this->home()['host'] ), array_column( Plugin::languages()->all(), 'domain' ) ) as $domain ) {
				$hosts[] = (string) strtok( $domain, ':' );
			}
			$hosts = array_filter( $hosts );
		}
		return $hosts;
	}

	/**
	 * Announces the sitemap of each language.
	 *
	 * @param string $output Robots rules.
	 * @param bool   $public Whether the site is public.
	 * @return string
	 */
	public function filter_robots( $output, $public ) {
		if ( $public && preg_match( '/^Sitemap:\s*(\S+)$/mi', $output, $m ) && ! $this->is_domain_mode() ) {
			$default = Plugin::languages()->default_code();
			foreach ( Plugin::languages()->live() as $code => $language ) {
				if ( $code !== $default ) {
					$output = rtrim( $output ) . "\nSitemap: " . esc_url_raw( $this->convert( $m[1], $code ) ) . "\n";
				}
			}
		}
		return $output;
	}
}
