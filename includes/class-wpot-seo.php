<?php
/**
 * SEO — hreflang, canonical, OG tags, sitemap integration.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * SEO class.
 */
class SEO
{

    /**
     * Languages instance.
     *
     * @var Languages
     */
    private $languages;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->languages = Core::instance()->get_module('languages');

        // Head tags.
        add_action('wp_head', array($this, 'output_hreflang'), 1);
        add_action('wp_head', array($this, 'output_canonical'), 2);
        add_action('wp_head', array($this, 'output_og_locale'), 3);

        // Suppress conflicting output from Yoast/RankMath.
        add_filter('wpseo_hreflang', '__return_empty_array', 99);
        add_filter('rank_math/hreflang', '__return_empty_array', 99);

        // Filter document title to show translated title.
        add_filter('document_title_parts', array($this, 'filter_document_title'), 20);
    }

    /**
     * Output hreflang link tags.
     */
    public function output_hreflang()
    {
        if (!is_singular() && !is_front_page() && !is_home()) {
            return;
        }

        $languages = $this->languages->get_active();
        if (count($languages) < 2) {
            return;
        }

        $post_id = get_the_ID();
        $rewrite = Core::instance()->get_module('rewrite');

        foreach ($languages as $lang) {
            // Build the URL for this language.
            $url = get_permalink($post_id);
            if (!$url) {
                continue;
            }

            // Replace slug if translated.
            if ($post_id && $rewrite) {
                $translated_slug = $rewrite->get_translated_slug($post_id, get_post_type($post_id), $lang->id);
                if ($translated_slug) {
                    $post = get_post($post_id);
                    $url = str_replace($post->post_name, $translated_slug, $url);
                }
            }

            // Insert language prefix.
            $default = $this->languages->get_default();
            if (!$default || (int)$lang->id !== (int)$default->id) {
                $site_url = get_site_url();
                $relative = substr($url, strlen($site_url));
                $url = $site_url . '/' . $lang->code . $relative;
            }

            $url = user_trailingslashit($url);

            printf(
                '<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
                esc_attr($lang->code),
                esc_url($url)
            );

            // Add x-default hreflang pointing to the default language.
            if ($default && (int)$lang->id === (int)$default->id) {
                printf(
                    '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
                    esc_url($url)
                );
            }
        }
    }

    /**
     * Output canonical URL tag.
     */
    public function output_canonical()
    {
        if (!is_singular() && !is_front_page() && !is_home()) {
            return;
        }

        // Remove any existing canonical.
        remove_action('wp_head', 'rel_canonical');

        $url = $this->get_current_canonical_url();
        if ($url) {
            printf(
                '<link rel="canonical" href="%s" />' . "\n",
                esc_url($url)
            );
        }
    }

    /**
     * Get the canonical URL for the current page.
     *
     * @return string
     */
    private function get_current_canonical_url()
    {
        global $wp;
        $current_url = home_url(add_query_arg(array(), $wp->request));
        return user_trailingslashit($current_url);
    }

    /**
     * Output Open Graph locale tags.
     */
    public function output_og_locale()
    {
        $current = $this->languages->get_current();
        if (!$current) {
            return;
        }

        printf(
            '<meta property="og:locale" content="%s" />' . "\n",
            esc_attr($current->locale)
        );

        // Output alternate locales.
        $default = $this->languages->get_default();
        $languages = $this->languages->get_active();
        foreach ($languages as $lang) {
            if ($default && (int)$lang->id !== (int)$default->id) {
                printf(
                    '<meta property="og:locale:alternate" content="%s" />' . "\n",
                    esc_attr($lang->locale)
                );
            }
        }
    }

    /**
     * Filter document title parts to show translated title.
     *
     * @param array $title_parts Title parts.
     * @return array
     */
    public function filter_document_title($title_parts)
    {
        if (is_admin()) {
            return $title_parts;
        }

        $store = Core::instance()->get_module('string_store');
        if (!$store) {
            return $title_parts;
        }

        // Translate the site title part if present.
        if (isset($title_parts['title'])) {
            $translated = $store->get_translation($title_parts['title'], 'option:blogname');
            if ($translated) {
                $title_parts['title'] = $translated;
            }
        }

        if (isset($title_parts['tagline'])) {
            $translated = $store->get_translation($title_parts['tagline'], 'option:blogdescription');
            if ($translated) {
                $title_parts['tagline'] = $translated;
            }
        }

        return $title_parts;
    }

    /**
     * Generate hreflang sitemap entries for Yoast/RankMath compatibility.
     *
     * @param int $post_id Post ID.
     * @return array Array of hreflang entries.
     */
    public function get_sitemap_hreflang($post_id)
    {
        $entries = array();
        $languages = $this->languages->get_active();
        $rewrite = Core::instance()->get_module('rewrite');
        $post_type = get_post_type($post_id);

        foreach ($languages as $lang) {
            $url = get_permalink($post_id);
            if (!$url) {
                continue;
            }

            if ($rewrite) {
                $translated_slug = $rewrite->get_translated_slug($post_id, $post_type, $lang->id);
                if ($translated_slug) {
                    $post = get_post($post_id);
                    $url = str_replace($post->post_name, $translated_slug, $url);
                }
            }

            $default = $this->languages->get_default();
            if (!$default || (int)$lang->id !== (int)$default->id) {
                $site_url = get_site_url();
                $relative = substr($url, strlen($site_url));
                $url = $site_url . '/' . $lang->code . $relative;
            }

            $entries[$lang->code] = user_trailingslashit($url);
        }

        return $entries;
    }
}
