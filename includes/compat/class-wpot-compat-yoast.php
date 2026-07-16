<?php
/**
 * Yoast SEO compatibility bridge.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Compat;

/**
 * Yoast compat class.
 */
class Yoast
{

    /**
     * Constructor.
     */
    public function __construct()
    {
        // Filter Yoast SEO title for translation.
        add_filter('wpseo_title', array($this, 'filter_title'), 20);
        // Filter Yoast SEO meta description.
        add_filter('wpseo_metadesc', array($this, 'filter_metadesc'), 20);
        // Filter Yoast SEO breadcrumb title.
        add_filter('wpseo_breadcrumb_single_link', array($this, 'filter_breadcrumb'), 20);
        // Filter Yoast Open Graph title.
        add_filter('wpseo_opengraph_title', array($this, 'filter_title'), 20);
        // Filter Yoast Open Graph description.
        add_filter('wpseo_opengraph_desc', array($this, 'filter_metadesc'), 20);
        // Filter Yoast Twitter title.
        add_filter('wpseo_twitter_title', array($this, 'filter_title'), 20);
        // Filter Yoast Twitter description.
        add_filter('wpseo_twitter_description', array($this, 'filter_metadesc'), 20);
        // Filter Yoast JSON-LD schema output if needed.
        add_filter('wpseo_schema_graph', array($this, 'filter_schema'), 20);
    }

    /**
     * Translate Yoast SEO title.
     *
     * @param string $title Original title.
     * @return string
     */
    public function filter_title($title)
    {
        if (empty($title) || is_admin()) {
            return $title;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $post_id = get_the_ID();

        if ($store && $post_id) {
            $translated = $store->get_translation($title, 'post:' . $post_id . ':seo:yoast_title');
            if ($translated) {
                return $translated;
            }
        }

        return $title;
    }

    /**
     * Translate Yoast meta description.
     *
     * @param string $desc Original description.
     * @return string
     */
    public function filter_metadesc($desc)
    {
        if (empty($desc) || is_admin()) {
            return $desc;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $post_id = get_the_ID();

        if ($store && $post_id) {
            $translated = $store->get_translation($desc, 'post:' . $post_id . ':seo:yoast_desc');
            if ($translated) {
                return $translated;
            }
        }

        return $desc;
    }

    /**
     * Translate Yoast breadcrumb link text.
     *
     * @param array $link Breadcrumb link data.
     * @return array
     */
    public function filter_breadcrumb($link)
    {
        if (empty($link['text']) || is_admin()) {
            return $link;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $link;
        }

        $translated = $store->get_translation($link['text'], 'breadcrumb:yoast');
        if ($translated) {
            $link['text'] = $translated;
        }

        return $link;
    }

    /**
     * Translate schema graph data.
     *
     * @param array $graph Schema graph.
     * @return array
     */
    public function filter_schema($graph)
    {
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store || is_admin()) {
            return $graph;
        }

        foreach ($graph as &$piece) {
            if (isset($piece['name'])) {
                $translated = $store->get_translation($piece['name'], 'schema:name');
                if ($translated) {
                    $piece['name'] = $translated;
                }
            }
            if (isset($piece['description'])) {
                $translated = $store->get_translation($piece['description'], 'schema:description');
                if ($translated) {
                    $piece['description'] = $translated;
                }
            }
        }

        return $graph;
    }
}
