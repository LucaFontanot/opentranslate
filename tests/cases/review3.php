<?php
// phpcs:ignoreFile -- Test code.
/**
 * What the review of WordPress.org asked for: counts and searches that reveal nothing, markup that only
 * trusted people may publish, nonces, paths, calls to WordPress.org and styles.
 */

use Liberonda\Translate\Admin;
use Liberonda\Translate\API;
use Liberonda\Translate\Install;
use Liberonda\Translate\Plugin;

( static function () {
global $wpdb;
wp_set_current_user( 1 );
$v   = Plugin::versions();
$l   = Plugin::languages();
$u   = uniqid( 'r' );
$as  = static function ( $login, $callback ) {
	wp_set_current_user( get_user_by( 'login', $login )->ID );
	try { return $callback(); } finally { wp_set_current_user( 1 ); }
};
$bad    = '<script>alert(1)</script>';
$frame  = '<iframe src="//evil.test"></iframe>';
$author = Liberonda_Translate_Test::user( 'rev_author', 'author' );
$trans  = Liberonda_Translate_Test::user( 'rev_trans', 'liberonda_translate_translator' );
// Edits the posts of others, but not the private ones.
$half = get_userdata( Liberonda_Translate_Test::user( 'rev_half', 'liberonda_translate_translator' ) );
$half->add_cap( 'edit_posts' );
$half->add_cap( 'edit_others_posts' );

/* Counts and searches. */
$public  = Liberonda_Translate_Test::post( array( 'post_title' => "Open $u" ) );
$private = Liberonda_Translate_Test::post( array( 'post_title' => "Merger $u", 'post_status' => 'private' ) );
$locked  = Liberonda_Translate_Test::post( array( 'post_title' => "Locked $u", 'post_password' => 'x' ) );
$admin   = new Admin();
foreach ( array( 'rev_half', 'rev_trans', 'rev_author' ) as $login ) {
	foreach ( array( "Merger $u", "Locked $u" ) as $title ) {
		$found = $as( $login, static function () use ( $admin, $title ) { return $admin->find_posts( 'post', '', $title, 1 ); } );
		Liberonda_Translate_Test::same( array( 0, 0 ), array( (int) $found['total'], count( $found['items'] ) ), "$login: a search does not reveal $title" );
	}
}
$found = $as( 'rev_trans', static function () use ( $admin, $u ) { return $admin->find_posts( 'post', '', $u, 1 ); } );
Liberonda_Translate_Test::same( array( 1, 1 ), array( (int) $found['total'], count( $found['items'] ) ), 'total and items agree' );
Liberonda_Translate_Test::same( 1, (int) $admin->find_posts( 'post', '', "Merger $u", 1 )['total'], 'an administrator finds the private post' );
if ( function_exists( 'wp_get_ability' ) ) {
	$r = $as( 'rev_half', static function () use ( $u ) { return wp_get_ability( 'liberonda-translate/find-content' )->execute( array( 'name' => 'post', 'search' => "Merger $u" ) ); } );
	Liberonda_Translate_Test::same( array( 0, 0, array() ), array( (int) $r['total'], $r['pages'], $r['items'] ), 'find-content: nothing about a private post' );
}

/* Markup, on every way in. */
$before = get_option( 'liberonda_translate_settings', array() );
update_option( 'liberonda_translate_settings', array( 'meta_keys' => '_lbt_review' ) + (array) $before );
do_action( 'liberonda_translate_reset_meta' );
$new   = static function () use ( $author, $u ) {
	return Liberonda_Translate_Test::post( array( 'post_title' => 'Own ' . uniqid(), 'post_author' => $author, 'post_content' => "<!-- wp:paragraph -->\n<p>Line $u</p>\n<!-- /wp:paragraph -->" ) );
};
$dirty = static function ( $text ) { return false !== stripos( (string) $text, '<script' ) || false !== stripos( (string) $text, '<iframe' ); };
$clean = static function ( $id, $label ) use ( $wpdb, $dirty, $v ) {
	wp_cache_flush_runtime();
	$row = $v->whole( 'post', $id, 'it' );
	if ( ! $row ) {
		Liberonda_Translate_Test::ok( false, "$label: a version was stored" );
		return;
	}
	$meta = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE object_id = %d', Install::table( 'meta' ), $id ) );
	$map  = stripslashes( (string) $row->segments );
	Liberonda_Translate_Test::same( false, $dirty( implode( ' ', array_merge( array( $row->title, $row->content, $row->excerpt, $map ), $meta ) ) ), "$label: no script is stored" );
};

$id = $new();
$as( 'rev_author', static function () use ( $id, $bad, $frame, $u ) {
	API::save_translation( $id, 'it', array( 'title' => "T$bad", 'excerpt' => "E$bad", 'sentences' => array( array( 'source' => "Line $u", 'target' => "Riga$bad" ) ) ) );
} );
$clean( $id, 'API sentences' );

$id = $new();
$as( 'rev_author', static function () use ( $id, $bad, $frame ) { API::save_translation( $id, 'it', array( 'content' => "<p>x</p>$bad$frame" ) ); } );
$clean( $id, 'API content' );

$id = $new();
$as( 'rev_author', static function () use ( $id, $bad ) {
	Plugin::get( 'linked' )->save( 'post', $id, 'it', array( 'rows' => array( array( 'key' => 'title', 'target' => "T$bad" ) ), 'status' => 'publish' ) );
} );
$clean( $id, 'Segments view' );

$id = $new();
$r  = Liberonda_Translate_Test::rest( 'POST', "/wp/v2/posts/$id?lang=it", 'rev_author', array( 'title' => "T$bad", 'content' => "<p>x</p>$bad$frame" ) );
Liberonda_Translate_Test::same( 200, $r->code, 'REST ?lang= saves' );
$clean( $id, 'REST ?lang=' );

$id = $new();
$r  = Liberonda_Translate_Test::rest( 'POST', "/wp/v2/posts/$id", 'rev_author', array( 'title' => "T$bad", 'content' => "<p>x</p>$bad$frame" ), array( 'X-Liberonda-Translate' => "it:$id" ) );
Liberonda_Translate_Test::same( 200, $r->code, 'Page view saves' );
$clean( $id, 'Page view' );

if ( function_exists( 'wp_get_ability' ) ) {
	$id = $new();
	$as( 'rev_author', static function () use ( $id, $bad ) { wp_get_ability( 'liberonda-translate/save-content' )->execute( array( 'id' => $id, 'language' => 'it', 'title' => "T$bad", 'content' => "<p>x</p>$bad" ) ); } );
	$clean( $id, 'ability' );
}

// Custom fields of the Page view. WordPress does not filter those.
$editing = Plugin::get( 'editing' );
$context = static function ( $value ) use ( $editing ) {
	( static function () use ( $editing, $value ) {
		$editing->context = $value;
		$editing->allowed = (bool) $value;
	} )->bindTo( null, get_class( $editing ) )();
};
$id = $new();
$v->save( 'post', $id, 'it', array( 'title' => 'Titolo' ) );
$as( 'rev_author', static function () use ( $editing, $context, $id, $bad ) {
	$context( array( 'id' => $id, 'lang' => 'it', 'draft' => false, 'source' => '' ) );
	$editing->write_meta( null, $id, '_lbt_review', wp_slash( "M$bad" ) );
	$context( null );
} );
$clean( $id, 'custom field' );

// An earlier copy written by an administrator.
$id = $new();
$v->save( 'post', $id, 'it', array( 'title' => "Old$bad", 'content' => "<p>old</p>$bad", 'mode' => 'free' ) );
$v->save( 'post', $id, 'it', array( 'title' => 'New', 'content' => '<p>new</p>', 'mode' => 'free' ) );
$copy = $v->history( 'post', $id, 'it' )[0]['data'] ?? array();
Liberonda_Translate_Test::ok( $dirty( $copy['title'] ?? '' ), 'the history holds the script' );
$as( 'rev_author', static function () use ( $id, $copy ) { Plugin::get( 'linked' )->restore( 'post', $id, 'it', $copy ); } );
$clean( $id, 'history' );

// What another plugin had stored.
$id  = $new();
$add = new ReflectionMethod( Liberonda\Translate\Import\Polylang::class, 'add_version' );
$add->setAccessible( true );
$as( 'rev_author', static function () use ( $add, $id, $bad ) {
	$add->invoke( new Liberonda\Translate\Import\Polylang(), 'post', $id, 'it', array( 'title' => "T$bad", 'content' => "<p>x</p>$bad" ), false, array( '_lbt_review' => "M$bad" ) );
} );
$clean( $id, 'importer' );
update_option( 'liberonda_translate_settings', $before );
do_action( 'liberonda_translate_reset_meta' );

/* JSON is read as whoever uses it reads it. */
$as( 'rev_author', static function () {
	$escaped = '\\u003cscript>alert(1)\\u003c/script>';
	foreach ( array( " [\"$escaped\"]", "\n{\"a\":{\"b\":\"$escaped\"}}", "\"$escaped\"" ) as $json ) {
		$decoded = wp_json_encode( json_decode( Liberonda\Translate\Linked::clean_value( $json ) ), JSON_UNESCAPED_SLASHES );
		Liberonda_Translate_Test::lacks( '<script', $decoded, 'no script hides in JSON ' . trim( substr( $json, 0, 3 ) ) );
	}
	Liberonda_Translate_Test::same( '{"settings":{},"list":[],"text":"<b>x</b>"}', Liberonda\Translate\Linked::clean_value( ' {"settings":{}, "list":[], "text":"<b>x</b>"}' ), 'JSON is written again, objects stay objects' );
	Liberonda_Translate_Test::same( '[gallery ids="1"]', Liberonda\Translate\Linked::clean_value( '[gallery ids="1"]' ), 'a shortcode is not JSON' );
	// Removing a tag must not uncover JSON.
	foreach ( array( '<x>{"a":"' . $escaped . '"}', '[<x>"' . $escaped . '"]', '<x><y></y>"' . $escaped . '"' ) as $json ) {
		$kept = Liberonda\Translate\Linked::clean_value( $json );
		$read = var_export( array( $kept, json_decode( $kept, true ) ), true );
		Liberonda_Translate_Test::ok( false === stripos( $read, '<script' ) && false === stripos( $kept, 'u003cscript' ), "no script is left behind a tag: $json" );
	}
	foreach ( array( '<<x>x>{"a":"' . $escaped . '"}' ) as $json ) {
		$kept = Liberonda\Translate\Linked::clean_value( $json );
		Liberonda_Translate_Test::same( null, json_decode( $kept ), 'what is left of two tags is not JSON' );
	}
	// What cannot be read or written as it is read elsewhere.
	foreach ( array(
		'a number too large' => '{"n":1e999,"a":"' . $escaped . '"}',
		'a key of zero byte' => '{"\u0000k":1,"a":"' . $escaped . '"}',
		'a key with markup'  => '{"' . $escaped . '":1}',
		'a key used twice'   => '{"a":"<script>alert(1)</script>","a":"x"}',
		'a lone surrogate'   => '["\ud800","' . $escaped . '"]',
		'too deep'           => str_repeat( '[', 600 ) . '"' . $escaped . '"' . str_repeat( ']', 600 ),
	) as $what => $json ) {
		$kept = Liberonda\Translate\Linked::clean_value( $json );
		$read = var_export( array( $kept, json_decode( $kept, true, 1000 ) ), true );
		Liberonda_Translate_Test::ok( false === stripos( $read, '<script' ) && false === stripos( $kept, 'u003cscript' ), "no script hides behind $what" );
	}
} );

/* Short texts are escaped when they are printed, whoever stored them. */
$id = $new();
$v->save( 'post', $id, 'it', array( 'title' => "Titolo <em>uno</em>$bad", 'content' => '<p>x</p>', 'excerpt' => "Riassunto$bad", 'status' => 'publish' ) );
$title = $l->in( 'it', static function () use ( $id ) { return apply_filters( 'the_title', 'Original', $id ); } );
Liberonda_Translate_Test::has( '<em>uno</em>', $title, 'a title keeps harmless markup' );
Liberonda_Translate_Test::lacks( '<script', $title, 'and loses scripts' );

/* A form of the editor without its nonce stores nothing. */
$id = $new();
$v->save( 'post', $id, 'it', array( 'title' => 'Prima', 'content' => '<p>Prima</p>', 'mode' => 'free' ) );
$posted = $_POST;
$context( array( 'id' => $id, 'lang' => 'it', 'draft' => false, 'source' => '' ) );
$post  = get_post( $id );
$_POST = array( 'liberonda_translate_lang' => 'it', 'post_title' => 'Forged', 'content' => 'Forged' );
$data  = $editing->divert( array( 'post_type' => 'post', 'post_title' => 'Forged', 'post_content' => 'Forged', 'post_excerpt' => '', 'post_name' => 'forged' ), array( 'ID' => $id ) );
$context( null );
$_POST = $posted;
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( 'Prima', $v->get( 'post', $id, 'it' )->title, 'no nonce, no change of the version' );
Liberonda_Translate_Test::same( $post->post_title, wp_unslash( $data['post_title'] ), 'nor of the original' );

/* Scanning stays inside the plugins. */
$dir = WP_CONTENT_DIR . "/lbt-outside-$u";
wp_mkdir_p( $dir );
file_put_contents( "$dir/a.php", "<?php __( 'Outside $u', 'x' );" );
$outside = "plugin:../lbt-outside-$u/a.php";
$listed  = static function ( $list ) use ( $outside ) { return $list + array( $outside => 'Outside' ); };
add_filter( 'liberonda_translate_string_sources', $listed );
Plugin::get( 'strings' )->scan( $outside );
remove_filter( 'liberonda_translate_string_sources', $listed );
unlink( "$dir/a.php" );
rmdir( $dir );
Liberonda_Translate_Test::same( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE original = %s', Install::table( 'strings' ), "Outside $u" ) ), 'a file outside the plugins is not read' );

/* WordPress.org is contacted only when asked. */
$keep  = array_values( $l->all() );
$calls = array();
$watch = static function ( $answer, $args, $url ) use ( &$calls ) {
	$calls[] = $url;
	return new WP_Error( 'lbt_offline', 'offline' );
};
add_filter( 'pre_http_request', $watch, 10, 3 );
$add_language = static function ( $extra ) use ( $keep ) {
	$request = new WP_REST_Request( 'POST', '/liberonda-translate/v1/languages' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $extra + array( 'languages' => array_merge( $keep, array( Liberonda\Translate\Languages::from_locale( 'fr_FR' ) ) ) ) ) );
	return rest_do_request( $request );
};
$asked = static function () use ( &$calls ) { return count( preg_grep( '#api\.wordpress\.org/translations|downloads\.wordpress\.org/translation#', $calls ) ); };
delete_site_transient( 'available_translations' );
Liberonda_Translate_Test::same( 200, $add_language( array() )->get_status(), 'a language is added' );
Liberonda_Translate_Test::same( 0, $asked(), 'without contacting WordPress.org' );
$l->save( $keep );
delete_site_transient( 'available_translations' );
$add_language( array( 'packs' => true ) );
Liberonda_Translate_Test::ok( $asked() > 0, 'and with it, when asked' );
remove_filter( 'pre_http_request', $watch, 10 );
$l->save( $keep );

/* No style is printed by hand. */
ob_start();
set_current_screen( 'post' );
$context( array( 'id' => $public, 'lang' => 'it', 'draft' => false, 'source' => '' ) );
( new Admin() )->classic_tabs( get_post( $public ) );
$html = ob_get_clean();
$context( null );
set_current_screen( 'front' );
Liberonda_Translate_Test::has( 'is-active" aria-current="page" href=', $html, 'the classic editor has its tabs' );
Liberonda_Translate_Test::lacks( '<style', $html, 'and no style of its own' );
} )();
