<?php
// phpcs:ignoreFile -- Test code.
use OpenTranslate\Plugin;
use OpenTranslate\Segmenter as S;
$v = Plugin::versions();
global $wpdb; $wpdb->query( 'TRUNCATE ' . OpenTranslate\Install::table( 'memory' ) );
OT_Test::user( 'editor1', 'editor' ); OT_Test::user( 'contrib1', 'contributor' ); OT_Test::user( 'trans1', 'opentranslate_translator' );
$body = '<!-- wp:paragraph --><p>Good morning</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Good night</p><!-- /wp:paragraph -->';
$id   = OT_Test::post( array( 'post_title' => 'Greetings', 'post_name' => 'greetings-' . uniqid(), 'post_content' => $body, 'post_excerpt' => 'Short' ) );
$h    = array( 'X-OpenTranslate' => "it:$id" );
$db   = static function () use ( $id ) { global $wpdb; return $wpdb->get_row( $wpdb->prepare( "SELECT post_title, post_content, post_excerpt, post_name FROM $wpdb->posts WHERE ID=%d", $id ), ARRAY_A ); };
$orig = $db();

$r = OT_Test::rest( 'GET', "/wp/v2/posts/$id?context=edit", 'editor1', null, $h );
OT_Test::same( $body, $r->data['content']['raw'] ?? '', 'first opening starts from the original' );
$it = str_replace( array( 'Good morning', 'Good night' ), array( 'Buongiorno \\ "ciao"', 'Good night' ), $body );
$r  = OT_Test::rest( 'POST', "/wp/v2/posts/$id", 'editor1', array( 'title' => 'Saluti', 'content' => $it, 'slug' => 'saluti-it' ), $h );
OT_Test::same( 200, $r->code, 'native save in Italian' );
OT_Test::same( 'Saluti', $r->data['title']['raw'] ?? '', 'reply holds the translation' );
OT_Test::has( '/it/saluti-it', $r->data['link'] ?? '', 'reply holds the translated link' );
OT_Test::same( $orig, $db(), 'the original is untouched' );
wp_cache_flush_runtime();
$row = $v->get( 'post', $id, 'it' );
OT_Test::same( array( 'Saluti', $it, 'publish', 'linked', '1' ), array( $row->title, $row->content, $row->status, $row->mode, (string) $row->pending ), 'version stored byte for byte, still linked, one sentence pending' );
$r = OT_Test::rest( 'GET', "/wp/v2/posts/$id?context=edit", 'editor1', null, $h );
OT_Test::same( $it, $r->data['content']['raw'] ?? '', 'opens the version' );
$r = OT_Test::rest( 'GET', "/wp/v2/posts/$id?context=edit", 'editor1' );
OT_Test::same( $body, $r->data['content']['raw'] ?? '', 'the default editor sees the original' );
OT_Test::rest( 'POST', "/wp/v2/posts/$id", 'editor1', array( 'sticky' => false, 'comment_status' => 'closed' ), $h );
wp_cache_flush_runtime();
OT_Test::same( $it, $v->get( 'post', $id, 'it' )->content, 'saving other settings keeps the translation' );
OT_Test::lacks( 'Buongiorno', wp_json_encode( array_values( wp_get_post_revisions( $id ) ) ), 'no revision of the original holds the translation' );

// Autosave.
$r = OT_Test::rest( 'POST', "/wp/v2/posts/$id/autosaves", 'editor1', array( 'title' => 'Bozza', 'content' => 'Bozza auto', 'excerpt' => '' ), $h );
OT_Test::same( 'Bozza auto', $r->data['content']['raw'] ?? '', 'autosave accepted' );
OT_Test::has( 'ot_preview=1', $r->data['preview_link'] ?? '', 'autosave preview link' );
OT_Test::same( false, wp_get_post_autosave( $id, get_user_by( 'login', 'editor1' )->ID ), 'original has no autosave' );

// Original changes: linked version follows, keeps translations, flags the new sentence.
$new = str_replace( 'Good night', 'See you', $body ) . '<!-- wp:paragraph --><p>Good night</p><!-- /wp:paragraph -->';
OT_Test::rest( 'POST', "/wp/v2/posts/$id", 'editor1', array( 'content' => $new ) );
wp_cache_flush_runtime();
$row = $v->get( 'post', $id, 'it' );
OT_Test::has( 'Buongiorno', $row->content, 'translation kept after the original changed' );
OT_Test::has( 'See you', $row->content, 'new structure adopted' );
OT_Test::same( 2, (int) $row->pending, 'only untranslated sentences are pending' );

// Segments view by a translator without edit rights.
$r = OT_Test::rest( 'GET', "/opentranslate/v1/post/$id/it", 'trans1' );
OT_Test::same( 200, $r->code, 'translator can open segments' );
$rows = array();
foreach ( $r->data['rows'] ?? array() as $x ) { if ( '' === $x['target'] && 'segment' === $x['field'] ) { $rows[] = array( 'key' => $x['key'], 'target' => 'IT ' . $x['source'] . '<script>alert(1)</script>' ); } }
$r = OT_Test::rest( 'POST', "/opentranslate/v1/post/$id/it", 'trans1', array( 'rows' => $rows ) );
wp_cache_flush_runtime();
$row = $v->get( 'post', $id, 'it' );
OT_Test::same( 0, (int) $row->pending, 'nothing pending' );
OT_Test::has( '<p>IT See you', $row->content, 'segment compiled into the page' );
OT_Test::lacks( '<script', $row->content, 'scripts removed for users without unfiltered_html' );
OT_Test::same( 403, OT_Test::rest( 'POST', "/wp/v2/posts/$id", 'trans1', array( 'title' => 'x' ), $h )->code, 'translator cannot edit the post itself' );

// Memory reuse.
$id2 = OT_Test::post( array( 'post_title' => 'Again', 'post_content' => $body ) );
$r   = OT_Test::rest( 'GET', "/opentranslate/v1/post/$id2/it", 'editor1' );
$s   = array_column( $r->data['rows'], 'suggestion', 'source' );
OT_Test::same( 'Buongiorno \\ "ciao"', $s['Good morning'] ?? '', 'translation memory suggests known sentences' );

// Free version.
OT_Test::rest( 'POST', "/wp/v2/posts/$id2", 'editor1', array( 'content' => '<!-- wp:paragraph --><p>Tutto diverso</p><!-- /wp:paragraph -->' ), array( 'X-OpenTranslate' => "it:$id2" ) );
wp_cache_flush_runtime();
OT_Test::same( 'free', $v->get( 'post', $id2, 'it' )->mode, 'different layout becomes free' );
wp_update_post( array( 'ID' => $id2, 'post_content' => 'Changed' ) );
OT_Test::has( 'Tutto diverso', $v->get( 'post', $id2, 'it' )->content, 'free version is never rewritten' );
OT_Test::ok( Plugin::get( 'linked' )->view( 'post', $id2, 'it' )['outdated'], 'but is flagged as outdated' );
OT_Test::ok( count( $v->history( 'post', $id, 'it' ) ) > 0, 'history kept' );

// Permissions: the leaks of the old version.
$secret = OT_Test::post( array( 'post_title' => 'Secret', 'post_content' => 'TOPSECRET', 'post_status' => 'private' ) );
foreach ( array( 'contrib1', 'trans1' ) as $u ) {
	$r = OT_Test::rest( 'GET', "/opentranslate/v1/post/$secret/it", $u );
	OT_Test::same( 403, $r->code, "$u cannot read a private post" );
	OT_Test::lacks( 'TOPSECRET', $r->body, "$u gets no content" );
}
OT_Test::same( 401, OT_Test::get( "/wp-json/opentranslate/v1/post/$id/it" )->code, 'anonymous cannot read segments' );
OT_Test::same( 403, OT_Test::rest( 'POST', "/opentranslate/v1/post/$id/it", 'contrib1', array( 'title' => 'x' ) )->code, 'contributor cannot write someone else\'s post' );
OT_Test::same( 403, OT_Test::rest( 'POST', '/opentranslate/v1/settings', 'editor1', array( 'delete_data' => true ) )->code, 'editor cannot change settings' );
$mine = wp_insert_post( array( 'post_title' => 'Mine', 'post_content' => 'x', 'post_status' => 'draft', 'post_author' => get_user_by( 'login', 'contrib1' )->ID ) );
OT_Test::rest( 'POST', "/wp/v2/posts/$mine", 'contrib1', array( 'content' => '<p>ok</p><script>alert(1)</script>' ), array( 'X-OpenTranslate' => "it:$mine" ) );
wp_cache_flush_runtime();
OT_Test::lacks( '<script', $v->get( 'post', $mine, 'it' )->content ?? '<script', 'native save applies the user\'s HTML rules' );

// A request that names an unusable language must not reach the original.
$before = $db();
OT_Test::same( 403, OT_Test::rest( 'POST', "/wp/v2/posts/$id", 'editor1', array( 'content' => 'WRONG' ), array( 'X-OpenTranslate' => "xx:$id" ) )->code, 'unknown language is refused' );
OT_Test::same( $before, $db(), 'and the original is untouched' );

// Deleting a post cleans up.
wp_delete_post( $id2, true );
OT_Test::same( null, $v->get( 'post', $id2, 'it' ), 'versions are removed with the post' );
