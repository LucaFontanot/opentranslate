<?php
// phpcs:ignoreFile -- Test code.
use OpenTranslate\Plugin;
use OpenTranslate\Admin;
$v = Plugin::versions();
OT_Test::user( 'trans1', 'opentranslate_translator' );
OT_Test::user( 'sub1', 'subscriber' );
$login = static function ( $user, $pass ) {
	$r = OT_Test::get( '/wp-login.php', array( 'Cookie' => 'wordpress_test_cookie=WP%20Cookie%20check' ), array( 'method' => 'POST', 'body' => array( 'log' => $user, 'pwd' => $pass, 'testcookie' => 1 ) ) );
	return array( 'Cookie' => implode( '; ', array_map( static function ( $c ) { return strtok( $c, ';' ); }, (array) ( $r->headers['set-cookie'] ?? array() ) ) ) );
};
$admin = $login( 'admin', 'admin' );
$trans = $login( 'trans1', 'trans1' );
$sub   = $login( 'sub1', 'sub1' );

// A post type without REST uses the classic editor.
wp_mkdir_p( WPMU_PLUGIN_DIR );
$mu = WPMU_PLUGIN_DIR . '/ot-test-classic.php';
file_put_contents( $mu, "<?php add_action( 'init', function () { register_post_type( 'ot_classic', array( 'public' => true, 'label' => 'Classics', 'supports' => array( 'title', 'editor', 'excerpt' ) ) ); } );" );
register_post_type( 'ot_classic', array( 'public' => true, 'label' => 'Classics' ) );
$id   = OT_Test::post( array( 'post_type' => 'ot_classic', 'post_title' => 'Classic page', 'post_name' => 'classic-' . uniqid(), 'post_content' => "First paragraph\n\nSecond paragraph" ) );
$page = OT_Test::get( "/wp-admin/post.php?post=$id&action=edit&ot_lang=it", $admin );
OT_Test::has( 'ot-tabs is-classic', $page->body, 'classic editor has language tabs' );
OT_Test::has( 'name="ot_lang" value="it"', $page->body, 'classic form carries the language' );
preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', $page->body, $nonce );
$send = array( '_wpnonce' => $nonce[1] ?? '', 'action' => 'editpost', 'post_ID' => $id, 'post_type' => 'ot_classic', 'original_post_status' => 'publish', 'post_status' => 'publish', 'save' => 'Update' );
$r = OT_Test::get( '/wp-admin/post.php', $admin, array( 'method' => 'POST', 'body' => $send + array( 'ot_lang' => 'it', 'post_title' => "Pagina d'epoca", 'content' => "Primo \\ paragrafo\n\nSecondo paragrafo", 'excerpt' => 'Breve', 'ot_slug' => 'pagina-classica' ) ) );
OT_Test::has( 'ot_lang=it', $r->location, 'classic save stays in the language' );
wp_cache_flush_runtime();
$row = $v->get( 'post', $id, 'it' );
OT_Test::same( array( "Pagina d'epoca", 'Breve', 'pagina-classica' ), array( $row->title ?? '', $row->excerpt ?? '', $row->slug ?? '' ), 'classic save stored' );
OT_Test::has( 'Primo \\ paragrafo', $row->content ?? '', 'backslashes survive a classic save' );
OT_Test::same( 'Classic page', get_post_field( 'post_title', $id, 'raw' ), 'classic save keeps the original' );
$page = OT_Test::get( "/wp-admin/post.php?post=$id&action=edit&ot_lang=it", $admin );
OT_Test::has( 'Primo \\ paragrafo', $page->body, 'classic editor opens the version' );
$page = OT_Test::get( "/wp-admin/post.php?post=$id&action=edit", $admin );
OT_Test::has( 'First paragraph', $page->body, 'classic editor opens the original' );
unlink( $mu );
wp_delete_post( $id, true );

// Screens and roles.
$post = OT_Test::post( array( 'post_title' => 'Roles', 'post_content' => '<p>x</p>' ) );
$priv = OT_Test::post( array( 'post_title' => 'Hush private', 'post_content' => '<p>x</p>', 'post_status' => 'private' ) );
foreach ( array( '', '-strings', '-languages', '-settings' ) as $screen ) {
	OT_Test::same( 200, OT_Test::get( "/wp-admin/admin.php?page=opentranslate$screen", $admin )->code, "admin opens screen '$screen'" );
	OT_Test::same( 403, OT_Test::get( "/wp-admin/admin.php?page=opentranslate$screen", $sub )->code, "subscriber cannot open screen '$screen'" );
	OT_Test::same( '' === $screen || '-strings' === $screen ? 200 : 403, OT_Test::get( "/wp-admin/admin.php?page=opentranslate$screen", $trans )->code, "translator and screen '$screen'" );
}
$list = OT_Test::get( '/wp-admin/admin.php?page=opentranslate&kind=post:post&s=Hush', $trans )->body;
OT_Test::lacks( 'Hush private', $list, 'translator does not see private titles' );
OT_Test::has( 'Hush private', OT_Test::get( '/wp-admin/admin.php?page=opentranslate&kind=post:post&s=Hush', $admin )->body, 'admin sees private titles' );
OT_Test::lacks( 'Hush private', OT_Test::get( "/wp-admin/admin.php?page=opentranslate&object=post&id=$priv&lang=it", $trans )->body, 'translator cannot open a private post' );
$body = OT_Test::get( "/wp-admin/admin.php?page=opentranslate&object=post&id=$post&lang=all", $trans )->body;
OT_Test::has( '"lang":"all"', $body, 'all languages view opens' );
OT_Test::same( 403, OT_Test::rest( 'GET', "/opentranslate/v1/post/$priv/it", 'trans1' )->code, 'REST refuses a private post to a translator' );
foreach ( array( 'languages', 'settings', 'import', 'strings/scan' ) as $route ) {
	OT_Test::same( 403, OT_Test::rest( 'POST', "/opentranslate/v1/$route", 'trans1', array( 'languages' => array() ) )->code, "translator cannot post to $route" );
}

// To do filter and states.
$v->save( 'post', $post, 'it', array( 'title' => 'Ruoli', 'content' => '<p>y</p>', 'status' => 'publish', 'mode' => 'free', 'source_hash' => str_repeat( 'a', 32 ) ) );
OT_Test::lacks( ">Roles<", OT_Test::get( '/wp-admin/admin.php?page=opentranslate&kind=post:post&todo=it&s=Roles', $admin )->body, 'finished work leaves the to do list' );
wp_update_post( array( 'ID' => $post, 'post_content' => '<p>changed</p>' ) );
wp_cache_flush_runtime();
OT_Test::same( 'Original changed', Admin::state( $v->summary( 'post', $post )['it'] )[1], 'free version flagged when the original changes' );
OT_Test::same( '<p>y</p>', $v->get( 'post', $post, 'it' )->content, 'free version keeps its text' );
OT_Test::has( '>Roles<', OT_Test::get( '/wp-admin/admin.php?page=opentranslate&kind=post:post&todo=it&s=Roles', $admin )->body, 'and it is back on the to do list' );

// Keys are never sent to the browser.
$old = get_option( 'opentranslate_credentials' );
OT_Test::rest( 'POST', '/opentranslate/v1/settings', 'admin', array( 'credentials' => array( 'deepl' => array( 'key' => 'test-secret-123' ) ) ) );
wp_cache_flush_runtime();
OT_Test::same( 'test-secret-123', get_option( 'opentranslate_credentials' )['deepl']['key'] ?? '', 'key stored' );
OT_Test::lacks( 'test-secret-123', OT_Test::get( '/wp-admin/admin.php?page=opentranslate-settings', $admin )->body, 'key not printed' );
OT_Test::rest( 'POST', '/opentranslate/v1/settings', 'admin', array( 'credentials' => array( 'deepl' => array( 'key' => '••••••••' ) ) ) );
wp_cache_flush_runtime();
OT_Test::same( 'test-secret-123', get_option( 'opentranslate_credentials' )['deepl']['key'] ?? '', 'masked key means unchanged' );
false === $old ? delete_option( 'opentranslate_credentials' ) : update_option( 'opentranslate_credentials', $old, false );
wp_delete_post( $post, true );
wp_delete_post( $priv, true );
