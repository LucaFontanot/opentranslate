<?php
/**
 * String extractor — scans content and extracts translatable strings on save.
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

        // Extract strings on post save.
        add_action('save_post', array($this, 'extract_from_post'), 20, 3);
        add_action('edit_term', array($this, 'extract_from_term'), 10, 3);
        add_action('wp_update_nav_menu', array($this, 'extract_from_menu'), 10, 2);

        // SEO meta extraction.
        add_action('save_post', array($this, 'extract_seo_meta'), 30, 3);

        // One-time backfill of content that already existed when the plugin
        // was activated. Strings are normally discovered on save_post, so
        // pre-existing posts/pages have no string records and cannot be
        // translated until re-saved. The activation hook sets a flag; we run
        // the scan on the next admin request.
        add_action('admin_init', array($this, 'maybe_backfill_existing_content'));
    }

    /**
     * Run the one-time backfill scan if the activation flag is set.
     */
    public function maybe_backfill_existing_content()
    {
        if (!get_option('wpot_backfill_pending')) {
            return;
        }

        // Clear the flag first so a fatal mid-scan can't loop forever.
        delete_option('wpot_backfill_pending');

        $this->backfill_existing_content();
    }

    /**
     * Extract strings from all existing published content.
     *
     * Iterates every public post type and re-runs the same extraction that
     * save_post performs, so content authored before activation becomes
     * translatable without needing a manual re-save.
     *
     * @return int Number of posts scanned.
     */
    public function backfill_existing_content()
    {
        $post_types = get_post_types(array('public' => true), 'names');
        unset($post_types['attachment']);
        if (empty($post_types)) {
            return 0;
        }

        $scanned = 0;
        $paged = 1;
        $per_page = 100;

        do {
            $posts = get_posts(
                array(
                    'post_type' => array_values($post_types),
                    'post_status' => array('publish', 'draft', 'pending', 'private'),
                    'posts_per_page' => $per_page,
                    'paged' => $paged,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'suppress_filters' => true,
                    'no_found_rows' => true,
                )
            );

            foreach ($posts as $post) {
                $this->extract_from_post($post->ID, $post, true);
                $this->extract_seo_meta($post->ID, $post, true);
                $scanned++;
            }

            $paged++;
        } while (count($posts) === $per_page);

        return $scanned;
    }

    /**
     * Extract translatable strings from a saved post.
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

        // Skip non-public post types.
        $post_type_obj = get_post_type_object($post->post_type);
        if (!$post_type_obj || !$post_type_obj->public) {
            return;
        }

        // Preload all existing strings for this post into memory.
        // Turns N individual SELECT queries into 1 batch query — critical
        // for pages with many blocks/text nodes (1300+ queries → 1).
        $this->store->preload_for_object($post_id);

        // Extract post title.
        if (!empty($post->post_title)) {
            $this->store->find_or_create_string(
                $post->post_title,
                'post:' . $post_id . ':title',
                'content',
                $post_id
            );
        }

        // Extract post excerpt.
        if (!empty($post->post_excerpt)) {
            $this->store->find_or_create_string(
                $post->post_excerpt,
                'post:' . $post_id . ':excerpt',
                'content',
                $post_id
            );
        }

        // Extract from post content (Gutenberg blocks or classic HTML).
        if (!empty($post->post_content)) {
            $this->extract_from_content($post->post_content, $post_id);
        }

        // Extract post slug (original).
        if (!empty($post->post_name)) {
            $this->store->find_or_create_string(
                $post->post_name,
                'post:' . $post_id . ':slug',
                'slug',
                $post_id
            );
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
     * Extract strings from post content (Gutenberg blocks or HTML).
     *
     * @param string $content Post content.
     * @param int $post_id Post ID.
     */
    public function extract_from_content($content, $post_id)
    {
        // Check if it's Gutenberg content.
        if (has_blocks($content)) {
            $blocks = parse_blocks($content);
            $this->extract_from_blocks($blocks, $post_id);
        } else {
            // Classic content — extract paragraphs of text.
            $this->extract_from_html($content, $post_id);
        }
    }

    /**
     * Recursively extract translatable text from Gutenberg blocks.
     *
     * @param array $blocks Parsed blocks.
     * @param int $post_id Post ID.
     */
    private function extract_from_blocks($blocks, $post_id)
    {
        foreach ($blocks as $block) {
            $block_name = $block['blockName'] ?? 'core/freeform';

            // Extract from block attributes that contain text.
            $attrs = $block['attrs'] ?? array();
            foreach ($attrs as $key => $value) {
                if (is_string($value) && !empty(trim($value)) && !$this->is_url_or_code($value)) {
                    $this->store->find_or_create_string(
                        $value,
                        'post:' . $post_id . ':block:' . $block_name . ':' . $key,
                        'content',
                        $post_id
                    );
                }
            }

            // Extract from innerHTML (text content of the block).
            $inner_html = $block['innerHTML'] ?? '';
            if (!empty($inner_html)) {
                // Custom HTML blocks: extract each contiguous text run between
                // tags as its own string.  A merged tag-stripped string (e.g.
                // "Hello world" from <p>Hello <strong>world</strong></p>) never
                // appears literally in the rendered HTML, so str_replace-based
                // translation injection can never match it.  Per-segment
                // strings ("Hello", "world") appear verbatim in the markup.
                if ('core/html' === $block_name) {
                    $texts = $this->extract_html_segments($inner_html);
                } else {
                    $texts = $this->extract_text_nodes($inner_html);
                }
                foreach ($texts as $i => $text) {
                    $this->store->find_or_create_string(
                        $text,
                        'post:' . $post_id . ':block:' . $block_name . ':text:' . $i,
                        'content',
                        $post_id
                    );
                }
            }

            // Recurse into inner blocks.
            if (!empty($block['innerBlocks'])) {
                $this->extract_from_blocks($block['innerBlocks'], $post_id);
            }
        }
    }

    /**
     * Extract translatable text from classic HTML content.
     *
     * @param string $html HTML content.
     * @param int $post_id Post ID.
     */
    private function extract_from_html($html, $post_id)
    {
        $texts = $this->extract_text_nodes($html);
        foreach ($texts as $i => $text) {
            $this->store->find_or_create_string(
                $text,
                'post:' . $post_id . ':html:' . $i,
                'content',
                $post_id
            );
        }
    }

    /**
     * Extract visible text nodes from HTML.
     *
     * @param string $html HTML string.
     * @return array Array of text strings.
     */
    private function extract_text_nodes($html)
    {
        // Strip script and style tags along with their contents.
        $html = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $html);
        $html = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $html);

        // Strip remaining HTML tags.
        $text = wp_strip_all_tags($html);

        // Split on whitespace runs and filter.
        $lines = preg_split('/[\r\n]+/', $text);
        $results = array();
        foreach ($lines as $line) {
            $line = trim($line);
            if (!empty($line) && strlen($line) > 1) {
                $results[] = $line;
            }
        }

        return $results;
    }

    /**
     * Extract contiguous text segments from HTML — one string per text run
     * between tags, with entities preserved.
     *
     * Unlike extract_text_nodes() (which strips all tags and merges runs),
     * each returned segment appears VERBATIM in the source HTML, so
     * str_replace-based translation injection can match it.  Used for
     * custom HTML (core/html) blocks where tags live inside the block's
     * innerHTML.
     *
     * @param string $html HTML string.
     * @return array Array of text segments.
     */
    public function extract_html_segments($html)
    {
        // Strip script and style tags along with their contents.
        $html = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $html);
        $html = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $html);

        // Split into text runs between tags.  Entities are NOT decoded —
        // they must match the raw markup at render time.
        $segments = preg_split('/<[^>]*>/', $html);
        $results = array();
        foreach ($segments as $segment) {
            $segment = trim(preg_replace('/\s+/', ' ', $segment));
            if (!empty($segment) && strlen($segment) > 1) {
                $results[] = $segment;
            }
        }

        return $results;
    }

    /**
     * Check if a string looks like a URL or code (skip these).
     *
     * @param string $value String to check.
     * @return bool
     */
    private function is_url_or_code($value)
    {
        if (preg_match('/^(https?:\/\/|#|\.\/|\.\.\/|\{|\}|function\s*\(|<[a-z]+)/i', trim($value))) {
            return true;
        }
        if (strlen($value) > 500) {
            return true; // Skip very long strings (likely URLs or serialized data).
        }
        return false;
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

        if (!empty($term->slug)) {
            $this->store->find_or_create_string(
                $term->slug,
                'term:' . $term_id . ':slug',
                'slug',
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

        // Preload strings for this post (no-op if already loaded).
        $this->store->preload_for_object($post_id);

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
