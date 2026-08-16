<?php
/**
 * Tests for database schema.
 */

class Test_DB_Schema extends WP_UnitTestCase
{

    public function test_tables_exist()
    {
        \WPOpenTranslate\DB::create_tables();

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
            $full_name = $wpdb->prefix . $table;
            $exists = $wpdb->get_var(
                $wpdb->prepare(
                    'SHOW TABLES LIKE %s',
                    $full_name
                )
            );
            $this->assertNotNull($exists, "Table $full_name should exist");
            $this->assertEquals($full_name, $exists, "Table $full_name name mismatch");
        }
    }

    public function test_db_version_saved()
    {
        \WPOpenTranslate\DB::create_tables();
        $version = get_option('wpot_db_version');
        $this->assertEquals(WPOT_DB_VERSION, $version);
    }

    public function test_languages_table_structure()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_languages';

        $columns = $wpdb->get_results("DESCRIBE {$table}");
        $col_names = wp_list_pluck($columns, 'Field');

        $expected = array('id', 'code', 'locale', 'name', 'flag', 'is_default', 'is_rtl', 'sort_order', 'status');
        foreach ($expected as $col) {
            $this->assertContains($col, $col_names, "Column $col missing from languages table");
        }
    }

    public function test_strings_table_has_unique_index()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_strings';

        $indexes = $wpdb->get_results("SHOW INDEX FROM {$table}");
        $index_names = wp_list_pluck($indexes, 'Key_name');

        $this->assertContains('uniq_hash_context', $index_names);
    }

    public function test_translations_table_has_unique_index()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_translations';

        $indexes = $wpdb->get_results("SHOW INDEX FROM {$table}");
        $index_names = wp_list_pluck($indexes, 'Key_name');

        $this->assertContains('uniq_string_lang', $index_names);
        $this->assertContains('idx_language_status', $index_names);
    }

    public function test_content_table_has_unique_index()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_content';

        $indexes = $wpdb->get_results("SHOW INDEX FROM {$table}");
        $index_names = wp_list_pluck($indexes, 'Key_name');

        $this->assertContains('uniq_object_lang', $index_names);
        $this->assertContains('idx_language', $index_names);
    }
}
