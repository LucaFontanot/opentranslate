<?php
/**
 * Database schema management.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Handles creation and updates of custom tables.
 */
class DB
{

    /**
     * Create or update all custom tables.
     *
     * Uses dbDelta for safe schema evolution.
     */
    public static function create_tables()
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = array();

        // Languages table.
        $table_languages = $wpdb->prefix . 'wpot_languages';
        $sql[] = "CREATE TABLE {$table_languages} (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT,
			code VARCHAR(10) NOT NULL,
			locale VARCHAR(15) NOT NULL,
			name VARCHAR(60) NOT NULL,
			flag VARCHAR(10) DEFAULT '',
			is_default TINYINT(1) NOT NULL DEFAULT 0,
			is_rtl TINYINT(1) NOT NULL DEFAULT 0,
			sort_order INT NOT NULL DEFAULT 0,
			status ENUM('active','draft') NOT NULL DEFAULT 'active',
			PRIMARY KEY (id),
			UNIQUE KEY uniq_code (code),
			UNIQUE KEY uniq_locale (locale)
		) {$charset_collate};";

        // Strings table — discovered translatable strings.
        $table_strings = $wpdb->prefix . 'wpot_strings';
        $sql[] = "CREATE TABLE {$table_strings} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			original_hash CHAR(32) NOT NULL,
			original_text LONGTEXT NOT NULL,
			context VARCHAR(190) DEFAULT '',
			source_type ENUM('content','gettext','menu','widget','seo_meta','image_alt','slug','option') NOT NULL DEFAULT 'content',
			object_id BIGINT UNSIGNED NULL DEFAULT NULL,
			domain VARCHAR(60) DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_hash_context (original_hash, context)
		) {$charset_collate};";

        // Translations table.
        $table_translations = $wpdb->prefix . 'wpot_translations';
        $sql[] = "CREATE TABLE {$table_translations} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			string_id BIGINT UNSIGNED NOT NULL,
			language_id INT UNSIGNED NOT NULL,
			translated_text LONGTEXT DEFAULT NULL,
			status ENUM('untranslated','draft','translated') NOT NULL DEFAULT 'untranslated',
			updated_at DATETIME DEFAULT NULL,
			updated_by BIGINT UNSIGNED DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_string_lang (string_id, language_id),
			KEY idx_language_status (language_id, status),
			KEY idx_string_status (string_id, status)
		) {$charset_collate};";

        // Slugs table.
        $table_slugs = $wpdb->prefix . 'wpot_slugs';
        $sql[] = "CREATE TABLE {$table_slugs} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			object_id BIGINT UNSIGNED NOT NULL,
			object_type VARCHAR(20) NOT NULL DEFAULT 'post',
			language_id INT UNSIGNED NOT NULL,
			translated_slug VARCHAR(200) NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_object_lang (object_id, object_type, language_id),
			KEY idx_type_lang (object_type, language_id)
		) {$charset_collate};";

        // Media translations table.
        $table_media = $wpdb->prefix . 'wpot_media';
        $sql[] = "CREATE TABLE {$table_media} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			attachment_id BIGINT UNSIGNED NOT NULL,
			language_id INT UNSIGNED NOT NULL,
			translated_alt VARCHAR(255) DEFAULT NULL,
			translated_title VARCHAR(255) DEFAULT NULL,
			alt_attachment_id BIGINT UNSIGNED DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_att_lang (attachment_id, language_id)
		) {$charset_collate};";

        // Full per-language content versions — one row per post + language.
        // Only non-default languages are stored; the default language IS the
        // WordPress post itself. Missing row = fallback to the default content.
        $table_content = $wpdb->prefix . 'wpot_content';
        $sql[] = "CREATE TABLE {$table_content} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			object_id BIGINT UNSIGNED NOT NULL,
			language_id INT UNSIGNED NOT NULL,
			title TEXT DEFAULT NULL,
			content LONGTEXT DEFAULT NULL,
			excerpt TEXT DEFAULT NULL,
			updated_at DATETIME DEFAULT NULL,
			updated_by BIGINT UNSIGNED DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_object_lang (object_id, language_id),
			KEY idx_language (language_id)
		) {$charset_collate};";

        dbDelta($sql);

        // Store current DB version.
        update_option('wpot_db_version', WPOT_DB_VERSION);
    }

    /**
     * Check if DB upgrade is needed.
     */
    public static function maybe_upgrade()
    {
        $installed_version = get_option('wpot_db_version', '0');
        if (version_compare($installed_version, WPOT_DB_VERSION, '<')) {
            // One-time migration: the plugin no longer extracts strings from
            // post content — full per-language content versions replaced the
            // per-string model. Discard all post-content strings and their
            // translations (owner decision: translations are recreated
            // manually). term:% strings are preserved — WooCommerce term
            // names use source_type 'content' and remain string-translated.
            self::migrate_content_strings_to_full_versions($installed_version);

            self::create_tables();
        }
    }

    /**
     * One-time migration from the string-based content model to full content
     * versions. Deletes post-content strings (source_type 'content', except
     * term:% contexts) and their translations. Runs only when upgrading an
     * existing install from before WPOT_DB_VERSION 1.1.0.
     *
     * @param string $installed_version Previously installed DB version.
     */
    private static function migrate_content_strings_to_full_versions($installed_version)
    {
        if ('0' === $installed_version || version_compare($installed_version, '1.1.0', '>=')) {
            return;
        }

        global $wpdb;
        $strings_table = $wpdb->prefix . 'wpot_strings';
        $transl_table = $wpdb->prefix . 'wpot_translations';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
        $deleted_ids = $wpdb->get_col(
            "SELECT id FROM {$strings_table} WHERE source_type = 'content' AND context NOT LIKE 'term:%'"
        );

        if (!empty($deleted_ids)) {
            $placeholders = implode(',', array_fill(0, count($deleted_ids), '%d'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$transl_table} WHERE string_id IN ({$placeholders})",
                    $deleted_ids
                )
            );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$strings_table} WHERE id IN ({$placeholders})",
                    $deleted_ids
                )
            );
        }
    }

    /**
     * Drop all custom tables on uninstall.
     */
    public static function drop_tables()
    {
        global $wpdb;
        $tables = array(
            'wpot_languages',
            'wpot_strings',
            'wpot_translations',
            'wpot_slugs',
            'wpot_media',
            'wpot_content',
        );
        foreach ($tables as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$table}");
        }
        delete_option('wpot_db_version');
        delete_option('wpot_default_language');
        delete_option('wpot_active_languages');
    }
}
