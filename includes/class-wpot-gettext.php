<?php
/**
 * Gettext integration — hooks WordPress translation functions for discovery and injection.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Gettext class.
 */
class Gettext
{

    /**
     * String store instance.
     *
     * @var String_Store
     */
    private $store;

    /**
     * Languages instance.
     *
     * @var Languages
     */
    private $languages;

    /**
     * Collector mode — when true, translations are recorded but not returned.
     *
     * @var bool
     */
    private $collector_mode = false;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->store = Core::instance()->get_module('string_store');
        $this->languages = Core::instance()->get_module('languages');

        // Preload all existing gettext strings into memory.  Without this,
        // every __() / translate() call during WordPress bootstrap fires
        // maybe_record_string() → find_or_create_string(), each doing a
        // SELECT against wp_wpot_strings.  A typical WordPress install
        // calls __() 1300+ times during setup_theme alone.  Loading them
        // all in one query eliminates that entire class of DB hits.
        if ($this->store) {
            $this->store->preload_for_source_type('gettext');
        }

        // Hook into gettext for translation injection (lower priority so other plugins run first).
        add_filter('gettext', array($this, 'filter_gettext'), 20, 3);
        add_filter('gettext_with_context', array($this, 'filter_gettext_with_context'), 20, 4);
        add_filter('ngettext', array($this, 'filter_ngettext'), 20, 5);
        add_filter('ngettext_with_context', array($this, 'filter_ngettext_with_context'), 20, 6);

        // Collector mode: record strings without translating (useful for initial scan).
        if (defined('WPOT_COLLECT_STRINGS') && WPOT_COLLECT_STRINGS) {
            $this->collector_mode = true;
        }
    }

    /**
     * Filter gettext translations.
     *
     * @param string $translation Translated text.
     * @param string $text Original text.
     * @param string $domain Text domain.
     * @return string
     */
    public function filter_gettext($translation, $text, $domain)
    {
        // Skip WordPress core and our own domain in normal mode.
        if ('wp-opentranslate' === $domain) {
            return $translation;
        }

        // Skip empty strings.
        if (empty($text)) {
            return $translation;
        }

        // Always record the string for discovery.
        $this->maybe_record_string($text, $domain, 'gettext');

        // If in collector mode, return the original (don't translate).
        if ($this->collector_mode) {
            return $translation;
        }

        // Try to provide our own translation.
        $our_translation = $this->get_gettext_translation($text, $domain);
        if (null !== $our_translation) {
            return $our_translation;
        }

        return $translation;
    }

    /**
     * Filter gettext_with_context translations.
     *
     * @param string $translation Translated text.
     * @param string $text Original text.
     * @param string $context Context.
     * @param string $domain Text domain.
     * @return string
     */
    public function filter_gettext_with_context($translation, $text, $context, $domain)
    {
        if ('wp-opentranslate' === $domain || empty($text)) {
            return $translation;
        }

        $this->maybe_record_string($text, $domain, 'gettext', $context);

        if ($this->collector_mode) {
            return $translation;
        }

        $our_translation = $this->get_gettext_translation($text, $domain, $context);
        if (null !== $our_translation) {
            return $our_translation;
        }

        return $translation;
    }

    /**
     * Filter ngettext translations (plural forms).
     *
     * @param string $translation Translated text.
     * @param string $single Singular form.
     * @param string $plural Plural form.
     * @param int $count Number of items.
     * @param string $domain Text domain.
     * @return string
     */
    public function filter_ngettext($translation, $single, $plural, $count, $domain)
    {
        if ('wp-opentranslate' === $domain || empty($single)) {
            return $translation;
        }

        // Record both forms.
        $this->maybe_record_string($single, $domain, 'gettext', 'singular');
        $this->maybe_record_string($plural, $domain, 'gettext', 'plural');

        if ($this->collector_mode) {
            return $translation;
        }

        // For now, only translate singular form via exact match.
        $our_translation = $this->get_gettext_translation($single, $domain);
        if (null !== $our_translation && 1 === (int)$count) {
            return $our_translation;
        }

        return $translation;
    }

    /**
     * Filter ngettext_with_context translations.
     *
     * @param string $translation Translated text.
     * @param string $single Singular form.
     * @param string $plural Plural form.
     * @param int $count Number.
     * @param string $context Context.
     * @param string $domain Text domain.
     * @return string
     */
    public function filter_ngettext_with_context($translation, $single, $plural, $count, $context, $domain)
    {
        if ('wp-opentranslate' === $domain || empty($single)) {
            return $translation;
        }

        $this->maybe_record_string($single, $domain, 'gettext', $context . ':singular');
        $this->maybe_record_string($plural, $domain, 'gettext', $context . ':plural');

        if ($this->collector_mode) {
            return $translation;
        }

        $our_translation = $this->get_gettext_translation($single, $domain, $context);
        if (null !== $our_translation && 1 === (int)$count) {
            return $our_translation;
        }

        return $translation;
    }

    /**
     * Record a gettext string for discovery (throttled — once per request).
     *
     * @param string $text Original text.
     * @param string $domain Text domain.
     * @param string $type Source type.
     * @param string $context Optional context.
     */
    private function maybe_record_string($text, $domain, $type = 'gettext', $context = '')
    {
        // Throttle: only record if the string hasn't been seen this request.
        static $seen = array();
        $key = md5($text . $domain . $context);
        if (isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;

        $this->store->find_or_create_string(
            $text,
            $type . ':' . $domain . ($context ? ':' . $context : ''),
            $type,
            null,
            $domain
        );
    }

    /**
     * Get our translation for a gettext string.
     *
     * @param string $text Original text.
     * @param string $domain Text domain.
     * @param string $context Optional context.
     * @return string|null Translated text or null.
     */
    private function get_gettext_translation($text, $domain, $context = '')
    {
        $store_context = 'gettext:' . $domain . ($context ? ':' . $context : '');
        return $this->store->get_translation($text, $store_context);
    }
}
