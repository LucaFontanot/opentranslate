<?php
/**
 * Rank Math SEO compatibility bridge.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Compat;

/**
 * RankMath compat class.
 */
class RankMath
{

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_filter('rank_math/frontend/title', array($this, 'filter_title'), 20);
        add_filter('rank_math/frontend/description', array($this, 'filter_description'), 20);
        add_filter('rank_math/opengraph/facebook/title', array($this, 'filter_title'), 20);
        add_filter('rank_math/opengraph/facebook/description', array($this, 'filter_description'), 20);
    }

    /**
     * Translate Rank Math title.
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
            $translated = $store->get_translation($title, 'post:' . $post_id . ':seo:rank_title');
            if ($translated) {
                return $translated;
            }
        }

        return $title;
    }

    /**
     * Translate Rank Math description.
     *
     * @param string $desc Original description.
     * @return string
     */
    public function filter_description($desc)
    {
        if (empty($desc) || is_admin()) {
            return $desc;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $post_id = get_the_ID();

        if ($store && $post_id) {
            $translated = $store->get_translation($desc, 'post:' . $post_id . ':seo:rank_desc');
            if ($translated) {
                return $translated;
            }
        }

        return $desc;
    }
}
