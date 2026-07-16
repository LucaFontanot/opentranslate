<?php
/**
 * Auto-translation engine — LibreTranslate, Google Translate, DeepL providers.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Auto_Translate class.
 */
class Auto_Translate
{

    /**
     * Available providers.
     *
     * @var array
     */
    private $providers = array();

    /**
     * Constructor.
     */
    public function __construct()
    {
        // Load provider implementations.
        require_once WPOT_PATH . 'includes/class-wpot-providers.php';

        // Register providers on init so third parties can add their own.
        add_action('init', array($this, 'register_providers'), 5);
    }

    /**
     * Register built-in providers.
     */
    public function register_providers()
    {
        $this->providers['libretranslate'] = new Provider\LibreTranslate();
        $this->providers['google'] = new Provider\Google_Translate();
        $this->providers['deepl'] = new Provider\DeepL();

        $this->providers = apply_filters('wpot_auto_translate_providers', $this->providers);
    }

    /**
     * Get all available providers.
     *
     * @return array
     */
    public function get_providers()
    {
        return $this->providers;
    }

    /**
     * Get a specific provider.
     *
     * @param string $key Provider key.
     * @return Provider\Provider|null
     */
    public function get_provider($key)
    {
        return $this->providers[$key] ?? null;
    }

    /**
     * Get the configured provider instance.
     *
     * @return Provider\Provider|null
     */
    public function get_active_provider()
    {
        $active = get_option('wpot_auto_translate_provider', '');
        if (!$active || !isset($this->providers[$active])) {
            return null;
        }
        $provider = $this->providers[$active];
        if (!$provider->is_configured()) {
            return null;
        }
        return $provider;
    }

    /**
     * Translate a single string.
     *
     * @param string $text Original text.
     * @param string $target_lang Target language code (e.g. 'it').
     * @param string $source_lang Source language code (e.g. 'en').
     * @return string|null Translated text or null on failure.
     */
    public function translate_string($text, $target_lang, $source_lang = 'en')
    {
        $provider = $this->get_active_provider();
        if (!$provider) {
            return null;
        }

        return $provider->translate($text, $target_lang, $source_lang);
    }

    /**
     * Bulk translate all untranslated strings for a language.
     *
     * @param int $language_id Target language ID.
     * @param string $source_lang Source language code.
     * @return array{total: int, translated: int, errors: int}
     */
    public function bulk_translate($language_id, $source_lang = '')
    {
        $provider = $this->get_active_provider();
        if (!$provider) {
            return array('total' => 0, 'translated' => 0, 'errors' => 0, 'message' => 'No active provider configured.');
        }

        $languages = Core::instance()->get_module('languages');
        $store = Core::instance()->get_module('string_store');
        if (!$languages || !$store) {
            return array('total' => 0, 'translated' => 0, 'errors' => 0, 'message' => 'Core modules unavailable.');
        }

        $target_lang = $languages->get_by_id($language_id);
        if (!$target_lang) {
            return array('total' => 0, 'translated' => 0, 'errors' => 0, 'message' => 'Language not found.');
        }

        if (empty($source_lang)) {
            $default = $languages->get_default();
            $source_lang = $default ? $default->code : 'en';
        }

        // Get untranslated strings for this language.
        global $wpdb;
        $strings_table = $wpdb->prefix . 'wpot_strings';
        $transl_table = $wpdb->prefix . 'wpot_translations';

        // phpcs:disable WordPress.DB.PreparedSQL
        $untranslated = $wpdb->get_results(
                $wpdb->prepare(
                        "SELECT s.id, s.original_text, s.context, s.source_type
				FROM {$strings_table} s
				LEFT JOIN {$transl_table} t ON s.id = t.string_id AND t.language_id = %d
				WHERE (t.id IS NULL OR t.status = 'untranslated')
				AND s.original_text != ''
				ORDER BY s.id ASC
				LIMIT 500",
                        $language_id
                )
        );
        // phpcs:enable

        $total = count($untranslated);
        $translated = 0;
        $errors = 0;

        foreach ($untranslated as $string) {
            // Skip strings that are too short or look like code.
            $text = trim($string->original_text);
            if (strlen($text) < 3 || preg_match('/^[0-9\s\.\,\:\;\!\?\(\)\[\]\{\}]+$/', $text)) {
                continue;
            }

            $result = $provider->translate($text, $target_lang->code, $source_lang);
            if ($result) {
                $store->translate($string->id, $language_id, $result, 'translated');
                $translated++;
            } else {
                $errors++;
            }

            // Rate limiting delay.
            usleep(100000); // 0.1s between API calls.
        }

        return array(
                'total' => $total,
                'translated' => $translated,
                'errors' => $errors,
                'message' => sprintf(
                /* translators: 1: translated count, 2: total count */
                        __('Auto-translated %1$d of %2$d strings.', 'wp-opentranslate'),
                        $translated,
                        $total
                ),
        );
    }

    /**
     * Render the settings section for auto-translation.
     */
    public function render_settings()
    {
        $active_provider = get_option('wpot_auto_translate_provider', 'libretranslate');
        ?>
        <div class="wpot-card">
            <h2><?php esc_html_e('Automatic Translation', 'wp-opentranslate'); ?></h2>
            <p class="description">
                <?php esc_html_e('Configure automatic translation to quickly translate all untranslated strings. All translations can be edited manually afterward.', 'wp-opentranslate'); ?>
            </p>

            <table class="form-table">
                <tr>
                    <th>
                        <label for="wpot_auto_translate_provider"><?php esc_html_e('Provider', 'wp-opentranslate'); ?></label>
                    </th>
                    <td>
                        <select name="wpot_auto_translate_provider" id="wpot_auto_translate_provider">
                            <?php foreach ($this->get_providers() as $key => $provider) : ?>
                                <option value="<?php echo esc_attr($key); ?>" <?php selected($active_provider, $key); ?>>
                                    <?php echo esc_html($provider->get_name()); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>

                <?php foreach ($this->get_providers() as $key => $provider) : ?>
                    <tr class="wpot-provider-settings wpot-provider-<?php echo esc_attr($key); ?>"
                        style="<?php echo $key !== $active_provider ? 'display:none;' : ''; ?>">
                        <th>
                            <label><?php echo esc_html($provider->get_name()); ?><?php esc_html_e('Settings', 'wp-opentranslate'); ?></label>
                        </th>
                        <td>
                            <?php echo $provider->render_settings_fields(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- providers escape their own output ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>

            <script>
                document.getElementById('wpot_auto_translate_provider').addEventListener('change', function () {
                    document.querySelectorAll('.wpot-provider-settings').forEach(function (el) {
                        el.style.display = 'none';
                    });
                    var target = document.querySelector('.wpot-provider-' + this.value);
                    if (target) target.style.display = '';
                });
            </script>
        </div>
        <?php
    }

    /**
     * Save auto-translation settings from POST.
     *
     * @param array $data POST data.
     */
    public function save_settings($data)
    {
        if (isset($data['wpot_auto_translate_provider'])) {
            update_option('wpot_auto_translate_provider', sanitize_text_field(wp_unslash($data['wpot_auto_translate_provider'])));
        }

        // Let each provider save its settings.
        foreach ($this->get_providers() as $provider) {
            $provider->save_settings($data);
        }
    }
}
