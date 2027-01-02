<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Admin;
$v = Plugin::versions();
Liberonda_Translate_Test::user( 'trans1', 'liberonda_translate_translator' );
Liberonda_Translate_Test::user( 'sub1', 'subscriber' );
$login = static function ( $user, $pass ) {
	$r = Liberonda_Translate_Test::get( '/wp-login.php', array( 'Cookie' => 'wordpress_test_cookie=WP%20Cookie%20check' ), array( 'method' => 'POST', 'body' => array( 'log' => $user, 'pwd' => $pass, 'testcookie' => 1 ) ) );
	return array( 'Cookie' => implode( '; ', array_map( static function ( $c ) { return strtok( $c, ';' ); }, (array) ( $r->headers['set-cookie'] ?? array() ) ) ) );
};
$admin = $login( 'admin', 'admin' );
$trans = $login( 'trans1', 'trans1' );
$sub   = $login( 'sub1', 'sub1' );

// A post type without REST uses the classic editor.
wp_mkdir_p( WPMU_PLUGIN_DIR );
$mu = WPMU_PLUGIN_DIR . '/lbt-test-classic.php';
file_put_contents( $mu, "<?php add_action( 'init', function () { register_post_type( 'liberonda_translate_classic', array( 'public' => true, 'label' => 'Classics', 'supports' => array( 'title', 'editor', 'excerpt' ) ) ); } );" );
register_post_type( 'liberonda_translate_classic', array( 'public' => true, 'label' => 'Classics' ) );
$id   = Liberonda_Translate_Test::post( array( 'post_type' => 'liberonda_translate_classic', 'post_title' => 'Classic page', 'post_name' => 'classic-' . uniqid(), 'post_content' => "First paragraph\n\nSecond paragraph" ) );
$page = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit&liberonda_translate_lang=it", $admin );
Liberonda_Translate_Test::has( 'lbt-tabs is-classic', $page->body, 'classic editor has language tabs' );
Liberonda_Translate_Test::has( 'name="liberonda_translate_lang" value="it"', $page->body, 'classic form carries the language' );
preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', $page->body, $nonce );
$send = array( '_wpnonce' => $nonce[1] ?? '', 'action' => 'editpost', 'post_ID' => $id, 'post_type' => 'liberonda_translate_classic', 'original_post_status' => 'publish', 'post_status' => 'publish', 'save' => 'Update' );
$r = Liberonda_Translate_Test::get( '/wp-admin/post.php', $admin, array( 'method' => 'POST', 'body' => $send + array( 'liberonda_translate_lang' => 'it', 'post_title' => "Pagina d'epoca", 'content' => "Primo \\ paragrafo\n\nSecondo paragrafo", 'excerpt' => 'Breve', 'liberonda_translate_slug' => 'pagina-classica' ) ) );
Liberonda_Translate_Test::has( 'liberonda_translate_lang=it', $r->location, 'classic save stays in the language' );
wp_cache_flush_runtime();
$row = $v->get( 'post', $id, 'it' );
Liberonda_Translate_Test::same( array( "Pagina d'epoca", 'Breve', 'pagina-classica' ), array( $row->title ?? '', $row->excerpt ?? '', $row->slug ?? '' ), 'classic save stored' );
Liberonda_Translate_Test::has( 'Primo \\ paragrafo', $row->content ?? '', 'backslashes survive a classic save' );
Liberonda_Translate_Test::same( 'Classic page', get_post_field( 'post_title', $id, 'raw' ), 'classic save keeps the original' );
$page = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit&liberonda_translate_lang=it", $admin );
Liberonda_Translate_Test::has( 'Primo \\ paragrafo', $page->body, 'classic editor opens the version' );
$page = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit", $admin );
Liberonda_Translate_Test::has( 'First paragraph', $page->body, 'classic editor opens the original' );
unlink( $mu );
wp_delete_post( $id, true );

// Screens and roles.
$post = Liberonda_Translate_Test::post( array( 'post_title' => 'Roles', 'post_content' => '<p>x</p>' ) );
$priv = Liberonda_Translate_Test::post( array( 'post_title' => 'Hush private', 'post_content' => '<p>x</p>', 'post_status' => 'private' ) );
foreach ( array( '', '-strings', '-languages', '-settings' ) as $screen ) {
	Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::get( "/wp-admin/admin.php?page=liberonda-translate$screen", $admin )->code, "admin opens screen '$screen'" );
	Liberonda_Translate_Test::same( 403, Liberonda_Translate_Test::get( "/wp-admin/admin.php?page=liberonda-translate$screen", $sub )->code, "subscriber cannot open screen '$screen'" );
	Liberonda_Translate_Test::same( '' === $screen || '-strings' === $screen ? 200 : 403, Liberonda_Translate_Test::get( "/wp-admin/admin.php?page=liberonda-translate$screen", $trans )->code, "translator and screen '$screen'" );
}
$list = Liberonda_Translate_Test::get( '/wp-admin/admin.php?page=liberonda-translate&kind=post:post&s=Hush', $trans )->body;
Liberonda_Translate_Test::lacks( 'Hush private', $list, 'translator does not see private titles' );
Liberonda_Translate_Test::has( 'Hush private', Liberonda_Translate_Test::get( '/wp-admin/admin.php?page=liberonda-translate&kind=post:post&s=Hush', $admin )->body, 'admin sees private titles' );
Liberonda_Translate_Test::lacks( 'Hush private', Liberonda_Translate_Test::get( "/wp-admin/admin.php?page=liberonda-translate&object=post&id=$priv&lang=it", $trans )->body, 'translator cannot open a private post' );
$body = Liberonda_Translate_Test::get( "/wp-admin/admin.php?page=liberonda-translate&object=post&id=$post&lang=all", $trans )->body;
Liberonda_Translate_Test::has( '"lang":"all"', $body, 'all languages view opens' );
Liberonda_Translate_Test::same( 403, Liberonda_Translate_Test::rest( 'GET', "/liberonda-translate/v1/post/$priv/it", 'trans1' )->code, 'REST refuses a private post to a translator' );
foreach ( array( 'languages', 'settings', 'import', 'strings/scan' ) as $route ) {
	Liberonda_Translate_Test::same( 403, Liberonda_Translate_Test::rest( 'POST', "/liberonda-translate/v1/$route", 'trans1', array( 'languages' => array() ) )->code, "translator cannot post to $route" );
}

// To do filter and states.
$v->save( 'post', $post, 'it', array( 'title' => 'Ruoli', 'content' => '<p>y</p>', 'status' => 'publish', 'mode' => 'free', 'source_hash' => str_repeat( 'a', 32 ) ) );
Liberonda_Translate_Test::lacks( ">Roles<", Liberonda_Translate_Test::get( '/wp-admin/admin.php?page=liberonda-translate&kind=post:post&todo=it&s=Roles', $admin )->body, 'finished work leaves the to do list' );
wp_update_post( array( 'ID' => $post, 'post_content' => '<p>changed</p>' ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( 'Original changed', Admin::state( $v->summary( 'post', $post )['it'] )[1], 'free version flagged when the original changes' );
Liberonda_Translate_Test::same( '<p>y</p>', $v->get( 'post', $post, 'it' )->content, 'free version keeps its text' );
Liberonda_Translate_Test::has( '>Roles<', Liberonda_Translate_Test::get( '/wp-admin/admin.php?page=liberonda-translate&kind=post:post&todo=it&s=Roles', $admin )->body, 'and it is back on the to do list' );

// Keys are never sent to the browser.
$old = get_option( 'liberonda_translate_credentials' );
Liberonda_Translate_Test::rest( 'POST', '/liberonda-translate/v1/settings', 'admin', array( 'credentials' => array( 'deepl' => array( 'key' => 'test-secret-123' ) ) ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( 'test-secret-123', get_option( 'liberonda_translate_credentials' )['deepl']['key'] ?? '', 'key stored' );
Liberonda_Translate_Test::lacks( 'test-secret-123', Liberonda_Translate_Test::get( '/wp-admin/admin.php?page=liberonda-translate-settings', $admin )->body, 'key not printed' );
Liberonda_Translate_Test::rest( 'POST', '/liberonda-translate/v1/settings', 'admin', array( 'credentials' => array( 'deepl' => array( 'key' => '••••••••' ) ) ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( 'test-secret-123', get_option( 'liberonda_translate_credentials' )['deepl']['key'] ?? '', 'masked key means unchanged' );
false === $old ? delete_option( 'liberonda_translate_credentials' ) : update_option( 'liberonda_translate_credentials', $old, false );
wp_delete_post( $post, true );
wp_delete_post( $priv, true );
