<?php
// phpcs:ignoreFile -- Test code.
/**
 * Defects found by an independent review: work that was lost, or wrong translations that looked right.
 */

use Liberonda\Translate\Linked;
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Segmenter;

$v      = Plugin::versions();
$linked = Plugin::get( 'linked' );
$memory = Plugin::get( 'memory' );
global $wpdb;
$login = static function ( $user, $pass ) {
	$r = Liberonda_Translate_Test::get( '/wp-login.php', array( 'Cookie' => 'wordpress_test_cookie=WP%20Cookie%20check' ), array( 'method' => 'POST', 'body' => array( 'log' => $user, 'pwd' => $pass, 'testcookie' => 1 ) ) );
	return array( 'Cookie' => implode( '; ', array_map( static function ( $c ) { return strtok( $c, ';' ); }, (array) ( $r->headers['set-cookie'] ?? array() ) ) ) );
};
$admin = $login( 'admin', 'admin' );
wp_set_current_user( 1 );
$u     = uniqid( 'r' );
$p     = static function ( ...$texts ) { return implode( "\n\n", array_map( static function ( $t ) { return "<!-- wp:paragraph -->\n<p>$t</p>\n<!-- /wp:paragraph -->"; }, $texts ) ); };
$make  = static function ( $title, $content, $extra = array() ) { return Liberonda_Translate_Test::post( $extra + array( 'post_type' => 'page', 'post_title' => $title, 'post_name' => 'review-' . uniqid(), 'post_content' => $content ) ); };
$edit  = static function ( $id, $fields ) { wp_update_post( wp_slash( array( 'ID' => $id ) + $fields ) ); wp_cache_flush_runtime(); };
$hash  = static function ( $id ) { return Linked::hash( Linked::source( 'post', $id ) ); };
$sets  = static function ( $id, $pairs, $extra = array() ) use ( $linked ) {
	$rows = array();
	foreach ( $pairs as $s => $t ) { $rows[] = in_array( $s, array( 'title', 'excerpt' ), true ) || 0 === strpos( $s, 'meta:' ) ? array( 'key' => $s, 'target' => $t ) : array( 'key' => Segmenter::hash( $s ), 'target' => $t, 'source' => $s ); }
	return $linked->save( 'post', $id, 'it', array( 'rows' => $rows ) + $extra );
};
// Saves from the block editor, as the browser does.
$page  = static function ( $id, $body, $known = '' ) { $r = Liberonda_Translate_Test::rest( 'POST', "/wp/v2/pages/$id", 'admin', $body, array( 'X-Liberonda-Translate' => "it:$id::$known" ) ); wp_cache_flush_runtime(); return $r; };
$known = static function ( $text ) use ( $memory ) { return $memory->find( 'it', array( $text ) )[ Segmenter::hash( $text ) ] ?? null; };

// 1. Autosaves.
$id = $make( "Auto $u", $p( "One $u" ) );
$sets( $id, array( 'title' => 'Titolo', "One $u" => 'Uno' ), array( 'status' => 'publish' ) );
$r = Liberonda_Translate_Test::rest( 'POST', "/wp/v2/pages/$id/autosaves", 'admin', array( 'title' => 'Titolo nuovo', 'content' => $p( 'Uno nuovo' ) ), array( 'X-Liberonda-Translate' => "it:$id" ) );
$j = json_decode( $r->body, true );
Liberonda_Translate_Test::same( array( 200, 0, $id ), array( $r->code, $j['id'] ?? null, $j['parent'] ?? null ), 'autosave is not taken for a real save' );
Liberonda_Translate_Test::has( 'liberonda_translate_preview=1', $j['preview_link'] ?? '', 'autosave gives a preview' );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( 'Titolo', $v->get( 'post', $id, 'it' )->title, 'autosave leaves the version alone' );
$html = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit&liberonda_translate_lang=it", $admin )->body;
Liberonda_Translate_Test::has( '"unsaved":{"title":"Titolo nuovo"', $html, 'unsaved text is offered again' );
$page( $id, array( 'title' => 'Titolo salvato' ), $hash( $id ) );
Liberonda_Translate_Test::has( '"unsaved":null', Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit&liberonda_translate_lang=it", $admin )->body, 'nothing to offer after a save' );

// 3. Moved paragraphs.
$id = $make( "Moved $u", $p( "Contact $u", "About $u" ) );
$sets( $id, array( 'title' => 'T', "Contact $u" => "Contattaci $u", "About $u" => "Chi siamo $u" ), array( 'status' => 'publish' ) );
$page( $id, array( 'content' => $p( "Chi siamo $u", "Contattaci $u" ) ), $hash( $id ) );
$x = $v->get( 'post', $id, 'it' );
Liberonda_Translate_Test::same( array( 'free', $p( "Chi siamo $u", "Contattaci $u" ) ), array( $x->mode, trim( $x->content ) ), 'moved sentences: the page gets its own layout' );
Liberonda_Translate_Test::same( "Contattaci $u", $known( "Contact $u" )['t'] ?? '', 'moved sentences teach nothing' );
$page( $id, array( 'title' => 'T2' ), $hash( $id ) );
Liberonda_Translate_Test::same( 'free', $v->get( 'post', $id, 'it' )->mode, 'moved sentences: still so at the next save' );
$r = $linked->save( 'post', $id, 'it', array( 'relink' => true ) );
Liberonda_Translate_Test::same( array( 'linked', $p( "Contattaci $u", "Chi siamo $u" ) ), array( $r['mode'], trim( $v->get( 'post', $id, 'it' )->content ) ), 'following the original again reuses what is known' );
$page( $id, array( 'content' => $p( "Contattaci ora $u", "Chi siamo $u" ) ), $hash( $id ) );
Liberonda_Translate_Test::same( array( 'linked', "Contattaci ora $u" ), array( $v->get( 'post', $id, 'it' )->mode, $known( "Contact $u" )['t'] ?? '' ), 'a normal change stays linked and teaches' );

// 4. Original changed while the translation was open.
$id   = $make( "Open $u", $p( "Open at 9 $u", "Bye $u" ) );
$sets( $id, array( 'title' => 'T', "Open at 9 $u" => "Apre alle 9 $u", "Bye $u" => "Ciao $u" ), array( 'status' => 'publish' ) );
$then = $hash( $id );
$edit( $id, array( 'post_content' => $p( "Open at 10 $u", "Bye $u" ) ) );
$page( $id, array( 'content' => $p( "Apre alle 9 $u", "Ciao ciao $u" ) ), $then );
$x = $v->get( 'post', $id, 'it' );
Liberonda_Translate_Test::same( array( 1, $p( "Apre alle 9 $u", "Ciao ciao $u" ) ), array( (int) $x->pending, trim( $x->content ) ), 'late save: text kept, marked as outdated' );
Liberonda_Translate_Test::same( null, $known( "Open at 10 $u" ), 'late save teaches nothing' );
Liberonda_Translate_Test::ok( $linked->view( 'post', $id, 'it' )['outdated'], 'late save: shown as outdated' );
$page( $id, array( 'content' => $p( "Apre alle 10 $u", "Ciao ciao $u" ) ), $hash( $id ) );
Liberonda_Translate_Test::same( 1, (int) $v->get( 'post', $id, 'it' )->pending, 'only a person says that it has caught up' );
$linked->save( 'post', $id, 'it', array( 'status' => 'publish', 'slug' => "apre-$u" ) );
Liberonda_Translate_Test::same( 1, (int) $v->get( 'post', $id, 'it' )->pending, 'other changes do not say it' );
Plugin::get( 'rest' )->machine_object( 'post', $id, 'it', true );
Liberonda_Translate_Test::same( 1, (int) $v->get( 'post', $id, 'it' )->pending, 'automatic translation does not say it' );
$linked->save( 'post', $id, 'it', array( 'reviewed' => true ) );
Liberonda_Translate_Test::same( array( 0, false ), array( (int) $v->get( 'post', $id, 'it' )->pending, $linked->view( 'post', $id, 'it' )['outdated'] ), 'marked as up to date' );

// 5. Footnotes.
$note = static function ( $t ) { return wp_json_encode( array( array( 'content' => $t, 'id' => 'aaaa-1' ) ) ); };
$id   = $make( "Notes $u", $p( "Text $u<sup data-fn=\"aaaa-1\" class=\"fn\"><a href=\"#aaaa-1\" id=\"aaaa-1-link\">1</a></sup>" ) . "\n\n<!-- wp:footnotes /-->" );
update_post_meta( $id, 'footnotes', wp_slash( $note( "Note $u" ) ) );
wp_cache_flush_runtime();
$page( $id, array( 'content' => str_replace( 'Text', 'Testo', get_post( $id )->post_content ), 'title' => 'Note', 'meta' => array( 'footnotes' => $note( "Nota $u" ) ) ), $hash( $id ) );
Liberonda_Translate_Test::same( $note( "Note $u" ), $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = 'footnotes'", $id ) ), 'footnotes of the original stay' );
$x = $v->get( 'post', $id, 'it' );
Liberonda_Translate_Test::same( array( 'linked', 0 ), array( $x->mode, (int) $x->pending ), 'footnotes are part of a linked version' );
$edit( $id, array( 'post_title' => "Notes 2 $u" ) );
Liberonda_Translate_Test::same( $note( "Nota $u" ), $v->meta( 'post', $id, 'it' )['footnotes'] ?? '', 'footnotes survive a change of the original' );
Liberonda_Translate_Test::has( "Nota $u", Liberonda_Translate_Test::get( wp_parse_url( liberonda_translate_get_permalink( $id, 'it' ), PHP_URL_PATH ) )->body, 'visitors see the translated footnote' );

// 6. Changed fields.
$id = $make( "Sale 2025 $u", $p( "Buy $u" ), array( 'post_excerpt' => "Short $u" ) );
$sets( $id, array( 'title' => 'Saldi 2025', 'excerpt' => 'Breve', "Buy $u" => 'Compra' ), array( 'status' => 'publish' ) );
Liberonda_Translate_Test::same( 0, (int) $v->get( 'post', $id, 'it' )->pending, 'complete' );
$edit( $id, array( 'post_title' => "Sale 2026 $u", 'post_excerpt' => "Shorter $u" ) );
Liberonda_Translate_Test::same( 2, (int) $v->get( 'post', $id, 'it' )->pending, 'changed title and excerpt are reported' );
Liberonda_Translate_Test::same( array( true, true, false ), array_column( $linked->view( 'post', $id, 'it' )['rows'], 'stale' ), 'and shown' );
$page( $id, array( 'content' => $p( 'Compra ora' ) ), $hash( $id ) );
Liberonda_Translate_Test::same( 2, (int) $v->get( 'post', $id, 'it' )->pending, 'saving something else does not hide them' );
$sets( $id, array( 'title' => 'Saldi 2026', 'excerpt' => 'Breve' ) );
Liberonda_Translate_Test::same( 0, (int) $v->get( 'post', $id, 'it' )->pending, 'confirmed' );
$term = wp_insert_term( "Shoes $u", 'category' )['term_id'];
$linked->save( 'term', $term, 'it', array( 'rows' => array( array( 'key' => 'title', 'target' => 'Scarpe' ) ) ) );
wp_update_term( $term, 'category', array( 'name' => "Boots $u" ) );
Liberonda_Translate_Test::same( 1, (int) $v->get( 'term', $term, 'it' )->pending, 'renamed term is reported' );
wp_delete_term( $term, 'category' );
$id = $make( "English title $u", $p( "Body $u" ) );
$page( $id, array( 'content' => $p( 'Corpo' ) ), $hash( $id ) );
$x = $v->get( 'post', $id, 'it' );
Liberonda_Translate_Test::same( array( '', 1 ), array( $x->title, (int) $x->pending ), 'an untouched title is not stored as a translation' );

// 7. Preview in the classic editor.
$id = $make( "Classic $u", "Original $u" );
$html = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit&liberonda_translate_lang=it", $admin )->body;
preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', $html, $nonce );
$r = Liberonda_Translate_Test::get( '/wp-admin/post.php', $admin, array( 'method' => 'POST', 'body' => array( '_wpnonce' => $nonce[1] ?? '', 'action' => 'editpost', 'wp-preview' => 'dopreview', 'post_ID' => $id, 'post_type' => 'page', 'liberonda_translate_lang' => 'it', 'post_title' => 'Titolo it', 'content' => "Testo it $u" ) ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( false, wp_get_post_autosave( $id, 1 ), 'classic preview leaves no autosave on the original' );
Liberonda_Translate_Test::has( 'liberonda_translate_preview=1', $r->location, 'classic preview opens the translation' );

// 8. Sentences typed against an older original.
$id = $make( "Late $u", $p( "Sentence A $u", "Sentence B $u" ) );
$edit( $id, array( 'post_content' => $p( "Sentence A. $u", "Sentence B $u" ) ) );
$r = $sets( $id, array( "Sentence A $u" => "Frase A $u", "Sentence B $u" => 'Frase B' ) );
Liberonda_Translate_Test::same( array( Segmenter::hash( "Sentence A $u" ) ), $r['rejected'], 'late sentences are given back' );
Liberonda_Translate_Test::same( "Frase A $u", $known( "Sentence A $u" )['t'] ?? '', 'late sentences stay in the memory' );

// 9. History.
$id = $make( "History $u", $p( "Price 10 $u", "Same $u" ) );
$sets( $id, array( 'title' => 'T', "Price 10 $u" => 'Prezzo 10', "Same $u" => 'Uguale' ) );
$sets( $id, array( "Same $u" => 'SBAGLIATO' ) );
$edit( $id, array( 'post_content' => $p( "Price 20 $u", "Same $u" ) ) );
$copies = $v->history( 'post', $id, 'it' );
$old    = array_values( array_filter( $copies, static function ( $c ) { return false !== strpos( $c['data']['content'], 'Uguale' ); } ) )[0];
$r      = $linked->restore( 'post', $id, 'it', $old['data'] );
$x      = $v->get( 'post', $id, 'it' );
Liberonda_Translate_Test::same( array( $p( "Price 20 $u", 'Uguale' ), 1 ), array( trim( $x->content ), (int) $x->pending ), 'a restored copy follows the current original' );

// 11 and 12. Machine text.
$id = $make( "Machine $u", $p( "Alpha $u" ) );
$linked->save( 'post', $id, 'it', array( 'status' => 'publish', 'rows' => array( array( 'key' => 'title', 'target' => 'Macchina', 'machine' => true ), array( 'key' => Segmenter::hash( "Alpha $u" ), 'target' => "Alfa $u", 'machine' => true ) ) ) );
$page( $id, array( 'title' => 'Macchina rivista' ), $hash( $id ) );
$rows = $linked->view( 'post', $id, 'it' )['rows'];
Liberonda_Translate_Test::same( array( false, true ), array_column( $rows, 'machine' ), 'only what was edited counts as reviewed' );
Liberonda_Translate_Test::same( 1, (int) ( $known( "Alpha $u" )['m'] ?? 0 ), 'the memory knows it too' );
$edit( $id, array( 'post_content' => $p( "Alpha $u", "Beta $u" ) ) );
$settings = get_option( 'liberonda_translate_settings', array() );
add_filter( 'liberonda_translate_providers', static function ( $l ) { return $l + array( 'fake' => array( 'label' => 'Fake', 'fields' => array(), 'callback' => static function ( $t ) { return array_map( static function ( $x ) { return "auto: $x"; }, $t ); } ) ); } );
foreach ( array( 'draft', 'publish' ) as $status ) {
	update_option( 'liberonda_translate_settings', array( 'machine_provider' => 'fake', 'machine_status' => $status ) + (array) $settings );
	$r = Plugin::get( 'rest' )->machine_object( 'post', $id, 'it', true );
	Liberonda_Translate_Test::same( 'publish' === $status, false !== strpos( $v->get( 'post', $id, 'it' )->content, 'auto' ), "machine text on a live page: $status" );
}
update_option( 'liberonda_translate_settings', $settings );

// Very large tags.
$big = '<div data-x=' . str_repeat( 'a', 60000 ) . '><p>Inside</p></div>';
Liberonda_Translate_Test::same( array( 'Inside' ), array_values( Segmenter::extract( $big ) ), 'very large tags do not hide the text' );
Liberonda_Translate_Test::same( $big, Segmenter::apply( $big, array() ), 'and stay as they are' );
