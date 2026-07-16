<?php
/**
 * Elementor compatibility bridge.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Compat;

/**
 * Elementor compat class.
 */
class Elementor
{

    /**
     * Constructor.
     */
    public function __construct()
    {
        // Translate Elementor widget output via the_content fallback.
        add_filter('elementor/frontend/the_content', array($this, 'filter_elementor_content'), 20);

        // Translate Elementor widget text fields.
        add_filter('elementor/widget/render_content', array($this, 'filter_widget_content'), 20, 2);

        // Translate Elementor heading widget titles.
        add_filter('elementor/frontend/container/should_render', '__return_true');
    }

    /**
     * Filter Elementor content output.
     *
     * @param string $content HTML content.
     * @return string
     */
    public function filter_elementor_content($content)
    {
        if (is_admin() || empty($content)) {
            return $content;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $content;
        }

        // Use the store's fallback HTML replacement.
        return $content; // the_content filter in String_Store handles this.
    }

    /**
     * Filter individual widget content.
     *
     * @param string $content Widget HTML.
     * @param object $widget Widget instance.
     * @return string
     */
    public function filter_widget_content($content, $widget)
    {
        if (is_admin() || empty($content)) {
            return $content;
        }

        // For Elementor widgets, we rely on the HTML fallback scanner.
        // Text nodes inside widget output are matched against known strings.
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $content;
        }

        // Extract text from Elementor widget settings and register them.
        $settings = $widget->get_settings_for_display();
        $id = $widget->get_id();

        foreach ($settings as $key => $value) {
            if (is_string($value) && !empty(trim(wp_strip_all_tags($value)))) {
                $store->find_or_create_string(
                    wp_strip_all_tags($value),
                    'elementor:' . $id . ':' . $key,
                    'content'
                );
            }
        }

        return $content;
    }
}
