<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Install;
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Strings;
( static function () {
global $wpdb;
$strings = Plugin::get( 'strings' );
$langs   = Plugin::languages();
$u       = uniqid();
$table   = Install::table( 'strings' );
$sid     = static function ( $original, $domain, $context = '' ) use ( $wpdb, $table ) { return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE original = %s AND domain = %s AND context = %s', $table, $original, $domain, $context ) ); };
$keep    = array(); foreach ( array( 'stylesheet', 'template', 'current_theme', 'sidebars_widgets', 'widget_block', 'widget_text', 'widget_custom_html', 'theme_mods_twentytwentyone', 'show_on_front' ) as $o ) { $keep[ $o ] = get_option( $o ); }

// Parser.
$code = <<<'CODE'
<?php
namespace X;
__( 'Plain', 'd' ); \__( "Dou\"ble\n", 'd' ); _e( 'It\'s', 'd' );
echo esc_html__( /* note */ 'Commented', 'd', );
_x( 'Ctx', 'noun', 'd' ); _n( 'One', '%d many', count( array( 1, 2 ) ), 'd' ); _nx( 'A', 'B', 2, 'ctx', 'd' );
_n_noop( 'N1', 'N2', 'd' ); _nx_noop( 'M1', 'M2', 'c2', 'd' );
__( $variable, 'd' ); __( 'No domain' ); __( 'Dynamic', $d ); __( 'a' . 'b', 'd' ); __( "in {$a['b']} it", 'd' );
_n( "$name(", 'After bracket', 2, 'd' ); __( 'Last', 'd' );
// __( 'In comment', 'd' );
CODE;
Liberonda_Translate_Test::same(
	array( 'Plain|', "Dou\"ble\n|", "It's|", 'Commented|', 'Ctx|noun', 'One|', '%d many|', 'A|ctx', 'B|ctx', 'N1|', 'N2|', 'M1|c2', 'M2|c2', 'After bracket|', 'Last|' ),
	array_map( static function ( $r ) { return $r[0] . '|' . $r[2]; }, Strings::parse_php( $code ) ),
	'gettext calls are found'
);
Liberonda_Translate_Test::same( array(), Strings::parse_php( '<?php $a = array( 1 );' ), 'files without texts are skipped' );
Liberonda_Translate_Test::same( array(), Strings::parse_php( '<?php __( "broken' ), 'broken code is survived' );

// A large source: time and memory.
$dir = get_temp_dir() . "lbt-$u"; mkdir( $dir );
for ( $f = 0; $f < 40; $f++ ) { $c = "<?php\n"; for ( $i = 0; $i < 250; $i++ ) { $c .= "echo esc_html__( 'Text $f $i $u', 'big$u' );\n"; } file_put_contents( "$dir/$f.php", $c . "__( 'Same $u', 'big$u' );" ); }
$scan = new ReflectionMethod( Strings::class, 'scan_files' );
if ( PHP_VERSION_ID < 80100 ) { $scan->setAccessible( true ); }
$start = microtime( true ); $mem = memory_get_usage();
$rows  = $scan->invoke( $strings, $dir );
Liberonda_Translate_Test::same( 10001, count( $rows ), 'every text once' );
Liberonda_Translate_Test::ok( microtime( true ) - $start < 5 && memory_get_usage() - $mem < 20 * MB_IN_BYTES, '10,000 texts in little time and memory' );
array_map( 'unlink', glob( "$dir/*.php" ) ); rmdir( $dir );
Liberonda_Translate_Test::ok( is_wp_error( $strings->scan( 'plugin:../../wp-config.php' ) ), 'only offered sources can be scanned' );

// Storage and rendering.
$add = static function ( $rows ) use ( $strings, $sid ) { $strings->add( array_map( static function ( $r ) { return array_slice( $r, 0, 3 ); }, $rows ) ); foreach ( $rows as $r ) { Liberonda_Translate_Test::ok( $strings->translate( $sid( $r[0], $r[1], $r[2] ), 'it', $r[3] ), "saved: $r[3]" ); } };
Liberonda_Translate_Test::same( 1, $strings->add( array( array( "Twice $u", "d$u" ), array( "Twice $u", "d$u" ), array( '123', "d$u" ), array( ' ', "d$u" ) ) ), 'repeated and wordless texts are not stored' );
$add( array(
	array( "Post $u", "d$u", '', 'Articolo' ),
	array( "Post $u", "d$u", 'verb', 'Pubblica' ),
	array( "%d item $u", "d$u", '', '%d elemento' ),
	array( "%d items $u", "d$u", '', '%d elementi' ),
	array( "%d box $u", "d$u", 'ctx', '%d scatola' ),
	array( "%d boxes $u", "d$u", 'ctx', '%d scatole' ),
) );
$langs->in( 'it', static function () use ( $strings, $u, $langs ) {
	$strings->hooks();
	Liberonda_Translate_Test::same( 'Articolo', __( "Post $u", "d$u" ), 'gettext' );
	Liberonda_Translate_Test::same( 'Pubblica', _x( "Post $u", 'verb', "d$u" ), 'gettext with context' );
	Liberonda_Translate_Test::same( "Post $u", _x( "Post $u", 'noun', "d$u" ), 'another context is untouched' );
	Liberonda_Translate_Test::same( "Post $u", __( "Post $u", 'other' ), 'another domain is untouched' );
	Liberonda_Translate_Test::same( '1 elemento / 5 elementi', sprintf( _n( "%d item $u", "%d items $u", 1, "d$u" ), 1 ) . ' / ' . sprintf( _n( "%d item $u", "%d items $u", 5, "d$u" ), 5 ), 'singular and plural' );
	Liberonda_Translate_Test::same( '3 scatole', sprintf( _nx( "%d box $u", "%d boxes $u", 3, 'ctx', "d$u" ), 3 ), 'plural with context' );
	$langs->in( 'de', static function () use ( $strings, $u ) { Liberonda_Translate_Test::same( "Post $u", __( "Post $u", "d$u" ), 'no Italian in German' ); $strings->get( 'x', 'menu' ); } );
	Liberonda_Translate_Test::same( 'Articolo', __( "Post $u", "d$u" ), 'Italian again after reading German' );
	$langs->in( 'en', static function () use ( $u ) { Liberonda_Translate_Test::same( "Post $u", __( "Post $u", "d$u" ), 'originals in the default language' ); } );
} );
foreach ( array( 'gettext' => 'filter_gettext', 'gettext_with_context' => 'filter_gettext_context', 'ngettext' => 'filter_plural', 'ngettext_with_context' => 'filter_plural_context', 'option_blogname' => 'filter_option', 'option_blogdescription' => 'filter_option' ) as $hook => $method ) { remove_filter( $hook, array( $strings, $method ), 'option' === substr( $hook, 0, 6 ) ? 10 : 20 ); }

// sprintf() must never stop a page.
$safe = array(
	array( '%s sold', '50% di %s', false ),
	array( '%s sold', '%s 50%% più', true ),
	array( '%s sold', 'venduto', true ),
	array( '%s sold', '%s %s', false ),
	array( '%1$s by %2$s', '%2$s di %1$s', true ),
	array( '50% off', '50% di sconto', true ),
	array( '100% safe', '100% sicuro', true ),
	array( '50%% off', '50% di sconto', false ),
	array( '50%% off', '50%% di sconto', true ),
	array( 'Total', 'Totale %d', false ),
	array( '%.2f km', '%.3f km', false ),
);
foreach ( $safe as $i => $row ) {
	$original = "$row[0] $u$i";
	$strings->add( array( array( $original, "d$u" ) ) );
	Liberonda_Translate_Test::same( $row[2], $strings->translate( $sid( $original, "d$u" ), 'it', $row[1] ), "$row[0] > $row[1]" );
	if ( $row[2] && false !== strpos( str_replace( '50% off', '', $row[0] ), '%' ) && '100% safe' !== $row[0] ) { Liberonda_Translate_Test::ok( is_string( sprintf( $row[1], 1, 2 ) ), "sprintf works: $row[1]" ); }
}
Liberonda_Translate_Test::same( false, $strings->translate( 999999999, 'it', 'x' ), 'unknown text' );
Liberonda_Translate_Test::same( false, $strings->translate( $sid( "Post $u", "d$u" ), 'xx', 'x' ), 'unknown language' );
$strings->translate( $sid( "Post $u", "d$u" ), 'it', '' );
$q = $strings->query( array( 'lang' => 'it', 'search' => "Post $u", 'missing' => true ) );
Liberonda_Translate_Test::same( array( 1, '' ), array( $q['total'], $q['items'][0]->translation ), 'an empty text removes the translation' );

// Rendering on the site: classic and block theme.
$visit = static function ( $theme, $content ) use ( $strings, $add, $u ) {
	switch_theme( $theme );
	delete_option( 'theme_switched' ); // Otherwise the next visit moves the menus of the old theme.
	$content();
	Liberonda_Translate_Test::ok( is_int( $strings->scan( 'site' ) ) && is_int( $strings->scan( "theme:$theme" ) ), "$theme scanned" );
};
if ( wp_get_theme( 'twentytwentyone' )->exists() ) {
	$menu = wp_create_nav_menu( "M$u" );
	$visit( 'twentytwentyone', static function () use ( $menu, $u ) {
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => "Tom & \"Jerry\" $u", 'menu-item-url' => '/first/', 'menu-item-status' => 'publish' ) );
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => "Lang $u", 'menu-item-url' => '#liberonda-translate', 'menu-item-status' => 'publish' ) );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );
		update_option( 'widget_block', array( 2 => array( 'content' => "<!-- wp:paragraph --><p>Block &amp; widget $u</p><!-- /wp:paragraph -->" ), '_multiwidget' => 1 ) );
		update_option( 'widget_text', array( 2 => array( 'title' => "Title $u", 'text' => "Text widget $u", 'filter' => true, 'visual' => true ), '_multiwidget' => 1 ) );
		update_option( 'widget_custom_html', array( 2 => array( 'title' => '', 'content' => "<p>Custom html $u</p>" ), '_multiwidget' => 1 ) );
		update_option( 'sidebars_widgets', array( 'sidebar-1' => array( 'block-2', 'text-2', 'custom_html-2' ), 'wp_inactive_widgets' => array(), 'array_version' => 3 ) );
	} );
	Liberonda_Translate_Test::same( 0, $sid( 'Italiano', 'menu' ), 'languages of the switcher are not texts to translate' );
	$add( array( array( "Tom & \"Jerry\" $u", 'menu', '', "Voce $u" ), array( "Block &amp; widget $u", 'blocks', '', "Blocco $u" ), array( "Text widget $u", 'blocks', '', "Testo $u" ), array( "Custom html $u", 'blocks', '', "Html $u" ), array( "Title $u", 'widget', '', "Titolo $u" ), array( 'Nothing here', 'twentytwentyone', '', "Nulla $u" ) ) );
	$body = Liberonda_Translate_Test::get( '/it/nope/' )->body;
	foreach ( array( 'menu' => "Voce $u", 'block widget' => "Blocco $u", 'text widget' => "Testo $u", 'custom HTML' => "Html $u", 'widget title' => "Titolo $u", 'theme text' => "Nulla $u" ) as $name => $text ) { Liberonda_Translate_Test::has( $text, $body, "classic theme: $name" ); }
	Liberonda_Translate_Test::lacks( 'Nulla', Liberonda_Translate_Test::get( '/nope/' )->body, 'the original site is unchanged' );
	$strings->translate( $sid( 'Nothing here', 'twentytwentyone' ), 'it', '' );
	wp_delete_nav_menu( $menu );
}
if ( wp_get_theme( 'twentytwentyfive' )->exists() ) {
	$nav = 0;
	$visit( 'twentytwentyfive', static function () use ( &$nav, $u ) {
		$nav = Liberonda_Translate_Test::post( array( 'post_type' => 'wp_navigation', 'post_title' => 'Nav', 'post_content' => '<!-- wp:navigation-link {"label":"Tom \u0026 Jerry ' . $u . '","url":"/x/"} /-->' ) );
	} );
	$add( array( array( "Tom & Jerry $u", 'blocks', '', "Gatto & topo $u" ), array( 'Page not found', 'twentytwentyfive', '404 error message', "Pagina assente $u" ) ) );
	$body = Liberonda_Translate_Test::get( '/it/nope/' )->body;
	Liberonda_Translate_Test::has( "Gatto &amp; topo $u", $body, 'block theme: navigation label with a special character' );
	Liberonda_Translate_Test::has( "Pagina assente $u", $body, 'block theme: text of a pattern' );
	Liberonda_Translate_Test::has( "Tom &amp; Jerry $u", Liberonda_Translate_Test::get( '/nope/' )->body, 'the original navigation is unchanged' );
	$strings->translate( $sid( 'Page not found', 'twentytwentyfive', '404 error message' ), 'it', '' );
	wp_delete_post( $nav, true );
}

$count = static function () use ( $wpdb ) { $n = array(); foreach ( Install::TABLES as $name ) { $n[] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Install::table( $name ) ) ); } $n[] = md5( implode( $wpdb->get_col( "SELECT CONCAT(option_name, option_value) FROM $wpdb->options WHERE option_name LIKE 'liberonda-translate%' ORDER BY option_id" ) ) ); return $n; };
$before = $count();
foreach ( array( '/', '/it/', '/de/', '/it/nope/', '/it/?s=x' ) as $url ) { Liberonda_Translate_Test::get( $url ); }
Liberonda_Translate_Test::same( $before, $count(), 'anonymous visits write nothing' );

foreach ( $keep as $o => $value ) { false === $value ? delete_option( $o ) : update_option( $o, $value ); }
wp_clean_themes_cache();
$wpdb->query( $wpdb->prepare( 'DELETE s, t FROM %i s LEFT JOIN %i t ON t.string_id = s.id WHERE s.original LIKE %s', $table, Install::table( 'string_translations' ), "%$u%" ) );
wp_cache_delete( 'strings:it', Liberonda\Translate\Versions::GROUP );
} )();
