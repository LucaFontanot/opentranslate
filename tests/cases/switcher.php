<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Plugin;
( static function () {
$v     = Plugin::versions();
$langs = Plugin::languages();
$keep  = array( get_option( 'liberonda_translate_settings', array() ), array_values( $langs->all() ) );
$home  = get_option( 'home' );
$u     = uniqid();
$s     = Plugin::get( 'switcher' );

// Markup.
$html = do_shortcode( '[liberonda_translate_switcher]' );
Liberonda_Translate_Test::has( '<nav class="lbt-switcher is-list" aria-label="Language">', $html, 'list' );
Liberonda_Translate_Test::has( 'hreflang="it" lang="it"', $html, 'links name their language' );
Liberonda_Translate_Test::same( 1, substr_count( $html, 'aria-current="true"' ), 'one current language' );
Liberonda_Translate_Test::lacks( '<img', $html, 'no flags unless asked' );
$html = do_shortcode( '[liberonda_translate_switcher flags="1" names="none" hide_current="1"]' );
Liberonda_Translate_Test::same( array( 2, 2 ), array( substr_count( $html, '<li' ), substr_count( $html, 'screen-reader-text' ) ), 'flags keep a name for screen readers' );
Liberonda_Translate_Test::has( '>IT<', do_shortcode( '[liberonda_translate_switcher names="code"]' ), 'codes' );
Liberonda_Translate_Test::has( '<span>Italiano</span>', do_shortcode( '[liberonda_translate_switcher names="none"]' ), 'a name is shown when there is no flag' );
$html = $s->render( array( 'style' => 'dropdown' ) );
Liberonda_Translate_Test::has( '<summary><span class="screen-reader-text">Language: </span><span>English</span></summary>', $html, 'dropdown button tells purpose and current language' );
Liberonda_Translate_Test::ok( wp_script_is( 'liberonda_translate_switcher' ), 'dropdown loads its script' );
Liberonda_Translate_Test::has( 'Italiano', $langs->in( 'it', static function () use ( $s ) { return strstr( $s->render( array( 'style' => 'dropdown' ) ), '</summary>', true ); } ), 'current language in the button' );
Liberonda_Translate_Test::has( 'is-dropdown', do_blocks( '<!-- wp:liberonda-translate/switcher {"style_type":"dropdown","flags":true,"names":"code","align":"right"} /-->' ), 'block' );
Liberonda_Translate_Test::has( 'alignright', do_blocks( '<!-- wp:liberonda-translate/switcher {"align":"right"} /-->' ), 'block supports' );
ob_start(); liberonda_translate_switcher(); Liberonda_Translate_Test::has( 'Deutsch', ob_get_clean(), 'template function' );
Liberonda_Translate_Test::same( array( 'en', 'it', 'de' ), array_keys( liberonda_translate_get_languages() ), 'list function' );

// Special characters and hidden languages.
$list = $keep[1];
foreach ( $list as &$row ) { if ( 'it' === $row['code'] ) { $row['name'] = 'Ital & "iano"'; } if ( 'de' === $row['code'] ) { $row['live'] = false; } } unset( $row );
$langs->save( $list );
$html = $s->render();
Liberonda_Translate_Test::has( 'Ital &amp; &quot;iano&quot;', $html, 'names are escaped' );
Liberonda_Translate_Test::lacks( 'Deutsch', $html, 'hidden languages are not listed' );
Liberonda_Translate_Test::has( 'Deutsch', $langs->in( 'de', static function () use ( $s ) { return strstr( $s->render( array( 'style' => 'dropdown' ) ), '</summary>', true ); } ), 'preview of a hidden language has a labelled button' );
$langs->save( array( $keep[1][0] ) );
Liberonda_Translate_Test::same( '', $s->render(), 'nothing with one language' );
$langs->save( $keep[1] );

// Links on every kind of page.
$cat  = wp_insert_term( "Cat $u", 'category', array( 'slug' => "cat-$u" ) )['term_id'];
$post = Liberonda_Translate_Test::post( array( 'post_title' => "Swi $u", 'post_name' => "swi-$u", 'post_content' => '[liberonda_translate_switcher]<!--nextpage-->[liberonda_translate_switcher hide_untranslated="1"]', 'post_category' => array( $cat ) ) );
$v->save( 'post', $post, 'it', array( 'title' => "Comm $u", 'content' => '[liberonda_translate_switcher style="dropdown"]<!--nextpage-->due', 'slug' => "comm-$u", 'status' => 'publish' ) );
$v->save( 'term', $cat, 'it', array( 'title' => "Categoria $u", 'slug' => "categoria-$u", 'status' => 'publish' ) );
$body = Liberonda_Translate_Test::get( "/swi-$u/" )->body;
foreach ( array( "/swi-$u/", "/it/comm-$u/", "/de/swi-$u/" ) as $path ) { Liberonda_Translate_Test::has( '<a href="' . $home . $path . '" hreflang', $body, "post links to $path" ); }
$body = Liberonda_Translate_Test::get( "/swi-$u/2/" )->body;
Liberonda_Translate_Test::has( '<a href="' . $home . "/it/comm-$u/2/\" hreflang", $body, 'page 2 of a post' );
Liberonda_Translate_Test::lacks( 'hreflang="de" lang', $body, 'untranslated languages can be left out' );
Liberonda_Translate_Test::has( '<a href="' . $home . "/swi-$u/\" hreflang=\"en\"", Liberonda_Translate_Test::get( "/it/comm-$u/" )->body, 'and back' );

update_option( 'liberonda_translate_settings', array( 'suggest_language' => true ) );
$offer = static function ( $path ) {
	$r = Liberonda_Translate_Test::get( $path );
	return preg_match( '/data-languages="([^"]+)"/', $r->body, $m ) ? wp_list_pluck( json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true ), 'url', 'tag' ) : array( $r->code );
};
$year  = gmdate( 'Y' );
$pages = array(
	'/'                    => '/it/',
	"/swi-$u/"             => "/it/comm-$u/",
	"/category/cat-$u/"    => "/it/category/categoria-$u/",
	"/$year/"              => "/it/$year/",
	'/author/admin/'       => '/it/author/admin/',
	'/?s=swi&x=%22a%22'    => '/it/?s=swi&x=%22a%22',
	"/no-page-$u/"         => '/it/',
);
foreach ( $pages as $from => $to ) {
	Liberonda_Translate_Test::same( $home . $to, $offer( $from )['it'] ?? '', "$from offers $to" );
	Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::get( $to )->code, "$to works" );
}
Liberonda_Translate_Test::same( array( 'en' ), array_keys( $offer( "/it/comm-$u/" ) ), 'only translated languages are offered' );
$body = Liberonda_Translate_Test::get( "/swi-$u/" )->body;
Liberonda_Translate_Test::same( 1, preg_match( '~<div class="lbt-suggestion" role="region" aria-label="Language" hidden data-current="en"~', $body ), 'the notice is hidden until the browser needs it' );
Liberonda_Translate_Test::ok( empty( Liberonda_Translate_Test::get( '/', array( 'Accept-Language' => 'it' ) )->headers['set-cookie'] ), 'no cookie' );

// Menus.
$menu = wp_create_nav_menu( "S$u" );
$top  = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Top', 'menu-item-url' => '/top/', 'menu-item-status' => 'publish' ) );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'L', 'menu-item-url' => '#liberonda-translate', 'menu-item-status' => 'publish', 'menu-item-parent-id' => $top, 'menu-item-classes' => 'mine' ) );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'End', 'menu-item-url' => '/end/', 'menu-item-status' => 'publish' ) );
$html = wp_nav_menu( array( 'menu' => $menu, 'echo' => false ) );
Liberonda_Translate_Test::same( 1, preg_match( '~Top</a>\s*<ul class="sub-menu">(.*?)</ul>.*End</a>~s', $html, $m ), 'languages stay inside their submenu, in order' );
Liberonda_Translate_Test::same( 3, substr_count( $m[1] ?? '', '<li' ), 'one item per language' );
Liberonda_Translate_Test::has( 'mine', $m[1] ?? '', 'classes are kept' );
Liberonda_Translate_Test::has( $home . '/it/', $m[1] ?? '', 'menu links' );
Liberonda_Translate_Test::lacks( '#liberonda-translate', $html, 'the marker is gone' );
wp_delete_nav_menu( $menu );

$nav = '<!-- wp:navigation {"overlayMenu":"never"} --><!-- wp:navigation-link {"label":"L","url":"#liberonda-translate","kind":"custom"} /--><!-- wp:navigation-link {"label":"About","url":"/about/","kind":"custom"} /--><!-- /wp:navigation -->';
$html = do_blocks( $nav );
Liberonda_Translate_Test::same( 4, substr_count( $html, '<li' ), 'navigation block: one item per language' );
Liberonda_Translate_Test::has( 'hreflang="it"', $html, 'navigation block: language of the link' );
Liberonda_Translate_Test::has( '__label">Italiano</span>', $html, 'navigation block: names' );
Liberonda_Translate_Test::lacks( '#liberonda-translate', $html, 'navigation block: the marker is gone' );
Liberonda_Translate_Test::has( '__label">About</span>', $html, 'navigation block: other links are untouched' );

update_option( 'liberonda_translate_settings', $keep[0] );
wp_delete_post( $post, true ); wp_delete_term( $cat, 'category' );
} )();
