<?php
// phpcs:ignoreFile -- Test code. Tests the SEO plugin that is active: one at a time.
use Liberonda\Translate\Plugin;
$liberonda_translate_seo = defined( 'WPSEO_VERSION' ) ? 'yoast' : ( class_exists( 'RankMath' ) ? 'rankmath' : ( defined( 'SEOPRESS_VERSION' ) ? 'seopress' : '' ) );
if ( ! $liberonda_translate_seo ) { WP_CLI::log( 'seo-plugins    skipped, no supported plugin is active' ); return; }
WP_CLI::log( "seo-plugins    testing $liberonda_translate_seo" );
( static function () use ( $liberonda_translate_seo ) { // Own scope: the runner uses short variable names too.
global $wpdb;
$v = Plugin::versions();
$u = uniqid();
$B = get_option( 'home' );
$keys = array(
	'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_opengraph-title', '_yoast_wpseo_opengraph-description', '_yoast_wpseo_twitter-title', '_yoast_wpseo_twitter-description' ),
	'rankmath' => array( 'rank_math_title', 'rank_math_description', 'rank_math_facebook_title', 'rank_math_facebook_description', 'rank_math_twitter_title', 'rank_math_twitter_description' ),
	'seopress' => array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_social_fb_title', '_seopress_social_fb_desc', '_seopress_social_twitter_title', '_seopress_social_twitter_desc' ),
)[ $liberonda_translate_seo ];
// Yoast fills its table only on production sites.
$mu = WPMU_PLUGIN_DIR . '/lbt-test-seo.php';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $mu, '<?php add_filter( "Yoast\\\\WP\\\\SEO\\\\should_index_indexables", "__return_true", 1 );' );
if ( 'yoast' === $liberonda_translate_seo ) { add_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true', 1 ); }

// Rank Math prints nothing until its setup is finished or skipped.
if ( 'rankmath' === $liberonda_translate_seo ) { update_option( 'rank_math_registration_skip', 1 ); update_option( 'rank_math_wizard_completed', 1 ); update_option( 'rank_math_is_configured', 1 ); }
// Freshly installed plugins add their sitemap rules at the next flush, in a process that starts with the options above.
Liberonda_Translate_Test::get( '/' ); WP_CLI::launch_self( 'rewrite flush', array(), array(), false, true ); wp_cache_flush_runtime();

$cat = wp_insert_term( "Topic $u", 'category', array( 'slug' => "topic-$u" ) )['term_id'];
$v->save( 'term', $cat, 'it', array( 'title' => "Argomento $u", 'slug' => "argomento-$u", 'content' => 'Descrizione italiana', 'status' => 'publish' ) );
$make = static function ( $slug, $title, $it, $data = array() ) use ( $v, $cat, $u ) {
	$id = Liberonda_Translate_Test::post( $data + array( 'post_title' => $title, 'post_name' => "$slug-$u", 'post_content' => 'English body', 'post_excerpt' => 'English excerpt', 'post_category' => array( $cat ) ) );
	if ( $it ) { $v->save( 'post', $id, 'it', array( 'title' => $it, 'slug' => "$slug-ita-$u", 'content' => 'Corpo italiano', 'excerpt' => isset( $data['post_excerpt'] ) ? '' : 'Riassunto italiano', 'status' => 'publish' ) ); }
	return $id;
};
$full  = $make( 'full', 'Full english', 'Pieno italiano' );
$plain = $make( 'plain', 'Plain english', 'Semplice italiano' );
$only  = $make( 'only', 'Only english', '' );
// WordPress reads pages in another way, and here the description comes from the content.
$page  = $make( 'page', 'Page english', 'Pagina & "italiana"', array( 'post_type' => 'page', 'post_excerpt' => '' ) );
foreach ( $keys as $i => $k ) {
	Liberonda_Translate_Test::ok( $v->is_translatable_meta( $k ), "$k is translatable" );
	update_post_meta( $full, $k, "SeoEN$i" );
	$v->set_meta( 'post', $full, 'it', $k, "SeoIT$i" );
}
$primary = array( 'yoast' => '_yoast_wpseo_primary_category', 'rankmath' => 'rank_math_primary_category', 'seopress' => '_seopress_robots_primary_cat' )[ $liberonda_translate_seo ];
Liberonda_Translate_Test::ok( ! $v->is_translatable_meta( $primary ), 'the primary category is shared' );
if ( 'yoast' === $liberonda_translate_seo ) { $wpdb->query( "TRUNCATE {$wpdb->prefix}yoast_indexable" ); $wpdb->query( "TRUNCATE {$wpdb->prefix}yoast_indexable_hierarchy" ); }
wp_cache_flush_runtime();

$head = static function ( $path ) { $r = Liberonda_Translate_Test::get( $path ); return (object) array( 'code' => $r->code, 'body' => str_replace( '\/', '/', strtok( $r->body, "\1" ) ), 'head' => str_replace( '\/', '/', substr( $r->body, 0, (int) strpos( $r->body, '</head>' ) ) ) ); };
$one  = static function ( $pattern, $html, $label ) { Liberonda_Translate_Test::same( 1, preg_match_all( $pattern, $html ), $label ); };
// Italian is visited first, when nothing is stored yet, and again after the default language.
foreach ( array( 'first', 'second' ) as $visit ) {
	$h = $head( "/it/full-ita-$u/" );
	Liberonda_Translate_Test::same( 200, $h->code, "page, $visit visit" );
	foreach ( array( 0, 1, 2, 3 ) as $i ) { Liberonda_Translate_Test::has( "SeoIT$i", $h->head, "text $i in Italian, $visit visit" ); }
	Liberonda_Translate_Test::lacks( 'SeoEN', $h->head, "no text in the original language, $visit visit" );
	$one( '~<title>~', $h->head, 'one title' );
	$one( '~rel="canonical"~', $h->head, 'one canonical' );
	$one( '~property="og:url"~', $h->head, 'one og:url' );
	$one( '~property="og:locale"~', $h->head, 'one og:locale' );
	$one( '~hreflang="it"~', $h->head, 'one hreflang' );
	Liberonda_Translate_Test::has( "rel=\"canonical\" href=\"$B/it/full-ita-$u/\"", $h->head, "canonical, $visit visit" );
	Liberonda_Translate_Test::has( "property=\"og:url\" content=\"$B/it/full-ita-$u/\"", $h->head, "og:url, $visit visit" );
	Liberonda_Translate_Test::has( 'property="og:locale" content="it_IT"', $h->head, "og:locale, $visit visit" );
	if ( 'seopress' !== $liberonda_translate_seo ) {
		Liberonda_Translate_Test::has( '"it-IT"', $h->head, 'schema language' );
		Liberonda_Translate_Test::lacks( "$B/full-$u/\"", preg_replace( '~<link rel="alternate"[^>]+>~', '', $h->head ), "schema URLs, $visit visit" );
	}
	$h = $head( "/it/plain-ita-$u/" );
	Liberonda_Translate_Test::has( 'Semplice italiano', $h->head, "title made from the version, $visit visit" );
	Liberonda_Translate_Test::lacks( 'Plain english', $h->head, "no original title, $visit visit" );
	Liberonda_Translate_Test::lacks( 'English excerpt', $h->head, "no original description, $visit visit" );
	Liberonda_Translate_Test::has( 'Riassunto italiano', $h->head, "description made from the version, $visit visit" );
	$h = $head( "/it/page-ita-$u/" );
	Liberonda_Translate_Test::same( 200, $h->code, "Italian page, $visit visit" );
	Liberonda_Translate_Test::same( 1, preg_match( '~<title>Pagina (&amp;|&#038;) .{1,8}italiana~', $h->head ), "page title, escaped once, $visit visit" );
	Liberonda_Translate_Test::lacks( 'amp;amp', $h->head, "nothing escaped twice, $visit visit" );
	Liberonda_Translate_Test::has( 'Corpo italiano', $h->head, "page description from the content, $visit visit" );
	foreach ( array( 'Page english', 'English body' ) as $x ) { Liberonda_Translate_Test::lacks( $x, $h->head, "Italian page without: $x, $visit visit" ); }
	$h = $head( "/page-$u/" );
	Liberonda_Translate_Test::has( 'Page english', $h->head, "original page, $visit visit" );
	foreach ( array( 'italian', 'Pagina' ) as $x ) { Liberonda_Translate_Test::lacks( $x, $h->head, "original page without: $x, $visit visit" ); }
	$h = $head( "/it/category/argomento-$u/" );
	Liberonda_Translate_Test::has( "Argomento $u", $h->head, "category title, $visit visit" );
	Liberonda_Translate_Test::lacks( "Topic $u", $h->head, "no original category title, $visit visit" );
	Liberonda_Translate_Test::has( "rel=\"canonical\" href=\"$B/it/category/argomento-$u/\"", $h->head, "category canonical, $visit visit" );
	$h = $head( "/it/only-$u/" );
	Liberonda_Translate_Test::has( "rel=\"canonical\" href=\"$B/only-$u/\"", $h->head, "untranslated page points to the original, $visit visit" );
	Liberonda_Translate_Test::has( "property=\"og:url\" content=\"$B/only-$u/\"", $h->head, "og:url of an untranslated page, $visit visit" );
	$h = $head( "/full-$u/" );
	foreach ( array( 0, 1, 2, 3 ) as $i ) { Liberonda_Translate_Test::has( "SeoEN$i", $h->head, "text $i in English, $visit visit" ); }
	Liberonda_Translate_Test::lacks( 'SeoIT', $h->head, "original without translations, $visit visit" );
	Liberonda_Translate_Test::lacks( '/it/', preg_replace( '~<link rel="alternate"[^>]+>~', '', $h->head ), "original without translated links, $visit visit" );
	$h = $head( "/category/topic-$u/" );
	Liberonda_Translate_Test::has( "Topic $u", $h->head, "original category, $visit visit" );
	Liberonda_Translate_Test::lacks( 'Argomento', $h->head, "original category without translation, $visit visit" );
}
if ( 'yoast' === $liberonda_translate_seo ) {
	$rows = wp_json_encode( $wpdb->get_results( "SELECT permalink, title, breadcrumb_title, description FROM {$wpdb->prefix}yoast_indexable" ), JSON_UNESCAPED_SLASHES );
	Liberonda_Translate_Test::has( 'SeoEN0', $rows, 'the Yoast table holds the original' );
	foreach ( array( '/it/', 'SeoIT', 'Argomento', 'italiano' ) as $x ) { Liberonda_Translate_Test::lacks( $x, $rows, "the Yoast table has no: $x" ); }
	$bc = static function ( $url ) { return str_replace( '\/', '/', Liberonda_Translate_Test::get( $url )->body ); };
	$cp = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => 'Parent page', 'post_name' => "parent-$u" ) );
	$cc = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => 'Child page', 'post_name' => "child-$u", 'post_parent' => $cp, 'post_content' => '[wpseo_breadcrumb]' ) );
	$v->save( 'post', $cp, 'it', array( 'title' => 'Pagina madre', 'slug' => "madre-$u", 'status' => 'publish' ) );
	$v->save( 'post', $cc, 'it', array( 'title' => 'Pagina figlia', 'slug' => "figlia-$u", 'status' => 'publish' ) );
	Liberonda_Translate_Test::has( 'Parent page', $bc( "/parent-$u/child-$u/" ), 'original breadcrumb' );
	$x = $bc( "/it/madre-$u/figlia-$u/" );
	Liberonda_Translate_Test::has( "<a href=\"$B/it/madre-$u/\">Pagina madre</a>", $x, 'translated breadcrumb' );
	Liberonda_Translate_Test::lacks( 'Parent page', $x, 'breadcrumb without the original' );
	wp_delete_post( $cc, true ); wp_delete_post( $cp, true );
	// Native editing in a language must not reach the table either.
	$r = Liberonda_Translate_Test::rest( 'POST', "/wp/v2/posts/$plain", 'admin', array( 'title' => 'Titolo nativo' ), array( 'X-Liberonda-Translate' => "it:$plain" ) );
	Liberonda_Translate_Test::same( 200, $r->code, 'native save' );
	Liberonda_Translate_Test::lacks( 'nativo', wp_json_encode( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}yoast_indexable" ) ), 'native save leaves the Yoast table' );
}

// Sitemaps, twice because they can be cached.
// Rank Math clears its cache when posts are saved in wp-admin, not in WP-CLI.
if ( 'rankmath' === $liberonda_translate_seo ) { \RankMath\Sitemap\Cache::invalidate_storage(); }
$map = 'seopress' === $liberonda_translate_seo ? 'post-sitemap1.xml' : 'post-sitemap.xml';
$idx = 'seopress' === $liberonda_translate_seo ? 'sitemaps.xml' : 'sitemap_index.xml';
foreach ( array( 1, 2 ) as $i ) {
	$x = Liberonda_Translate_Test::get( "/$map" )->body;
	foreach ( array( 'full', 'plain', 'only' ) as $s ) { Liberonda_Translate_Test::has( "<loc>$B/$s-$u/</loc>", $x, "sitemap: $s, visit $i" ); }
	Liberonda_Translate_Test::lacks( '/it/', $x, "sitemap of the default language, visit $i" );
	$x = Liberonda_Translate_Test::get( "/it/$map" )->body;
	foreach ( array( 'full', 'plain' ) as $s ) { Liberonda_Translate_Test::has( "<loc>$B/it/$s-ita-$u/</loc>", $x, "Italian sitemap: $s, visit $i" ); }
	Liberonda_Translate_Test::lacks( "only-$u", $x, "Italian sitemap without untranslated posts, visit $i" );
	Liberonda_Translate_Test::has( "$B/it/$map", Liberonda_Translate_Test::get( "/it/$idx" )->body, "Italian sitemap index, visit $i" );
}
$x = Liberonda_Translate_Test::get( '/robots.txt' )->body;
$one( '~^Sitemap: ' . preg_quote( "$B/$idx", '~' ) . '\s*$~m', $x, 'robots.txt names the sitemap' );
$one( '~^Sitemap: ' . preg_quote( "$B/it/$idx", '~' ) . '\s*$~m', $x, 'robots.txt names the Italian sitemap' );

foreach ( array( $full, $plain, $only, $page ) as $id ) { wp_delete_post( $id, true ); }
wp_delete_term( $cat, 'category' );
@unlink( $mu );
} )();
