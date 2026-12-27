<?php
// phpcs:ignoreFile -- Test code.
use OpenTranslate\Plugin;
$v = Plugin::versions();
$B = get_option( 'home' );
foreach ( get_posts( array( 'post_type' => array( 'post', 'page', 'book' ), 'numberposts' => -1, 'post_status' => 'any' ) ) as $p ) { wp_delete_post( $p->ID, true ); }
$cat   = wp_insert_term( 'News ' . uniqid(), 'category', array( 'slug' => 'news-' . uniqid() ) )['term_id'];
$child = wp_insert_term( 'Local ' . uniqid(), 'category', array( 'slug' => 'local-' . uniqid(), 'parent' => $cat ) )['term_id'];
$cs    = get_term( $cat )->slug; $ls = get_term( $child )->slug;
$v->save( 'term', $cat, 'it', array( 'title' => 'Notizie', 'slug' => "notizie-$cat", 'status' => 'publish' ) );
$v->save( 'term', $child, 'it', array( 'title' => 'Locali', 'slug' => "locali-$child", 'status' => 'publish' ) );
$page = OT_Test::post( array( 'post_type' => 'page', 'post_title' => 'About us', 'post_name' => 'about-us', 'post_content' => '<p>English body <a href="/first-post/">read</a> <a href="https://other.test/x">ext</a></p>' ) );
$sub  = OT_Test::post( array( 'post_type' => 'page', 'post_title' => 'Team', 'post_name' => 'team', 'post_parent' => $page, 'post_content' => 'Team english<!--nextpage-->Second english' ) );
$post = OT_Test::post( array( 'post_title' => 'First post', 'post_name' => 'first-post', 'post_content' => 'Post english', 'post_category' => array( $cat, $child ) ) );
$only = OT_Test::post( array( 'post_title' => 'Only english', 'post_name' => 'only-english', 'post_content' => 'Zebra text' ) );
$v->save( 'post', $page, 'it', array( 'title' => 'Chi siamo', 'content' => '<p>Corpo italiano <a href="/first-post/#x">leggi</a> <a href="https://other.test/x">est</a></p>', 'slug' => 'chi-siamo', 'status' => 'publish' ) );
$v->save( 'post', $sub, 'it', array( 'title' => 'Squadra', 'content' => 'Squadra uno<!--nextpage-->Squadra due', 'slug' => 'squadra', 'status' => 'publish' ) );
$v->save( 'post', $post, 'it', array( 'title' => 'Primo articolo', 'content' => 'Articolo italiano pappagallo', 'slug' => 'primo-articolo', 'status' => 'publish' ) );
$v->save( 'post', $post, 'de', array( 'title' => 'Entwurf', 'content' => 'Geheimer Entwurf', 'status' => 'draft' ) );
$v->set_meta( 'post', $post, 'it', '_yoast_wpseo_title', 'Titolo SEO' );
update_post_meta( $post, '_yoast_wpseo_title', 'SEO title' );

$r = OT_Test::get( '/it/chi-siamo/' );
OT_Test::same( 200, $r->code, 'translated page URL' );
OT_Test::has( 'Corpo italiano', $r->body, 'translated content' );
OT_Test::lacks( 'English body', $r->body, 'no original content' );
OT_Test::has( '<title>Chi siamo', $r->body, 'translated document title' );
OT_Test::has( 'lang="it-IT"', $r->body, 'html lang' );
OT_Test::has( 'hreflang="en" href="' . $B . '/about-us/"', $r->body, 'hreflang en' );
OT_Test::has( 'hreflang="it" href="' . $B . '/it/chi-siamo/"', $r->body, 'hreflang it' );
OT_Test::has( 'hreflang="x-default" href="' . $B . '/about-us/"', $r->body, 'hreflang x-default' );
OT_Test::lacks( 'hreflang="de"', $r->body, 'no hreflang for a missing language' );
OT_Test::has( '<link rel="canonical" href="' . $B . '/it/chi-siamo/"', $r->body, 'canonical' );
OT_Test::has( 'href="' . $B . '/it/primo-articolo/#x"', $r->body, 'internal link follows the language' );
OT_Test::has( 'href="https://other.test/x"', $r->body, 'external link untouched' );
OT_Test::ok( empty( $r->headers['set-cookie'] ), 'no cookies, so pages can be cached' );
$en = OT_Test::get( '/about-us/' );
preg_match_all( '/<link rel="alternate" hreflang[^>]+>/', $en->body, $a ); preg_match_all( '/<link rel="alternate" hreflang[^>]+>/', $r->body, $b );
OT_Test::same( $a[0], $b[0], 'hreflang is reciprocal' );
OT_Test::has( 'English body', $en->body, 'original is intact' );
OT_Test::has( 'href="/first-post/"', $en->body, 'original links are intact' );
OT_Test::same( 200, OT_Test::get( '/about-us/', array( 'Accept-Language' => 'it' ) )->code, 'no redirect by browser language' );

$r = OT_Test::get( '/it/chi-siamo/squadra/2/' );
OT_Test::has( 'Squadra due', $r->body, 'child page, second part' );
$r = OT_Test::get( '/it/primo-articolo/' );
OT_Test::same( 200, $r->code, 'translated post URL' );
OT_Test::has( 'Articolo italiano', $r->body, 'translated post' );
$link = get_term_link( $child ); $path = wp_parse_url( $link, PHP_URL_PATH );
$itp  = "/it/category/notizie-$cat/locali-$child/";
$r = OT_Test::get( $itp );
OT_Test::same( 200, $r->code, 'translated nested category URL' );
OT_Test::has( 'Locali', $r->body, 'translated term name' );
OT_Test::has( 'Primo articolo', $r->body, 'archive lists translated titles' );
OT_Test::has( 'hreflang="en" href="' . $link . '"', $r->body, 'category hreflang' );
foreach ( array( '/it/', '/it/feed/', '/it/author/admin/', '/it/' . gmdate( 'Y' ) . '/', '/it/wp-sitemap.xml', '/it/wp-json/', '/it/primo-articolo/feed/' ) as $p ) {
	if ( '/it/wp-sitemap.xml' === $p && ! apply_filters( 'wp_sitemaps_enabled', true ) ) { continue; }
	OT_Test::same( 200, OT_Test::get( $p )->code, "$p works" );
}
OT_Test::has( 'Primo articolo', OT_Test::get( '/it/feed/' )->body, 'feed is translated' );
if ( apply_filters( 'wp_sitemaps_enabled', true ) ) { // SEO plugins replace the sitemaps of WordPress: see seo-plugins.
	OT_Test::has( '/it/primo-articolo/', OT_Test::get( '/it/wp-sitemap-posts-post-1.xml' )->body, 'sitemap lists translated URLs' );
	OT_Test::has( '/it/wp-sitemap.xml', OT_Test::get( '/robots.txt' )->body, 'robots.txt announces it' );
}
OT_Test::has( 'Primo articolo', OT_Test::get( '/it/?s=pappagallo' )->body, 'search finds translated text' );
// The feed holds the results only: themes can add recent posts to an empty results page.
OT_Test::has( 'primo-articolo', OT_Test::get( '/it/?s=pappagallo&feed=rss2' )->body, 'search feed finds translated text' );
OT_Test::lacks( 'primo-articolo', OT_Test::get( '/it/?s=Post+english&feed=rss2' )->body, 'search ignores the replaced original' );
OT_Test::has( 'Only english', OT_Test::get( '/it/?s=zebra' )->body, 'search falls back for untranslated posts' );
$r = OT_Test::get( '/it/only-english/' );
OT_Test::same( 200, $r->code, 'untranslated post shows the original' );
OT_Test::has( '<link rel="canonical" href="' . $B . '/only-english/"', $r->body, 'canonical points to the original' );
OT_Test::lacks( 'hreflang="it"', $r->body, 'and it is not announced as Italian' );
$r = OT_Test::get( '/it/first-post/' );
OT_Test::same( array( 301, "$B/it/primo-articolo/" ), array( $r->code, $r->location ), 'original slug redirects' );
$r = OT_Test::get( '/it/about-us/?a=1' );
OT_Test::same( array( 301, "$B/it/chi-siamo/?a=1" ), array( $r->code, $r->location ), 'original page slug redirects and keeps the query' );
$r = OT_Test::get( '/it/chi-siamo' );
OT_Test::same( array( 301, "$B/it/chi-siamo/" ), array( $r->code, $r->location ), 'trailing slash' );
OT_Test::same( 404, OT_Test::get( '/it/non-esiste/' )->code, '404' );
OT_Test::same( 404, OT_Test::get( '/chi-siamo/' )->code, 'translated slug does not exist in the default language' );
OT_Test::lacks( 'Geheimer', OT_Test::get( '/de/first-post/' )->body, 'drafts are not public' );
OT_Test::lacks( 'Geheimer', OT_Test::get( '/de/first-post/?preview=true&ot_preview=1' )->body, 'nor through a preview URL' );
$j = json_decode( OT_Test::get( "/wp-json/wp/v2/posts/$post?lang=it" )->body, true );
OT_Test::same( 'Primo articolo', $j['title']['rendered'] ?? '', 'headless: ?lang=it' );
$j = json_decode( OT_Test::get( "/wp-json/wp/v2/posts/$post" )->body, true );
OT_Test::same( 'First post', $j['title']['rendered'] ?? '', 'headless: default' );

// Static front page.
update_option( 'show_on_front', 'page' ); update_option( 'page_on_front', $page ); update_option( 'page_for_posts', $sub );
OT_Test::has( 'Corpo italiano', OT_Test::get( '/it/' )->body, 'static front page' );
OT_Test::has( 'hreflang="it" href="' . $B . '/it/"', OT_Test::get( '/' )->body, 'front page hreflang' );
OT_Test::has( 'Primo articolo', OT_Test::get( '/it/chi-siamo/squadra/' )->body, 'posts page' );
update_option( 'show_on_front', 'posts' );

// Slugs.
$dup = OT_Test::post( array( 'post_title' => 'Other', 'post_content' => 'x' ) );
OT_Test::same( 'chi-siamo-2', $v->save( 'post', $dup, 'it', array( 'slug' => 'chi-siamo' ) )->slug, 'slugs stay unique across posts and pages' );
OT_Test::same( 'only-english-2', $v->save( 'post', $dup, 'it', array( 'slug' => 'only-english' ) )->slug, 'slug of an untranslated original is reserved' );

// Permalinks with categories.
global $wp_rewrite;
$wp_rewrite->set_permalink_structure( '/%category%/%postname%/' ); flush_rewrite_rules();
$url = opentranslate_get_permalink( $post, 'it' );
OT_Test::has( "/it/notizie-$cat/", $url, 'category in permalink is translated' );
$r = OT_Test::get( wp_parse_url( $url, PHP_URL_PATH ) );
OT_Test::same( 200, $r->code, 'and resolves' );
OT_Test::has( 'Articolo italiano', $r->body, 'to the right post' );
OT_Test::has( 'Corpo italiano', OT_Test::get( '/it/chi-siamo/' )->body, 'pages still work' );
$wp_rewrite->set_permalink_structure( '/%postname%/' ); flush_rewrite_rules();

// Cost.
global $wpdb;
$rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . OpenTranslate\Install::table( 'strings' ) );
OT_Test::get( '/it/' ); OT_Test::get( '/' );
OT_Test::same( $rows, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . OpenTranslate\Install::table( 'strings' ) ), 'visits write nothing' );
