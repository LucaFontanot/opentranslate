<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Plugin;
$v = Plugin::versions();
$l = Plugin::languages();
Liberonda_Translate_Test::user( 'editor1', 'editor' ); Liberonda_Translate_Test::user( 'trans1', 'liberonda_translate_translator' );
$contrib = Liberonda_Translate_Test::user( 'contrib1', 'contributor' );
$key     = '_liberonda_translate_test_label';
$before  = get_option( 'liberonda_translate_settings', array() );
update_option( 'liberonda_translate_settings', array( 'meta_keys' => $key ) + (array) $before );

// A draft version never leaks through the header, wherever it is sent.
$id = Liberonda_Translate_Test::post( array( 'post_title' => 'Leak', 'post_content' => '<p>Public</p>', 'post_name' => 'leak-' . uniqid() ) );
update_post_meta( $id, $key, 'public label' );
$v->save( 'post', $id, 'it', array( 'title' => 'SEGRETO', 'content' => 'SEGRETO', 'status' => 'draft' ) );
$v->set_meta( 'post', $id, 'it', $key, 'SEGRETO' );
$path = str_replace( home_url(), '', get_permalink( $id ) );
Liberonda_Translate_Test::lacks( 'SEGRETO', Liberonda_Translate_Test::get( $path, array( 'X-Liberonda-Translate' => "it:$id" ) )->body, 'header ignored on normal pages' );
$r = Liberonda_Translate_Test::get( "/wp-json/wp/v2/posts/$id", array( 'X-Liberonda-Translate' => "it:$id" ) );
Liberonda_Translate_Test::same( 401 === $r->code || 403 === $r->code, true, 'anonymous REST request with a language refused' );
Liberonda_Translate_Test::lacks( 'SEGRETO', $r->body, 'nothing leaks in the refusal' );

// People who cannot publish only prepare drafts, and do not teach the memory.
$text = 'Sentence ' . uniqid();
$own  = Liberonda_Translate_Test::post( array( 'post_title' => 'Mine', 'post_status' => 'draft', 'post_author' => $contrib, 'post_content' => "<!-- wp:paragraph --><p>$text</p><!-- /wp:paragraph -->" ) );
$r    = Liberonda_Translate_Test::rest( 'POST', "/wp/v2/posts/$own", 'contrib1', array( 'title' => 'Mio', 'content' => '<!-- wp:paragraph --><p>Comprate qui</p><!-- /wp:paragraph -->' ), array( 'X-Liberonda-Translate' => "it:$own" ) );
Liberonda_Translate_Test::same( 200, $r->code, 'contributor translates an own draft' );
Liberonda_Translate_Test::rest( 'POST', "/liberonda-translate/v1/post/$own/it/status", 'contrib1', array( 'status' => 'publish' ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( 'draft', $v->get( 'post', $own, 'it' )->status ?? '', 'contributor cannot publish a version' );
Liberonda_Translate_Test::same( array(), Plugin::get( 'memory' )->find( 'it', array( $text ) ), 'contributor cannot write the shared memory' );
$r = Liberonda_Translate_Test::rest( 'POST', "/wp/v2/posts/$id", 'editor1', array( 'title' => 'Nuovo' ), array( 'X-Liberonda-Translate' => "de:$id:draft" ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( 'draft', $v->get( 'post', $id, 'de' )->status ?? '', 'first save as a draft when asked' );

// Hidden languages serve nothing to visitors.
$list = array_values( $l->all() );
$hide = $list; foreach ( $hide as &$x ) { if ( 'it' === $x['code'] ) { $x['live'] = false; } } unset( $x );
$v->save( 'post', $id, 'it', array( 'status' => 'publish', 'slug' => 'segreto-' . uniqid() ) );
$l->save( $hide );
$r = Liberonda_Translate_Test::get( '/it' . $path );
Liberonda_Translate_Test::same( 404, $r->code, 'hidden language is not found' );
foreach ( array( '/it' . $path, '/it/feed/', "/it/wp-json/wp/v2/posts/$id", '/it/wp-json/wp/v2/posts?search=SEGRETO' ) as $url ) {
	Liberonda_Translate_Test::lacks( '>SEGRETO', str_replace( array( '"SEGRETO', '[SEGRETO' ), '>SEGRETO', Liberonda_Translate_Test::get( $url )->body ), "hidden language leaks nothing at $url" );
}
Liberonda_Translate_Test::lacks( trim( $path, '/' ), Liberonda_Translate_Test::get( '/it/?s=SEGRETO' )->body, 'search does not reveal hidden text' );
$l->save( $list );

// Strings are printed in unknown places.
global $wpdb;
$strings = Plugin::get( 'strings' );
$u       = uniqid();
$strings->add( array( array( "Hello %s $u", 'demo' ), array( "Search $u", 'demo' ), array( "Read <b>more</b> $u", 'demo' ) ) );
$sid = static function ( $o ) use ( $wpdb ) { return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE original = %s', Liberonda\Translate\Install::table( 'strings' ), $o ) ); };
$get = static function ( $i ) use ( $wpdb ) { return $wpdb->get_var( $wpdb->prepare( 'SELECT translation FROM %i WHERE string_id = %d', Liberonda\Translate\Install::table( 'string_translations' ), $i ) ); };
$send = static function ( $o, $t, $who = 'trans1' ) use ( $sid ) { return Liberonda_Translate_Test::rest( 'POST', '/liberonda-translate/v1/strings', $who, array( 'lang' => 'it', 'items' => array( array( 'id' => $sid( $o ), 'translation' => $t ) ) ) )->data; };
$send( "Search $u", 'Cerca" onfocus="alert(1)' );
Liberonda_Translate_Test::lacks( '"', $get( $sid( "Search $u" ) ), 'translator cannot break out of an attribute' );
$send( "Search $u", "L'utente" );
Liberonda_Translate_Test::same( 'L’utente', $get( $sid( "Search $u" ) ), 'apostrophes stay readable' );
Liberonda_Translate_Test::same( array(), $send( "Hello %s $u", 'Ciao %s %d', 'editor1' )['saved'], 'extra placeholders refused' );
Liberonda_Translate_Test::same( 1, count( $send( "Hello %s $u", 'Ciao %s' )['saved'] ), 'right placeholders accepted' );
Liberonda_Translate_Test::same( array(), $send( "Read <b>more</b> $u", 'Leggi <a href="//evil.test">qui</a>' )['saved'], 'new tags refused' );
Liberonda_Translate_Test::same( 1, count( $send( "Read <b>more</b> $u", 'Leggi <b>altro</b>' )['saved'] ), 'same tags accepted' );

// Meta boxes of the block editor post no text: the version must not change.
wp_set_current_user( 1 );
$login  = Liberonda_Translate_Test::get( '/wp-login.php', array( 'Cookie' => 'wordpress_test_cookie=WP%20Cookie%20check' ), array( 'method' => 'POST', 'body' => array( 'log' => 'admin', 'pwd' => 'admin', 'testcookie' => 1 ) ) );
$cookie = implode( '; ', array_map( static function ( $c ) { return strtok( $c, ';' ); }, (array) ( $login->headers['set-cookie'] ?? array() ) ) );
$v->save( 'post', $id, 'it', array( 'title' => 'Titolo', 'content' => '<p>Testo</p>' ) );
$page = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit&liberonda_translate_lang=it", array( 'Cookie' => $cookie ) );
Liberonda_Translate_Test::same( 200, $page->code, 'editor opens in Italian' );
if ( preg_match( '/name=\\\\?"_wpnonce\\\\?" value=\\\\?"([a-f0-9]+)/', $page->body, $m ) ) {
	Liberonda_Translate_Test::get( '/wp-admin/post.php?meta-box-loader=1&_locale=user', array( 'Cookie' => $cookie ), array( 'method' => 'POST', 'body' => array( '_wpnonce' => $m[1], 'action' => 'editpost', 'post_ID' => $id, 'post_type' => 'post', 'user_ID' => 1, 'liberonda_translate_lang' => 'it' ) ) );
	wp_cache_flush_runtime();
	Liberonda_Translate_Test::same( 'Titolo|<p>Testo</p>', $v->get( 'post', $id, 'it' )->title . '|' . $v->get( 'post', $id, 'it' )->content, 'meta box save keeps the version' );
	Liberonda_Translate_Test::same( 'Leak', get_post_field( 'post_title', $id, 'raw' ), 'meta box save keeps the original' );
} else {
	Liberonda_Translate_Test::ok( false, 'meta box nonce found' );
}
update_option( 'liberonda_translate_settings', $before );
