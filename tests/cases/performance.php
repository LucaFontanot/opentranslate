<?php
// phpcs:ignoreFile -- Test code.
/**
 * Limits on the queries the plugin adds to a page. They must not grow with the content.
 */

use Liberonda\Translate\API;
use Liberonda\Translate\Install;
use Liberonda\Translate\Plugin;

( static function () {
global $wpdb;
wp_set_current_user( 1 );
$u    = uniqid( 'pf' );
$v    = Plugin::versions();
$spy  = WPMU_PLUGIN_DIR . '/lbt-performance.php';

wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $spy, '<?php
if ( empty( $_SERVER["HTTP_X_LIBERONDA_TRANSLATE_COUNT"] ) ) { return; }
define( "SAVEQUERIES", true );
add_action( "shutdown", function () { global $wpdb; $n = array(); foreach ( $wpdb->queries as $q ) { if ( false !== strpos( $q[0], "liberonda-translate" ) || false !== strpos( $q[2], "Liberonda Translate" ) ) { $n[] = preg_replace( "/\s+/", " ", substr( $q[0], 0, 110 ) ) . " <- " . substr( $q[2], -110 ); } } echo "<!--lbt:" . base64_encode( wp_json_encode( $n ) ) . "-->"; }, 999 );' );
register_shutdown_function( static function () use ( $spy ) { @unlink( $spy ); } );
// A source with as many objects as there are posts.
$mu = WPMU_PLUGIN_DIR . '/lbt-sample.php';
file_put_contents( $mu, "<?php require WP_PLUGIN_DIR . '/liberonda-translate/tests/samples/source.php';" );
register_shutdown_function( static function () use ( $mu ) { @unlink( $mu ); array_map( 'delete_option', array( 'liberonda_translate_sample', 'liberonda_translate_sample_save', 'liberonda_translate_sample_fault' ) ); } );
// The switches of the sample load with the other options: what is counted is the work of Liberonda Translate.
add_option( 'liberonda_translate_sample_save', '', '', true );
add_option( 'liberonda_translate_sample_fault', '', '', true );
sleep( 3 ); // OPcache looks at files every two seconds.
$cookie  = LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( 1, time() + 600, 'logged_in' ) . '; ' . AUTH_COOKIE . '=' . wp_generate_auth_cookie( 1, time() + 600, 'auth' );
$queries = static function ( $path, $admin = false ) use ( $cookie ) {
	$headers = array( 'X-Liberonda-Translate-Count' => '1' ) + ( $admin ? array( 'Cookie' => $cookie ) : array() );
	Liberonda_Translate_Test::get( $path, $headers ); // The first visit can fill caches.
	$r = Liberonda_Translate_Test::get( $path, $headers );
	Liberonda_Translate_Test::same( 200, $r->code, "$path answers" );
	return preg_match( '/<!--lbt:([\w+\/=]*)-->/', $r->body, $m ) ? json_decode( base64_decode( $m[1] ), true ) : array_fill( 0, 999, 'no counter' );
};
$limit   = static function ( $max, $list, $label ) { Liberonda_Translate_Test::ok( count( $list ) <= $max, "$label: " . count( $list ) . " of $max" . ( count( $list ) <= $max ? '' : "\n        " . implode( "\n        ", $list ) ) ); };

$posts = array();
$terms = array();
$links = '';
$cat   = wp_insert_term( "Speed $u", 'category' )['term_id'];
$v->save( 'term', $cat, 'it', array( 'title' => "Velocità $u", 'slug' => "velocita-$u", 'status' => 'publish' ) );
$grow = static function ( $n ) use ( &$posts, &$terms, &$links, $u, $cat, $v ) {
	for ( $i = 0; $i < $n; $i++ ) {
		$k       = count( $posts );
		$term    = wp_insert_term( "Speed $u $k", 'category' )['term_id'];
		$terms[] = $term;
		$v->save( 'term', $term, 'it', array( 'title' => "Voce $u $k", 'slug' => "voce-$u-$k", 'status' => 'publish' ) );
		$above   = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => "Above $u $k", 'post_name' => "above-$u-$k" ) );
		$page    = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => "Page $u $k", 'post_name' => "page-$u-$k", 'post_parent' => $above ) );
		$links  .= '<p><a href="' . get_permalink( $page ) . '">x</a> <a href="' . home_url( "/nothing-$u-$k/" ) . '">y</a></p>';
		$post    = Liberonda_Translate_Test::post( array( 'post_title' => "Post $u $k", 'post_name' => "post-$u-$k", 'post_content' => $links, 'post_category' => array( $cat, $term ), 'meta_input' => array( '_yoast_wpseo_metadesc' => 'x' ) ) );
		foreach ( array( $above => 'sopra', $page => 'pagina', $post => 'articolo' ) as $id => $name ) {
			$v->save( 'post', $id, 'it', array( 'title' => "$name $u $k", 'slug' => "$name-$u-$k", 'content' => $links, 'status' => 'publish' ) );
			$v->set_meta( 'post', $id, 'it', '_yoast_wpseo_metadesc', "desc $k" );
		}
		array_push( $posts, $above, $page, $post );
	}
	$items = array();
	for ( $i = 1; $i <= count( $posts ); $i++ ) { $items[ $i ] = array( 'title' => "Item $u $i", 'lang' => $i % 2 ? 'en' : 'it', 'texts' => array_fill( 0, $i, array( 'text' => "Text $u $i", 'label' => '', 'html' => false ) ) ); }
	update_option( 'liberonda_translate_sample', $items, false );
};
$path  = static function ( $id, $lang ) { return wp_parse_url( Plugin::languages()->in( $lang, static function () use ( $id ) { return get_permalink( $id ); } ), PHP_URL_PATH ); };
$pages = static function () use ( $queries, $u, $cat, $path, &$posts ) {
	return array(
		'archive'   => $queries( "/it/category/velocita-$u/" ),
		'post'      => $queries( $path( end( $posts ), 'it' ) ),
		'REST list' => $queries( "/wp-json/wp/v2/posts?per_page=50&lang=it&categories=$cat" ),
		'terms'     => $queries( "/wp-admin/edit-tags.php?taxonomy=category&s=$u", true ),
		'posts'     => $queries( "/wp-admin/edit.php?s=$u", true ),
		'overview'  => $queries( "/wp-admin/admin.php?page=liberonda-translate&kind=post:post&s=$u", true ),
		'source'    => $queries( '/wp-admin/admin.php?page=liberonda-translate&kind=source:sample&todo=de', true ),
		'editor'    => $queries( '/wp-admin/admin.php?page=liberonda-translate&object=sample&id=' . ( count( $posts ) - 1 ) . '&lang=de', true ),
	);
};
$grow( 3 );
$few = $pages();
$grow( 7 );
$many = $pages();
foreach ( $many as $name => $list ) {
	Liberonda_Translate_Test::ok( count( $list ) <= count( $few[ $name ] ) + 1, "$name: the queries do not grow with the content (" . count( $few[ $name ] ) . ', ' . count( $list ) . ')' . "\n        " . implode( "\n        ", array_diff( $list, $few[ $name ] ) ) );
}
$limit( 16, $many['archive'], 'translated archive' );
$limit( 18, $many['post'], 'translated post' );
$limit( 13, $many['REST list'], 'REST list' );
$limit( 2, $many['terms'], 'list of terms' );
$limit( 2, $many['posts'], 'list of posts' );
$limit( 8, $many['overview'], 'overview' );
$limit( 4, $many['source'], 'overview of a source' );
$limit( 4, $many['editor'], 'editor of a source' );
$limit( 2, $queries( $path( $posts[11], 'en' ) ), 'post in the default language' );
$limit( 2, $queries( "/category/speed-$u/" ), 'archive in the default language' );
$limit( 1, $queries( '/wp-admin/index.php', true ), 'dashboard' );

/* The address of a page is found with an index, whatever the size of the site. */
$html = Liberonda_Translate_Test::get( $path( $posts[29], 'it' ) )->body;
Liberonda_Translate_Test::has( "/it/sopra-$u-9/pagina-$u-9/", $html, 'links still lead to the translation, ancestors included' );
Liberonda_Translate_Test::has( "/it/nothing-$u-9/", $html, 'and unknown ones to the language' );

/* Tables: every query of the plugin finds its rows with an index. */
$table = Install::table( 'versions' );
$plan  = static function ( $sql ) use ( $wpdb ) { $found = array(); foreach ( $wpdb->get_results( "EXPLAIN $sql" ) as $row ) { $found[ $row->table ] = $row; } return $found; };
$wpdb->last_error = '';
$row = $plan( "SELECT v.lang, COUNT(*) FROM $table v USE INDEX (state) JOIN $wpdb->posts o ON o.ID = v.object_id AND o.post_type = 'post' AND o.post_status = 'publish' WHERE v.object_type = 'post' AND v.status = 'publish' AND v.pending = 0 GROUP BY v.lang" )['v'];
Liberonda_Translate_Test::same( array( 'state', true ), array( $row->key, false !== strpos( (string) $row->Extra, 'Using index' ) ), 'progress is counted without reading texts' );
$row = $plan( "SELECT object_id FROM $table WHERE object_type = 'post' AND lang = 'it' AND slug = 'articolo-$u-9'" )[ $table ];
Liberonda_Translate_Test::ok( in_array( $row->key, array( 'slug', 'state', 'object_lang' ), true ) && 'ALL' !== $row->type, 'a slug is found with an index' );
$have = static function ( $name ) use ( $wpdb ) { $keys = array(); foreach ( $wpdb->get_results( 'SHOW INDEX FROM ' . Install::table( $name ) ) as $k ) { $keys[ $k->Key_name ][] = $k->Column_name; } return $keys; };
Liberonda_Translate_Test::same( array( 'object_type', 'object_id', 'lang' ), $have( 'versions' )['object_lang'], 'one version for each object and language' );
Liberonda_Translate_Test::same( array( 'object_type', 'object_id', 'lang', 'status', 'pending' ), $have( 'versions' )['state'], 'index of the states' );
Liberonda_Translate_Test::same( array( 'object_type', 'object_id', 'lang', 'meta_key' ), $have( 'meta' )['object_meta'], 'index of the fields' );
Liberonda_Translate_Test::same( array( 'lang', 'hash' ), $have( 'memory' )['lang_hash'], 'index of the memory' );
$asked = get_num_queries();
Plugin::get( 'memory' )->find( 'it', array_map( 'strval', range( 1, 400 ) ), 'de' );
Liberonda_Translate_Test::same( 1, get_num_queries() - $asked, 'the memory is asked once for an object, from any language' );
Liberonda_Translate_Test::ok( ! isset( $v->get( 'post', $posts[2], 'it' )->segments ) && isset( $v->whole( 'post', $posts[2], 'it' )->segments ), 'pages do not load the segment map' );
$find = new Liberonda\Translate\Admin();
Liberonda_Translate_Test::same( array( 0, 10, '' ), array( $find->find_posts( 'post', 'it', "Post $u", 1 )['total'], $find->find_posts( 'post', 'de', "Post $u", 1 )['total'], $wpdb->last_error ), 'what is left to do in each language' );

/* The finished list of site texts. */
$strings = Plugin::get( 'strings' );
$strings->add( array( array( "Fast $u", 'default', '' ) ) );
$sid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE original = %s', Install::table( 'strings' ), "Fast $u" ) );
$see = static function () use ( $strings, $u ) { return Plugin::languages()->in( 'it', static function () use ( $strings, $u ) { return $strings->get( "Fast $u", 'default' ); } ); };
$strings->translate( $sid, 'it', 'Uno' );
Liberonda_Translate_Test::same( false, get_option( 'liberonda_translate_texts_it' ), 'an edit drops the list' );
$strings->store();
$list = get_option( 'liberonda_translate_texts_it' );
Liberonda_Translate_Test::same( 'Uno', $list['map']['default'][''][ "Fast $u" ] ?? '', 'which is written again at the end' );
Liberonda_Translate_Test::same( get_option( 'liberonda_translate_texts' )['it'], $list['mark'], 'with the current mark' );
$strings->translate( $sid, 'it', 'Due' );
Liberonda_Translate_Test::same( 'Due', $see(), 'the next edit is seen at once' );
add_option( 'liberonda_translate_texts_it', $list, '', false ); // Someone else, who read the tables before the edit.
$strings->store();
$strings->translate( $sid, 'it', 'Tre' );
update_option( 'liberonda_translate_texts_it', $list, false );
Liberonda_Translate_Test::same( 'Tre', $see(), 'a list made before an edit is never used' );
$strings->translate( $sid, 'it', '' );
Liberonda_Translate_Test::same( "Fast $u", $see(), 'and a removed text goes away' );
$strings->store();

@unlink( $spy );
@unlink( $mu );
delete_option( 'liberonda_translate_sample' );
foreach ( $posts as $id ) { wp_delete_post( $id, true ); }
foreach ( array_merge( $terms, array( $cat ) ) as $id ) { wp_delete_term( $id, 'category' ); }
$wpdb->delete( Install::table( 'strings' ), array( 'id' => $sid ) );
} )();
