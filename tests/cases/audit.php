<?php
// phpcs:ignoreFile -- Test code.
/**
 * Findings of the security audit before the first release.
 */

use Liberonda\Translate\API;
use Liberonda\Translate\Plugin;

( static function () {
wp_set_current_user( 1 );
$u       = uniqid( 'au' );
$contrib = Liberonda_Translate_Test::user( 'audit_contrib', 'contributor' );
$v       = Plugin::versions();

/* A contributor whose draft has the ID of a term cannot reach the term by naming another type. */
$term = wp_insert_term( "Audit $u", 'category' )['term_id'];
while ( get_post( $term ) ) { $term = wp_insert_term( uniqid( 'Audit ' ), 'category' )['term_id']; }
$post = Liberonda_Translate_Test::post( array( 'import_id' => $term, 'post_status' => 'draft', 'post_author' => $contrib, 'post_title' => "Draft $u" ) );
Liberonda_Translate_Test::same( $term, $post, 'same ID' );
$v->save( 'term', $term, 'it', array( 'title' => 'Categoria', 'status' => 'publish' ) );
$path = "/liberonda-translate/v1/post/$post";
foreach ( array(
	'read'   => array( 'GET', "$path/it?type=Term", null ),
	'term'   => array( 'GET', "$path/it?type=term", null ),
	'tabs'   => array( 'GET', "$path?type=TERM", null ),
	'write'  => array( 'POST', "$path/it", array( 'type' => 'Term', 'rows' => array( array( 'key' => 'title', 'target' => 'HACKED' ) ) ) ),
	'status' => array( 'POST', "$path/it/status", array( 'type' => 'Term', 'status' => 'draft' ) ),
	'delete' => array( 'DELETE', "$path/it?type=Term", null ),
	'id'     => array( 'GET', "$path/it?id=1", null ),
) as $name => $call ) {
	Liberonda_Translate_Test::same( 403, Liberonda_Translate_Test::rest( $call[0], $call[1], 'audit_contrib', $call[2] )->code, "another type: $name" );
}
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( array( 'Categoria', 'publish' ), array( $v->get( 'term', $term, 'it' )->title ?? '', $v->get( 'term', $term, 'it' )->status ?? '' ), 'the term is intact' );
Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::rest( 'GET', "$path/it", 'audit_contrib' )->code, 'the own draft still works' );
Liberonda_Translate_Test::same( false, Plugin::can_translate( 'Term', $term ), 'only two types exist' );

/* Only people with the translation capability use a paid service. */
Liberonda_Translate_Test::same( 403, Liberonda_Translate_Test::rest( 'POST', "$path/it/machine", 'audit_contrib' )->code, 'contributor cannot spend' );
wp_set_current_user( $contrib );
Liberonda_Translate_Test::same( 'liberonda_translate_forbidden', API::machine_translate( $post, 'it' )->get_error_code(), 'nor through the API' );
wp_set_current_user( 1 );

/* A service cannot add markup. */
$settings = get_option( 'liberonda_translate_settings', array() );
$answer   = array();
$provider = static function ( $list ) use ( &$answer ) { $list['audit'] = array( 'label' => 'Audit', 'fields' => array(), 'callback' => static function ( $texts ) use ( &$answer ) { return array_map( static function ( $t ) use ( &$answer ) { return $answer[ $t ] ?? ''; }, $texts ); } ); return $list; };
add_filter( 'liberonda_translate_providers', $provider );
update_option( 'liberonda_translate_settings', array( 'machine_provider' => 'audit' ) + (array) $settings );
$sent = array(
	"<strong>One $u</strong>"                     => array( "<strong onmouseover=\"alert(1)\">Uno $u</strong>", false ),
	"<strong>Two $u</strong>"                     => array( "<strong style=\"position:fixed\">Due $u</strong>", false ),
	"<strong>Three $u</strong>"                   => array( "<strong/onclick=alert(1)>Tre $u</strong>", false ),
	"<em>Open $u</em>"                            => array( "Aperto $u</em><em onfocus=x ", false ),
	"<a href=\"/x\">Four $u</a>"                  => array( "<a href=\"javascript:alert(1)\">Quattro $u</a>", false ),
	"<a href=\"/x?a=1&amp;b=2\" title=\"T\">Five $u</a>" => array( "<a title='Titolo' href='/x?a=1&b=2'>Cinque $u</a>", true ),
	"<strong>Six $u</strong> &amp; more"          => array( "<strong>Sei $u</strong> &amp; altro", true ),
	"Seven $u"                                    => array( "Sette \"$u\"", "Sette ”{$u}”" ),
);
foreach ( $sent as $text => $case ) { $answer[ $text ] = $case[0]; }
$got = Plugin::get( 'machine' )->translate( 'it', array_combine( array_keys( $sent ), array_keys( $sent ) ) );
foreach ( $sent as $text => $case ) {
	Liberonda_Translate_Test::same( false === $case[1] ? null : ( true === $case[1] ? $case[0] : $case[1] ), $got[ $text ] ?? null, 'service answers ' . $case[0] );
}
Liberonda_Translate_Test::same( array(), Plugin::get( 'memory' )->find( 'it', array( "<strong>One $u</strong>" ) ), 'the memory does not keep it either' );
remove_filter( 'liberonda_translate_providers', $provider );
update_option( 'liberonda_translate_settings', $settings );

/* as_system() always filters. */
$r = API::as_system( static function () use ( $post ) { return API::save_translation( $post, 'it', array( 'title' => 'Ok<script>1</script>', 'content' => '<p onclick="x">Ciao</p><script>1</script>' ) ); } );
Liberonda_Translate_Test::lacks( '<script', $r['title'] . $r['content'], 'as_system filters scripts' );
Liberonda_Translate_Test::lacks( 'onclick', $r['content'], 'as_system filters handlers' );

/* Requests of visitors. Queries and writes are counted by a small plugin in the site itself. */
$spy = WPMU_PLUGIN_DIR . '/lbt-audit.php';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $spy, '<?php
if ( ! empty( $_SERVER["HTTP_X_LIBERONDA_TRANSLATE_HIDE"] ) ) { add_filter( "option_liberonda_translate_languages", function ( $l ) { foreach ( (array) $l as $i => $x ) { if ( "it" === $x["code"] ) { $l[ $i ]["live"] = false; } } return $l; } ); }
$GLOBALS["liberonda_translate_writes"] = array();
add_filter( "query", function ( $q ) { if ( preg_match( "/^\\s*(INSERT|UPDATE|DELETE|REPLACE)/i", $q ) ) { $GLOBALS["liberonda_translate_writes"][] = substr( $q, 0, 160 ); } return $q; } );
add_action( "shutdown", function () { global $wpdb; echo "<!--lbt:" . $wpdb->num_queries . "|" . implode( "~", $GLOBALS["liberonda_translate_writes"] ) . "-->"; } );' );
sleep( 3 ); // OPcache looks at files every two seconds.
$count = static function ( $r ) { return preg_match( '/<!--lbt:(\d+)\|(.*?)-->/s', $r->body, $m ) ? array( (int) $m[1], $m[2] ) : array( 0, 'no counter' ); };
$base  = $count( Liberonda_Translate_Test::get( '/it/' ) )[0];
$many  = $count( Liberonda_Translate_Test::get( '/it/', array(), array( 'method' => 'POST', 'body' => array( 'category_name' => str_repeat( 'a/', 5000 ) . 'a', 'tag' => str_repeat( 'b/', 5000 ) . 'b' ) ) ) )[0];
Liberonda_Translate_Test::ok( $base > 0 && $many > 0 && $many < $base + 60, "long requests cost no more queries ($base, $many)" );
$v->save( 'term', $term, 'it', array( 'slug' => "categoria-$u", 'status' => 'publish' ) );
Liberonda_Translate_Test::post( array( 'post_title' => "In $u", 'post_category' => array( $term ) ) );
Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::get( "/it/category/categoria-$u/" )->code, 'translated term address' );
foreach ( array( '/', '/it/', '/de/' ) as $path ) { Liberonda_Translate_Test::get( $path ); }
$writes = array();
foreach ( array( '/', '/it/', '/de/', '/it/', '/' ) as $path ) { $w = $count( Liberonda_Translate_Test::get( $path ) )[1]; if ( false !== strpos( $w, 'styles_for_blocks' ) || false !== strpos( $w, 'liberonda-translate' ) ) { $writes[] = "$path $w"; } }
Liberonda_Translate_Test::same( array(), $writes, 'changing language writes nothing' );

$draft = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => "Secret $u", 'post_name' => "secret-$u" ) );
$v->save( 'post', $draft, 'it', array( 'title' => 'Bozza', 'slug' => "bozza-$u", 'status' => 'draft' ) );
$r = Liberonda_Translate_Test::get( "/it/bozza-$u/?preview=1" );
$n = Liberonda_Translate_Test::get( "/it/never-$u/?preview=1" );
Liberonda_Translate_Test::same( array( $n->code, str_replace( 'never', 'bozza', $n->location ) ), array( $r->code, $r->location ), 'a draft address answers like one that does not exist' );
Liberonda_Translate_Test::same( 404, Liberonda_Translate_Test::get( "/it/bozza-$u/" )->code, 'nor without preview' );

global $wpdb;
$strings = Liberonda\Translate\Install::table( 'strings' );
Plugin::get( 'strings' )->add( array( array( 'Invalid post ID.', 'default', '' ) ) );
$sid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE original = %s AND domain = %s', $strings, 'Invalid post ID.', 'default' ) );
if ( $sid ) {
	Plugin::get( 'strings' )->translate( $sid, 'it', "ID segreto $u" );
	Liberonda_Translate_Test::has( "ID segreto $u", Liberonda_Translate_Test::get( '/wp-json/wp/v2/posts/99999999?lang=it' )->body, 'site text of a visible language' );
	Liberonda_Translate_Test::lacks( 'ID segreto', Liberonda_Translate_Test::get( '/wp-json/wp/v2/posts/99999999?lang=it', array( 'X-Liberonda-Translate-Hide' => '1' ) )->body, 'site text of a hidden language' );
	Plugin::get( 'strings' )->translate( $sid, 'it', '' );
} else {
	Liberonda_Translate_Test::ok( false, 'the site text was not added' );
}
unlink( $spy );
wp_delete_post( $draft, true );
wp_delete_post( $post, true );
wp_delete_term( $term, 'category' );
} )();
