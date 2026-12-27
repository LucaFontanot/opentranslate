<?php
// phpcs:ignoreFile -- Test code.
use OpenTranslate\Install;
use OpenTranslate\Languages;
use OpenTranslate\Migration;
use OpenTranslate\Plugin;
if ( is_multisite() ) { WP_CLI::log( 'migration      skipped on a network' ); return; }
( static function () {
global $wpdb, $pagenow;
$x = $wpdb->prefix; $v = Plugin::versions(); $m = Plugin::get( 'migration' );
$keep = array(); foreach ( array( 'opentranslate_languages', 'opentranslate_settings', 'widget_block', 'sidebars_widgets' ) as $o ) { $keep[ $o ] = get_option( $o ); }
$rows = $wpdb->get_results( "SELECT * FROM {$x}opentranslate_versions", ARRAY_A );
$dir  = WP_PLUGIN_DIR . '/wp-opentranslate';
$tables = array( 'languages', 'content', 'slugs', 'strings', 'translations' );
$clean = static function () use ( $wpdb, $x, $tables, $dir ) {
	foreach ( $tables as $t ) { $wpdb->query( "DROP TABLE IF EXISTS {$x}wpot_$t" ); }
	foreach ( array( Migration::OPTION, Migration::LOCK, 'wpot_url_mode', 'wpot_hide_default_prefix', 'widget_wpot_language_switcher', 'ot_test_old_uninstall' ) as $o ) { delete_option( $o ); }
	wp_clear_scheduled_hook( Migration::EVENT );
	foreach ( array( 'uninstall.php', 'wp-opentranslate.php', '.git' ) as $f ) { if ( file_exists( "$dir/$f" ) ) { unlink( "$dir/$f" ); } }
	if ( is_dir( $dir ) ) { rmdir( $dir ); }
	wp_cache_delete( 'plugins', 'plugins' );
};
$fresh = static function () use ( $wpdb, $x, $clean, $dir ) {
	$clean();
	$wpdb->query( "DELETE FROM {$x}opentranslate_versions" );
	wp_cache_flush_runtime();
	Plugin::languages()->save( array( Languages::from_locale( 'en_US' ) ) );
	$wpdb->query( "CREATE TABLE {$x}wpot_languages (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, code varchar(10), locale varchar(15), name varchar(60), is_default tinyint DEFAULT 0, is_rtl tinyint DEFAULT 0, sort_order int DEFAULT 0, status varchar(10) DEFAULT 'active')" );
	$wpdb->query( "CREATE TABLE {$x}wpot_content (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, object_id bigint unsigned, language_id int unsigned, title text, content longtext, excerpt text)" );
	$wpdb->query( "INSERT INTO {$x}wpot_languages (id,code,locale,name,is_default,status) VALUES (1,'en','en_US','English',1,'active'),(2,'it','it_IT','Italiano',0,'active'),(3,'de','de_DE','Deutsch',0,'draft')" );
	mkdir( $dir );
	file_put_contents( "$dir/wp-opentranslate.php", "<?php\n/**\n * Plugin Name: WP OpenTranslate\n * Text Domain: wp-opentranslate\n */\n" );
	file_put_contents( "$dir/uninstall.php", '<?php update_option( "ot_test_old_uninstall", 1 );' );
	wp_cache_delete( 'plugins', 'plugins' );
};
$state = static function () { return get_option( Migration::OPTION ); };
$show  = static function () use ( $m ) { ob_start(); $m->notice(); return ob_get_clean(); };

$ids = array();
foreach ( range( 1, 120 ) as $i ) { $ids[] = OT_Test::post( array( 'post_title' => "Old $i", 'post_content' => 'Text' ) ); }
$pagenow = 'plugins.php';

$fresh();
foreach ( $ids as $i => $id ) { $wpdb->insert( "{$x}wpot_content", array( 'object_id' => $id, 'language_id' => 2, 'title' => "Vecchio $i", 'content' => 'Testo' ) ); }
update_option( 'wpot_hide_default_prefix', 0 );
update_option( 'widget_wpot_language_switcher', array( 3 => array( 'title' => 'Lingue', 'display' => 'dropdown', 'show_flags' => '1', 'show_names' => '0' ), '_multiwidget' => 1 ) );
update_option( 'sidebars_widgets', array( 'wp_inactive_widgets' => array(), 'sidebar-1' => array( 'search-2', 'wpot_language_switcher-3' ), 'array_version' => 3 ) );
activate_plugin( 'wp-opentranslate/wp-opentranslate.php' );
Migration::start();
OT_Test::ok( ! is_plugin_active( 'wp-opentranslate/wp-opentranslate.php' ), 'the earlier plugin is turned off' );
OT_Test::same( 'import', $state()['status'], 'migration prepared' );
OT_Test::ok( wp_next_scheduled( Migration::EVENT ), 'migration scheduled' );

add_option( Migration::LOCK, time(), '', false );
$m->run();
OT_Test::same( 'import', $state()['status'], 'two requests do not import together' );
delete_option( Migration::LOCK );
wp_set_current_user( 0 );
$m->on_screen();
OT_Test::same( 'import', $state()['status'], 'a visitor does not start it from a screen' );
$m->run(); // As the scheduled task does.
OT_Test::same( array( 'remove', 120, 2 ), array( $state()['status'], $state()['counts']['posts'], $state()['counts']['languages'] ), 'everything is imported and checked' );
OT_Test::ok( file_exists( "$dir/wp-opentranslate.php" ), 'the scheduled task deletes no plugin' );
wp_set_current_user( 1 );
$m->on_screen();
OT_Test::same( array( 'done', true ), array( $state()['status'], $state()['removed'] ), 'the earlier plugin is removed' );
OT_Test::ok( ! file_exists( $dir ), 'its files are deleted' );
OT_Test::ok( ! isset( get_plugins()['wp-opentranslate/wp-opentranslate.php'] ), 'the list of plugins does not show it any more' );
OT_Test::same( false, get_option( 'ot_test_old_uninstall' ), 'its uninstall code does not run' );
OT_Test::same( '120', $wpdb->get_var( "SELECT COUNT(*) FROM {$x}wpot_content" ), 'its data stay' );
OT_Test::same( array( 'en' => true, 'it' => true, 'de' => false ), array_map( static function ( $l ) { return $l['live']; }, Plugin::languages()->all() ), 'the same languages are visible' );
OT_Test::same( array( 'prefix', true ), array( Plugin::setting( 'url_mode' ), Plugin::setting( 'prefix_default' ) ), 'the form of the addresses is kept' );
$w = get_option( 'sidebars_widgets' )['sidebar-1'][1]; $n = (int) substr( $w, 6 );
OT_Test::same( "block-$n", $w, 'widget replaced in its place' );
OT_Test::has( '[opentranslate_switcher style="dropdown" flags="1" names="none"]', get_option( 'widget_block' )[ $n ]['content'], 'widget keeps its options' );
OT_Test::has( 'Pages and posts: 120', $show(), 'result shown' );
OT_Test::same( '', $show(), 'result shown once' );
Migration::start();
OT_Test::same( 'closed', $state()['status'], 'a second activation does nothing' );

// Subdomains, and a working copy that must not be deleted.
$fresh();
file_put_contents( "$dir/.git", 'x' );
update_option( 'wpot_url_mode', 'subdomain' );
Migration::start(); $m->on_screen();
OT_Test::same( array( 'done', false ), array( $state()['status'], $state()['removed'] ), 'a repository is left alone' );
OT_Test::ok( file_exists( "$dir/uninstall.php" ), 'with all its files' );
OT_Test::same( array( 'domain', 'it.' . wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST ) ), array( Plugin::setting( 'url_mode' ), Plugin::languages()->get( 'it' )['domain'] ), 'subdomains are kept' );
OT_Test::has( 'could not be removed', $show(), 'the owner is told' );

// The default languages differ and the site already has two: nothing is guessed, nothing is deleted.
$fresh();
Migration::start();
Plugin::languages()->save( array( Languages::from_locale( 'fr_FR' ), Languages::from_locale( 'es_ES' ) ) );
$m->on_screen();
OT_Test::same( 'failed', $state()['status'], 'a failed import is reported' );
OT_Test::ok( file_exists( "$dir/uninstall.php" ), 'a failed import deletes nothing' );
OT_Test::has( 'default language', $show(), 'with the reason' );

// Sites that already work with this plugin are not touched.
$fresh();
Plugin::languages()->save( array( Languages::from_locale( 'en_US' ), Languages::from_locale( 'it_IT' ) ) );
Migration::start();
OT_Test::same( false, $state(), 'no migration where languages exist' );

$clean();
foreach ( $ids as $id ) { wp_delete_post( $id, true ); }
foreach ( $keep as $o => $value ) { false === $value ? delete_option( $o ) : update_option( $o, $value ); }
$wpdb->query( "DELETE FROM {$x}opentranslate_versions" );
foreach ( $rows as $row ) { $wpdb->insert( "{$x}opentranslate_versions", $row ); }
wp_cache_flush_runtime();
Plugin::languages()->save( $keep['opentranslate_languages'] );

// Pages keep the switcher they had.
$p = OT_Test::post( array( 'post_title' => 'Switch', 'post_content' => "[wpot_switcher display=\"dropdown\"]\n\n<!-- wp:wpot/language-switcher {\"showFlags\":true} /-->" ) );
$b = OT_Test::get( wp_parse_url( get_permalink( $p ), PHP_URL_PATH ) )->body;
OT_Test::has( 'opentranslate-switcher is-dropdown', $b, 'old shortcode' );
OT_Test::has( 'opentranslate-switcher is-list', $b, 'old block' );
OT_Test::lacks( '[wpot_switcher', $b, 'old shortcode is not printed' );
wp_delete_post( $p, true );
} )();
