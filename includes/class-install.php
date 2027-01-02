<?php
/**
 * Database schema, activation and removal.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Install.
 */
class Install {

	const TABLES = array( 'versions', 'meta', 'history', 'memory', 'strings', 'string_translations' );

	/**
	 * Full table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'liberonda_translate_' . $name;
	}

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Whether the plugin is activated on a whole network.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 500,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				self::upgrade();
				restore_current_blog();
			}
			return;
		}
		self::upgrade();
	}

	/**
	 * Upgrades the schema when the stored version is old. Costs one autoloaded option read.
	 */
	public static function maybe_upgrade() {
		add_filter( 'wpmu_drop_tables', array( __CLASS__, 'filter_drop_tables' ) );
		add_action( 'wp_initialize_site', array( __CLASS__, 'prepare_site' ), 100 );
		if ( LIBERONDA_TRANSLATE_DB_VERSION !== get_option( 'liberonda_translate_db_version' ) ) {
			self::upgrade();
		}
	}

	/**
	 * Creates or updates tables, the role and the first language.
	 */
	public static function upgrade() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		$t       = array();
		foreach ( self::TABLES as $name ) {
			$t[ $name ] = self::table( $name );
		}

		dbDelta(
			array(
				"CREATE TABLE {$t['versions']} (
  id bigint(20) unsigned NOT NULL auto_increment,
  object_type varchar(10) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  lang varchar(20) NOT NULL,
  status varchar(10) NOT NULL default 'draft',
  mode varchar(10) NOT NULL default 'free',
  title text NOT NULL,
  content longtext NOT NULL,
  excerpt text NOT NULL,
  slug varchar(200) NOT NULL default '',
  segments longtext NOT NULL,
  source_hash char(32) NOT NULL default '',
  pending int(10) unsigned NOT NULL default 0,
  updated_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL default 0,
  PRIMARY KEY  (id),
  UNIQUE KEY object_lang (object_type,object_id,lang),
  KEY slug (lang,object_type,slug(100)),
  KEY state (object_type,object_id,lang,status,pending)
) $collate;",
				"CREATE TABLE {$t['meta']} (
  id bigint(20) unsigned NOT NULL auto_increment,
  object_type varchar(10) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  lang varchar(20) NOT NULL,
  meta_key varchar(191) NOT NULL,
  meta_value longtext NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY object_meta (object_type,object_id,lang,meta_key)
) $collate;",
				"CREATE TABLE {$t['history']} (
  id bigint(20) unsigned NOT NULL auto_increment,
  object_type varchar(10) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  lang varchar(20) NOT NULL,
  data longtext NOT NULL,
  created_at datetime NOT NULL,
  created_by bigint(20) unsigned NOT NULL default 0,
  PRIMARY KEY  (id),
  KEY object_lang (object_type,object_id,lang)
) $collate;",
				"CREATE TABLE {$t['memory']} (
  id bigint(20) unsigned NOT NULL auto_increment,
  lang varchar(20) NOT NULL,
  hash char(32) NOT NULL,
  source longtext NOT NULL,
  target longtext NOT NULL,
  machine tinyint(1) NOT NULL default 0,
  PRIMARY KEY  (id),
  UNIQUE KEY lang_hash (lang,hash)
) $collate;",
				"CREATE TABLE {$t['strings']} (
  id bigint(20) unsigned NOT NULL auto_increment,
  hash char(32) NOT NULL,
  domain varchar(100) NOT NULL default '',
  context varchar(191) NOT NULL default '',
  original longtext NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY hash (hash),
  KEY domain (domain)
) $collate;",
				"CREATE TABLE {$t['string_translations']} (
  id bigint(20) unsigned NOT NULL auto_increment,
  string_id bigint(20) unsigned NOT NULL,
  lang varchar(20) NOT NULL,
  translation longtext NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY string_lang (string_id,lang),
  KEY lang (lang)
) $collate;",
			)
		);

		if ( ! get_role( 'liberonda_translate_translator' ) ) {
			add_role(
				'liberonda_translate_translator',
				'Translator',
				array(
					'read'                          => true,
					'liberonda_translate_translate' => true,
				)
			);
		}
		foreach ( array( 'administrator', 'editor' ) as $name ) {
			$role = get_role( $name );
			if ( $role ) {
				$role->add_cap( 'liberonda_translate_translate' );
			}
		}

		// Options that do not exist cost a query on every page.
		add_option( 'liberonda_translate_settings', array() );
		add_option( 'liberonda_translate_texts', array() );
		if ( false === get_option( 'liberonda_translate_languages' ) ) {
			$locale = get_option( 'WPLANG' );
			$locale = $locale ? $locale : 'en_US';
			update_option( 'liberonda_translate_languages', array( Languages::from_locale( $locale ) ) );
		}
		update_option( 'liberonda_translate_db_version', LIBERONDA_TRANSLATE_DB_VERSION );
	}

	/**
	 * Prepares a new site of a network, so that its first visitor does not have to.
	 *
	 * @param \WP_Site $site New site.
	 */
	public static function prepare_site( $site ) {
		if ( ! isset( get_site_option( 'active_sitewide_plugins', array() )[ plugin_basename( LIBERONDA_TRANSLATE_FILE ) ] ) ) {
			return;
		}
		switch_to_blog( $site->blog_id );
		self::upgrade();
		restore_current_blog();
	}

	/**
	 * Deletes the tables of a network site together with it. Runs while that site is current.
	 *
	 * @param string[] $tables Tables.
	 * @return string[]
	 */
	public static function filter_drop_tables( $tables ) {
		return array_merge( $tables, array_map( array( __CLASS__, 'table' ), self::TABLES ) );
	}

	/**
	 * Uninstall for one site.
	 */
	public static function uninstall() {
		global $wpdb;
		// Keys are never left behind.
		delete_option( 'liberonda_translate_credentials' );
		$settings = (array) get_option( 'liberonda_translate_settings', array() );
		if ( empty( $settings['delete_data'] ) ) {
			return;
		}
		foreach ( self::TABLES as $name ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $name ) ) ); // phpcs:ignore WordPress.DB
		}
		foreach ( array( 'languages', 'settings', 'db_version', 'credentials', 'texts', 'memory_language', 'memory_lock' ) as $option ) {
			delete_option( 'liberonda_translate_' . $option );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'liberonda_translate_texts_' ) . '%' ) ); // phpcs:ignore WordPress.DB
		$like = $wpdb->esc_like( 'transient_liberonda_translate_' ) . '%';
		$time = $wpdb->esc_like( 'transient_timeout_liberonda_translate_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '\_' . $like, '\_' . $time ) ); // phpcs:ignore WordPress.DB
		remove_role( 'liberonda_translate_translator' );
		foreach ( array( 'administrator', 'editor' ) as $name ) {
			$role = get_role( $name );
			if ( $role ) {
				$role->remove_cap( 'liberonda_translate_translate' );
			}
		}
	}
}
