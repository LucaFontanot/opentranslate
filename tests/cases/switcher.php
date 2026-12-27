<?php
// phpcs:ignoreFile -- Test code.
use OpenTranslate\Plugin;
( static function () {
$v     = Plugin::versions();
$langs = Plugin::languages();
$keep  = array( get_option( 'opentranslate_settings', array() ), array_values( $langs->all() ) );
$home  = get_option( 'home' );
$u     = uniqid();
$s     = Plugin::get( 'switcher' );

// Markup.
$html = do_shortcode( '[opentranslate_switcher]' );
OT_Test::has( '<nav class="opentranslate-switcher is-list" aria-label="Language">', $html, 'list' );
OT_Test::has( 'hreflang="it" lang="it"', $html, 'links name their language' );
OT_Test::same( 1, substr_count( $html, 'aria-current="true"' ), 'one current language' );
OT_Test::lacks( '<img', $html, 'no flags unless asked' );
$html = do_shortcode( '[opentranslate_switcher flags="1" names="none" hide_current="1"]' );
OT_Test::same( array( 2, 2 ), array( substr_count( $html, '<li' ), substr_count( $html, 'screen-reader-text' ) ), 'flags keep a name for screen readers' );
OT_Test::has( '>IT<', do_shortcode( '[opentranslate_switcher names="code"]' ), 'codes' );
OT_Test::has( '<span>Italiano</span>', do_shortcode( '[opentranslate_switcher names="none"]' ), 'a name is shown when there is no flag' );
$html = $s->render( array( 'style' => 'dropdown' ) );
OT_Test::has( '<summary><span class="screen-reader-text">Language: </span><span>English</span></summary>', $html, 'dropdown button tells purpose and current language' );
OT_Test::ok( wp_script_is( 'opentranslate-switcher' ), 'dropdown loads its script' );
OT_Test::has( 'Italiano', $langs->in( 'it', static function () use ( $s ) { return strstr( $s->render( array( 'style' => 'dropdown' ) ), '</summary>', true ); } ), 'current language in the button' );
OT_Test::has( 'is-dropdown', do_blocks( '<!-- wp:opentranslate/switcher {"style_type":"dropdown","flags":true,"names":"code","align":"right"} /-->' ), 'block' );
OT_Test::has( 'alignright', do_blocks( '<!-- wp:opentranslate/switcher {"align":"right"} /-->' ), 'block supports' );
ob_start(); opentranslate_switcher(); OT_Test::has( 'Deutsch', ob_get_clean(), 'template function' );
OT_Test::same( array( 'en', 'it', 'de' ), array_keys( opentranslate_get_languages() ), 'list function' );

// Special characters and hidden languages.
$list = $keep[1];
foreach ( $list as &$row ) { if ( 'it' === $row['code'] ) { $row['name'] = 'Ital & "iano"'; } if ( 'de' === $row['code'] ) { $row['live'] = false; } } unset( $row );
$langs->save( $list );
$html = $s->render();
OT_Test::has( 'Ital &amp; &quot;iano&quot;', $html, 'names are escaped' );
OT_Test::lacks( 'Deutsch', $html, 'hidden languages are not listed' );
OT_Test::has( 'Deutsch', $langs->in( 'de', static function () use ( $s ) { return strstr( $s->render( array( 'style' => 'dropdown' ) ), '</summary>', true ); } ), 'preview of a hidden language has a labelled button' );
$langs->save( array( $keep[1][0] ) );
OT_Test::same( '', $s->render(), 'nothing with one language' );
$langs->save( $keep[1] );

// Links on every kind of page.
$cat  = wp_insert_term( "Cat $u", 'category', array( 'slug' => "cat-$u" ) )['term_id'];
$post = OT_Test::post( array( 'post_title' => "Swi $u", 'post_name' => "swi-$u", 'post_content' => '[opentranslate_switcher]<!--nextpage-->[opentranslate_switcher hide_untranslated="1"]', 'post_category' => array( $cat ) ) );
$v->save( 'post', $post, 'it', array( 'title' => "Comm $u", 'content' => '[opentranslate_switcher style="dropdown"]<!--nextpage-->due', 'slug' => "comm-$u", 'status' => 'publish' ) );
$v->save( 'term', $cat, 'it', array( 'title' => "Categoria $u", 'slug' => "categoria-$u", 'status' => 'publish' ) );
$body = OT_Test::get( "/swi-$u/" )->body;
foreach ( array( "/swi-$u/", "/it/comm-$u/", "/de/swi-$u/" ) as $path ) { OT_Test::has( '<a href="' . $home . $path . '" hreflang', $body, "post links to $path" ); }
$body = OT_Test::get( "/swi-$u/2/" )->body;
OT_Test::has( '<a href="' . $home . "/it/comm-$u/2/\" hreflang", $body, 'page 2 of a post' );
OT_Test::lacks( 'hreflang="de" lang', $body, 'untranslated languages can be left out' );
OT_Test::has( '<a href="' . $home . "/swi-$u/\" hreflang=\"en\"", OT_Test::get( "/it/comm-$u/" )->body, 'and back' );

update_option( 'opentranslate_settings', array( 'suggest_language' => true ) );
$offer = static function ( $path ) {
	$r = OT_Test::get( $path );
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
	OT_Test::same( $home . $to, $offer( $from )['it'] ?? '', "$from offers $to" );
	OT_Test::same( 200, OT_Test::get( $to )->code, "$to works" );
}
OT_Test::same( array( 'en' ), array_keys( $offer( "/it/comm-$u/" ) ), 'only translated languages are offered' );
$body = OT_Test::get( "/swi-$u/" )->body;
OT_Test::same( 1, preg_match( '~<div class="opentranslate-suggestion" role="region" aria-label="Language" hidden data-current="en"~', $body ), 'the notice is hidden until the browser needs it' );
OT_Test::ok( empty( OT_Test::get( '/', array( 'Accept-Language' => 'it' ) )->headers['set-cookie'] ), 'no cookie' );

// Menus.
$menu = wp_create_nav_menu( "S$u" );
$top  = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Top', 'menu-item-url' => '/top/', 'menu-item-status' => 'publish' ) );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'L', 'menu-item-url' => '#opentranslate', 'menu-item-status' => 'publish', 'menu-item-parent-id' => $top, 'menu-item-classes' => 'mine' ) );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'End', 'menu-item-url' => '/end/', 'menu-item-status' => 'publish' ) );
$html = wp_nav_menu( array( 'menu' => $menu, 'echo' => false ) );
OT_Test::same( 1, preg_match( '~Top</a>\s*<ul class="sub-menu">(.*?)</ul>.*End</a>~s', $html, $m ), 'languages stay inside their submenu, in order' );
OT_Test::same( 3, substr_count( $m[1] ?? '', '<li' ), 'one item per language' );
OT_Test::has( 'mine', $m[1] ?? '', 'classes are kept' );
OT_Test::has( $home . '/it/', $m[1] ?? '', 'menu links' );
OT_Test::lacks( '#opentranslate', $html, 'the marker is gone' );
wp_delete_nav_menu( $menu );

$nav = '<!-- wp:navigation {"overlayMenu":"never"} --><!-- wp:navigation-link {"label":"L","url":"#opentranslate","kind":"custom"} /--><!-- wp:navigation-link {"label":"About","url":"/about/","kind":"custom"} /--><!-- /wp:navigation -->';
$html = do_blocks( $nav );
OT_Test::same( 4, substr_count( $html, '<li' ), 'navigation block: one item per language' );
OT_Test::has( 'hreflang="it"', $html, 'navigation block: language of the link' );
OT_Test::has( '__label">Italiano</span>', $html, 'navigation block: names' );
OT_Test::lacks( '#opentranslate', $html, 'navigation block: the marker is gone' );
OT_Test::has( '__label">About</span>', $html, 'navigation block: other links are untouched' );

update_option( 'opentranslate_settings', $keep[0] );
wp_delete_post( $post, true ); wp_delete_term( $cat, 'category' );
} )();
