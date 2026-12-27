<?php
/**
 * Language switcher: function, shortcode, block and menu item.
 *
 * @package OpenTranslate
 */

namespace OpenTranslate;

defined( 'ABSPATH' ) || exit;

/**
 * Switcher.
 */
class Switcher {

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_shortcode( 'opentranslate_switcher', array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_old' ), 20 );
		add_action( 'init', array( $this, 'register' ) );
		add_filter( 'wp_get_nav_menu_items', array( $this, 'expand_menu_item' ), 20 );
		add_filter( 'render_block_core/navigation-link', array( $this, 'expand_navigation_link' ), 60, 2 );
		add_action( 'wp_footer', array( $this, 'print_suggestion' ) );
	}

	/**
	 * Registers assets and the block.
	 */
	public function register() {
		wp_register_style( 'opentranslate-switcher', OPENTRANSLATE_URL . 'assets/css/switcher.css', array(), OPENTRANSLATE_VERSION );
		wp_register_script( 'opentranslate-switcher', OPENTRANSLATE_URL . 'assets/js/switcher.js', array(), OPENTRANSLATE_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		wp_register_script( 'opentranslate-switcher-block', OPENTRANSLATE_URL . 'assets/js/switcher-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ), OPENTRANSLATE_VERSION, true );
		wp_set_script_translations( 'opentranslate-switcher-block', 'opentranslate' );
		register_block_type(
			'opentranslate/switcher',
			array(
				'api_version'     => 3,
				'title'           => __( 'Language switcher', 'opentranslate' ),
				'category'        => 'widgets',
				'icon'            => 'translation',
				'editor_script'   => 'opentranslate-switcher-block',
				'style'           => 'opentranslate-switcher',
				'supports'        => array(
					'html'       => false,
					'align'      => true,
					'color'      => array( 'text' => true, 'background' => true ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
					'typography' => array( 'fontSize' => true ),
					'spacing'    => array( 'margin' => true, 'padding' => true ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
				),
				'attributes'      => array(
					'style_type' => array( 'type' => 'string', 'default' => 'list' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
					'flags'      => array( 'type' => 'boolean', 'default' => false ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
					'names'      => array( 'type' => 'string', 'default' => 'full' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
				),
				'render_callback' => function ( $attributes ) {
					$html = $this->render(
						array(
							'style' => $attributes['style_type'],
							'flags' => $attributes['flags'] ? '1' : '0',
							'names' => $attributes['names'],
						)
					);
					return $html ? '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>' : '';
				},
			)
		);
	}

	/**
	 * Keeps the shortcode and the block of the earlier plugin working in pages that have them.
	 */
	public function register_old() {
		$render = function ( $args ) {
			return $this->render( self::old_arguments( (array) $args ) );
		};
		if ( ! shortcode_exists( 'wpot_switcher' ) ) {
			add_shortcode( 'wpot_switcher', $render );
		}
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'wpot/language-switcher' ) ) {
			register_block_type(
				'wpot/language-switcher',
				array(
					'api_version'     => 3,
					'supports'        => array( 'inserter' => false ),
					'attributes'      => array(
						'display'   => array( 'type' => 'string', 'default' => 'list' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
						'showFlags' => array( 'type' => 'boolean', 'default' => false ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
						'showNames' => array( 'type' => 'boolean', 'default' => true ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
					),
					'render_callback' => $render,
				)
			);
		}
	}

	/**
	 * Turns the options of the earlier switcher into those of render().
	 *
	 * @param array $args display, show_flags or showFlags, show_names or showNames.
	 * @return string[] style, flags, names.
	 */
	public static function old_arguments( array $args ) {
		$flags = wp_validate_boolean( $args['show_flags'] ?? $args['showFlags'] ?? false );
		$names = wp_validate_boolean( $args['show_names'] ?? $args['showNames'] ?? true );
		return array(
			'style' => 'dropdown' === ( $args['display'] ?? '' ) ? 'dropdown' : 'list',
			'flags' => $flags ? '1' : '0',
			'names' => $names ? 'full' : ( $flags ? 'none' : 'code' ),
		);
	}

	/**
	 * Languages with the URL of the current page.
	 *
	 * @return array[]
	 */
	public function items() {
		$languages = Plugin::languages();
		$object    = did_action( 'wp' ) ? get_queried_object() : null;
		$available = $object instanceof \WP_Post && is_singular() ? Plugin::versions()->available( 'post', $object->ID ) : null;
		$items     = array();
		$home      = static function () {
			return home_url( '/' );
		};
		foreach ( $languages->live() as $code => $language ) {
			$items[ $code ] = array(
				'code'       => $code,
				'name'       => $language['name'],
				'locale'     => $language['locale'],
				'tag'        => $languages->tag( $code ),
				'flag'       => $language['flag'] ? OPENTRANSLATE_URL . 'assets/svg/' . $language['flag'] . '.svg' : '',
				'rtl'        => $language['rtl'],
				'url'        => did_action( 'wp' ) ? Plugin::get( 'links' )->current_in( $code ) : $languages->in( $code, $home ),
				'current'    => $languages->current() === $code,
				'translated' => null === $available || in_array( $code, $available, true ),
			);
		}
		/**
		 * Filters the languages shown by the switcher.
		 *
		 * @param array[] $items Languages.
		 */
		return (array) apply_filters( 'opentranslate_switcher_items', $items );
	}

	/**
	 * Renders the switcher.
	 *
	 * @param array|string $args style (list, dropdown), flags (0, 1), names (full, code, none), hide_current, hide_untranslated.
	 * @return string
	 */
	public function render( $args = array() ) {
		$args  = shortcode_atts(
			array(
				'style'             => 'list',
				'flags'             => '0',
				'names'             => 'full',
				'hide_current'      => '0',
				'hide_untranslated' => '0',
			),
			(array) $args,
			'opentranslate_switcher'
		);
		$items = $this->items();
		if ( count( $items ) < 2 ) {
			return '';
		}
		$flags = wp_validate_boolean( $args['flags'] );
		wp_enqueue_style( 'opentranslate-switcher' );

		// Someone who previews a hidden language does not find it in the list.
		$current = '<span>' . esc_html( Plugin::languages()->get( Plugin::languages()->current() )['name'] ) . '</span>';
		$links   = '';
		foreach ( $items as $item ) {
			$label = 'code' === $args['names'] ? strtoupper( $item['code'] ) : $item['name'];
			$inner = $flags && $item['flag'] ? '<img src="' . esc_url( $item['flag'] ) . '" alt="" width="20" height="15" />' : '';
			// Without a visible name, screen readers still need one.
			$inner .= 'none' === $args['names'] && '' !== $inner ? '<span class="screen-reader-text">' . esc_html( $item['name'] ) . '</span>' : '<span>' . esc_html( $label ) . '</span>';
			if ( $item['current'] ) {
				$current = $inner;
			}
			if ( ( $item['current'] && wp_validate_boolean( $args['hide_current'] ) ) || ( ! $item['translated'] && wp_validate_boolean( $args['hide_untranslated'] ) ) ) {
				continue;
			}
			$links .= sprintf(
				'<li%1$s><a href="%2$s" hreflang="%3$s" lang="%3$s"%4$s>%5$s</a></li>',
				$item['current'] ? ' class="is-current"' : '',
				esc_url( $item['url'] ),
				esc_attr( $item['tag'] ),
				$item['current'] ? ' aria-current="true"' : '',
				$inner
			);
		}
		if ( '' === $links ) {
			return '';
		}
		$label = esc_html__( 'Language', 'opentranslate' );
		if ( 'dropdown' === $args['style'] ) {
			wp_enqueue_script( 'opentranslate-switcher' );
			return '<details class="opentranslate-switcher is-dropdown"><summary><span class="screen-reader-text">' . $label . ': </span>' . $current . '</summary><ul>' . $links . '</ul></details>';
		}
		return '<nav class="opentranslate-switcher is-list" aria-label="' . esc_attr( $label ) . '"><ul>' . $links . '</ul></nav>';
	}

	/**
	 * Replaces a menu item whose URL is "#opentranslate" with the languages.
	 *
	 * @param object[] $items Items.
	 * @return object[]
	 */
	public function expand_menu_item( $items ) {
		if ( is_admin() || ! is_array( $items ) ) {
			return $items;
		}
		$out   = array();
		$order = 0;
		foreach ( $items as $item ) {
			if ( ! isset( $item->url ) || '#opentranslate' !== $item->url ) {
				$item->menu_order = ++$order;
				$out[]            = $item;
				continue;
			}
			foreach ( $this->items() as $language ) {
				$copy                   = clone $item;
				$copy->ID               = $item->ID . '-' . $language['code'];
				$copy->db_id            = 0;
				$copy->title            = esc_html( $language['name'] );
				$copy->url              = $language['url'];
				$copy->menu_order       = ++$order;
				$copy->classes          = array_merge( (array) $item->classes, array( 'opentranslate-item' ), $language['current'] ? array( 'current-lang' ) : array() );
				$copy->menu_item_parent = $item->menu_item_parent;
				$out[]                  = $copy;
			}
		}
		return $out;
	}

	/**
	 * The same for a link of the Navigation block.
	 *
	 * @param string $html  Link.
	 * @param array  $block Block.
	 * @return string
	 */
	public function expand_navigation_link( $html, $block ) {
		if ( '#opentranslate' !== ( $block['attrs']['url'] ?? '' ) ) {
			return $html;
		}
		$out = '';
		foreach ( $this->items() as $language ) {
			$name = esc_html( $language['name'] );
			$copy = preg_replace_callback(
				'~(<span class="wp-block-navigation-item__label">).*?(</span>)~s',
				static function ( $m ) use ( $name ) {
					return $m[1] . $name . $m[2];
				},
				$html
			);
			$tag  = new \WP_HTML_Tag_Processor( $copy );
			if ( $tag->next_tag( 'a' ) ) {
				$tag->set_attribute( 'href', $language['url'] );
				$tag->set_attribute( 'hreflang', $language['tag'] );
				$tag->set_attribute( 'lang', $language['tag'] );
				if ( $language['current'] ) {
					$tag->set_attribute( 'aria-current', 'true' );
				}
			}
			$out .= $tag->get_updated_html();
		}
		return $out;
	}

	/**
	 * Optional notice that offers the visitor's own language. It runs in the browser, so page
	 * caches and search engines are not affected, and it never redirects.
	 */
	public function print_suggestion() {
		if ( ! Plugin::setting( 'suggest_language' ) || count( Plugin::languages()->live() ) < 2 ) {
			return;
		}
		$data = array();
		foreach ( $this->items() as $item ) {
			if ( ! $item['current'] && $item['translated'] ) {
				$data[] = array(
					'tag'  => strtolower( $item['tag'] ),
					'name' => $item['name'],
					'url'  => $item['url'],
				);
			}
		}
		if ( ! $data ) {
			return;
		}
		wp_enqueue_style( 'opentranslate-switcher' );
		wp_enqueue_script( 'opentranslate-switcher' );
		printf(
			'<div class="opentranslate-suggestion" role="region" aria-label="%4$s" hidden data-current="%1$s" data-languages="%2$s"><a href="#"></a><button type="button" aria-label="%3$s">&times;</button></div>',
			esc_attr( strtolower( Plugin::languages()->tag( Plugin::languages()->current() ) ) ),
			esc_attr( wp_json_encode( $data ) ),
			esc_attr__( 'Close', 'opentranslate' ),
			esc_attr__( 'Language', 'opentranslate' )
		);
	}
}
