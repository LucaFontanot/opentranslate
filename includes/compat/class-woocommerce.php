<?php
/**
 * WooCommerce.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate\Compat;

use Liberonda\Translate\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Products are read by WooCommerce straight from the posts table, orders remember a language
 * and emails are sent in the language of the person who reads them. Titles, slugs, terms and
 * links are already handled by the core of the plugin.
 */
class Woocommerce {

	/**
	 * Order meta that holds the language. Orders in the default language do not have it.
	 */
	const LANGUAGE = '_liberonda_translate_lang';

	/**
	 * Order item meta that holds the original product name.
	 */
	const ORIGINAL_NAME = '_liberonda_translate_name';

	/**
	 * Options shown to customers.
	 */
	const OPTIONS = array(
		'woocommerce_checkout_privacy_policy_text',
		'woocommerce_checkout_terms_and_conditions_checkbox_text',
		'woocommerce_demo_store_notice',
		'woocommerce_email_footer_text',
		'woocommerce_email_from_name',
		'woocommerce_price_display_suffix',
		'woocommerce_registration_privacy_policy_text',
	);

	/**
	 * Languages to go back to after products are saved.
	 *
	 * @var string[]
	 */
	private $saving = array();

	/**
	 * Language of the request while an email is being sent.
	 *
	 * @var string|null
	 */
	private $request_language = null;

	/**
	 * How many times the locale was switched for the current email.
	 *
	 * @var int
	 */
	private $switched = 0;

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		// Products.
		foreach ( array( 'name', 'description', 'short_description' ) as $prop ) {
			add_filter(
				'woocommerce_product_get_' . $prop,
				function ( $value, $product ) use ( $prop ) {
					return $this->product_text( $value, $product->get_id(), $prop );
				},
				5,
				2
			);
		}
		foreach ( array( 'purchase_note', 'button_text' ) as $prop ) {
			add_filter(
				'woocommerce_product_get_' . $prop,
				static function ( $value, $product ) use ( $prop ) {
					// WooCommerce reads all meta at once, which skips the translation of single keys.
					$text = '' === (string) $value ? '' : get_post_meta( $product->get_id(), '_' . $prop, true );
					return is_string( $text ) && '' !== $text ? $text : $value;
				},
				5,
				2
			);
		}
		add_filter( 'woocommerce_product_title', array( $this, 'filter_product_title' ), 5, 2 );
		add_filter( 'woocommerce_product_variation_get_name', array( $this, 'filter_variation_name' ), 5, 2 );
		add_filter( 'woocommerce_product_variation_get_description', array( $this, 'filter_variation_description' ), 5 );
		add_filter( 'woocommerce_product_variation_title', array( $this, 'keep_variation_title' ), 99, 2 );
		add_filter( 'woocommerce_attribute_label', array( $this, 'filter_attribute' ), 5 );
		add_filter( 'woocommerce_variation_option_name', array( $this, 'filter_attribute' ), 5 );
		add_filter( 'woocommerce_attribute', array( $this, 'filter_attribute_list' ), 5, 3 );
		add_action( 'woocommerce_before_product_object_save', array( $this, 'before_product_save' ), 0 );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'after_product_save' ), 999 );
		add_action( 'init', array( $this, 'protect_product_data' ), 100 );

		// Shop page.
		add_filter( 'woocommerce_register_post_type_product', array( $this, 'keep_archive_slug' ), 99 );
		add_filter( 'post_type_archive_link', array( $this, 'filter_archive_link' ), 10, 2 );

		// What WooCommerce keeps in the object cache is shared by the languages.
		add_filter( 'woocommerce_get_product_terms', array( $this, 'refresh_terms' ), 1, 4 );
		add_filter( 'woocommerce_get_product_subcategories_cache_key', array( $this, 'filter_category_cache' ) );
		add_filter( 'woocommerce_cached_widget_id', array( $this, 'filter_widget_cache' ) );
		add_filter( 'woocommerce_rest_api_cache_key_info', array( $this, 'filter_rest_cache' ) );

		// Browser storage of the cart.
		foreach ( array( 'woocommerce_cart_fragment_name', 'woocommerce_cart_hash_key', 'woocommerce_cart_hash' ) as $hook ) {
			add_filter( $hook, array( $this, 'filter_cart_key' ) );
		}

		// WooCommerce sends everyone who cannot edit posts away from the dashboard.
		add_filter( 'woocommerce_prevent_admin_access', array( $this, 'allow_translators' ) );
		add_filter( 'woocommerce_disable_admin_bar', array( $this, 'allow_translators' ) );
		// Texts from the settings.
		add_filter( 'woocommerce_gateway_title', array( $this, 'filter_gateway' ), 5 );
		add_filter( 'woocommerce_gateway_description', array( $this, 'filter_gateway' ), 5 );
		add_action( 'wc_payment_gateways_initialized', array( $this, 'translate_instructions' ) );
		add_filter( 'woocommerce_shipping_rate_label', array( $this, 'filter_shipping' ), 5 );
		add_filter( 'woocommerce_shipping_rate_description', array( $this, 'filter_shipping' ), 5 );
		add_filter( 'woocommerce_rate_label', array( $this, 'filter_tax' ), 5 );
		foreach ( self::OPTIONS as $option ) {
			add_filter( 'option_' . $option, array( $this, 'filter_option' ) );
		}
		add_filter( 'liberonda_translate_string_sources', array( $this, 'add_source' ) );
		add_filter( 'liberonda_translate_scan', array( $this, 'scan' ), 10, 2 );

		// Orders.
		add_action( 'woocommerce_before_order_object_save', array( $this, 'remember_language' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'remember_name' ), 10, 3 );
		add_filter( 'woocommerce_order_item_get_name', array( $this, 'filter_item_name' ), 5, 2 );
		add_filter( 'woocommerce_order_item_display_meta_value', array( $this, 'filter_attribute' ), 5 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_item_meta' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'print_language' ) );

		// Emails.
		add_action( 'woocommerce_created_customer', array( $this, 'remember_customer_language' ), 1 );
		add_filter( 'woocommerce_allow_switching_email_locale', array( $this, 'start_email' ), 99, 2 );
		add_filter( 'woocommerce_allow_restoring_email_locale', array( $this, 'finish_email' ), 99, 2 );
		add_filter( 'woocommerce_email_get_option', array( $this, 'filter_email_option' ), 5, 4 );
	}

	/**
	 * WooCommerce keeps the terms of a product with the names of whoever asked first. They are
	 * read again from the lists of WordPress, which hold only IDs and are in memory by now.
	 *
	 * @param mixed  $terms    Terms from the cache of WooCommerce.
	 * @param int    $id       Product ID.
	 * @param string $taxonomy Taxonomy.
	 * @param array  $args     Query arguments.
	 * @return mixed
	 */
	public function refresh_terms( $terms, $id, $taxonomy, $args ) {
		if ( ! $terms || ! is_array( $terms ) || ! in_array( $taxonomy, Plugin::taxonomies(), true ) ) {
			return $terms;
		}
		$fields = is_array( $args ) ? ( $args['fields'] ?? 'all' ) : 'all';
		if ( ! in_array( $fields, array( 'all', 'all_with_object_id', 'names', 'id=>name' ), true ) ) {
			return $terms;
		}
		$fresh = wp_get_post_terms( $id, $taxonomy, $args );
		return is_array( $fresh ) ? $fresh : $terms;
	}

	/**
	 * WooCommerce deletes the stored subcategories only under their own name, so other languages
	 * do not store them.
	 *
	 * @param string $key Cache key.
	 * @return string
	 */
	public function filter_category_cache( $key ) {
		return Plugin::languages()->is_default() ? $key : '';
	}

	/**
	 * Product widgets are stored as finished HTML. The name of the widget stays the same, so that
	 * WooCommerce can delete them all; the name of each instance gets the language.
	 *
	 * @param string $key Name of a widget or of one of its instances.
	 * @return string
	 */
	public function filter_widget_cache( $key ) {
		return Plugin::languages()->is_default() || ! preg_match( '/-\d+-https?$/', $key ) ? $key : $key . '-' . Plugin::languages()->current();
	}

	/**
	 * WooCommerce can keep answers of its REST API. Those of a language also depend on the
	 * translations.
	 *
	 * @param array $parts Parts of the cache key.
	 * @return array
	 */
	public function filter_rest_cache( $parts ) {
		if ( ! Plugin::languages()->is_default() ) {
			$lang    = Plugin::languages()->current();
			$parts[] = $lang . wp_cache_get_last_changed( 'liberonda_translate' ) . ( ( (array) get_option( 'liberonda_translate_texts' ) )[ $lang ] ?? '' );
		}
		return $parts;
	}

	/**
	 * Translation of a shop text.
	 *
	 * @param mixed  $text    Text.
	 * @param string $context Kind of text.
	 * @return mixed
	 */
	private function text( $text, $context ) {
		return Plugin::get( 'strings' )->get( $text, 'shop', $context );
	}

	/*
	 * Products.
	 */

	/**
	 * Published translation of a product field.
	 *
	 * @param string $value Original.
	 * @param int    $id    Product ID.
	 * @param string $prop  name, description or short_description.
	 * @return string
	 */
	private function product_text( $value, $id, $prop ) {
		if ( ! $id || ! Plugin::get( 'frontend' )->is_serving() ) {
			return $value;
		}
		$version = Plugin::versions()->published( 'post', $id, Plugin::languages()->current() );
		$fields  = array(
			'name'              => 'title',
			'description'       => 'content',
			'short_description' => 'excerpt',
		);
		$text    = $version ? (string) $version->{$fields[ $prop ]} : '';
		return '' !== $text ? $text : $value;
	}

	/**
	 * A variation gives the title of its parent. Other products already have a translated name.
	 *
	 * @param string      $title   Title.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public function filter_product_title( $title, $product ) {
		return $product->is_type( 'variation' ) ? $this->product_text( $title, $product->get_parent_id(), 'name' ) : $title;
	}

	/**
	 * Name of a variation, which WooCommerce makes from the parent and the chosen attributes.
	 *
	 * @param string                $name    Original name.
	 * @param \WC_Product_Variation $product Variation.
	 * @return string
	 */
	public function filter_variation_name( $name, $product ) {
		if ( ! Plugin::get( 'frontend' )->is_serving() ) {
			return $name;
		}
		$parent = \WP_Post::get_instance( $product->get_parent_id() );
		if ( ! $parent ) {
			return $name;
		}
		$title = $this->product_text( $parent->post_title, $parent->ID, 'name' );
		if ( $name === $parent->post_title ) {
			return $title;
		}
		$values = $product->get_attributes();
		foreach ( $values as $key => $value ) {
			$values[ $key ] = taxonomy_exists( $key ) ? $value : $this->filter_attribute( $value );
		}
		/** This filter is documented in WooCommerce. */
		$separator = apply_filters( 'woocommerce_product_variation_title_attributes_separator', ' - ', $product ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce filter.
		return $title . $separator . wc_get_formatted_variation( $values, true, false );
	}

	/**
	 * Description of a variation.
	 *
	 * @param string $text Original.
	 * @return string
	 */
	public function filter_variation_description( $text ) {
		return $this->text( $text, 'variation' );
	}

	/**
	 * WooCommerce rewrites the stored title of a variation, even while visitors browse, when it
	 * differs from the one made with the current term names. Translated names must not get there.
	 *
	 * @param string                $title   New title.
	 * @param \WC_Product_Variation $product Variation.
	 * @return string
	 */
	public function keep_variation_title( $title, $product ) {
		$post = Plugin::languages()->is_default() ? null : \WP_Post::get_instance( $product->get_id() );
		return $post && '' !== $post->post_title ? $post->post_title : $title;
	}

	/**
	 * Attribute name or custom attribute value.
	 *
	 * @param string $text Original.
	 * @return string
	 */
	public function filter_attribute( $text ) {
		return $this->text( $text, 'attribute' );
	}

	/**
	 * Custom attribute values in the "Additional information" table.
	 *
	 * @param string                $html      Formatted values.
	 * @param \WC_Product_Attribute $attribute Attribute.
	 * @param string[]              $values    Values.
	 * @return string
	 */
	public function filter_attribute_list( $html, $attribute, $values ) {
		if ( Plugin::languages()->is_default() || ! $attribute instanceof \WC_Product_Attribute || $attribute->is_taxonomy() ) {
			return $html;
		}
		$new = array();
		foreach ( $attribute->get_options() as $i => $value ) {
			$text  = $this->filter_attribute( $value );
			$new[] = $text === $value ? ( $values[ $i ] ?? esc_html( $value ) ) : make_clickable( esc_html( $text ) );
		}
		return wpautop( wptexturize( implode( ', ', $new ) ) );
	}

	/**
	 * Saving a product, for example to reduce its stock, also stores texts made from term names.
	 * They must be made in the default language.
	 */
	public function before_product_save() {
		$languages      = Plugin::languages();
		$this->saving[] = $languages->current();
		$languages->set( $languages->default_code() );
	}

	/**
	 * Goes back to the language of the request.
	 */
	public function after_product_save() {
		if ( $this->saving ) {
			Plugin::languages()->set( array_pop( $this->saving ) );
		}
	}

	/**
	 * Prices, stock, attributes and variations are shared by all languages. The box that edits
	 * them is replaced while a product is edited in a language, so that a translated attribute
	 * or variation text cannot be saved over the original.
	 */
	public function protect_product_data() {
		$context = is_admin() ? Plugin::get( 'editing' )->context() : false;
		if ( ! $context || 'product' !== get_post_type( $context['id'] ) ) {
			return;
		}
		remove_action( 'woocommerce_process_product_meta', 'WC_Meta_Box_Product_Data::save', 10 );
		add_action(
			'add_meta_boxes_product',
			static function () use ( $context ) {
				remove_meta_box( 'woocommerce-product-data', 'product', 'normal' );
				add_meta_box(
					'lbt-product-data',
					__( 'Product data', 'liberonda-translate' ),
					static function () use ( $context ) {
						printf(
							'<p>%s <a href="%s">%s</a></p>',
							esc_html__( 'Prices, stock, attributes and variations are the same in every language. The purchase note is translated sentence by sentence, attributes and variation descriptions in Translations > Site texts.', 'liberonda-translate' ),
							esc_url( admin_url( 'post.php?action=edit&post=' . $context['id'] ) ),
							esc_html__( 'Edit product data', 'liberonda-translate' )
						);
					},
					'product',
					'normal',
					'high'
				);
			},
			99
		);
	}

	/*
	 * Shop page.
	 */

	/**
	 * The rewrite rules are stored once for all languages, so they need the original address.
	 *
	 * @param array $args Post type arguments.
	 * @return array
	 */
	public function keep_archive_slug( $args ) {
		$languages = Plugin::languages();
		$page      = $languages->is_default() ? 0 : wc_get_page_id( 'shop' );
		if ( $page > 0 && ! empty( $args['has_archive'] ) && get_post( $page ) ) {
			$args['has_archive'] = $languages->in(
				$languages->default_code(),
				static function () use ( $page ) {
					return urldecode( get_page_uri( $page ) );
				}
			);
		}
		return $args;
	}

	/**
	 * Address of the shop.
	 *
	 * @param string $link      Link.
	 * @param string $post_type Post type.
	 * @return string
	 */
	public function filter_archive_link( $link, $post_type ) {
		$page = 'product' === $post_type && ! Plugin::languages()->is_default() ? wc_get_page_id( 'shop' ) : 0;
		return $page > 0 && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : $link;
	}

	/**
	 * The browser keeps the cart it has already drawn. A key for each language avoids mixing them.
	 *
	 * @param string $key Key or hash.
	 * @return string
	 */
	public function filter_cart_key( $key ) {
		$languages = Plugin::languages();
		return '' === (string) $key || $languages->is_default() ? $key : md5( $key . $languages->current() );
	}

	/*
	 * Texts from the settings.
	 */

	/**
	 * Lets translators reach the dashboard, where they work.
	 *
	 * @param bool $prevent Whether WooCommerce hides the dashboard, or the toolbar.
	 * @return bool
	 */
	public function allow_translators( $prevent ) {
		return $prevent && ! current_user_can( 'liberonda_translate_translate' );
	}

	/**
	 * Payment method.
	 *
	 * @param string $text Original.
	 * @return string
	 */
	public function filter_gateway( $text ) {
		return $this->text( $text, 'payment' );
	}

	/**
	 * Payment instructions have no filter.
	 *
	 * @param \WC_Payment_Gateways $gateways Gateways.
	 */
	public function translate_instructions( $gateways ) {
		foreach ( $gateways->payment_gateways as $gateway ) {
			if ( ! empty( $gateway->instructions ) && is_string( $gateway->instructions ) ) {
				$gateway->instructions = $this->filter_gateway( $gateway->get_option( 'instructions' ) );
			}
		}
	}

	/**
	 * Shipping method.
	 *
	 * @param string $text Original.
	 * @return string
	 */
	public function filter_shipping( $text ) {
		return $this->text( $text, 'shipping' );
	}

	/**
	 * Tax name.
	 *
	 * @param string $text Original.
	 * @return string
	 */
	public function filter_tax( $text ) {
		return $this->text( $text, 'tax' );
	}

	/**
	 * Option.
	 *
	 * @param string $text Original.
	 * @return string
	 */
	public function filter_option( $text ) {
		return $this->text( $text, 'option' );
	}

	/**
	 * Offers the shop texts in the Strings page.
	 *
	 * @param string[] $sources Labels by key.
	 * @return string[]
	 */
	public function add_source( $sources ) {
		$sources['shop'] = __( 'Shop: attributes, variations, payments, shipping, taxes and emails', 'liberonda-translate' );
		return $sources;
	}

	/**
	 * Collects the shop texts.
	 *
	 * @param array[] $rows   Lists of original, domain, context.
	 * @param string  $source Source key.
	 * @return array[]
	 */
	public function scan( $rows, $source ) {
		if ( 'shop' !== $source ) {
			return $rows;
		}
		global $wpdb;
		$add = static function ( $text, $context ) use ( &$rows ) {
			if ( is_string( $text ) && '' !== trim( $text ) ) {
				$rows[] = array( $text, 'shop', $context );
			}
		};
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			$add( $attribute->attribute_label, 'attribute' );
		}
		// phpcs:disable WordPress.DB -- Rare administrative task.
		foreach ( $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_product_attributes' AND meta_value LIKE '%\"is_taxonomy\";i:0%'" ) as $value ) {
			foreach ( (array) maybe_unserialize( $value ) as $attribute ) {
				if ( is_array( $attribute ) && empty( $attribute['is_taxonomy'] ) ) {
					$add( $attribute['name'] ?? '', 'attribute' );
					foreach ( wc_get_text_attributes( $attribute['value'] ?? '' ) as $option ) {
						$add( $option, 'attribute' );
					}
				}
			}
		}
		foreach ( $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_variation_description' AND meta_value <> ''" ) as $text ) {
			$add( $text, 'variation' );
		}
		foreach ( $wpdb->get_col( "SELECT DISTINCT tax_rate_name FROM {$wpdb->prefix}woocommerce_tax_rates" ) as $text ) {
			$add( $text, 'tax' );
		}
		// phpcs:enable
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( 'yes' === $gateway->enabled ) {
				$add( $gateway->title, 'payment' );
				$add( $gateway->description, 'payment' );
				$add( $gateway->get_option( 'instructions' ), 'payment' );
			}
		}
		$zones   = array_keys( \WC_Shipping_Zones::get_zones() );
		$zones[] = 0;
		foreach ( $zones as $zone ) {
			foreach ( ( new \WC_Shipping_Zone( $zone ) )->get_shipping_methods( true ) as $method ) {
				$add( $method->title, 'shipping' );
			}
		}
		foreach ( self::OPTIONS as $option ) {
			$add( get_option( $option ), 'option' );
		}
		foreach ( WC()->mailer()->get_emails() as $email ) {
			// Only texts written by the shop: the default ones come from the WooCommerce language files.
			$settings = (array) get_option( $email->get_option_key(), array() );
			foreach ( $settings as $key => $text ) {
				if ( $this->is_email_text( $key ) ) {
					$add( $text, 'email' );
				}
			}
		}
		return $rows;
	}

	/*
	 * Orders.
	 */

	/**
	 * Stores the language of the customer until the order is placed.
	 *
	 * @param \WC_Order $order Order about to be saved.
	 */
	public function remember_language( $order ) {
		if ( ! $order instanceof \WC_Order || ( is_admin() && ! wp_doing_ajax() ) || ( $order->get_id() && ! $order->has_status( array( 'checkout-draft', 'pending' ) ) ) ) {
			return;
		}
		$languages = Plugin::languages();
		if ( ! $languages->is_default() ) {
			$order->update_meta_data( self::LANGUAGE, $languages->current() );
		} elseif ( $order->has_status( 'checkout-draft' ) && $order->get_meta( self::LANGUAGE ) ) {
			// The customer went back to the default language before paying.
			$order->delete_meta_data( self::LANGUAGE );
		}
	}

	/**
	 * Language of an order.
	 *
	 * @param \WC_Abstract_Order|false $order Order.
	 * @return string Code.
	 */
	private function order_language( $order ) {
		if ( $order instanceof \WC_Order_Refund ) {
			$order = wc_get_order( $order->get_parent_id() );
		}
		$code = $order instanceof \WC_Abstract_Order ? (string) $order->get_meta( self::LANGUAGE ) : '';
		return Plugin::languages()->get( $code ) ? $code : Plugin::languages()->default_code();
	}

	/**
	 * The item keeps the name the customer has seen. The original is stored next to it.
	 *
	 * @param \WC_Order_Item_Product $item   Item.
	 * @param string                 $key    Cart item key.
	 * @param array                  $values Cart item.
	 */
	public function remember_name( $item, $key, $values ) {
		$name = isset( $values['data'] ) && $values['data'] instanceof \WC_Product ? $values['data']->get_name( 'edit' ) : '';
		if ( '' !== $name && $name !== $item->get_name( 'edit' ) ) {
			$item->update_meta_data( self::ORIGINAL_NAME, $name );
		}
	}

	/**
	 * Shows the original product name to everybody but the customer, so that the shop can read
	 * orders made in any language.
	 *
	 * @param string         $name Stored name.
	 * @param \WC_Order_Item $item Item.
	 * @return string
	 */
	public function filter_item_name( $name, $item ) {
		$original = (string) $item->get_meta( self::ORIGINAL_NAME );
		return '' === $original || Plugin::languages()->current() === $this->order_language( $item->get_order() ) ? $name : $original;
	}

	/**
	 * Hides the original name from the list of item meta.
	 *
	 * @param string[] $keys Hidden keys.
	 * @return string[]
	 */
	public function hide_item_meta( $keys ) {
		$keys[] = self::ORIGINAL_NAME;
		return $keys;
	}

	/**
	 * Tells the shop which language the customer used.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function print_language( $order ) {
		if ( $order->get_meta( self::LANGUAGE ) ) {
			$language = Plugin::languages()->get( $this->order_language( $order ) );
			printf( '<p class="form-field form-field-wide">%s <strong>%s</strong></p>', esc_html__( 'Customer language:', 'liberonda-translate' ), esc_html( $language['name'] ) );
		}
	}

	/*
	 * Emails.
	 */

	/**
	 * New customers get the language they registered in, like WordPress does on its own form.
	 *
	 * @param int $id User ID.
	 */
	public function remember_customer_language( $id ) {
		$languages = Plugin::languages();
		if ( ! $languages->is_default() ) {
			update_user_meta( $id, 'locale', $languages->get( $languages->current() )['locale'] );
		}
	}

	/**
	 * Starts an email in the default language. The object it is about is not known yet: the
	 * recipient is read just before the text is made, and that is when the language is chosen.
	 *
	 * @param bool      $allow Whether WooCommerce may switch the locale.
	 * @param \WC_Email $email Email.
	 * @return bool
	 */
	public function start_email( $allow, $email ) {
		if ( ! $allow || ! $email instanceof \WC_Email ) {
			return $allow;
		}
		$this->go_back();
		$languages              = Plugin::languages();
		$this->request_language = $languages->current();
		$this->switch_to( $languages->default_code(), $email );
		if ( $email->is_customer_email() ) {
			add_filter( 'woocommerce_email_recipient_' . $email->id, array( $this, 'choose_language' ), 1, 3 );
		}
		return false;
	}

	/**
	 * Ends an email.
	 *
	 * @param bool      $allow Whether WooCommerce may restore the locale.
	 * @param \WC_Email $email Email.
	 * @return bool
	 */
	public function finish_email( $allow, $email ) {
		if ( null === $this->request_language ) {
			return $allow;
		}
		remove_filter( 'woocommerce_email_recipient_' . $email->id, array( $this, 'choose_language' ), 1 );
		$this->go_back();
		return false;
	}

	/**
	 * Switches to the language of the customer.
	 *
	 * @param string    $recipient Recipient.
	 * @param mixed     $target    Order, user or other object of the email.
	 * @param \WC_Email $email     Email.
	 * @return string
	 */
	public function choose_language( $recipient, $target, $email = null ) {
		if ( null === $this->request_language || ! $email instanceof \WC_Email ) {
			return $recipient;
		}
		$languages = Plugin::languages();
		if ( $target instanceof \WC_Abstract_Order ) {
			$code = $this->order_language( $target );
		} else {
			$code   = $this->request_language;
			$locale = $target instanceof \WP_User ? (string) get_user_meta( $target->ID, 'locale', true ) : '';
			foreach ( '' === $locale ? array() : $languages->all() as $language ) {
				if ( $language['locale'] === $locale ) {
					$code = $language['code'];
				}
			}
		}
		if ( $code !== $languages->current() ) {
			$this->switch_to( $code, $email );
			if ( isset( $email->placeholders['{order_date}'] ) && $target instanceof \WC_Order ) {
				$email->placeholders['{order_date}'] = wc_format_datetime( $target->get_date_created() );
			}
		}
		return $recipient;
	}

	/**
	 * Changes language and locale.
	 *
	 * @param string         $code  Language code.
	 * @param \WC_Email|null $email Email whose default texts depend on the locale.
	 */
	private function switch_to( $code, $email ) {
		$languages = Plugin::languages();
		// WordPress compares with the locale of the current language, so it goes first.
		if ( switch_to_locale( $languages->get( $code )['locale'] ) ) {
			++$this->switched;
		}
		$languages->set( $code );
		$this->reload( $email );
	}

	/**
	 * Goes back to the language and locale of the request.
	 */
	private function go_back() {
		if ( null === $this->request_language ) {
			return;
		}
		Plugin::languages()->set( $this->request_language );
		$this->request_language = null;
		while ( $this->switched > 0 ) {
			--$this->switched;
			restore_previous_locale();
		}
		$this->reload();
	}

	/**
	 * Refreshes the texts that WooCommerce reads only once.
	 *
	 * @param \WC_Email|null $email Email.
	 */
	private function reload( $email = null ) {
		WC()->load_plugin_textdomain();
		Plugin::get( 'strings' )->hooks();
		$this->translate_instructions( WC()->payment_gateways() );
		if ( $email ) {
			$email->init_form_fields();
			$email->init_settings();
		}
	}

	/**
	 * Whether an email setting is a text for the reader.
	 *
	 * @param string $key Setting.
	 * @return bool
	 */
	private function is_email_text( $key ) {
		return (bool) preg_match( '/^(?:subject|heading|additional_content|preheader)/', (string) $key );
	}

	/**
	 * Subject, heading and other texts written by the shop.
	 *
	 * @param mixed     $value Value.
	 * @param \WC_Email $email Email.
	 * @param mixed     $same  Value again.
	 * @param string    $key   Setting.
	 * @return mixed
	 */
	public function filter_email_option( $value, $email, $same, $key ) {
		return $this->is_email_text( $key ) ? $this->text( $value, 'email' ) : $value;
	}
}
