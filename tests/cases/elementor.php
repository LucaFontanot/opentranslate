<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Segmenter;
if ( ! defined( 'ELEMENTOR_VERSION' ) ) { WP_CLI::log( 'elementor      skipped, the plugin is not active' ); return; }
( static function () { // Own scope: the runner uses short variable names too.
$v    = Plugin::versions();
$u    = uniqid();
$make = static function ( $title, $color ) {
	$text = static function ( $type, $x ) { return array( '$$type' => $type, 'value' => $x ); };
	return array( array( 'id' => 'aaaaaa1', 'elType' => 'container', 'isInner' => false, 'settings' => array( 'content_width' => 'full' ), 'elements' => array(
		array( 'id' => 'aaaaaa2', 'elType' => 'widget', 'widgetType' => 'heading', 'isInner' => false, 'elements' => array(), 'settings' => array( 'title' => $title, 'title_color' => $color, 'header_size' => 'h2' ) ),
		array( 'id' => 'aaaaaa3', 'elType' => 'widget', 'widgetType' => 'text-editor', 'isInner' => false, 'elements' => array(), 'settings' => array( 'editor' => '<p>Fresh "bread" <strong>every day</strong></p><p>Read <a href="/">home</a></p>' ) ),
		array( 'id' => 'aaaaaa4', 'elType' => 'widget', 'widgetType' => 'button', 'isInner' => false, 'elements' => array(), 'settings' => array( 'text' => 'Order now', 'link' => array( 'url' => '#', 'is_external' => '' ) ) ),
		array( 'id' => 'aaaaaa5', 'elType' => 'widget', 'widgetType' => 'e-heading', 'isInner' => false, 'elements' => array(), 'styles' => array(), 'version' => '0.0', 'settings' => array( 'tag' => $text( 'string', 'h3' ), 'title' => $text( 'escaped-html', 'Atomic title' ) ) ),
	) ) );
};
$id  = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => 'Bakery', 'post_name' => "bakery-$u" ) );
$doc = \Elementor\Plugin::$instance->documents->get( $id );
$doc->set_is_built_with_elementor( true );
Liberonda_Translate_Test::ok( $doc->save( array( 'elements' => $make( 'Welcome', '#111111' ), 'settings' => array( 'post_status' => 'publish' ) ) ), 'page saved by Elementor' );
wp_cache_flush_runtime();
$orig = get_post_meta( $id, '_elementor_data', true );

// Segments.
$linked = Plugin::get( 'linked' );
$rows   = array();
$found  = array();
$it     = array( 'Welcome' => 'Benvenuti', 'Fresh "bread" <strong>every day</strong>' => 'Pane "fresco" <strong>ogni giorno</strong>', 'Order now' => 'Ordina \\ "ora"', 'Atomic title' => 'Titolo atomico', 'Bakery' => 'Panificio' );
foreach ( $linked->view( 'post', $id, 'it' )['rows'] as $r ) { $found[] = $r['source']; if ( isset( $it[ $r['source'] ] ) ) { $rows[] = array( 'key' => $r['key'], 'target' => $it[ $r['source'] ] ); } }
foreach ( array_keys( $it ) as $x ) { Liberonda_Translate_Test::ok( in_array( $x, $found, true ), "segment found: $x" ); }
foreach ( array( 'h2', 'h3', 'full', '#111111', 'string' ) as $x ) { Liberonda_Translate_Test::ok( ! in_array( $x, $found, true ), "technical value is not a segment: $x" ); }
Liberonda_Translate_Test::ok( in_array( 'paragraph', apply_filters( 'liberonda_translate_text_attributes', array() ), true ), 'atomic paragraph is known as text' );
$linked->save( 'post', $id, 'it', array( 'rows' => $rows, 'status' => 'publish', 'slug' => "panificio-$u" ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( array(), array_values( array_diff( $found, array_keys( $it ), array( 'Read <a href="/">home</a>' ) ) ), 'nothing else to translate' );
Liberonda_Translate_Test::same( 1, (int) $v->get( 'post', $id, 'it' )->pending, 'only the sentence left out is pending' );
Liberonda_Translate_Test::has( '<p>Benvenuti</p>', $v->get( 'post', $id, 'it' )->content, 'searches and feeds find the translation' );
Liberonda_Translate_Test::same( $orig, get_post_meta( $id, '_elementor_data', true ), 'the original data is untouched' );
Liberonda_Translate_Test::ok( is_array( json_decode( $v->meta( 'post', $id, 'it' )['_elementor_data'] ?? '', true ) ), 'the version is valid JSON' );

// Italian first, with nothing generated yet, then English, twice: no cache may cross over.
$css = wp_upload_dir()['basedir'] . "/elementor/css/post-$id.css";
\Elementor\Plugin::$instance->files_manager->clear_cache();
wp_cache_flush_runtime();
foreach ( array( 1, 2 ) as $n ) {
	$r = Liberonda_Translate_Test::get( "/it/panificio-$u/" );
	Liberonda_Translate_Test::same( 200, $r->code, "Italian page, visit $n" );
	foreach ( array( 'Benvenuti', 'Pane &#8220;fresco&#8221; <strong>ogni giorno</strong>', 'Ordina \\', 'Titolo atomico', '<title>Panificio' ) as $x ) { Liberonda_Translate_Test::has( $x, str_replace( 'Pane "fresco"', 'Pane &#8220;fresco&#8221;', $r->body ), "Italian page: $x, visit $n" ); }
	foreach ( array( 'Welcome', 'Order now', 'Atomic title' ) as $x ) { Liberonda_Translate_Test::lacks( $x, $r->body, "Italian page without: $x, visit $n" ); }
	$r = Liberonda_Translate_Test::get( "/bakery-$u/" );
	foreach ( array( 'Welcome', 'Order now', 'Atomic title' ) as $x ) { Liberonda_Translate_Test::has( $x, $r->body, "English page: $x, visit $n" ); }
	Liberonda_Translate_Test::lacks( 'Benvenuti', $r->body, "English page without Italian, visit $n" );
	Liberonda_Translate_Test::has( '#111111', is_file( $css ) ? file_get_contents( $css ) : $r->body, "CSS generated, visit $n" );
}
wp_cache_flush_runtime();
Liberonda_Translate_Test::has( 'Welcome', wp_json_encode( get_post_meta( $id, '_elementor_element_cache', true ) ), 'the element cache holds the default language' );

// The original changes in Elementor: translations stay, structure and CSS follow.
$doc = \Elementor\Plugin::$instance->documents->get( $id, false );
$new = $make( 'Welcome', '#222222' );
$new[0]['elements'][] = array( 'id' => 'aaaaaa6', 'elType' => 'widget', 'widgetType' => 'heading', 'isInner' => false, 'elements' => array(), 'settings' => array( 'title' => 'Brand new' ) );
$doc->save( array( 'elements' => $new ) );
wp_cache_flush_runtime();
$r = Liberonda_Translate_Test::get( "/it/panificio-$u/" );
foreach ( array( 'Benvenuti', 'Brand new' ) as $x ) { Liberonda_Translate_Test::has( $x, $r->body, "after a change of the original: $x" ); }
Liberonda_Translate_Test::has( '#222222', is_file( $css ) ? file_get_contents( $css ) : $r->body, 'CSS regenerated' );
Liberonda_Translate_Test::same( 'linked', $v->get( 'post', $id, 'it' )->mode, 'still linked' );
Liberonda_Translate_Test::ok( (int) $v->get( 'post', $id, 'it' )->pending > 0, 'the new sentence is pending' );

// Code that writes the page while a language is shown never reaches the original.
$before = get_post_meta( $id, '_elementor_data', true );
Plugin::languages()->in( 'it', static function () use ( $id ) { update_post_meta( $id, '_elementor_data', '[]' ); update_post_meta( $id, '_elementor_element_cache', 'x' ); } );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( $before, get_post_meta( $id, '_elementor_data', true ), 'writes in a language are discarded' );

// Editors of the original only.
$exp  = time() + 600;
$sess = WP_Session_Tokens::get_instance( 1 )->create( $exp );
$ck   = array( 'Cookie' => 'wordpress_' . COOKIEHASH . '=' . rawurlencode( wp_generate_auth_cookie( 1, $exp, 'auth', $sess ) ) . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( 1, $exp, 'logged_in', $sess ) ) );
foreach ( array( 'edit', 'elementor' ) as $action ) {
	$r = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=$action&liberonda_translate_lang=it", $ck );
	Liberonda_Translate_Test::same( 302, $r->code, "$action in a language is redirected" );
	Liberonda_Translate_Test::has( 'page=liberonda-translate', $r->location, "$action opens the segments" );
}
Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=elementor", $ck )->code, 'the original opens in Elementor' );
wp_delete_post( $id, true );
} )();
