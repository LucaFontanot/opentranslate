<?php
/**
 * Migration from TranslatePress.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Migration;

/**
 * TranslatePress migration class.
 */
class Translatepress extends Migration_Base
{

    public function get_source_name()
    {
        return 'TranslatePress';
    }

    public function source_exists()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'trp_dictionary_en_us_it_it';
        $exists = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name LIKE %s",
                DB_NAME,
                $wpdb->prefix . 'trp_%'
            )
        );
        return $exists > 0;
    }

    public function run()
    {
        global $wpdb;

        $this->log('Starting migration from TranslatePress...');

        // Step 1: Discover TranslatePress languages.
        $trp_settings = get_option('trp_settings', array());
        $published_languages = $trp_settings['publish-languages'] ?? array();
        $default_language = $trp_settings['default-language'] ?? 'en_US';
        $translation_langs = $trp_settings['translation-languages'] ?? array();

        if (empty($published_languages)) {
            $this->result['message'] = 'No TranslatePress languages found.';
            return $this->result;
        }

        // Step 2: Migrate languages.
        $this->migrate_languages($published_languages, $default_language);

        // Step 3: Migrate translations from TRP tables.
        $this->migrate_translations($published_languages, $default_language);

        // Step 4: Migrate gettext strings.
        $this->migrate_gettext_strings($published_languages, $default_language);

        $this->result['message'] = sprintf(
            'Migrated %d languages, %d strings, %d translations from TranslatePress.',
            $this->result['languages'],
            $this->result['strings'],
            $this->result['translations']
        );

        return $this->result;
    }

    /**
     * Migrate TranslatePress languages.
     *
     * @param array $languages Published language codes (locales).
     * @param string $default_locale Default locale.
     */
    private function migrate_languages($languages, $default_locale)
    {
        $languages_class = \WPOpenTranslate\Core::instance()->get_module('languages');
        if (!$languages_class) {
            $this->result['errors']++;
            return;
        }

        // Locale to name/code mapping.
        $locale_map = array(
            'en_US' => array('code' => 'en', 'name' => 'English'),
            'it_IT' => array('code' => 'it', 'name' => 'Italiano'),
            'fr_FR' => array('code' => 'fr', 'name' => 'Français'),
            'de_DE' => array('code' => 'de', 'name' => 'Deutsch'),
            'es_ES' => array('code' => 'es', 'name' => 'Español'),
            'pt_PT' => array('code' => 'pt', 'name' => 'Português'),
            'ru_RU' => array('code' => 'ru', 'name' => 'Русский'),
            'zh_CN' => array('code' => 'zh', 'name' => '中文'),
            'ja' => array('code' => 'ja', 'name' => '日本語'),
            'ar' => array('code' => 'ar', 'name' => 'العربية'),
            'nl_NL' => array('code' => 'nl', 'name' => 'Nederlands'),
            'pl_PL' => array('code' => 'pl', 'name' => 'Polski'),
        );

        $sort_order = 0;
        foreach ($languages as $locale) {
            $info = $locale_map[$locale] ?? array(
                'code' => substr($locale, 0, 2),
                'name' => $locale,
            );

            if ($this->dry_run) {
                $this->log("[DRY RUN] Would add language: {$info['code']} ({$info['name']}, $locale)");
                $this->result['languages']++;
                continue;
            }

            $existing = $languages_class->get_by_code($info['code']);
            if ($existing) {
                $this->log("Language '{$info['code']}' already exists, skipping.");
                continue;
            }

            $result = $languages_class->insert(
                array(
                    'code' => $info['code'],
                    'locale' => $locale,
                    'name' => $info['name'],
                    'is_rtl' => in_array($info['code'], array('ar', 'he', 'fa'), true) ? 1 : 0,
                    'sort_order' => $sort_order++,
                    'status' => 'active',
                )
            );

            if ($result) {
                $this->result['languages']++;
                if ($locale === $default_locale) {
                    $languages_class->set_default($result);
                }
            } else {
                $this->result['errors']++;
            }
        }
    }

    /**
     * Migrate TranslatePress dictionary translations.
     *
     * @param array $languages Published language locales.
     * @param string $default_locale Source locale.
     */
    private function migrate_translations($languages, $default_locale)
    {
        global $wpdb;

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $languages_mod = \WPOpenTranslate\Core::instance()->get_module('languages');

        if (!$store || !$languages_mod) {
            $this->result['errors']++;
            return;
        }

        $default_code = substr($default_locale, 0, 2);
        $default_lang = $languages_mod->get_by_code($default_code);

        foreach ($languages as $locale) {
            if ($locale === $default_locale) {
                continue;
            }

            $target_code = substr($locale, 0, 2);
            $target_lang = $languages_mod->get_by_code($target_code);

            if (!$target_lang) {
                $this->log("Target language not configured: $target_code. Skipping.");
                continue;
            }

            // TRP table names are like: wp_trp_dictionary_en_us_it_it
            $table_name = $wpdb->prefix . 'trp_dictionary_' . strtolower($default_locale) . '_' . strtolower($locale);

            // phpcs:ignore WordPress.DB.PreparedSQL
            $table_exists = $wpdb->get_var(
                $wpdb->prepare(
                    'SHOW TABLES LIKE %s',
                    $table_name
                )
            );

            if (!$table_exists) {
                // Try without region: wp_trp_dictionary_en_it
                $table_name = $wpdb->prefix . 'trp_dictionary_' . $default_code . '_' . $target_code;
                // phpcs:ignore WordPress.DB.PreparedSQL
                $table_exists = $wpdb->get_var(
                    $wpdb->prepare(
                        'SHOW TABLES LIKE %s',
                        $table_name
                    )
                );
            }

            if (!$table_exists) {
                $this->log("TRP table not found: $table_name. Skipping $locale.");
                continue;
            }

            // Fetch all translations.
            // phpcs:ignore WordPress.DB.PreparedSQL
            $rows = $wpdb->get_results(
                "SELECT original, translated, status, block_type, domain FROM {$table_name}
				WHERE translated != '' AND status != 0
				ORDER BY id ASC"
            );

            foreach ($rows as $row) {
                if (empty($row->translated)) {
                    continue;
                }

                // TranslatePress stores per-string translations; the plugin
                // now uses full per-language content versions for posts, so
                // only gettext strings (block_type != 0) can be imported.
                // Content strings would be dead rows — skip them.
                if (0 === (int)$row->block_type) {
                    continue;
                }

                $context = 'trp:' . ($row->block_type ?? 'string');
                $source_type = 'gettext';

                if ($this->dry_run) {
                    $this->result['strings']++;
                    $this->result['translations']++;
                    continue;
                }

                $string = $store->find_or_create_string(
                    $row->original,
                    $context,
                    $source_type,
                    null,
                    $row->domain ?: null
                );

                if ($string) {
                    $status = 'translated';
                    if (1 === (int)$row->status) {
                        $status = 'draft';
                    }

                    $store->translate($string->id, $target_lang->id, $row->translated, $status);
                    $this->result['translations']++;
                }

                $this->result['strings']++;
            }

            $this->log("Migrated {$this->result['translations']} translations for $target_code.");
        }
    }

    /**
     * Migrate TranslatePress gettext strings.
     *
     * @param array $languages Published language locales.
     * @param string $default_locale Source locale.
     */
    private function migrate_gettext_strings($languages, $default_locale)
    {
        global $wpdb;

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $languages_mod = \WPOpenTranslate\Core::instance()->get_module('languages');

        if (!$store || !$languages_mod) {
            return;
        }

        foreach ($languages as $locale) {
            if ($locale === $default_locale) {
                continue;
            }

            $target_code = substr($locale, 0, 2);
            $target_lang = $languages_mod->get_by_code($target_code);
            if (!$target_lang) {
                continue;
            }

            $table_name = $wpdb->prefix . 'trp_gettext_' . strtolower($locale);
            // phpcs:ignore WordPress.DB.PreparedSQL
            $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name));

            if (!$table_exists) {
                continue;
            }

            // phpcs:ignore WordPress.DB.PreparedSQL
            $rows = $wpdb->get_results(
                "SELECT original, translated, status, domain FROM {$table_name}
				WHERE translated != '' AND status != 0"
            );

            foreach ($rows as $row) {
                if ($this->dry_run) {
                    $this->result['strings']++;
                    $this->result['translations']++;
                    continue;
                }

                $string = $store->find_or_create_string(
                    $row->original,
                    'gettext:' . ($row->domain ?: ''),
                    'gettext',
                    null,
                    $row->domain ?: null
                );

                if ($string) {
                    $store->translate($string->id, $target_lang->id, $row->translated);
                    $this->result['translations']++;
                }
                $this->result['strings']++;
            }
        }
    }
}
