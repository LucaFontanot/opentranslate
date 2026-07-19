<?php
/**
 * WP OpenTranslate — Language Switcher
 *
 * Provides [wpot_switcher] shortcode, Gutenberg block, and widget.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

// Shortcode: [wpot_switcher display="list" show_flags="1"]
add_shortcode('wpot_switcher', 'WPOpenTranslate\switcher_shortcode');

function switcher_shortcode($atts = array())
{
    $languages = Core::instance()->get_module('languages');
    if (!$languages) {
        return '';
    }

    $active = $languages->get_active();
    $current = $languages->get_current();
    $default = $languages->get_default();
    $rewrite = Core::instance()->get_module('rewrite');

    $atts = shortcode_atts(
            array(
                    'display' => 'list',
                    'show_flags' => '0',
                    'show_names' => '1',
                    'class' => '',
            ),
            $atts,
            'wpot_switcher'
    );

    $show_flags = filter_var($atts['show_flags'], FILTER_VALIDATE_BOOLEAN);
    $show_names = filter_var($atts['show_names'], FILTER_VALIDATE_BOOLEAN);
    $is_list = 'dropdown' !== $atts['display'];

    if ('dropdown' === $atts['display']) {
        return render_dropdown_switcher($active, $current, $default, $show_names, $atts['class']);
    }

    return render_list_switcher($active, $current, $default, $show_flags, $show_names, $atts['class']);
}

/**
 * Render a list-style language switcher.
 */
function render_list_switcher($languages, $current_lang, $default_lang, $show_flags, $show_names, $class)
{
    $output = '<ul class="wpot-language-switcher ' . esc_attr($class) . '">';

    foreach ($languages as $lang) {
        $url = get_language_url($lang, $current_lang, $default_lang);
        $is_active = $current_lang && (int)$lang->id === (int)$current_lang->id;

        $output .= '<li>';
        $output .= '<a href="' . esc_url($url) . '"';
        if ($is_active) {
            $output .= ' class="active"';
        }
        $output .= ' hreflang="' . esc_attr($lang->code) . '"';
        $output .= '>';

        if ($show_flags && !empty($lang->flag)) {
            $flag_url = WPOT_URL . 'assets/svg/' . $lang->flag . '.svg';
            $output .= '<img src="' . esc_url($flag_url) . '" alt="' . esc_attr($lang->code) . '" width="20" height="14" class="wpot-flag-img"> ';
        }

        if ($show_names) {
            $output .= esc_html($lang->name);
        }

        $output .= '</a>';
        $output .= '</li>';
    }

    $output .= '</ul>';

    wp_enqueue_style('wpot-switcher', WPOT_URL . 'assets/css/switcher.css', array(), WPOT_VERSION);
    wp_enqueue_script('wpot-switcher', WPOT_URL . 'assets/js/switcher.js', array(), WPOT_VERSION, true);

    return $output;
}

/**
 * Render a dropdown-style language switcher.
 */
function render_dropdown_switcher($languages, $current_lang, $default_lang, $show_names, $class)
{
    $output = '<div class="wpot-language-switcher ' . esc_attr($class) . '">';
    $output .= '<select aria-label="' . esc_attr__('Language', 'wp-opentranslate') . '">';

    foreach ($languages as $lang) {
        $url = get_language_url($lang, $current_lang, $default_lang);
        $is_active = $current_lang && (int)$lang->id === (int)$current_lang->id;

        $output .= '<option value="' . esc_url($url) . '"';
        if ($is_active) {
            $output .= ' selected';
        }
        $output .= '>';

        if ($show_names) {
            $output .= esc_html($lang->name);
        } else {
            $output .= esc_html(strtoupper($lang->code));
        }

        $output .= '</option>';
    }

    $output .= '</select>';
    $output .= '</div>';

    wp_enqueue_style('wpot-switcher', WPOT_URL . 'assets/css/switcher.css', array(), WPOT_VERSION);
    wp_enqueue_script('wpot-switcher', WPOT_URL . 'assets/js/switcher.js', array(), WPOT_VERSION, true);

    return $output;
}

/**
 * Build the URL for a given language.
 *
 * @param object $lang Language object.
 * @param object|null $current_lang Current language.
 * @param object|null $default_lang Default language.
 * @return string
 */
function get_language_url($lang, $current_lang, $default_lang)
{
    global $wp;

    // Get the current relative request path (no domain, no leading/trailing slash).
    // e.g. for /it/mario/ → 'it/mario', for / → ''.
    $request_path = $wp->request;

    // Use get_site_url() — NOT home_url() — as the base so the language prefix
    // is not injected twice (filter_home_url runs on home_url but not site_url).
    $site_url = get_site_url();

    // Behind an nginx/HTTPS reverse proxy, is_ssl() may detect the encrypted
    // connection even when the stored siteurl uses http://. Keep URLs in sync
    // with what the browser actually uses so the switcher doesn't produce
    // mixed-content warnings or break cookie SameSite enforcement.
    if (is_ssl() && strpos($site_url, 'https://') !== 0) {
        $site_url = set_url_scheme($site_url, 'https');
    }

    // Build base path by stripping any existing language prefix from the request.
    $active_codes = array();
    $languages = Core::instance()->get_module('languages');
    if ($languages) {
        $active_codes = wp_list_pluck($languages->get_active(), 'code');
    }

    $path_parts = explode('/', $request_path);
    if (!empty($path_parts[0]) && in_array($path_parts[0], $active_codes, true)) {
        // First segment is a language code — strip it.
        array_shift($path_parts);
        $request_path = implode('/', $path_parts);
    }

    // If on a singular post/page, swap the slug to match the target language.
    if (is_singular() && $request_path) {
        $post = get_queried_object();
        if ($post && isset($post->post_name)) {
            $rewrite = Core::instance()->get_module('rewrite');
            if ($rewrite) {
                $target_slug = '';
                if ($default_lang && (int)$lang->id !== (int)$default_lang->id) {
                    // Non-default target: look up translated slug.
                    $target_slug = $rewrite->get_translated_slug($post->ID, $post->post_type, $lang->id);
                }
                // If no translated slug found, use the original post_name.
                if (!$target_slug) {
                    $target_slug = $post->post_name;
                }
                // Replace the last segment of the path with the target slug.
                $path_parts = explode('/', $request_path);
                if (!empty($path_parts)) {
                    $path_parts[count($path_parts) - 1] = $target_slug;
                    $request_path = implode('/', $path_parts);
                }
            }
        }
    }

    // Build the final URL.
    if ($default_lang && (int)$lang->id === (int)$default_lang->id) {
        // Default language: no prefix.
        $url = $site_url . ($request_path ? '/' . $request_path : '');
    } else {
        // Non-default language: prefix with language code.
        $url = $site_url . '/' . $lang->code . ($request_path ? '/' . $request_path : '');
    }

    // Apply trailing slash BEFORE adding query args so the slash
    // does not end up after the query string.
    $url = user_trailingslashit($url);

    // Always add the lang-switched marker so detect_language() updates
    // the persistent cookie for the target language. Without this, the
    // cookie can get stuck on a stale value when the user navigates
    // between languages via the switcher.
    if ($current_lang && (int)$lang->id !== (int)$current_lang->id) {
        $url = add_query_arg('wpot_lang_switched', '1', $url);
    }

    return $url;
}

// ========== Widget ==========

add_action('widgets_init', 'WPOpenTranslate\register_switcher_widget');

function register_switcher_widget()
{
    register_widget('WPOpenTranslate\Language_Switcher_Widget');
}

/**
 * Language switcher widget.
 */
class Language_Switcher_Widget extends \WP_Widget
{

    public function __construct()
    {
        parent::__construct(
                'wpot_language_switcher',
                __('Language Switcher — OpenTranslate', 'wp-opentranslate'),
                array(
                        'description' => __('Display a language switcher for WP OpenTranslate.', 'wp-opentranslate'),
                )
        );
    }

    public function widget($args, $instance)
    {
        echo wp_kses_post($args['before_widget']);

        if (!empty($instance['title'])) {
            echo wp_kses_post($args['before_title'] . apply_filters('widget_title', $instance['title']) . $args['after_title']);
        }

        $display = $instance['display'] ?? 'list';
        $show_flags = $instance['show_flags'] ?? '0';
        $show_names = $instance['show_names'] ?? '1';

        echo do_shortcode('[wpot_switcher display="' . esc_attr($display) . '" show_flags="' . esc_attr($show_flags) . '" show_names="' . esc_attr($show_names) . '"]');

        echo wp_kses_post($args['after_widget']);
    }

    public function form($instance)
    {
        $display = $instance['display'] ?? 'list';
        $show_flags = $instance['show_flags'] ?? '0';
        $show_names = $instance['show_names'] ?? '1';
        $title = $instance['title'] ?? '';
        ?>
        <p>
            <label for="<?php echo esc_attr($this->get_field_id('title')); ?>"><?php esc_html_e('Title:', 'wp-opentranslate'); ?></label>
            <input class="widefat" id="<?php echo esc_attr($this->get_field_id('title')); ?>"
                   name="<?php echo esc_attr($this->get_field_name('title')); ?>" type="text"
                   value="<?php echo esc_attr($title); ?>">
        </p>
        <p>
            <label for="<?php echo esc_attr($this->get_field_id('display')); ?>"><?php esc_html_e('Display:', 'wp-opentranslate'); ?></label>
            <select class="widefat" id="<?php echo esc_attr($this->get_field_id('display')); ?>"
                    name="<?php echo esc_attr($this->get_field_name('display')); ?>">
                <option value="list" <?php selected($display, 'list'); ?>><?php esc_html_e('List', 'wp-opentranslate'); ?></option>
                <option value="dropdown" <?php selected($display, 'dropdown'); ?>><?php esc_html_e('Dropdown', 'wp-opentranslate'); ?></option>
            </select>
        </p>
        <p>
            <label>
                <input class="checkbox" type="checkbox"
                       name="<?php echo esc_attr($this->get_field_name('show_flags')); ?>" value="1"
                        <?php checked($show_flags, '1'); ?>>
                <?php esc_html_e('Show flags', 'wp-opentranslate'); ?>
            </label>
        </p>
        <p>
            <label>
                <input class="checkbox" type="checkbox"
                       name="<?php echo esc_attr($this->get_field_name('show_names')); ?>" value="1"
                        <?php checked($show_names, '1'); ?>>
                <?php esc_html_e('Show language names', 'wp-opentranslate'); ?>
            </label>
        </p>
        <?php
    }

    public function update($new_instance, $old_instance)
    {
        $instance = array();
        $instance['title'] = sanitize_text_field($new_instance['title'] ?? '');
        $instance['display'] = in_array($new_instance['display'] ?? 'list', array('list', 'dropdown'), true) ? $new_instance['display'] : 'list';
        $instance['show_flags'] = !empty($new_instance['show_flags']) ? '1' : '0';
        $instance['show_names'] = !empty($new_instance['show_names']) ? '1' : '0';
        return $instance;
    }
}

// ========== Gutenberg Block ==========

add_action('init', 'WPOpenTranslate\register_switcher_block');

function register_switcher_block()
{
    if (!function_exists('register_block_type')) {
        return;
    }

    wp_register_script(
            'wpot-switcher-block',
            WPOT_URL . 'assets/js/block-switcher.js',
            array('wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components'),
            WPOT_VERSION,
            true
    );

    register_block_type('wpot/language-switcher', array(
            'api_version' => 3,
            'editor_script' => 'wpot-switcher-block',
            'render_callback' => 'WPOpenTranslate\render_switcher_block',
            'attributes' => array(
                    'display' => array('type' => 'string', 'default' => 'list'),
                    'showFlags' => array('type' => 'boolean', 'default' => false),
                    'showNames' => array('type' => 'boolean', 'default' => true),
            ),
    ));
}

function render_switcher_block($attributes)
{
    return do_shortcode('[wpot_switcher display="' . esc_attr($attributes['display'] ?? 'list') . '" show_flags="' . ($attributes['showFlags'] ? '1' : '0') . '" show_names="' . ($attributes['showNames'] ? '1' : '0') . '"]');
}
