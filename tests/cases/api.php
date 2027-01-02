<?php
// phpcs:ignoreFile -- Test code.
/**
 * Public API, ?lang= in REST writes, and the tools for assistants.
 */

use Liberonda\Translate\API;
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Segmenter;

( static function () {
wp_set_current_user( 1 );
$u    = uniqid( 'a' );
$p    = static function ( ...$texts ) { return implode( "\n\n", array_map( static function ( $t ) { return "<!-- wp:paragraph -->\n<p>$t</p>\n<!-- /wp:paragraph -->"; }, $texts ) ); };
$make = static function ( $title, $content, $extra = array() ) { return Liberonda_Translate_Test::post( $extra + array( 'post_type' => 'page', 'post_title' => $title, 'post_name' => 'api-' . uniqid(), 'post_content' => $content ) ); };
$raw  = static function ( $id ) { wp_cache_flush_runtime(); return WP_Post::get_instance( $id ); };
$code = static function ( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : 'no error'; };
Liberonda_Translate_Test::user( 'api_author', 'author' );
Liberonda_Translate_Test::user( 'api_contrib', 'contributor' );
Liberonda_Translate_Test::user( 'api_reader', 'subscriber' );
Liberonda_Translate_Test::user( 'api_trans', 'liberonda_translate_translator' );

/* Languages. */
Liberonda_Translate_Test::same( 'en', API::get_default_language(), 'default language' );
Liberonda_Translate_Test::same( 'en', API::get_current_language(), 'current language' );
Liberonda_Translate_Test::same( array( 'en', 'it', 'de' ), array_keys( API::get_languages() ), 'languages' );
Liberonda_Translate_Test::same( array( true, false ), array_column( array_slice( API::get_languages(), 0, 2 ), 'default' ), 'which is the default' );
Liberonda_Translate_Test::same( false, API::switch_language( 'xx' ), 'unknown language is refused' );
Liberonda_Translate_Test::same( false, API::restore_language(), 'nothing to restore' );
API::switch_language( 'it' );
API::switch_language( 'de' );
Liberonda_Translate_Test::same( 'de', API::get_current_language(), 'switched' );
API::restore_language();
Liberonda_Translate_Test::same( 'it', API::get_current_language(), 'nested restore' );
API::restore_language();
Liberonda_Translate_Test::same( 'en', API::get_current_language(), 'restored' );
Liberonda_Translate_Test::same( 'it', API::in_language( 'it', array( API::class, 'get_current_language' ) ), 'in_language' );
Liberonda_Translate_Test::same( 'liberonda_translate_language', $code( API::in_language( 'xx', '__return_true' ) ), 'in_language with an unknown language' );
try { API::in_language( 'it', static function () { throw new Exception( 'x' ); } ); } catch ( Exception $e ) {}
Liberonda_Translate_Test::same( 'en', API::get_current_language(), 'in_language restores after an exception' );

/* Reading and writing a post. */
$id = $make( "Hello $u", $p( "First $u.", "Second <strong>$u</strong> text." ), array( 'post_excerpt' => "Summary $u" ) );
Liberonda_Translate_Test::same( null, API::get_translation( $id, 'it' ), 'no translation yet' );
Liberonda_Translate_Test::same( null, API::get_original( 99999999 ), 'no original' );
Liberonda_Translate_Test::same( 'missing', API::get_status( $id )['it']['state'], 'state missing' );
Liberonda_Translate_Test::same( array( 'it', 'de' ), array_keys( API::get_status( $id ) ), 'status of every other language' );
$rows = API::get_sentences( $id, 'it' );
Liberonda_Translate_Test::same( array( "Hello $u", "Summary $u", "First $u.", "Second <strong>$u</strong> text." ), array_column( $rows, 'source' ), 'sentences' );
$r = API::save_translation( $id, 'it', array( 'title' => "Ciao $u", 'sentences' => array( array( 'source' => "First $u.", 'target' => "Primo $u." ), array( 'source' => 'Never there', 'target' => 'Mai' ) ) ) );
Liberonda_Translate_Test::same( array( 'draft', 'linked', 1, array( 'Never there' ) ), array( $r['status'], $r['mode'], $r['pending'], $r['rejected'] ), 'half a translation by sentence' );
Liberonda_Translate_Test::same( $p( "Primo $u.", "Second <strong>$u</strong> text." ), $r['content'], 'content is built from the sentences' );
Liberonda_Translate_Test::same( 'pending', API::get_status( $id )['it']['state'], 'state pending' );
$r = API::save_translation( $id, 'it', array( 'excerpt' => "Sommario $u", 'slug' => "Ciao Mondo $u", 'status' => 'publish', 'sentences' => array( array( 'key' => $rows[3]['key'], 'target' => "Secondo <strong>$u</strong> testo." ) ) ) );
Liberonda_Translate_Test::same( array( 'publish', 0, "Ciao $u", "ciao-mondo-$u" ), array( $r['status'], $r['pending'], $r['title'], $r['slug'] ), 'the rest, with the title kept' );
Liberonda_Translate_Test::has( "/it/ciao-mondo-$u/", $r['url'], 'address' );
Liberonda_Translate_Test::has( "Secondo <strong>$u</strong> testo.", Liberonda_Translate_Test::get( "/it/ciao-mondo-$u/" )->body, 'visitors see it' );
Liberonda_Translate_Test::same( 'done', API::get_status( $id )['it']['state'], 'state done' );
Liberonda_Translate_Test::same( array( "Hello $u", $p( "First $u.", "Second <strong>$u</strong> text." ) ), array( $raw( $id )->post_title, $raw( $id )->post_content ), 'the original is intact' );
API::switch_language( 'it' );
Liberonda_Translate_Test::same( "Hello $u", API::get_original( $id )['title'], 'the original in another language' );
API::restore_language();

/* A whole page. */
$r = API::save_translation( $id, 'de', array( 'title' => "Hallo $u", 'content' => $p( "Erster $u.", "Zweiter <strong>$u</strong> Text." ), 'status' => 'publish' ) );
Liberonda_Translate_Test::same( array( 'linked', 'publish' ), array( $r['mode'], $r['status'] ), 'same structure stays linked' );
$r = API::save_translation( $id, 'de', array( 'content' => $p( 'Ganz anders.' ) ) );
Liberonda_Translate_Test::same( array( 'free', "Hallo $u", 'publish' ), array( $r['mode'], $r['title'], $r['status'] ), 'other structure becomes free, the rest is kept' );
Liberonda_Translate_Test::same( 'liberonda_translate_invalid', $code( API::save_translation( $id, 'de', array( 'sentences' => array( array( 'source' => "First $u.", 'target' => 'x' ) ) ) ) ), 'sentences on a free translation' );

/* Custom fields. */
update_post_meta( $id, 'rank_math_title', "SEO $u" );
$r = API::save_translation( $id, 'it', array( 'meta' => array( 'rank_math_title' => "SEO it $u", 'rank_math_description' => "Solo qui $u" ) ) );
Liberonda_Translate_Test::same( array( "SEO it $u", "Solo qui $u" ), array( $r['meta']['rank_math_title'] ?? '', $r['meta']['rank_math_description'] ?? '' ), 'custom fields' );
Liberonda_Translate_Test::same( "SEO $u", get_post_meta( $id, 'rank_math_title', true ), 'custom field of the original' );
$r = API::save_translation( $id, 'it', array( 'meta' => array( 'rank_math_description' => '' ) ) );
Liberonda_Translate_Test::same( false, isset( $r['meta']['rank_math_description'] ), 'an empty custom field is removed' );
Liberonda_Translate_Test::same( 'liberonda_translate_invalid', $code( API::save_translation( $id, 'it', array( 'meta' => array( '_price' => '1' ) ) ) ), 'field that is not text' );
Liberonda_Translate_Test::same( 'liberonda_translate_invalid', $code( API::save_translation( $id, 'it', array( 'meta' => array( '_elementor_data' => '[]' ) ) ) ), 'builder field' );

/* Mistakes save nothing. */
$before = API::get_translation( $id, 'it' );
foreach ( array(
	'liberonda_translate_language'                => array( $id, 'xx', array( 'title' => 'x' ) ),
	'liberonda_translate_language ' /* default */ => array( $id, 'en', array( 'title' => 'x' ) ),
	'liberonda_translate_missing'                 => array( 99999999, 'it', array( 'title' => 'x' ) ),
	'liberonda_translate_conflict'                => array( $id, 'it', array( 'title' => 'x', 'source_hash' => 'old' ) ),
	'liberonda_translate_invalid'                 => array( $id, 'it', array( 'titel' => 'x' ) ),
	'liberonda_translate_invalid '                => array( $id, 'it', array( 'title' => 'x', 'status' => 'future' ) ),
	'liberonda_translate_invalid  '               => array( $id, 'it', array( 'title' => array() ) ),
	'liberonda_translate_invalid   '              => array( $id, 'it', array( 'title' => 'x', 'content' => 'x', 'sentences' => array() ) ),
	'liberonda_translate_invalid    '             => array( $id, 'it', array( 'title' => 'x', 'sentences' => array( array( 'target' => 'x' ) ) ) ),
	'liberonda_translate_invalid     '            => array( $id, 'it', array( 'title' => 'x', 'sentences' => 'x' ) ),
	'liberonda_translate_invalid      '           => array( $id, 'it', array( 'title' => 'x', 'meta' => 'x' ) ),
) as $expected => $call ) {
	Liberonda_Translate_Test::same( trim( $expected ), $code( API::save_translation( ...$call ) ), 'refused: ' . wp_json_encode( $call ) );
}
Liberonda_Translate_Test::same( $before, API::get_translation( $id, 'it' ), 'nothing was saved' );
Liberonda_Translate_Test::ok( ! is_wp_error( API::save_translation( $id, 'it', array( 'title' => "Ciao $u", 'source_hash' => API::get_original( $id )['source_hash'] ) ) ), 'the right source_hash is accepted' );

/* People. */
$who = static function ( $login, $callback ) { wp_set_current_user( get_user_by( 'login', $login )->ID ); $r = $callback(); wp_set_current_user( 1 ); return $r; };
$try = static function () use ( $id ) { return API::save_translation( $id, 'it', array( 'title' => 'Mine' ) ); };
Liberonda_Translate_Test::same( 'liberonda_translate_forbidden', $code( $who( 'api_reader', $try ) ), 'reader cannot write' );
Liberonda_Translate_Test::same( 'liberonda_translate_forbidden', $code( $who( 'api_author', $try ) ), 'author cannot write on the page of others' );
Liberonda_Translate_Test::same( 'liberonda_translate_forbidden', $code( $who( 'api_reader', static function () use ( $id ) { return API::delete_translation( $id, 'it' ); } ) ), 'reader cannot delete' );
Liberonda_Translate_Test::same( 'liberonda_translate_forbidden', $code( $who( 'api_reader', static function () use ( $id ) { return API::machine_translate( $id, 'it' ); } ) ), 'reader cannot spend' );
Liberonda_Translate_Test::same( "Ciao $u", API::get_translation( $id, 'it' )['title'], 'and nothing changed' );
$own = $make( "Own $u", $p( "Own $u" ), array( 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => get_user_by( 'login', 'api_contrib' )->ID ) );
$r   = $who( 'api_contrib', static function () use ( $own ) { return API::save_translation( $own, 'it', array( 'content' => '<p>Mio</p><script>alert(1)</script>', 'title' => 'Mio<script>1</script>', 'status' => 'publish' ) ); } );
Liberonda_Translate_Test::same( 'draft', $r['status'], 'contributor cannot publish' );
Liberonda_Translate_Test::lacks( '<script', $r['content'] . $r['title'], 'markup is filtered' );
$r = $who( 'api_reader', static function () use ( $id ) { return API::as_system( static function () use ( $id ) { return API::save_translation( $id, 'it', array( 'title' => 'System', 'status' => 'publish' ) ); } ); } );
Liberonda_Translate_Test::same( array( 'System', 'publish' ), array( $r['title'], $r['status'] ), 'as_system' );
Liberonda_Translate_Test::same( 'liberonda_translate_forbidden', $code( $who( 'api_reader', $try ) ), 'as_system ends' );

/* Terms and deletion. */
$cat = wp_insert_term( "News $u", 'category', array( 'description' => "All news $u" ) )['term_id'];
$r   = API::save_translation( $cat, 'it', array( 'title' => "Notizie $u", 'content' => "Tutte le notizie $u", 'slug' => "notizie-$u", 'status' => 'publish' ), 'term' );
Liberonda_Translate_Test::same( array( "Notizie $u", "Tutte le notizie $u" ), array( $r['title'], $r['content'] ), 'term' );
Liberonda_Translate_Test::has( "/it/category/notizie-$u/", $r['url'], 'address of a term' );
Liberonda_Translate_Test::same( "News $u", API::get_original( $cat, 'term' )['title'], 'original of a term' );
Liberonda_Translate_Test::same( true, API::delete_translation( $cat, 'it', 'term' ), 'delete' );
Liberonda_Translate_Test::same( null, API::get_translation( $cat, 'it', 'term' ), 'deleted' );
Liberonda_Translate_Test::same( 'liberonda_translate_missing', $code( API::delete_translation( $cat, 'it', 'term' ) ), 'nothing to delete' );

/* REST requests with a language in their address. */
$id  = $make( "Rest $u", $p( "Rest text $u" ) );
$url = "/wp/v2/pages/$id";
$r   = Liberonda_Translate_Test::rest( 'POST', "$url?lang=it", 'admin', array( 'title' => "Resto $u", 'content' => $p( "Testo $u" ), 'status' => 'publish', 'slug' => "resto-$u" ) );
Liberonda_Translate_Test::same( array( 200, "Resto $u", $p( "Testo $u" ), 'publish', "resto-$u" ), array( $r->code, $r->data['title']['raw'] ?? '', $r->data['content']['raw'] ?? '', $r->data['status'] ?? '', $r->data['slug'] ?? '' ), '?lang=it answers with the translation' );
Liberonda_Translate_Test::has( '<p', $r->data['content']['rendered'] ?? '', 'rendered content' );
Liberonda_Translate_Test::lacks( 'wp:paragraph', $r->data['content']['rendered'] ?? '', 'rendered content has no block comments' );
Liberonda_Translate_Test::same( array( "Rest $u", $p( "Rest text $u" ), 'publish' ), array( $raw( $id )->post_title, $raw( $id )->post_content, $raw( $id )->post_status ), '?lang=it leaves the original alone' );
Liberonda_Translate_Test::same( array( "Resto $u", 'publish', 'linked' ), array( API::get_translation( $id, 'it' )['title'], API::get_translation( $id, 'it' )['status'], API::get_translation( $id, 'it' )['mode'] ), '?lang=it writes the translation' );
$r = Liberonda_Translate_Test::rest( 'GET', "$url?lang=it&context=edit", 'admin' );
Liberonda_Translate_Test::same( array( "Resto $u", $p( "Testo $u" ) ), array( $r->data['title']['raw'] ?? '', $r->data['content']['raw'] ?? '' ), 'editable texts are the translation too' );
$r = Liberonda_Translate_Test::rest( 'POST', "$url?lang=it", 'admin', array( 'status' => 'draft' ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( array( 'publish', 'draft', "Resto $u" ), array( $raw( $id )->post_status, API::get_translation( $id, 'it' )['status'], API::get_translation( $id, 'it' )['title'] ), 'status belongs to the translation' );
$r = Liberonda_Translate_Test::rest( 'POST', "$url?lang=de", 'admin', array( 'title' => "Rest de $u" ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( 'draft', API::get_translation( $id, 'de' )['status'], 'a new translation is a draft' );
$r = Liberonda_Translate_Test::get( "/it/wp-json$url", array( 'Authorization' => 'Basic ' . base64_encode( 'admin:' . WP_Application_Passwords::create_new_application_password( 1, array( 'name' => uniqid( 'api' ) ) )[0] ), 'Content-Type' => 'application/json' ), array( 'method' => 'POST', 'body' => wp_json_encode( array( 'title' => "Prefisso $u" ) ) ) );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( array( 200, "Rest $u", "Prefisso $u" ), array( $r->code, $raw( $id )->post_title, API::get_translation( $id, 'it' )['title'] ), 'the same through /it/wp-json/' );
$r = Liberonda_Translate_Test::rest( 'POST', "$url?lang=en", 'admin', array( 'title' => "Rest 2 $u" ) );
Liberonda_Translate_Test::same( "Rest 2 $u", $raw( $id )->post_title, '?lang= with the default language writes the original' );
foreach ( array(
	'unknown language' => array( 'POST', "$url?lang=xx", array( 'title' => 'x' ), 400 ),
	'deletion'         => array( 'DELETE', "$url?lang=it", null, 400 ),
	'new page'         => array( 'POST', '/wp/v2/pages?lang=it', array( 'title' => "Nuova $u", 'status' => 'publish' ), 400 ),
	'term'             => array( 'POST', "/wp/v2/categories/$cat?lang=it", array( 'name' => 'x' ), 400 ),
	'batch'            => array( 'POST', '/batch/v1?lang=it', array( 'requests' => array( array( 'path' => $url, 'method' => 'POST', 'body' => array( 'title' => 'x' ) ) ) ), 400 ),
) as $name => $call ) {
	Liberonda_Translate_Test::same( $call[3], Liberonda_Translate_Test::rest( $call[0], $call[1], 'admin', $call[2] )->code, "?lang= refuses: $name" );
}
Liberonda_Translate_Test::same( array( "Rest 2 $u", 'publish' ), array( $raw( $id )->post_title, $raw( $id )->post_status ), 'refused requests change nothing' );
Liberonda_Translate_Test::same( "News $u", API::get_original( $cat, 'term' )['title'], 'refused requests do not change a term' );
Liberonda_Translate_Test::same( array(), get_posts( array( 'post_type' => 'page', 'title' => "Nuova $u" ) ), 'refused requests create nothing' );
Liberonda_Translate_Test::same( 403, Liberonda_Translate_Test::rest( 'POST', "$url?lang=it", 'api_author', array( 'title' => 'x' ) )->code, '?lang= checks permission' );
Liberonda_Translate_Test::same( 201, Liberonda_Translate_Test::rest( 'POST', '/wp/v2/comments?lang=it', 'admin', array( 'post' => $make( "C $u", 'x', array( 'post_type' => 'post', 'comment_status' => 'open' ) ), 'content' => "Ciao $u" ) )->code, 'comments still work' );
Liberonda_Translate_Test::same( "Prefisso $u", API::get_translation( $id, 'it' )['title'], 'still the last translation' );

/* Abilities, WordPress 6.9. */
if ( ! function_exists( 'wp_register_ability' ) ) {
	return;
}
$run = static function ( $name, $input = null, $who = 'admin' ) {
	wp_set_current_user( get_user_by( 'login', $who )->ID );
	$r = wp_get_ability( "liberonda-translate/$name" )->execute( $input );
	wp_set_current_user( 1 );
	return $r;
};
$id = $make( "Tool $u", $p( "Tool one $u", "Tool two $u" ) );
Liberonda_Translate_Test::same( array( 'en', 'it', 'de' ), array_column( $run( 'list-languages' )['languages'], 'code' ), 'tool: languages' );
$r = $run( 'find-content', array( 'search' => "Tool $u", 'todo' => 'it' ) );
Liberonda_Translate_Test::same( array( 1, $id, 'missing' ), array( $r['total'], $r['items'][0]['id'] ?? 0, $r['items'][0]['translations']->it['state'] ?? '' ), 'tool: find what is missing' );
Liberonda_Translate_Test::same( 'liberonda_translate_invalid', $code( $run( 'find-content', array( 'name' => 'nav_menu_item' ) ) ), 'tool: unknown post type' );
// The flow in the description: original first, then every language.
$r = $run( 'save-content', array( 'id' => $id, 'language' => 'en', 'content' => $p( "Tool one $u", "Tool new $u" ) ) );
Liberonda_Translate_Test::same( $p( "Tool one $u", "Tool new $u" ), $raw( $id )->post_content, 'tool: original' );
foreach ( array( 'it', 'de' ) as $lang ) {
	$read = $run( 'get-content', array( 'id' => $id, 'language' => $lang ) );
	$rows = array();
	foreach ( $read['sentences'] as $row ) { $rows[] = array( 'key' => $row['key'], 'target' => "$lang {$row['source']}" ); }
	$r = $run( 'save-content', array( 'id' => $id, 'language' => $lang, 'sentences' => $rows, 'status' => 'publish', 'source_hash' => $read['source_hash'] ) );
	Liberonda_Translate_Test::same( array( "$lang Tool $u", $p( "$lang Tool one $u", "$lang Tool new $u" ), 'publish', 0 ), is_wp_error( $r ) ? $r->get_error_message() : array( $r['title'], $r['content'], $r['status'], $r['pending'] ), "tool: $lang" );
}
Liberonda_Translate_Test::same( 0, $run( 'find-content', array( 'search' => "Tool $u", 'todo' => 'it' ) )['total'], 'tool: nothing left' );
Liberonda_Translate_Test::same( true, API::get_sentences( $id, 'it' )[1]['machine'], 'tool: marked as not reviewed' );
Liberonda_Translate_Test::same( 'liberonda_translate_invalid', $code( $run( 'save-content', array( 'id' => $id, 'language' => 'it' ) ) ), 'tool: nothing to save' );
Liberonda_Translate_Test::same( 'liberonda_translate_invalid', $code( $run( 'save-content', array( 'id' => $id, 'language' => 'en', 'status' => 'draft' ) ) ), 'tool: status of the original' );
Liberonda_Translate_Test::ok( is_wp_error( $run( 'save-content', array( 'id' => $id, 'language' => 'it', 'title' => 'x' ), 'api_reader' ) ), 'tool: reader' );
Liberonda_Translate_Test::ok( is_wp_error( $run( 'get-content', array( 'id' => $own, 'language' => 'en' ), 'api_trans' ) ), 'tool: a draft of others stays private' );
Liberonda_Translate_Test::same( 'liberonda_translate_forbidden', $code( $run( 'save-content', array( 'id' => $id, 'language' => 'en', 'title' => 'x' ), 'api_trans' ) ), 'tool: translator cannot change the original' );
Liberonda_Translate_Test::same( "tr $u", $run( 'save-content', array( 'id' => $id, 'language' => 'it', 'title' => "tr $u" ), 'api_trans' )['title'] ?? '', 'tool: translator can translate' );
Liberonda_Translate_Test::same( array( 'deleted' => true ), $run( 'delete-translation', array( 'id' => $id, 'language' => 'de' ) ), 'tool: delete' );
$t = $run( 'save-content', array( 'id' => $cat, 'object_type' => 'term', 'language' => 'en', 'title' => "News 2 $u" ) );
Liberonda_Translate_Test::same( "News 2 $u", API::get_original( $cat, 'term' )['title'], 'tool: original of a term' );
Liberonda_Translate_Test::same( 401, Liberonda_Translate_Test::get( '/wp-json/wp-abilities/v1/abilities/liberonda-translate/list-languages/run' )->code, 'tool: visitors' );
Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::rest( 'GET', '/wp-abilities/v1/abilities/liberonda-translate/list-languages/run', 'admin' )->code, 'tool: over REST' );

/* A real MCP conversation, when the MCP Adapter plugin is active. */
if ( ! class_exists( 'WP\MCP\Core\McpAdapter' ) ) {
	return;
}
$session = array();
$mcp     = static function ( $method, $params = array() ) use ( &$session ) {
	$r = Liberonda_Translate_Test::rest( 'POST', '/mcp/mcp-adapter-default-server', 'admin', array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params ), $session + array( 'Accept' => 'application/json, text/event-stream' ) );
	if ( isset( $r->headers['mcp-session-id'] ) ) { $session = array( 'Mcp-Session-Id' => $r->headers['mcp-session-id'] ); }
	return $r->data['result'] ?? $r->body;
};
$tool = static function ( $name, $input ) use ( $mcp ) {
	$r = $mcp( 'tools/call', array( 'name' => 'mcp-adapter-execute-ability', 'arguments' => array( 'ability_name' => "liberonda-translate/$name", 'parameters' => $input ) ) );
	return $r['structuredContent'] ?? json_decode( $r['content'][0]['text'] ?? '', true ) ?? $r;
};
$mcp( 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => (object) array(), 'clientInfo' => array( 'name' => 'test', 'version' => '1' ) ) );
$r = $mcp( 'tools/call', array( 'name' => 'mcp-adapter-discover-abilities', 'arguments' => (object) array() ) );
Liberonda_Translate_Test::has( 'save-content', wp_json_encode( $r ), 'MCP: the tools are listed' );
$r = $tool( 'get-content', array( 'id' => $id, 'language' => 'de' ) );
Liberonda_Translate_Test::same( true, $r['success'] ?? $r, 'MCP: read' );
$rows = array();
foreach ( $r['data']['sentences'] ?? array() as $row ) { $rows[] = array( 'key' => $row['key'], 'target' => "mcp {$row['source']}" ); }
$r = $tool( 'save-content', array( 'id' => $id, 'language' => 'de', 'sentences' => $rows, 'status' => 'publish' ) );
Liberonda_Translate_Test::same( true, $r['success'] ?? $r, 'MCP: write' );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( "mcp Tool $u", API::get_translation( $id, 'de' )['title'] ?? '', 'MCP: the translation is there' );
Liberonda_Translate_Test::same( "Tool $u", $raw( $id )->post_title, 'MCP: the original is intact' );
Liberonda_Translate_Test::has( "mcp Tool new $u", Liberonda_Translate_Test::get( (string) wp_parse_url( API::get_url( $id, 'de' ), PHP_URL_PATH ) )->body, 'MCP: visitors see it' );
} )();
