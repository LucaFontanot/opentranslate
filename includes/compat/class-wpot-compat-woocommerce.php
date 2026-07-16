<?php
/**
 * WooCommerce deep integration — emails, checkout, product attributes, variations.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Compat;

/**
 * WooCommerce compat class.
 */
class WooCommerce
{

    /**
     * Constructor.
     */
    public function __construct()
    {
        // Product names and descriptions.
        add_filter('the_title', array($this, 'filter_product_title'), 20, 2);
        add_filter('woocommerce_product_get_name', array($this, 'filter_product_name'), 20, 2);
        add_filter('woocommerce_product_get_short_description', array($this, 'filter_product_short_desc'), 20, 2);
        add_filter('woocommerce_product_get_description', array($this, 'filter_content_desc'), 20, 2);

        // Product attributes (global and custom).
        add_filter('woocommerce_attribute_label', array($this, 'filter_attribute_label'), 20, 2);
        add_filter('woocommerce_product_attribute_get_name', array($this, 'filter_attribute_name'), 20, 2);
        add_filter('woocommerce_product_get_attributes', array($this, 'filter_product_attributes'), 20, 2);

        // Product variations.
        add_filter('woocommerce_product_variation_get_attributes', array($this, 'filter_variation_attributes'), 20, 2);

        // Cart & checkout fields.
        add_filter('woocommerce_checkout_fields', array($this, 'filter_checkout_fields'), 20);
        add_filter('woocommerce_billing_fields', array($this, 'filter_checkout_fields'), 20);
        add_filter('woocommerce_shipping_fields', array($this, 'filter_checkout_fields'), 20);

        // Email templates.
        add_filter('woocommerce_email_subject', array($this, 'filter_email_text'), 20, 2);
        add_filter('woocommerce_email_heading', array($this, 'filter_email_text'), 20, 2);
        add_filter('woocommerce_email_order_meta_fields', array($this, 'filter_email_meta_fields'), 20, 3);
        add_action('woocommerce_email_header', array($this, 'filter_email_title_before'), 1);
        add_action('woocommerce_email_footer', array($this, 'filter_email_title_after'), 99);

        // Product categories and tags.
        add_filter('get_the_terms', array($this, 'filter_product_terms'), 20, 3);

        // WooCommerce REST API — strip lang prefix for WC API requests.
        add_filter('woocommerce_rest_check_permissions', array($this, 'ensure_rest_lang'), 5);

        // Coupon descriptions.
        add_filter('woocommerce_coupon_get_description', array($this, 'filter_coupon_description'), 20, 2);

        // Product tab titles (reviews, additional info, description).
        add_filter('woocommerce_product_tabs', array($this, 'filter_product_tabs'), 20);

        // Shipping method titles.
        add_filter('woocommerce_shipping_methods', array($this, 'filter_shipping_methods'), 20);

        // Register email subject/heading strings for translation.
        add_action('init', array($this, 'register_email_strings'), 20);
    }

    // ---------- Product ----------

    public function filter_product_title($title, $post_id)
    {
        if (!$post_id || 'product' !== get_post_type($post_id) || is_admin()) {
            return $title;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        return $store ? ($store->get_translation($title, 'post:' . $post_id . ':title') ?: $title) : $title;
    }

    public function filter_product_name($name, $product)
    {
        if (is_admin()) {
            return $name;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        return $store ? ($store->get_translation($name, 'post:' . $product->get_id() . ':title') ?: $name) : $name;
    }

    public function filter_product_short_desc($desc, $product)
    {
        if (is_admin() || empty($desc)) {
            return $desc;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        return $store ? ($store->get_translation($desc, 'post:' . $product->get_id() . ':excerpt') ?: $desc) : $desc;
    }

    public function filter_content_desc($desc, $product)
    {
        return $desc; // the_content filter handles this.
    }

    // ---------- Attributes ----------

    public function filter_attribute_label($label, $name)
    {
        if (is_admin() || empty($label)) {
            return $label;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        return $store ? ($store->get_translation($label, 'woocommerce:attribute:' . sanitize_title($name)) ?: $label) : $label;
    }

    public function filter_attribute_name($name, $attribute)
    {
        if (is_admin() || empty($name)) {
            return $name;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        return $store ? ($store->get_translation($name, 'woocommerce:attribute_name') ?: $name) : $name;
    }

    public function filter_product_attributes($attributes, $product)
    {
        if (is_admin() || empty($attributes)) {
            return $attributes;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $attributes;
        }
        foreach ($attributes as $key => $attr) {
            if (!empty($attr['name'])) {
                $translated = $store->get_translation($attr['name'], 'woocommerce:attribute:' . sanitize_title($key));
                if ($translated) {
                    $attributes[$key]['name'] = $translated;
                }
            }
            // Translate attribute options/values.
            if (!empty($attr['options'])) {
                foreach ($attr['options'] as $i => $option) {
                    $translated = $store->get_translation($option, 'woocommerce:attribute_value:' . sanitize_title($key));
                    if ($translated) {
                        $attributes[$key]['options'][$i] = $translated;
                    }
                }
            }
        }
        return $attributes;
    }

    // ---------- Variations ----------

    public function filter_variation_attributes($attrs, $variation)
    {
        if (is_admin() || empty($attrs)) {
            return $attrs;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $all_langs = \WPOpenTranslate\Core::instance()->get_module('languages');
        if (!$store || !$all_langs || $all_langs->is_default()) {
            return $attrs;
        }

        foreach ($attrs as $key => $value) {
            if (!empty($value)) {
                $translated = $store->get_translation($value, 'woocommerce:variation:' . sanitize_title($key));
                if ($translated) {
                    $attrs[$key] = $translated;
                }
            }
        }

        return $attrs;
    }

    // ---------- Checkout Fields ----------

    public function filter_checkout_fields($fields)
    {
        if (is_admin() || empty($fields)) {
            return $fields;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $fields;
        }

        foreach ($fields as &$section) {
            foreach ($section as $key => &$field) {
                if (!empty($field['label'])) {
                    $translated = $store->get_translation($field['label'], 'woocommerce:checkout_field:' . $key . ':label');
                    if ($translated) {
                        $field['label'] = $translated;
                    }
                }
                if (!empty($field['placeholder'])) {
                    $translated = $store->get_translation($field['placeholder'], 'woocommerce:checkout_field:' . $key . ':placeholder');
                    if ($translated) {
                        $field['placeholder'] = $translated;
                    }
                }
            }
        }

        return $fields;
    }

    // ---------- Emails ----------

    public function filter_email_text($text, $email)
    {
        if (is_admin() || empty($text)) {
            return $text;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        $email_type = get_class($email);
        $short_type = str_replace('WC_Email_', '', $email_type);
        return $store ? ($store->get_translation($text, 'woocommerce:email:' . strtolower($short_type)) ?: $text) : $text;
    }

    public function filter_email_meta_fields($fields, $sent_to_admin, $order)
    {
        if (is_admin() || empty($fields)) {
            return $fields;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $fields;
        }
        foreach ($fields as $key => &$field) {
            if (!empty($field['label'])) {
                $translated = $store->get_translation($field['label'], 'woocommerce:email_meta:' . sanitize_title($key));
                if ($translated) {
                    $field['label'] = $translated;
                }
            }
        }
        return $fields;
    }

    /**
     * Switch locale to current language before email rendering.
     */
    public function filter_email_title_before()
    {
        $languages = \WPOpenTranslate\Core::instance()->get_module('languages');
        if ($languages && !$languages->is_default()) {
            $current = $languages->get_current();
            if ($current) {
                switch_to_locale($current->locale);
            }
        }
    }

    /**
     * Restore locale after email rendering.
     */
    public function filter_email_title_after()
    {
        if (is_locale_switched()) {
            restore_previous_locale();
        }
    }

    /**
     * Register all WC email subjects/headings as translatable strings.
     */
    public function register_email_strings()
    {
        if (!class_exists('WC_Emails')) {
            return;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return;
        }

        $wc_emails = \WC_Emails::instance();
        $emails = $wc_emails->get_emails();

        foreach ($emails as $email) {
            $class_name = get_class($email);
            $short_name = str_replace('WC_Email_', '', $class_name);

            // Register subject.
            $subject = $email->get_default_subject();
            if (!empty($subject)) {
                $store->find_or_create_string($subject, 'woocommerce:email:' . strtolower($short_name) . ':subject', 'gettext', null, 'woocommerce');
            }

            // Register heading.
            $heading = $email->get_default_heading();
            if (!empty($heading)) {
                $store->find_or_create_string($heading, 'woocommerce:email:' . strtolower($short_name) . ':heading', 'gettext', null, 'woocommerce');
            }
        }
    }

    // ---------- Product Terms (categories/tags) ----------

    public function filter_product_terms($terms, $post_id, $taxonomy)
    {
        if (is_admin() || is_wp_error($terms) || empty($terms)) {
            return $terms;
        }

        $product_taxonomies = array('product_cat', 'product_tag', 'product_brand');
        if (!in_array($taxonomy, $product_taxonomies, true)) {
            return $terms;
        }

        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $terms;
        }

        foreach ($terms as $term) {
            if (!empty($term->name)) {
                $translated = $store->get_translation($term->name, 'term:' . $term->term_id . ':name');
                if ($translated) {
                    $term->name = $translated;
                }
            }
        }

        return $terms;
    }

    // ---------- REST API Compatibility ----------

    public function ensure_rest_lang($permission)
    {
        // When WC REST API is called, ensure default language is set
        // to prevent URL prefixing from interfering with API paths.
        if (defined('REST_REQUEST') && REST_REQUEST) {
            $languages = \WPOpenTranslate\Core::instance()->get_module('languages');
            if ($languages) {
                $default = $languages->get_default();
                if ($default) {
                    // Force current language to default for REST calls.
                    add_filter('wpot_current_language_override', function () use ($default) {
                        return $default;
                    });
                }
            }
        }
        return $permission;
    }

    // ---------- Coupon ----------

    public function filter_coupon_description($desc, $coupon)
    {
        if (is_admin() || empty($desc)) {
            return $desc;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        return $store ? ($store->get_translation($desc, 'woocommerce:coupon:' . $coupon->get_id() . ':description') ?: $desc) : $desc;
    }

    // ---------- Product Tabs ----------

    public function filter_product_tabs($tabs)
    {
        if (is_admin() || empty($tabs)) {
            return $tabs;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $tabs;
        }
        foreach ($tabs as $key => &$tab) {
            if (!empty($tab['title'])) {
                $translated = $store->get_translation($tab['title'], 'woocommerce:product_tab:' . $key . ':title');
                if ($translated) {
                    $tab['title'] = $translated;
                }
            }
        }
        return $tabs;
    }

    // ---------- Shipping Methods ----------

    public function filter_shipping_methods($methods)
    {
        if (is_admin() || empty($methods)) {
            return $methods;
        }
        $store = \WPOpenTranslate\Core::instance()->get_module('string_store');
        if (!$store) {
            return $methods;
        }
        foreach ($methods as $key => $method) {
            if (!empty($method->method_title)) {
                $translated = $store->get_translation($method->method_title, 'woocommerce:shipping:' . sanitize_title($method->id) . ':title');
                if ($translated) {
                    $method->method_title = $translated;
                }
            }
        }
        return $methods;
    }
}
