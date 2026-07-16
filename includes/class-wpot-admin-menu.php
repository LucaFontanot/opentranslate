<?php
/**
 * Admin menu and settings pages.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Admin_Menu class.
 */
class Admin_Menu
{

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('admin_menu', array($this, 'register_admin_pages'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_action('admin_bar_menu', array($this, 'add_admin_bar_translate_button'), 100);

        // Handle activation notice.
        add_action('admin_notices', array($this, 'activation_notice'));
    }

    /**
     * Register admin menu pages.
     */
    public function register_admin_pages()
    {
        // Main menu — Languages.
        add_menu_page(
                __('OpenTranslate', 'wp-opentranslate'),
                __('OpenTranslate', 'wp-opentranslate'),
                'manage_options',
                'wpot-languages',
                array($this, 'render_languages_page'),
                'dashicons-translation',
                30
        );

        // Submenu — Languages (same as main).
        add_submenu_page(
                'wpot-languages',
                __('Languages', 'wp-opentranslate'),
                __('Languages', 'wp-opentranslate'),
                'manage_options',
                'wpot-languages'
        );

        // Submenu — String Translation.
        add_submenu_page(
                'wpot-languages',
                __('String Translation', 'wp-opentranslate'),
                __('String Translation', 'wp-opentranslate'),
                'manage_options',
                'wpot-strings',
                array($this, 'render_strings_page')
        );

        // Submenu — Slug Translation.
        add_submenu_page(
                'wpot-languages',
                __('Slug Translation', 'wp-opentranslate'),
                __('Slug Translation', 'wp-opentranslate'),
                'manage_options',
                'wpot-slugs',
                array($this, 'render_slugs_page')
        );

        // Submenu — Settings.
        add_submenu_page(
                'wpot-languages',
                __('Settings', 'wp-opentranslate'),
                __('Settings', 'wp-opentranslate'),
                'manage_options',
                'wpot-settings',
                array($this, 'render_settings_page')
        );
    }

    /**
     * Enqueue admin scripts and styles.
     *
     * @param string $hook_suffix Current admin page hook.
     */
    public function enqueue_admin_assets($hook_suffix)
    {
        $wpot_pages = array(
                'toplevel_page_wpot-languages',
                'opentranslate_page_wpot-strings',
                'opentranslate_page_wpot-slugs',
                'opentranslate_page_wpot-settings',
        );

        if (!in_array($hook_suffix, $wpot_pages, true)) {
            return;
        }

        wp_enqueue_style(
                'wpot-admin',
                WPOT_URL . 'assets/css/admin.css',
                array(),
                WPOT_VERSION
        );

        wp_enqueue_script(
                'wpot-admin',
                WPOT_URL . 'assets/js/admin.js',
                array('jquery', 'wp-api-fetch'),
                WPOT_VERSION,
                true
        );

        wp_localize_script(
                'wpot-admin',
                'wpotAdmin',
                array(
                        'apiUrl' => rest_url('wpot/v1/'),
                        'nonce' => wp_create_nonce('wp_rest'),
                        'stringsUrl' => admin_url('admin.php?page=wpot-strings'),
                        'languagesUrl' => admin_url('admin.php?page=wpot-languages'),
                        'text' => array(
                                'saving' => __('Saving...', 'wp-opentranslate'),
                                'saved' => __('Saved!', 'wp-opentranslate'),
                                'error' => __('Error saving translation.', 'wp-opentranslate'),
                                'confirmDelete' => __('Are you sure you want to delete this language? All translations for this language will be permanently removed.', 'wp-opentranslate'),
                                'noLanguages' => __('No languages configured. Add your first language to start translating.', 'wp-opentranslate'),
                                'noStrings' => __('No strings found. Strings will appear here as they are discovered on your site.', 'wp-opentranslate'),
                        ),
                )
        );
    }

    /**
     * Add "Translate This Page" button to admin bar.
     *
     * @param \WP_Admin_Bar $admin_bar Admin bar object.
     */
    public function add_admin_bar_translate_button($admin_bar)
    {
        if (!is_singular() && !is_front_page()) {
            return;
        }

        if (!current_user_can('manage_options')) {
            return;
        }

        $post_id = get_the_ID();
        if (!$post_id) {
            return;
        }

        // Include the current language so the editor opens in the right language.
        $languages_module = Core::instance()->get_module('languages');
        $editor_args = array(
                'wpot_editor' => 1,
                'post_id' => $post_id,
        );
        if ($languages_module) {
            $current_lang = $languages_module->get_current();
            if ($current_lang) {
                $editor_args['wpot_editor_lang'] = (int)$current_lang->id;
            }
        }

        $editor_url = add_query_arg($editor_args, get_permalink($post_id));

        $admin_bar->add_menu(
                array(
                        'id' => 'wpot-translate',
                        'title' => __('Translate Page', 'wp-opentranslate'),
                        'href' => $editor_url,
                        'meta' => array(
                                'class' => 'wpot-admin-bar-translate',
                                'target' => '_blank',
                        ),
                )
        );
    }

    /**
     * Show activation notice.
     */
    public function activation_notice()
    {
        if (!get_transient('wpot_activation_notice')) {
            return;
        }

        delete_transient('wpot_activation_notice');
        ?>
        <div class="notice notice-success is-dismissible">
            <p>
                <?php esc_html_e('WP OpenTranslate is ready! Add your languages and start translating.', 'wp-opentranslate'); ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=wpot-languages')); ?>">
                    <?php esc_html_e('Get started →', 'wp-opentranslate'); ?>
                </a>
            </p>
        </div>
        <?php
    }

    /**
     * Render Languages admin page.
     */
    public function render_languages_page()
    {
        $languages_module = Core::instance()->get_module('languages');
        $languages = $languages_module ? $languages_module->get_all('any') : array();
        $default_code = $languages_module ? $languages_module->get_default_code() : '';
        ?>
        <div class="wrap wpot-admin-wrap">
            <h1><?php esc_html_e('Languages', 'wp-opentranslate'); ?></h1>
            <p class="description">
                <?php esc_html_e('Manage your site languages. There is no limit — add as many languages as you need, for free.', 'wp-opentranslate'); ?>
            </p>

            <div id="wpot-languages-app">
                <!-- Add language form -->
                <div class="wpot-card">
                    <h2><?php esc_html_e('Add Language', 'wp-opentranslate'); ?></h2>
                    <form id="wpot-add-language-form" class="wpot-form">
                        <div class="wpot-form-row">
                            <div class="wpot-form-field">
                                <label for="wpot-code"><?php esc_html_e('Code', 'wp-opentranslate'); ?></label>
                                <input type="text" id="wpot-code" name="code" required maxlength="10"
                                       placeholder="en, it, fr..."
                                       pattern="[a-zA-Z]{2,10}"
                                       title="<?php esc_attr_e('ISO 639-1 code (e.g. en, it, fr)', 'wp-opentranslate'); ?>">
                                <p class="description"><?php esc_html_e('Two-letter language code (ISO 639-1).', 'wp-opentranslate'); ?></p>
                            </div>
                            <div class="wpot-form-field">
                                <label for="wpot-locale"><?php esc_html_e('Locale', 'wp-opentranslate'); ?></label>
                                <input type="text" id="wpot-locale" name="locale" required maxlength="15"
                                       placeholder="en_US, it_IT, fr_FR...">
                                <p class="description"><?php esc_html_e('WordPress locale (e.g. en_US, it_IT).', 'wp-opentranslate'); ?></p>
                            </div>
                            <div class="wpot-form-field">
                                <label for="wpot-name"><?php esc_html_e('Name', 'wp-opentranslate'); ?></label>
                                <input type="text" id="wpot-name" name="name" required
                                       placeholder="English, Italiano, Français...">
                            </div>
                            <div class="wpot-form-field">
                                <label for="wpot-flag"><?php esc_html_e('Flag', 'wp-opentranslate'); ?></label>
                                <select id="wpot-flag" name="flag">
                                    <option value=""><?php esc_html_e('No flag', 'wp-opentranslate'); ?></option>
                                    <?php
                                    $svg_dir = WPOT_PATH . 'assets/svg/';
                                    $files = glob($svg_dir . '*.svg');
                                    if ($files) {
                                        sort($files);
                                        foreach ($files as $f) {
                                            $code = basename($f, '.svg');
                                            echo '<option value="' . esc_attr($code) . '">' . esc_html(strtoupper($code)) . '</option>';
                                        }
                                    }
                                    ?>
                                </select>
                            </div>
                        </div>
                        <div class="wpot-form-row">
                            <div class="wpot-form-field wpot-form-field-checkbox">
                                <label>
                                    <input type="checkbox" name="is_rtl" value="1">
                                    <?php esc_html_e('RTL language', 'wp-opentranslate'); ?>
                                </label>
                            </div>
                            <div class="wpot-form-field">
                                <label for="wpot-sort-order"><?php esc_html_e('Display Order', 'wp-opentranslate'); ?></label>
                                <input type="number" id="wpot-sort-order" name="sort_order" value="0" min="0"
                                       style="width:80px;">
                            </div>
                        </div>
                        <button type="submit" class="button button-primary">
                            <?php esc_html_e('Add Language', 'wp-opentranslate'); ?>
                        </button>
                    </form>
                </div>

                <!-- Language list -->
                <div class="wpot-card">
                    <h2><?php esc_html_e('Active Languages', 'wp-opentranslate'); ?></h2>
                    <?php if (empty($languages)) : ?>
                        <p class="wpot-empty"><?php esc_html_e('No languages yet. Add your first language above.', 'wp-opentranslate'); ?></p>
                    <?php else : ?>
                        <table class="wp-list-table widefat fixed striped wpot-table">
                            <thead>
                            <tr>
                                <th><?php esc_html_e('Language', 'wp-opentranslate'); ?></th>
                                <th><?php esc_html_e('Flag', 'wp-opentranslate'); ?></th>
                                <th><?php esc_html_e('Code', 'wp-opentranslate'); ?></th>
                                <th><?php esc_html_e('Locale', 'wp-opentranslate'); ?></th>
                                <th><?php esc_html_e('RTL', 'wp-opentranslate'); ?></th>
                                <th><?php esc_html_e('Status', 'wp-opentranslate'); ?></th>
                                <th><?php esc_html_e('Order', 'wp-opentranslate'); ?></th>
                                <th><?php esc_html_e('Actions', 'wp-opentranslate'); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($languages as $lang) : ?>
                                <tr data-language-id="<?php echo esc_attr($lang->id); ?>">
                                    <td>
                                        <strong><?php echo esc_html($lang->name); ?></strong>
                                        <?php if ($lang->is_default) : ?>
                                            <span class="wpot-badge wpot-badge-default"><?php esc_html_e('Default', 'wp-opentranslate'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php if (!empty($lang->flag)) : ?><img
                                            src="<?php echo esc_url(WPOT_URL . 'assets/svg/' . $lang->flag . '.svg'); ?>"
                                            alt="" width="24" height="18"
                                            style="vertical-align:middle;"><?php else : ?>—<?php endif; ?></td>
                                    <td><code><?php echo esc_html($lang->code); ?></code></td>
                                    <td><code><?php echo esc_html($lang->locale); ?></code></td>
                                    <td><?php echo $lang->is_rtl ? '✓' : '—'; ?></td>
                                    <td>
											<span class="wpot-status wpot-status-<?php echo esc_attr($lang->status); ?>">
												<?php echo 'active' === $lang->status ? esc_html__('Active', 'wp-opentranslate') : esc_html__('Draft', 'wp-opentranslate'); ?>
											</span>
                                    </td>
                                    <td><?php echo (int)$lang->sort_order; ?></td>
                                    <td class="wpot-actions">
                                        <?php if (!$lang->is_default) : ?>
                                            <button class="button button-small wpot-set-default"
                                                    data-id="<?php echo esc_attr($lang->id); ?>">
                                                <?php esc_html_e('Set Default', 'wp-opentranslate'); ?>
                                            </button>
                                            <button class="button button-small wpot-delete-language"
                                                    data-id="<?php echo esc_attr($lang->id); ?>">
                                                <?php esc_html_e('Delete', 'wp-opentranslate'); ?>
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

                <!-- Translation stats -->
                <div class="wpot-card" id="wpot-stats-card" style="display:none;">
                    <h2><?php esc_html_e('Translation Progress', 'wp-opentranslate'); ?></h2>
                    <div id="wpot-stats-container"></div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render String Translation admin page.
     */
    public function render_strings_page()
    {
        $languages_module = Core::instance()->get_module('languages');
        $languages = $languages_module ? $languages_module->get_active() : array();
        $store = Core::instance()->get_module('string_store');
        ?>
        <div class="wrap wpot-admin-wrap">
            <h1><?php esc_html_e('String Translation', 'wp-opentranslate'); ?></h1>
            <p class="description">
                <?php esc_html_e('Translate all the strings discovered on your site — content, plugins, themes, menus, SEO metadata.', 'wp-opentranslate'); ?>
            </p>

            <div id="wpot-strings-app">
                <!-- Filters -->
                <div class="wpot-card wpot-filters">
                    <div class="wpot-form-row">
                        <div class="wpot-form-field">
                            <label for="wpot-filter-language"><?php esc_html_e('Language', 'wp-opentranslate'); ?></label>
                            <select id="wpot-filter-language">
                                <option value=""><?php esc_html_e('All languages', 'wp-opentranslate'); ?></option>
                                <?php foreach ($languages as $lang) : ?>
                                    <option value="<?php echo esc_attr($lang->id); ?>"><?php echo esc_html($lang->name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="wpot-form-field">
                            <label for="wpot-filter-type"><?php esc_html_e('Type', 'wp-opentranslate'); ?></label>
                            <select id="wpot-filter-type">
                                <option value=""><?php esc_html_e('All types', 'wp-opentranslate'); ?></option>
                                <option value="content"><?php esc_html_e('Content', 'wp-opentranslate'); ?></option>
                                <option value="gettext"><?php esc_html_e('Plugins & Themes', 'wp-opentranslate'); ?></option>
                                <option value="menu"><?php esc_html_e('Menus', 'wp-opentranslate'); ?></option>
                                <option value="widget"><?php esc_html_e('Widgets', 'wp-opentranslate'); ?></option>
                                <option value="seo_meta"><?php esc_html_e('SEO Meta', 'wp-opentranslate'); ?></option>
                                <option value="image_alt"><?php esc_html_e('Image Alt Text', 'wp-opentranslate'); ?></option>
                                <option value="slug"><?php esc_html_e('Slugs', 'wp-opentranslate'); ?></option>
                            </select>
                        </div>
                        <div class="wpot-form-field">
                            <label for="wpot-filter-status"><?php esc_html_e('Status', 'wp-opentranslate'); ?></label>
                            <select id="wpot-filter-status">
                                <option value="all"><?php esc_html_e('All statuses', 'wp-opentranslate'); ?></option>
                                <option value="untranslated"><?php esc_html_e('Untranslated', 'wp-opentranslate'); ?></option>
                                <option value="draft"><?php esc_html_e('Draft', 'wp-opentranslate'); ?></option>
                                <option value="translated"><?php esc_html_e('Translated', 'wp-opentranslate'); ?></option>
                            </select>
                        </div>
                        <div class="wpot-form-field">
                            <label for="wpot-filter-search"><?php esc_html_e('Search', 'wp-opentranslate'); ?></label>
                            <input type="search" id="wpot-filter-search"
                                   placeholder="<?php esc_attr_e('Search strings...', 'wp-opentranslate'); ?>">
                        </div>
                    </div>
                </div>

                <!-- Strings table -->
                <div class="wpot-card">
                    <div id="wpot-strings-table-container">
                        <p class="wpot-loading"><?php esc_html_e('Loading strings...', 'wp-opentranslate'); ?></p>
                    </div>
                    <div id="wpot-pagination" style="display:none;"></div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render Slug Translation admin page.
     */
    public function render_slugs_page()
    {
        $languages_module = Core::instance()->get_module('languages');
        $languages = $languages_module ? $languages_module->get_active() : array();
        ?>
        <div class="wrap wpot-admin-wrap">
            <h1><?php esc_html_e('Slug Translation', 'wp-opentranslate'); ?></h1>
            <p class="description">
                <?php esc_html_e('Translate URL slugs for your posts, pages, and custom post types. Each language can have its own URL structure without duplicating content.', 'wp-opentranslate'); ?>
            </p>

            <div class="wpot-card">
                <p class="wpot-notice wpot-notice-info">
                    <?php esc_html_e('Slug translations are managed directly on each post/page edit screen. Look for the "Translated Slugs" panel in the sidebar when editing content.', 'wp-opentranslate'); ?>
                </p>
            </div>

            <!-- Bulk slug editor -->
            <div class="wpot-card" id="wpot-slug-editor" style="display:none;">
                <h2><?php esc_html_e('Bulk Slug Editor', 'wp-opentranslate'); ?></h2>
                <div class="wpot-form-row">
                    <div class="wpot-form-field">
                        <label for="wpot-slug-language"><?php esc_html_e('Language', 'wp-opentranslate'); ?></label>
                        <select id="wpot-slug-language">
                            <option value=""><?php esc_html_e('Select language...', 'wp-opentranslate'); ?></option>
                            <?php foreach ($languages as $lang) : ?>
                                <?php
                                $default = $languages_module ? $languages_module->get_default() : null;
                                if ($default && (int)$lang->id === (int)$default->id) {
                                    continue;
                                }
                                ?>
                                <option value="<?php echo esc_attr($lang->id); ?>"><?php echo esc_html($lang->name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div id="wpot-slugs-table-container"></div>
            </div>
        </div>
        <?php
    }

    /**
     * Render Settings admin page.
     */
    public function render_settings_page()
    {
        if (isset($_POST['wpot_save_settings']) && check_admin_referer('wpot_settings')) {
            // Save URL mode.
            if (isset($_POST['wpot_url_mode'])) {
                update_option('wpot_url_mode', sanitize_text_field(wp_unslash($_POST['wpot_url_mode'])));
            }
            // Save hide default language prefix.
            $hide_default = isset($_POST['wpot_hide_default_prefix']) ? 1 : 0;
            update_option('wpot_hide_default_prefix', $hide_default);

            // Save auto-detect language.
            $auto_detect = isset($_POST['wpot_auto_detect']) ? 1 : 0;
            update_option('wpot_auto_detect', $auto_detect);
            // Save admin language switcher setting.
            if (isset($_POST['wpot_admin_lang_switcher'])) {
                update_option('wpot_admin_lang_switcher', 1);
            } else {
                update_option('wpot_admin_lang_switcher', 0);
            }

            echo '<div class="notice notice-success"><p>' . esc_html__('Settings saved.', 'wp-opentranslate') . '</p></div>';
        }

        $url_mode = get_option('wpot_url_mode', 'prefix');
        $hide_default = get_option('wpot_hide_default_prefix', 1);
        $auto_detect = get_option('wpot_auto_detect', 1);
        ?>
        <div class="wrap wpot-admin-wrap">
            <h1><?php esc_html_e('Settings', 'wp-opentranslate'); ?></h1>

            <form method="post" class="wpot-settings-form">
                <?php wp_nonce_field('wpot_settings'); ?>

                <div class="wpot-card">
                    <h2><?php esc_html_e('URL Configuration', 'wp-opentranslate'); ?></h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="wpot_url_mode"><?php esc_html_e('URL mode', 'wp-opentranslate'); ?></label>
                            </th>
                            <td>
                                <select name="wpot_url_mode" id="wpot_url_mode">
                                    <option value="prefix" <?php selected($url_mode, 'prefix'); ?>>
                                        <?php esc_html_e('Path prefix — /en/page/, /it/page/', 'wp-opentranslate'); ?>
                                    </option>
                                </select>
                                <p class="description"><?php esc_html_e('Subdomain mode coming soon.', 'wp-opentranslate'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th>
                                <label for="wpot_hide_default_prefix"><?php esc_html_e('Default language prefix', 'wp-opentranslate'); ?></label>
                            </th>
                            <td>
                                <label>
                                    <input type="checkbox" name="wpot_hide_default_prefix" id="wpot_hide_default_prefix"
                                           value="1" <?php checked($hide_default, 1); ?>>
                                    <?php esc_html_e('Hide URL prefix for the default language', 'wp-opentranslate'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Recommended: hide the prefix so the default language uses clean URLs.', 'wp-opentranslate'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th>
                                <label for="wpot_auto_detect"><?php esc_html_e('Auto-detect language', 'wp-opentranslate'); ?></label>
                            </th>
                            <td>
                                <label>
                                    <input type="checkbox" name="wpot_auto_detect" id="wpot_auto_detect"
                                           value="1" <?php checked($auto_detect, 1); ?>>
                                    <?php esc_html_e('Automatically redirect users to their preferred language on first visit', 'wp-opentranslate'); ?>
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th>
                                <label for="wpot_admin_lang_switcher"><?php esc_html_e('Admin language switcher', 'wp-opentranslate'); ?></label>
                            </th>
                            <td>
                                <label>
                                    <input type="checkbox" name="wpot_admin_lang_switcher" id="wpot_admin_lang_switcher"
                                           value="1" <?php checked(get_option('wpot_admin_lang_switcher', 1), 1); ?>>
                                    <?php esc_html_e('Show language switcher in the admin bar', 'wp-opentranslate'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Allows you to change the admin interface language from the top bar.', 'wp-opentranslate'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <div class="wpot-card">
                    <h2><?php esc_html_e('Cache', 'wp-opentranslate'); ?></h2>
                    <p>
                        <?php
                        $cache = Core::instance()->get_module('cache');
                        if ($cache) {
                            echo '<button type="button" id="wpot-flush-cache" class="button button-secondary">';
                            esc_html_e('Flush Translation Cache', 'wp-opentranslate');
                            echo '</button>';
                            echo '<span id="wpot-flush-result" style="margin-left:10px;"></span>';
                        }
                        ?>
                    </p>
                </div>

                <?php submit_button(__('Save Settings', 'wp-opentranslate'), 'primary', 'wpot_save_settings'); ?>
            </form>
        </div>
        <?php
    }
}
