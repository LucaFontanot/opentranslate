<?php
/**
 * String extractor — scans non-content sources for translatable strings.
 *
 * Post content/title/excerpt are NOT extracted anymore: the user authors a
 * full distinct version per language, stored by Content_Store. This class
 * only covers string-based features: SEO meta, terms, menus, media alt.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * String_Extractor class.
 */
class String_Extractor
{

    /**
     * String store instance.
     *
     * @var String_Store
     */
    private $store;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->store = Core::instance()->get_module('string_store');

        // Extract strings from taxonomy terms and menus.
        add_action('edit_term', array($this, 'extract_from_term'), 10, 3);
        add_action('wp_update_nav_menu', array($this, 'extract_from_menu'), 10, 2);

        // Featured image alt extraction.
        add_action('save_post', array($this, 'extract_from_post'), 20, 3);

        // SEO meta extraction.
        add_action('save_post', array($this, 'extract_seo_meta'), 30, 3);
    }

    /**
     * Extract non-content strings from a saved post.
     *
     * Post title/excerpt/content are NOT extracted — full per-language
     * versions are authored by the user and stored by Content_Store.
     * Only the featured image alt text remains string-based here.
     *
     * @param int $post_id Post ID.
     * @param \WP_Post $post Post object.
     * @param bool $update Whether this is an update.
     */
    public function extract_from_post($post_id, $post, $update)
    {
        // Skip revisions and auto-saves.
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        // Extract featured image alt text.
        $thumbnail_id = get_post_thumbnail_id($post_id);
        if ($thumbnail_id) {
            $alt = get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true);
            if (!empty($alt)) {
                $this->store->find_or_create_string(
                    $alt,
                    'media:' . $thumbnail_id . ':alt',
                    'image_alt',
                    $thumbnail_id
                );
            }
        }
    }

    /**
     * Extract strings from taxonomy terms.
     *
     * @param int $term_id Term ID.
     * @param int $tt_id Term taxonomy ID.
     * @param string $taxonomy Taxonomy name.
     */
    public function extract_from_term($term_id, $tt_id, $taxonomy)
    {
        $term = get_term($term_id, $taxonomy);
        if (!$term || is_wp_error($term)) {
            return;
        }

        if (!empty($term->name)) {
            $this->store->find_or_create_string(
                $term->name,
                'term:' . $term_id . ':name',
                'content',
                $term_id
            );
        }

        if (!empty($term->description)) {
            $this->store->find_or_create_string(
                $term->description,
                'term:' . $term_id . ':description',
                'content',
                $term_id
            );
        }
    }

    /**
     * Extract strings from navigation menu items.
     *
     * @param int $menu_id Menu ID.
     * @param array $menu_data Menu data.
     */
    public function extract_from_menu($menu_id, $menu_data = array())
    {
        $items = wp_get_nav_menu_items($menu_id);
        if (empty($items)) {
            return;
        }

        foreach ($items as $item) {
            if (!empty($item->title)) {
                $this->store->find_or_create_string(
                    $item->title,
                    'menu:' . $menu_id . ':item:' . $item->ID . ':title',
                    'menu',
                    $item->ID
                );
            }
            if (!empty($item->attr_title)) {
                $this->store->find_or_create_string(
                    $item->attr_title,
                    'menu:' . $menu_id . ':item:' . $item->ID . ':attr_title',
                    'menu',
                    $item->ID
                );
            }
        }
    }

    /**
     * Extract SEO meta fields from post (Yoast / RankMath).
     *
     * @param int $post_id Post ID.
     * @param \WP_Post $post Post object.
     * @param bool $update Whether this is an update.
     */
    public function extract_seo_meta($post_id, $post, $update)
    {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        // Yoast SEO.
        $yoast_title = get_post_meta($post_id, '_yoast_wpseo_title', true);
        if (!empty($yoast_title)) {
            $this->store->find_or_create_string(
                $yoast_title,
                'post:' . $post_id . ':seo:yoast_title',
                'seo_meta',
                $post_id
            );
        }

        $yoast_desc = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
        if (!empty($yoast_desc)) {
            $this->store->find_or_create_string(
                $yoast_desc,
                'post:' . $post_id . ':seo:yoast_desc',
                'seo_meta',
                $post_id
            );
        }

        // Rank Math.
        $rank_title = get_post_meta($post_id, 'rank_math_title', true);
        if (!empty($rank_title)) {
            $this->store->find_or_create_string(
                $rank_title,
                'post:' . $post_id . ':seo:rank_title',
                'seo_meta',
                $post_id
            );
        }

        $rank_desc = get_post_meta($post_id, 'rank_math_description', true);
        if (!empty($rank_desc)) {
            $this->store->find_or_create_string(
                $rank_desc,
                'post:' . $post_id . ':seo:rank_desc',
                'seo_meta',
                $post_id
            );
        }
    }
}
