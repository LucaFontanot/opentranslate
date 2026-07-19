<?php
/**
 * URL rewrite — language prefix handling and slug translation.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Rewrite class.
 */
class Rewrite
{

    /**
     * Languages instance.
     *
     * @var Languages
     */
    private $languages;

    /**
     * Whether the current request is using a translated slug.
     *
     * Set by resolve_translated_slug() when a translated slug is
     * resolved, so filter_redirect_canonical() can suppress the
     * canonical redirect that WordPress would otherwise trigger.
     *
     * @var bool
     */
    private $using_translated_slug = false;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->languages = Core::instance()->get_module('languages');

        add_action('init', array($this, 'add_rewrite_rules'), 10);
        add_filter('query_vars', array($this, 'add_query_vars'));
        add_action('template_redirect', array($this, 'maybe_redirect_to_language'), 1);

        // Prevent WordPress redirect_canonical() from 301-redirecting
        // when our wpot_lang_switched query parameter is present.
        add_filter('redirect_canonical', array($this, 'filter_redirect_canonical'), 10, 2);

        // Filter URLs to add language prefix.
        add_filter('home_url', array($this, 'filter_home_url'), 10, 2);
        add_filter('post_type_link', array($this, 'filter_post_link'), 10, 2);
        add_filter('post_link', array($this, 'filter_post_link'), 10, 2);
        add_filter('page_link', array($this, 'filter_post_link'), 10, 2);
        add_filter('term_link', array($this, 'filter_term_link'), 10, 3);

        // Resolve translated slugs back to original post slugs on incoming requests.
        add_filter('request', array($this, 'resolve_translated_slug'), 5);

        // WordPress enables use_verbose_page_rules when the permalink
        // structure starts with %postname% (or similar). During rule
        // matching, it calls get_page_by_path() to validate page rules
        // BEFORE our request filter runs. Translated slugs (e.g.
        // /it/politica-privacy/) fail this check because the translated
        // slug is not a real post_name — so WordPress skips our rule
        // and 404s. We disable the verbose check when a language prefix
        // is present so our rule matches first and resolve_translated_slug()
        // handles the slug resolution afterward.
        add_filter('do_parse_request', array($this, 'maybe_disable_verbose_page_rules'), 5, 3);

        // Auto-flush rewrite rules when the cached option doesn't contain
        // wpot patterns. This is critical for nginx/PHP-FPM setups where
        // a stale rewrite_rules option (= no language routes) causes 404s
        // on every /{lang}/... URL. The activation hook's flush_rewrite_rules()
        // runs before init, so it can't include rules added at init.
        // This check runs once per day on admin requests and repairs the
        // option when it's missing the language patterns.
        add_action('admin_init', array($this, 'maybe_flush_stale_rules'), 20);
    }

    /**
     * Flush rewrite rules when the cached option is missing our patterns.
     *
     * The plugin's rewrite rules are added at init (add_rewrite_rules()),
     * but the flush_rewrite_rules() in the activation hook can't include
     * them — it fires before init. This leaves the rewrite_rules option
     * stale until a manual permalink save. This method detects that state
     * and repairs it automatically, at most once per day.
     */
    public function maybe_flush_stale_rules()
    {
        // Only check periodically — flushing is expensive.
        $last_check = get_option('wpot_rewrite_check', 0);
        if ($last_check && (time() - $last_check) < DAY_IN_SECONDS) {
            return;
        }
        update_option('wpot_rewrite_check', time());

        $rules = get_option('rewrite_rules');
        if (empty($rules)) {
            return;
        }

        // Check if any rule value contains our query var.
        // wpot_lang appears in the query string (value), not the regex
        // pattern (key), e.g. key='^(en|fr)/(.+?)/?$',
        // value='index.php?wpot_lang=$matches[1]&pagename=$matches[2]'.
        foreach ($rules as $key => $value) {
            if (false !== strpos($value, 'wpot_lang')) {
                return; // Rules are present — nothing to do.
            }
        }

        // Rules are stale — flush to regenerate with wpot patterns included.
        flush_rewrite_rules(false);
    }

    /**
     * Disable verbose page rules when URL has a language prefix.
     *
     * WordPress enables use_verbose_page_rules when the permalink structure
     * starts with %postname% (or %category%, %tag%, %author%).  During
     * rule matching in WP::parse_request(), it calls get_page_by_path()
     * to validate page rules BEFORE the 'request' filter runs.
     *
     * Translated slugs (e.g. /it/politica-privacy/) fail this validation
     * because the translated slug exists in wp_wpot_slugs, not as a real
     * post_name in wp_posts.  WordPress skips our rule as "invalid" and
     * falls through to the next match (typically the attachment rule),
     * causing a 404.
     *
     * We disable the verbose check when a language prefix is detected so
     * our rule matches first.  Slug resolution then happens correctly in
     * resolve_translated_slug() via the 'request' filter.
     *
     * @param bool $do_parse Whether to parse the request.
     * @param \WP   $wp       Current WordPress environment instance.
     * @param mixed $extra    Extra query vars.
     * @return bool
     */
    public function maybe_disable_verbose_page_rules($do_parse, $wp, $extra)
    {
        if (!$do_parse) {
            return $do_parse;
        }

        global $wp_rewrite;
        if (!$wp_rewrite->use_verbose_page_rules) {
            return $do_parse;
        }

        // Check if the URL path starts with a known language prefix.
        $request_uri = isset($_SERVER['REQUEST_URI'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']))
            : '';

        $path = wp_parse_url($request_uri, PHP_URL_PATH);
        if (empty($path)) {
            return $do_parse;
        }

        $path = trim($path, '/');
        $first_segment = explode('/', $path)[0];

        $active = $this->languages->get_active();
        $codes = wp_list_pluck($active, 'code');

        if (in_array($first_segment, $codes, true)) {
            $wp_rewrite->use_verbose_page_rules = false;
        }

        return $do_parse;
    }

    /**
     * Check if subdomain URL mode is active.
     *
     * @return bool
     */
    public function is_subdomain_mode()
    {
        return 'subdomain' === get_option('wpot_url_mode', 'prefix');
    }

    /**
     * Get the URL mode.
     *
     * @return string 'prefix' or 'subdomain'.
     */
    public function get_url_mode()
    {
        return get_option('wpot_url_mode', 'prefix');
    }

    /**
     * Detect language from subdomain.
     *
     * @return object|null Language object or null.
     */
    public function detect_from_subdomain()
    {
        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';
        if (empty($host)) {
            return null;
        }

        // Get the site's base domain.
        $site_url = get_site_url();
        $site_host = wp_parse_url($site_url, PHP_URL_HOST);
        $site_parts = explode('.', $site_host);

        // If the current host is a subdomain of the site host.
        $host_parts = explode('.', $host);

        // Example: site_host = 'example.com', host = 'it.example.com'
        if (count($host_parts) > count($site_parts)) {
            $subdomain = $host_parts[0];

            // Check if this subdomain matches a language code.
            $lang = $this->languages->get_by_code($subdomain);
            if ($lang && 'active' === $lang->status) {
                return $lang;
            }
        }

        return null;
    }

    /**
     * Build a subdomain-based URL for a language.
     *
     * @param object $lang Language object.
     * @param string $path URL path (without domain).
     * @return string Full URL.
     */
    public function build_subdomain_url($lang, $path = '')
    {
        $site_url = get_site_url();
        $site_host = wp_parse_url($site_url, PHP_URL_HOST);
        $scheme = is_ssl() ? 'https' : 'http';

        $subdomain = $lang->code . '.' . $site_host;

        if ($path) {
            return $scheme . '://' . $subdomain . $path;
        }

        return $scheme . '://' . $subdomain;
    }

    /**
     * Add rewrite rules for language prefix.
     */
    public function add_rewrite_rules()
    {
        // Subdomain mode doesn't need rewrite rules.
        if ($this->is_subdomain_mode()) {
            return;
        }

        $languages = $this->languages->get_active();
        if (empty($languages)) {
            return;
        }

        $codes = wp_list_pluck($languages, 'code');
        // Build regex: (en|it|fr|...) or just the codes.
        $lang_regex = '(' . implode('|', array_map('preg_quote', $codes)) . ')';

        // Add rewrite tag for language.
        add_rewrite_tag('%wpot_lang%', $lang_regex);

        // Single rule for posts + pages (both hierarchical and flat).
        // Uses 'name' because it works for any post type — hierarchical
        // page paths (parent/child) are resolved in
        // resolve_translated_slug() which converts them to pagename
        // when a matching page ancestor chain is found.
        add_rewrite_rule(
            '^' . $lang_regex . '/(.+?)/?$',
            'index.php?wpot_lang=$matches[1]&pagename=$matches[2]',
            'top'
        );

        // For post archives: /{lang}/category/{slug}/
        add_rewrite_rule(
            '^' . $lang_regex . '/category/(.+?)/?$',
            'index.php?wpot_lang=$matches[1]&category_name=$matches[2]',
            'top'
        );

        // For post archives: /{lang}/tag/{slug}/
        add_rewrite_rule(
            '^' . $lang_regex . '/tag/(.+?)/?$',
            'index.php?wpot_lang=$matches[1]&tag=$matches[2]',
            'top'
        );

        // Homepage for a language.
        add_rewrite_rule(
            '^' . $lang_regex . '/?$',
            'index.php?wpot_lang=$matches[1]',
            'top'
        );
    }

    /**
     * Add our custom query var.
     *
     * @param array $vars Query vars.
     * @return array
     */
    public function add_query_vars($vars)
    {
        $vars[] = 'wpot_lang';
        return $vars;
    }

    /**
     * Maybe redirect user to language-prefixed URL on first visit.
     *
     * Uses a session cookie (wpot_redirected) as the guard so that
     * detect_language() can freely update the wpot_language cookie
     * without disabling this one-time redirect.
     */
    public function maybe_redirect_to_language()
    {
        // Only on frontend.
        if (is_admin()) {
            return;
        }

        // If the user explicitly switched to the default language via the
        // switcher (wpot_lang_switched query parameter), don't redirect.
        if (isset($_GET['wpot_lang_switched'])) {
            return;
        }

        // If already has language prefix, nothing to do.
        $url_lang = get_query_var('wpot_lang', '');
        if ($url_lang) {
            return;
        }

        $default_lang = $this->languages->get_default();
        if (!$default_lang) {
            return;
        }

        // Already redirected once in this session.
        if (isset($_COOKIE['wpot_redirected'])) {
            return;
        }

        // Determine which language the user prefers.
        $preferred_lang = null;

        // 1. Use the persistent language cookie if available (returning visitor).
        if (isset($_COOKIE['wpot_language'])) {
            $cookie_lang = sanitize_key(wp_unslash($_COOKIE['wpot_language']));
            $preferred_lang = $this->languages->get_by_code($cookie_lang);
        }

        // 2. Fall back to Accept-Language header (first-time visitor).
        if (!$preferred_lang && isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            $header_lang = $this->parse_accept_language_header(sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE'])));
            if ($header_lang) {
                $preferred_lang = $this->languages->get_by_code($header_lang);
            }
        }

        if (!$preferred_lang || 'active' !== $preferred_lang->status) {
            return;
        }

        // No redirect needed if the preferred language is the default
        // (the current non-prefixed URL already serves the default language).
        if ((int)$preferred_lang->id === (int)$default_lang->id) {
            return;
        }

        // Set the session guard cookie first to prevent loops.
        if (!headers_sent()) {
            setcookie(
                'wpot_redirected',
                '1',
                array(
                    'expires' => 0, // Session cookie.
                    'path' => COOKIEPATH ?: '/',
                    'domain' => COOKIE_DOMAIN,
                    'secure' => is_ssl(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                )
            );
        }

        // Update the persistent language cookie.
        $this->languages->set_language_cookie($preferred_lang->code);

        // Use site_url() instead of home_url() to avoid filter_home_url
        // double-prefixing. get_real_site_url() corrects the scheme for
        // HTTPS reverse proxies (nginx→PHP-FPM).
        $request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        $target_url = $this->get_real_site_url() . '/' . $preferred_lang->code . $request_uri;
        $target_url = trailingslashit($target_url);
        wp_safe_redirect($target_url, 302);
        exit;
    }

    /**
     * Parse Accept-Language header and return best matching language code.
     *
     * @param string $header Accept-Language header value.
     * @return string|null
     */
    private function parse_accept_language_header($header)
    {
        $active_codes = wp_list_pluck($this->languages->get_active(), 'code');

        $parts = explode(',', $header);
        $langs = array();
        foreach ($parts as $part) {
            $sub = explode(';q=', trim($part));
            $code = strtolower(substr(trim($sub[0]), 0, 2));
            $priority = isset($sub[1]) ? (float)$sub[1] : 1.0;
            if (!isset($langs[$code]) || $priority > $langs[$code]) {
                $langs[$code] = $priority;
            }
        }

        arsort($langs);

        foreach ($langs as $code => $priority) {
            if (in_array($code, $active_codes, true)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Prevent canonical redirect when our language-switch marker is present.
     *
     * WordPress redirect_canonical() strips unknown query parameters with a
     * 301 Moved Permanently.  Browsers cache 301s aggressively, which would
     * break subsequent language switches.  Returning false disables the
     * redirect for this request.
     *
     * @param string|false $redirect_url Canonical URL, or false to abort.
     * @param string $requested_url Original requested URL.
     * @return string|false
     */
    public function filter_redirect_canonical($redirect_url, $requested_url)
    {
        // Suppress redirect for explicit language-switch markers.
        if (false !== strpos($requested_url, 'wpot_lang_switched=1')) {
            return false;
        }

        // Suppress redirect when the current URL uses a translated slug.
        // WordPress would otherwise 301-redirect to the original slug,
        // defeating the purpose of slug translation.
        if ($this->using_translated_slug) {
            return false;
        }

        return $redirect_url;
    }

    /**
     * Resolve a translated slug back to the original post slug.
     *
     * Fires on the 'request' filter before the main query runs.
     * When WordPress receives /it/prodotto/, the rewrite rules set
     * name=prodotto — but the real post_name is 'product'. This method
     * looks up the original slug from wp_wpot_slugs and swaps the query var.
     *
     * @param array $query_vars Query variables.
     * @return array
     */
    public function resolve_translated_slug($query_vars)
    {
        $lang_code = isset($query_vars['wpot_lang']) ? $query_vars['wpot_lang'] : '';

        // Homepage handler.
        //
        // A language-prefixed root URL (e.g. /it/) matches the homepage
        // rewrite rule which only sets wpot_lang and no post/term slug.
        // With a static front page configured, WordPress would otherwise
        // treat this bare query as the blog index (is_home) and never
        // render the front page. Detect that case and inject the front
        // page id so the homepage renders — and gets translated — in the
        // target language. The homepage typically uses a placeholder slug,
        // so resolving by page_id (not slug) is the only reliable route.
        if ($lang_code
            && empty($query_vars['pagename'])
            && empty($query_vars['name'])
            && empty($query_vars['page_id'])
            && empty($query_vars['category_name'])
            && empty($query_vars['tag'])
        ) {
            if ('page' === get_option('show_on_front')) {
                $front_id = (int)get_option('page_on_front');
                if ($front_id) {
                    $query_vars['page_id'] = $front_id;
                    // Suppress canonical redirect — WordPress would send
                    // page_id=front back to '/', dropping the language prefix.
                    $this->using_translated_slug = true;
                }
            }
            return $query_vars;
        }

        // Which slug var is set? (name for posts, pagename for pages).
        $slug = '';
        if (!empty($query_vars['pagename'])) {
            $slug = $query_vars['pagename'];
            $var = 'pagename';
        } elseif (!empty($query_vars['name'])) {
            $slug = $query_vars['name'];
            $var = 'name';
        } else {
            return $query_vars;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'wpot_slugs';

        // If no language prefix, search across all non-default languages
        // to auto-detect the language from the translated slug.
        if (!$lang_code) {
            $default = $this->languages->get_default();
            $default_id = $default ? (int)$default->id : 0;

            // phpcs:ignore WordPress.DB.PreparedSQL
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT object_id, object_type, language_id FROM {$table}
					WHERE translated_slug = %s
					  AND object_type IN ('post', 'page')
					LIMIT 1",
                    $slug
                )
            );

            if (!$row) {
                // No translated slug found. If the query uses 'name'
                // but the target is a page, WordPress won't find it —
                // pages need pagename. Try get_page_by_path().
                if ('name' === $var) {
                    $page = get_page_by_path($slug);
                    if ($page && 'publish' === $page->post_status) {
                        unset($query_vars['name']);
                        $query_vars['pagename'] = $slug;
                    }
                }
                return $query_vars;
            }

            // Skip if the detected language is the default language
            // (slugs for default language are not translated).
            if ($default_id && (int)$row->language_id === $default_id) {
                return $query_vars;
            }

            // Get the language object and set it as current.
            $lang = $this->languages->get_by_id($row->language_id);
            if (!$lang || 'active' !== $lang->status) {
                return $query_vars;
            }

            // Set the language for this request.
            $query_vars['wpot_lang'] = $lang->code;
            $this->languages->set_current($lang);
            $lang_code = $lang->code;
        } else {
            $lang = $this->languages->get_by_code($lang_code);
            if (!$lang) {
                return $query_vars;
            }

            // Skip default language — slugs are not translated for default.
            $default = $this->languages->get_default();
            if ($default && (int)$lang->id === (int)$default->id) {
                return $query_vars;
            }

            // Look for a wp_wpot_slugs row where translated_slug matches.
            // phpcs:ignore WordPress.DB.PreparedSQL
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT object_id, object_type FROM {$table}
					WHERE language_id = %d
					  AND translated_slug = %s
					  AND object_type IN ('post', 'page')
					LIMIT 1",
                    $lang->id,
                    $slug
                )
            );

            if (!$row) {
                // No translated slug found. If the query uses 'name'
                // but the target is a page, WordPress won't find it —
                // pages need pagename. Try get_page_by_path().
                if ('name' === $var) {
                    $page = get_page_by_path($slug);
                    if ($page && 'publish' === $page->post_status) {
                        unset($query_vars['name']);
                        $query_vars['pagename'] = $slug;
                    }
                }
                return $query_vars;
            }
        }

        // Get the original post to retrieve its real post_name.
        $post = get_post($row->object_id);
        if (!$post || 'publish' !== $post->post_status) {
            return $query_vars;
        }

        // Swap the query var to the original slug so WordPress can find the post.
        //
        // Pages need 'pagename' not 'name' for WordPress to find them.
        // Posts work with either, but we use the correct var for clarity.
        if ('page' === $post->post_type && 'name' === $var) {
            unset($query_vars['name']);
            $var = 'pagename';
        }
        $query_vars[$var] = $post->post_name;

        // Flag that we resolved a translated slug — prevents
        // redirect_canonical() from undoing the translation.
        $this->using_translated_slug = true;

        // For hierarchical posts, also set the full path.
        if ('pagename' === $var && $post->post_parent) {
            $ancestors = get_post_ancestors($post);
            $ancestors = array_reverse($ancestors);
            $path_parts = array();
            foreach ($ancestors as $ancestor_id) {
                $ancestor = get_post($ancestor_id);
                if ($ancestor) {
                    $path_parts[] = $ancestor->post_name;
                }
            }
            $path_parts[] = $post->post_name;
            $query_vars['pagename'] = implode('/', $path_parts);
        }

        return $query_vars;
    }

    /**
     * Get the translated slug for a given object.
     *
     * @param int $object_id Post/term ID.
     * @param string $object_type 'post', 'page', 'term', etc.
     * @param int $language_id Language ID.
     * @return string Translated slug, or empty string if not set.
     */
    public function get_translated_slug($object_id, $object_type, $language_id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_slugs';
        // phpcs:ignore WordPress.DB.PreparedSQL
        $slug = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT translated_slug FROM {$table} WHERE object_id = %d AND object_type = %s AND language_id = %d",
                $object_id,
                $object_type,
                $language_id
            )
        );
        return $slug ?: '';
    }

    /**
     * Set a translated slug.
     *
     * @param int $object_id Post/term ID.
     * @param string $object_type 'post', 'page', 'term'.
     * @param int $language_id Language ID.
     * @param string $translated_slug Translated slug.
     * @return bool
     */
    public function set_translated_slug($object_id, $object_type, $language_id, $translated_slug)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_slugs';

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE object_id = %d AND object_type = %s AND language_id = %d",
                $object_id,
                $object_type,
                $language_id
            )
        );

        $slug = sanitize_title($translated_slug);

        if ($existing) {
            $result = $wpdb->update(
                $table,
                array('translated_slug' => $slug),
                array('object_id' => $object_id, 'object_type' => $object_type, 'language_id' => $language_id),
                array('%s'),
                array('%d', '%s', '%d')
            );
        } else {
            $result = $wpdb->insert(
                $table,
                array(
                    'object_id' => $object_id,
                    'object_type' => $object_type,
                    'language_id' => $language_id,
                    'translated_slug' => $slug,
                ),
                array('%d', '%s', '%d', '%s')
            );
        }

        if (false !== $result) {
            // Flush rewrite rules so the translated slug is recognised
            // immediately — no manual permalink save required.
            flush_rewrite_rules();
            return true;
        }

        return false;
    }

    /**
     * Get the base site URL with scheme corrected for the current connection.
     *
     * Behind an nginx reverse proxy with HTTPS termination, the siteurl
     * option may still say http:// while is_ssl() detects the real
     * protocol. Returns the site URL with the real scheme so generated
     * links match what the browser actually uses.
     *
     * @return string Site URL in the correct scheme.
     */
    private function get_real_site_url()
    {
        $url = get_site_url();
        if (is_ssl() && strpos($url, 'https://') !== 0) {
            $url = set_url_scheme($url, 'https');
        } elseif (!is_ssl() && strpos($url, 'https://') === 0) {
            $url = set_url_scheme($url, 'http');
        }
        return $url;
    }

    /**
     * Get the language-prefixed home URL.
     *
     * @param string $url Original URL.
     * @param string $path Path.
     * @return string
     */
    public function filter_home_url($url, $path = '')
    {
        $current = $this->languages->get_current();
        if (!$current) {
            return $url;
        }

        $default = $this->languages->get_default();
        if ($default && (int)$current->id === (int)$default->id) {
            return $url; // No prefix for default language.
        }

        // Guard: skip if the URL already contains a recognized language prefix.
        if ($this->url_has_language_prefix($url)) {
            return $url;
        }

        // Subdomain mode: replace domain with language subdomain.
        if ($this->is_subdomain_mode()) {
            $site_url = get_site_url();
            $site_host = wp_parse_url($site_url, PHP_URL_HOST);
            $scheme = is_ssl() ? 'https://' : 'http://';
            $relative = substr($url, strlen($scheme . $site_host));
            return $scheme . $current->code . '.' . $site_host . $relative;
        }

        // Path prefix mode.
        $site_url = $this->get_real_site_url();
        $relative = substr($url, strlen($site_url));

        return $site_url . '/' . $current->code . $relative;
    }

    /**
     * Add language prefix/subdomain to post/page links.
     *
     * @param string $permalink Original permalink.
     * @param WP_Post $post Post object.
     * @return string
     */
    public function filter_post_link($permalink, $post)
    {
        $current = $this->languages->get_current();
        if (!$current) {
            return $permalink;
        }

        $default = $this->languages->get_default();
        if ($default && (int)$current->id === (int)$default->id) {
            return $permalink;
        }

        // Guard: skip if the URL already contains a recognized language prefix.
        if ($this->url_has_language_prefix($permalink)) {
            return $permalink;
        }

        // Try to use translated slug.
        $translated_slug = $this->get_translated_slug($post->ID, $post->post_type, $current->id);
        if ($translated_slug) {
            $permalink = str_replace($post->post_name, $translated_slug, $permalink);
        }

        // Subdomain mode: swap domain.
        if ($this->is_subdomain_mode()) {
            $site_url = get_site_url();
            $site_host = wp_parse_url($site_url, PHP_URL_HOST);
            $scheme = is_ssl() ? 'https://' : 'http://';
            $relative = substr($permalink, strlen($scheme . $site_host));
            return $scheme . $current->code . '.' . $site_host . $relative;
        }

        // Path prefix mode.
        $site_url = $this->get_real_site_url();
        $relative = substr($permalink, strlen($site_url));

        return $site_url . '/' . $current->code . $relative;
    }

    /**
     * Add language prefix to term links.
     *
     * @param string $termlink Term link URL.
     * @param object $term Term object.
     * @param string $taxonomy Taxonomy name.
     * @return string
     */
    public function filter_term_link($termlink, $term, $taxonomy)
    {
        $current = $this->languages->get_current();
        if (!$current) {
            return $termlink;
        }

        $default = $this->languages->get_default();
        if ($default && (int)$current->id === (int)$default->id) {
            return $termlink;
        }

        // Guard: skip if the URL already contains a recognized language prefix.
        if ($this->url_has_language_prefix($termlink)) {
            return $termlink;
        }

        $site_url = $this->get_real_site_url();
        $relative = substr($termlink, strlen($site_url));

        return $site_url . '/' . $current->code . $relative;
    }

    /**
     * Check if a URL already contains a language prefix in its path.
     *
     * Prevents double-prefixing when a URL is filtered more than once
     * or when a caller manually prepends a language code before passing
     * to home_url() / get_permalink().
     *
     * @param string $url Full URL to check.
     * @return bool
     */
    private function url_has_language_prefix($url)
    {
        $active = $this->languages->get_active();
        if (empty($active)) {
            return false;
        }

        $codes = wp_list_pluck($active, 'code');
        $path = wp_parse_url($url, PHP_URL_PATH);
        if (empty($path)) {
            return false;
        }

        $path = trim($path, '/');
        $seg = explode('/', $path);
        if (empty($seg[0])) {
            return false;
        }

        return in_array($seg[0], $codes, true);
    }
}
