<?php
/**
 * Service container and boot sequence.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin.
 */
final class Plugin {

	/**
	 * Modules by key.
	 *
	 * @var object[]
	 */
	private static $modules = array();

	/**
	 * Settings with their defaults, null when they must be read again.
	 *
	 * @var array|null
	 */
	private static $settings = null;

	/**
	 * Boots the plugin.
	 */
	public static function boot() {
		if ( self::$modules ) {
			return;
		}
		Install::maybe_upgrade();

		// Settings are read hundreds of times on a page.
		$reset = static function () {
			self::$settings = null;
		};
		foreach ( array( 'add_option_liberonda_translate_settings', 'update_option_liberonda_translate_settings', 'delete_option_liberonda_translate_settings', 'switch_blog' ) as $hook ) {
			add_action( $hook, $reset, 0 );
		}

		$classes = array(
			'languages' => Languages::class,
			'versions'  => Versions::class,
			'memory'    => Memory::class,
			'sources'   => Sources::class,
			'urls'      => Urls::class,
			'router'    => Router::class,
			'links'     => Links::class,
			'strings'   => Strings::class,
			'frontend'  => Frontend::class,
			'seo'       => Seo::class,
			'editing'   => Editing::class,
			'linked'    => Linked::class,
			'machine'   => Machine::class,
			'switcher'  => Switcher::class,
			'rest'      => Rest_Api::class,
			'abilities' => Abilities::class,
			'compat'    => Compat::class,
		);
		if ( is_admin() ) {
			$classes['admin'] = Admin::class;
		}
		foreach ( $classes as $key => $class_name ) {
			self::$modules[ $key ] = new $class_name();
		}
		foreach ( self::$modules as $module ) {
			if ( method_exists( $module, 'hooks' ) ) {
				$module->hooks();
			}
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'liberonda-translate', Cli::class );
		}

		/**
		 * Fires when every Liberonda Translate module is ready.
		 */
		do_action( 'liberonda_translate_loaded' );
	}

	/**
	 * Returns a module.
	 *
	 * @param string $key Module key.
	 * @return object|null
	 */
	public static function get( $key ) {
		return self::$modules[ $key ] ?? null;
	}

	/**
	 * Languages module.
	 *
	 * @return Languages
	 */
	public static function languages() {
		return self::$modules['languages'];
	}

	/**
	 * Versions module.
	 *
	 * @return Versions
	 */
	public static function versions() {
		return self::$modules['versions'];
	}

	/**
	 * Reads a setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function setting( $key ) {
		if ( null === self::$settings ) {
			self::$settings = wp_parse_args( (array) get_option( 'liberonda_translate_settings', array() ), self::defaults() );
		}
		return self::$settings[ $key ] ?? null;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'url_mode'         => 'prefix',
			'prefix_default'   => false,
			'untranslated'     => 'original',
			'suggest_language' => false,
			'localize_links'   => true,
			'post_types'       => array(),
			'taxonomies'       => array(),
			'meta_keys'        => '',
			'machine_provider' => '',
			'machine_status'   => 'draft',
			'machine_notes'    => '',
			'delete_data'      => false,
		);
	}

	/**
	 * Post types that can be translated.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = array_filter( (array) self::setting( 'post_types' ) );
		if ( ! $types ) {
			$types = array_values( get_post_types( array( 'public' => true ) ) );
			$types = array_diff( $types, array( 'attachment', 'elementor_library', 'e-landing-page' ) );
			if ( post_type_exists( 'wp_block' ) ) {
				$types[] = 'wp_block';
			}
		}
		/**
		 * Filters the translatable post types.
		 *
		 * @param string[] $types Post type names.
		 */
		return array_values( (array) apply_filters( 'liberonda_translate_post_types', $types ) );
	}

	/**
	 * Taxonomies that can be translated.
	 *
	 * @return string[]
	 */
	public static function taxonomies() {
		$list = array_filter( (array) self::setting( 'taxonomies' ) );
		if ( ! $list ) {
			$list = array_diff( array_values( get_taxonomies( array( 'public' => true ) ) ), array( 'post_format' ) );
			foreach ( get_taxonomies() as $taxonomy ) {
				if ( 0 === strpos( $taxonomy, 'pa_' ) && ! in_array( $taxonomy, $list, true ) ) {
					$list[] = $taxonomy;
				}
			}
		}
		/**
		 * Filters the translatable taxonomies.
		 *
		 * @param string[] $list Taxonomy names.
		 */
		return array_values( (array) apply_filters( 'liberonda_translate_taxonomies', $list ) );
	}

	/**
	 * Whether the current user may translate an object.
	 *
	 * @param string $type "post", "term" or the key of a source.
	 * @param int    $id   Object ID.
	 * @return bool
	 */
	public static function can_translate( $type, $id ) {
		if ( 'post' !== $type && 'term' !== $type ) {
			return self::get( 'sources' )->can( $type, (int) $id );
		}
		if ( 'term' === $type ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, self::taxonomies(), true ) ) {
				return false;
			}
			return current_user_can( 'edit_term', $id ) || current_user_can( 'liberonda_translate_translate' );
		}
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return false;
		}
		if ( current_user_can( 'edit_post', $id ) ) {
			return true;
		}
		// Translators work on public content without being able to edit the original.
		return current_user_can( 'liberonda_translate_translate' ) && 'publish' === $post->post_status && '' === $post->post_password;
	}

	/**
	 * Whether the current user may show a version to visitors. People whose own posts need a
	 * review, such as contributors, can only prepare drafts.
	 *
	 * @param string $type "post" or "term".
	 * @param int    $id   Object ID.
	 * @return bool
	 */
	public static function can_publish( $type, $id ) {
		return current_user_can( 'liberonda_translate_translate' ) || current_user_can( 'post' === $type ? 'publish_post' : 'edit_term', $id );
	}
}
