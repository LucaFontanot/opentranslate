<?php
/**
 * Languages management — CRUD for configured site languages.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Languages class.
 */
class Languages
{

    /**
     * Cache of all active languages.
     *
     * @var array|null
     */
    private $active_languages = null;

    /**
     * Default language object cache (full row).
     *
     * @var object|null
     */
    private $default_language = null;

    /**
     * Default language ID cache.
     *
     * @var int|null
     */
    private $default_language_id = null;

    /**
     * Current language object cache.
     *
     * @var object|null
     */
    private $current_language = null;

    /**
     * Constructor — hooks into language detection.
     */
    public function __construct()
    {
        add_action('parse_request', array($this, 'detect_language'), 1);
    }

    /**
     * Get all languages, optionally filtered by status.
     *
     * @param string $status 'active', 'draft', or 'any'.
     * @return array Array of language objects.
     */
    public function get_all($status = 'active')
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_languages';

        if ('any' === $status) {
            // phpcs:ignore WordPress.DB.PreparedSQL
            $results = $wpdb->get_results("SELECT * FROM {$table} ORDER BY sort_order ASC, id ASC");
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL
            $results = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE status = %s ORDER BY sort_order ASC, id ASC", $status));
        }

        return $results ?: array();
    }

    /**
     * Get active languages only.
     *
     * @return array
     */
    public function get_active()
    {
        if (null !== $this->active_languages) {
            return $this->active_languages;
        }
        $this->active_languages = $this->get_all('active');
        return $this->active_languages;
    }

    /**
     * Get a single language by ID.
     *
     * @param int $id Language ID.
     * @return object|null
     */
    public function get_by_id($id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_languages';
        // phpcs:ignore WordPress.DB.PreparedSQL
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
    }

    /**
     * Get a language by its code (e.g. 'en', 'it').
     *
     * @param string $code Language code.
     * @return object|null
     */
    public function get_by_code($code)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_languages';
        // phpcs:ignore WordPress.DB.PreparedSQL
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE code = %s", $code));
    }

    /**
     * Get the default language.
     *
     * Cached at instance level — this query was being called 13,115+ times
     * per request because is_default(), detect_language(), get_default_id(),
     * and get_default_code() all hit it without caching.
     *
     * @return object|null
     */
    public function get_default()
    {
        if (null !== $this->default_language) {
            return $this->default_language;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_languages';
        // phpcs:ignore WordPress.DB.PreparedSQL
        $this->default_language = $wpdb->get_row("SELECT * FROM {$table} WHERE is_default = 1 LIMIT 1");
        return $this->default_language;
    }

    /**
     * Get the default language ID.
     *
     * @return int
     */
    public function get_default_id()
    {
        if (null !== $this->default_language_id) {
            return $this->default_language_id;
        }
        $default = $this->get_default();
        $this->default_language_id = $default ? (int)$default->id : 0;
        return $this->default_language_id;
    }

    /**
     * Get the default language code.
     *
     * @return string
     */
    public function get_default_code()
    {
        $default = $this->get_default();
        return $default ? $default->code : '';
    }

    /**
     * Insert a new language.
     *
     * @param array $data Language data (code, locale, name, flag, is_rtl, sort_order, status).
     * @return int|false Inserted ID or false on failure.
     */
    public function insert($data)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_languages';

        $inserted = $wpdb->insert(
            $table,
            array(
                'code' => sanitize_key($data['code']),
                'locale' => sanitize_text_field($data['locale']),
                'name' => sanitize_text_field($data['name']),
                'flag' => sanitize_text_field($data['flag'] ?? ''),
                'is_default' => (int)($data['is_default'] ?? 0),
                'is_rtl' => (int)($data['is_rtl'] ?? 0),
                'sort_order' => (int)($data['sort_order'] ?? 0),
                'status' => in_array($data['status'] ?? 'active', array('active', 'draft'), true) ? $data['status'] : 'active',
            ),
            array('%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s')
        );

        if ($inserted) {
            $this->active_languages = null; // Bust cache.
            $this->default_language = null;
            $this->default_language_id = null;

            // Flush rewrite rules so the new language code is recognised
            // in URL prefixes (e.g. /fr/...).
            flush_rewrite_rules();

            return $wpdb->insert_id;
        }

        return false;
    }

    /**
     * Update an existing language.
     *
     * @param int $id Language ID.
     * @param array $data Data to update.
     * @return bool
     */
    public function update($id, $data)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_languages';

        $fields = array();
        $format = array();

        $allowed = array('code', 'locale', 'name', 'flag', 'is_default', 'is_rtl', 'sort_order', 'status');
        foreach ($allowed as $key) {
            if (array_key_exists($key, $data)) {
                if ('is_default' === $key || 'is_rtl' === $key || 'sort_order' === $key) {
                    $fields[$key] = (int)$data[$key];
                    $format[] = '%d';
                } elseif ('status' === $key) {
                    $fields[$key] = in_array($data[$key], array('active', 'draft'), true) ? $data[$key] : 'active';
                    $format[] = '%s';
                } else {
                    $fields[$key] = sanitize_text_field($data[$key]);
                    $format[] = '%s';
                }
            }
        }

        if (empty($fields)) {
            return false;
        }

        $updated = $wpdb->update($table, $fields, array('id' => $id), $format, array('%d'));

        $this->active_languages = null;
        $this->default_language = null;
        $this->default_language_id = null;

        // Flush rewrite rules when code or status changes — the
        // language-prefix regex must stay in sync with active codes.
        if (array_key_exists('code', $fields) || array_key_exists('status', $fields)) {
            flush_rewrite_rules();
        }

        return false !== $updated;
    }

    /**
     * Delete a language and its translations.
     *
     * @param int $id Language ID.
     * @return bool
     */
    public function delete($id)
    {
        global $wpdb;

        $language = $this->get_by_id($id);
        if (!$language) {
            return false;
        }

        // Don't delete the default language.
        if ($language->is_default) {
            return false;
        }

        // Delete translations for this language.
        $wpdb->delete($wpdb->prefix . 'wpot_translations', array('language_id' => $id), array('%d'));
        // Delete slugs for this language.
        $wpdb->delete($wpdb->prefix . 'wpot_slugs', array('language_id' => $id), array('%d'));
        // Delete media translations for this language.
        $wpdb->delete($wpdb->prefix . 'wpot_media', array('language_id' => $id), array('%d'));
        // Delete full content versions for this language.
        $wpdb->delete($wpdb->prefix . 'wpot_content', array('language_id' => $id), array('%d'));
        // Delete the language itself.
        $deleted = $wpdb->delete($wpdb->prefix . 'wpot_languages', array('id' => $id), array('%d'));

        $this->active_languages = null;
        $this->default_language = null;
        $this->default_language_id = null;
        $this->current_language = null;

        // Flush rewrite rules to remove this language from URL patterns.
        flush_rewrite_rules();

        return false !== $deleted;
    }

    /**
     * Set a language as the default.
     *
     * @param int $id Language ID.
     * @return bool
     */
    public function set_default($id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_languages';

        // Unset existing default.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->update($table, array('is_default' => 0), array('is_default' => 1), array('%d'), array('%d'));

        // Set new default.
        $updated = $wpdb->update($table, array('is_default' => 1), array('id' => $id), array('%d'), array('%d'));

        $this->default_language = null;
        $this->default_language_id = null;

        return false !== $updated;
    }

    /**
     * Count active languages.
     *
     * @return int
     */
    public function count_active()
    {
        return count($this->get_active());
    }

    /**
     * Detect the current language from URL, cookie, or header.
     */
    public function detect_language()
    {
        // Skip for admin unless on a specific admin-ajax action.
        if (is_admin() && !wp_doing_ajax()) {
            return;
        }

        $active_languages = $this->get_active();
        if (empty($active_languages)) {
            return;
        }

        $default_lang = $this->get_default();
        if (!$default_lang) {
            return;
        }

        $lang_code = null;

        // 1. Detect from URL prefix (handled by Rewrite class already).
        //
        // IMPORTANT: At parse_request time, get_query_var() reads from
        // $wp_query->query_vars which has NOT yet been populated with the
        // rewrite match — that happens later in query_posts().  The
        // matched value is already in $wp->query_vars though, so read it
        // directly from there.
        global $wp;
        $url_lang = isset($wp->query_vars['wpot_lang']) ? $wp->query_vars['wpot_lang'] : '';
        if (!$url_lang && isset($GLOBALS['wp_query']) && $GLOBALS['wp_query'] instanceof \WP_Query) {
            // Fallback: later in the request lifecycle (e.g. when called
            // via get_current() from template_redirect), $wp_query is
            // already populated so get_query_var() works fine.
            $url_lang = get_query_var('wpot_lang', '');
        }
        if ($url_lang) {
            $lang = $this->get_by_code($url_lang);
            if ($lang && 'active' === $lang->status) {
                $lang_code = $lang->code;
            }
        }

        // 2. Detect from subdomain (if subdomain mode active).
        if (!$lang_code && 'subdomain' === get_option('wpot_url_mode', 'prefix')) {
            $rewrite = Core::instance()->get_module('rewrite');
            if ($rewrite) {
                $subdomain_lang = $rewrite->detect_from_subdomain();
                if ($subdomain_lang) {
                    $lang_code = $subdomain_lang->code;
                }
            }
        }

        // 3. No language marker in URL → default language.
        //    Cookie is deliberately NOT consulted here. If the URL carries no
        //    prefix/subdomain, the user is on the default-language version of
        //    the site. A stale cookie from a previous language switch must not
        //    override that. The one-time Accept-Language redirect for first
        //    visitors is handled by Rewrite::maybe_redirect_to_language().
        if (!$lang_code) {
            $lang_code = $default_lang->code;
        }

        // Update the persistent cookie when:
        // - URL has an explicit language prefix/subdomain, OR
        // - The user explicitly switched via the language switcher
        //   (wpot_lang_switched query parameter).
        // We do NOT update on a plain default-language fallback so that
        // maybe_redirect_to_language() can still redirect a returning
        // visitor based on their stored preference.
        if (!is_admin() && $lang_code) {
            if ($lang_code !== $default_lang->code || isset($_GET['wpot_lang_switched'])) {
                $this->set_language_cookie($lang_code);
            }
        }

        $this->current_language = $this->get_by_code($lang_code);

        // Set the WordPress locale for this language.
        if ($this->current_language && !is_admin()) {
            switch_to_locale($this->current_language->locale);
        }
    }

    /**
     * Get the current language object.
     *
     * @return object|null
     */
    public function get_current()
    {
        if (null === $this->current_language) {
            $this->detect_language();
        }
        return $this->current_language;
    }

    /**
     * Get the current language code.
     *
     * @return string
     */
    public function get_current_code()
    {
        $current = $this->get_current();
        return $current ? $current->code : '';
    }

    /**
     * Get the current language ID.
     *
     * @return int
     */
    public function get_current_id()
    {
        $current = $this->get_current();
        return $current ? (int)$current->id : 0;
    }

    /**
     * Set the language cookie for a given language code.
     *
     * @param string $code Language code.
     * @param int $expires_days Cookie lifetime in days (default 30).
     */
    public function set_language_cookie($code, $expires_days = 30)
    {
        if (!headers_sent()) {
            $expires = time() + ($expires_days * DAY_IN_SECONDS);
            setcookie(
                'wpot_language',
                sanitize_key($code),
                array(
                    'expires' => $expires,
                    'path' => COOKIEPATH ?: '/',
                    'domain' => COOKIE_DOMAIN,
                    'secure' => is_ssl(),
                    'httponly' => false,
                    'samesite' => 'Lax',
                )
            );
        }
    }

    /**
     * Set the current language directly (bypasses detection).
     *
     * Used when the language is determined outside of detect_language(),
     * e.g. from a translated slug lookup.
     *
     * @param object $lang Language object from get_by_code() / get_by_id().
     */
    public function set_current($lang)
    {
        $this->current_language = $lang;

        if ($lang && !is_admin()) {
            switch_to_locale($lang->locale);
        }
    }

    /**
     * Check if we're currently on the default language.
     *
     * @return bool
     */
    public function is_default()
    {
        $current = $this->get_current();
        $default = $this->get_default();
        return $current && $default && (int)$current->id === (int)$default->id;
    }

    /**
     * Parse Accept-Language header and return best matching language code.
     *
     * @param string $header Accept-Language header value.
     * @return string|null
     */
    private function parse_accept_language($header)
    {
        $active_codes = wp_list_pluck($this->get_active(), 'code');

        // Parse header: "en-US,en;q=0.9,it;q=0.8"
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
}
