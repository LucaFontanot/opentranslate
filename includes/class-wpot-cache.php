<?php
/**
 * Cache wrapper — persistent object cache with transient fallback.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Cache class.
 */
class Cache
{

    /**
     * Cache group prefix.
     *
     * @var string
     */
    private $group = 'wpot';

    /**
     * Get a cached value.
     *
     * @param string $key Cache key.
     * @param mixed $default Default value if not found.
     * @return mixed
     */
    public function get($key, $default = null)
    {
        $value = wp_cache_get($key, $this->group);
        if (false !== $value) {
            return $value;
        }

        // Try transients for persistent storage.
        $value = get_transient('wpot_' . $key);
        if (false !== $value) {
            // Repopulate object cache.
            wp_cache_set($key, $value, $this->group);
            return $value;
        }

        // Cache the default in the object cache so subsequent calls
        // within the same request don't hit get_transient() again.
        wp_cache_set($key, $default, $this->group);

        return $default;
    }

    /**
     * Set a cached value.
     *
     * @param string $key Cache key.
     * @param mixed $value Value to cache.
     * @param int $expiration Expiration in seconds. 0 = no expiration.
     * @return bool
     */
    public function set($key, $value, $expiration = 3600)
    {
        wp_cache_set($key, $value, $this->group);

        if ($expiration > 0) {
            set_transient('wpot_' . $key, $value, $expiration);
        } else {
            // Long-lived cache: store with a long expiration.
            set_transient('wpot_' . $key, $value, WEEK_IN_SECONDS);
        }

        return true;
    }

    /**
     * Delete a cached value.
     *
     * @param string $key Cache key.
     * @return bool
     */
    public function delete($key)
    {
        wp_cache_delete($key, $this->group);
        return delete_transient('wpot_' . $key);
    }

    /**
     * Flush all WP OpenTranslate caches.
     */
    public function flush()
    {
        global $wpdb;
        // Delete all our transients.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like('_transient_wpot_') . '%'
            )
        );
        // Also delete timeout entries.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like('_transient_timeout_wpot_') . '%'
            )
        );

        // Object cache can't be flushed by group in all setups, so we skip.
    }

    /**
     * Get all translations for a language, cached.
     *
     * @param int $language_id Language ID.
     * @return array Associative array of string_id => translated_text.
     */
    public function get_translations_for_language($language_id)
    {
        $cache_key = 'translations_lang_' . $language_id;
        $cached = $this->get($cache_key);

        if (null !== $cached) {
            return $cached;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'wpot_translations';
        // phpcs:ignore WordPress.DB.PreparedSQL
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT string_id, translated_text FROM {$table} WHERE language_id = %d AND status = 'translated'",
                $language_id
            )
        );

        $translations = array();
        foreach ($results as $row) {
            $translations[(int)$row->string_id] = $row->translated_text;
        }

        $this->set($cache_key, $translations, HOUR_IN_SECONDS);

        return $translations;
    }

    /**
     * Invalidate translations cache for a language.
     *
     * @param int $language_id Language ID.
     */
    public function invalidate_translations($language_id)
    {
        $this->delete('translations_lang_' . $language_id);
        $this->delete('string_map');
    }
}
