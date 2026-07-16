<?php
/**
 * Per-language navigation menus.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Menus class.
 */
class Menus
{

    /**
     * Languages instance.
     *
     * @var Languages
     */
    private $languages;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->languages = Core::instance()->get_module('languages');

        // Filter menu based on current language.
        add_filter('wp_nav_menu_args', array($this, 'filter_menu_args'));
        add_filter('wp_get_nav_menu_items', array($this, 'translate_menu_items'), 10, 3);

        // Admin UI for menu-language mapping.
        add_action('admin_menu', array($this, 'add_admin_page'), 20);
        add_action('wp_ajax_wpot_assign_menu_language', array($this, 'ajax_assign_menu_language'));
        add_action('wp_ajax_wpot_clone_menu', array($this, 'ajax_clone_menu'));
    }

    /**
     * Map: theme_location => language_id => menu_id.
     *
     * @param string $theme_location Theme location slug.
     * @param int $language_id Language ID.
     * @return int|null Menu ID or null.
     */
    public function get_menu_for_language($theme_location, $language_id)
    {
        $mapping = get_option('wpot_menu_language_map', array());
        return $mapping[$theme_location][$language_id] ?? null;
    }

    /**
     * Set menu-language mapping.
     *
     * @param string $theme_location Theme location.
     * @param int $language_id Language ID.
     * @param int $menu_id Menu ID.
     */
    public function set_menu_for_language($theme_location, $language_id, $menu_id)
    {
        $mapping = get_option('wpot_menu_language_map', array());
        if (!isset($mapping[$theme_location])) {
            $mapping[$theme_location] = array();
        }
        $mapping[$theme_location][$language_id] = (int)$menu_id;
        update_option('wpot_menu_language_map', $mapping);
    }

    /**
     * Get all menu-language assignments.
     *
     * @return array
     */
    public function get_all_mappings()
    {
        return get_option('wpot_menu_language_map', array());
    }

    /**
     * Filter wp_nav_menu_args to swap menu based on language.
     *
     * @param array $args Menu args.
     * @return array
     */
    public function filter_menu_args($args)
    {
        $current = $this->languages->get_current();
        if (!$current) {
            return $args;
        }

        $default = $this->languages->get_default();
        if ($default && (int)$current->id === (int)$default->id) {
            return $args;
        }

        $theme_location = $args['theme_location'] ?? '';
        if (!$theme_location) {
            return $args;
        }

        $alt_menu_id = $this->get_menu_for_language($theme_location, $current->id);
        if ($alt_menu_id) {
            $args['menu'] = $alt_menu_id;
            // Clear theme_location so WP doesn't override our menu.
            unset($args['theme_location']);
        }

        return $args;
    }

    /**
     * Translate menu item titles for string-based menu translation.
     *
     * @param array $items Menu items.
     * @param object $menu Menu object.
     * @param array $args Menu args.
     * @return array
     */
    public function translate_menu_items($items, $menu, $args)
    {
        $store = Core::instance()->get_module('string_store');
        if (!$store) {
            return $items;
        }

        $menu_id = $menu->term_id ?? 0;

        foreach ($items as $item) {
            if (!empty($item->title)) {
                $translated = $store->get_translation(
                        $item->title,
                        'menu:' . $menu_id . ':item:' . $item->ID . ':title'
                );
                if ($translated) {
                    $item->title = $translated;
                }
            }
        }

        return $items;
    }

    /**
     * Clone a menu for translation purposes.
     *
     * @param int $source_menu_id Source menu ID.
     * @param string $new_name New menu name.
     * @return int|null New menu ID.
     */
    public function clone_menu($source_menu_id, $new_name)
    {
        $source_items = wp_get_nav_menu_items($source_menu_id);
        if (!$source_items) {
            return null;
        }

        $new_menu_id = wp_create_nav_menu($new_name);
        if (is_wp_error($new_menu_id)) {
            return null;
        }

        // Clone menu items.
        $id_map = array();
        foreach ($source_items as $item) {
            $new_item = array(
                    'menu-item-object-id' => $item->object_id,
                    'menu-item-object' => $item->object,
                    'menu-item-type' => $item->type,
                    'menu-item-title' => $item->title,
                    'menu-item-url' => $item->url,
                    'menu-item-status' => $item->post_status,
                    'menu-item-parent-id' => isset($id_map[$item->menu_item_parent]) ? $id_map[$item->menu_item_parent] : 0,
            );
            $new_item_id = wp_update_nav_menu_item($new_menu_id, 0, $new_item);
            if ($new_item_id && !is_wp_error($new_item_id)) {
                $id_map[$item->ID] = $new_item_id;
            }
        }

        return $new_menu_id;
    }

    /**
     * Add admin submenu page for menu management.
     */
    public function add_admin_page()
    {
        add_submenu_page(
                'wpot-languages',
                __('Menu Translation', 'wp-opentranslate'),
                __('Menu Translation', 'wp-opentranslate'),
                'manage_options',
                'wpot-menus',
                array($this, 'render_admin_page')
        );
    }

    /**
     * Render the menu translation admin page.
     */
    public function render_admin_page()
    {
        $languages = $this->languages->get_active();
        $default = $this->languages->get_default();
        $locations = get_registered_nav_menus();
        $all_menus = wp_get_nav_menus();
        $mapping = $this->get_all_mappings();

        ?>
        <div class="wrap wpot-admin-wrap">
            <h1><?php esc_html_e('Menu Translation', 'wp-opentranslate'); ?></h1>
            <p class="description">
                <?php esc_html_e('Assign different menus for each language, or clone an existing menu to translate it.', 'wp-opentranslate'); ?>
            </p>

            <?php if (empty($languages) || count($languages) < 2) : ?>
                <div class="notice notice-warning"><p>
                        <?php esc_html_e('Add at least two languages to use menu translation.', 'wp-opentranslate'); ?>
                    </p></div>
                <?php return; ?>
            <?php endif; ?>

            <?php foreach ($locations as $location => $label) : ?>
                <div class="wpot-card">
                    <h2><?php echo esc_html($label); ?> <code><?php echo esc_html($location); ?></code></h2>
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                        <tr>
                            <th><?php esc_html_e('Language', 'wp-opentranslate'); ?></th>
                            <th><?php esc_html_e('Menu', 'wp-opentranslate'); ?></th>
                            <th><?php esc_html_e('Actions', 'wp-opentranslate'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($languages as $lang) : ?>
                            <tr>
                                <td>
                                    <strong><?php echo esc_html($lang->name); ?></strong>
                                    <?php if ($default && (int)$lang->id === (int)$default->id) : ?>
                                        <span class="wpot-badge wpot-badge-default"><?php esc_html_e('Default', 'wp-opentranslate'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <select class="wpot-menu-assign"
                                            data-location="<?php echo esc_attr($location); ?>"
                                            data-language="<?php echo esc_attr($lang->id); ?>">
                                        <option value=""><?php esc_html_e('— Theme default —', 'wp-opentranslate'); ?></option>
                                        <?php foreach ($all_menus as $menu) : ?>
                                            <?php $selected = ($mapping[$location][$lang->id] ?? '') == $menu->term_id; ?>
                                            <option value="<?php echo esc_attr($menu->term_id); ?>" <?php selected($selected); ?>>
                                                <?php echo esc_html($menu->name); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td>
                                    <button class="button button-small wpot-clone-menu"
                                            data-location="<?php echo esc_attr($location); ?>"
                                            data-language="<?php echo esc_attr($lang->id); ?>">
                                        <?php esc_html_e('Clone Default Menu', 'wp-opentranslate'); ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>

            <?php if (empty($locations)) : ?>
                <p><?php esc_html_e('No navigation menu locations are registered in your theme.', 'wp-opentranslate'); ?></p>
            <?php endif; ?>
        </div>

        <script>
            (function ($) {
                $('.wpot-menu-assign').on('change', function () {
                    var $select = $(this);
                    $.post(ajaxurl, {
                        action: 'wpot_assign_menu_language',
                        location: $select.data('location'),
                        language_id: $select.data('language'),
                        menu_id: $select.val(),
                        _wpnonce: '<?php echo esc_js(wp_create_nonce('wpot_menu_nonce')); ?>',
                    });
                });

                $('.wpot-clone-menu').on('click', function () {
                    var $btn = $(this);
                    $btn.prop('disabled', true).text('Cloning...');

                    $.post(ajaxurl, {
                        action: 'wpot_clone_menu',
                        location: $btn.data('location'),
                        language_id: $btn.data('language'),
                        _wpnonce: '<?php echo esc_js(wp_create_nonce('wpot_menu_nonce')); ?>',
                    }).done(function (resp) {
                        if (resp.success) {
                            location.reload();
                        } else {
                            alert('Error cloning menu.');
                            $btn.prop('disabled', false).text('Clone Default Menu');
                        }
                    });
                });
            })(jQuery);
        </script>
        <?php
    }

    /**
     * AJAX handler: assign menu to language.
     */
    public function ajax_assign_menu_language()
    {
        check_ajax_referer('wpot_menu_nonce');

        if (!current_user_can('manage_options')) {
            wp_die(-1);
        }

        $location = sanitize_text_field(wp_unslash($_POST['location'] ?? ''));
        $language_id = (int)($_POST['language_id'] ?? 0);
        $menu_id = sanitize_text_field(wp_unslash($_POST['menu_id'] ?? ''));
        $menu_id = $menu_id ? (int)$menu_id : null;

        if ($location && $language_id) {
            $this->set_menu_for_language($location, $language_id, $menu_id ?? 0);
        }

        wp_die();
    }

    /**
     * AJAX handler: clone menu for a language.
     */
    public function ajax_clone_menu()
    {
        check_ajax_referer('wpot_menu_nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permission denied.');
        }

        $location = sanitize_text_field(wp_unslash($_POST['location'] ?? ''));
        $language_id = (int)($_POST['language_id'] ?? 0);

        if (!$location || !$language_id) {
            wp_send_json_error('Missing parameters.');
        }

        $lang = $this->languages->get_by_id($language_id);
        if (!$lang) {
            wp_send_json_error('Language not found.');
        }

        // Get the default menu for this location.
        $loc_menus = get_nav_menu_locations();
        $default_menu_id = $loc_menus[$location] ?? 0;

        if (!$default_menu_id) {
            wp_send_json_error('No default menu assigned to this location.');
        }

        $default_menu = wp_get_nav_menu_object($default_menu_id);
        $new_name = $default_menu->name . ' — ' . $lang->name;
        $new_menu_id = $this->clone_menu($default_menu_id, $new_name);

        if (!$new_menu_id) {
            wp_send_json_error('Failed to clone menu.');
        }

        // Auto-assign the cloned menu to this language.
        $this->set_menu_for_language($location, $language_id, $new_menu_id);

        wp_send_json_success(array('menu_id' => $new_menu_id, 'name' => $new_name));
    }
}
