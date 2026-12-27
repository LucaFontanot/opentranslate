<?php
/**
 * Replaces the earlier plugin, WP OpenTranslate, without any work for the owner.
 *
 * @package OpenTranslate
 */

namespace OpenTranslate;

defined( 'ABSPATH' ) || exit;

/**
 * Activation turns the earlier plugin off and leaves a state in an option. The import runs in
 * later requests, where the old code is no longer loaded, in steps that fit in the time limit.
 * It runs twice: the second pass must find nothing left to import. Only then are the files of
 * the earlier plugin deleted. Its tables stay as a copy of the data.
 */
class Migration {

	const OPTION = 'opentranslate_migration';
	const LOCK   = 'opentranslate_migration_lock';
	const EVENT  = 'opentranslate_migrate';

	/**
	 * Seconds of work in one request.
	 */
	const BUDGET = 10;

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action( self::EVENT, array( $this, 'run' ) );
		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'on_screen' ) );
			add_action( 'admin_notices', array( $this, 'notice' ) );
		}
	}

	/**
	 * Prepares the migration. Runs on activation, only when nothing was translated here yet.
	 * On a network, where sites share the files of plugins, the import is started by hand.
	 */
	public static function start() {
		global $wpdb;
		if ( is_multisite() || false !== get_option( self::OPTION ) || 1 !== count( (array) get_option( Languages::OPTION ) ) ) {
			return;
		}
		if ( ! ( new Import\Legacy() )->is_available() || $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', Install::table( 'versions' ) ) ) ) { // phpcs:ignore WordPress.DB
			return;
		}
		$old = self::old_plugin();
		if ( $old ) {
			deactivate_plugins( $old );
		}
		add_option( self::OPTION, self::state(), '', false );
		wp_schedule_single_event( time(), self::EVENT );
	}

	/**
	 * State of a migration that begins.
	 *
	 * @return array status (import, check, remove, done, failed), offset, counts, notes, errors, removed.
	 */
	private static function state() {
		return array(
			'status'  => 'import',
			'offset'  => 0,
			'counts'  => array(),
			'notes'   => array(),
			'errors'  => false,
			'removed' => false,
		);
	}

	/**
	 * Main file of the earlier plugin, relative to the folder of plugins.
	 *
	 * @return string Empty when it is not installed.
	 */
	private static function old_plugin() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( get_plugins() as $file => $data ) {
			if ( 'wp-opentranslate.php' === basename( $file ) && 'wp-opentranslate' === $data['TextDomain'] ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * Continues the migration on the list of plugins and on the screens of this plugin.
	 */
	public function on_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification -- An action of WordPress is left alone.
		if ( ! $this->is_our_screen() || isset( $_REQUEST['action'] ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$this->run();
		$state = get_option( self::OPTION );
		if ( is_array( $state ) && 'remove' === $state['status'] ) {
			if ( current_user_can( 'install_languages' ) ) {
				Plugin::languages()->install_packs();
			}
			$state['removed'] = $this->remove_old();
			$state['status']  = 'done';
			update_option( self::OPTION, $state, false );
		}
	}

	/**
	 * Whether this request shows the list of plugins or a screen of this plugin.
	 *
	 * @return bool
	 */
	private function is_our_screen() {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification -- Only looks at the address.
		return ! wp_doing_ajax() && ( 'plugins.php' === $pagenow || ( 'admin.php' === $pagenow && 0 === strpos( sanitize_key( $_GET['page'] ?? '' ), 'opentranslate' ) ) );
	}

	/**
	 * Imports for some seconds and keeps the position reached.
	 */
	public function run() {
		$state = get_option( self::OPTION );
		// While the earlier plugin is loaded, it changes what is read.
		if ( ! is_array( $state ) || ! in_array( $state['status'], array( 'import', 'check' ), true ) || defined( 'WPOT_VERSION' ) || ! $this->lock() ) {
			return;
		}
		// Another request may have moved on before the lock was taken.
		wp_cache_delete( self::OPTION, 'options' );
		$state = get_option( self::OPTION );
		$end   = time() + self::BUDGET;
		while ( in_array( $state['status'], array( 'import', 'check' ), true ) && time() < $end ) {
			$state = $this->step( $state );
			update_option( self::OPTION, $state, false );
		}
		delete_option( self::LOCK );
		if ( in_array( $state['status'], array( 'import', 'check' ), true ) && ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time(), self::EVENT );
		}
	}

	/**
	 * Takes the lock, so that two requests do not import at the same time.
	 *
	 * @return bool
	 */
	private function lock() {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		// The request that held it was interrupted.
		if ( (int) get_option( self::LOCK ) < time() - 5 * MINUTE_IN_SECONDS ) {
			return update_option( self::LOCK, time(), false );
		}
		return false;
	}

	/**
	 * One step of the import or of the check.
	 *
	 * @param array $state State.
	 * @return array New state.
	 */
	private function step( array $state ) {
		$step = Importer::run( 'legacy', $state['offset'], false );
		if ( is_wp_error( $step ) ) {
			$step = array(
				'done'   => true,
				'next'   => 0,
				'counts' => array( 'errors' => 1 ),
				'notes'  => array( $step->get_error_message() ),
			);
		}
		$checking = 'check' === $state['status'];
		$written  = array_sum( array_intersect_key( $step['counts'], array_flip( array( 'posts', 'terms', 'strings', 'seo' ) ) ) );
		if ( ! empty( $step['counts']['errors'] ) || ( $checking && $written ) ) {
			// The rest is imported all the same, but the earlier plugin will not be deleted.
			$state['errors'] = true;
			$state['notes']  = $step['notes'];
		}
		if ( ! $checking ) {
			foreach ( $step['counts'] as $key => $count ) {
				$state['counts'][ $key ] = ( $state['counts'][ $key ] ?? 0 ) + $count;
			}
		}
		$state['offset'] = $step['done'] ? 0 : $step['next'];
		if ( $step['done'] && ! $checking ) {
			$state['status'] = 'check';
		} elseif ( $step['done'] ) {
			$this->keep_site_as_it_was();
			$state['status'] = $state['errors'] ? 'failed' : 'remove';
		}
		return $state;
	}

	/**
	 * Takes over what is not a translation: visible languages, form of the addresses, widgets.
	 */
	private function keep_site_as_it_was() {
		global $wpdb;
		$languages = Plugin::languages();
		$active    = $wpdb->get_col( $wpdb->prepare( "SELECT code FROM %i WHERE status = 'active'", $wpdb->prefix . 'wpot_languages' ) ); // phpcs:ignore WordPress.DB
		$active    = array_map( array( Languages::class, 'sanitize_code' ), $active );
		$subdomain = 'subdomain' === get_option( 'wpot_url_mode' );
		$host      = (string) wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST );
		$list      = $languages->all();
		foreach ( $list as $code => $language ) {
			$list[ $code ]['live'] = in_array( $code, $active, true );
			if ( $subdomain && $code !== $languages->default_code() ) {
				$list[ $code ]['domain'] = $code . '.' . $host;
			}
		}
		$languages->save( array_values( $list ) );

		$settings                   = (array) get_option( 'opentranslate_settings', array() );
		$settings['url_mode']       = $subdomain ? 'domain' : 'prefix';
		$settings['prefix_default'] = ! $subdomain && ! get_option( 'wpot_hide_default_prefix', 1 );
		update_option( 'opentranslate_settings', $settings );

		$this->convert_widgets();
		// The earlier plugin had added its own rules. WordPress writes them again when they are missing.
		delete_option( 'rewrite_rules' );
	}

	/**
	 * Turns the widgets of the earlier plugin into block widgets that show the switcher.
	 */
	private function convert_widgets() {
		$old = array_filter( (array) get_option( 'widget_wpot_language_switcher', array() ), 'is_array' );
		if ( ! $old ) {
			return;
		}
		$sidebars = (array) get_option( 'sidebars_widgets', array() );
		$blocks   = (array) get_option( 'widget_block', array() );
		$next     = max( array_merge( array( 1 ), array_filter( array_keys( $blocks ), 'is_int' ) ) ) + 1;
		foreach ( $sidebars as $sidebar => $widgets ) {
			foreach ( is_array( $widgets ) ? $widgets : array() as $i => $id ) {
				$number = (int) substr( (string) strrchr( $id, '-' ), 1 );
				if ( "wpot_language_switcher-$number" !== $id || ! isset( $old[ $number ] ) ) {
					continue;
				}
				$args  = Switcher::old_arguments( $old[ $number ] );
				$title = (string) ( $old[ $number ]['title'] ?? '' );
				$html  = '' === $title ? '' : "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $title ) . "</h2>\n<!-- /wp:heading -->\n\n";
				$html .= sprintf( "<!-- wp:shortcode -->\n[opentranslate_switcher style=\"%s\" flags=\"%s\" names=\"%s\"]\n<!-- /wp:shortcode -->", $args['style'], $args['flags'], $args['names'] );

				$blocks[ $next ]            = array( 'content' => $html );
				$sidebars[ $sidebar ][ $i ] = 'block-' . $next;
				++$next;
			}
		}
		$blocks['_multiwidget'] = 1;
		update_option( 'widget_block', $blocks );
		update_option( 'sidebars_widgets', $sidebars );
	}

	/**
	 * Deletes the files of the earlier plugin. Its own uninstall.php goes first: WordPress would
	 * run it, and it deletes the tables with the translations.
	 *
	 * @return bool Whether no copy of the plugin is left.
	 */
	private function remove_old() {
		global $wp_filesystem;
		$file = self::old_plugin();
		if ( ! $file ) {
			return true;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$dir = WP_PLUGIN_DIR . '/' . dirname( $file );
		// A link or a repository is a working copy, not an installed plugin.
		if ( '.' === dirname( $file ) || is_link( $dir ) || file_exists( $dir . '/.git' ) || realpath( $dir ) === realpath( OPENTRANSLATE_PATH ) ) {
			return false;
		}
		if ( is_plugin_active( $file ) || ! current_user_can( 'delete_plugins' ) || 'direct' !== get_filesystem_method( array(), WP_PLUGIN_DIR ) || ! WP_Filesystem() ) {
			return false;
		}
		if ( file_exists( $dir . '/uninstall.php' ) ) {
			$wp_filesystem->delete( $dir . '/uninstall.php' );
			clearstatcache();
		}
		if ( is_uninstallable_plugin( $file ) ) {
			return false;
		}
		$deleted = true === delete_plugins( array( $file ) );
		// The list was read before, and WordPress would still show the plugin on this page.
		wp_clean_plugins_cache( false );
		return $deleted;
	}

	/**
	 * Tells how the migration goes. The result is shown once.
	 */
	public function notice() {
		if ( ! $this->is_our_screen() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) || 'closed' === $state['status'] ) {
			return;
		}
		if ( 'failed' === $state['status'] ) {
			$text = __( 'The translations of WP OpenTranslate could not all be imported. Nothing of that plugin was deleted. Try again from Translations > Settings > Import.', 'opentranslate' );
			echo '<div class="notice notice-error"><p>' . esc_html( trim( $text . ' ' . implode( ' ', $state['notes'] ) ) ) . '</p></div>';
		} elseif ( 'done' === $state['status'] ) {
			$counts = wp_parse_args( $state['counts'], array_fill_keys( array( 'posts', 'terms', 'strings' ), 0 ) );
			/* translators: 1: number of pages and posts, 2: number of categories and tags, 3: number of site texts. */
			$text  = sprintf( __( 'The translations of WP OpenTranslate were imported. Pages and posts: %1$s. Categories and tags: %2$s. Site texts: %3$s.', 'opentranslate' ), number_format_i18n( $counts['posts'] ), number_format_i18n( $counts['terms'] ), number_format_i18n( $counts['strings'] ) );
			$text .= ' ' . ( $state['removed'] ? __( 'The earlier plugin was removed. A copy of its data stays in the database.', 'opentranslate' ) : __( 'The earlier plugin is turned off but could not be removed. You can delete it from this site.', 'opentranslate' ) );
			if ( array_filter( (array) get_option( 'wpot_menu_language_map', array() ) ) ) {
				$text .= ' ' . __( 'It used a separate menu for each language. Now one menu serves them all: check its labels in Translations > Site texts.', 'opentranslate' );
			}
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		} else {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'OpenTranslate is importing the translations of WP OpenTranslate. This page reloads until it is finished.', 'opentranslate' ) . '</p></div>';
			wp_print_inline_script_tag( 'setTimeout( function () { location.reload(); }, 2000 );' );
			return;
		}
		$state['status'] = 'closed';
		update_option( self::OPTION, $state, false );
	}
}
