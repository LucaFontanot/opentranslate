<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Languages;
use Liberonda\Translate\Plugin;

$v    = Plugin::versions();
$l    = Plugin::languages();
$B    = get_option( 'home' );
$keep = array();
foreach ( array( 'liberonda_translate_languages', 'liberonda_translate_settings', 'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts' ) as $name ) {
	$keep[ $name ] = get_option( $name );
}
$mu = WPMU_PLUGIN_DIR . '/liberonda-translate-test-urls.php';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $mu, '<?php
add_action( "init", function () {
	register_post_type( "liberonda_translate_book", array( "public" => true, "has_archive" => true, "rewrite" => array( "slug" => "books" ) ) );
	register_post_type( "liberonda_translate_doc", array( "public" => true, "hierarchical" => true, "rewrite" => array( "slug" => "docs" ) ) );
} );
add_action( "init", function () {
	// Like shop plugins do: the archive has the address of a page.
	$page = get_page_by_path( "about" );
	if ( $page ) {
		register_post_type( "liberonda_translate_shop", array( "public" => true, "has_archive" => get_page_uri( $page ) ) );
	}
} );
if ( isset( $_SERVER["HTTP_X_LIBERONDA_TRANSLATE_COUNT"] ) ) {
	$GLOBALS["liberonda_translate_reads"]  = 0;
	$GLOBALS["liberonda_translate_writes"] = array();
	add_filter( "query", function ( $q ) {
		if ( preg_match( "/^[\s(]*(SELECT|SHOW|SET|DESCRIBE)\b/i", $q ) ) {
			++$GLOBALS["liberonda_translate_reads"];
		} elseif ( false === strpos( $q, "_transient_" ) ) { // Caches WordPress renews by itself, in any language.
			$GLOBALS["liberonda_translate_writes"][] = $q;
		}
		return $q;
	} );
	add_action( "shutdown", function () { echo "<!--count:" . $GLOBALS["liberonda_translate_reads"] . ":" . base64_encode( implode( "\n", $GLOBALS["liberonda_translate_writes"] ) ) . ":-->"; }, 0 );
}
' );
register_post_type( 'liberonda_translate_book', array( 'public' => true, 'has_archive' => true, 'rewrite' => array( 'slug' => 'books' ) ) );
register_post_type( 'liberonda_translate_doc', array( 'public' => true, 'hierarchical' => true, 'rewrite' => array( 'slug' => 'docs' ) ) );

$setup = static function ( $structure, $settings = array() ) {
	global $wp_rewrite;
	update_option( 'liberonda_translate_settings', $settings );
	$wp_rewrite->set_permalink_structure( $structure );
	flush_rewrite_rules( false );
};
// Paths with the expected status, or the expected redirect target.
$check = static function ( $label, array $paths, $headers = array(), $origin = null ) use ( $B ) {
	foreach ( $paths as $path => $want ) {
		$r = Liberonda_Translate_Test::get( $path, $headers );
		if ( is_int( $want ) ) {
			Liberonda_Translate_Test::same( $want, $r->code, "$label: $path" );
		} else {
			Liberonda_Translate_Test::same( ( null === $origin ? $B : $origin ) . $want, $r->location, "$label: $path redirects" );
		}
	}
};
$heads = static function ( $body ) {
	preg_match_all( '/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"/', $body, $m );
	return array_combine( $m[1], $m[2] );
};
$make = static function ( $slug, $it = '', $args = array() ) use ( $v ) {
	$id = Liberonda_Translate_Test::post( $args + array( 'post_title' => "EN $slug", 'post_name' => $slug, 'post_content' => "Body EN $slug" ) );
	if ( $it ) {
		$v->save( 'post', $id, 'it', array( 'title' => "IT $it", 'slug' => $it, 'content' => "Body IT $it", 'status' => 'publish' ) );
	}
	return $id;
};

foreach ( get_posts( array( 'post_type' => array( 'post', 'page', 'liberonda_translate_book', 'liberonda_translate_doc' ), 'numberposts' => -1, 'post_status' => 'any' ) ) as $p ) { wp_delete_post( $p->ID, true ); }
$l->save( array( Languages::from_locale( 'en_US' ), Languages::from_locale( 'it_IT' ), Languages::from_locale( 'de_DE' ), Languages::from_locale( 'ar' ) ) );
$setup( '/%postname%/' );

$page   = array( 'post_type' => 'page' );
$about  = $make( 'about', 'chi-siamo', $page );
$team   = $make( 'team', 'squadra', $page + array( 'post_parent' => $about ) );
$plain  = $make( 'history', '', $page + array( 'post_parent' => $about ) );
$other  = $make( 'services', '', $page );
$team2  = $make( 'team', 'squadra', $page + array( 'post_parent' => $other ) );
$front  = $make( 'start', 'inizio', $page );
$blog   = $make( 'blog', 'diario', $page );
$date   = array( 'post_date' => '2024-05-06 10:00:00' );
$first  = $make( 'first', 'primo', $date );
$only   = $make( 'only', '', $date + array( 'post_content' => 'one<!--nextpage-->two' ) );
$cyr    = $make( 'cyrillic', 'привет-мир', $date );
$secret = $make( 'secret', 'segreto', $date + array( 'post_password' => 'pw' ) );
$hidden = $make( 'private', 'privato', $date + array( 'post_status' => 'private' ) );
$book   = $make( 'novel', 'romanzo', array( 'post_type' => 'liberonda_translate_book' ) );
$doc    = $make( 'guide', 'guida', array( 'post_type' => 'liberonda_translate_doc' ) );
$sub    = $make( 'install', 'installa', array( 'post_type' => 'liberonda_translate_doc', 'post_parent' => $doc ) );
$draft  = $make( 'upcoming' );
$v->save( 'post', $draft, 'it', array( 'title' => 'Bozza', 'slug' => 'bozza', 'status' => 'draft' ) );
$ru     = '/it/' . rawurlencode( 'привет-мир' ) . '/';

// Slugs and hierarchy.
$check( 'slugs', array(
	'/it/chi-siamo/squadra/' => 200, '/it/services/squadra/' => 200, '/it/squadra/' => 404, '/it/chi-siamo/history/' => 200,
	'/it/about/squadra/' => '/it/chi-siamo/squadra/', '/it/chi-siamo/team/' => '/it/chi-siamo/squadra/', '/it/about/team/' => '/it/chi-siamo/squadra/',
	'/it/about/history/?a=1' => '/it/chi-siamo/history/?a=1', '/it/services/team/' => '/it/services/squadra/',
	$ru => 200, '/it/cyrillic/' => '/it/' . strtolower( rawurlencode( 'привет-мир' ) ) . '/',
	'/it/books/' => 200, '/it/books/romanzo/' => 200, '/it/books/novel/' => '/it/books/romanzo/',
	'/it/docs/guida/installa/' => 200, '/it/docs/guide/installa/' => '/it/docs/guida/installa/',
	'/it/only/2/' => 200, '/it/only/9/' => '/it/only/', '/it/comments/feed/' => 200, '/it/2024/05/' => 200, '/it/page/99/' => 404,
	'/it/segreto/' => 200, '/it/privato/' => 404, '/it/bozza/' => 404, "/it/?p=$first" => '/it/primo/', "/it/?page_id=$about" => '/it/chi-siamo/',
	'/IT/primo/' => 200, '/en/first/?a=1' => '/first/?a=1', '/en/' => '/',
) );
Liberonda_Translate_Test::has( 'Body IT squadra', Liberonda_Translate_Test::get( '/it/services/squadra/' )->body, 'same slug on two parents' );
Liberonda_Translate_Test::lacks( 'Body IT segreto', Liberonda_Translate_Test::get( '/it/segreto/' )->body, 'password needed' );
$old = $make( 'en', '', $page );
$check( 'page named like the default language', array( '/en/' => 200 ) );
wp_delete_post( $old, true );
Liberonda_Translate_Test::same( array( 'it-2', 'de-2', 'fr' ), array( get_post( $a = $make( 'it', '', $page ) )->post_name, get_post( $b = $make( 'de' ) )->post_name, get_post( $c = $make( 'fr', '', $page ) )->post_name ), 'addresses of languages are reserved' );
foreach ( array( $a, $b, $c ) as $id ) { wp_delete_post( $id, true ); }

// Search engines.
Liberonda_Translate_Test::has( '<link rel="canonical" href="' . $B . '/only/2/"', Liberonda_Translate_Test::get( '/it/only/2/' )->body, 'canonical of an untranslated page keeps the page number' );
if ( apply_filters( 'wp_sitemaps_enabled', true ) ) { // SEO plugins replace the sitemaps of WordPress: see seo-plugins.
	$map = Liberonda_Translate_Test::get( '/it/wp-sitemap-posts-post-1.xml' )->body;
	Liberonda_Translate_Test::has( '/it/primo/', $map, 'sitemap has translated posts' );
	Liberonda_Translate_Test::lacks( '/it/only/', $map, 'sitemap leaves out what is canonical elsewhere' );
	Liberonda_Translate_Test::has( '/only/', Liberonda_Translate_Test::get( '/wp-sitemap-posts-post-1.xml' )->body, 'the original sitemap is complete' );
}
$r = Liberonda_Translate_Test::get( '/it/books/' );
Liberonda_Translate_Test::same( array( 'en' => "$B/books/", 'it' => "$B/it/books/", 'de' => "$B/de/books/", 'ar' => "$B/ar/books/", 'x-default' => "$B/books/" ), $heads( $r->body ), 'archive hreflang' );
Liberonda_Translate_Test::lacks( 'og:locale:alternate" content="ar"', $r->body, 'og:locale has only valid values' );
Liberonda_Translate_Test::same( array(), $heads( Liberonda_Translate_Test::get( '/it/?s=primo' )->body ), 'no hreflang where noindex' );
Liberonda_Translate_Test::has( '<html dir="rtl" lang="ar"', Liberonda_Translate_Test::get( '/ar/' )->body, 'direction without a language pack' );
Liberonda_Translate_Test::lacks( 'dir="rtl"', Liberonda_Translate_Test::get( '/it/' )->body, 'only for that language' );

for ( $i = 0; $i < 11; $i++ ) { $books[] = $make( "book-$i", '', array( 'post_type' => 'liberonda_translate_book', 'post_content' => 'x' ) ); }
Liberonda_Translate_Test::same( "$B/books/page/2/", $heads( Liberonda_Translate_Test::get( '/it/books/page/2/?x=1' )->body )['en'] ?? '', 'archive hreflang keeps the page number' );
foreach ( $books as $id ) { wp_delete_post( $id, true ); }

// Translations never reach the original, not even through the cache or a later save.
$cat = wp_insert_term( 'Original term', 'category', array( 'description' => 'Original description' ) )['term_id'];
$v->save( 'term', $cat, 'it', array( 'title' => 'Termine', 'content' => 'Descrizione', 'status' => 'publish' ) );
wp_set_post_categories( $first, array( $cat ) );
$method = $_SERVER['REQUEST_METHOD'] ?? null;
$_SERVER['REQUEST_METHOD'] = 'GET';
$views  = array(
	'list'           => static function () { return ( new WP_Query( array( 'post_type' => 'post', 'posts_per_page' => 50, 'post_status' => 'publish', 'perm' => 'readable' ) ) )->posts; },
	'small list'     => static function () { return ( new WP_Query( array( 'post_type' => 'post', 'posts_per_page' => 5, 'orderby' => 'date', 'order' => 'ASC' ) ) )->posts; },
	'single view'    => static function () use ( $first ) {
		global $wp_query, $wp_the_query;
		$wp_query = $wp_the_query = new WP_Query( array( 'p' => $first ) );
		get_queried_object();
		do_action( 'wp', $GLOBALS['wp'] );
		$object   = $wp_query->queried_object;
		$wp_query->the_post();
		return array( $object, $GLOBALS['post'] );
	},
	'setup_postdata' => static function () use ( $first ) {
		global $post;
		$list = get_posts( array( 'include' => array( $first ) ) );
		foreach ( $list as $post ) {
			setup_postdata( $post );
			Liberonda_Translate_Test::same( array( 'Body IT primo', 'IT primo' ), array( get_the_content(), $post->post_title ), 'setup_postdata: the template sees the translation' );
		}
		Liberonda_Translate_Test::same( 'EN first', $list[0]->post_title, 'setup_postdata: the list of the caller is intact' );
		return array( $post );
	},
	'terms'          => static function () use ( $cat, $first ) {
		$list = array( get_term( $cat ), get_terms( array( 'include' => array( $cat ), 'hide_empty' => false ) )[0], get_the_terms( $first, 'category' )[0] );
		Liberonda_Translate_Test::same( array( 'Termine', 'Termine', 'Termine' ), wp_list_pluck( $list, 'name' ), 'terms are translated' );
		return array();
	},
);
foreach ( $views as $label => $view ) {
	foreach ( array( 'cold', 'warm' ) as $state ) {
		if ( 'cold' === $state ) { clean_post_cache( $first ); clean_term_cache( $cat, 'category' ); }
		$posts = $l->in( 'it', $view );
		wp_reset_postdata();
		Liberonda_Translate_Test::ok( ! $posts || in_array( 'IT primo', wp_list_pluck( $posts, 'post_title' ), true ), "$label, $state: translated" );
		$cached = wp_cache_get( $first, 'posts' );
		Liberonda_Translate_Test::ok( ! $cached || array( 'EN first', 'Body EN first' ) === array( $cached->post_title, $cached->post_content ), "$label, $state: cached post is the original" );
		$cached = wp_cache_get( $cat, 'terms' );
		Liberonda_Translate_Test::ok( ! $cached || array( 'Original term', 'Original description' ) === array( $cached->name, $cached->description ), "$label, $state: cached term is the original" );
		wp_update_post( array( 'ID' => $first, 'menu_order' => wp_rand( 1, 9999 ) ) );
		wp_update_term( $cat, 'category', array( 'slug' => uniqid( 'term-' ) ) );
		$row = $GLOBALS['wpdb']->get_row( "SELECT post_title, post_content FROM {$GLOBALS['wpdb']->posts} WHERE ID = $first", ARRAY_N );
		Liberonda_Translate_Test::same( array( 'EN first', 'Body EN first' ), $row, "$label, $state: post in the database is the original" );
		Liberonda_Translate_Test::same( 'Original term', $GLOBALS['wpdb']->get_var( "SELECT name FROM {$GLOBALS['wpdb']->terms} WHERE term_id = $cat" ), "$label, $state: term in the database is the original" );
	}
}
$l->in( 'it', static function () use ( $cat ) {
	wp_update_term( $cat, 'category', array( 'slug' => uniqid( 'term-' ) ) );
	Liberonda_Translate_Test::same( array( 'Original term', 'Original description' ), array( WP_Term::get_instance( $cat )->name, WP_Term::get_instance( $cat )->description ), 'a term saved in Italian keeps the original' );
	wp_update_term( $cat, 'category', array( 'name' => 'New name' ) );
	Liberonda_Translate_Test::same( 'New name', WP_Term::get_instance( $cat )->name, 'and accepts a new name' );
} );
$l->in( 'it', static function () use ( $first ) { wp_update_post( array( 'ID' => $first, 'menu_order' => 5 ) ); } );
Liberonda_Translate_Test::same( 'EN first', $GLOBALS['wpdb']->get_var( "SELECT post_title FROM {$GLOBALS['wpdb']->posts} WHERE ID = $first" ), 'a post saved in Italian keeps the original' );
$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query();
if ( null === $method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $method; }
wp_delete_term( $cat, 'category' );

// Programs that run without a request.
$uri = $_SERVER['REQUEST_URI'] ?? '';
$_SERVER['REQUEST_URI'] = '';
Liberonda_Translate_Test::same( "$B/it/", Plugin::get( 'links' )->current_in( 'it' ), 'without a request the address is the home page' );
$_SERVER['REQUEST_URI'] = $uri;

// Rewrite rules saved while home_url() carries a language.
$l->in( 'it', static function () { flush_rewrite_rules( false ); } );
delete_option( 'rewrite_rules' );
Liberonda_Translate_Test::get( '/it/primo/' );
wp_cache_delete( 'rewrite_rules', 'options' ); wp_cache_delete( 'alloptions', 'options' ); wp_cache_delete( 'notoptions', 'options' );
$rules = implode( ' ', array_keys( (array) get_option( 'rewrite_rules' ) ) );
Liberonda_Translate_Test::has( ' about/?$ ', $rules, 'rules built by an Italian visit have original page paths' );
Liberonda_Translate_Test::lacks( 'chi-siamo', $rules, 'and no translated ones' );
$check( 'rules saved in Italian', array( '/robots.txt' => 200, '/it/primo/' => 200, '/first/' => 200 ) );

// Comments return to the page they were sent from.
$r = Liberonda_Translate_Test::get( '/wp-comments-post.php', array( 'Referer' => "$B/it/primo/" ), array( 'method' => 'POST', 'body' => array( 'comment_post_ID' => $first, 'comment' => uniqid( 'c' ), 'author' => 'a', 'email' => 'a@example.test' ) ) );
Liberonda_Translate_Test::has( "$B/it/primo/", $r->location, 'comment redirect keeps the language' );

// Untranslated pages sent to the default language.
$setup( '/%postname%/', array( 'untranslated' => 'default' ) );
$check( 'untranslated', array( '/it/only/2/?a=1' => '/only/2/?a=1', '/it/first/' => '/it/primo/', '/it/primo/' => 200 ) );

// Static front page and posts page.
$setup( '/%postname%/' );
update_option( 'show_on_front', 'page' ); update_option( 'page_on_front', $front ); update_option( 'page_for_posts', $blog );
$check( 'front page', array( '/it/' => 200, '/it/inizio/' => '/it/', '/it/start/' => '/it/', "/it/?page_id=$front" => '/it/', '/it/diario/' => 200, '/it/blog/' => '/it/diario/', '/it/blog/feed/' => '/it/diario/feed/' ) );
update_option( 'show_on_front', 'posts' );

// Prefix on the default language.
$setup( '/%postname%/', array( 'prefix_default' => true ) );
$entry = $make( 'entertainment' );
$check( 'prefix_default', array(
	'/' => '/en/', '/about/team/?q=1' => '/en/about/team/?q=1', '/entertainment/' => '/en/entertainment/', '/en/entertainment/' => 200,
	'/en/' => 200, '/it/primo/' => 200, '/robots.txt' => 200, '/wp-json/' => 200, '/en/primo/' => 404, '/nothing/' => 404,
) );
$r = Liberonda_Translate_Test::get( '/it/primo/' );
Liberonda_Translate_Test::same( array( 'en' => "$B/en/first/", 'it' => "$B/it/primo/", 'x-default' => "$B/en/first/" ), $heads( $r->body ), 'hreflang with the prefix' );
global $wp_rewrite;
add_filter( 'got_rewrite', '__return_true' );
Liberonda_Translate_Test::has( 'RewriteRule . ' . wp_parse_url( "$B/", PHP_URL_PATH ) . 'index.php [L]', $wp_rewrite->mod_rewrite_rules(), '.htaccess has no language' );
remove_filter( 'got_rewrite', '__return_true' );
$links = $make( 'links' );
$v->save( 'post', $links, 'it', array( 'content' => "<a href=\"$B/en/first/\">a</a><a href=\"/about/team/?x=1#y\">b</a><a href=\"/?p=$first\">c</a>", 'status' => 'publish' ) );
$body = Liberonda_Translate_Test::get( '/it/links/' )->body;
Liberonda_Translate_Test::has( "<a href=\"$B/it/primo/\">a</a><a href=\"$B/it/chi-siamo/squadra/?x=1#y\">b</a><a href=\"$B/it/primo/\">c</a>", str_replace( '&#038;', '&', $body ), 'links in content follow the language' );

// Other permalink structures.
$setup( '/%year%/%monthnum%/%day%/%postname%/' );
$check( 'dates', array( '/it/2024/05/06/primo/' => 200, '/it/2024/05/06/first/' => '/it/2024/05/06/primo/', '/it/2024/05/06/only/2/' => 200, '/it/chi-siamo/' => 200 ) );
$setup( '/archives/%post_id%' );
$check( 'numbers', array( "/it/archives/$first" => 200, '/it/about/team' => '/it/chi-siamo/squadra', '/it/chi-siamo/' => '/it/chi-siamo' ) );
$setup( '/index.php/%postname%/' );
$check( 'index.php', array( '/index.php/it/' => 200, '/index.php/it/chi-siamo/squadra/' => 200, '/index.php/it/about/team/' => '/index.php/it/chi-siamo/squadra/', '/index.php/it/first/' => '/index.php/it/primo/', '/index.php/about/' => 200 ) );
$r = Liberonda_Translate_Test::get( '/index.php/it/primo/' );
Liberonda_Translate_Test::same( array( 'en' => "$B/index.php/first/", 'it' => "$B/index.php/it/primo/", 'x-default' => "$B/index.php/first/" ), $heads( $r->body ), 'hreflang with index.php' );
Liberonda_Translate_Test::same( "$B/", $l->in( 'en', static function () { return Plugin::get( 'urls' )->convert( get_option( 'home' ) . '/index.php/it/', 'en' ); } ), 'home with index.php' );
$setup( '' );
$r = Liberonda_Translate_Test::get( "/?p=$first" );
Liberonda_Translate_Test::same( array( 200, array() ), array( $r->code, $heads( $r->body ) ), 'plain permalinks: no alternates' );
Liberonda_Translate_Test::same( array( 'en' ), array_keys( liberonda_translate_get_languages() ), 'plain permalinks: the switcher has nothing to offer' );
$j = json_decode( Liberonda_Translate_Test::get( "/?rest_route=/wp/v2/posts/$first&lang=it" )->body, true );
Liberonda_Translate_Test::same( 'IT primo', $j['title']['rendered'] ?? '', 'plain permalinks: headless use still works' );

// One domain per language.
$rows = $l->all();
$rows['it']['domain'] = 'it.example.test:8080';
$l->save( array_values( $rows ) );
$it = array( 'Host' => 'it.example.test:8080' );
$O  = 'http://it.example.test:8080';
$setup( '/%postname%/', array( 'url_mode' => 'domain', 'untranslated' => 'default' ) );
$check( 'domains', array( '/' => 200, '/chi-siamo/squadra/' => 200, '/about/team/' => '/chi-siamo/squadra/', '/first/' => '/primo/', '/primo' => '/primo/' ), $it, $O );
$check( 'domains, untranslated', array( '/only/' => '/only/', '/wp-admin/edit.php' => '/wp-admin/edit.php' ), $it );
$r = Liberonda_Translate_Test::get( '/primo/', $it );
Liberonda_Translate_Test::same( array( 'en' => "$B/first/", 'it' => "$O/primo/", 'x-default' => "$B/first/" ), $heads( $r->body ), 'domains: hreflang, only for languages with a domain' );
Liberonda_Translate_Test::same( $heads( $r->body ), $heads( Liberonda_Translate_Test::get( '/first/' )->body ), 'domains: reciprocal' );
Liberonda_Translate_Test::has( "$O/wp-comments-post.php", $r->body, 'domains: forms stay on the domain' );
foreach ( array( 'wp-includes/', 'wp-content/themes/', 'wp-content/plugins/', 'wp-admin/admin-ajax.php' ) as $x ) { Liberonda_Translate_Test::lacks( "$B/$x", str_replace( '\\/', '/', $r->body ), "domains: $x comes from the domain" ); }
Liberonda_Translate_Test::same( array( "$O/wp-admin/admin-ajax.php", get_option( 'siteurl' ) . '/wp-admin/edit.php' ), $l->in( 'it', static function () { return array_map( array( Plugin::get( 'urls' ), 'filter_asset_url' ), array( admin_url( 'admin-ajax.php' ), admin_url( 'edit.php' ) ) ); } ), 'domains: requests go to the domain, the dashboard does not' );
$check( 'domains, unknown host', array( '/first/' => 200 ), array( 'Host' => 'unknown.example.test:' . wp_parse_url( $B, PHP_URL_PORT ) ) );
$setup( '', array( 'url_mode' => 'domain' ) );
Liberonda_Translate_Test::same( array( 'en' => "$B/?p=$first", 'it' => "$O/?p=$first", 'x-default' => "$B/?p=$first" ), $heads( Liberonda_Translate_Test::get( "/?p=$first", $it )->body ), 'domains work with plain permalinks' );

// Cost: more posts and links must not mean more queries.
$l->save( array( Languages::from_locale( 'en_US' ), Languages::from_locale( 'it_IT' ), Languages::from_locale( 'de_DE' ) ) );
$setup( '/%postname%/' );
$count = static function ( $path ) {
	Liberonda_Translate_Test::get( $path ); // Fills caches that WordPress keeps in the database.
	preg_match( '/<!--count:(\d+):(.*?):-->/', Liberonda_Translate_Test::get( $path, array( 'X-Liberonda-Translate-Count' => '1' ) )->body, $m );
	return array( (int) ( $m[1] ?? -1 ), isset( $m[2] ) ? base64_decode( $m[2] ) : 'not measured' );
};
for ( $i = 0; $i < 12; $i++ ) {
	$ids[] = $make( "many-$i", "molti-$i", array( 'post_type' => $i < 8 ? 'post' : 'page', 'post_content' => 'x' ) );
	$v->save( 'post', end( $ids ), 'it', array( 'content' => str_repeat( "<a href=\"/many-$i/\">x</a> <a href=\"/many-" . ( ( $i + 5 ) % 12 ) . '/">y</a> ', 3 ) ) );
}
$en = $count( '/' );
$sv = $count( '/it/' );
Liberonda_Translate_Test::ok( $en[0] > 0 && $sv[0] - $en[0] <= 12, "a list costs a few more queries, not some for each post or link ({$en[0]} and {$sv[0]})" );
Liberonda_Translate_Test::same( '', $sv[1], 'visits write nothing to the database' );

// Restore.
unlink( $mu );
foreach ( get_posts( array( 'post_type' => array( 'post', 'page', 'liberonda_translate_book', 'liberonda_translate_doc' ), 'numberposts' => -1, 'post_status' => 'any' ) ) as $p ) { wp_delete_post( $p->ID, true ); }
foreach ( $keep as $name => $value ) {
	update_option( $name, $value );
}
unregister_post_type( 'liberonda_translate_book' );
unregister_post_type( 'liberonda_translate_doc' );
$setup( $keep['permalink_structure'], (array) $keep['liberonda_translate_settings'] );
