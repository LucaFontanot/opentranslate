<?php
/**
 * WP-CLI commands for WP OpenTranslate.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * CLI class.
 */
class CLI
{

    /**
     * Constructor — registers all commands.
     */
    public function __construct()
    {
        \WP_CLI::add_command('wpot language', array($this, 'language'));
        \WP_CLI::add_command('wpot string', array($this, 'string_cmd'));
        \WP_CLI::add_command('wpot translate', array($this, 'translate'));
        \WP_CLI::add_command('wpot slug', array($this, 'slug'));
        \WP_CLI::add_command('wpot cache', array($this, 'cache'));
        \WP_CLI::add_command('wpot migration', array($this, 'migration'));
        \WP_CLI::add_command('wpot stats', array($this, 'stats'));
    }

    // ========== Language Commands ==========

    /**
     * Manage languages.
     *
     * ## OPTIONS
     * <command>
     * : list|add|remove|set-default
     *
     * [--code=<code>]
     * : Language code (e.g. 'it')
     *
     * [--locale=<locale>]
     * : WordPress locale (e.g. 'it_IT')
     *
     * [--name=<name>]
     * : Display name
     *
     * [--rtl]
     * : Set as RTL language
     *
     * ## EXAMPLES
     *     wp wpot language list
     *     wp wpot language add --code=it --locale=it_IT --name=Italiano
     *     wp wpot language set-default --code=it
     *     wp wpot language remove --code=fr
     *
     * @param array $args Command args.
     * @param array $assoc_args Assoc args.
     */
    public function language($args, $assoc_args)
    {
        $command = $args[0] ?? 'list';
        $languages = Core::instance()->get_module('languages');

        if (!$languages) {
            \WP_CLI::error('Languages module unavailable.');
        }

        switch ($command) {
            case 'list':
                $rows = array();
                $all = $languages->get_all('any');
                foreach ($all as $lang) {
                    $rows[] = array(
                        'ID' => $lang->id,
                        'Code' => $lang->code,
                        'Locale' => $lang->locale,
                        'Name' => $lang->name,
                        'Default' => $lang->is_default ? '✓' : '',
                        'Status' => $lang->status,
                    );
                }
                \WP_CLI\Utils\format_items('table', $rows, array('ID', 'Code', 'Locale', 'Name', 'Default', 'Status'));
                break;

            case 'add':
                $code = $assoc_args['code'] ?? '';
                $locale = $assoc_args['locale'] ?? '';
                $name = $assoc_args['name'] ?? '';
                if (!$code || !$locale || !$name) {
                    \WP_CLI::error('--code, --locale, and --name are required.');
                }
                $result = $languages->insert(
                    array(
                        'code' => $code,
                        'locale' => $locale,
                        'name' => $name,
                        'is_rtl' => !empty($assoc_args['rtl']),
                        'sort_order' => (int)($assoc_args['order'] ?? 0),
                        'status' => 'active',
                    )
                );
                if (!$result) {
                    \WP_CLI::error('Failed to add language (duplicate code/locale?).');
                }
                \WP_CLI::success("Language '$code' added (ID: $result).");
                flush_rewrite_rules();
                break;

            case 'remove':
                $code = $assoc_args['code'] ?? '';
                if (!$code) {
                    \WP_CLI::error('--code is required.');
                }
                $lang = $languages->get_by_code($code);
                if (!$lang) {
                    \WP_CLI::error("Language '$code' not found.");
                }
                if ($lang->is_default) {
                    \WP_CLI::error('Cannot delete the default language.');
                }
                $languages->delete($lang->id);
                \WP_CLI::success("Language '$code' deleted.");
                flush_rewrite_rules();
                break;

            case 'set-default':
                $code = $assoc_args['code'] ?? '';
                if (!$code) {
                    \WP_CLI::error('--code is required.');
                }
                $lang = $languages->get_by_code($code);
                if (!$lang) {
                    \WP_CLI::error("Language '$code' not found.");
                }
                $languages->set_default($lang->id);
                \WP_CLI::success("Language '$code' set as default.");
                break;

            default:
                \WP_CLI::error("Unknown command: $command. Use list|add|remove|set-default.");
        }
    }

    // ========== String Commands ==========

    /**
     * Manage translatable strings.
     *
     * ## OPTIONS
     * <command>
     * : list|export|import|stats
     *
     * [--type=<type>]
     * : Filter by source_type
     *
     * [--search=<search>]
     * : Search in original text
     *
     * [--per-page=<n>]
     * : Items per page
     *
     * [--page=<n>]
     * : Page number
     *
     * ## EXAMPLES
     *     wp wpot string list --type=gettext --per-page=20
     *     wp wpot string stats
     *
     * @param array $args Command args.
     * @param array $assoc_args Assoc args.
     */
    public function string_cmd($args, $assoc_args)
    {
        $command = $args[0] ?? 'list';
        $store = Core::instance()->get_module('string_store');

        if (!$store) {
            \WP_CLI::error('String store module unavailable.');
        }

        switch ($command) {
            case 'list':
                $query_args = array();
                if (!empty($assoc_args['type'])) {
                    $query_args['source_type'] = $assoc_args['type'];
                }
                if (!empty($assoc_args['search'])) {
                    $query_args['search'] = $assoc_args['search'];
                }
                $per_page = (int)($assoc_args['per-page'] ?? 50);
                $page = (int)($assoc_args['page'] ?? 1);
                $query_args['limit'] = $per_page;
                $query_args['offset'] = ($page - 1) * $per_page;

                $strings = $store->get_strings($query_args);
                $total = $store->count_strings($query_args);

                $rows = array();
                foreach ($strings as $s) {
                    $rows[] = array(
                        'ID' => $s->id,
                        'Type' => $s->source_type,
                        'Text' => mb_substr($s->original_text, 0, 80),
                        'Domain' => $s->domain ?? '',
                    );
                }
                \WP_CLI\Utils\format_items('table', $rows, array('ID', 'Type', 'Text', 'Domain'));
                \WP_CLI::line("Page $page of " . ceil($total / $per_page) . " (total: $total strings)");
                break;

            case 'stats':
                global $wpdb;
                $table = $wpdb->prefix . 'wpot_strings';
                $total = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$table}");
                \WP_CLI::line("Total strings: $total");

                // Per-type breakdown.
                $types = $wpdb->get_results("SELECT source_type, COUNT(*) as cnt FROM {$table} GROUP BY source_type ORDER BY cnt DESC");
                foreach ($types as $t) {
                    \WP_CLI::line("  {$t->source_type}: {$t->cnt}");
                }
                break;

            default:
                \WP_CLI::error("Unknown command: $command.");
        }
    }

    // ========== Translation Commands ==========

    /**
     * Manage translations.
     *
     * ## OPTIONS
     * <command>
     * : get|set|auto
     *
     * [--string-id=<id>]
     * : String ID
     *
     * [--language=<code>]
     * : Language code for auto-translate
     *
     * ## EXAMPLES
     *     wp wpot translate set --string-id=42 --text="Ciao mondo"
     *     wp wpot translate auto --language=it
     *
     * @param array $args Command args.
     * @param array $assoc_args Assoc args.
     */
    public function translate($args, $assoc_args)
    {
        $command = $args[0] ?? 'get';
        $store = Core::instance()->get_module('string_store');
        $languages = Core::instance()->get_module('languages');

        if (!$store || !$languages) {
            \WP_CLI::error('Core modules unavailable.');
        }

        switch ($command) {
            case 'set':
                $string_id = (int)($assoc_args['string-id'] ?? 0);
                $text = $assoc_args['text'] ?? '';
                if (!$string_id || !$text) {
                    \WP_CLI::error('--string-id and --text are required.');
                }
                $lang = $languages->get_current();
                if (!$lang) {
                    \WP_CLI::error('No current language.');
                }
                $store->translate($string_id, $lang->id, $text, 'translated');
                \WP_CLI::success('Translation saved.');
                break;

            case 'auto':
                $auto = Core::instance()->get_module('auto_translate');
                if (!$auto) {
                    \WP_CLI::error('Auto-translate module not loaded.');
                }

                $lang_code = $assoc_args['language'] ?? '';
                $lang = $lang_code ? $languages->get_by_code($lang_code) : $languages->get_current();
                if (!$lang) {
                    \WP_CLI::error('Language not found. Use --language=<code>.');
                }

                \WP_CLI::line("Auto-translating to {$lang->name} ({$lang->code})...");
                $result = $auto->bulk_translate($lang->id);
                \WP_CLI::success($result['message']);
                if ($result['errors'] > 0) {
                    \WP_CLI::warning($result['errors'] . ' translations failed.');
                }
                break;

            default:
                \WP_CLI::error("Unknown command: $command.");
        }
    }

    // ========== Slug Commands ==========

    /**
     * Manage translated slugs.
     *
     * ## OPTIONS
     * <command>
     * : set|get|list
     *
     * [--post-id=<id>]
     * : Post ID
     *
     * [--language=<code>]
     * : Language code
     *
     * [--slug=<slug>]
     * : Translated slug value
     *
     * @param array $args Command args.
     * @param array $assoc_args Assoc args.
     */
    public function slug($args, $assoc_args)
    {
        $command = $args[0] ?? 'list';
        $rewrite = Core::instance()->get_module('rewrite');
        $languages = Core::instance()->get_module('languages');

        if (!$rewrite || !$languages) {
            \WP_CLI::error('Core modules unavailable.');
        }

        switch ($command) {
            case 'set':
                $post_id = (int)($assoc_args['post-id'] ?? 0);
                $lang_code = $assoc_args['language'] ?? '';
                $slug_val = $assoc_args['slug'] ?? '';
                if (!$post_id || !$lang_code || !$slug_val) {
                    \WP_CLI::error('--post-id, --language, and --slug are required.');
                }
                $lang = $languages->get_by_code($lang_code);
                if (!$lang) {
                    \WP_CLI::error("Language '$lang_code' not found.");
                }
                $rewrite->set_translated_slug($post_id, get_post_type($post_id), $lang->id, $slug_val);
                \WP_CLI::success('Slug saved.');
                break;

            case 'get':
                $post_id = (int)($assoc_args['post-id'] ?? 0);
                $lang_code = $assoc_args['language'] ?? '';
                if (!$post_id || !$lang_code) {
                    \WP_CLI::error('--post-id and --language are required.');
                }
                $lang = $languages->get_by_code($lang_code);
                if (!$lang) {
                    \WP_CLI::error("Language '$lang_code' not found.");
                }
                $slug = $rewrite->get_translated_slug($post_id, get_post_type($post_id), $lang->id);
                \WP_CLI::line($slug ?: '(no translation)');
                break;

            case 'list':
                global $wpdb;
                $table = $wpdb->prefix . 'wpot_slugs';
                $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY id DESC LIMIT 100");
                $data = array();
                foreach ($rows as $r) {
                    $lang = $languages->get_by_id($r->language_id);
                    $data[] = array(
                        'ID' => $r->id,
                        'Object' => "{$r->object_type}:{$r->object_id}",
                        'Language' => $lang ? $lang->code : $r->language_id,
                        'Slug' => $r->translated_slug,
                    );
                }
                \WP_CLI\Utils\format_items('table', $data, array('ID', 'Object', 'Language', 'Slug'));
                break;

            default:
                \WP_CLI::error("Unknown command: $command.");
        }
    }

    // ========== Cache Commands ==========

    /**
     * Manage translation cache.
     *
     * ## OPTIONS
     * <command>
     * : flush|status
     *
     * ## EXAMPLES
     *     wp wpot cache flush
     *
     * @param array $args Command args.
     */
    public function cache($args)
    {
        $command = $args[0] ?? 'status';
        $cache = Core::instance()->get_module('cache');

        if (!$cache) {
            \WP_CLI::error('Cache module unavailable.');
        }

        switch ($command) {
            case 'flush':
                $cache->flush();
                \WP_CLI::success('Translation cache flushed.');
                break;

            case 'status':
                \WP_CLI::line('Cache module: active');
                \WP_CLI::line('Backend: ' . (wp_using_ext_object_cache() ? 'Object cache (Redis/Memcached)' : 'Transients (database)'));
                // Count our transients.
                global $wpdb;
                $count = (int)$wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
                        $wpdb->esc_like('_transient_wpot_') . '%'
                    )
                );
                \WP_CLI::line("Cached entries: $count");
                break;

            default:
                \WP_CLI::error("Unknown command: $command.");
        }
    }

    // ========== Migration Commands ==========

    /**
     * Migration tools.
     *
     * ## OPTIONS
     * <command>
     * : status|run
     *
     * [--from=<plugin>]
     * : Source plugin: polylang|translatepress
     *
     * [--dry-run]
     * : Preview changes without saving
     *
     * ## EXAMPLES
     *     wp wpot migration run --from=polylang
     *     wp wpot migration run --from=translatepress --dry-run
     *
     * @param array $args Command args.
     * @param array $assoc_args Assoc args.
     */
    public function migration($args, $assoc_args)
    {
        $command = $args[0] ?? 'status';
        $from = $assoc_args['from'] ?? '';
        $dry_run = !empty($assoc_args['dry-run']);

        switch ($command) {
            case 'status':
                \WP_CLI::line('Checking for migratable data...');
                $this->check_migration_status();
                break;

            case 'run':
                if (!$from) {
                    \WP_CLI::error('--from=<plugin> is required (polylang or translatepress).');
                }
                if ($dry_run) {
                    \WP_CLI::line('DRY RUN — no changes will be saved.');
                }
                $this->run_migration($from, $dry_run);
                break;

            default:
                \WP_CLI::error("Unknown command: $command.");
        }
    }

    /**
     * Check what data is available for migration.
     */
    private function check_migration_status()
    {
        global $wpdb;

        // Check Polylang.
        $pll_table = $wpdb->prefix . 'term_taxonomy';
        $pll_count = (int)$wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$pll_table} WHERE taxonomy = %s",
                'language'
            )
        );
        \WP_CLI::line("Polylang languages found: $pll_count" . ($pll_count > 0 ? ' (migratable)' : ''));

        // Check TranslatePress.
        $trp_table = $wpdb->prefix . 'trp_dictionary_en_us_it_it';
        $trp_exists = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name LIKE %s",
                DB_NAME,
                $wpdb->prefix . 'trp_%'
            )
        );
        \WP_CLI::line('TranslatePress tables found: ' . ($trp_exists > 0 ? "$trp_exists (migratable)" : '0'));
    }

    /**
     * Run migration from a specific plugin.
     *
     * @param string $plugin Source plugin.
     * @param bool $dry_run Dry run mode.
     */
    private function run_migration($plugin, $dry_run)
    {
        $migration_file = WPOT_PATH . 'includes/migration/class-wpot-migration-' . sanitize_file_name($plugin) . '.php';

        if (!file_exists($migration_file)) {
            \WP_CLI::error("Migration script not found for '$plugin'.");
        }

        require_once $migration_file;

        $class = 'WPOpenTranslate\\Migration\\' . str_replace(' ', '_', ucwords(str_replace('-', ' ', $plugin)));

        if (!class_exists($class)) {
            \WP_CLI::error("Migration class $class not found.");
        }

        $migrator = new $class($dry_run);
        $result = $migrator->run();

        \WP_CLI::success("Migration from $plugin: " . $result['message']);
        \WP_CLI::line("Languages: {$result['languages']}");
        \WP_CLI::line("Strings: {$result['strings']}");
        \WP_CLI::line("Translations: {$result['translations']}");
        if (!empty($result['errors'])) {
            \WP_CLI::warning("Errors: {$result['errors']}");
        }
    }

    // ========== Stats Command ==========

    /**
     * Show translation statistics.
     *
     * ## EXAMPLES
     *     wp wpot stats
     */
    public function stats()
    {
        $store = Core::instance()->get_module('string_store');
        $languages = Core::instance()->get_module('languages');

        if (!$store || !$languages) {
            \WP_CLI::error('Core modules unavailable.');
        }

        $active = $languages->get_active();
        \WP_CLI::line('Translation statistics:');
        \WP_CLI::line(str_repeat('-', 50));

        $rows = array();
        foreach ($active as $lang) {
            $stats = $store->get_stats($lang->id);
            $pct = $stats['total'] > 0 ? round(($stats['translated'] / $stats['total']) * 100) : 0;
            $rows[] = array(
                'Language' => $lang->name . ' (' . $lang->code . ')',
                'Total' => $stats['total'],
                'Translated' => $stats['translated'],
                'Draft' => $stats['draft'],
                'Untranslated' => $stats['untranslated'],
                'Progress' => $pct . '%',
            );
        }

        \WP_CLI\Utils\format_items('table', $rows, array('Language', 'Total', 'Translated', 'Draft', 'Untranslated', 'Progress'));
    }
}
