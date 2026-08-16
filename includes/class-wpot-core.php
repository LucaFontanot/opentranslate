<?php
/**
 * Core singleton — boots all modules.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Core class.
 */
class Core
{

    /**
     * Singleton instance.
     *
     * @var Core|null
     */
    private static $instance = null;

    /**
     * Registered module instances.
     *
     * @var array<string, object>
     */
    private $modules = array();

    /**
     * Get singleton instance.
     *
     * @return Core
     */
    public static function instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Boot the plugin — load all modules.
     */
    public function boot()
    {
        // Check DB schema version on admin requests.
        if (is_admin()) {
            DB::maybe_upgrade();
        }

        // Load core modules.
        $this->load_module('languages', Languages::class);
        $this->load_module('rewrite', Rewrite::class);
        $this->load_module('cache', Cache::class);
        $this->load_module('string_store', String_Store::class);
        $this->load_module('string_extractor', String_Extractor::class);
        $this->load_module('content_store', Content_Store::class);
        $this->load_module('gettext', Gettext::class);
        $this->load_module('seo', SEO::class);

        // Admin-only modules.
        if (is_admin()) {
            $this->load_module('admin_menu', Admin_Menu::class);
            $this->load_module('metabox', Metabox::class);
            $this->load_module('auto_translate', Auto_Translate::class);
            $this->load_module('admin_bar', Admin_Bar::class);
        }

        // Editor — loaded unconditionally. is_admin() returns false during
        // /wp-json/ REST requests, but the editor's rest_api_init hooks must
        // fire regardless so that /wpot/v1/post-content/ routes are registered.
        $this->load_module('editor', Editor::class);

        // REST API (both admin and frontend).
        $this->load_module('rest_api', REST_API::class);

        // WP-CLI commands.
        if (defined('WP_CLI') && WP_CLI) {
            $this->load_module('cli', CLI::class);
        }

        // Frontend modules — loaded via includes for classes, public/ for hybrid files.
        require_once WPOT_PATH . 'public/class-wpot-switcher.php';

        // Menu-per-language module.
        $this->load_module('menus', Menus::class);

        // Compat modules for third-party plugins.
        $this->load_compat();

        // Load text domain for plugin i18n.
        add_action('init', array($this, 'load_textdomain'));
    }

    /**
     * Load a module by class name.
     *
     * @param string $key Module identifier.
     * @param string $class Fully qualified class name.
     */
    private function load_module($key, $class)
    {
        if (class_exists($class)) {
            $this->modules[$key] = new $class();
        }
    }

    /**
     * Get a loaded module instance.
     *
     * @param string $key Module identifier.
     * @return object|null
     */
    public function get_module($key)
    {
        return $this->modules[$key] ?? null;
    }

    /**
     * Load compat modules for third-party plugins.
     */
    private function load_compat()
    {
        $compat_dir = WPOT_PATH . 'includes/compat/';
        $files = glob($compat_dir . 'class-wpot-compat-*.php');
        if ($files) {
            foreach ($files as $file) {
                require_once $file;
            }
        }

        // Instantiate compat classes if they exist.
        $compat_classes = array(
            'Yoast',
            'RankMath',
            'WooCommerce',
            'Elementor',
        );
        foreach ($compat_classes as $name) {
            $class = 'WPOpenTranslate\\Compat\\' . $name;
            if (class_exists($class)) {
                new $class();
            }
        }
    }

    /**
     * Load plugin text domain.
     */
    public function load_textdomain()
    {
        load_plugin_textdomain(
            'wp-opentranslate',
            false,
            dirname(WPOT_BASENAME) . '/languages'
        );
    }
}
