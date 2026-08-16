<?php
/**
 * In-editor language switcher — Gutenberg tabs + classic editor fallback.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Editor class.
 */
class Editor
{

    /**
     * Languages instance.
     *
     * @var Languages
     */
    private $languages;

    /**
     * String store instance.
     *
     * @var String_Store
     */
    private $store;

    /**
     * Rewrite instance.
     *
     * @var Rewrite
     */
    private $rewrite;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->languages = Core::instance()->get_module('languages');
        $this->store = Core::instance()->get_module('string_store');
        $this->rewrite = Core::instance()->get_module('rewrite');

        // Gutenberg: plugin script + REST endpoints.
        add_action('enqueue_block_editor_assets', array($this, 'enqueue_gutenberg_assets'));

        // Classic editor: metabox fallback.
        add_action('add_meta_boxes', array($this, 'add_classic_metabox'));

        // Save translations on post save (classic editor fallback).
        add_action('save_post', array($this, 'save_translations'), 20, 2);

        // Register REST routes for content swap.
        add_action('rest_api_init', array($this, 'register_content_routes'));
    }

    /**
     * Register REST routes for post content translation.
     */
    public function register_content_routes()
    {
        // GET — load translated content for a post in a specific language.
        register_rest_route(
                'wpot/v1',
                '/post-content/(?P<post_id>\d+)',
                array(
                        'methods' => 'GET',
                        'callback' => array($this, 'rest_get_post_content'),
                        'permission_callback' => function () {
                            return current_user_can('edit_posts');
                        },
                        'args' => array(
                                'language_id' => array(
                                        'type' => 'integer',
                                        'required' => true,
                                ),
                        ),
                )
        );

        // POST — save translated content for a post in a specific language.
        register_rest_route(
                'wpot/v1',
                '/post-content/(?P<post_id>\d+)',
                array(
                        'methods' => 'POST',
                        'callback' => array($this, 'rest_save_post_content'),
                        'permission_callback' => function () {
                            return current_user_can('edit_posts');
                        },
                        'args' => array(
                                'language_id' => array(
                                        'type' => 'integer',
                                        'required' => true,
                                ),
                                'title' => array(
                                        'type' => 'string',
                                        'required' => false,
                                ),
                                'content' => array(
                                        'type' => 'string',
                                        'required' => false,
                                ),
                                'excerpt' => array(
                                        'type' => 'string',
                                        'required' => false,
                                ),
                                'blocks' => array(
                                        'type' => 'array',
                                        'required' => false,
                                ),
                        ),
                )
        );

        // GET — load ALL translations for ALL languages in ONE request.
        // Called once when the editor page opens.  Never on tab switch.
        register_rest_route(
                'wpot/v1',
                '/post-content/(?P<post_id>\d+)/all',
                array(
                        'methods' => 'GET',
                        'callback' => array($this, 'rest_get_all_translations'),
                        'permission_callback' => function () {
                            return current_user_can('edit_posts');
                        },
                )
        );

        // POST — bulk save ALL language translations in one atomic request.
        // Called once when the user presses Save/Publish, never on tab switch.
        register_rest_route(
                'wpot/v1',
                '/post-content/(?P<post_id>\d+)/bulk',
                array(
                        'methods' => 'POST',
                        'callback' => array($this, 'rest_bulk_save_post_content'),
                        'permission_callback' => function () {
                            return current_user_can('edit_posts');
                        },
                        'args' => array(
                                'translations' => array(
                                        'type' => 'array',
                                        'required' => true,
                                        'items' => array(
                                                'type' => 'object',
                                                'properties' => array(
                                                        'language_id' => array('type' => 'integer'),
                                                        'title' => array('type' => 'string'),
                                                        'content' => array('type' => 'string'),
                                                        'excerpt' => array('type' => 'string'),
                                                ),
                                        ),
                                ),
                        ),
                )
        );
    }

    /**
     * GET — load translated post content.
     *
     * @param \WP_REST_Request $request Request.
     * @return \WP_REST_Response
     */
    public function rest_get_post_content($request)
    {
        $post_id = (int)$request->get_param('post_id');
        $language_id = (int)$request->get_param('language_id');

        $post = get_post($post_id);
        if (!$post) {
            return new \WP_REST_Response(array('error' => 'Post not found'), 404);
        }

        if (!$this->languages) {
            return new \WP_REST_Response(array('error' => 'Languages module unavailable'), 500);
        }

        $default = $this->languages->get_default();
        if (!$default) {
            return new \WP_REST_Response(array('error' => 'No default language'), 500);
        }

        // Default language — return the real post data.
        if ((int)$language_id === (int)$default->id) {
            return new \WP_REST_Response(
                    array(
                            'language_id' => $default->id,
                            'is_default' => true,
                            'title' => $post->post_title,
                            'content' => $post->post_content,
                            'excerpt' => $post->post_excerpt,
                            'slug' => $post->post_name,
                    ),
                    200
            );
        }

        // Non-default language — fetch translations.
        $translated_title = '';
        $translated_content = '';
        $translated_excerpt = '';
        $translated_slug = '';

        if ($this->store) {
            // Pass explicit language_id so translations are loaded for the
            // requested language, not the currently detected one (which may
            // be the default language in admin / REST contexts).
            $translated_title = $this->store->get_translation(
                $post->post_title,
                'post:' . $post_id . ':title',
                $language_id
            );
            $translated_excerpt = $this->store->get_translation(
                $post->post_excerpt,
                'post:' . $post_id . ':excerpt',
                $language_id
            );

            // Apply per-string translations to the original post content.
            if (!empty($post->post_content)) {
                $translated_content = $this->store->apply_translations(
                    $post->post_content,
                    $language_id
                );
            }
        }

        if ($this->rewrite) {
            $translated_slug = $this->rewrite->get_translated_slug($post_id, $post->post_type, $language_id);
        }

        return new \WP_REST_Response(
                array(
                        'language_id' => $language_id,
                        'is_default' => false,
                        'title' => $translated_title ?: '',
                        'content' => $translated_content ?: '',
                        'excerpt' => $translated_excerpt ?: '',
                        'slug' => $translated_slug ?: '',
                    // Fallback fields for when no translation exists yet.
                        'default_title' => $post->post_title,
                        'default_content' => $post->post_content,
                        'default_excerpt' => $post->post_excerpt,
                        'default_slug' => $post->post_name,
                ),
                200
        );
    }

    /**
     * GET /post-content/{post_id}/all — load ALL translations in ONE request.
     *
     * Returns the default-language post data plus translations for every
     * non-default active language.  Called once when the editor page opens.
     *
     * @param \WP_REST_Request $request Request.
     * @return \WP_REST_Response
     */
    public function rest_get_all_translations($request)
    {
        $post_id = (int)$request->get_param('post_id');

        $post = get_post($post_id);
        if (!$post) {
            return new \WP_REST_Response(array('error' => 'Post not found'), 404);
        }

        if (!$this->languages || !$this->store) {
            return new \WP_REST_Response(array('error' => 'Core modules unavailable'), 500);
        }

        $default = $this->languages->get_default();
        if (!$default) {
            return new \WP_REST_Response(array('error' => 'No default language'), 500);
        }

        $all_languages = $this->languages->get_active();

        // Default language — raw post data (no translations needed).
        $result = array(
            'post_id' => $post_id,
            'default' => array(
                'language_id' => (int)$default->id,
                'title' => $post->post_title,
                'content' => $post->post_content,
                'excerpt' => $post->post_excerpt,
                'slug' => $post->post_name,
            ),
            'translations' => array(),
        );

        // Preload all strings for this post once — shared across languages.
        $this->store->preload_for_object($post_id);

        // Fetch translations for every non-default language.
        foreach ($all_languages as $lang) {
            if ((int)$lang->id === (int)$default->id) {
                continue;
            }

            $translated_title = $this->store->get_translation(
                $post->post_title,
                'post:' . $post_id . ':title',
                $lang->id
            );
            $translated_excerpt = $this->store->get_translation(
                $post->post_excerpt,
                'post:' . $post_id . ':excerpt',
                $lang->id
            );
            $translated_content = '';
            if (!empty($post->post_content)) {
                $translated_content = $this->store->apply_translations(
                    $post->post_content,
                    $lang->id
                );
            }

            $result['translations'][] = array(
                'language_id' => (int)$lang->id,
                'title' => $translated_title ?: '',
                'content' => $translated_content ?: '',
                'excerpt' => $translated_excerpt ?: '',
                // Default fallback for untranslated fields.
                'default_title' => $post->post_title,
                'default_content' => $post->post_content,
                'default_excerpt' => $post->post_excerpt,
            );
        }

        return new \WP_REST_Response($result, 200);
    }

    /**
     * POST — save translated post content.
     *
     * @param \WP_REST_Request $request Request.
     * @return \WP_REST_Response
     */
    public function rest_save_post_content($request)
    {
        $post_id = (int)$request->get_param('post_id');
        $language_id = (int)$request->get_param('language_id');

        $post = get_post($post_id);
        if (!$post) {
            return new \WP_REST_Response(array('error' => 'Post not found'), 404);
        }

        if (!current_user_can('edit_post', $post_id)) {
            return new \WP_REST_Response(array('error' => 'Permission denied'), 403);
        }

        if (!$this->store || !$this->languages) {
            return new \WP_REST_Response(array('error' => 'Core modules unavailable'), 500);
        }

        $default = $this->languages->get_default();
        if (!$default) {
            return new \WP_REST_Response(array('error' => 'No default language'), 500);
        }

        // Saving the default language content is handled by normal post save.
        if ((int)$language_id === (int)$default->id) {
            return new \WP_REST_Response(array('success' => true, 'message' => 'Default language saved via standard post flow.'), 200);
        }

        $saved = array();

        // Save title.
        $title = $request->get_param('title');
        if (null !== $title && !empty($post->post_title)) {
            $string = $this->store->find_or_create_string($post->post_title, 'post:' . $post_id . ':title', 'content', $post_id);
            if ($string) {
                $this->store->translate($string->id, $language_id, sanitize_text_field($title), 'translated');
                $saved[] = 'title';
            }
        }

        // Save content — extract individual strings from the translated blocks
        // so the frontend translate_block filter can match and replace them.
        $content = $request->get_param('content');
        if (null !== $content && !empty($post->post_content)) {
            $this->save_content_translations($post_id, $post->post_content, $content, $language_id);
            $saved[] = 'content';
        }

        // Save excerpt.
        $excerpt = $request->get_param('excerpt');
        if (null !== $excerpt && !empty($post->post_excerpt)) {
            $string = $this->store->find_or_create_string($post->post_excerpt, 'post:' . $post_id . ':excerpt', 'content', $post_id);
            if ($string) {
                $this->store->translate($string->id, $language_id, sanitize_textarea_field($excerpt), 'translated');
                $saved[] = 'excerpt';
            }
        }

        // Save slug.
        $slug = $request->get_param('slug');
        if (null !== $slug && $this->rewrite) {
            $this->rewrite->set_translated_slug($post_id, $post->post_type, $language_id, sanitize_title($slug));
            $saved[] = 'slug';
        }

        return new \WP_REST_Response(
                array(
                        'success' => true,
                        'saved' => $saved,
                ),
                200
        );
    }

    /**
     * POST /post-content/{post_id}/bulk — save ALL language translations at once.
     *
     * Called exactly once when the user presses Save/Publish.  The JS collects
     * the editor content for every non-default language from its in-memory
     * cache and sends it in a single request.  Tab switches do NOT trigger
     * this — they only update the in-memory cache.
     *
     * @param \WP_REST_Request $request Request.
     * @return \WP_REST_Response
     */
    public function rest_bulk_save_post_content($request)
    {
        $post_id = (int)$request->get_param('post_id');

        $post = get_post($post_id);
        if (!$post) {
            return new \WP_REST_Response(array('error' => 'Post not found'), 404);
        }

        if (!current_user_can('edit_post', $post_id)) {
            return new \WP_REST_Response(array('error' => 'Permission denied'), 403);
        }

        if (!$this->store || !$this->languages) {
            return new \WP_REST_Response(array('error' => 'Core modules unavailable'), 500);
        }

        $default = $this->languages->get_default();
        if (!$default) {
            return new \WP_REST_Response(array('error' => 'No default language'), 500);
        }

        $translations = $request->get_param('translations');
        if (empty($translations) || !is_array($translations)) {
            return new \WP_REST_Response(array('success' => true, 'saved' => 0), 200);
        }

        // Preload all strings for this post once — shared across all languages.
        $this->store->preload_for_object($post_id);

        $total_saved = 0;

        foreach ($translations as $t) {
            $language_id = (int)($t['language_id'] ?? 0);
            if ($language_id <= 0 || $language_id === (int)$default->id) {
                continue; // Skip default language and invalid IDs.
            }

            // Save title.
            $title = $t['title'] ?? null;
            if (null !== $title && !empty($post->post_title)) {
                $string = $this->store->find_or_create_string(
                    $post->post_title,
                    'post:' . $post_id . ':title',
                    'content',
                    $post_id
                );
                if ($string) {
                    $this->store->translate($string->id, $language_id, sanitize_text_field($title), 'translated');
                    $total_saved++;
                }
            }

            // Save content via per-string extraction and pairing.
            $content = $t['content'] ?? null;
            if (null !== $content && !empty($post->post_content)) {
                $count = $this->save_content_translations(
                    $post_id,
                    $post->post_content,
                    $content,
                    $language_id
                );
                $total_saved += $count;
            }

            // Save excerpt.
            $excerpt = $t['excerpt'] ?? null;
            if (null !== $excerpt && !empty($post->post_excerpt)) {
                $string = $this->store->find_or_create_string(
                    $post->post_excerpt,
                    'post:' . $post_id . ':excerpt',
                    'content',
                    $post_id
                );
                if ($string) {
                    $this->store->translate($string->id, $language_id, sanitize_textarea_field($excerpt), 'translated');
                    $total_saved++;
                }
            }
        }

        return new \WP_REST_Response(
            array(
                'success' => true,
                'saved' => $total_saved,
            ),
            200
        );
    }

    /**
     * Save individual string translations extracted from translated content.
     *
     * Parses both original and translated content into blocks, extracts text
     * nodes from each, then pairs them by POSITION with context validation.
     * When block structures are identical (the normal case — the user is
     * translating existing blocks in-place), positional pairing is correct.
     * Context validation at each position guards against block-structure
     * drift (e.g. a block was added or removed in the translated version).
     *
     * IMPORTANT: Context strings are NOT globally unique — two blocks of the
     * same type generate the same context suffix (e.g. two core/paragraph
     * blocks both produce "…:text:0").  A context→text map silently
     * collapses same-type blocks.  Positional pairing avoids this because
     * blocks at different positions are naturally distinct even when their
     * context strings collide.
     *
     * @param int    $post_id            Post ID.
     * @param string $original_content   Original (default language) post_content.
     * @param string $translated_content Translated post_content.
     * @param int    $language_id        Target language ID.
     */
    private function save_content_translations($post_id, $original_content, $translated_content, $language_id)
    {
        // Preload all existing strings for this post into memory before the
        // extraction and matching loops.  Turns 1300+ individual queries into 1.
        if ($this->store) {
            $this->store->preload_for_object($post_id);
        }

        // Ensure original strings are registered.
        $extractor = Core::instance()->get_module('string_extractor');
        if ($extractor) {
            $extractor->extract_from_content($original_content, $post_id);
        }

        // Parse both contents into blocks.
        $original_blocks = parse_blocks($original_content);
        $translated_blocks = parse_blocks($translated_content);

        // Extract text nodes from both, preserving position order.
        $original_texts = $this->extract_block_texts($original_blocks, $post_id);
        $translated_texts = $this->extract_block_texts($translated_blocks, $post_id);

        // Pair by position and save translations.
        // Context validation at each position prevents mispairing when the
        // translated block structure differs from the original.
        $saved = 0;
        $count = min(count($original_texts), count($translated_texts));
        for ($i = 0; $i < $count; $i++) {
            $orig = $original_texts[$i];
            $trans = $translated_texts[$i];

            if (empty($orig['text']) || empty($trans['text'])) {
                continue;
            }

            // Guard: if the contexts differ at this position, the block
            // structures don't match — skip instead of mispairing.
            if ($orig['context'] !== $trans['context']) {
                continue;
            }

            if ($orig['text'] === $trans['text']) {
                continue; // Not actually translated.
            }

            // Guard against URLs / code / very long values being stored.
            if ($this->is_url_or_code($orig['text'])) {
                continue;
            }

            $string = $this->store->find_or_create_string(
                $orig['text'],
                $orig['context'],
                'content',
                $post_id
            );
            if ($string) {
                $this->store->translate($string->id, $language_id, $trans['text'], 'translated');
                $saved++;
            }
        }

        return $saved;
    }

    /**
     * Recursively extract text nodes from blocks with their context strings.
     *
     * @param array  $blocks  Parsed blocks.
     * @param int    $post_id Post ID.
     * @return array Array of ['text' => string, 'context' => string].
     */
    private function extract_block_texts($blocks, $post_id)
    {
        $texts = array();

        foreach ($blocks as $block) {
            $block_name = $block['blockName'] ?? 'core/freeform';

            // Extract from block attributes that contain text.
            $attrs = $block['attrs'] ?? array();
            foreach ($attrs as $key => $value) {
                if (is_string($value) && !empty(trim($value)) && !$this->is_url_or_code($value)) {
                    $texts[] = array(
                        'text' => $value,
                        'context' => 'post:' . $post_id . ':block:' . $block_name . ':' . $key,
                    );
                }
            }

            // Extract text nodes from innerHTML.  Custom HTML blocks use
            // per-segment extraction to mirror String_Extractor — see
            // extract_html_segments() there for the rationale.
            $inner_html = $block['innerHTML'] ?? '';
            if (!empty($inner_html)) {
                if ('core/html' === $block_name) {
                    $extractor = Core::instance()->get_module('string_extractor');
                    $extracted = $extractor ? $extractor->extract_html_segments($inner_html) : array();
                } else {
                    $extracted = $this->extract_text_nodes($inner_html);
                }
                foreach ($extracted as $i => $text) {
                    $texts[] = array(
                        'text' => $text,
                        'context' => 'post:' . $post_id . ':block:' . $block_name . ':text:' . $i,
                    );
                }
            }

            // Recurse into inner blocks.
            if (!empty($block['innerBlocks'])) {
                $inner_texts = $this->extract_block_texts($block['innerBlocks'], $post_id);
                $texts = array_merge($texts, $inner_texts);
            }
        }

        return $texts;
    }

    /**
     * Extract visible text nodes from HTML.
     *
     * @param string $html HTML string.
     * @return array Array of text strings.
     */
    private function extract_text_nodes($html)
    {
        // Strip script and style tags along with their contents.
        $html = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $html);
        $html = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $html);

        // Strip remaining HTML tags.
        $text = wp_strip_all_tags($html);

        // Split on whitespace runs and filter.
        $lines = preg_split('/[\r\n]+/', $text);
        $results = array();
        foreach ($lines as $line) {
            $line = trim($line);
            if (!empty($line) && strlen($line) > 1) {
                $results[] = $line;
            }
        }

        return $results;
    }

    /**
     * Check if a string looks like a URL or code (skip these).
     *
     * @param string $value String to check.
     * @return bool
     */
    private function is_url_or_code($value)
    {
        if (preg_match('/^(https?:\/\/|#|\.\/|\.\.\/|\{|\}|function\s*\(|<[a-z]+)/i', trim($value))) {
            return true;
        }
        if (strlen($value) > 500) {
            return true;
        }
        return false;
    }

    /**
     * Enqueue Gutenberg plugin script.
     */
    public function enqueue_gutenberg_assets()
    {
        $languages = $this->languages ? $this->languages->get_active() : array();
        $default = $this->languages ? $this->languages->get_default() : null;

        if (count($languages) < 2) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || !$screen->is_block_editor()) {
            return;
        }

        // Skip site editor — our dependencies (wp-editor, wp-edit-post) are
        // post-editor modules that don't exist in the site editor context.
        // Loading them here causes "import maps cannot be used after module
        // loading has started" errors in WordPress 6.9+.
        if ($screen->base === 'site-editor') {
            return;
        }

        wp_enqueue_script(
                'wpot-gutenberg-switcher',
                WPOT_URL . 'assets/js/gutenberg-language-switcher.js',
                array('wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-edit-post', 'wp-block-editor', 'wp-editor', 'wp-api-fetch', 'wp-i18n', 'wp-hooks'),
                WPOT_VERSION,
                true
        );

        // Snapshot the current post content so the JS has synchronous access to
        // the default-language content.  Without this, the wp.apiFetch middleware
        // can miss the content swap during save when the async ensureDefaultContent()
        // REST call hasn't completed yet — causing non-default content to overwrite
        // post_content.  See ensureDefaultContent() in gutenberg-language-switcher.js.
        $post = get_post();

        wp_localize_script(
                'wpot-gutenberg-switcher',
                'wpotEditorData',
                array(
                        'postId' => get_the_ID(),
                        'defaultLangId' => $default ? (int)$default->id : 0,
                        'defaultLangCode' => $default ? $default->code : '',
                        'defaultTitle' => $post ? $post->post_title : '',
                        'defaultContent' => $post ? $post->post_content : '',
                        'defaultExcerpt' => $post ? $post->post_excerpt : '',
                        'defaultSlug' => $post ? $post->post_name : '',
                        'languages' => array_map(
                                function ($lang) use ($default) {
                                    return array(
                                            'id' => (int)$lang->id,
                                            'code' => $lang->code,
                                            'name' => $lang->name,
                                            'isDefault' => $default && (int)$lang->id === (int)$default->id,
                                    );
                                },
                                $languages
                        ),
                        'apiUrl' => rest_url('wpot/v1/'),
                        'nonce' => wp_create_nonce('wp_rest'),
                )
        );

        wp_enqueue_style(
                'wpot-gutenberg-switcher',
                WPOT_URL . 'assets/css/gutenberg-switcher.css',
                array('wp-edit-post'),
                WPOT_VERSION
        );
    }

    /**
     * Add classic editor metabox with translation fields.
     */
    public function add_classic_metabox()
    {
        $languages = $this->languages ? $this->languages->get_active() : array();
        if (count($languages) < 2) {
            return;
        }

        $post_types = get_post_types(array('public' => true), 'names');
        foreach ($post_types as $post_type) {
            // Skip post types that use the block editor — tabs handle translations there.
            if (use_block_editor_for_post_type($post_type)) {
                continue;
            }
            add_meta_box(
                    'wpot-translations',
                    __('Translations — OpenTranslate', 'wp-opentranslate'),
                    array($this, 'render_classic_metabox'),
                    $post_type,
                    'normal',
                    'high'
            );
        }
    }

    /**
     * Render classic editor metabox.
     *
     * @param \WP_Post $post Post object.
     */
    public function render_classic_metabox($post)
    {
        $languages = $this->languages->get_active();
        $default = $this->languages->get_default();

        if (empty($languages)) {
            return;
        }

        wp_nonce_field('wpot_save_translations', 'wpot_translations_nonce');

        // Build language tabs.
        $non_default = array_filter($languages, function ($lang) use ($default) {
            return !$default || (int)$lang->id !== (int)$default->id;
        });

        echo '<div class="wpot-classic-translations">';
        echo '<div class="wpot-lang-tabs">';

        $first = true;
        foreach ($non_default as $lang) {
            $active_class = $first ? ' wpot-tab-active' : '';
            echo '<button type="button" class="wpot-lang-tab' . $active_class . '" data-lang-id="' . esc_attr($lang->id) . '">';
            echo esc_html($lang->name);
            echo '</button>';
            $first = false;
        }

        echo '</div>';

        // Translation fields per language.
        echo '<div class="wpot-lang-panels">';
        $first = true;
        foreach ($non_default as $lang) {
            $panel_style = $first ? '' : ' style="display:none;"';

            // Get existing translations.
            $translated_title = '';
            $translated_content = '';
            $translated_excerpt = '';

            if ($this->store) {
                $translated_title = $this->store->get_translation($post->post_title, 'post:' . $post->ID . ':title', $lang->id);
                $translated_excerpt = $this->store->get_translation($post->post_excerpt, 'post:' . $post->ID . ':excerpt', $lang->id);
                $translated_content = $this->store->apply_translations($post->post_content, $lang->id);
            }

            echo '<div class="wpot-lang-panel" data-lang-id="' . esc_attr($lang->id) . '"' . $panel_style . '>';

            // Title.
            echo '<p>';
            echo '<label><strong>' . esc_html__('Title', 'wp-opentranslate') . '</strong></label><br>';
            echo '<input type="text" class="widefat wpot-classic-trans-field" ';
            echo 'name="wpot_translations[' . esc_attr($lang->id) . '][title]" ';
            echo 'value="' . esc_attr($translated_title ?? '') . '" ';
            echo 'data-lang-id="' . esc_attr($lang->id) . '" ';
            echo 'data-field="title">';
            echo '</p>';

            // Content.
            echo '<p>';
            echo '<label><strong>' . esc_html__('Content', 'wp-opentranslate') . '</strong></label><br>';
            echo '<textarea class="widefat wpot-classic-trans-field" rows="12" ';
            echo 'name="wpot_translations[' . esc_attr($lang->id) . '][content]" ';
            echo 'data-lang-id="' . esc_attr($lang->id) . '" ';
            echo 'data-field="content">';
            echo esc_textarea($translated_content ?? '');
            echo '</textarea>';
            echo '</p>';

            // Excerpt.
            echo '<p>';
            echo '<label><strong>' . esc_html__('Excerpt', 'wp-opentranslate') . '</strong></label><br>';
            echo '<textarea class="widefat wpot-classic-trans-field" rows="3" ';
            echo 'name="wpot_translations[' . esc_attr($lang->id) . '][excerpt]" ';
            echo 'data-lang-id="' . esc_attr($lang->id) . '" ';
            echo 'data-field="excerpt">';
            echo esc_textarea($translated_excerpt ?? '');
            echo '</textarea>';
            echo '</p>';

            echo '</div>';
            $first = false;
        }
        echo '</div>';
        echo '</div>';

        // Tab switching JS.
        ?>
        <script>
            (function () {
                document.querySelectorAll('.wpot-lang-tab').forEach(function (tab) {
                    tab.addEventListener('click', function () {
                        var langId = this.dataset.langId;
                        document.querySelectorAll('.wpot-lang-tab').forEach(function (t) {
                            t.classList.remove('wpot-tab-active');
                        });
                        this.classList.add('wpot-tab-active');
                        document.querySelectorAll('.wpot-lang-panel').forEach(function (p) {
                            p.style.display = p.dataset.langId === langId ? '' : 'none';
                        });
                    });
                });
            })();
        </script>
        <?php
    }

    /**
     * Save translations from classic editor metabox.
     *
     * @param int      $post_id Post ID.
     * @param \WP_Post $post    Post object.
     */
    public function save_translations($post_id, $post)
    {
        // Only for classic editor (not Gutenberg).
        if (isset($_POST['wpot_translations_nonce']) &&
                wp_verify_nonce(sanitize_key($_POST['wpot_translations_nonce']), 'wpot_save_translations')) {

            if (!current_user_can('edit_post', $post_id)) {
                return;
            }

            if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
                return;
            }

            if (!isset($_POST['wpot_translations']) || !is_array($_POST['wpot_translations'])) {
                return;
            }

            if (!$this->store) {
                return;
            }

            foreach ($_POST['wpot_translations'] as $lang_id => $fields) {
                $lang_id = (int)$lang_id;

                // Save title.
                if (!empty($fields['title']) && !empty($post->post_title)) {
                    $string = $this->store->find_or_create_string($post->post_title, 'post:' . $post_id . ':title', 'content', $post_id);
                    if ($string) {
                        $this->store->translate($string->id, $lang_id, sanitize_text_field(wp_unslash($fields['title'])), 'translated');
                    }
                }

                // Save content.
                if (!empty($fields['content']) && !empty($post->post_content)) {
                    $string = $this->store->find_or_create_string($post->post_content, 'post:' . $post_id . ':content', 'content', $post_id);
                    if ($string) {
                        $this->store->translate($string->id, $lang_id, wp_kses_post(wp_unslash($fields['content'])), 'translated');
                    }
                }

                // Save excerpt.
                if (!empty($fields['excerpt']) && !empty($post->post_excerpt)) {
                    $string = $this->store->find_or_create_string($post->post_excerpt, 'post:' . $post_id . ':excerpt', 'content', $post_id);
                    if ($string) {
                        $this->store->translate($string->id, $lang_id, sanitize_textarea_field(wp_unslash($fields['excerpt'])), 'translated');
                    }
                }
            }
        }

        // NOTE: String re-extraction is handled by String_Extractor::extract_from_post()
        // which is hooked to save_post at priority 20 (same as this method but
        // registered earlier).  We deliberately do NOT call extract_from_post()
        // here — that would be a duplicate extraction doubling the DB queries.
    }
}
