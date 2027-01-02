<?php
/**
 * Texts that do not belong to a post or term.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Theme and plugin strings, block templates, menus and site options. Strings are collected
 * only when an administrator asks for a scan, never while visitors browse.
 */
class Strings {

	/**
	 * Translations of the current language: domain, context, original => translation.
	 *
	 * @var array|null
	 */
	private $map = null;

	/**
	 * Language the map belongs to.
	 *
	 * @var string
	 */
	private $map_lang = '';

	/**
	 * Whether is_visible() is running.
	 *
	 * @var bool
	 */
	private $is_checking = false;

	/**
	 * Languages whose texts were changed by this request, by site.
	 *
	 * @var array[]
	 */
	private $changed = array();

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action(
			'switch_blog',
			function () {
				$this->map = null;
			}
		);
		if ( Plugin::languages()->is_default() ) {
			return;
		}
		add_filter( 'option_blogname', array( $this, 'filter_option' ) );
		add_filter( 'option_blogdescription', array( $this, 'filter_option' ) );
		add_filter( 'widget_title', array( $this, 'filter_widget' ), 5 );
		add_filter( 'template_include', array( $this, 'filter_template' ), 999 );
		add_filter( 'render_block_core/template-part', array( $this, 'filter_blocks' ), 40 );
		add_filter( 'render_block_core/navigation', array( $this, 'filter_blocks' ), 40 );
		add_filter( 'widget_block_content', array( $this, 'filter_blocks' ), 40 );
		add_filter( 'widget_text', array( $this, 'filter_blocks' ), 5 );

		if ( array_diff( array_keys( $this->load() ), self::special() ) ) {
			add_filter( 'gettext', array( $this, 'filter_gettext' ), 20, 3 );
			add_filter( 'gettext_with_context', array( $this, 'filter_gettext_context' ), 20, 4 );
			add_filter( 'ngettext', array( $this, 'filter_plural' ), 20, 5 );
			add_filter( 'ngettext_with_context', array( $this, 'filter_plural_context' ), 20, 6 );
		}
	}

	/**
	 * Domains that are not gettext domains.
	 *
	 * @return string[]
	 */
	public static function special() {
		return array( 'menu', 'option', 'blocks', 'widget', 'shop' );
	}

	/**
	 * Loads all translations of the current language with one query.
	 *
	 * @return array
	 */
	private function load() {
		$lang = Plugin::languages()->current();
		if ( null === $this->map || $this->map_lang !== $lang ) {
			$this->map_lang = $lang;
			$map            = $this->stored( $lang );
			if ( null === $map ) {
				$map = $this->read( $lang );
				wp_cache_set( $this->cache_key( $lang ), $map, Versions::GROUP, DAY_IN_SECONDS );
			}
			$this->map = $map;
		}
		return array_diff_key( $this->map, array( '#blocks' => 1 ) );
	}

	/**
	 * Name of the finished list of a language in the object cache. It changes with every edit.
	 *
	 * @param string $lang Language code.
	 * @return string
	 */
	private function cache_key( $lang ) {
		return 'strings:' . $lang . ':' . ( ( (array) get_option( 'liberonda_translate_texts', array() ) )[ $lang ] ?? '' );
	}

	/**
	 * The finished list of a language, which costs much less than reading it text by text.
	 *
	 * @param string $lang Language code.
	 * @return array|null Null when there is none, or a text has changed since.
	 */
	private function stored( $lang ) {
		$map = wp_cache_get( $this->cache_key( $lang ), Versions::GROUP );
		if ( is_array( $map ) ) {
			return $map;
		}
		$mark = ( (array) get_option( 'liberonda_translate_texts', array() ) )[ $lang ] ?? '';
		$list = '' === $mark ? null : get_option( 'liberonda_translate_texts_' . $lang );
		return isset( $list['mark'], $list['map'] ) && $list['mark'] === $mark && is_array( $list['map'] ) ? $list['map'] : null;
	}

	/**
	 * Says that the texts of a language have changed. Visitors read the tables until the list is
	 * written again, at the end of this request.
	 *
	 * @param string $lang Language code.
	 */
	private function touch( $lang ) {
		if ( ! $this->changed ) {
			add_action( 'shutdown', array( $this, 'store_all' ) );
		}
		$this->map = null;
		$site      = get_current_blog_id();
		// Every time, because another request may have written it since the last text.
		delete_option( 'liberonda_translate_texts_' . $lang );
		if ( isset( $this->changed[ $site ][ $lang ] ) ) {
			wp_cache_delete( $this->cache_key( $lang ), Versions::GROUP );
			return;
		}
		$this->changed[ $site ][ $lang ] = true;
		$this->mark( $lang );
	}

	/**
	 * Gives a language a new mark: every list made before it is out of date.
	 *
	 * @param string $lang Language code.
	 */
	private function mark( $lang ) {
		$marks          = (array) get_option( 'liberonda_translate_texts', array() );
		$marks[ $lang ] = wp_generate_password( 12, false );
		update_option( 'liberonda_translate_texts', $marks, true );
	}

	/**
	 * Writes the finished lists of the languages that changed. The mark is set before the tables
	 * are read, so a list made while someone else saves is never taken for a current one.
	 */
	public function store() {
		foreach ( array_keys( $this->changed[ get_current_blog_id() ] ?? array() ) as $lang ) {
			$this->mark( $lang );
			$list = array(
				'mark' => get_option( 'liberonda_translate_texts' )[ $lang ],
				'map'  => $this->read( $lang ),
			);
			// Larger ones may not fit in a query. They are read from the tables.
			if ( strlen( maybe_serialize( $list ) ) < 4 * MB_IN_BYTES ) {
				update_option( 'liberonda_translate_texts_' . $lang, $list, false );
			}
		}
		unset( $this->changed[ get_current_blog_id() ] );
	}

	/**
	 * The same for every site of a network that this request has changed.
	 */
	public function store_all() {
		foreach ( array_keys( $this->changed ) as $site ) {
			if ( get_current_blog_id() === $site ) {
				$this->store();
				continue;
			}
			switch_to_blog( $site );
			$this->store();
			restore_current_blog();
		}
	}

	/**
	 * Reads the texts of a language from the tables.
	 *
	 * @param string $lang Language code.
	 * @return array
	 */
	private function read( $lang ) {
		global $wpdb;
		$map  = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.domain, s.context, s.original, t.translation FROM %i t JOIN %i s ON s.id = t.string_id WHERE t.lang = %s', Install::table( 'string_translations' ), Install::table( 'strings' ), $lang ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $row ) {
			$map[ $row->domain ][ $row->context ][ $row->original ] = $row->translation;
			if ( 'blocks' === $row->domain ) {
				$map['#blocks'][ Segmenter::hash( $row->original ) ] = $row->translation;
				// Block attributes such as the label of a link are escaped when they are printed.
				if ( false === strpos( $row->original, '<' ) ) {
					$map['#blocks'] += array( Segmenter::hash( esc_html( $row->original ) ) => esc_html( $row->translation ) );
				}
			}
		}
		return $map;
	}

	/**
	 * Translation of a text, or the text itself.
	 *
	 * @param string $text    Original.
	 * @param string $domain  Domain.
	 * @param string $context Context.
	 * @return string
	 */
	public function get( $text, $domain, $context = '' ) {
		if ( ! is_string( $text ) || '' === $text || Plugin::languages()->is_default() || Plugin::get( 'editing' )->is_raw() || ! $this->is_visible() ) {
			return $text;
		}
		if ( null === $this->map || Plugin::languages()->current() !== $this->map_lang ) {
			$this->load();
		}
		return $this->map[ $domain ][ $context ][ $text ] ?? $text;
	}

	/**
	 * Whether the current user may see the current language. Finding out who the user is can
	 * itself print a text, so nothing is translated meanwhile.
	 *
	 * @return bool
	 */
	private function is_visible() {
		if ( $this->is_checking ) {
			return false;
		}
		$this->is_checking = true;
		$is_visible        = Plugin::languages()->is_visible( Plugin::languages()->current() );
		$this->is_checking = false;
		return $is_visible;
	}

	/**
	 * Whether there is a translation.
	 *
	 * @param string $text    Original.
	 * @param string $domain  Domain.
	 * @param string $context Context.
	 * @return bool
	 */
	private function has( $text, $domain, $context = '' ) {
		if ( null === $this->map || Plugin::languages()->current() !== $this->map_lang ) {
			if ( Plugin::languages()->is_default() ) {
				return false;
			}
			$this->load(); // Another language was read in between.
		}
		// This runs for every text of the page, and most of them are not in the list.
		return isset( $this->map[ $domain ][ $context ][ $text ] ) && ! Plugin::languages()->is_default() && $this->is_visible();
	}

	/**
	 * Gettext.
	 *
	 * @param string $translation Translation.
	 * @param string $text        Original.
	 * @param string $domain      Domain.
	 * @return string
	 */
	public function filter_gettext( $translation, $text, $domain ) {
		return $this->has( $text, $domain ) ? $this->map[ $domain ][''][ $text ] : $translation;
	}

	/**
	 * Gettext with context.
	 *
	 * @param string $translation Translation.
	 * @param string $text        Original.
	 * @param string $context     Context.
	 * @param string $domain      Domain.
	 * @return string
	 */
	public function filter_gettext_context( $translation, $text, $context, $domain ) {
		return $this->has( $text, $domain, $context ) ? $this->map[ $domain ][ $context ][ $text ] : $translation;
	}

	/**
	 * Plural forms.
	 *
	 * @param string $translation Translation.
	 * @param string $single      Singular.
	 * @param string $plural      Plural.
	 * @param int    $number      Number.
	 * @param string $domain      Domain.
	 * @return string
	 */
	public function filter_plural( $translation, $single, $plural, $number, $domain ) {
		$text = 1 === (int) $number ? $single : $plural;
		return $this->has( $text, $domain ) ? $this->map[ $domain ][''][ $text ] : $translation;
	}

	/**
	 * Plural forms with context.
	 *
	 * @param string $translation Translation.
	 * @param string $single      Singular.
	 * @param string $plural      Plural.
	 * @param int    $number      Number.
	 * @param string $context     Context.
	 * @param string $domain      Domain.
	 * @return string
	 */
	public function filter_plural_context( $translation, $single, $plural, $number, $context, $domain ) {
		$text = 1 === (int) $number ? $single : $plural;
		return $this->has( $text, $domain, $context ) ? $this->map[ $domain ][ $context ][ $text ] : $translation;
	}

	/**
	 * Site title and tagline.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public function filter_option( $value ) {
		return Plugin::get( 'frontend' )->is_serving() ? $this->get( $value, 'option' ) : $value;
	}

	/**
	 * Widget titles.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public function filter_widget( $value ) {
		return $this->get( $value, 'widget' );
	}

	/**
	 * Text of the block template about to be rendered.
	 *
	 * @param string $template Template file.
	 * @return string
	 */
	public function filter_template( $template ) {
		global $_wp_current_template_content;
		if ( is_string( $_wp_current_template_content ) ) {
			$_wp_current_template_content = $this->filter_blocks( $_wp_current_template_content ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride, WordPress.NamingConventions.PrefixAllGlobals -- There is no filter for it.
		}
		return $template;
	}

	/**
	 * Text of template parts, navigation and block widgets.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	public function filter_blocks( $html ) {
		if ( ! $this->is_visible() ) {
			return $html;
		}
		$this->load();
		return empty( $this->map['#blocks'] ) ? $html : Segmenter::apply( $html, $this->map['#blocks'] );
	}

	/*
	 * Storage.
	 */

	/**
	 * Adds strings that are not known yet.
	 *
	 * @param array[] $rows Lists of original, domain, context.
	 * @return int Number of new strings.
	 */
	public function add( array $rows ) {
		global $wpdb;
		$added = 0;
		foreach ( array_chunk( $rows, 200 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $row ) {
				$context = mb_substr( (string) ( $row[2] ?? '' ), 0, 190 );
				if ( ! is_string( $row[0] ) || '' === trim( $row[0] ) || ! preg_match( '/\p{L}/u', $row[0] ) ) {
					continue;
				}
				$values[] = $wpdb->prepare( '(%s,%s,%s,%s)', md5( $row[1] . "\0" . $context . "\0" . $row[0] ), $row[1], $context, $row[0] );
			}
			if ( $values ) {
				$added += (int) $wpdb->query( 'INSERT IGNORE INTO ' . Install::table( 'strings' ) . ' (hash,domain,context,original) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
			}
		}
		return $added;
	}

	/**
	 * Saves one translation. An empty text removes it. False when the text cannot be accepted.
	 *
	 * @param int    $id   String ID.
	 * @param string $lang Language code.
	 * @param string $text Translation.
	 * @return bool
	 */
	public function translate( $id, $lang, $text ) {
		global $wpdb;
		$table = Install::table( 'string_translations' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT original, domain FROM %i WHERE id = %d', Install::table( 'strings' ), $id ) ); // phpcs:ignore WordPress.DB
		if ( ! $row || ! Plugin::languages()->get( $lang ) ) {
			return false;
		}
		if ( '' === trim( $text ) ) {
			$wpdb->delete( $table, array( 'string_id' => $id, 'lang' => $lang ) ); // phpcs:ignore WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing
		} else {
			$text = $this->clean( $row->original, $text, $row->domain );
			if ( null === $text ) {
				return false;
			}
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (string_id,lang,translation) VALUES (%d,%s,%s) ON DUPLICATE KEY UPDATE translation = VALUES(translation)', $table, $id, $lang, $text ) ); // phpcs:ignore WordPress.DB
		}
		$this->touch( $lang );
		return true;
	}

	/**
	 * Makes a translation safe for the place where the original is printed, which is unknown:
	 * it can be an attribute or a script as well as normal text.
	 *
	 * @param string $original Original.
	 * @param string $text     Translation.
	 * @param string $domain   Domain.
	 * @return string|null Null when it must be refused.
	 */
	private function clean( $original, $text, $domain ) {
		if ( ! in_array( $domain, self::special(), true ) && ! self::is_printf_safe( $original, $text ) ) {
			return null;
		}
		if ( Linked::is_trusted() ) {
			return $text;
		}
		if ( false !== strpos( $original, '<' ) ) {
			$text = wp_kses_post( $text );
			return Machine::is_faithful( $original, $text ) ? $text : null;
		}
		$text = str_replace( array( '<', '>', '`' ), '', wp_strip_all_tags( $text ) );
		foreach ( array(
			'"'  => '”',
			"'"  => '’',
			'\\' => '',
		) as $char => $safe ) {
			if ( false === strpos( $original, $char ) ) {
				$text = str_replace( $char, $safe, $text );
			}
		}
		return $text;
	}

	/**
	 * Whether sprintf() still works with the translation. A placeholder that the original does
	 * not have, or a lone percent sign, makes it stop the page.
	 *
	 * @param string $original Original.
	 * @param string $text     Translation.
	 * @return bool
	 */
	private static function is_printf_safe( $original, $text ) {
		$find = static function ( $value ) {
			preg_match_all( "/%(?:\\d+\\$)?(?:[-+0]|'.)*\\d*(?:\\.\\d+)?[bcdeEfFgGosuxX]/", str_replace( '%%', '', $value ), $m );
			return $m[0];
		};
		$have = $find( $original );
		$left = array_count_values( $have );
		foreach ( $find( $text ) as $holder ) {
			if ( empty( $left[ $holder ] ) ) {
				return false;
			}
			--$left[ $holder ];
		}
		// "50% off" is printed as it is, while "%s, 50%% off" goes through sprintf().
		return ( ! $have && false === strpos( $original, '%%' ) ) || substr_count( str_replace( '%%', '', $text ), '%' ) === count( $find( $text ) );
	}

	/**
	 * Searches strings.
	 *
	 * @param array $args search, domain, lang (a code, or "all"), missing, page, per_page.
	 * @return array items (with their translations by language), total, pages, domains.
	 */
	public function query( array $args ) {
		global $wpdb;
		$strings      = Install::table( 'strings' );
		$translations = Install::table( 'string_translations' );
		$lang         = (string) $args['lang'];
		$langs        = 'all' === $lang ? array_keys( Plugin::languages()->secondary() ) : array( $lang );
		$langs        = $langs ? $langs : array( '' );
		$in           = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
		$where        = array( '1=1' );
		$values       = array();
		// phpcs:disable WordPress.DB
		if ( ! empty( $args['domain'] ) ) {
			$where[]  = 's.domain = %s';
			$values[] = $args['domain'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[] = "( s.original LIKE %s OR EXISTS ( SELECT 1 FROM $translations t WHERE t.string_id = s.id AND t.lang IN ($in) AND t.translation LIKE %s ) )";
			$values  = array_merge( $values, array( $like ), $langs, array( $like ) );
		}
		if ( ! empty( $args['missing'] ) ) {
			$where[] = "( SELECT COUNT(*) FROM $translations t WHERE t.string_id = s.id AND t.lang IN ($in) ) < %d";
			$values  = array_merge( $values, $langs, array( count( $langs ) ) );
		}
		$per    = max( 1, min( 200, (int) ( $args['per_page'] ?? 50 ) ) );
		$page   = max( 1, (int) ( $args['page'] ?? 1 ) );
		$from   = "FROM $strings s WHERE " . implode( ' AND ', $where );
		$total  = (int) $wpdb->get_var( $values ? $wpdb->prepare( "SELECT COUNT(*) $from", $values ) : "SELECT COUNT(*) $from" );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT s.id, s.domain, s.context, s.original $from ORDER BY s.domain, s.id LIMIT %d OFFSET %d", array_merge( $values, array( $per, ( $page - 1 ) * $per ) ) ) );
		$stored = array();
		if ( $rows ) {
			$ids = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT string_id, lang, translation FROM $translations WHERE string_id IN ($ids) AND lang IN ($in)", $langs ) ) as $row ) {
				$stored[ (int) $row->string_id ][ $row->lang ] = $row->translation;
			}
		}
		// phpcs:enable
		foreach ( $rows as $row ) {
			$row->id           = (int) $row->id;
			$row->translations = (object) ( $stored[ $row->id ] ?? array() );
			$row->translation  = (string) ( $stored[ $row->id ][ $lang ] ?? '' );
		}
		return array(
			'items'   => $rows,
			'total'   => $total,
			'pages'   => (int) ceil( $total / $per ),
			'domains' => $wpdb->get_col( "SELECT DISTINCT domain FROM $strings ORDER BY domain" ), // phpcs:ignore WordPress.DB
		);
	}

	/*
	 * Scan.
	 */

	/**
	 * Places that can be scanned.
	 *
	 * @return string[] Labels by key.
	 */
	public function sources() {
		$list = array( 'site' => __( 'Site title, menus, widgets and block templates', 'liberonda-translate' ) );
		foreach ( array_unique( array( get_stylesheet(), get_template() ) ) as $slug ) {
			$list[ 'theme:' . $slug ] = wp_get_theme( $slug )->get( 'Name' );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $file => $plugin ) {
			if ( is_plugin_active( $file ) && plugin_basename( LIBERONDA_TRANSLATE_FILE ) !== $file ) {
				$list[ 'plugin:' . $file ] = $plugin['Name'];
			}
		}
		/**
		 * Filters the sources offered for a scan.
		 *
		 * @param string[] $list Labels by key.
		 */
		return (array) apply_filters( 'liberonda_translate_string_sources', $list );
	}

	/**
	 * Scans one source.
	 *
	 * @param string $source Key from sources().
	 * @return int|\WP_Error Number of new strings.
	 */
	public function scan( $source ) {
		if ( ! array_key_exists( $source, $this->sources() ) ) {
			return new \WP_Error( 'liberonda_translate_source', __( 'Unknown source.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		wp_raise_memory_limit( 'admin' );
		list( $kind, $name ) = array_pad( explode( ':', $source, 2 ), 2, '' );
		if ( 'site' === $kind ) {
			$rows = $this->scan_site();
		} elseif ( 'theme' === $kind ) {
			$rows = $this->scan_files( get_theme_root( $name ) . '/' . $name );
		} elseif ( 'plugin' === $kind && 0 === validate_plugin( $name ) ) {
			// Files of another plugin are only read. WordPress has no function for the folder of all
			// plugins, and reads it from this constant too. validate_plugin() refuses any name that
			// leaves it or is not an installed plugin.
			$path = WP_PLUGIN_DIR . '/' . $name;
			$rows = $this->scan_files( '.' === dirname( $name ) ? $path : dirname( $path ) );
		} else {
			$rows = array();
		}
		/**
		 * Filters the strings found in a source.
		 *
		 * @param array[] $rows   Lists of original, domain, context.
		 * @param string  $source Source key.
		 */
		return $this->add( (array) apply_filters( 'liberonda_translate_scan', $rows, $source ) );
	}

	/**
	 * Strings kept in the database.
	 *
	 * @return array[]
	 */
	private function scan_site() {
		$rows = array(
			array( get_option( 'blogname' ), 'option' ),
			array( get_option( 'blogdescription' ), 'option' ),
		);
		foreach ( wp_get_nav_menus() as $menu ) {
			foreach ( (array) wp_get_nav_menu_items( $menu ) as $item ) {
				if ( in_array( 'lbt-item', (array) $item->classes, true ) ) {
					continue;
				}
				// Items without their own label follow the title of the page they link to.
				if ( 'custom' === $item->type || '' !== get_post_field( 'post_title', $item->ID, 'raw' ) ) {
					$rows[] = array( $item->title, 'menu' );
				}
				$rows[] = array( (string) $item->attr_title, 'menu' );
				$rows[] = array( (string) $item->description, 'menu' );
			}
		}
		$markup = array();
		if ( function_exists( 'get_block_templates' ) && wp_is_block_theme() ) {
			foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
				foreach ( get_block_templates( array(), $type ) as $template ) {
					$markup[] = $template->content;
				}
			}
			foreach ( get_posts( array( 'post_type' => 'wp_navigation', 'numberposts' => 100 ) ) as $navigation ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
				$markup[] = $navigation->post_content;
			}
		}
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $area => $widgets ) {
			foreach ( in_array( $area, array( 'wp_inactive_widgets', 'array_version' ), true ) ? array() : (array) $widgets as $widget ) {
				if ( preg_match( '/^(.+)-(\d+)$/', $widget, $m ) ) {
					$settings = get_option( 'widget_' . $m[1] );
					$settings = is_array( $settings ) ? ( $settings[ (int) $m[2] ] ?? array() ) : array();
					$rows[]   = array( (string) ( $settings['title'] ?? '' ), 'widget' );
					if ( in_array( $m[1], array( 'block', 'custom_html', 'text' ), true ) ) {
						$markup[] = (string) ( $settings[ 'text' === $m[1] ? 'text' : 'content' ] ?? '' );
					}
				}
			}
		}
		foreach ( $markup as $content ) {
			foreach ( Segmenter::extract( $content ) as $text ) {
				$rows[] = array( $text, 'blocks' );
			}
		}
		return $rows;
	}

	/**
	 * Gettext calls in PHP files.
	 *
	 * @param string $path File or directory.
	 * @return array[]
	 */
	private function scan_files( $path ) {
		$files = array();
		if ( is_file( $path ) ) {
			$files[] = $path;
		} elseif ( is_dir( $path ) ) {
			$filter = new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
				static function ( $file ) {
					return ! $file->isDir() || ! in_array( $file->getFilename(), array( 'vendor', 'node_modules', 'tests', 'test', '.git' ), true );
				}
			);
			foreach ( new \RecursiveIteratorIterator( $filter ) as $file ) {
				if ( 'php' === $file->getExtension() && $file->getSize() < 2 * MB_IN_BYTES ) {
					$files[] = $file->getPathname();
				}
			}
		}
		$rows = array();
		foreach ( $files as $file ) {
			foreach ( self::parse_php( (string) file_get_contents( $file ) ) as $row ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local file.
				$rows[ md5( implode( "\0", $row ) ) ] = $row;
			}
		}
		return array_values( $rows );
	}

	/**
	 * Finds gettext calls in PHP code.
	 *
	 * @param string $code Code.
	 * @return array[] Lists of original, domain, context.
	 */
	public static function parse_php( $code ) {
		if ( ! preg_match( '/_(?:[_enx]|nx|ex|n_noop|nx_noop)\s*\(/', $code ) ) {
			return array(); // Most files have none: reading their tokens would be slow.
		}
		// Argument positions: texts, context, domain.
		$functions = array(
			'__'         => array( array( 0 ), null, 1 ),
			'_e'         => array( array( 0 ), null, 1 ),
			'esc_html__' => array( array( 0 ), null, 1 ),
			'esc_html_e' => array( array( 0 ), null, 1 ),
			'esc_attr__' => array( array( 0 ), null, 1 ),
			'esc_attr_e' => array( array( 0 ), null, 1 ),
			'_x'         => array( array( 0 ), 1, 2 ),
			'_ex'        => array( array( 0 ), 1, 2 ),
			'esc_html_x' => array( array( 0 ), 1, 2 ),
			'esc_attr_x' => array( array( 0 ), 1, 2 ),
			'_n'         => array( array( 0, 1 ), null, 3 ),
			'_nx'        => array( array( 0, 1 ), 3, 4 ),
			'_n_noop'    => array( array( 0, 1 ), null, 2 ),
			'_nx_noop'   => array( array( 0, 1 ), 2, 3 ),
		);
		$tokens    = array_values(
			array_filter(
				token_get_all( $code ),
				static function ( $token ) {
					return ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
				}
			)
		);
		$rows      = array();
		$count     = count( $tokens );
		for ( $i = 0; $i < $count - 2; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || '(' !== $tokens[ $i + 1 ] || ! isset( $functions[ ltrim( $tokens[ $i ][1], '\\' ) ] ) ) {
				continue;
			}
			$spec  = $functions[ ltrim( $tokens[ $i ][1], '\\' ) ];
			$args  = array( array() );
			$depth = 1;
			for ( $j = $i + 2; $j < $count && $depth > 0; $j++ ) {
				// Brackets inside an interpolated string are text, except those around a variable.
				$is_text = is_array( $tokens[ $j ] ) && ! in_array( $tokens[ $j ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true );
				$text    = is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];
				if ( $is_text ) {
					$text = '';
				}
				if ( in_array( $text, array( '(', '[', '{', '${' ), true ) ) {
					++$depth;
				} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
					--$depth;
				}
				if ( 1 === $depth && ',' === $text ) {
					$args[] = array();
				} elseif ( $depth > 0 ) {
					$args[ count( $args ) - 1 ][] = $tokens[ $j ];
				}
			}
			$value  = static function ( $index ) use ( $args ) {
				$arg = null === $index ? array() : ( $args[ $index ] ?? array() );
				if ( 1 !== count( $arg ) || ! is_array( $arg[0] ) || T_CONSTANT_ENCAPSED_STRING !== $arg[0][0] ) {
					return null;
				}
				$raw = $arg[0][1];
				return "'" === $raw[0] ? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $raw, 1, -1 ) ) : stripcslashes( substr( $raw, 1, -1 ) );
			};
			$domain = $value( $spec[2] );
			foreach ( $spec[0] as $index ) {
				$original = $value( $index );
				if ( null !== $original && null !== $domain && ( null === $spec[1] || null !== $value( $spec[1] ) ) ) {
					$rows[] = array( $original, $domain, (string) $value( $spec[1] ) );
				}
			}
		}
		return $rows;
	}
}
