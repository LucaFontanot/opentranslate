<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Plugin;
$v = Plugin::versions();
$B = get_option( 'home' );
foreach ( get_posts( array( 'post_type' => array( 'post', 'page', 'book' ), 'numberposts' => -1, 'post_status' => 'any' ) ) as $p ) { wp_delete_post( $p->ID, true ); }
$cat   = wp_insert_term( 'News ' . uniqid(), 'category', array( 'slug' => 'news-' . uniqid() ) )['term_id'];
$child = wp_insert_term( 'Local ' . uniqid(), 'category', array( 'slug' => 'local-' . uniqid(), 'parent' => $cat ) )['term_id'];
$cs    = get_term( $cat )->slug; $ls = get_term( $child )->slug;
$v->save( 'term', $cat, 'it', array( 'title' => 'Notizie', 'slug' => "notizie-$cat", 'status' => 'publish' ) );
$v->save( 'term', $child, 'it', array( 'title' => 'Locali', 'slug' => "locali-$child", 'status' => 'publish' ) );
$page = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => 'About us', 'post_name' => 'about-us', 'post_content' => '<p>English body <a href="/first-post/">read</a> <a href="https://other.test/x">ext</a></p>' ) );
$sub  = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => 'Team', 'post_name' => 'team', 'post_parent' => $page, 'post_content' => 'Team english<!--nextpage-->Second english' ) );
$post = Liberonda_Translate_Test::post( array( 'post_title' => 'First post', 'post_name' => 'first-post', 'post_content' => 'Post english', 'post_category' => array( $cat, $child ) ) );
$only = Liberonda_Translate_Test::post( array( 'post_title' => 'Only english', 'post_name' => 'only-english', 'post_content' => 'Zebra text' ) );
$v->save( 'post', $page, 'it', array( 'title' => 'Chi siamo', 'content' => '<p>Corpo italiano <a href="/first-post/#x">leggi</a> <a href="https://other.test/x">est</a></p>', 'slug' => 'chi-siamo', 'status' => 'publish' ) );
$v->save( 'post', $sub, 'it', array( 'title' => 'Squadra', 'content' => 'Squadra uno<!--nextpage-->Squadra due', 'slug' => 'squadra', 'status' => 'publish' ) );
$v->save( 'post', $post, 'it', array( 'title' => 'Primo articolo', 'content' => 'Articolo italiano pappagallo', 'slug' => 'primo-articolo', 'status' => 'publish' ) );
$v->save( 'post', $post, 'de', array( 'title' => 'Entwurf', 'content' => 'Geheimer Entwurf', 'status' => 'draft' ) );
$v->set_meta( 'post', $post, 'it', '_yoast_wpseo_title', 'Titolo SEO' );
update_post_meta( $post, '_yoast_wpseo_title', 'SEO title' );

$r = Liberonda_Translate_Test::get( '/it/chi-siamo/' );
Liberonda_Translate_Test::same( 200, $r->code, 'translated page URL' );
Liberonda_Translate_Test::has( 'Corpo italiano', $r->body, 'translated content' );
Liberonda_Translate_Test::lacks( 'English body', $r->body, 'no original content' );
Liberonda_Translate_Test::has( '<title>Chi siamo', $r->body, 'translated document title' );
Liberonda_Translate_Test::has( 'lang="it-IT"', $r->body, 'html lang' );
Liberonda_Translate_Test::has( 'hreflang="en" href="' . $B . '/about-us/"', $r->body, 'hreflang en' );
Liberonda_Translate_Test::has( 'hreflang="it" href="' . $B . '/it/chi-siamo/"', $r->body, 'hreflang it' );
Liberonda_Translate_Test::has( 'hreflang="x-default" href="' . $B . '/about-us/"', $r->body, 'hreflang x-default' );
Liberonda_Translate_Test::lacks( 'hreflang="de"', $r->body, 'no hreflang for a missing language' );
Liberonda_Translate_Test::has( '<link rel="canonical" href="' . $B . '/it/chi-siamo/"', $r->body, 'canonical' );
Liberonda_Translate_Test::has( 'href="' . $B . '/it/primo-articolo/#x"', $r->body, 'internal link follows the language' );
Liberonda_Translate_Test::has( 'href="https://other.test/x"', $r->body, 'external link untouched' );
Liberonda_Translate_Test::ok( empty( $r->headers['set-cookie'] ), 'no cookies, so pages can be cached' );
$en = Liberonda_Translate_Test::get( '/about-us/' );
preg_match_all( '/<link rel="alternate" hreflang[^>]+>/', $en->body, $a ); preg_match_all( '/<link rel="alternate" hreflang[^>]+>/', $r->body, $b );
Liberonda_Translate_Test::same( $a[0], $b[0], 'hreflang is reciprocal' );
Liberonda_Translate_Test::has( 'English body', $en->body, 'original is intact' );
Liberonda_Translate_Test::has( 'href="/first-post/"', $en->body, 'original links are intact' );
Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::get( '/about-us/', array( 'Accept-Language' => 'it' ) )->code, 'no redirect by browser language' );

$r = Liberonda_Translate_Test::get( '/it/chi-siamo/squadra/2/' );
Liberonda_Translate_Test::has( 'Squadra due', $r->body, 'child page, second part' );
$r = Liberonda_Translate_Test::get( '/it/primo-articolo/' );
Liberonda_Translate_Test::same( 200, $r->code, 'translated post URL' );
Liberonda_Translate_Test::has( 'Articolo italiano', $r->body, 'translated post' );
$link = get_term_link( $child ); $path = wp_parse_url( $link, PHP_URL_PATH );
$itp  = "/it/category/notizie-$cat/locali-$child/";
$r = Liberonda_Translate_Test::get( $itp );
Liberonda_Translate_Test::same( 200, $r->code, 'translated nested category URL' );
Liberonda_Translate_Test::has( 'Locali', $r->body, 'translated term name' );
Liberonda_Translate_Test::has( 'Primo articolo', $r->body, 'archive lists translated titles' );
Liberonda_Translate_Test::has( 'hreflang="en" href="' . $link . '"', $r->body, 'category hreflang' );
foreach ( array( '/it/', '/it/feed/', '/it/author/admin/', '/it/' . gmdate( 'Y' ) . '/', '/it/wp-sitemap.xml', '/it/wp-json/', '/it/primo-articolo/feed/' ) as $p ) {
	if ( '/it/wp-sitemap.xml' === $p && ! apply_filters( 'wp_sitemaps_enabled', true ) ) { continue; }
	Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::get( $p )->code, "$p works" );
}
Liberonda_Translate_Test::has( 'Primo articolo', Liberonda_Translate_Test::get( '/it/feed/' )->body, 'feed is translated' );
if ( apply_filters( 'wp_sitemaps_enabled', true ) ) { // SEO plugins replace the sitemaps of WordPress: see seo-plugins.
	Liberonda_Translate_Test::has( '/it/primo-articolo/', Liberonda_Translate_Test::get( '/it/wp-sitemap-posts-post-1.xml' )->body, 'sitemap lists translated URLs' );
	Liberonda_Translate_Test::has( '/it/wp-sitemap.xml', Liberonda_Translate_Test::get( '/robots.txt' )->body, 'robots.txt announces it' );
}
Liberonda_Translate_Test::has( 'Primo articolo', Liberonda_Translate_Test::get( '/it/?s=pappagallo' )->body, 'search finds translated text' );
// The feed holds the results only: themes can add recent posts to an empty results page.
Liberonda_Translate_Test::has( 'primo-articolo', Liberonda_Translate_Test::get( '/it/?s=pappagallo&feed=rss2' )->body, 'search feed finds translated text' );
Liberonda_Translate_Test::lacks( 'primo-articolo', Liberonda_Translate_Test::get( '/it/?s=Post+english&feed=rss2' )->body, 'search ignores the replaced original' );
Liberonda_Translate_Test::has( 'Only english', Liberonda_Translate_Test::get( '/it/?s=zebra' )->body, 'search falls back for untranslated posts' );
$r = Liberonda_Translate_Test::get( '/it/only-english/' );
Liberonda_Translate_Test::same( 200, $r->code, 'untranslated post shows the original' );
Liberonda_Translate_Test::has( '<link rel="canonical" href="' . $B . '/only-english/"', $r->body, 'canonical points to the original' );
Liberonda_Translate_Test::lacks( 'hreflang="it"', $r->body, 'and it is not announced as Italian' );
$r = Liberonda_Translate_Test::get( '/it/first-post/' );
Liberonda_Translate_Test::same( array( 301, "$B/it/primo-articolo/" ), array( $r->code, $r->location ), 'original slug redirects' );
$r = Liberonda_Translate_Test::get( '/it/about-us/?a=1' );
Liberonda_Translate_Test::same( array( 301, "$B/it/chi-siamo/?a=1" ), array( $r->code, $r->location ), 'original page slug redirects and keeps the query' );
$r = Liberonda_Translate_Test::get( '/it/chi-siamo' );
Liberonda_Translate_Test::same( array( 301, "$B/it/chi-siamo/" ), array( $r->code, $r->location ), 'trailing slash' );
Liberonda_Translate_Test::same( 404, Liberonda_Translate_Test::get( '/it/non-esiste/' )->code, '404' );
Liberonda_Translate_Test::same( 404, Liberonda_Translate_Test::get( '/chi-siamo/' )->code, 'translated slug does not exist in the default language' );
Liberonda_Translate_Test::lacks( 'Geheimer', Liberonda_Translate_Test::get( '/de/first-post/' )->body, 'drafts are not public' );
Liberonda_Translate_Test::lacks( 'Geheimer', Liberonda_Translate_Test::get( '/de/first-post/?preview=true&liberonda_translate_preview=1' )->body, 'nor through a preview URL' );
$j = json_decode( Liberonda_Translate_Test::get( "/wp-json/wp/v2/posts/$post?lang=it" )->body, true );
Liberonda_Translate_Test::same( 'Primo articolo', $j['title']['rendered'] ?? '', 'headless: ?lang=it' );
$j = json_decode( Liberonda_Translate_Test::get( "/wp-json/wp/v2/posts/$post" )->body, true );
Liberonda_Translate_Test::same( 'First post', $j['title']['rendered'] ?? '', 'headless: default' );

// Static front page.
update_option( 'show_on_front', 'page' ); update_option( 'page_on_front', $page ); update_option( 'page_for_posts', $sub );
Liberonda_Translate_Test::has( 'Corpo italiano', Liberonda_Translate_Test::get( '/it/' )->body, 'static front page' );
Liberonda_Translate_Test::has( 'hreflang="it" href="' . $B . '/it/"', Liberonda_Translate_Test::get( '/' )->body, 'front page hreflang' );
Liberonda_Translate_Test::has( 'Primo articolo', Liberonda_Translate_Test::get( '/it/chi-siamo/squadra/' )->body, 'posts page' );
update_option( 'show_on_front', 'posts' );

// Slugs.
$dup = Liberonda_Translate_Test::post( array( 'post_title' => 'Other', 'post_content' => 'x' ) );
Liberonda_Translate_Test::same( 'chi-siamo-2', $v->save( 'post', $dup, 'it', array( 'slug' => 'chi-siamo' ) )->slug, 'slugs stay unique across posts and pages' );
Liberonda_Translate_Test::same( 'only-english-2', $v->save( 'post', $dup, 'it', array( 'slug' => 'only-english' ) )->slug, 'slug of an untranslated original is reserved' );

// Permalinks with categories.
global $wp_rewrite;
$wp_rewrite->set_permalink_structure( '/%category%/%postname%/' ); flush_rewrite_rules();
$url = liberonda_translate_get_permalink( $post, 'it' );
Liberonda_Translate_Test::has( "/it/notizie-$cat/", $url, 'category in permalink is translated' );
$r = Liberonda_Translate_Test::get( wp_parse_url( $url, PHP_URL_PATH ) );
Liberonda_Translate_Test::same( 200, $r->code, 'and resolves' );
Liberonda_Translate_Test::has( 'Articolo italiano', $r->body, 'to the right post' );
Liberonda_Translate_Test::has( 'Corpo italiano', Liberonda_Translate_Test::get( '/it/chi-siamo/' )->body, 'pages still work' );
$wp_rewrite->set_permalink_structure( '/%postname%/' ); flush_rewrite_rules();

// Cost.
global $wpdb;
$rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Liberonda\Translate\Install::table( 'strings' ) );
Liberonda_Translate_Test::get( '/it/' ); Liberonda_Translate_Test::get( '/' );
Liberonda_Translate_Test::same( $rows, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Liberonda\Translate\Install::table( 'strings' ) ), 'visits write nothing' );
