<?php
/**
 * Migration from Polylang.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Migration;

/**
 * Polylang migration class.
 */
class Polylang extends Migration_Base
{

    public function get_source_name()
    {
        return 'Polylang';
    }

    public function source_exists()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'term_taxonomy';
        $count = (int)$wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE taxonomy = %s",
                'language'
            )
        );
        return $count > 0;
    }

    public function run()
    {
        global $wpdb;

        $this->log('Starting migration from Polylang...');

        // Step 1: Migrate languages.
        $this->migrate_languages();

        // Step 2: Migrate post translations → strings.
        $this->migrate_post_translations();

        // Step 3: Migrate string translations (polylang_mo posts).
        $this->migrate_string_translations();

        // Step 4: Migrate slug translations.
        $this->migrate_slug_translations();

        $this->result['message'] = sprintf(
            'Migrated %d languages, %d strings, %d translations, %d slugs from Polylang.',
            $this->result['languages'],
            $this->result['strings'],
            $this->result['translations'],
            $this->result['slugs']
        );

        return $this->result;
    }

    /**
     * Migrate Polylang languages → wp_wpot_languages.
     */
    private function migrate_languages()
    {
        global $wpdb;

        // Polylang stores languages as taxonomy terms.
        $terms = $wpdb->get_results(
            "SELECT t.term_id, t.name, t.slug, tt.description
			FROM {$wpdb->terms} t
			JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
			WHERE tt.taxonomy = 'language'
			ORDER BY tt.term_order ASC"
        );

        if (empty($terms)) {
            $this->log('No Polylang languages found.');
            return;
        }

        $languages_class = \WPOpenTranslate\Core::instance()->get_module('languages');
        if (!$languages_class) {
            $this->result['errors']++;
            return;
        }

        $pll_default = get_option('polylang');
        $default_code = $pll_default['default_lang'] ?? '';

        // Map Polylang slug to locale.
        $polylang_locales = array(
            'en' => 'en_US',
            'it' => 'it_IT',
            'fr' => 'fr_FR',
            'de' => 'de_DE',
            'es' => 'es_ES',
            'pt' => 'pt_PT',
            'ru' => 'ru_RU',
            'zh' => 'zh_CN',
            'ja' => 'ja',
            'ar' => 'ar',
            'nl' => 'nl_NL',
            'pl' => 'pl_PL',
        );

        $is_first = true;
        foreach ($terms as $term) {
            $code = $term->slug;
            $locale = $polylang_locales[$code] ?? $code . '_' . strtoupper($code);
            $name = $term->name;

            if ($this->dry_run) {
                $this->log("[DRY RUN] Would add language: $code ($name, $locale)");
                $this->result['languages']++;
                continue;
            }

            $existing = $languages_class->get_by_code($code);
            if ($existing) {
                $this->log("Language '$code' already exists, skipping.");
                continue;
            }

            $data = array(
                'code' => $code,
                'locale' => $locale,
                'name' => $name,
                'is_rtl' => 0,
                'sort_order' => $this->result['languages'],
                'status' => 'active',
            );

            $result = $languages_class->insert($data);

            if ($result) {
                $this->result['languages']++;

                // Set default if matches Polylang default.
                if ($code === $default_code) {
                    $languages_class->set_default($result);
                }
            } else {
                $this->result['errors']++;
                $this->log("Error adding language: $code");
            }

            $is_first = false;
        }
    }

    /**
     * Migrate Polylang post translations → wp_wpot_strings + wp_wpot_translations.
     *
     * Polylang stores translations as separate posts linked by term_taxonomy 'post_translations'.
     */
    private function migrate_post_translations()
    {
        global $wpdb;

        // Get post translation groups.
        $results = $wpdb->get_results(
            "SELECT tr.object_id as post_id, tr.term_taxonomy_id
			FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			WHERE tt.taxonomy = 'post_translations'"
        );

        if (empty($results)) {
            $this->log('No Polylang post translations found.');
            return;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $languages = \WPOpenTranslate\Core::instance()->get_module('languages');

        if (!$store || !$languages) {
            $this->result['errors']++;
            return;
        }

        // Group by translation relationship.
        $groups = array();
        foreach ($results as $r) {
            $groups[$r->term_taxonomy_id][] = $r->post_id;
        }

        foreach ($groups as $group_posts) {
            if (count($group_posts) < 2) {
                continue;
            }

            // First post is the "original" (source language).
            $source_id = $group_posts[0];
            $source_post = get_post($source_id);

            if (!$source_post || 'publish' !== $source_post->post_status) {
                continue;
            }

            // Find language for source post.
            $source_lang = $this->get_post_language_polylang($source_id);
            if (!$source_lang) {
                continue;
            }

            // Register source strings.
            $this->register_post_strings($source_post, $source_lang);

            // For each translation, translate the strings.
            for ($i = 1; $i < count($group_posts); $i++) {
                $trans_id = $group_posts[$i];
                $trans_post = get_post($trans_id);
                if (!$trans_post) {
                    continue;
                }

                $trans_lang = $this->get_post_language_polylang($trans_id);
                if (!$trans_lang) {
                    continue;
                }

                $src_lang_obj = $languages->get_by_code($source_lang);
                $tgt_lang_obj = $languages->get_by_code($trans_lang);

                if (!$src_lang_obj || !$tgt_lang_obj) {
                    continue;
                }

                // Migrate title.
                if (!empty($trans_post->post_title)) {
                    $string = $store->find_or_create_string($source_post->post_title, 'post:' . $source_id . ':title', 'content', $source_id);
                    if ($string && !$this->dry_run) {
                        $store->translate($string->id, $tgt_lang_obj->id, $trans_post->post_title);
                        $this->result['translations']++;
                    }
                }

                // Migrate content.
                if (!empty($trans_post->post_content)) {
                    $stripped_source = wp_strip_all_tags($source_post->post_content);
                    $stripped_trans = wp_strip_all_tags($trans_post->post_content);

                    if (!empty($stripped_source) && !empty($stripped_trans)) {
                        $string = $store->find_or_create_string($stripped_source, 'post:' . $source_id . ':content', 'content', $source_id);
                        if ($string && !$this->dry_run) {
                            $store->translate($string->id, $tgt_lang_obj->id, $stripped_trans);
                            $this->result['translations']++;
                        }
                    }
                }

                // Migrate slug.
                if (!empty($trans_post->post_name) && $trans_post->post_name !== $source_post->post_name) {
                    if (!$this->dry_run) {
                        $rewrite = \WPOpenTranslate\Core::instance()->get_module('rewrite');
                        if ($rewrite) {
                            $rewrite->set_translated_slug($source_id, $source_post->post_type, $tgt_lang_obj->id, $trans_post->post_name);
                            $this->result['slugs']++;
                        }
                    } else {
                        $this->result['slugs']++;
                    }
                }
            }

            $this->result['strings']++;
        }
    }

    /**
     * Migrate Polylang string translations (polylang_mo posts).
     */
    private function migrate_string_translations()
    {
        global $wpdb;

        $pll_mo = $wpdb->get_results(
            "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'polylang_mo' AND post_status = 'publish'"
        );

        if (empty($pll_mo)) {
            return;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $languages = \WPOpenTranslate\Core::instance()->get_module('languages');

        if (!$store || !$languages) {
            return;
        }

        foreach ($pll_mo as $mo) {
            // Polylang MO posts store translations as serialized data in post_content.
            $data = get_post_meta($mo->ID, '_pll_strings_translations', true);
            if (empty($data) || !is_array($data)) {
                continue;
            }

            $lang_code = get_post_meta($mo->ID, '_pll_lang', true);
            $lang_obj = $languages->get_by_code($lang_code);
            if (!$lang_obj) {
                continue;
            }

            foreach ($data as $original => $translated) {
                if (empty($translated)) {
                    continue;
                }

                $string = $store->find_or_create_string($original, 'polylang:mo:' . $mo->ID, 'gettext', null, $mo->post_title);

                if ($string && !$this->dry_run) {
                    $store->translate($string->id, $lang_obj->id, $translated);
                    $this->result['translations']++;
                }
                $this->result['strings']++;
            }
        }
    }

    /**
     * Migrate Polylang slug translations.
     */
    private function migrate_slug_translations()
    {
        // Slugs are handled in post_translations migration above.
        // Additional slug migration for terms can be added here.
    }

    /**
     * Get the Polylang language code for a post.
     *
     * @param int $post_id Post ID.
     * @return string|null
     */
    private function get_post_language_polylang($post_id)
    {
        $terms = wp_get_object_terms($post_id, 'language');
        if (is_wp_error($terms) || empty($terms)) {
            return null;
        }
        return $terms[0]->slug;
    }

    /**
     * Register post strings for migration.
     *
     * @param \WP_Post $post Post object.
     * @param string $lang_code Language code.
     */
    private function register_post_strings($post, $lang_code)
    {
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return;
        }

        $store->find_or_create_string($post->post_title, 'post:' . $post->ID . ':title', 'content', $post->ID);
        if (!empty($post->post_excerpt)) {
            $store->find_or_create_string($post->post_excerpt, 'post:' . $post->ID . ':excerpt', 'content', $post->ID);
        }
        if (!empty($post->post_content)) {
            $stripped = wp_strip_all_tags($post->post_content);
            if (!empty($stripped)) {
                $store->find_or_create_string($stripped, 'post:' . $post->ID . ':content', 'content', $post->ID);
            }
        }
    }
}
