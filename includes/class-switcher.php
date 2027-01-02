<?php
/**
 * Language switcher: function, shortcode, block and menu item.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Switcher.
 */
class Switcher {

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_shortcode( 'liberonda_translate_switcher', array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register' ) );
		add_filter( 'wp_get_nav_menu_items', array( $this, 'expand_menu_item' ), 20 );
		add_filter( 'render_block_core/navigation-link', array( $this, 'expand_navigation_link' ), 60, 2 );
		add_action( 'wp_footer', array( $this, 'print_suggestion' ) );
	}

	/**
	 * Registers assets and the block.
	 */
	public function register() {
		wp_register_style( 'liberonda_translate_switcher', LIBERONDA_TRANSLATE_URL . 'assets/css/switcher.css', array(), LIBERONDA_TRANSLATE_VERSION );
		wp_register_script( 'liberonda_translate_switcher', LIBERONDA_TRANSLATE_URL . 'assets/js/switcher.js', array(), LIBERONDA_TRANSLATE_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		wp_register_script( 'liberonda_translate_switcher_block', LIBERONDA_TRANSLATE_URL . 'assets/js/switcher-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ), LIBERONDA_TRANSLATE_VERSION, true );
		wp_set_script_translations( 'liberonda_translate_switcher_block', 'liberonda-translate' );
		register_block_type(
			'liberonda-translate/switcher',
			array(
				'api_version'     => 3,
				'title'           => __( 'Language switcher', 'liberonda-translate' ),
				'category'        => 'widgets',
				'icon'            => 'translation',
				'editor_script'   => 'liberonda_translate_switcher_block',
				'style'           => 'liberonda_translate_switcher',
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
				'flag'       => $language['flag'] ? LIBERONDA_TRANSLATE_URL . 'assets/svg/' . $language['flag'] . '.svg' : '',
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
		return (array) apply_filters( 'liberonda_translate_switcher_items', $items );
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
			'liberonda_translate_switcher'
		);
		$items = $this->items();
		if ( count( $items ) < 2 ) {
			return '';
		}
		$flags = wp_validate_boolean( $args['flags'] );
		wp_enqueue_style( 'liberonda_translate_switcher' );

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
		$label = esc_html__( 'Language', 'liberonda-translate' );
		if ( 'dropdown' === $args['style'] ) {
			wp_enqueue_script( 'liberonda_translate_switcher' );
			return '<details class="lbt-switcher is-dropdown"><summary><span class="screen-reader-text">' . $label . ': </span>' . $current . '</summary><ul>' . $links . '</ul></details>';
		}
		return '<nav class="lbt-switcher is-list" aria-label="' . esc_attr( $label ) . '"><ul>' . $links . '</ul></nav>';
	}

	/**
	 * Replaces a menu item whose URL is "#liberonda-translate" with the languages.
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
			if ( ! isset( $item->url ) || '#liberonda-translate' !== $item->url ) {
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
				$copy->classes          = array_merge( (array) $item->classes, array( 'lbt-item' ), $language['current'] ? array( 'current-lang' ) : array() );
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
		if ( '#liberonda-translate' !== ( $block['attrs']['url'] ?? '' ) ) {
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
		wp_enqueue_style( 'liberonda_translate_switcher' );
		wp_enqueue_script( 'liberonda_translate_switcher' );
		printf(
			'<div class="lbt-suggestion" role="region" aria-label="%4$s" hidden data-current="%1$s" data-languages="%2$s"><a href="#"></a><button type="button" aria-label="%3$s">&times;</button></div>',
			esc_attr( strtolower( Plugin::languages()->tag( Plugin::languages()->current() ) ) ),
			esc_attr( wp_json_encode( $data ) ),
			esc_attr__( 'Close', 'liberonda-translate' ),
			esc_attr__( 'Language', 'liberonda-translate' )
		);
	}
}
