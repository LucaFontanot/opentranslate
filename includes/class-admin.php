<?php
/**
 * Admin screens, editor tabs and list columns.
 *
 * @package OpenTranslate
 */

namespace OpenTranslate;

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
class Admin {

	const CAP = 'opentranslate_translate';

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor' ) );
		add_filter( 'block_editor_settings_all', array( $this, 'editor_settings' ), 99 );
		add_action( 'edit_form_top', array( $this, 'classic_tabs' ), 5 );
		add_action( 'add_meta_boxes', array( $this, 'classic_box' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'columns' ), 99 );
		add_action( 'admin_notices', array( $this, 'conflict_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OPENTRANSLATE_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Link to a plugin screen.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'opentranslate' ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Link to the native editor of a post in a language.
	 *
	 * @param int    $id   Post ID.
	 * @param string $lang Language code. The default language opens the original.
	 * @return string
	 */
	public static function editor_url( $id, $lang ) {
		$args = array(
			'post'   => (int) $id,
			'action' => 'edit',
		);
		if ( Plugin::languages()->default_code() !== $lang ) {
			$args['ot_lang'] = $lang;
		}
		return add_query_arg( $args, admin_url( 'post.php' ) );
	}

	/**
	 * Menu.
	 */
	public function menu() {
		add_menu_page( __( 'Translations', 'opentranslate' ), __( 'Translations', 'opentranslate' ), self::CAP, 'opentranslate', array( $this, 'page_overview' ), 'dashicons-translation', 26 );
		add_submenu_page( 'opentranslate', __( 'Translations', 'opentranslate' ), __( 'Content', 'opentranslate' ), self::CAP, 'opentranslate', array( $this, 'page_overview' ) );
		add_submenu_page( 'opentranslate', __( 'Site texts', 'opentranslate' ), __( 'Site texts', 'opentranslate' ), self::CAP, 'opentranslate-strings', array( $this, 'page_app' ) );
		add_submenu_page( 'opentranslate', __( 'Languages', 'opentranslate' ), __( 'Languages', 'opentranslate' ), 'manage_options', 'opentranslate-languages', array( $this, 'page_app' ) );
		add_submenu_page( 'opentranslate', __( 'Translation settings', 'opentranslate' ), __( 'Settings', 'opentranslate' ), 'manage_options', 'opentranslate-settings', array( $this, 'page_app' ) );
	}

	/**
	 * Plugin list link.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=opentranslate-languages' ) ) . '">' . esc_html__( 'Languages', 'opentranslate' ) . '</a>' );
		return $links;
	}

	/**
	 * Warns when another multilingual plugin is active: both would change every address.
	 */
	public function conflict_notice() {
		$screen = get_current_screen();
		if ( ! current_user_can( 'activate_plugins' ) || ! $screen || ( 'plugins' !== $screen->base && ! $this->screen() ) ) {
			return;
		}
		$found = array_keys(
			array_filter(
				array(
					'Polylang'         => defined( 'POLYLANG_VERSION' ),
					'WPML'             => defined( 'ICL_SITEPRESS_VERSION' ),
					'TranslatePress'   => defined( 'TRP_PLUGIN_VERSION' ),
					'WP OpenTranslate' => defined( 'WPOT_VERSION' ),
				)
			)
		);
		if ( $found ) {
			/* translators: %s: plugin names. */
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'OpenTranslate cannot work together with %s: both change the addresses of the site, which can cause endless redirects. Turn the other plugin off. Its translations stay in the database and can still be imported from Translations > Settings.', 'opentranslate' ), implode( ', ', $found ) ) ) . '</p></div>';
		}
	}

	/*
	 * Assets.
	 */

	/**
	 * Plugin screen being shown.
	 *
	 * @return string overview, translate, strings, languages, settings or empty.
	 */
	private function screen() {
		// phpcs:disable WordPress.Security.NonceVerification -- Selects a view.
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
		if ( 'opentranslate' === $page ) {
			return isset( $_GET['object'], $_GET['id'], $_GET['lang'] ) ? 'translate' : 'overview';
		}
		// phpcs:enable
		return 0 === strpos( $page, 'opentranslate-' ) ? substr( $page, 14 ) : '';
	}

	/**
	 * Assets of the plugin screens, the lists and the classic editor.
	 */
	public function enqueue() {
		wp_register_style( 'opentranslate-admin', OPENTRANSLATE_URL . 'assets/css/admin.css', array( 'wp-components' ), OPENTRANSLATE_VERSION );
		$current = get_current_screen();
		$screen  = $this->screen();
		if ( $screen || ( $current && in_array( $current->base, array( 'edit', 'edit-tags', 'term', 'post' ), true ) ) ) {
			wp_enqueue_style( 'opentranslate-admin' );
		}
		if ( ! $screen ) {
			return;
		}
		wp_enqueue_script( 'opentranslate-admin', OPENTRANSLATE_URL . 'assets/js/admin.js', array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ), OPENTRANSLATE_VERSION, true );
		wp_set_script_translations( 'opentranslate-admin', 'opentranslate' );
		wp_add_inline_script( 'opentranslate-admin', 'window.openTranslate = ' . wp_json_encode( $this->data( $screen ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Data for the JavaScript screens.
	 *
	 * @param string $screen Screen.
	 * @return array
	 */
	private function data( $screen ) {
		$languages = Plugin::languages();
		$machine   = Plugin::get( 'machine' );
		$data      = array(
			'screen'    => $screen,
			'languages' => array_values( $languages->all() ),
			'default'   => $languages->default_code(),
			'flags'     => OPENTRANSLATE_URL . 'assets/svg/',
			'codes'     => array_map( 'strval', array_keys( (array) ( $GLOBALS['shortcode_tags'] ?? array() ) ) ),
			'machine'   => '' !== $machine->provider() && current_user_can( 'opentranslate_translate' ),
			'admin'     => current_user_can( 'manage_options' ),
			'urls'      => array(
				'overview'  => self::url(),
				'strings'   => admin_url( 'admin.php?page=opentranslate-strings' ),
				'languages' => admin_url( 'admin.php?page=opentranslate-languages' ),
				'settings'  => admin_url( 'admin.php?page=opentranslate-settings' ),
			),
		);
		if ( 'translate' === $screen ) {
			$data['object'] = $this->object_data();
		} elseif ( 'strings' === $screen && $data['admin'] ) {
			$data['sources'] = Plugin::get( 'strings' )->sources();
		} elseif ( 'languages' === $screen ) {
			$data['presets']    = Languages::presets();
			$data['domainMode'] = 'domain' === Plugin::setting( 'url_mode' );
			$data['permalinks'] = (bool) get_option( 'permalink_structure' );
			$data['menusUrl']   = wp_is_block_theme() ? admin_url( 'site-editor.php' ) : admin_url( 'nav-menus.php' );
		} elseif ( 'settings' === $screen && $data['admin'] ) {
			$data['settings']  = wp_parse_args( (array) get_option( 'opentranslate_settings', array() ), Plugin::defaults() );
			$data['providers'] = array();
			foreach ( $machine->providers() as $key => $provider ) {
				$fields = array();
				foreach ( $provider['fields'] as $field ) {
					$value            = $machine->credential( $key, $field );
					$fields[ $field ] = array(
						// Keys never reach the browser again once saved.
						'value'  => 'key' === $field && '' !== $value ? '••••••••' : $value,
						'locked' => defined( strtoupper( "OPENTRANSLATE_{$key}_{$field}" ) ),
					);
				}
				$data['providers'][] = array(
					'key'    => $key,
					'label'  => $provider['label'],
					'fields' => (object) $fields,
				);
			}
			$data['postTypes']  = $this->labels( get_post_types( array( 'show_ui' => true ), 'objects' ) );
			$data['taxonomies'] = $this->labels( get_taxonomies( array( 'show_ui' => true ), 'objects' ) );
			$data['active']     = array(
				'post_types' => Plugin::post_types(),
				'taxonomies' => Plugin::taxonomies(),
			);
			$data['importers']  = array();
			foreach ( Importer::available() as $key => $importer ) {
				$data['importers'][] = array(
					'key'   => $key,
					'label' => $importer->label(),
				);
			}
		}
		return $data;
	}

	/**
	 * Labels of post types or taxonomies.
	 *
	 * @param object[] $objects Objects.
	 * @return array[]
	 */
	private function labels( array $objects ) {
		$hidden = array( 'attachment', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'link_category', 'wp_pattern_category', 'elementor_library', 'elementor_library_type', 'elementor_library_category', 'shop_order', 'shop_coupon' );
		$list   = array();
		foreach ( $objects as $object ) {
			if ( ! in_array( $object->name, $hidden, true ) ) {
				$list[] = array(
					'name'  => $object->name,
					'label' => $object->labels->name,
				);
			}
		}
		return $list;
	}

	/**
	 * Object of the sentence by sentence screen.
	 *
	 * @return array|null Null when it cannot be translated by this user.
	 */
	private function object_data() {
		// phpcs:disable WordPress.Security.NonceVerification -- Selects a view.
		$type = isset( $_GET['object'] ) ? sanitize_key( $_GET['object'] ) : '';
		$id   = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$lang = isset( $_GET['lang'] ) ? Languages::sanitize_code( sanitize_text_field( wp_unslash( $_GET['lang'] ) ) ) : '';
		// phpcs:enable
		if ( Plugin::get( 'sources' )->is_source( $type ) ) {
			return $this->source_data( $type, $id, $lang );
		}
		$languages = Plugin::languages();
		if ( ( 'all' !== $lang && ! isset( $languages->secondary()[ $lang ] ) ) || ! $languages->secondary() || ! Plugin::can_translate( $type, $id ) ) {
			return null;
		}
		// Links that need one language use the first one in the view of all languages.
		$first = 'all' === $lang ? (string) key( $languages->secondary() ) : $lang;
		$data  = array(
			'type'        => $type,
			'id'          => $id,
			'lang'        => $lang,
			'canPublish'  => Plugin::can_publish( $type, $id ),
			'tabs'        => $this->tabs( $type, $id ),
			'allUrl'      => count( $languages->secondary() ) > 1 ? self::segments_url( $type, $id, 'all' ) : '',
			'editUrl'     => '',
			'originalUrl' => '',
		);
		if ( 'post' === $type ) {
			$data['title'] = get_the_title( $id );
			$data['live']  = 'publish' === get_post_status( $id );
			$view          = is_post_type_viewable( get_post_type( $id ) );
			if ( current_user_can( 'edit_post', $id ) ) {
				$data['editUrl']     = 'all' === $lang ? '' : self::editor_url( $id, $lang );
				$data['originalUrl'] = self::editor_url( $id, $languages->default_code() );
			}
			$data['viewUrl'] = $view ? add_query_arg( 'preview', 'true', opentranslate_get_permalink( $id, $first ) ) : '';
		} else {
			$term          = get_term( $id );
			$data['title'] = $term->name;
			$data['live']  = true;
			$link          = is_taxonomy_viewable( $term->taxonomy ) ? $languages->in(
				$first,
				static function () use ( $term ) {
					return get_term_link( $term );
				}
			) : '';

			$data['viewUrl']     = is_string( $link ) ? $link : '';
			$data['originalUrl'] = current_user_can( 'edit_term', $id ) ? (string) get_edit_term_link( $id ) : '';
		}
		return $data;
	}

	/**
	 * Object of another plugin for the sentence by sentence screen.
	 *
	 * @param string $key  Source.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code, or "all".
	 * @return array|null Null when it cannot be translated by this user.
	 */
	private function source_data( $key, $id, $lang ) {
		$sources = Plugin::get( 'sources' );
		$item    = $sources->can( $key, $id ) ? $sources->item( $key, $id ) : null;
		$targets = $item ? array_diff_key( Plugin::languages()->all(), array( $item['language'] => 1 ) ) : array();
		if ( ! $targets || ( 'all' !== $lang && ! isset( $targets[ $lang ] ) ) ) {
			return null;
		}
		return array(
			'type'        => $key,
			'id'          => $id,
			'lang'        => $lang,
			'title'       => $item['title'],
			// The plugin that owns the object decides what visitors see, and has its own history.
			'external'    => true,
			'from'        => $item['language'],
			'live'        => true,
			'canPublish'  => false,
			'tabs'        => $this->tabs( $key, $id ),
			'allUrl'      => count( $targets ) > 1 ? self::segments_url( $key, $id, 'all' ) : '',
			'listUrl'     => self::url( array( 'kind' => 'source:' . $key ) ),
			'editUrl'     => '',
			'originalUrl' => $item['edit_url'],
			'viewUrl'     => '',
		);
	}

	/*
	 * Languages of one object.
	 */

	/**
	 * State of a version in words.
	 *
	 * @param object|null $info Row of Versions::summary().
	 * @return string[] Key and label.
	 */
	public static function state( $info ) {
		if ( ! $info ) {
			return array( 'missing', __( 'Not translated', 'opentranslate' ) );
		}
		if ( (int) $info->pending > 0 ) {
			if ( 'linked' !== $info->mode ) {
				return array( 'pending', __( 'Original changed', 'opentranslate' ) );
			}
			/* translators: %d: number of sentences. */
			return array( 'pending', sprintf( _n( '%d to translate', '%d to translate', (int) $info->pending, 'opentranslate' ), (int) $info->pending ) );
		}
		return 'publish' === $info->status ? array( 'done', __( 'Published', 'opentranslate' ) ) : array( 'draft', __( 'Draft', 'opentranslate' ) );
	}

	/**
	 * State of an object of another plugin in words.
	 *
	 * @param string $state State.
	 * @return string[] Key and label.
	 */
	private static function source_state( $state ) {
		$labels = array(
			'original' => __( 'Original', 'opentranslate' ),
			'pending'  => __( 'Incomplete', 'opentranslate' ),
			'draft'    => __( 'Draft', 'opentranslate' ),
			'done'     => __( 'Translated', 'opentranslate' ),
		);
		return isset( $labels[ $state ] ) ? array( $state, $labels[ $state ] ) : self::state( null );
	}

	/**
	 * Every language of an object with its state and links.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @return array[]
	 */
	public function tabs( $type, $id ) {
		$languages = Plugin::languages();
		$is_source = Plugin::get( 'sources' )->is_source( $type );
		$item      = $is_source ? Plugin::get( 'sources' )->item( $type, $id ) : null;
		$summary   = $is_source ? array() : Plugin::versions()->summary( $type, $id );
		$list      = array();
		foreach ( $languages->all() as $code => $language ) {
			$default = $is_source ? $item && $item['language'] === $code : $languages->default_code() === $code;
			$info    = $summary[ $code ] ?? null;
			$state   = $default ? array( 'original', __( 'Original', 'opentranslate' ) ) : self::state( $info );
			$state   = $is_source ? self::source_state( $item['status'][ $code ] ?? '' ) : $state;
			$list[]  = array(
				'code'     => $code,
				'name'     => $language['name'],
				'rtl'      => $language['rtl'],
				'flag'     => $language['flag'] ? OPENTRANSLATE_URL . 'assets/svg/' . $language['flag'] . '.svg' : '',
				'state'    => $state[0],
				'label'    => $state[1],
				'exists'   => $default || $info,
				'status'   => $info ? $info->status : '',
				'free'     => $info && 'free' === $info->mode,
				'editor'   => 'post' === $type ? self::editor_url( $id, $code ) : '',
				'segments' => $default ? '' : self::segments_url( $type, $id, $code ),
			);
		}
		return $list;
	}

	/**
	 * Link to the sentence by sentence screen.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @return string
	 */
	public static function segments_url( $type, $id, $lang ) {
		return self::url(
			array(
				'object' => $type,
				'id'     => (int) $id,
				'lang'   => $lang,
			)
		);
	}

	/**
	 * Chip that shows a state and opens the translation.
	 *
	 * @param string   $type  Object type.
	 * @param int      $id    Object ID.
	 * @param array    $lang  Language.
	 * @param string[] $state Key and label of the state.
	 * @param bool     $text  Whether to print the state as text.
	 * @return string
	 */
	private function chip( $type, $id, array $lang, array $state, $text ) {
		if ( 'original' === $state[0] ) {
			return '<span class="ot-chip">' . esc_html( $state[1] ) . '</span>';
		}
		$label = $lang['name'] . ': ' . $state[1];
		return sprintf(
			'<a class="ot-chip is-%1$s" href="%2$s" title="%3$s" aria-label="%3$s" data-lang="%4$s">%5$s</a>',
			esc_attr( $state[0] ),
			esc_url( self::segments_url( $type, $id, $lang['code'] ) ),
			esc_attr( $label ),
			esc_attr( $lang['code'] ),
			esc_html( $text ? $state[1] : strtoupper( $lang['code'] ) )
		);
	}

	/*
	 * Editors.
	 */

	/**
	 * Whether the post being edited gets language tabs.
	 *
	 * @param \WP_Post|null $post Post.
	 * @return bool
	 */
	private function has_tabs( $post ) {
		return $post instanceof \WP_Post && in_array( $post->post_type, Plugin::post_types(), true ) && Plugin::languages()->secondary();
	}

	/**
	 * Language being edited.
	 *
	 * @return string
	 */
	private function editing_lang() {
		$context = Plugin::get( 'editing' )->context();
		return $context ? $context['lang'] : Plugin::languages()->default_code();
	}

	/**
	 * Block editor.
	 */
	public function enqueue_editor() {
		global $post, $pagenow;
		if ( ! in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) || ! $this->has_tabs( $post ) ) {
			return;
		}
		wp_enqueue_style( 'opentranslate-admin', OPENTRANSLATE_URL . 'assets/css/admin.css', array( 'wp-components' ), OPENTRANSLATE_VERSION );
		wp_enqueue_script( 'opentranslate-editor', OPENTRANSLATE_URL . 'assets/js/editor.js', array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-blocks', 'wp-data', 'wp-notices', 'wp-plugins', 'wp-editor', 'wp-i18n' ), OPENTRANSLATE_VERSION, true );
		wp_set_script_translations( 'opentranslate-editor', 'opentranslate' );
		$data = array(
			'id'         => $post->ID,
			'lang'       => $this->editing_lang(),
			'default'    => Plugin::languages()->default_code(),
			'tabs'       => $this->tabs( 'post', $post->ID ),
			'canPublish' => Plugin::can_publish( 'post', $post->ID ),
		);
		if ( $data['lang'] !== $data['default'] ) {
			$source          = Linked::source( 'post', $post->ID );
			$data['source']  = $source ? Linked::hash( $source ) : '';
			$data['unsaved'] = Plugin::get( 'editing' )->unsaved();
		}
		wp_add_inline_script( 'opentranslate-editor', 'window.openTranslateEditor = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * The browser backup of the block editor is stored per post, not per language, so it is
	 * switched off while a translation is edited. Server autosaves keep working.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	public function editor_settings( $settings ) {
		if ( Plugin::get( 'editing' )->context() ) {
			$settings['localAutosaveInterval'] = DAY_IN_SECONDS;
		}
		return $settings;
	}

	/**
	 * Tabs of the classic editor.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function classic_tabs( $post ) {
		if ( ! $this->has_tabs( $post ) ) {
			return;
		}
		$lang = $this->editing_lang();
		$new  = 'auto-draft' === $post->post_status;
		echo '<nav class="ot-tabs is-classic" aria-label="' . esc_attr__( 'Language', 'opentranslate' ) . '">';
		foreach ( $this->tabs( 'post', $post->ID ) as $tab ) {
			$inner = ( $tab['flag'] ? '<img src="' . esc_url( $tab['flag'] ) . '" alt="" />' : '' ) . '<span>' . esc_html( $tab['name'] ) . '</span><small class="is-' . esc_attr( $tab['state'] ) . '">' . esc_html( $tab['label'] ) . '</small>';
			if ( $tab['code'] === $lang ) {
				echo '<a class="ot-tab is-active" aria-current="page" href="' . esc_url( $tab['editor'] ) . '">' . $inner . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			} elseif ( $new ) {
				echo '<span class="ot-tab is-disabled" title="' . esc_attr__( 'Save the draft first.', 'opentranslate' ) . '">' . $inner . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			} else {
				echo '<a class="ot-tab" href="' . esc_url( $tab['editor'] ) . '">' . $inner . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			}
		}
		echo '</nav>';
		if ( Plugin::languages()->default_code() !== $lang ) {
			echo '<style>#edit-slug-box,#slugdiv,#revisionsdiv,.misc-pub-revisions{display:none!important}</style>';
		}
	}

	/**
	 * Box with the settings of the language, for the classic editor only.
	 *
	 * @param string   $post_type Post type.
	 * @param \WP_Post $post      Post.
	 */
	public function classic_box( $post_type, $post ) {
		if ( ! Plugin::get( 'editing' )->context() || ! $this->has_tabs( $post ) ) {
			return;
		}
		$language = Plugin::languages()->get( $this->editing_lang() );
		add_meta_box(
			'opentranslate',
			$language['name'],
			function () use ( $post, $language ) {
				$version = Plugin::versions()->get( 'post', $post->ID, $language['code'] );
				?>
				<p><?php esc_html_e( 'The title, text, excerpt and address belong to this language. Everything else is shared by all languages.', 'opentranslate' ); ?></p>
				<p>
					<label for="ot_slug"><?php esc_html_e( 'Address (slug)', 'opentranslate' ); ?></label>
					<input type="text" class="widefat" id="ot_slug" name="ot_slug" value="<?php echo esc_attr( $version ? urldecode( $version->slug ) : '' ); ?>" placeholder="<?php echo esc_attr( urldecode( $post->post_name ) ); ?>" />
				</p>
				<p><a href="<?php echo esc_url( self::segments_url( 'post', $post->ID, $language['code'] ) ); ?>"><?php esc_html_e( 'Translate sentence by sentence', 'opentranslate' ); ?></a></p>
				<?php
			},
			null,
			'side',
			'high',
			array( '__back_compat_meta_box' => true )
		);
	}

	/*
	 * Lists.
	 */

	/**
	 * Adds a column with the languages to post and term lists.
	 */
	public function columns() {
		if ( ! Plugin::languages()->secondary() ) {
			return;
		}
		$head = static function ( $columns ) {
			$columns['opentranslate'] = __( 'Languages', 'opentranslate' );
			return $columns;
		};
		foreach ( Plugin::post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", $head, 99 );
			add_action(
				"manage_{$type}_posts_custom_column",
				function ( $column, $id ) {
					if ( 'opentranslate' === $column ) {
						global $wp_query;
						Plugin::versions()->prime_summary( 'post', wp_list_pluck( array_filter( (array) $wp_query->posts, 'is_object' ), 'ID' ) );
						echo $this->chips( 'post', $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in chip().
					}
				},
				10,
				2
			);
		}
		foreach ( Plugin::taxonomies() as $taxonomy ) {
			add_filter( "manage_edit-{$taxonomy}_columns", $head, 99 );
			add_filter(
				"manage_{$taxonomy}_custom_column",
				function ( $html, $column, $id ) {
					if ( 'opentranslate' !== $column ) {
						return $html;
					}
					$this->prime_term_rows( (int) $id );
					return $this->chips( 'term', $id );
				},
				10,
				3
			);
			add_action(
				"{$taxonomy}_edit_form_fields",
				function ( $term ) {
					echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Languages', 'opentranslate' ) . '</th><td>' . $this->chips( 'term', $term->term_id ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in chip().
				}
			);
		}
	}

	/**
	 * Loads the state of the terms that come after one in the list. The list of a hierarchical
	 * taxonomy holds all of its terms, so it is not loaded at once.
	 *
	 * @param int $id Term about to be printed.
	 */
	private function prime_term_rows( $id ) {
		global $wp_list_table;
		static $seen = array();
		if ( isset( $seen[ $id ] ) || ! isset( $wp_list_table->items ) || ! is_array( $wp_list_table->items ) ) {
			return;
		}
		$ids = array();
		foreach ( $wp_list_table->items as $item ) {
			$ids[] = (int) ( is_object( $item ) ? $item->term_id ?? 0 : $item );
		}
		$at    = array_search( $id, $ids, true );
		$ids   = false === $at ? array( $id ) : array_slice( $ids, $at, 100 );
		$seen += array_fill_keys( $ids, true );
		Plugin::versions()->prime_summary( 'term', $ids );
	}

	/**
	 * Loads what a list of posts or terms needs, with a fixed number of queries.
	 *
	 * @param string $type Object type.
	 * @param int[]  $ids  Object IDs.
	 */
	public function prime( $type, array $ids ) {
		$ids = array_map( 'intval', $ids );
		'term' === $type ? _prime_term_caches( $ids, false ) : _prime_post_caches( $ids, false, false );
		Plugin::versions()->prime_summary( $type, $ids );
	}

	/**
	 * Chips of all languages.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @return string
	 */
	private function chips( $type, $id ) {
		$summary = Plugin::versions()->summary( $type, $id );
		$html    = '';
		foreach ( Plugin::languages()->secondary() as $code => $language ) {
			$html .= $this->chip( $type, $id, $language, self::state( $summary[ $code ] ?? null ), false ) . ' ';
		}
		return '<span class="ot-chips">' . $html . '</span>';
	}

	/*
	 * Screens.
	 */

	/**
	 * Container of the JavaScript screens.
	 */
	public function page_app() {
		echo '<div class="wrap ot-wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1><hr class="wp-header-end" /><div id="opentranslate-app"><p>' . esc_html__( 'Loading…', 'opentranslate' ) . '</p></div></div>';
	}

	/**
	 * Content by language.
	 */
	public function page_overview() {
		if ( 'translate' === $this->screen() ) {
			echo '<div class="wrap ot-wrap"><div id="opentranslate-app"><p>' . esc_html__( 'Loading…', 'opentranslate' ) . '</p></div></div>';
			return;
		}
		$languages = Plugin::languages()->secondary();
		echo '<div class="wrap ot-wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Translations', 'opentranslate' ) . '</h1><hr class="wp-header-end" />';
		if ( ! $languages ) {
			echo '<div class="ot-empty"><h2>' . esc_html__( 'Which languages does your site speak?', 'opentranslate' ) . '</h2><p>' . esc_html__( 'Add a language, then translate each page in the normal editor or sentence by sentence.', 'opentranslate' ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p><a class="button button-primary button-hero" href="' . esc_url( admin_url( 'admin.php?page=opentranslate-languages' ) ) . '">' . esc_html__( 'Add a language', 'opentranslate' ) . '</a></p>';
			}
			echo '</div></div>';
			return;
		}
		$types = array();
		foreach ( Plugin::post_types() as $name ) {
			$object = get_post_type_object( $name );
			if ( $object ) {
				$types[ 'post:' . $name ] = $object->labels->name;
			}
		}
		foreach ( Plugin::taxonomies() as $name ) {
			$object = get_taxonomy( $name );
			if ( $object ) {
				$types[ 'term:' . $name ] = $object->labels->name;
			}
		}
		foreach ( Plugin::get( 'sources' )->all() as $name => $source ) {
			$types[ 'source:' . $name ] = $source['label'];
		}
		// phpcs:disable WordPress.Security.NonceVerification -- Filters of a list.
		$kind   = isset( $_GET['kind'] ) ? sanitize_text_field( wp_unslash( $_GET['kind'] ) ) : '';
		$kind   = isset( $types[ $kind ] ) ? $kind : ( isset( $types['post:page'] ) ? 'post:page' : (string) key( $types ) );
		$todo   = isset( $_GET['todo'] ) ? Languages::sanitize_code( sanitize_text_field( wp_unslash( $_GET['todo'] ) ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		list( $object_type, $name ) = array_pad( explode( ':', $kind, 2 ), 2, '' );

		$is_source = 'source' === $object_type;
		$todo      = isset( $languages[ $todo ] ) || ( $is_source && Plugin::languages()->get( $todo ) ) ? $todo : '';
		if ( $is_source ) {
			$object_type = $name;
			$found       = $this->find_items( $name, $todo, $search, $page );
			$progress    = Plugin::get( 'sources' )->progress( $name );
			// The default language has a column only when something is written in another one.
			$default = Plugin::languages()->default_code();
			if ( $todo === $default || ! empty( $progress[ $default ]['total'] ) || array_diff( wp_list_pluck( $found['items'], 'language' ), array( $default ) ) ) {
				$languages = Plugin::languages()->all();
			}
			$this->print_cards( $progress ? $languages : array(), $progress, $types[ $kind ] );
		} else {
			$this->print_progress( $languages, $object_type, $name, $types[ $kind ] ?? '' );
			$found = 'term' === $object_type ? $this->find_terms( $name, $todo, $search, $page ) : $this->find_posts( $name, $todo, $search, $page );
		}

		echo '<form method="get" class="ot-filters"><input type="hidden" name="page" value="opentranslate" />';
		echo '<label class="screen-reader-text" for="ot-kind">' . esc_html__( 'Content type', 'opentranslate' ) . '</label><select id="ot-kind" name="kind">';
		foreach ( $types as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $kind, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <label class="screen-reader-text" for="ot-todo">' . esc_html__( 'State', 'opentranslate' ) . '</label><select id="ot-todo" name="todo"><option value="">' . esc_html__( 'Everything', 'opentranslate' ) . '</option>';
		foreach ( $languages as $code => $language ) {
			/* translators: %s: language name. */
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $todo, $code, false ) . '>' . esc_html( sprintf( __( 'To do in %s', 'opentranslate' ), $language['name'] ) ) . '</option>';
		}
		echo '</select> <label class="screen-reader-text" for="ot-search">' . esc_html__( 'Search', 'opentranslate' ) . '</label><input type="search" id="ot-search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search…', 'opentranslate' ) . '" /> <button class="button">' . esc_html__( 'Filter', 'opentranslate' ) . '</button></form>';

		if ( ! empty( $found['notice'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $found['notice'] ) . '</p></div>';
		}

		$machine = '' !== Plugin::get( 'machine' )->provider();
		if ( $machine ) {
			echo '<div id="opentranslate-app" class="ot-bulk"></div>';
		} elseif ( current_user_can( 'manage_options' ) ) {
			echo '<p class="description">' . wp_kses(
				sprintf(
					/* translators: %s: settings link. */
					__( 'Want a first draft made for you? Choose an <a href="%s">automatic translation service</a>.', 'opentranslate' ),
					esc_url( admin_url( 'admin.php?page=opentranslate-settings' ) )
				),
				array( 'a' => array( 'href' => true ) )
			) . '</p>';
		}

		echo '<table class="wp-list-table widefat striped ot-table"><thead><tr>';
		if ( $machine ) {
			echo '<td class="check-column"><input type="checkbox" id="ot-all" aria-label="' . esc_attr__( 'Select all', 'opentranslate' ) . '" /></td>';
		}
		echo '<th scope="col">' . esc_html__( 'Title', 'opentranslate' ) . '</th>';
		foreach ( $languages as $code => $language ) {
			echo '<th scope="col" data-lang="' . esc_attr( $code ) . '">' . esc_html( $language['name'] ) . ( $language['live'] ? '' : ' <small>(' . esc_html__( 'hidden', 'opentranslate' ) . ')</small>' ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $is_source ) {
			$this->prime( $object_type, wp_list_pluck( $found['items'], 'id' ) );
		}
		foreach ( $found['items'] as $item ) {
			$id = (int) $item->id;
			if ( ! $is_source && ! Plugin::can_translate( $object_type, $id ) ) {
				continue;
			}
			if ( $is_source ) {
				$edit = $item->edit_url;
			} else {
				$edit = 'term' === $object_type ? ( current_user_can( 'edit_term', $id ) ? get_edit_term_link( $id ) : '' ) : get_edit_post_link( $id );
			}
			$title = '' === trim( $item->title ) ? __( '(no title)', 'opentranslate' ) : $item->title;
			echo '<tr data-id="' . esc_attr( $id ) . '" data-type="' . esc_attr( $object_type ) . '">';
			if ( $machine ) {
				/* translators: %s: title. */
				echo '<th class="check-column" scope="row"><input type="checkbox" class="ot-pick" value="' . esc_attr( $id ) . '" aria-label="' . esc_attr( sprintf( __( 'Select %s', 'opentranslate' ), $title ) ) . '" /></th>';
			}
			echo '<td class="ot-title">' . ( $edit ? '<a href="' . esc_url( $edit ) . '"><strong>' . esc_html( $title ) . '</strong></a>' : '<strong>' . esc_html( $title ) . '</strong>' );
			if ( 'post' === $object_type && 'publish' !== $item->status ) {
				$status = get_post_status_object( $item->status );
				echo ' <span class="post-state">' . esc_html( $status ? $status->label : $item->status ) . '</span>';
			}
			echo '</td>';
			$summary = $is_source ? array() : Plugin::versions()->summary( $object_type, $id );
			foreach ( $languages as $code => $language ) {
				$state = $is_source ? self::source_state( $item->states[ $code ] ) : self::state( $summary[ $code ] ?? null );
				echo '<td>' . $this->chip( $object_type, $id, $language, $state, true ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in chip().
			}
			echo '</tr>';
		}
		if ( ! $found['items'] ) {
			echo '<tr><td colspan="' . esc_attr( count( $languages ) + 2 ) . '">' . esc_html( $todo ? __( 'Nothing left to do here.', 'opentranslate' ) : __( 'Nothing found.', 'opentranslate' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$links = paginate_links(
			array(
				'base'    => add_query_arg( 'paged', '%#%' ),
				'format'  => '',
				'current' => $page,
				'total'   => max( 1, (int) ceil( $found['total'] / 30 ) ),
			)
		);
		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * Progress of each language for the chosen content type.
	 *
	 * @param array[] $languages Languages.
	 * @param string  $type      Object type.
	 * @param string  $name      Post type or taxonomy.
	 * @param string  $label     Label of the content type.
	 */
	private function print_progress( array $languages, $type, $name, $label ) {
		global $wpdb;
		$versions = Install::table( 'versions' );
		// The index has all that is asked. Left alone, the database chooses the unique key and reads whole texts.
		// phpcs:disable WordPress.DB
		if ( 'term' === $type ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $name ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT v.lang, COUNT(*) n FROM %i v USE INDEX (state) JOIN {$wpdb->term_taxonomy} o ON o.term_id = v.object_id AND o.taxonomy = %s WHERE v.object_type = 'term' AND v.status = 'publish' AND v.pending = 0 GROUP BY v.lang", $versions, $name ), OBJECT_K );
		} else {
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", $name ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT v.lang, COUNT(*) n FROM %i v USE INDEX (state) JOIN {$wpdb->posts} o ON o.ID = v.object_id AND o.post_type = %s AND o.post_status = 'publish' WHERE v.object_type = 'post' AND v.status = 'publish' AND v.pending = 0 GROUP BY v.lang", $versions, $name ), OBJECT_K );
		}
		// phpcs:enable
		$progress = array();
		foreach ( array_keys( $languages ) as $code ) {
			$progress[ $code ] = array(
				'done'  => isset( $rows[ $code ] ) ? (int) $rows[ $code ]->n : 0,
				'total' => $total,
			);
		}
		$this->print_cards( $languages, $progress, $label );
	}

	/**
	 * One card for each language.
	 *
	 * @param array[] $languages Languages.
	 * @param array[] $progress  By language: done and total.
	 * @param string  $label     Label of the content type.
	 */
	private function print_cards( array $languages, array $progress, $label ) {
		echo '<div class="ot-cards">';
		foreach ( $languages as $code => $language ) {
			$done  = $progress[ $code ]['done'];
			$total = $progress[ $code ]['total'];
			echo '<div class="ot-card"><strong>' . ( $language['flag'] ? '<img src="' . esc_url( OPENTRANSLATE_URL . 'assets/svg/' . $language['flag'] . '.svg' ) . '" alt="" /> ' : '' ) . esc_html( $language['name'] ) . '</strong>';
			/* translators: 1: number of translated items, 2: total, 3: content type, for example "Pages". */
			echo '<span>' . esc_html( sprintf( __( '%1$d of %2$d complete (%3$s)', 'opentranslate' ), $done, $total, $label ) ) . '</span>';
			echo '<progress max="' . esc_attr( max( 1, $total ) ) . '" value="' . esc_attr( $done ) . '" aria-label="' . esc_attr( $language['name'] ) . '"></progress></div>';
		}
		echo '</div>';
	}

	/**
	 * Content of another plugin for the overview.
	 *
	 * @param string $key    Source.
	 * @param string $todo   Only what is left to do in this language.
	 * @param string $search Search.
	 * @param int    $page   Page.
	 * @return array items (id, title, edit_url, language, states), total, and notice: a text.
	 */
	private function find_items( $key, $todo, $search, $page ) {
		$found = Plugin::get( 'sources' )->find( $key, $todo, $search, $page );
		if ( is_wp_error( $found ) ) {
			return array(
				'items'  => array(),
				'total'  => 0,
				'notice' => $found->get_error_message(),
			);
		}
		$items = array();
		foreach ( $found['items'] as $item ) {
			$items[] = (object) array(
				'id'       => $item['id'],
				'title'    => $item['title'],
				'edit_url' => $item['edit_url'],
				'language' => $item['language'],
				'states'   => $item['status'],
			);
		}
		return array(
			'items'  => $items,
			'total'  => $found['total'],
			/* translators: %d: number of items. */
			'notice' => $found['partial'] ? sprintf( __( 'Only the first %d items were checked. Use the search to find the others.', 'opentranslate' ), Sources::LIMIT ) : '',
		);
	}

	/**
	 * Posts for the overview.
	 *
	 * @param string $name   Post type.
	 * @param string $todo   Only what is left to do in this language.
	 * @param string $search Search.
	 * @param int    $page   Page.
	 * @return array items (id, title, status) and total.
	 */
	public function find_posts( $name, $todo, $search, $page ) {
		global $wpdb;
		$object   = get_post_type_object( $name );
		$statuses = $object && current_user_can( $object->cap->edit_others_posts ) ? "'publish','future','draft','pending','private'" : "'publish'";
		$where    = $wpdb->prepare( "o.post_type = %s AND o.post_status IN ($statuses)", $name ); // phpcs:ignore WordPress.DB
		if ( '' !== $search ) {
			$where .= $wpdb->prepare( ' AND o.post_title LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
		}
		return $this->find( "{$wpdb->posts} o", 'o.ID', 'o.post_title', 'o.post_status', 'post', $where, $todo, $page );
	}

	/**
	 * Terms for the overview.
	 *
	 * @param string $name   Taxonomy.
	 * @param string $todo   Only what is left to do in this language.
	 * @param string $search Search.
	 * @param int    $page   Page.
	 * @return array items (id, title, status) and total.
	 */
	public function find_terms( $name, $todo, $search, $page ) {
		global $wpdb;
		$where = $wpdb->prepare( 'x.taxonomy = %s', $name );
		if ( '' !== $search ) {
			$where .= $wpdb->prepare( ' AND o.name LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
		}
		return $this->find( "{$wpdb->terms} o JOIN {$wpdb->term_taxonomy} x ON x.term_id = o.term_id", 'o.term_id', 'o.name', "''", 'term', $where, $todo, $page );
	}

	/**
	 * Shared query of the overview. Every argument but the language and page is trusted SQL.
	 *
	 * @param string $from   Tables.
	 * @param string $id     ID column.
	 * @param string $title  Title column.
	 * @param string $status Status column.
	 * @param string $type   Object type.
	 * @param string $where  Conditions.
	 * @param string $todo   Language code or empty.
	 * @param int    $page   Page.
	 * @return array
	 */
	private function find( $from, $id, $title, $status, $type, $where, $todo, $page ) {
		global $wpdb;
		// phpcs:disable WordPress.DB
		if ( '' !== $todo ) {
			$from  .= $wpdb->prepare( " LEFT JOIN %i v USE INDEX (state) ON v.object_type = %s AND v.object_id = $id AND v.lang = %s", Install::table( 'versions' ), $type, $todo );
			$where .= " AND ( v.id IS NULL OR v.status = 'draft' OR v.pending > 0 )";
		}
		return array(
			'total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $from WHERE $where" ),
			'items' => $wpdb->get_results( "SELECT $id AS id, $title AS title, $status AS status FROM $from WHERE $where ORDER BY $id DESC LIMIT 30 OFFSET " . ( ( $page - 1 ) * 30 ) ),
		);
		// phpcs:enable
	}
}
