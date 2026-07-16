<?php
/**
 * Auto-translation provider implementations.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Provider;

/**
 * LibreTranslate provider (self-hosted or community instance).
 */
class LibreTranslate extends Provider_Base
{

    public function get_name()
    {
        return 'LibreTranslate';
    }

    public function get_description()
    {
        return __('Free, open source machine translation. Use a self-hosted instance or a community server.', 'wp-opentranslate');
    }

    public function get_default_api_url()
    {
        return 'https://libretranslate.com/translate';
    }

    public function get_api_key_label()
    {
        return __('API Key (optional — leave empty for community instances):', 'wp-opentranslate');
    }

    public function get_help_text()
    {
        return sprintf(
        /* translators: %s: URL to LibreTranslate website */
                __('Enter the URL of your LibreTranslate instance, or use a public one like %s.', 'wp-opentranslate'),
                '<code>https://libretranslate.com/translate</code>'
        );
    }

    public function is_configured()
    {
        return !empty($this->get_api_url());
    }

    public function translate($text, $target_lang, $source_lang = 'en')
    {
        $api_url = $this->get_api_url();
        $api_key = $this->get_api_key();

        $args = array(
                'timeout' => 30,
                'body' => array(
                        'q' => $text,
                        'source' => $source_lang,
                        'target' => $target_lang,
                        'format' => 'text',
                ),
        );

        if ($api_key) {
            $args['body']['api_key'] = $api_key;
            $args['headers'] = array('Content-Type' => 'application/json');
            $args['body'] = wp_json_encode($args['body']);
        }

        $response = wp_remote_post($api_url, $args);

        if (is_wp_error($response)) {
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        return $data['translatedText'] ?? null;
    }
}

// ----------------------------------------------------------------

/**
 * Google Cloud Translation provider.
 */
class Google_Translate extends Provider_Base
{

    public function get_name()
    {
        return 'Google Cloud Translation';
    }

    public function get_description()
    {
        return __('Google Cloud Translation API. Requires a Google Cloud account and API key.', 'wp-opentranslate');
    }

    public function get_default_api_url()
    {
        return 'https://translation.googleapis.com/language/translate/v2';
    }

    public function get_api_key_label()
    {
        return __('API Key (required):', 'wp-opentranslate');
    }

    public function get_help_text()
    {
        return sprintf(
        /* translators: %s: URL to Google Cloud console */
                __('Get your API key from the %s.', 'wp-opentranslate'),
                '<a href="https://console.cloud.google.com/apis/credentials" target="_blank">Google Cloud Console</a>'
        );
    }

    public function is_configured()
    {
        return !empty($this->get_api_key());
    }

    public function translate($text, $target_lang, $source_lang = 'en')
    {
        $api_key = $this->get_api_key();
        if (!$api_key) {
            return null;
        }

        $api_url = add_query_arg(
                array('key' => $api_key),
                $this->get_api_url()
        );

        $response = wp_remote_post(
                $api_url,
                array(
                        'timeout' => 30,
                        'headers' => array('Content-Type' => 'application/json'),
                        'body' => wp_json_encode(
                                array(
                                        'q' => array($text),
                                        'source' => $source_lang,
                                        'target' => $target_lang,
                                        'format' => 'text',
                                )
                        ),
                )
        );

        if (is_wp_error($response)) {
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        return $data['data']['translations'][0]['translatedText'] ?? null;
    }
}

// ----------------------------------------------------------------

/**
 * DeepL provider.
 */
class DeepL extends Provider_Base
{

    public function get_name()
    {
        return 'DeepL';
    }

    public function get_description()
    {
        return __('DeepL API. Requires an API key (free or Pro plan).', 'wp-opentranslate');
    }

    public function get_default_api_url()
    {
        return 'https://api-free.deepl.com/v2/translate';
    }

    public function get_api_key_label()
    {
        return __('API Key (required):', 'wp-opentranslate');
    }

    public function get_help_text()
    {
        return sprintf(
        /* translators: %s: URL to DeepL website */
                __('Get your API key from %s. Use the Free API endpoint or Pro endpoint URL.', 'wp-opentranslate'),
                '<a href="https://www.deepl.com/pro-api" target="_blank">DeepL</a>'
        );
    }

    public function is_configured()
    {
        return !empty($this->get_api_key());
    }

    public function translate($text, $target_lang, $source_lang = 'en')
    {
        $api_key = $this->get_api_key();
        $api_url = $this->get_api_url();

        if (!$api_key) {
            return null;
        }

        // DeepL uses uppercase language codes.
        $target_lang = strtoupper($target_lang);
        if ('EN' === $target_lang) {
            $target_lang = 'EN-US';
        }
        if ('PT' === $target_lang) {
            $target_lang = 'PT-PT';
        }

        $response = wp_remote_post(
                $api_url,
                array(
                        'timeout' => 30,
                        'headers' => array(
                                'Authorization' => 'DeepL-Auth-Key ' . $api_key,
                                'Content-Type' => 'application/x-www-form-urlencoded',
                        ),
                        'body' => http_build_query(
                                array(
                                        'text' => $text,
                                        'target_lang' => $target_lang,
                                        'source_lang' => strtoupper($source_lang),
                                )
                        ),
                )
        );

        if (is_wp_error($response)) {
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        return $data['translations'][0]['text'] ?? null;
    }
}

// ----------------------------------------------------------------

/**
 * Base class with shared settings logic.
 */
abstract class Provider_Base
{

    /**
     * Get provider name.
     *
     * @return string
     */
    abstract public function get_name();

    /**
     * Get provider description.
     *
     * @return string
     */
    abstract public function get_description();

    /**
     * Get default API URL.
     *
     * @return string
     */
    abstract public function get_default_api_url();

    /**
     * Get the API key label.
     *
     * @return string
     */
    abstract public function get_api_key_label();

    /**
     * Get help text for the settings page.
     *
     * @return string
     */
    abstract public function get_help_text();

    /**
     * Whether this provider is configured.
     *
     * @return bool
     */
    abstract public function is_configured();

    /**
     * Translate text.
     *
     * @param string $text Original text.
     * @param string $target_lang Target language code.
     * @param string $source_lang Source language code.
     * @return string|null
     */
    abstract public function translate($text, $target_lang, $source_lang = 'en');

    /**
     * Get the settings option key prefix.
     *
     * @return string
     */
    protected function get_option_prefix()
    {
        return 'wpot_provider_' . sanitize_key(str_replace('\\', '_', static::class)) . '_';
    }

    /**
     * Get API URL from settings.
     *
     * @return string
     */
    protected function get_api_url()
    {
        return get_option($this->get_option_prefix() . 'api_url', $this->get_default_api_url());
    }

    /**
     * Get API key from settings.
     *
     * @return string
     */
    protected function get_api_key()
    {
        return get_option($this->get_option_prefix() . 'api_key', '');
    }

    /**
     * Render settings fields.
     *
     * @return string
     */
    public function render_settings_fields()
    {
        $prefix = $this->get_option_prefix();
        $api_url = $this->get_api_url();
        $api_key = $this->get_api_key();

        ob_start();
        ?>
        <p class="description"><?php echo esc_html($this->get_description()); ?></p>
        <p>
            <label for="<?php echo esc_attr($prefix . 'api_url'); ?>">
                <?php esc_html_e('API URL:', 'wp-opentranslate'); ?>
            </label><br>
            <input type="url" name="<?php echo esc_attr($prefix . 'api_url'); ?>"
                   id="<?php echo esc_attr($prefix . 'api_url'); ?>"
                   value="<?php echo esc_attr($api_url); ?>" class="regular-text">
        </p>
        <p>
            <label for="<?php echo esc_attr($prefix . 'api_key'); ?>">
                <?php echo esc_html($this->get_api_key_label()); ?>
            </label><br>
            <input type="password" name="<?php echo esc_attr($prefix . 'api_key'); ?>"
                   id="<?php echo esc_attr($prefix . 'api_key'); ?>"
                   value="<?php echo esc_attr($api_key); ?>" class="regular-text"
                   placeholder="<?php esc_attr_e('Enter API key...', 'wp-opentranslate'); ?>">
        </p>
        <p class="description"><?php echo wp_kses_post($this->get_help_text()); ?></p>
        <?php
        return ob_get_clean();
    }

    /**
     * Save settings from POST data.
     *
     * @param array $data POST data.
     */
    public function save_settings($data)
    {
        $prefix = $this->get_option_prefix();
        $api_url = $prefix . 'api_url';
        $api_key = $prefix . 'api_key';

        if (isset($data[$api_url])) {
            update_option($api_url, esc_url_raw(wp_unslash($data[$api_url])));
        }
        if (isset($data[$api_key])) {
            update_option($api_key, sanitize_text_field(wp_unslash($data[$api_key])));
        }
    }
}
