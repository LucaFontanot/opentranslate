<?php
/**
 * String store — CRUD for strings and translations (gettext, menus, SEO meta).
 *
 * Post content/title/excerpt are NOT string-translated anymore — full
 * per-language versions are stored by Content_Store and swapped in via the
 * the_posts filter. The only remaining runtime string injection here is
 * translate_meta() for SEO meta fields.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * String_Store class.
 */
class String_Store
{

    /**
     * Cache instance.
     *
     * @var Cache
     */
    private $cache;

    /**
     * Languages instance.
     *
     * @var Languages
     */
    private $languages;

    /**
     * In-memory string cache for the current request (hash|context => string object).
     *
     * Eliminates duplicate DB queries during gettext/menu/SEO string lookups.
     *
     * @var array<string, object>
     */
    private $string_cache = array();

    /**
     * In-memory translation cache for the current request (string_id => translated_text).
     *
     * @var array|null
     */
    private $request_translations = null;

    /**
     * In-memory hash→string_id map, loaded once per request.
     *
     * Avoids 61 get_transient() calls to fetch the string_map when many
     * gettext strings don't exist in the DB yet and the map stays empty.
     *
     * @var array|null
     */
    private $string_map = null;

    /**
     * Sentinel value for negative caching in string_cache (string not in DB).
     *
     * @var string
     */
    const NULL_SENTINEL = '__WPOT_NULL__';

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->cache = Core::instance()->get_module('cache');
        $this->languages = Core::instance()->get_module('languages');

        // String-level translation is now limited to post META (SEO fields).
        // Post content/title/excerpt are served as full per-language versions
        // by Content_Store via the the_posts filter — no render-time string
        // rewriting of content.
        add_filter('get_post_metadata', array($this, 'translate_meta'), 10, 4);
    }

    /**
     * Preload all strings of a given source_type into the in-memory cache.
     *
     * For gettext strings (source_type='gettext', object_id IS NULL), this
     * turns 1300+ individual SELECT queries — one per __() / translate() call
     * during WordPress bootstrap — into a single batch query.
     *
     * @param string $source_type Source type to preload (e.g. 'gettext', 'menu').
     */
    public function preload_for_source_type($source_type)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_strings';
        // phpcs:ignore WordPress.DB.PreparedSQL
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE source_type = %s AND object_id IS NULL",
                $source_type
            )
        );
        if (empty($results)) {
            return;
        }
        foreach ($results as $row) {
            $cache_key = $row->original_hash . '|' . $row->context;
            if (!isset($this->string_cache[$cache_key])) {
                $this->string_cache[$cache_key] = $row;
            }
        }
    }

    /**
     * Find or create a string record by original text and context.
     *
     * @param string $original_text The original text.
     * @param string $context Context identifier (e.g. "post:123:title").
     * @param string $source_type Content type.
     * @param int $object_id Optional related object ID.
     * @param string $domain Optional text domain.
     * @return object|null String record.
     */
    public function find_or_create_string($original_text, $context = '', $source_type = 'content', $object_id = null, $domain = null)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_strings';

        $hash = md5($original_text . $context);
        $context = $context ?: '';
        $cache_key = $hash . '|' . $context;

        // Check request-level in-memory cache first.
        if (isset($this->string_cache[$cache_key])) {
            return $this->string_cache[$cache_key];
        }

        // Try to find existing.
        // phpcs:ignore WordPress.DB.PreparedSQL
        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE original_hash = %s AND context = %s",
                $hash,
                $context
            )
        );

        if ($existing) {
            $this->string_cache[$cache_key] = $existing;
            return $existing;
        }

        // Insert new.
        $inserted = $wpdb->insert(
            $table,
            array(
                'original_hash' => $hash,
                'original_text' => $original_text,
                'context' => $context,
                'source_type' => $source_type,
                'object_id' => $object_id,
                'domain' => $domain,
            ),
            array('%s', '%s', '%s', '%s', '%d', '%s')
        );

        if (!$inserted) {
            return null;
        }

        $result = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $wpdb->insert_id)
        );
        if ($result) {
            $this->string_cache[$cache_key] = $result;
        }
        return $result;
    }

    /**
     * Get a string by its hash and context.
     *
     * @param string $hash MD5 hash.
     * @param string $context Context.
     * @return object|null
     */
    public function get_string_by_hash($hash, $context = '')
    {
        $context = $context ?: '';
        $cache_key = $hash . '|' . $context;

        if (isset($this->string_cache[$cache_key])) {
            $cached = $this->string_cache[$cache_key];
            // Negative cache: string was already looked up and doesn't exist.
            if (self::NULL_SENTINEL === $cached) {
                return null;
            }
            return $cached;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'wpot_strings';
        // phpcs:ignore WordPress.DB.PreparedSQL
        $result = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE original_hash = %s AND context = %s",
                $hash,
                $context
            )
        );
        if ($result) {
            $this->string_cache[$cache_key] = $result;
        } else {
            // Negative cache: remember this string doesn't exist in DB.
            $this->string_cache[$cache_key] = self::NULL_SENTINEL;
        }
        return $result;
    }

    /**
     * Get all strings, optionally filtered.
     *
     * @param array $args Query args (source_type, domain, status, search, offset, limit).
     * @return array
     */
    public function get_strings($args = array())
    {
        global $wpdb;
        $strings_table = $wpdb->prefix . 'wpot_strings';
        $transl_table = $wpdb->prefix . 'wpot_translations';

        $where = array('1=1');
        $prepare = array();

        if (!empty($args['source_type'])) {
            $where[] = 's.source_type = %s';
            $prepare[] = $args['source_type'];
        }
        if (!empty($args['domain'])) {
            $where[] = 's.domain = %s';
            $prepare[] = $args['domain'];
        }
        if (!empty($args['search'])) {
            $where[] = 's.original_text LIKE %s';
            $prepare[] = '%' . $wpdb->esc_like($args['search']) . '%';
        }

        $limit = isset($args['limit']) ? (int)$args['limit'] : 50;
        $offset = isset($args['offset']) ? (int)$args['offset'] : 0;

        $where_clause = implode(' AND ', $where);

        // phpcs:ignore WordPress.DB.PreparedSQL
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT s.* FROM {$strings_table} s WHERE {$where_clause} ORDER BY s.id DESC LIMIT %d OFFSET %d",
                array_merge($prepare, array($limit, $offset))
            )
        );
    }

    /**
     * Count strings with optional filtering.
     *
     * @param array $args Query args.
     * @return int
     */
    public function count_strings($args = array())
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_strings';

        $where = array('1=1');
        $prepare = array();

        if (!empty($args['source_type'])) {
            $where[] = 'source_type = %s';
            $prepare[] = $args['source_type'];
        }
        if (!empty($args['domain'])) {
            $where[] = 'domain = %s';
            $prepare[] = $args['domain'];
        }
        if (!empty($args['search'])) {
            $where[] = 'original_text LIKE %s';
            $prepare[] = '%' . $wpdb->esc_like($args['search']) . '%';
        }

        $where_clause = implode(' AND ', $where);

        // phpcs:ignore WordPress.DB.PreparedSQL
        return (int)$wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE {$where_clause}",
                $prepare
            )
        );
    }

    /**
     * Get or set a translation.
     *
     * @param int $string_id String ID.
     * @param int $language_id Language ID.
     * @param string $translated_text Translation text (null to only get).
     * @param string $status 'untranslated', 'draft', or 'translated'.
     * @return object|null Translation record or null.
     */
    public function translate($string_id, $language_id, $translated_text = null, $status = 'translated')
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_translations';

        if (null === $translated_text) {
            // Get existing translation.
            // phpcs:ignore WordPress.DB.PreparedSQL
            return $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE string_id = %d AND language_id = %d",
                    $string_id,
                    $language_id
                )
            );
        }

        // Upsert translation.
        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE string_id = %d AND language_id = %d",
                $string_id,
                $language_id
            )
        );

        $data = array(
            'translated_text' => $translated_text,
            'status' => $status,
            'updated_at' => current_time('mysql'),
            'updated_by' => get_current_user_id(),
        );
        $formats = array('%s', '%s', '%s', '%d');

        if ($existing) {
            $wpdb->update($table, $data, array('id' => $existing), $formats, array('%d'));
        } else {
            $data['string_id'] = $string_id;
            $data['language_id'] = $language_id;
            $formats[] = '%d';
            $formats[] = '%d';
            $wpdb->insert($table, $data, $formats);
        }

        // Invalidate cache.
        $this->cache->invalidate_translations($language_id);
        $this->request_translations = null;

        return $this->translate($string_id, $language_id);
    }

    /**
     * Bulk save translations.
     *
     * @param array $translations Array of {string_id, language_id, translated_text, status}.
     * @return int Number of translations saved.
     */
    public function bulk_translate($translations)
    {
        $count = 0;
        foreach ($translations as $t) {
            $result = $this->translate(
                $t['string_id'],
                $t['language_id'],
                $t['translated_text'],
                $t['status'] ?? 'translated'
            );
            if ($result) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Delete a translation.
     *
     * @param int $string_id String ID.
     * @param int $language_id Language ID.
     * @return bool
     */
    public function delete_translation($string_id, $language_id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_translations';

        $deleted = $wpdb->delete(
            $table,
            array(
                'string_id' => $string_id,
                'language_id' => $language_id,
            ),
            array('%d', '%d')
        );

        $this->cache->invalidate_translations($language_id);
        $this->request_translations = null;

        return false !== $deleted;
    }

    /**
     * Load all translations for the current language into memory.
     */
    private function load_request_translations()
    {
        if (null !== $this->request_translations) {
            return;
        }

        // Do not attempt language detection before parse_request has run.
        // The URL prefix / subdomain is not yet parsed this early in the
        // request lifecycle, so detect_language() would always fall through
        // to the default and we would bail on the is_default() check below.
        // Waiting costs nothing — the next gettext filter call after
        // parse_request will trigger this method again and succeed.
        if (!did_action('parse_request')) {
            return;
        }

        $current_lang = $this->languages->get_current();
        if (!$current_lang) {
            $this->request_translations = array();
            return;
        }

        // Skip for default language — no translation needed.
        // IMPORTANT: Do NOT cache the empty state (request_translations = array()).
        // The current language may be detected later in the request (e.g. via
        // URL prefix at parse_request), and caching an empty array here would
        // prevent a reload once the language is known.
        if ($this->languages->is_default()) {
            return;
        }

        $this->request_translations = $this->cache->get_translations_for_language($current_lang->id);
    }

    /**
     * Get the translation for a given original text.
     *
     * @param string   $original_text Original text.
     * @param string   $context       Context (default: '').
     * @param int|null $language_id   Optional. Specific language ID to look up.
     *                                When provided, bypasses current-language detection.
     * @return string|null Translated text or null if not available.
     */
    public function get_translation($original_text, $context = '', $language_id = null)
    {
        $hash = md5($original_text . $context);

        // Load the hash→string_id map once per request.  Without this
        // request-level property, every get_translation() call hits
        // Cache::get('string_map') → get_transient() → autoload check
        // on wp_options, even when the map is empty because the string
        // hasn't been recorded yet.
        if (null === $this->string_map) {
            $this->string_map = $this->cache->get('string_map', array());
        }

        if (!isset($this->string_map[$hash])) {
            $string = $this->get_string_by_hash($hash, $context);
            if (!$string) {
                return null;
            }
            $this->string_map[$hash] = (int)$string->id;
            $this->cache->set('string_map', $this->string_map, HOUR_IN_SECONDS);
        }

        $string_id = $this->string_map[$hash];

        // When a specific language is requested, load translations for that
        // language directly — bypasses the current-language detection used
        // by load_request_translations().
        if (null !== $language_id) {
            $translations = $this->cache->get_translations_for_language($language_id);
            return $translations[$string_id] ?? null;
        }

        $this->load_request_translations();
        return $this->request_translations[$string_id] ?? null;
    }

    /**
     * Translate post meta values (for SEO plugins).
     *
     * @param mixed $value Meta value (null = not yet filtered).
     * @param int $object_id Object ID.
     * @param string $meta_key Meta key.
     * @param bool $single Single value flag.
     * @return mixed
     */
    public function translate_meta($value, $object_id, $meta_key, $single)
    {
        // Only translate specific SEO meta keys.
        $seo_keys = array('_yoast_wpseo_title', '_yoast_wpseo_metadesc', 'rank_math_title', 'rank_math_description');
        if (!in_array($meta_key, $seo_keys, true)) {
            return $value;
        }

        if (is_admin()) {
            return $value;
        }

        // Let WordPress fetch the original value, then translate.
        // We use a late priority so we get the actual value.
        remove_filter('get_post_metadata', array($this, 'translate_meta'), 10);
        $original = get_post_meta($object_id, $meta_key, $single);
        add_filter('get_post_metadata', array($this, 'translate_meta'), 10, 4);

        if (empty($original)) {
            return $value;
        }

        $text = is_array($original) ? reset($original) : $original;
        $context = 'post:' . $object_id . ':' . $meta_key;
        $translated = $this->get_translation($text, $context);

        if ($translated) {
            return $single ? $translated : array($translated);
        }

        return $value;
    }

    /**
     * Get translation statistics for a language.
     *
     * @param int $language_id Language ID.
     * @return array{total: int, translated: int, draft: int, untranslated: int}
     */
    public function get_stats($language_id)
    {
        global $wpdb;
        $strings_table = $wpdb->prefix . 'wpot_strings';
        $transl_table = $wpdb->prefix . 'wpot_translations';

        $total = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$strings_table}");

        $translated = (int)$wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT string_id) FROM {$transl_table} WHERE language_id = %d AND status = 'translated'",
                $language_id
            )
        );

        $draft = (int)$wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT string_id) FROM {$transl_table} WHERE language_id = %d AND status = 'draft'",
                $language_id
            )
        );

        return array(
            'total' => $total,
            'translated' => $translated,
            'draft' => $draft,
            'untranslated' => $total - $translated - $draft,
        );
    }
}
