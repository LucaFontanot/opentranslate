<?php
/**
 * String store — CRUD for strings and translations, runtime translation injection.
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
     * Eliminates duplicate DB queries during save_post extraction and
     * render_block translation lookups.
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

        // Runtime translation injection.
        add_filter('render_block', array($this, 'translate_block'), 10, 2);
        add_filter('the_content', array($this, 'translate_content_fallback'), 20);
        add_filter('the_title', array($this, 'translate_title'), 10, 2);
        add_filter('get_post_metadata', array($this, 'translate_meta'), 10, 4);

        // Inject data-wpot-id attributes in editor mode.
        if ($this->is_editor_mode()) {
            add_filter('render_block', array($this, 'inject_editor_attributes'), 5, 2);
            add_action('wp_enqueue_scripts', array($this, 'enqueue_editor_assets'));
        }
    }

    /**
     * Check if we're in visual editor mode.
     *
     * @return bool
     */
    public function is_editor_mode()
    {
        return isset($_GET['wpot_editor']) && current_user_can('manage_options');
    }

    /**
     * Preload all strings for a given object_id into the in-memory cache.
     *
     * Called before extraction loops to turn N individual SELECT queries
     * (one per find_or_create_string call) into a single batch query.
     * After preloading, find_or_create_string hits the in-memory cache
     * for every existing string — only genuinely new strings need an INSERT.
     *
     * @param int $object_id Object ID (post_id, term_id, etc.).
     */
    public function preload_for_object($object_id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_strings';
        // phpcs:ignore WordPress.DB.PreparedSQL
        $results = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} WHERE object_id = %d", $object_id)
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
     * Apply all available translations for a given language to HTML content.
     *
     * Used by the Gutenberg editor REST endpoint to reconstruct translated
     * post content from individually translated strings.
     *
     * @param string $html        Original HTML content.
     * @param int    $language_id Target language ID.
     * @return string HTML with translations applied.
     */
    public function apply_translations($html, $language_id)
    {
        $translations = $this->cache->get_translations_for_language($language_id);
        if (empty($translations)) {
            return $html;
        }

        if (null === $this->string_map) {
            $this->string_map = $this->cache->get('string_map', array());
        }
        if (empty($this->string_map)) {
            return $html;
        }

        global $wpdb;
        $strings_table = $wpdb->prefix . 'wpot_strings';

        // Build replacement map: original_text => translated_text.
        $replacements = array();

        foreach ($translations as $string_id => $translated_text) {
            if (empty($translated_text)) {
                continue;
            }

            // Use a static cache for string details within this request.
            static $string_details = array();
            if (!isset($string_details[$string_id])) {
                // phpcs:ignore WordPress.DB.PreparedSQL
                $string_details[$string_id] = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT original_text, context FROM {$strings_table} WHERE id = %d",
                        $string_id
                    )
                );
            }

            $detail = $string_details[$string_id];
            if ($detail && !empty($detail->original_text)) {
                // Only replace if the string actually appears in the HTML.
                if (false !== strpos($html, $detail->original_text)) {
                    $replacements[$detail->original_text] = array(
                        'translated' => $translated_text,
                        'segment' => $this->is_html_segment_string($detail->context),
                    );
                }
            }
        }

        return $this->apply_replacements($html, $replacements);
    }

    /**
     * Whether a string context refers to a per-segment custom HTML string.
     *
     * @param string $context String context.
     * @return bool
     */
    private function is_html_segment_string($context)
    {
        return false !== strpos((string)$context, ':block:core/html:text:');
    }

    /**
     * Apply a replacement map to HTML.
     *
     * Custom HTML segment strings are short text runs (e.g. "and", "it")
     * that must only match at word boundaries — a plain str_replace would
     * corrupt "hand" when translating "and".  Everything else keeps the
     * original str_replace semantics so existing translations are unaffected.
     *
     * @param string $html         HTML content.
     * @param array  $replacements Map of original => {translated, segment}.
     * @return string
     */
    private function apply_replacements($html, $replacements)
    {
        // Sort by length descending to avoid partial replacements.
        uksort($replacements, function ($a, $b) {
            return strlen($b) - strlen($a);
        });

        foreach ($replacements as $original => $entry) {
            if ($entry['segment']) {
                // Match only when flanked by non-word characters (or nothing).
                $pattern = '/(?<![\p{L}\p{N}_])' . preg_quote($original, '/') . '(?![\p{L}\p{N}_])/u';
                $translated = $entry['translated'];
                $html = preg_replace_callback(
                    $pattern,
                    function () use ($translated) {
                        return $translated;
                    },
                    $html
                );
            } else {
                $html = str_replace($original, $entry['translated'], $html);
            }
        }

        return $html;
    }

    /**
     * Translate a Gutenberg block via render_block filter.
     *
     * @param string $block_content Rendered block HTML.
     * @param array $block Block data.
     * @return string
     */
    public function translate_block($block_content, $block)
    {
        // Skip admin but NOT editor mode — we want translations shown in the visual editor.
        if (is_admin() && !$this->is_editor_mode()) {
            return $block_content;
        }

        // Skip if no text.
        $stripped = wp_strip_all_tags(trim($block_content));
        if (empty($stripped)) {
            return $block_content;
        }

        $this->load_request_translations();
        if (empty($this->request_translations)) {
            return $block_content;
        }

        // Build context from block info.
        $block_name = $block['blockName'] ?? 'unknown';
        $context = 'block:' . $block_name;

        // Try to translate inner text nodes.
        // Match text nodes in the HTML that are known strings.
        $block_content = $this->replace_known_strings_in_html($block_content, $context);

        return $block_content;
    }

    /**
     * Fallback content translation for non-block content.
     *
     * @param string $content Post content.
     * @return string
     */
    public function translate_content_fallback($content)
    {
        // Apply translations in editor mode too.
        if (is_admin() && !$this->is_editor_mode()) {
            return $content;
        }

        global $post;
        if (!$post) {
            return $content;
        }

        $this->load_request_translations();
        if (empty($this->request_translations)) {
            return $content;
        }

        $context = 'post:' . $post->ID . ':content';
        return $this->replace_known_strings_in_html($content, $context);
    }

    /**
     * Replace known translatable strings in HTML content.
     *
     * @param string $html HTML content.
     * @param string $context Base context for matching.
     * @return string
     */
    private function replace_known_strings_in_html($html, $context = '')
    {
        // Get all known strings and their translations.
        // We build a map of original_text => translated_text for fast replacement.
        global $wpdb;
        $strings_table = $wpdb->prefix . 'wpot_strings';
        $transl_table = $wpdb->prefix . 'wpot_translations';
        $current_lang = $this->languages->get_current();

        if (!$current_lang) {
            return $html;
        }

        // Use the request-level string map (loaded once, no transient hit).
        if (null === $this->string_map) {
            $this->string_map = $this->cache->get('string_map', array());
        }
        $str_ids = array_values($this->string_map);

        if (empty($str_ids) || empty($this->request_translations)) {
            return $html;
        }

        // Build replacement map: original_text => translated_text.
        $replacements = array();
        foreach ($this->request_translations as $string_id => $translated) {
            // We need the original text for this string_id.
            // This is a reverse lookup — we already have string_id, need original_text.
            // The map is hash => string_id, so we need string_id => original_text.
            // Let's use a request-level cache for string details.
            static $string_details = array();

            if (!isset($string_details[$string_id])) {
                // phpcs:ignore WordPress.DB.PreparedSQL
                $string_details[$string_id] = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT original_text, context FROM {$strings_table} WHERE id = %d",
                        $string_id
                    )
                );
            }

            $detail = $string_details[$string_id];
            if ($detail && !empty($translated)) {
                // Only replace if the string actually appears in the HTML.
                if (false !== strpos($html, $detail->original_text)) {
                    $replacements[$detail->original_text] = array(
                        'translated' => $translated,
                        'segment' => $this->is_html_segment_string($detail->context),
                    );
                }
            }
        }

        return $this->apply_replacements($html, $replacements);
    }

    /**
     * Translate post title.
     *
     * @param string $title Post title.
     * @param int $post_id Post ID.
     * @return string
     */
    public function translate_title($title, $post_id = 0)
    {
        // Skip admin but NOT editor mode.
        if ((is_admin() && !$this->is_editor_mode()) || empty($title)) {
            return $title;
        }

        $context = 'post:' . $post_id . ':title';
        $translated = $this->get_translation($title, $context);

        return $translated ?: $title;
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

        if (is_admin() || $this->is_editor_mode()) {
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
     * Inject data-wpot-id attributes for visual editor.
     *
     * @param string $block_content Block HTML.
     * @param array $block Block data.
     * @return string
     */
    public function inject_editor_attributes($block_content, $block)
    {
        $stripped = wp_strip_all_tags(trim($block_content));
        if (empty($stripped)) {
            return $block_content;
        }

        $original_text = $stripped;
        $block_name = $block['blockName'] ?? 'unknown';
        $context = 'block:' . $block_name;
        $hash = md5($original_text . $context);

        // Find or create the string record.
        $string = $this->find_or_create_string($original_text, $context, 'content');
        if (!$string) {
            return $block_content;
        }

        // Determine display text: use translation for current editor language if available.
        $display_text = $original_text;
        $translated = '';
        $transl_status = '';

        $editor_lang_id = $this->get_editor_language_id();
        if ($editor_lang_id) {
            $existing = $this->translate($string->id, $editor_lang_id);
            if ($existing && !empty($existing->translated_text)) {
                $display_text = $existing->translated_text;
                $translated = $existing->translated_text;
                $transl_status = $existing->status;
            }
        }

        $attrs = ' data-wpot-id="' . esc_attr($string->id) . '"';
        $attrs .= ' data-wpot-hash="' . esc_attr($hash) . '"';
        $attrs .= ' data-wpot-original="' . esc_attr($original_text) . '"';
        if ($transl_status) {
            $attrs .= ' data-wpot-translated="' . esc_attr($transl_status) . '"';
        }
        if ($translated) {
            $attrs .= ' data-wpot-translated-text="' . esc_attr($translated) . '"';
        }

        $block_content = str_replace(
            $original_text,
            '<span' . $attrs . '>' . esc_html($display_text) . '</span>',
            $block_content
        );

        return $block_content;
    }

    /**
     * Get the editor language ID from the query parameter or fallback to current language.
     *
     * @return int|null Language ID or null if no language context is available.
     */
    public function get_editor_language_id()
    {
        // Use explicit editor language parameter if set.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['wpot_editor_lang'])) {
            $lang_id = (int)$_GET['wpot_editor_lang'];
            if ($lang_id > 0) {
                return $lang_id;
            }
        }

        // Fallback: current detected language.
        $current = $this->languages->get_current();
        return $current ? (int)$current->id : null;
    }

    /**
     * Enqueue the visual editor script and localize data.
     */
    public function enqueue_editor_assets()
    {
        wp_enqueue_script(
            'wpot-editor',
            WPOT_URL . 'assets/js/editor.js',
            array(),
            WPOT_VERSION,
            true
        );

        $editor_lang_id = $this->get_editor_language_id();
        $current_lang = $this->languages->get_current();
        $default_lang = $this->languages->get_default();
        $all_languages = $this->languages->get_active();

        $languages_data = array_map(
            function ($lang) use ($default_lang) {
                return array(
                    'id' => (int)$lang->id,
                    'code' => $lang->code,
                    'name' => $lang->name,
                    'isDefault' => $default_lang && (int)$lang->id === (int)$default_lang->id,
                );
            },
            $all_languages
        );

        wp_localize_script(
            'wpot-editor',
            'wpotEditor',
            array(
                'apiUrl' => rest_url('wpot/v1/'),
                'nonce' => wp_create_nonce('wp_rest'),
                'currentLanguageId' => $current_lang ? (int)$current_lang->id : 0,
                'defaultLanguageId' => $default_lang ? (int)$default_lang->id : 0,
                'editorLanguageId' => $editor_lang_id ?: ($current_lang ? (int)$current_lang->id : 0),
                'languages' => $languages_data,
            )
        );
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
