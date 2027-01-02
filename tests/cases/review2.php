<?php
// phpcs:ignoreFile -- Test code.
/**
 * Defects found by the second review: public pages, and work saved against another original.
 */

use Liberonda\Translate\Linked;
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Segmenter;

( static function () {
$v      = Plugin::versions();
$linked = Plugin::get( 'linked' );
$langs  = Plugin::languages();
$login  = Liberonda_Translate_Test::get( '/wp-login.php', array( 'Cookie' => 'wordpress_test_cookie=WP%20Cookie%20check' ), array( 'method' => 'POST', 'body' => array( 'log' => 'admin', 'pwd' => 'admin', 'testcookie' => 1 ) ) );
$admin  = array( 'Cookie' => implode( '; ', array_map( static function ( $c ) { return strtok( $c, ';' ); }, (array) ( $login->headers['set-cookie'] ?? array() ) ) ) );
wp_set_current_user( 1 );
$u    = uniqid( 's' );
$p    = static function ( ...$texts ) { return implode( "\n\n", array_map( static function ( $t ) { return "<!-- wp:paragraph -->\n<p>$t</p>\n<!-- /wp:paragraph -->"; }, $texts ) ); };
$make = static function ( $title, $content, $extra = array() ) { return Liberonda_Translate_Test::post( $extra + array( 'post_type' => 'page', 'post_title' => $title, 'post_name' => 'second-' . uniqid(), 'post_content' => $content ) ); };
$edit = static function ( $id, $fields ) { wp_update_post( wp_slash( array( 'ID' => $id ) + $fields ) ); wp_cache_flush_runtime(); };
$hash = static function ( $id ) { return Linked::hash( Linked::source( 'post', $id ) ); };
$sets = static function ( $id, $pairs, $extra = array() ) use ( $linked ) {
	$rows = array();
	foreach ( $pairs as $key => $t ) { $rows[] = is_array( $t ) ? $t : array( 'key' => preg_match( '/^(title|excerpt|meta:.*)$/', $key ) ? $key : Segmenter::hash( $key ), 'target' => $t ); }
	return $linked->save( 'post', $id, 'it', array( 'rows' => $rows ) + $extra );
};
$page = static function ( $id, $body, $known = '' ) { $r = Liberonda_Translate_Test::rest( 'POST', "/wp/v2/pages/$id", 'admin', $body, array( 'X-Liberonda-Translate' => "it:$id::$known" ) ); wp_cache_flush_runtime(); return $r; };
$get  = static function ( $id ) use ( $v ) { wp_cache_flush_runtime(); return $v->get( 'post', $id, 'it' ); };
// Saves the classic editor as a browser does: every field of the form, with Windows line breaks.
$form = static function ( $id, $change = array() ) use ( $admin ) {
	$html = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit&liberonda_translate_lang=it&classic-editor", $admin )->body;
	$dom  = new DOMDocument();
	@$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
	$x    = new DOMXPath( $dom );
	$body = array();
	foreach ( $x->query( '//form[@id="post"]//input[@name] | //form[@id="post"]//textarea[@name]' ) as $f ) {
		if ( in_array( $f->getAttribute( 'type' ), array( 'checkbox', 'radio', 'submit', 'button' ), true ) ) { continue; }
		$body[ $f->getAttribute( 'name' ) ] = str_replace( "\n", "\r\n", str_replace( "\r", '', 'textarea' === $f->nodeName ? $f->textContent : $f->getAttribute( 'value' ) ) );
	}
	$body = array_merge( $body, array( 'action' => 'editpost', 'save' => 'Update' ), $change );
	$r    = Liberonda_Translate_Test::get( '/wp-admin/post.php', $admin, array( 'method' => 'POST', 'body' => $body ) );
	wp_cache_flush_runtime();
	return array( $html, $body, $r );
};
$settings = get_option( 'liberonda_translate_settings', array() );
$plugin   = WPMU_PLUGIN_DIR . '/lbt-review2.php';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $plugin, '<?php add_filter( "use_block_editor_for_post", function ( $use ) { return isset( $_GET["classic-editor"] ) || isset( $_POST["liberonda_translate_lang"] ) ? false : $use; } );
if ( ! defined( "WPSEO_VERSION" ) ) {
	add_action( "edit_form_after_title", function ( $post ) { $all = get_post_custom( $post->ID ); echo "<input type=\"hidden\" name=\"yoast_wpseo_metadesc\" value=\"" . esc_attr( $all["_yoast_wpseo_metadesc"][0] ?? "" ) . "\" />"; } );
	add_action( "save_post", function ( $id ) { if ( isset( $_POST["yoast_wpseo_metadesc"] ) ) { update_post_meta( $id, "_yoast_wpseo_metadesc", $_POST["yoast_wpseo_metadesc"] ); } } );
}' );

/* 1. Excerpts and content outside the loop. */
$cat = wp_insert_term( "Second $u", 'category' );
$cat = get_term( $cat['term_id'] );
$a   = $make( "Alpha $u", $p( "English body $u" ), array( 'post_type' => 'post', 'post_category' => array( $cat->term_id ), 'post_excerpt' => "English excerpt $u" ) );
$b   = $make( "Beta $u", $p( "English second $u" ), array( 'post_type' => 'post', 'post_category' => array( $cat->term_id ) ) );
$v->save( 'post', $a, 'it', array( 'title' => 'Alfa', 'content' => $p( "Corpo italiano $u" ), 'excerpt' => "Riassunto $u", 'slug' => "alfa-$u", 'status' => 'publish' ) );
$v->save( 'post', $b, 'it', array( 'title' => 'Beta it', 'content' => $p( "Secondo italiano $u" ), 'status' => 'publish' ) );
$langs->in( 'it', static function () use ( $a, $b, $u ) {
	$block = static function ( $id ) { return ( new WP_Block( parse_blocks( '<!-- wp:post-excerpt /-->' )[0], array( 'postId' => $id ) ) )->render(); };
	Liberonda_Translate_Test::has( "Riassunto $u", $block( $a ), 'excerpt block: written excerpt' );
	Liberonda_Translate_Test::has( "Secondo italiano $u", $block( $b ), 'excerpt block: automatic excerpt' );
} );
Liberonda_Translate_Test::has( "English excerpt $u", get_the_excerpt( $a ), 'the original keeps its excerpt' );
foreach ( array( "/wp-json/wp/v2/posts/$a?lang=it", "/it/wp-json/wp/v2/posts/$a", "/it/wp-json/wp/v2/posts?include=$a" ) as $path ) {
	$body = Liberonda_Translate_Test::get( $path )->body;
	if ( false !== strpos( $path, 'lang=' ) && false === strpos( $body, 'Alfa' ) ) { continue; }
	Liberonda_Translate_Test::has( "Corpo italiano $u", $body, "REST content: $path" );
	Liberonda_Translate_Test::has( "Riassunto $u", $body, "REST excerpt: $path" );
	Liberonda_Translate_Test::lacks( 'English', $body, "REST has no original text: $path" );
}
Liberonda_Translate_Test::has( "English body $u", Liberonda_Translate_Test::get( "/wp-json/wp/v2/posts/$a" )->body, 'REST original' );

/* 2. Only the title is edited in the Page view. */
$link = 'Read <a href="/g">our guide ' . $u . '</a>';
$id   = $make( "Structure $u", $p( $link, "9am to 6pm $u", "Plain $u" ) );
$sets( $id, array( 'title' => 'Struttura', $link => '<a href="/g">Leggi la guida</a>', "9am to 6pm $u" => '9:00 - 18:00', "Plain $u" => 'Semplice' ) );
$page( $id, array( 'title' => 'Struttura 2' ), $hash( $id ) );
$x = $get( $id );
Liberonda_Translate_Test::same( array( 'Struttura 2', 'linked', 0 ), array( $x->title, $x->mode, (int) $x->pending ), 'a new title leaves the page linked' );
$page( $id, array( 'content' => str_replace( array( 'Semplice', 'Leggi la guida' ), array( 'Chiaro', 'Vai alla guida' ), $x->content ) ), $hash( $id ) );
$x = $get( $id );
$m = json_decode( $v->whole( 'post', $id, 'it' )->segments, true );
Liberonda_Translate_Test::same( array( 'linked', 'Chiaro', '<a href="/g">Vai alla guida</a>' ), array( $x->mode, $m[ Segmenter::hash( "Plain $u" ) ]['t'] ?? '', $m[ Segmenter::hash( $link ) ]['t'] ?? '' ), 'edited text is learned although tags moved' );
$swap = strtr( $x->content, array( 'Chiaro' => '9:00 - 18:00', '9:00 - 18:00' => 'Chiaro' ) );
$page( $id, array( 'content' => $swap ), $hash( $id ) );
Liberonda_Translate_Test::same( 'free', $get( $id )->mode, 'moved sentences are still noticed' );
$id = $make( "Twice $u", $p( "More $u", "Text $u", "More $u" ) );
$page( $id, array( 'title' => 'Due', 'content' => $p( 'Altro', 'Testo', "More $u" ) ), $hash( $id ) );
$x = $get( $id );
Liberonda_Translate_Test::same( array( 'linked', 0, 2 ), array( $x->mode, (int) $x->pending, substr_count( $x->content, 'Altro' ) ), 'a repeated sentence is translated everywhere' );
$page( $id, array( 'content' => $p( 'Altro', 'Testo', 'Ancora' ) ), $hash( $id ) );
$x = $get( $id );
Liberonda_Translate_Test::same( array( 'free', true ), array( $x->mode, false !== strpos( $x->content, 'Ancora' ) ), 'two translations of one sentence are respected' );

/* 3, 8 and 9. Classic editor. */
$id = $make( 'The &lt;br&gt; tag ' . $u, "First line $u\nsecond line\n\nOther $u", array( 'post_excerpt' => "One\ntwo $u" ) );
update_post_meta( $id, '_yoast_wpseo_metadesc', "Sale in May $u" );
$v->save( 'post', $id, 'it', array( 'title' => 'Il tag &lt;br&gt;', 'status' => 'publish' ) );
$sets( $id, array( 'title' => 'Il tag &lt;br&gt;', 'meta:_yoast_wpseo_metadesc' => 'Maggio' ) );
list( $html, $body, $r ) = $form( $id );
Liberonda_Translate_Test::same( 'Maggio', $body['yoast_wpseo_metadesc'] ?? '', 'boxes that read all fields at once show the translation' );
Liberonda_Translate_Test::ok( isset( $body['liberonda_translate_source'], $body['post_title'], $body['content'] ), 'classic form is complete' );
$x = $get( $id );
Liberonda_Translate_Test::same( 'Il tag &lt;br&gt;', $x->title, 'entities survive the classic editor' );
Liberonda_Translate_Test::same( '', $x->excerpt, 'an untouched excerpt is not stored as a translation' );
$m = json_decode( $v->whole( 'post', $id, 'it' )->segments, true );
Liberonda_Translate_Test::ok( ! isset( $m[ Segmenter::hash( "First line $u\nsecond line" ) ] ) && 'linked' === $x->mode && (int) $x->pending >= 2, 'untranslated lines are not learned' );
update_post_meta( $id, '_yoast_wpseo_metadesc', "Sale in June $u" );
$edit( $id, array( 'post_status' => 'publish' ) );
$stale = static function () use ( $linked, $id ) { wp_cache_flush_runtime(); return array_column( $linked->view( 'post', $id, 'it' )['rows'], 'stale', 'key' )['meta:_yoast_wpseo_metadesc'] ?? null; };
Liberonda_Translate_Test::same( true, $stale(), 'changed SEO text is reported' );
$form( $id, array( 'post_title' => 'Nuovo titolo' ) );
Liberonda_Translate_Test::same( array( 'Nuovo titolo', true ), array( $get( $id )->title, $stale() ), 'it stays reported when only the title is saved' );
Liberonda_Translate_Test::same( array( "Sale in June $u", 'Maggio' ), array( get_post_meta( $id, '_yoast_wpseo_metadesc', true ), $v->meta( 'post', $id, 'it' )['_yoast_wpseo_metadesc'] ?? '' ), 'both descriptions are intact' );
$copy = $v->history( 'post', $id, 'it' )[0]['data'];
$sets( $id, array( 'meta:_yoast_wpseo_metadesc' => 'Giugno' ) );
$linked->restore( 'post', $id, 'it', $copy );
Liberonda_Translate_Test::same( false, $stale(), 'an earlier copy does not make SEO texts look old' );

/* 4. Fields typed against an older original. */
$id = $make( "Open at 9 $u", $p( "Hours $u" ) );
$edit( $id, array( 'post_title' => "Open at 10 $u" ) );
$r = $sets( $id, array( array( 'key' => 'title', 'target' => 'Apre alle 9', 'source' => "Open at 9 $u" ), "Hours $u" => 'Orari' ) );
Liberonda_Translate_Test::same( array( true, 1 ), array( $r['rows'][0]['stale'], (int) $get( $id )->pending ), 'a title typed against the old one is reported' );
$memory = Plugin::get( 'memory' )->find( 'it', array( "Open at 9 $u", "Open at 10 $u" ) );
Liberonda_Translate_Test::same( array( Segmenter::hash( "Open at 9 $u" ) ), array_map( 'strval', array_keys( $memory ) ), 'the memory learns the right pair' );

/* 5. Autosaves remember their original. */
$id  = $make( "Auto $u", $p( "Text $u" ) );
$old = $hash( $id );
Liberonda_Translate_Test::rest( 'POST', "/wp/v2/pages/$id/autosaves", 'admin', array( 'title' => 'Titolo', 'content' => $p( 'Testo' ) ), array( 'X-Liberonda-Translate' => "it:$id::$old" ) );
$edit( $id, array( 'post_title' => "Auto changed $u" ) );
$html = Liberonda_Translate_Test::get( "/wp-admin/post.php?post=$id&action=edit&liberonda_translate_lang=it", $admin )->body;
Liberonda_Translate_Test::has( '"source":"' . $old . '"', $html, 'unsaved text names the original it was written for' );
Liberonda_Translate_Test::has( '"source":"' . $hash( $id ) . '"', $html, 'the editor names the current one' );

/* 6. Custom Fields box. */
update_option( 'liberonda_translate_settings', array( 'meta_keys' => 'subtitle' ) + (array) $settings );
wp_cache_flush_runtime();
$id = $make( "Fields $u", 'Text' );
add_post_meta( $id, 'subtitle', 'Subtitle' );
$row = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT meta_id FROM {$GLOBALS['wpdb']->postmeta} WHERE post_id = %d AND meta_key = 'subtitle'", $id ) );
list( $html ) = $form( $id, array( 'post_title' => 'Campi', "meta[$row][key]" => 'subtitle', "meta[$row][value]" => 'Sottotitolo' ) );
Liberonda_Translate_Test::lacks( 'id="postcustom"', $html, 'the box is not offered in a translation' );
Liberonda_Translate_Test::same( array( 'Subtitle', 'Sottotitolo' ), array( get_post_meta( $id, 'subtitle', true ), $v->meta( 'post', $id, 'it' )['subtitle'] ?? '' ), 'a field addressed by row goes to the translation' );
update_option( 'liberonda_translate_settings', $settings );

/* 7. Addresses. */
$first = $make( "First $u", 'x' );
$v->save( 'post', $first, 'it', array( 'title' => 'Zed', 'slug' => "zed-$u", 'status' => 'publish' ) );
$second = $make( 'Zed', 'y', array( 'post_name' => "zed-$u" ) );
Liberonda_Translate_Test::same( "zed-$u-2", get_post( $second )->post_name, 'a new page does not take the address of a translation' );
$edit( $second, array( 'post_title' => 'Zed again' ) );
Liberonda_Translate_Test::same( "zed-$u-2", get_post( $second )->post_name, 'and keeps its own' );
$edit( $first, array( 'post_name' => "zed-$u" ) );
Liberonda_Translate_Test::same( "zed-$u", get_post( $first )->post_name, 'a page can use the slug of its own translation' );
$v->save( 'term', $cat->term_id, 'it', array( 'title' => 'Secondi', 'slug' => "secondi-$u", 'status' => 'publish' ) );
$term = wp_insert_term( 'Secondi', 'category', array( 'slug' => "secondi-$u" ) );
Liberonda_Translate_Test::same( "secondi-$u-2", get_term( $term['term_id'] )->slug, 'the same for categories' );
wp_delete_term( $term['term_id'], 'category' );

/* 10. "Mark as up to date". */
$id = $make( "Mark $u", $p( "Text $u" ) );
$v->save( 'post', $id, 'it', array( 'title' => 'Segna' ) );
$sets( $id, array( 'title' => 'Segna' ) );
$page( $id, array( 'content' => $p( 'Uno', 'Due', 'Tre' ) ), $hash( $id ) );
$edit( $id, array( 'post_title' => "Mark changed $u" ) );
Liberonda_Translate_Test::same( array( 'free', 1 ), array( $get( $id )->mode, (int) $get( $id )->pending ), 'independent page is reported' );
$r = $linked->save( 'post', $id, 'it', array( 'reviewed' => true ) );
Liberonda_Translate_Test::same( array( $hash( $id ), false ), array( $r['hash'], $r['rows'][0]['stale'] ), 'marking covers the title and returns the new original' );
$page( $id, array( 'content' => $p( 'Uno', 'Due', 'Quattro' ) ), $r['hash'] );
Liberonda_Translate_Test::same( 0, (int) $get( $id )->pending, 'the next save keeps it' );

/* 11. Embeds. */
$url = static function ( $lang ) use ( $langs, $a ) { return $langs->in( $lang, static function () use ( $a ) { return get_permalink( $a ); } ); };
$en  = $url( 'en' );
$it  = $url( 'it' );
foreach ( array( 'en', 'it' ) as $lang ) {
	Liberonda_Translate_Test::same( array( $a, $a, 0 ), $langs->in( $lang, static function () use ( $en, $it ) { return array( url_to_postid( $en ), url_to_postid( $it ), url_to_postid( 'https://example.com/x/' ) ); } ), "own addresses are recognised in $lang" );
}
$team = $make( "Team $u", 'x', array( 'post_name' => "team-$u", 'post_parent' => $first ) );
Liberonda_Translate_Test::same( $team, url_to_postid( $langs->in( 'it', static function () use ( $team ) { return get_permalink( $team ); } ) ), 'also below a translated page' );
$r = Liberonda_Translate_Test::get( '/it/wp-json/oembed/1.0/embed?url=' . rawurlencode( $it ) );
Liberonda_Translate_Test::same( 200, $r->code, 'a translated post can be embedded' );
Liberonda_Translate_Test::has( 'Alfa', json_decode( $r->body, true )['title'] ?? '', 'with its translated title' );
$host = $make( "Embeds $u", "<!-- wp:embed {\"url\":\"$en\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\n$en\n</div></figure>\n<!-- /wp:embed -->" );
$path = static function ( $lang ) use ( $langs, $host ) { return wp_parse_url( $langs->in( $lang, static function () use ( $host ) { return get_permalink( $host ); } ), PHP_URL_PATH ); };
Liberonda_Translate_Test::has( '>Alfa</a>', Liberonda_Translate_Test::get( $path( 'it' ) )->body, 'embed in Italian' );
Liberonda_Translate_Test::has( ">Alpha $u</a>", Liberonda_Translate_Test::get( $path( 'en' ) )->body, 'embed in English after it' );

/* 12. Calendar. */
$GLOBALS['monthnum'] = $GLOBALS['year'] = null;
$calendar = static function () { return do_blocks( '<!-- wp:calendar /-->' ); };
$one = $langs->in( 'it', $calendar );
$two = $calendar();
Liberonda_Translate_Test::has( '/it/', $one, 'calendar links in Italian' );
Liberonda_Translate_Test::lacks( '/it/', $two, 'and in English after it' );
Liberonda_Translate_Test::has( '/it/', $langs->in( 'it', $calendar ), 'and in Italian again' );

unlink( $plugin );
} )();
