<?php
/**
 * Content store — full per-language content versions for posts.
 *
 * The USER authors a distinct version of each page per language. The default
 * language IS the WordPress post itself; every other language gets a full
 * (title, content, excerpt) row in wp_wpot_content. The frontend serves the
 * stored version wholesale — no string extraction, no render-time rewriting.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Content_Store class.
 */
class Content_Store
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

        // Serve the stored version for the current language. Runs after
        // parse_request (language detection is reliable there) and before
        // any rendering, so blocks, page builders and excerpts all see the
        // correct version without per-string rewriting.
        add_filter('the_posts', array($this, 'translate_posts'), 10, 2);

        // The document <title> for singular pages reads the queried object,
        // which WordPress snapshots at parse time (get_page_by_path) — it is
        // a DIFFERENT WP_Post instance than the one the_posts swaps. Filter
        // the title directly so the browser tab matches the served version.
        add_filter('single_post_title', array($this, 'filter_single_post_title'), 20, 2);

        // Clean up versions when a post is deleted.
        add_action('delete_post', array($this, 'delete_versions'));
    }

    /**
     * Translate the singular post title (document <title> tag).
     *
     * @param string   $title Post title.
     * @param \WP_Post $post  Queried post object.
     * @return string
     */
    public function filter_single_post_title($title, $post)
    {
        if (is_admin() || is_preview()) {
            return $title;
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return $title;
        }

        $lang = $this->languages ? $this->languages->get_current() : null;
        if (!$lang || $this->languages->is_default()) {
            return $title;
        }

        $version = $this->get_version($post->ID, $lang->id);
        if ($version && null !== $version->title && '' !== $version->title) {
            return $version->title;
        }

        return $title;
    }

    /**
     * Get the stored content version for a post and language.
     *
     * @param int $post_id     Post ID.
     * @param int $language_id Language ID.
     * @return object|null Row object or null when no version exists.
     */
    public function get_version($post_id, $language_id)
    {
        $cache_key = 'content_post_' . (int)$post_id;
        $versions = wp_cache_get($cache_key, 'wpot');

        if (false === $versions) {
            global $wpdb;
            $table = $wpdb->prefix . 'wpot_content';
            // phpcs:ignore WordPress.DB.PreparedSQL
            $rows = $wpdb->get_results(
                $wpdb->prepare("SELECT * FROM {$table} WHERE object_id = %d", $post_id)
            );

            $versions = array();
            foreach ($rows as $row) {
                $versions[(int)$row->language_id] = $row;
            }
            wp_cache_set($cache_key, $versions, 'wpot');
        }

        return isset($versions[(int)$language_id]) ? $versions[(int)$language_id] : null;
    }

    /**
     * Save (upsert) the full content version for a post and language.
     *
     * The default language is never stored — it lives in the WordPress post.
     *
     * @param int    $post_id     Post ID.
     * @param int    $language_id Language ID.
     * @param string $title       Full translated title.
     * @param string $content     Full translated content (raw Gutenberg markup).
     * @param string $excerpt     Full translated excerpt.
     * @return bool True on success.
     */
    public function save_version($post_id, $language_id, $title, $content, $excerpt)
    {
        $default = $this->languages ? $this->languages->get_default() : null;
        if ($default && (int)$language_id === (int)$default->id) {
            return false; // Default language is the post itself.
        }

        global $wpdb;
        $table = $wpdb->prefix . 'wpot_content';

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE object_id = %d AND language_id = %d",
                $post_id,
                $language_id
            )
        );

        $data = array(
            'title' => $title,
            'content' => $content,
            'excerpt' => $excerpt,
            'updated_at' => current_time('mysql'),
            'updated_by' => get_current_user_id(),
        );
        $formats = array('%s', '%s', '%s', '%s', '%d');

        if ($existing) {
            $updated = $wpdb->update($table, $data, array('id' => $existing), $formats, array('%d'));
        } else {
            $data['object_id'] = $post_id;
            $data['language_id'] = $language_id;
            $formats[] = '%d';
            $formats[] = '%d';
            $updated = $wpdb->insert($table, $data, $formats);
        }

        wp_cache_delete('content_post_' . (int)$post_id, 'wpot');

        return false !== $updated;
    }

    /**
     * Delete all content versions for a post.
     *
     * @param int $post_id Post ID.
     * @return bool True on success.
     */
    public function delete_versions($post_id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_content';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $deleted = $wpdb->delete($table, array('object_id' => $post_id), array('%d'));

        wp_cache_delete('content_post_' . (int)$post_id, 'wpot');

        return false !== $deleted;
    }

    /**
     * Delete all content versions in a language.
     *
     * Called when a language is deleted.
     *
     * @param int $language_id Language ID.
     * @return bool True on success.
     */
    public function delete_for_language($language_id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_content';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $deleted = $wpdb->delete($table, array('language_id' => $language_id), array('%d'));

        // Object cache entries are keyed per post; a full flush is the only
        // safe invalidation without enumerating every affected post.
        wp_cache_flush();

        return false !== $deleted;
    }

    /**
     * Swap post content to the stored version for the current language.
     *
     * @param array    $posts Array of WP_Post objects.
     * @param \WP_Query $query The query object.
     * @return array
     */
    public function translate_posts($posts, $query)
    {
        // Only the main query on the frontend. REST requests serve the
        // default content (guards /wp/v2/posts responses), previews show
        // the draft as-is, and admin lists don't need translation.
        if (!$query->is_main_query() || is_admin() || is_preview()) {
            return $posts;
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return $posts;
        }
        if (empty($posts)) {
            return $posts;
        }

        $lang = $this->languages ? $this->languages->get_current() : null;
        if (!$lang || $this->languages->is_default()) {
            return $posts;
        }

        $ids = array();
        foreach ($posts as $post) {
            if ($post instanceof \WP_Post) {
                $ids[] = (int)$post->ID;
            }
        }
        if (empty($ids)) {
            return $posts;
        }

        // One batched query for every post in the main query.
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_content';
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE object_id IN ({$placeholders}) AND language_id = %d",
                array_merge($ids, array((int)$lang->id))
            )
        );

        $versions = array();
        foreach ($rows as $row) {
            $versions[(int)$row->object_id] = $row;
        }
        if (empty($versions)) {
            return $posts;
        }

        foreach ($posts as $post) {
            if (!($post instanceof \WP_Post) || !isset($versions[$post->ID])) {
                continue;
            }
            $version = $versions[$post->ID];
            // Empty fields fall back to the default-language value so a
            // partially translated version never renders a broken title.
            if (null !== $version->title && '' !== $version->title) {
                $post->post_title = $version->title;
            }
            if (null !== $version->content && '' !== $version->content) {
                $post->post_content = $version->content;
            }
            if (null !== $version->excerpt && '' !== $version->excerpt) {
                $post->post_excerpt = $version->excerpt;
            }
        }

        return $posts;
    }
}
