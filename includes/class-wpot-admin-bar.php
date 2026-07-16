<?php
/**
 * Admin bar language switcher + admin locale switching.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Admin_Bar class.
 */
class Admin_Bar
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

        // Admin bar node.
        add_action('admin_bar_menu', array($this, 'add_admin_bar_node'), 80);

        // Switch admin locale.
        add_action('admin_init', array($this, 'maybe_switch_admin_locale'));

        // Handle language switch action.
        add_action('admin_init', array($this, 'handle_language_switch'));
    }

    /**
     * Add language switcher to the admin bar.
     *
     * @param \WP_Admin_Bar $admin_bar Admin bar.
     */
    public function add_admin_bar_node($admin_bar)
    {
        // Check if admin bar switcher is enabled.
        if (!get_option('wpot_admin_lang_switcher', 1)) {
            return;
        }

        if (!$this->languages) {
            return;
        }

        $languages = $this->languages->get_active();
        if (count($languages) < 2) {
            return;
        }

        $current = $this->get_admin_language();
        $default = $this->languages->get_default();

        // Current language name.
        $current_name = '';
        $current_flag = '';
        foreach ($languages as $lang) {
            if ((int)$lang->id === (int)$current->id) {
                $current_name = $lang->name;
                $current_flag = $lang->flag;
                break;
            }
        }

        // Flag HTML.
        $flag_html = '';
        if ($current_flag) {
            $flag_url = WPOT_URL . 'assets/svg/' . $current_flag . '.svg';
            $flag_html = '<img src="' . esc_url($flag_url) . '" alt="" width="16" height="12" style="vertical-align:middle;margin-right:4px;">';
        }

        $admin_bar->add_menu(
            array(
                'id' => 'wpot-admin-lang',
                'title' => $flag_html . esc_html($current_name),
                'href' => '#',
                'meta' => array(
                    'class' => 'wpot-admin-bar-lang',
                ),
            )
        );

        // Add submenu for each language.
        foreach ($languages as $lang) {
            $is_current = (int)$lang->id === (int)$current->id;

            $sub_flag_html = '';
            if ($lang->flag) {
                $flag_url = WPOT_URL . 'assets/svg/' . $lang->flag . '.svg';
                $sub_flag_html = '<img src="' . esc_url($flag_url) . '" alt="" width="16" height="12" style="vertical-align:middle;margin-right:6px;">';
            }

            $switch_url = add_query_arg(
                array(
                    'wpot_switch_admin_lang' => $lang->id,
                    '_wpnonce' => wp_create_nonce('wpot_admin_lang'),
                ),
                admin_url()
            );

            $admin_bar->add_menu(
                array(
                    'id' => 'wpot-admin-lang-' . $lang->code,
                    'parent' => 'wpot-admin-lang',
                    'title' => $sub_flag_html . esc_html($lang->name) . ($is_current ? ' ✓' : ''),
                    'href' => $switch_url,
                    'meta' => array(
                        'class' => $is_current ? 'wpot-admin-lang-current' : '',
                    ),
                )
            );
        }

        // Add separator and settings link.
        $admin_bar->add_menu(
            array(
                'id' => 'wpot-admin-lang-settings',
                'parent' => 'wpot-admin-lang',
                'title' => __('Language Settings', 'wp-opentranslate'),
                'href' => admin_url('admin.php?page=wpot-languages'),
            )
        );
    }

    /**
     * Handle language switch action from admin bar.
     */
    public function handle_language_switch()
    {
        if (!isset($_GET['wpot_switch_admin_lang'])) {
            return;
        }

        if (!wp_verify_nonce(sanitize_key($_GET['_wpnonce'] ?? ''), 'wpot_admin_lang')) {
            return;
        }

        $lang_id = (int)$_GET['wpot_switch_admin_lang'];

        // Store in user meta (persistent) and cookie (immediate).
        if (get_current_user_id()) {
            update_user_meta(get_current_user_id(), 'wpot_admin_language', $lang_id);
        }

        setcookie('wpot_admin_language', $lang_id, time() + MONTH_IN_SECONDS, '/', COOKIE_DOMAIN, is_ssl(), true);

        // Redirect back.
        $redirect = remove_query_arg(array('wpot_switch_admin_lang', '_wpnonce'), wp_get_referer());
        if (!$redirect) {
            $redirect = admin_url();
        }

        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * Get the current admin language.
     *
     * @return object Language object.
     */
    public function get_admin_language()
    {
        $default = $this->languages ? $this->languages->get_default() : null;

        if (!$default) {
            return (object)array('id' => 0, 'code' => 'en', 'locale' => 'en_US');
        }

        // Priority: user meta → cookie → default.
        if (get_current_user_id()) {
            $user_lang_id = get_user_meta(get_current_user_id(), 'wpot_admin_language', true);
            if ($user_lang_id) {
                $lang = $this->languages->get_by_id((int)$user_lang_id);
                if ($lang) {
                    return $lang;
                }
            }
        }

        if (isset($_COOKIE['wpot_admin_language'])) {
            $lang = $this->languages->get_by_id((int)$_COOKIE['wpot_admin_language']);
            if ($lang) {
                return $lang;
            }
        }

        return $default;
    }

    /**
     * Switch the WordPress admin locale to the selected language.
     */
    public function maybe_switch_admin_locale()
    {
        if (!$this->languages) {
            return;
        }

        $default = $this->languages->get_default();
        $current = $this->get_admin_language();

        if ($default && (int)$current->id === (int)$default->id) {
            return;
        }

        if ($current && !empty($current->locale)) {
            switch_to_locale($current->locale);
        }
    }
}
