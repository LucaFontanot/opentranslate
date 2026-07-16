<?php
/**
 * REST API — endpoints for visual editor and translation management.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * REST_API class.
 */
class REST_API
{

    /**
     * API namespace.
     *
     * @var string
     */
    private $namespace = 'wpot/v1';

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    /**
     * Register REST routes.
     */
    public function register_routes()
    {
        // Get strings with optional filters.
        register_rest_route(
            $this->namespace,
            '/strings',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'get_strings'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
                'args' => array(
                    'source_type' => array(
                        'type' => 'string',
                        'required' => false,
                    ),
                    'domain' => array(
                        'type' => 'string',
                        'required' => false,
                    ),
                    'search' => array(
                        'type' => 'string',
                        'required' => false,
                    ),
                    'language_id' => array(
                        'type' => 'integer',
                        'required' => false,
                    ),
                    'status' => array(
                        'type' => 'string',
                        'required' => false,
                        'enum' => array('untranslated', 'draft', 'translated', 'all'),
                    ),
                    'page' => array(
                        'type' => 'integer',
                        'default' => 1,
                    ),
                    'per_page' => array(
                        'type' => 'integer',
                        'default' => 50,
                        'maximum' => 200,
                    ),
                ),
            )
        );

        // Get a single string with its translations.
        register_rest_route(
            $this->namespace,
            '/strings/(?P<id>\d+)',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'get_string'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
            )
        );

        // Save a translation.
        register_rest_route(
            $this->namespace,
            '/translations',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'save_translation'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
                'args' => array(
                    'string_id' => array(
                        'type' => 'integer',
                        'required' => true,
                    ),
                    'language_id' => array(
                        'type' => 'integer',
                        'required' => true,
                    ),
                    'translated_text' => array(
                        'type' => 'string',
                        'required' => true,
                    ),
                    'status' => array(
                        'type' => 'string',
                        'default' => 'translated',
                        'enum' => array('untranslated', 'draft', 'translated'),
                    ),
                ),
            )
        );

        // Bulk save translations.
        register_rest_route(
            $this->namespace,
            '/translations/bulk',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'bulk_save_translations'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
                'args' => array(
                    'translations' => array(
                        'type' => 'array',
                        'required' => true,
                        'items' => array(
                            'type' => 'object',
                            'properties' => array(
                                'string_id' => array('type' => 'integer'),
                                'language_id' => array('type' => 'integer'),
                                'translated_text' => array('type' => 'string'),
                                'status' => array('type' => 'string'),
                            ),
                        ),
                    ),
                ),
            )
        );

        // Get languages.
        register_rest_route(
            $this->namespace,
            '/languages',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'get_languages'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
            )
        );

        // Add language.
        register_rest_route(
            $this->namespace,
            '/languages',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'add_language'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
                'args' => array(
                    'code' => array(
                        'type' => 'string',
                        'required' => true,
                        'sanitize_callback' => 'sanitize_key',
                    ),
                    'locale' => array(
                        'type' => 'string',
                        'required' => true,
                    ),
                    'name' => array(
                        'type' => 'string',
                        'required' => true,
                    ),
                    'flag' => array(
                        'type' => 'string',
                        'default' => '',
                    ),
                    'is_rtl' => array(
                        'type' => 'boolean',
                        'default' => false,
                    ),
                    'sort_order' => array(
                        'type' => 'integer',
                        'default' => 0,
                    ),
                ),
            )
        );

        // Update language.
        register_rest_route(
            $this->namespace,
            '/languages/(?P<id>\d+)',
            array(
                'methods' => 'PUT',
                'callback' => array($this, 'update_language'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
            )
        );

        // Delete language.
        register_rest_route(
            $this->namespace,
            '/languages/(?P<id>\d+)',
            array(
                'methods' => 'DELETE',
                'callback' => array($this, 'delete_language'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
            )
        );

        // Set default language.
        register_rest_route(
            $this->namespace,
            '/languages/(?P<id>\d+)/default',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'set_default_language'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
            )
        );

        // Get translation stats.
        register_rest_route(
            $this->namespace,
            '/stats',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'get_stats'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
            )
        );

        // Save slug translation.
        register_rest_route(
            $this->namespace,
            '/slugs',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'save_slug'),
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
                'args' => array(
                    'object_id' => array(
                        'type' => 'integer',
                        'required' => true,
                    ),
                    'object_type' => array(
                        'type' => 'string',
                        'required' => true,
                    ),
                    'language_id' => array(
                        'type' => 'integer',
                        'required' => true,
                    ),
                    'translated_slug' => array(
                        'type' => 'string',
                        'required' => true,
                    ),
                ),
            )
        );
    }

    /**
     * GET /strings — list strings with optional filters.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function get_strings($request)
    {
        $store = Core::instance()->get_module('string_store');
        if (!$store) {
            return new \WP_REST_Response(array('error' => 'Store not available'), 500);
        }

        $args = array();
        if ($request->get_param('source_type')) {
            $args['source_type'] = $request->get_param('source_type');
        }
        if ($request->get_param('domain')) {
            $args['domain'] = $request->get_param('domain');
        }
        if ($request->get_param('search')) {
            $args['search'] = $request->get_param('search');
        }

        $per_page = $request->get_param('per_page');
        $page = $request->get_param('page');
        $offset = ($page - 1) * $per_page;

        $args['limit'] = $per_page;
        $args['offset'] = $offset;

        $language_id = $request->get_param('language_id');
        $status = $request->get_param('status');

        $strings = $store->get_strings($args);
        $total = $store->count_strings($args);

        // Enrich with translation data.
        $data = array();
        foreach ($strings as $string) {
            $item = array(
                'id' => (int)$string->id,
                'original_hash' => $string->original_hash,
                'original_text' => $string->original_text,
                'context' => $string->context,
                'source_type' => $string->source_type,
                'object_id' => $string->object_id ? (int)$string->object_id : null,
                'domain' => $string->domain,
                'created_at' => $string->created_at,
            );

            // Attach translations for the requested language.
            if ($language_id) {
                $translation = $store->translate($string->id, $language_id);
                $item['translation'] = array(
                    'translated_text' => $translation ? $translation->translated_text : '',
                    'status' => $translation ? $translation->status : 'untranslated',
                );
                $item['translated_text'] = $translation ? $translation->translated_text : '';
                $item['translation_status'] = $translation ? $translation->status : 'untranslated';
            }

            $data[] = $item;
        }

        return new \WP_REST_Response(
            array(
                'strings' => $data,
                'total' => $total,
                'pages' => ceil($total / $per_page),
                'page' => $page,
            ),
            200
        );
    }

    /**
     * GET /strings/{id} — get a single string with all translations.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function get_string($request)
    {
        global $wpdb;
        $string_id = (int)$request->get_param('id');
        $table = $wpdb->prefix . 'wpot_strings';

        // phpcs:ignore WordPress.DB.PreparedSQL
        $string = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $string_id));
        if (!$string) {
            return new \WP_REST_Response(array('error' => 'String not found'), 404);
        }

        // Get all translations for this string.
        $transl_table = $wpdb->prefix . 'wpot_translations';
        // phpcs:ignore WordPress.DB.PreparedSQL
        $translations = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$transl_table} WHERE string_id = %d", $string_id)
        );

        return new \WP_REST_Response(
            array(
                'string' => $string,
                'translations' => $translations,
            ),
            200
        );
    }

    /**
     * POST /translations — save a single translation.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function save_translation($request)
    {
        $store = Core::instance()->get_module('string_store');
        if (!$store) {
            return new \WP_REST_Response(array('error' => 'Store not available'), 500);
        }

        $string_id = $request->get_param('string_id');
        $language_id = $request->get_param('language_id');
        $translated_text = $request->get_param('translated_text');
        $status = $request->get_param('status');

        $result = $store->translate($string_id, $language_id, $translated_text, $status);

        if (!$result) {
            return new \WP_REST_Response(array('error' => 'Failed to save translation'), 500);
        }

        return new \WP_REST_Response(
            array(
                'success' => true,
                'translation' => $result,
            ),
            200
        );
    }

    /**
     * POST /translations/bulk — save multiple translations.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function bulk_save_translations($request)
    {
        $store = Core::instance()->get_module('string_store');
        if (!$store) {
            return new \WP_REST_Response(array('error' => 'Store not available'), 500);
        }

        $translations = $request->get_param('translations');
        $count = $store->bulk_translate($translations);

        return new \WP_REST_Response(
            array(
                'success' => true,
                'count' => $count,
            ),
            200
        );
    }

    /**
     * GET /languages — list all languages.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function get_languages($request)
    {
        $languages_module = Core::instance()->get_module('languages');
        if (!$languages_module) {
            return new \WP_REST_Response(array('error' => 'Languages module not available'), 500);
        }

        $languages = $languages_module->get_all('any');
        return new \WP_REST_Response(array('languages' => $languages), 200);
    }

    /**
     * POST /languages — add a new language.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function add_language($request)
    {
        $languages = Core::instance()->get_module('languages');
        if (!$languages) {
            return new \WP_REST_Response(array('error' => 'Languages module not available'), 500);
        }

        $id = $languages->insert(
            array(
                'code' => $request->get_param('code'),
                'locale' => $request->get_param('locale'),
                'name' => $request->get_param('name'),
                'flag' => $request->get_param('flag'),
                'is_rtl' => $request->get_param('is_rtl'),
                'sort_order' => $request->get_param('sort_order'),
                'status' => 'active',
            )
        );

        if (!$id) {
            return new \WP_REST_Response(array('error' => 'Failed to add language'), 500);
        }

        // Flush rewrite rules so the new language code gets recognized.
        flush_rewrite_rules();

        return new \WP_REST_Response(
            array(
                'success' => true,
                'id' => $id,
            ),
            201
        );
    }

    /**
     * PUT /languages/{id} — update a language.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function update_language($request)
    {
        $languages = Core::instance()->get_module('languages');
        if (!$languages) {
            return new \WP_REST_Response(array('error' => 'Languages module not available'), 500);
        }

        $id = (int)$request->get_param('id');
        $data = json_decode($request->get_body(), true);

        if (!$data) {
            return new \WP_REST_Response(array('error' => 'No data provided'), 400);
        }

        $updated = $languages->update($id, $data);

        if (!$updated) {
            return new \WP_REST_Response(array('error' => 'Failed to update language'), 500);
        }

        return new \WP_REST_Response(array('success' => true), 200);
    }

    /**
     * DELETE /languages/{id} — delete a language.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function delete_language($request)
    {
        $languages = Core::instance()->get_module('languages');
        if (!$languages) {
            return new \WP_REST_Response(array('error' => 'Languages module not available'), 500);
        }

        $id = (int)$request->get_param('id');
        $deleted = $languages->delete($id);

        if (!$deleted) {
            return new \WP_REST_Response(array('error' => 'Failed to delete language (cannot delete default)'), 400);
        }

        flush_rewrite_rules();

        return new \WP_REST_Response(array('success' => true), 200);
    }

    /**
     * POST /languages/{id}/default — set a language as default.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function set_default_language($request)
    {
        $languages = Core::instance()->get_module('languages');
        if (!$languages) {
            return new \WP_REST_Response(array('error' => 'Languages module not available'), 500);
        }

        $id = (int)$request->get_param('id');
        $updated = $languages->set_default($id);

        if (!$updated) {
            return new \WP_REST_Response(array('error' => 'Failed to set default language'), 500);
        }

        return new \WP_REST_Response(array('success' => true), 200);
    }

    /**
     * GET /stats — get translation statistics.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function get_stats($request)
    {
        $store = Core::instance()->get_module('string_store');
        $languages = Core::instance()->get_module('languages');

        if (!$store || !$languages) {
            return new \WP_REST_Response(array('error' => 'Modules not available'), 500);
        }

        $all_languages = $languages->get_active();
        $stats = array();

        foreach ($all_languages as $lang) {
            $stats[$lang->code] = $store->get_stats($lang->id);
        }

        return new \WP_REST_Response(array('stats' => $stats), 200);
    }

    /**
     * POST /slugs — save a translated slug.
     *
     * @param \WP_REST_Request $request Request object.
     * @return \WP_REST_Response
     */
    public function save_slug($request)
    {
        $rewrite = Core::instance()->get_module('rewrite');
        if (!$rewrite) {
            return new \WP_REST_Response(array('error' => 'Rewrite module not available'), 500);
        }

        $saved = $rewrite->set_translated_slug(
            $request->get_param('object_id'),
            $request->get_param('object_type'),
            $request->get_param('language_id'),
            $request->get_param('translated_slug')
        );

        if (!$saved) {
            return new \WP_REST_Response(array('error' => 'Failed to save slug'), 500);
        }

        return new \WP_REST_Response(array('success' => true), 200);
    }
}
