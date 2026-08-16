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
     * Rewrite instance.
     *
     * @var Rewrite
     */
    private $rewrite;

    /**
     * Content store instance.
     *
     * @var Content_Store
     */
    private $content_store;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->languages = Core::instance()->get_module('languages');
        $this->rewrite = Core::instance()->get_module('rewrite');
        $this->content_store = Core::instance()->get_module('content_store');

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

        // Non-default language — fetch the stored full content version.
        $version = $this->content_store ? $this->content_store->get_version($post_id, $language_id) : null;

        $translated_slug = '';
        if ($this->rewrite) {
            $translated_slug = $this->rewrite->get_translated_slug($post_id, $post->post_type, $language_id);
        }

        return new \WP_REST_Response(
                array(
                        'language_id' => $language_id,
                        'is_default' => false,
                        'title' => $version && null !== $version->title ? $version->title : '',
                        'content' => $version && null !== $version->content ? $version->content : '',
                        'excerpt' => $version && null !== $version->excerpt ? $version->excerpt : '',
                        'slug' => $translated_slug ?: '',
                    // Fallback fields for when no version exists yet.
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

        if (!$this->languages || !$this->content_store) {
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

        // Fetch the stored full version for every non-default language.
        // Stored values are returned verbatim — the JS falls back to the
        // default_* fields per language when no version exists yet.
        foreach ($all_languages as $lang) {
            if ((int)$lang->id === (int)$default->id) {
                continue;
            }

            $version = $this->content_store ? $this->content_store->get_version($post_id, $lang->id) : null;

            $result['translations'][] = array(
                'language_id' => (int)$lang->id,
                'title' => $version && null !== $version->title ? $version->title : '',
                'content' => $version && null !== $version->content ? $version->content : '',
                'excerpt' => $version && null !== $version->excerpt ? $version->excerpt : '',
                // Default fallback for untranslated languages.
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

        if (!$this->content_store || !$this->languages) {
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

        // Save the full version — the user authors the entire content of
        // this language; it is stored verbatim, no extraction involved.
        // Missing params keep the previously stored value.
        $existing = $this->content_store ? $this->content_store->get_version($post_id, $language_id) : null;

        $title = $request->get_param('title');
        $content = $request->get_param('content');
        $excerpt = $request->get_param('excerpt');

        if (null !== $title || null !== $content || null !== $excerpt) {
            $new_title = null !== $title ? sanitize_text_field($title) : ($existing ? (string)$existing->title : '');
            $new_content = null !== $content ? (string)$content : ($existing ? (string)$existing->content : '');
            $new_excerpt = null !== $excerpt ? sanitize_textarea_field($excerpt) : ($existing ? (string)$existing->excerpt : '');

            if ($this->content_store && $this->content_store->save_version(
                $post_id,
                $language_id,
                $new_title,
                $new_content,
                $new_excerpt
            )) {
                $saved[] = 'title';
                $saved[] = 'content';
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

        if (!$this->content_store || !$this->languages) {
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

        $total_saved = 0;

        foreach ($translations as $t) {
            $language_id = (int)($t['language_id'] ?? 0);
            if ($language_id <= 0 || $language_id === (int)$default->id) {
                continue; // Skip default language and invalid IDs.
            }

            // Store the full version verbatim — no extraction, no pairing.
            $existing = $this->content_store ? $this->content_store->get_version($post_id, $language_id) : null;

            $title = isset($t['title']) ? sanitize_text_field($t['title']) : ($existing ? (string)$existing->title : '');
            $content = isset($t['content']) ? (string)$t['content'] : ($existing ? (string)$existing->content : '');
            $excerpt = isset($t['excerpt']) ? sanitize_textarea_field($t['excerpt']) : ($existing ? (string)$existing->excerpt : '');

            if ($this->content_store && $this->content_store->save_version(
                $post_id,
                $language_id,
                $title,
                $content,
                $excerpt
            )) {
                $total_saved++;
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
        // the default-language content — the editor.preSavePost backstop needs it
        // to restore post_content when saving from a non-default tab.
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

            // Get the stored full content version for this language.
            $translated_title = '';
            $translated_content = '';
            $translated_excerpt = '';

            if ($this->content_store) {
                $version = $this->content_store->get_version($post->ID, $lang->id);
                if ($version) {
                    $translated_title = (string)$version->title;
                    $translated_content = (string)$version->content;
                    $translated_excerpt = (string)$version->excerpt;
                }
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

            if (!$this->content_store) {
                return;
            }

            foreach ($_POST['wpot_translations'] as $lang_id => $fields) {
                $lang_id = (int)$lang_id;

                // Merge with the stored version so empty fields keep their
                // previous value instead of blanking it.
                $existing = $this->content_store->get_version($post_id, $lang_id);

                $title = !empty($fields['title'])
                    ? sanitize_text_field(wp_unslash($fields['title']))
                    : ($existing ? (string)$existing->title : '');
                $content = !empty($fields['content'])
                    ? wp_kses_post(wp_unslash($fields['content']))
                    : ($existing ? (string)$existing->content : '');
                $excerpt = !empty($fields['excerpt'])
                    ? sanitize_textarea_field(wp_unslash($fields['excerpt']))
                    : ($existing ? (string)$existing->excerpt : '');

                $this->content_store->save_version($post_id, $lang_id, $title, $content, $excerpt);
            }
        }
    }
}
