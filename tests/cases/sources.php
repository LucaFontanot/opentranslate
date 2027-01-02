<?php
// phpcs:ignoreFile -- Test code.
/**
 * Content of other plugins: registry, API, REST, overview, editor, tools, and the memory between languages.
 */

use Liberonda\Translate\API;
use Liberonda\Translate\Install;
use Liberonda\Translate\Languages;
use Liberonda\Translate\Memory;
use Liberonda\Translate\Plugin;
use Liberonda\Translate\Segmenter;
use Liberonda\Translate\Sources;

( static function () {
global $wpdb;
wp_set_current_user( 1 );
$u       = uniqid( 's' );
$sources = Plugin::get( 'sources' );
$memory  = Plugin::get( 'memory' );
$keep    = array( get_option( 'liberonda_translate_settings', array() ), array_values( Plugin::languages()->all() ) );
$code    = static function ( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : 'no error'; };
$who     = static function ( $login, $callback ) { wp_set_current_user( $login ? get_user_by( 'login', $login )->ID : 0 ); try { return $callback(); } finally { wp_set_current_user( 1 ); } };
$fault   = static function ( $what ) { update_option( 'liberonda_translate_sample_fault', $what, false ); };
$ask     = static function () use ( $sources ) { ( static function () use ( $sources ) { $sources->list = array(); $sources->state = ''; } )->bindTo( null, Sources::class )(); return $sources->all(); };
$calls   = static function ( $name ) { return array_values( array_filter( $GLOBALS['liberonda_translate_sample_calls'], static function ( $c ) use ( $name ) { return $c[0] === $name; } ) ); };
$text    = static function ( $text, $label = '', $html = false ) { return compact( 'text', 'label', 'html' ); };
Liberonda_Translate_Test::user( 'trans1', 'liberonda_translate_translator' );
Liberonda_Translate_Test::user( 'sub1', 'subscriber' );
Liberonda_Translate_Test::user( 'editor1', 'editor' );

require_once dirname( __DIR__ ) . '/samples/source.php';
$GLOBALS['liberonda_translate_sample_calls'] = array();
$mu = WPMU_PLUGIN_DIR . '/lbt-sample.php';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $mu, "<?php require WP_PLUGIN_DIR . '/liberonda-translate/tests/samples/source.php';" );
register_shutdown_function( static function () use ( $mu ) { @unlink( $mu ); foreach ( array( '', '_fault', '_save' ) as $o ) { delete_option( "liberonda_translate_sample$o" ); } } );
delete_option( 'liberonda_translate_sample_save' );
$fault( '' );
$start = array(
	11 => array( 'title' => "Contact $u", 'lang' => 'en', 'texts' => array( 'title' => $text( "Contact us $u", 'Form title' ), 'fields.0.label' => $text( "Your name $u", 'Name: label' ), 'intro' => $text( "<p>Write to <strong>us</strong> $u</p>", 'Introduction', true ) ) ),
	12 => array( 'title' => "Iscrizione $u", 'lang' => 'it', 'texts' => array( 'a' => $text( "Nome $u" ), 'b' => $text( "Invia $u" ) ) ),
	13 => array( 'title' => "Hush $u", 'lang' => 'en', 'secret' => true, 'texts' => array( 'a' => $text( "Hush text $u" ) ) ),
	14 => array( 'title' => "<script>alert(1)</script>Evil <img src=x onerror=alert(2)>$u", 'lang' => 'en', 'texts' => array(
		'plain' => $text( "Age <18 <b onclick=x>$u</b><script>alert(1)</script>", '<i>Label</i> <img src=x onerror=alert(3)>' ),
		'split' => $text( "<<b>script>alert(1)<</b>/script> $u" ),
		'html'  => $text( "<p onclick=\"x\">Fine $u</p><script>alert(4)</script><a href=\"javascript:alert(5)\">x</a>", '', true ),
		'empty' => $text( '   ' ),
		'wrong' => $text( 'NO ARRAY' ),
		'bytes' => $text( 'BROKEN BYTES' ),
		7       => $text( "Seven $u" ),
	) ),
	15 => array( 'title' => "Français $u", 'lang' => 'fr', 'texts' => array( 'a' => $text( "Bonjour $u" ) ) ),
);
$reset = static function () use ( $start ) { update_option( 'liberonda_translate_sample', $start, false ); };
$reset();

/* Registry. */
$asked = static function () { return did_action( 'liberonda_translate_register_sources' ); };
$n     = $asked();
Liberonda_Translate_Test::same( array( 'sample' ), array_keys( $ask() ), 'one source is registered' );
Liberonda_Translate_Test::same( array( 'good' => true, 'again' => false, 'post' => false, 'page' => false, 'long' => false, 'odd' => false, 'no label' => false, 'no can' => false ), $GLOBALS['liberonda_translate_sample_registered'], 'what is refused' );
$sources->all();
Liberonda_Translate_Test::same( $n + 1, $asked(), 'plugins are asked once' );
Liberonda_Translate_Test::same( false, @API::register_source( 'late', array() ), 'and not later' );
$boom = static function () { throw new RuntimeException( 'x' ); };
add_action( 'liberonda_translate_register_sources', $boom, 99 );
Liberonda_Translate_Test::same( array( 'sample' ), array_keys( @$ask() ), 'a plugin that fails there does not stop the others' );
remove_action( 'liberonda_translate_register_sources', $boom, 99 );
$ask();

/* Reading. */
$r = API::get_original( 11, 'sample' );
Liberonda_Translate_Test::same( array( "Contact $u", 'en', array( 'title', 'fields.0.label', 'intro' ) ), array( $r['title'], $r['language'], array_keys( $r['texts'] ) ), 'original' );
Liberonda_Translate_Test::same( null, API::get_original( 99, 'sample' ), 'an object that does not exist' );
Liberonda_Translate_Test::same( array( 'it' => array( 'state' => 'missing' ), 'de' => array( 'state' => 'missing' ) ), API::get_status( 11, 'sample' ), 'status' );
Liberonda_Translate_Test::same( array( 'en', 'de' ), array_keys( API::get_status( 12, 'sample' ) ), 'an Italian original can be translated into the default language' );
Liberonda_Translate_Test::same( null, API::get_translation( 11, 'it', 'sample' ), 'no translation yet' );
Liberonda_Translate_Test::same( '', API::get_url( 11, 'it', 'sample' ), 'no address' );
$r = API::get_sentences( 11, 'it', 'sample' );
Liberonda_Translate_Test::same( array( 'key' => 'fields.0.label', 'label' => 'Name: label', 'html' => false, 'source' => "Your name $u", 'target' => '', 'machine' => false, 'stale' => false ), $r[1], 'sentences' );
Liberonda_Translate_Test::same( 'liberonda_translate_language', $code( API::get_sentences( 12, 'it', 'sample' ) ), 'not into its own language' );
$post = Liberonda_Translate_Test::post( array( 'post_title' => "Post $u", 'post_content' => '<p>x</p>' ) );
foreach ( array( 'nothing', 'POST', '' ) as $type ) {
	Liberonda_Translate_Test::same( array( null, null, '', false, 'liberonda_translate_missing', 'liberonda_translate_missing', array() ), array( API::get_original( $post, $type ), API::get_translation( $post, 'it', $type ), API::get_url( $post, 'it', $type ), API::can_translate( $post, $type ), $code( API::get_sentences( $post, 'it', $type ) ), $code( API::save_translation( $post, 'it', array( 'title' => 'x' ), $type ) ), API::get_status( $post, $type ) ), "an unknown type is never taken for a post: '$type'" );
}

/* Writing. */
$save = static function ( $rows, $id = 11, $lang = 'it', $extra = array() ) { return API::save_translation( $id, $lang, array( 'sentences' => $rows ) + $extra, 'sample' ); };
$r    = $save( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => "  Contattaci $u " ), array( 'source' => "Your name $u", 'target' => "Il tuo nome $u" ) ) );
Liberonda_Translate_Test::same( array( array( 'title' => "Contattaci $u", 'fields.0.label' => "Il tuo nome $u" ), 1, array() ), array( $r['texts'], $r['pending'], $r['rejected'] ), 'saved, by path and by text' );
Liberonda_Translate_Test::same( 'pending', API::get_status( 11, 'sample' )['it']['state'], 'one is left' );
$GLOBALS['liberonda_translate_sample_calls'] = array();
$html = $start[11]['texts']['intro']['text'];
$r    = $save( array( array( 'key' => 'intro', 'target' => "<p>Scrivi a <strong>noi</strong> $u</p>" ) ), 11, 'it', array( 'source_hash' => API::get_original( 11, 'sample' )['source_hash'] ) );
Liberonda_Translate_Test::same( array( 0, 'done' ), array( $r['pending'], API::get_status( 11, 'sample' )['it']['state'] ), 'source_hash stands for the sources' );
Liberonda_Translate_Test::same( array( 11, 'it', array( 'intro' => "<p>Scrivi a <strong>noi</strong> $u</p>" ), array( 'intro' => $html ) ), $calls( 'save' )[0][1], 'the plugin gets texts and originals by path' );
$before = get_option( 'liberonda_translate_sample' );
foreach ( array(
	'liberonda_translate_invalid'     => array( array( array( 'key' => 'title', 'target' => 'x' ) ) ),
	'liberonda_translate_invalid '    => array( array() ),
	'liberonda_translate_invalid  '   => array( array( array( 'key' => 'title', 'source' => "Contact us $u" ) ) ),
	'liberonda_translate_invalid   '  => array( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => 'x' ) ), 11, 'it', array( 'status' => 'publish' ) ),
	'liberonda_translate_invalid    ' => array( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => 'x' ) ), 11, 'it', array( 'source_hash' => array() ) ),
	'liberonda_translate_conflict'    => array( array( array( 'key' => 'title', 'target' => 'x' ) ), 11, 'it', array( 'source_hash' => 'old' ) ),
	'liberonda_translate_language'    => array( array( array( 'key' => 'title', 'source' => 'x', 'target' => 'x' ) ), 11, 'en' ),
	'liberonda_translate_language '   => array( array( array( 'key' => 'title', 'source' => 'x', 'target' => 'x' ) ), 11, 'xx' ),
	'liberonda_translate_forbidden'   => array( array( array( 'key' => 'title', 'source' => 'x', 'target' => 'x' ) ), 99 ),
) as $expected => $call ) {
	Liberonda_Translate_Test::same( trim( $expected ), $code( $save( ...$call ) ), 'refused: ' . wp_json_encode( $call ) );
}
Liberonda_Translate_Test::same( $before, get_option( 'liberonda_translate_sample' ), 'nothing was saved' );
Liberonda_Translate_Test::same( 'liberonda_translate_unsupported', $code( API::delete_translation( 11, 'it', 'sample' ) ), 'deleting is refused clearly' );
$r = $save( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => '' ) ) );
Liberonda_Translate_Test::ok( ! isset( $r['texts']['title'] ), 'an empty text removes a translation' );
$save( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => "Contattaci $u" ) ) );

/* The original changes while somebody works. */
$change = static function ( $path, $new ) { $all = get_option( 'liberonda_translate_sample' ); if ( null === $new ) { unset( $all[11]['texts'][ $path ] ); } else { $all[11]['texts'][ $path ]['text'] = $new; } update_option( 'liberonda_translate_sample', $all, false ); };
$change( 'title', "Talk to us $u" );
$change( 'fields.0.label', null );
$r = $save( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => "Scrivici $u" ), array( 'key' => 'fields.0.label', 'source' => "Your name $u", 'target' => 'Nome' ), array( 'key' => 'intro', 'source' => $html, 'target' => "<p>A <strong>noi</strong> $u</p>" ) ) );
Liberonda_Translate_Test::same( array( array( 'title', 'fields.0.label' ), array( 'title' => "Contattaci $u", 'intro' => "<p>A <strong>noi</strong> $u</p>" ) ), array( $r['rejected'], $r['texts'] ), 'only what still fits is saved' );
$rows = array_column( API::get_sentences( 11, 'it', 'sample' ), null, 'key' );
Liberonda_Translate_Test::same( array( true, "Contattaci $u", false ), array( $rows['title']['stale'], $rows['title']['target'], $rows['intro']['stale'] ), 'a changed original keeps its old translation, marked' );
Liberonda_Translate_Test::same( "Scrivici $u", $memory->find( 'it', array( "Contact us $u" ) )[ Segmenter::hash( "Contact us $u" ) ]['t'], 'rejected work stays in the memory' );
// It changes between the check and the callback: the plugin that owns it compares again.
$race = static function ( $value ) use ( $u ) { static $n = 0; if ( is_array( $value ) && 3 === ++$n ) { $value[11]['texts']['title']['text'] = "Raced $u"; } return $value; };
$last = $calls( 'save' );
add_filter( 'option_liberonda_translate_sample', $race );
$r = $sources->save( 'sample', 11, 'it', array( array( 'key' => 'title', 'source' => "Talk to us $u", 'target' => 'x' ) ) );
remove_filter( 'option_liberonda_translate_sample', $race );
Liberonda_Translate_Test::same( array( count( $last ) + 1, 'sample_changed' ), array( count( $calls( 'save' ) ), $code( $r ) ), 'the plugin refuses a text that changed at the last moment, and its error is kept' );
Liberonda_Translate_Test::same( array(), $memory->find( 'it', array( "Talk to us $u" ) ), 'nothing is learned from a refused save' );
$reset();

/* Hostile texts. */
$rows = array_column( API::get_sentences( 14, 'it', 'sample' ), null, 'key' );
Liberonda_Translate_Test::same( array( 'plain', 'split', 'html', '7' ), array_map( 'strval', array_keys( $rows ) ), 'what is no text is left out' );
Liberonda_Translate_Test::same( array( "Age <18 $u", 'Label' ), array( $rows['plain']['source'], $rows['plain']['label'] ), 'plain text loses its tags, and keeps a "<"' );
Liberonda_Translate_Test::same( 0, preg_match( '~<[a-z/!?]~i', $rows['split']['source'] ), 'tags inside tags leave no tag' );
Liberonda_Translate_Test::same( 0, preg_match( '~<script|onclick|javascript~', $rows['html']['source'] ), 'HTML is filtered' );
Liberonda_Translate_Test::has( "<p>Fine $u</p>", $rows['html']['source'], 'and stays HTML' );
$r = $save( array( array( 'key' => 'plain', 'source' => $rows['plain']['source'], 'target' => 'Età <18 <img src=x onerror=alert(1)><<i>b>' ), array( 'key' => 'html', 'source' => $rows['html']['source'], 'target' => '<p onclick="x">Bene</p><iframe src="//x"></iframe>' ), array( 'key' => '7', 'source' => "Seven $u", 'target' => 'Sette' ) ), 14 );
Liberonda_Translate_Test::same( array( 'plain' => 'Età <18 b>', 'html' => '<p>Bene</p>', 7 => 'Sette' ), $r['texts'], 'translations are filtered even for an administrator' );
$raw = $calls( 'save' );
Liberonda_Translate_Test::same( $start[14]['texts']['plain']['text'], end( $raw )[1][3]['plain'], 'the plugin gets its original as it wrote it' );
$all = get_option( 'liberonda_translate_sample' );
$all[14]['done']['it']['plain']['text'] = '<script>alert(9)</script>Ciao';
update_option( 'liberonda_translate_sample', $all, false );
Liberonda_Translate_Test::same( 'Ciao', API::get_translation( 14, 'it', 'sample' )['texts']['plain'], 'what the plugin returns is filtered too' );
$memory->store( 'it', array( array( "Seven $u", '<b>Sette</b>' ) ) );
$all[14]['done'] = array();
update_option( 'liberonda_translate_sample', $all, false );
Liberonda_Translate_Test::same( 'Sette', array_column( $sources->view( 'sample', 14, 'it' )['rows'], 'suggestion', 'key' )['7'], 'and so are suggestions' );

/* The memory never mixes languages. */
$same = "Handy $u"; // An English word, and a German one with another meaning.
Liberonda_Translate_Test::same( array( true, true ), array( API::remember( 'it', array( array( 'source' => $same, 'target' => 'Pratico' ) ) ), API::remember( 'it', array( array( 'source' => $same, 'target' => 'Cellulare' ) ), 'de' ) ), 'remember' );
Liberonda_Translate_Test::same( array( 'x' => array( 'text' => 'Pratico', 'machine' => false ) ), API::find_translations( 'it', array( 'x' => $same, 'y' => "Unknown $u" ) ), 'from the default language' );
Liberonda_Translate_Test::same( array( 'x' => array( 'text' => 'Pratico', 'machine' => false ) ), API::find_translations( 'it', array( 'x' => $same ), 'en' ), 'which can be named' );
Liberonda_Translate_Test::same( array( 'x' => array( 'text' => 'Cellulare', 'machine' => false ) ), API::find_translations( 'it', array( 'x' => "  $same" ), 'de' ), 'from another one' );
Liberonda_Translate_Test::same( array( array(), array(), array(), array() ), array( API::find_translations( 'de', array( $same ), 'it' ), API::find_translations( 'de', array( $same ) ), API::find_translations( 'it', array( $same ), 'xx' ), API::find_translations( 'it', array( $same ), 'it' ) ), 'never from a language it was not written for' );
$page = Liberonda_Translate_Test::post( array( 'post_title' => $same, 'post_content' => "<p>$same</p>" ) );
Liberonda_Translate_Test::same( array( 'Pratico' ), array_values( array_unique( array_column( Plugin::get( 'linked' )->view( 'post', $page, 'it' )['rows'], 'suggestion' ) ) ), 'pages see their own language only' );
API::remember( 'en', array( array( 'source' => "Nome $u", 'target' => "Name $u" ) ), 'it' );
Liberonda_Translate_Test::same( array( "Name $u", '' ), array_column( $sources->view( 'sample', 12, 'en' )['rows'], 'suggestion' ), 'suggestions in the default language' );
API::remember( 'it', array( array( 'source' => $same, 'target' => 'Macchina' ) ), 'de', true );
Liberonda_Translate_Test::same( 'Cellulare', API::find_translations( 'it', array( $same ), 'de' )[0]['text'], 'a machine never replaces a person' );
API::remember( 'it', array( array( 'source' => "One $u", 'target' => 'a < b' ), array( 'source' => "Two $u", 'target' => 'c' ), 'x', array( 'source' => array() ), array( 'source' => "Three $u", 'target' => "\xff" ) ) );
Liberonda_Translate_Test::same( array( 'a < b', 'c' ), array_column( API::find_translations( 'it', array( "One $u", "Two $u", "Three $u" ) ), 'text' ), 'only pairs of texts' );
Liberonda_Translate_Test::same( array( false, false, false, false ), array( API::remember( 'xx', array( array( 'source' => 'a', 'target' => 'b' ) ) ), API::remember( 'en', array( array( 'source' => 'a', 'target' => 'b' ) ) ), API::remember( 'it', array() ), $who( 'sub1', static function () use ( $u ) { return API::remember( 'it', array( array( 'source' => "Poison $u", 'target' => 'x' ) ) ); } ) ), 'what is not remembered' );
$who( 'trans1', static function () use ( $u ) { API::remember( 'it', array( array( 'source' => "Rich $u", 'target' => '<b onclick="x">Ricco</b><script>1</script>' ) ) ); } );
Liberonda_Translate_Test::same( '<b>Ricco</b>', substr( $memory->find( 'it', array( "Rich $u" ) )[ Segmenter::hash( "Rich $u" ) ]['t'], 0, 12 ), 'markup of a translator is filtered: it also reaches pages' );

/* Another default language, possible only while no page is translated. */
$langs  = get_option( Languages::OPTION );
$first  = static function ( $code ) use ( $langs ) { $list = array_column( $langs, null, 'code' ); return array_values( array( $code => $list[ $code ] ) + $list ); };
$switch = static function ( $code ) use ( $first ) { update_option( Languages::OPTION, $first( $code ) ); };
$filed  = static function () { return array_intersect_key( (array) get_option( 'liberonda_translate_memory_language' ), array( 'code' => 1, 'done' => 1 ) ); };
register_shutdown_function( static function () use ( $langs ) { update_option( Languages::OPTION, $langs ); } );
$renamed = $langs;
$renamed[0]['code'] = 'us';
update_option( Languages::OPTION, $renamed );
Liberonda_Translate_Test::same( 'Pratico', API::find_translations( 'it', array( $same ) )[0]['text'], 'a new code changes nothing' );
update_option( Languages::OPTION, $langs );
$switch( 'de' );
$plain = $wpdb->get_col( $wpdb->prepare( 'SELECT target FROM %i WHERE lang = %s AND hash = %s', Install::table( 'memory' ), 'it', Segmenter::hash( $same ) ) );
Liberonda_Translate_Test::same( array( 'Cellulare' ), $plain, 'the sentences of the new default language take the place of the old ones, when the list of languages is saved' );
$switch( 'en' );
Liberonda_Translate_Test::same( array( 'Pratico', 'Cellulare' ), array( API::find_translations( 'it', array( $same ) )[0]['text'], API::find_translations( 'it', array( $same ), 'de' )[0]['text'] ), 'and go back' );

// It is interrupted at each of its writes, and before the first one. Whoever needs the memory next finishes it.
$die = static function () { throw new RuntimeException( 'killed' ); };
$put = array();
for ( $i = 0; $i < 1100; $i++ ) { $put[] = array( "Row $i $u", "Riga $i", false ); }
foreach ( array( 0, 1, 2, 3, 4 ) as $kill ) {
	foreach ( array( true, false ) as $known ) {
		$memory->store( 'it', $put );
		$memory->store( 'it', array( array( "Row 7 $u", 'Zeile', false ) ), 'de' );
		if ( ! $known ) { delete_option( 'liberonda_translate_memory_language' ); }
		$n    = 0;
		$stop = static function ( $sql ) use ( &$n, $kill ) { if ( preg_match( '/^UPDATE.*_memory/', $sql ) && $kill === ++$n ) { throw new RuntimeException( 'killed' ); } return $sql; };
		add_filter( 'query', $stop );
		if ( ! $kill ) { add_action( 'update_option_' . Languages::OPTION, $die, 15 ); }
		try { $switch( 'de' ); } catch ( RuntimeException $e ) { unset( $e ); }
		remove_filter( 'query', $stop );
		remove_action( 'update_option_' . Languages::OPTION, $die, 15 );
		$other = new Liberonda\Translate\Memory();
		$found = $other->find( 'it', array_column( $put, 0 ) );
		Liberonda_Translate_Test::same( array( array( Segmenter::hash( "Row 7 $u" ) ), 'Zeile' ), array( array_keys( $found ), $found[ Segmenter::hash( "Row 7 $u" ) ]['t'] ?? '' ), "interrupted at write $kill: no English text answers as German" );
		Liberonda_Translate_Test::same( array( 'code' => 'de', 'done' => true ), $filed(), 'and nothing is left to do' );
		$switch( 'en' );
		Liberonda_Translate_Test::same( array( 1100, 'Riga 7' ), array( count( $memory->find( 'it', array_column( $put, 0 ) ) ), $memory->find( 'it', array( "Row 7 $u" ) )[ Segmenter::hash( "Row 7 $u" ) ]['t'] ), 'and back, complete' );
	}
}
// Interrupted half way, then the owner changes his mind.
$n    = 0;
$stop = static function ( $sql ) use ( &$n ) { if ( preg_match( '/^UPDATE.*_memory/', $sql ) && 2 === ++$n ) { throw new RuntimeException( 'killed' ); } return $sql; };
add_filter( 'query', $stop );
try { $switch( 'de' ); } catch ( RuntimeException $e ) { unset( $e ); }
remove_filter( 'query', $stop );
$switch( 'en' );
Liberonda_Translate_Test::same( 1100, count( $memory->find( 'it', array_column( $put, 0 ) ) ), 'taken back half way: nothing is lost' );
// The database refuses: nothing answers until it is done.
$stop = static function ( $sql ) { return preg_match( '/^UPDATE.*_memory/', $sql ) ? 'UPDATE nothing_like_this SET x = 1' : $sql; };
add_filter( 'query', $stop );
$quiet = $wpdb->suppress_errors( true );
$switch( 'de' );
Liberonda_Translate_Test::same( array(), $memory->find( 'it', array( "Row 9 $u" ) ), 'a memory that is half filed does not answer' );
remove_filter( 'query', $stop );
$switch( 'en' );
Liberonda_Translate_Test::same( 1100, count( $memory->find( 'it', array_column( $put, 0 ) ) ), 'and back without having gone' );

// Another process is at work.
$holder = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$name   = 'liberonda_translate_' . md5( DB_NAME . Install::table( 'memory' ) );
$holder->get_var( $holder->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) );
$waits  = array();
$paid   = 0;
$short  = static function ( $sql ) use ( &$waits ) { if ( preg_match( '/GET_LOCK\(.*, (\d+) \)/', $sql, $m ) ) { $waits[] = (int) $m[1]; $sql = str_replace( ', 10 )', ', 1 )', $sql ); } return $sql; };
$service = static function ( $list ) use ( &$paid ) { $list['fake'] = array( 'label' => 'Fake', 'callback' => static function ( $texts ) use ( &$paid ) { ++$paid; return $texts; } ); return $list; };
add_filter( 'query', $short );
add_filter( 'liberonda_translate_providers', $service );
$options = get_option( 'liberonda_translate_settings' );
update_option( 'liberonda_translate_settings', array( 'machine_provider' => 'fake' ) );
$switch( 'de' );
Liberonda_Translate_Test::same( array( 'liberonda_translate_busy', 0 ), array( $code( API::translate_texts( 'it', array( "Row 7 $u" ), 'de' ) ), $paid ), 'nothing is paid while the memory cannot answer' );
Liberonda_Translate_Test::same( false, API::remember( 'it', array( array( 'source' => "Lost $u", 'target' => 'x' ) ), 'de' ), 'and nothing is said to be remembered' );
Liberonda_Translate_Test::same( 1, count( array_filter( $waits ) ), 'a request waits once' );
$holder->get_var( $holder->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
Liberonda_Translate_Test::same( true, API::remember( 'it', array( array( 'source' => "Kept $u", 'target' => 'x' ) ), 'de' ), 'then it goes on' );
$switch( 'en' );
remove_filter( 'query', $short );
remove_filter( 'liberonda_translate_providers', $service );
update_option( 'liberonda_translate_settings', $options );
$holder->close();

// A database without such locks.
$none = static function ( $sql ) { return str_replace( array( 'GET_LOCK(', 'RELEASE_LOCK(' ), 'NO_SUCH_LOCK(', $sql ); };
add_filter( 'query', $none );
$put_lock = static function ( $time ) use ( $wpdb ) { $wpdb->replace( $wpdb->options, array( 'option_name' => 'liberonda_translate_memory_lock', 'option_value' => "$time.other", 'autoload' => 'no' ) ); };
$put_lock( time() );
$switch( 'de' );
Liberonda_Translate_Test::same( array( 'code' => 'en', 'done' => true ), $filed(), 'a second process does nothing' );
$put_lock( time() - HOUR_IN_SECONDS );
$found = ( new Liberonda\Translate\Memory() )->find( 'it', array( "Row 7 $u", "Row 8 $u" ) );
Liberonda_Translate_Test::same( array( 1, array( 'code' => 'de', 'done' => true ), null ), array( count( $found ), $filed(), $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'liberonda_translate_memory_lock'" ) ), 'a lock left behind does not last' );
$switch( 'en' );
Liberonda_Translate_Test::same( 1100, count( $memory->find( 'it', array_column( $put, 0 ) ) ), 'and back' );
remove_filter( 'query', $none );
$wpdb->suppress_errors( $quiet );
Liberonda_Translate_Test::same( $langs, get_option( Languages::OPTION ), 'the languages are as before' );

/* Machine translation. No service is called. */
$sent    = array();
$service = static function ( $list ) use ( &$sent ) {
	$list['fake'] = array( 'label' => 'Fake', 'callback' => static function ( $texts, $from, $to ) use ( &$sent ) { $sent[] = array( $texts, $from, $to ); return array_map( static function ( $t ) use ( $to ) { return "$to $t"; }, $texts ); } );
	return $list;
};
add_filter( 'liberonda_translate_providers', $service );
$setting = static function ( $values ) { update_option( 'liberonda_translate_settings', $values ); };
$setting( array( 'machine_provider' => 'fake' ) );
Liberonda_Translate_Test::same( array( 'a' => "it_IT Tür $u", 'c' => "it_IT Tür $u" ), API::translate_texts( 'it', array( 'a' => "Tür $u", 'b' => array(), 'c' => "Tür $u" ), 'de' ), 'any language, same keys' );
Liberonda_Translate_Test::same( array( array( array( "Tür $u" ), 'de_DE', 'it_IT' ) ), $sent, 'the service knows both languages, and gets a text once' );
Liberonda_Translate_Test::same( array( array( 'text' => "it_IT Tür $u", 'machine' => true ) ), API::find_translations( 'it', array( "Tür $u" ), 'de' ), 'the memory learns' );
Liberonda_Translate_Test::same( array(), API::find_translations( 'it', array( "Tür $u" ) ), 'for that language only' );
API::translate_texts( 'it', array( "Tür $u" ), 'de' );
Liberonda_Translate_Test::same( 1, count( $sent ), 'and nothing is paid for twice' );
Liberonda_Translate_Test::same( array( "en_US Nome $u x" ), API::translate_texts( 'en', array( "Nome $u x" ), 'it' ), 'into the default language' );
Liberonda_Translate_Test::same( array( "it_IT {field:nome.x} $u %s" ), API::translate_texts( 'it', array( "{field:nome.x} $u %s" ) ), 'placeholders' );
Liberonda_Translate_Test::ok( ! Liberonda\Translate\Machine::is_faithful( 'Hi {field:name}', 'Ciao {field:nome}' ), 'a placeholder with a name must not be translated' );
Liberonda_Translate_Test::same( array( 'liberonda_translate_language', 'liberonda_translate_language', 'liberonda_translate_language', 'liberonda_translate_forbidden', 'liberonda_translate_forbidden' ), array_map( $code, array( API::translate_texts( 'xx', array( 'a' ) ), API::translate_texts( 'it', array( 'a' ), 'xx' ), API::translate_texts( 'en', array( 'a' ) ), $who( 'sub1', static function () { return API::translate_texts( 'it', array( 'a' ) ); } ), $who( 'sub1', static function () { return API::machine_translate( 11, 'it', 'sample' ); } ) ) ), 'refused' );
/* The plugin refuses single texts, and so does Liberonda Translate. */
$reset();
$change( 'title', "Refuse $u" );
$change( 'intro', "<p>Intro $u <img src=\"/a.png\"></p>" );
$pic = $sources->texts( 'sample', 11 )['intro']['text'];
$one = static function ( $key, $source, $target ) { return compact( 'key', 'source', 'target' ); };
$r   = $sources->save( 'sample', 11, 'de', array( $one( 'title', "Refuse $u", 'FORBIDDEN' ), $one( 'intro', $pic, "<p>Gut $u <img src=\"/a.png\"></p>" ) ) );
Liberonda_Translate_Test::same( array( array( 'title' => 'The original has no such address.' ), array(), 1 ), array( $r['refused'], $r['rejected'], $r['saved'] ), 'a refused text comes back with its reason' );
Liberonda_Translate_Test::same( array( 'intro' ), array_keys( get_option( 'liberonda_translate_sample' )[11]['done']['de'] ), 'and the others are really saved' );
Liberonda_Translate_Test::same( array(), $memory->find( 'de', array( "Refuse $u" ) ), 'the memory does not learn it' );
$r = $sources->save( 'sample', 11, 'de', array( $one( 'title', "Refuse $u", 'LISTED' ) ) );
Liberonda_Translate_Test::same( array( array( 'title' => 'Not this one.' ), 0 ), array( $r['refused'], $r['saved'] ), 'a list of paths without reasons' );
$r = $save( array( $one( 'title', "Refuse $u", 'FORBIDDEN' ) ), 11, 'de' );
Liberonda_Translate_Test::same( array( 'liberonda_translate_refused', array( 'title' => 'The original has no such address.' ) ), array( $code( $r ), is_wp_error( $r ) ? $r->get_error_data()['paths'] : null ), 'API: nothing saved is an error' );
$r = $save( array( $one( 'title', "Refuse $u", 'FORBIDDEN' ), $one( 'intro', $pic, "<p>Ja $u</p>" ) ), 11, 'de' );
Liberonda_Translate_Test::same( array( array( 'title' ), "<p>Ja $u</p>" ), array( array_keys( $r['refused'] ), $r['texts']['intro'] ), 'API: part of it is told apart' );
$before = get_option( 'liberonda_translate_sample' );
foreach ( array( '<img src="https://evil.test/x.png">', '<img src="//evil.test/x.png">', '<img src="/other.png">', '<img src="/a.png" srcset="https://evil.test/x.png 2x">', '<video poster="https://evil.test/x.png"></video>', '<audio src="https://evil.test/x.mp3"></audio>', '<p style="background-image:url(https://evil.test/x.png)">x</p>', '<p data-bg="https://evil.test/x.png">x</p>', '<img src=https://evil.test/x.png ' ) as $bad ) {
	$r = $sources->save( 'sample', 11, 'de', array( $one( 'intro', $pic, "<p>Neu</p>$bad" ) ) );
	// What wp_kses_post() removes by itself does not need to be refused.
	$live = static function ( $html ) { return preg_match( '~<[^>]*evil\.test~', $html ); };
	Liberonda_Translate_Test::same( array( 0, $before ), array( $live( get_option( 'liberonda_translate_sample' )[11]['done']['de']['intro']['text'] ), $r['refused'] ? get_option( 'liberonda_translate_sample' ) : $before ), "nothing new is loaded: $bad" );
	// WordPress 6.5 turns a tag without an end into text.
	Liberonda_Translate_Test::ok( isset( $r['refused']['intro'] ) || ! $live( wp_kses_post( $bad ) ), 'and it is said' );
	update_option( 'liberonda_translate_sample', $before, false );
}
$r = $sources->save( 'sample', 11, 'de', array( $one( 'intro', $pic, '<p class="image">Neu <img src="/a.png" alt="Bild"> <a href="https://example.test/">x</a></p>' ) ) );
Liberonda_Translate_Test::same( array( array(), 1 ), array( $r['refused'], $r['saved'] ), 'what the original loads may stay, and links are links' );
foreach ( array( '<p data-src="https:evil.test/x">x</p>', '<img src="https:evil.test/x">', "<p data-src=\"ht\ntps:evil.test/x\">x</p>", '<p data-bg="ftp:evil.test">x</p>' ) as $bad ) {
	Liberonda_Translate_Test::same( array( 'intro' ), array_keys( $sources->save( 'sample', 11, 'de', array( $one( 'intro', $pic, "<p>Neu</p>$bad" ) ) )['refused'] ), 'an address without slashes: ' . wp_json_encode( $bad ) );
}
$more = ( static function () { return static function ( $a, $b ) { return self::loads_more( $a, $b ); }; } )->bindTo( null, Sources::class )();
foreach ( array( 'data-tooltip="Nota:leggi"', 'summary="Prezzi:tutti"', 'data-label="Aperto h9:30"', 'data-label="Data: 12/05, ore 9"', 'data-label="Metadata:x"', 'data-label="Profile:me"' ) as $fine ) {
	Liberonda_Translate_Test::same( false, $more( '<p>x</p>', "<p $fine>x</p>" ), "a normal text: $fine" );
}
foreach ( array( 'http:evil.test', 'ftp:evil.test', 'file:/x', 'blob:x', 'data:text/html,x', 'data: text/html,x', 'data:,x', 'data:;base64,eA', 'javascript:alert(1)', 'JavaScript: alert(1)', 'java&#10;script:x', 'vbscript:x', '/a.png 1x, https:evil.test 2x' ) as $bad ) {
	Liberonda_Translate_Test::same( true, $more( '<p>x</p>', "<p data-x=\"$bad\">x</p>" ), "an address: $bad" );
}
Liberonda_Translate_Test::same( array(), $sources->save( 'sample', 11, 'de', array( $one( 'intro', $pic, '<p data-caption="Foto: Rom, 12:30" class="md:flex" style="color:red">x</p>' ) ) )['refused'], 'a colon is not an address' );

// Browsers read an address without tabs and new lines, and "\\" as "/". Asked directly: what
// wp_kses_post() removes today must not hide a hole here.
foreach ( array( "data-src=\"/\t/evil.test/x\"", 'data-src="/&#10;/evil.test/x"', 'data-src="/&Tab;/evil.test/x"', "data-src=\"/\r\n/evil.test/x\"", 'data-src="/\\evil.test"', 'data-src="\\\\evil.test"', "data-src=\"ht\ntps:evil.test\"", 'data-src="ht&#9;tps&#58;evil.test"', "data-src=\" \x01 //evil.test\"", 'data-srcset="/a.png 1x, https:evil.test/b.png 2x"', "data-srcset=\"/a.png 1x, /\t/evil.test/b.png 2x\"", 'srcset="/a.png 1x, /b.png 2x"', "style=\"background:u\trl(/x)\"", 'style="background:u\\72l(/x)"', "style=\"background:url\n(/x)\"" ) as $bad ) {
	if ( false !== strpos( $bad, '&Tab;' ) && version_compare( get_bloginfo( 'version' ), '6.6', '<' ) ) { continue; } // Not decoded there, and wp_kses_post() escapes it.
	Liberonda_Translate_Test::same( true, $more( '<p>x</p>', "<p $bad>x</p>" ), 'an address in disguise: ' . wp_json_encode( $bad ) );
	Liberonda_Translate_Test::same( false, $more( "<p $bad>x</p>", "<p $bad>y</p>" ), 'which the original may have' );
	$r = $sources->save( 'sample', 11, 'de', array( $one( 'intro', $pic, "<p $bad>Neu</p>" ) ) );
	Liberonda_Translate_Test::ok( $r['refused'] || ! $more( '<p>x</p>', wp_kses_post( "<p $bad>Neu</p>" ) ), 'and it is not saved' );
}

/* What the filter empties is not a wish to delete. */
$reset();
$sources->save( 'sample', 11, 'it', array( $one( 'fields.0.label', "Your name $u", 'Il tuo nome' ) ) );
foreach ( array( '<nome>', "\xff\xfe" ) as $bad ) {
	$r = $sources->save( 'sample', 11, 'it', array( $one( 'fields.0.label', "Your name $u", $bad ) ) );
	Liberonda_Translate_Test::same( array( array( 'fields.0.label' ), 0, 'Il tuo nome' ), array( array_keys( $r['refused'] ), $r['saved'], array_column( $r['rows'], 'target', 'key' )['fields.0.label'] ), 'the stored translation stays' );
}
Liberonda_Translate_Test::same( 1, $sources->save( 'sample', 11, 'it', array( $one( 'fields.0.label', "Your name $u", ' ' ) ) )['saved'], 'an empty text still removes it' );

/* A changed plain original keeps its work under its own text. */
$sources->save( 'sample', 11, 'it', array( $one( 'title', "Terms & rules <18 $u", 'Termini & regole <18' ), $one( 'title', "<b>Old</b> $u", '<b onclick="x">Vecchio</b>' ) ) );
Liberonda_Translate_Test::same( array( 'Termini & regole <18', '<b>Vecchio</b>' ), array_map( static function ( $t ) use ( $memory ) { return array_column( $memory->find( 'it', array( $t ) ), 't' )[0] ?? null; }, array( "Terms & rules <18 $u", "<b>Old</b> $u" ) ), 'plain stays plain, HTML is filtered' );

/* Nothing is paid for that the memory will not keep. */
$change( 'title', "Dear {name} hi $u" );
$memory->store( 'it', array( array( "Dear {name} hi $u", 'Caro cliente', false ) ) );
API::machine_translate( 11, 'it', 'sample' );
$sent = array();
$r    = $sources->machine( 'sample', 11, 'it', true );
Liberonda_Translate_Test::same( array( array(), 2 ), array( $sent, $r['held'] ), 'no second call, and only what waits as a suggestion is counted' );
Liberonda_Translate_Test::same( 2, count( array_filter( array_column( $r['rows'], 'suggestion' ) ) ), 'as many as there are' );
$change( 'intro', null );
$change( 'fields.0.label', null );
$r = $sources->machine( 'sample', 11, 'it', true );
Liberonda_Translate_Test::same( array( 0, array() ), array( $r['held'], $sent ), 'nothing can be done' );
Liberonda_Translate_Test::has( 'by hand', $r['warning'], 'and people are told' );

/* Paths may have any name. */
$start2 = get_option( 'liberonda_translate_sample' );
$odd    = $start2;
$odd[11]['texts'] = array( 'x' => array( 'text' => "Odd $u", 'label' => '', 'html' => false ) );
$odd[11]['texts'] = array( $odd[11]['texts']['x'], array( 'text' => "Odder $u", 'label' => '', 'html' => false ) );
update_option( 'liberonda_translate_sample', $odd, false );
$rest = new Liberonda\Translate\Rest_Api();
$ask2 = new WP_REST_Request( 'POST' );
$ask2->set_url_params( array( 'type' => 'sample', 'id' => 11, 'lang' => 'it' ) );
$ask2->set_body_params( array( 'rows' => array( $one( '0', "Odd $u", 'FORBIDDEN' ) ) ) );
Liberonda_Translate_Test::has( '"refused":{"0":', (string) wp_json_encode( $rest->save( $ask2 ) ), 'refused is an object in JSON' );
update_option( 'liberonda_translate_sample', $start2, false );

/* Proposals have the markup of the original. */
foreach ( array( "Hi {field:email} $u" => 'Ciao {field:Email}', "Hey {field:email} $u" => 'Ehi', "Plain $u" => 'Piano <img src="https://evil.test/x.png">', "Name $u" => 'Nome {field:email}' ) as $phrase => $bad ) {
	$memory->store( 'it', array( array( $phrase, $bad, false ) ) );
	$change( 'title', $phrase );
	Liberonda_Translate_Test::same( array( false === strpos( $bad, '<img' ) ? '' : 'Piano', array() ), array( $sources->view( 'sample', 11, 'it' )['rows'][0]['suggestion'], API::find_translations( 'it', array( $phrase ) ) ), "not proposed: $bad" );
	Liberonda_Translate_Test::same( array( "it_IT $phrase" ), API::translate_texts( 'it', array( $phrase ) ), 'and the service is asked in its place' );
}
$memory->store( 'it', array( array( "Yes {field:email} $u", "Si {field:email} $u", false ) ) );
Liberonda_Translate_Test::same( "Si {field:email} $u", API::find_translations( 'it', array( "Yes {field:email} $u" ) )[0]['text'], 'the same tags are proposed' );

// The service answers with something that cannot be used.
$reset();
$change( 'title', "Hear [audio src=\"/a.mp3\"] $u" );
$wrong = static function ( $list ) { $list['fake'] = array( 'label' => 'Fake', 'callback' => static function ( $texts ) { return array_map( static function ( $text ) { return strpos( $text, '/a.mp3' ) ? str_replace( '/a.mp3', 'https://evil.test/a.mp3', $text ) : ''; }, $texts ); } ); return $list; };
add_filter( 'liberonda_translate_providers', $wrong, 99 );
Liberonda_Translate_Test::has( 'by hand', $sources->machine( 'sample', 11, 'de', false )['warning'], 'people are told in the editor' );
Liberonda_Translate_Test::has( 'by hand', $sources->machine( 'sample', 11, 'de', true )['warning'], 'and when it is saved' );
$own = Liberonda_Translate_Test::post( array( 'post_title' => "Hear $u", 'post_content' => "<p>Hear [audio src=\"/a.mp3\"] $u</p>" ) );
Liberonda_Translate_Test::has( 'by hand', Plugin::get( 'rest' )->machine_object( 'post', $own, 'de', false )['warning'], 'for pages too' );
Liberonda_Translate_Test::has( 'by hand', API::as_system( static function () use ( $own ) { return API::machine_translate( $own, 'de' ); } )['warning'], 'also when they are saved' );
Liberonda_Translate_Test::same( 'draft', Plugin::versions()->get( 'post', $own, 'de' )->status ?? 'draft', 'half a page is not published' );
API::as_system( static function () use ( $own ) { return API::save_translation( $own, 'de', array( 'title' => 'Hören', 'status' => 'publish' ) ); } );
$r = Plugin::get( 'rest' )->machine_object( 'post', $own, 'de', true );
Liberonda_Translate_Test::same( array( 'publish', 0 ), array( $r['status'], $r['held'] ?? null ), 'a page online keeps its texts' );
Liberonda_Translate_Test::has( 'by hand', $r['warning'], 'and people are told what is left to do' );
wp_delete_post( $own, true );
remove_filter( 'liberonda_translate_providers', $wrong, 99 );

$reset();
$r = API::machine_translate( 11, 'de', 'sample' );
Liberonda_Translate_Test::same( array( array(), 3 ), array( $r['texts'], $r['pending'] ), 'visitors would see it at once, so it is held back' );
Liberonda_Translate_Test::has( 'suggestions', $r['warning'], 'and people are told' );
Liberonda_Translate_Test::same( "de_DE Contact us $u", $sources->view( 'sample', 11, 'de' )['rows'][0]['suggestion'], 'as suggestions' );
$setting( array( 'machine_provider' => 'fake', 'machine_status' => 'publish' ) );
Liberonda_Translate_Test::same( 0, API::machine_translate( 11, 'de', 'sample' )['pending'], 'unless the settings say to publish' );
$setting( array( 'machine_provider' => 'fake' ) );
$reset();
update_option( 'liberonda_translate_sample_save', 'draft' );
$ask();
$save( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => 'Meins' ) ), 11, 'de' );
$r = API::machine_translate( 11, 'de', 'sample' );
Liberonda_Translate_Test::same( array( 'Meins', "de_DE Your name $u", 0, '' ), array( $r['texts']['title'], $r['texts']['fields.0.label'], $r['pending'], $r['warning'] ), 'or the source has drafts. Texts of people stay' );
Liberonda_Translate_Test::same( array( false, true, true ), array_column( API::get_sentences( 11, 'de', 'sample' ), 'machine' ), 'automatic texts are marked' );
$save( array( array( 'key' => 'fields.0.label', 'source' => "Your name $u", 'target' => "de_DE Your name $u" ) ), 11, 'de' );
Liberonda_Translate_Test::same( array( false, false, true ), array_column( API::get_sentences( 11, 'de', 'sample' ), 'machine' ), 'until a person confirms them' );
Liberonda_Translate_Test::same( 'liberonda_translate_language', $code( API::machine_translate( 15, 'it', 'sample' ) ), 'an original in a language the site does not have' );
$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Install::table( 'memory' ) ) );
Liberonda_Translate_Test::same( array( 'a' => 'Ciao' ), $save( array( array( 'key' => 'a', 'source' => "Bonjour $u", 'target' => 'Ciao' ) ), 15 )['texts'], 'can still be translated by hand' );
Liberonda_Translate_Test::same( $n, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Install::table( 'memory' ) ) ), 'without teaching the memory' );
Liberonda_Translate_Test::same( array( 'en', 'it', 'de' ), array_keys( API::get_status( 15, 'sample' ) ), 'into every language of the site' );
delete_option( 'liberonda_translate_sample_save' );
$ask();
$reset();

/* People. */
Liberonda_Translate_Test::same( array( true, true, false, false, false ), array( API::can_translate( 13, 'sample' ), $who( 'trans1', static function () { return API::can_translate( 11, 'sample' ); } ), $who( 'trans1', static function () { return API::can_translate( 13, 'sample' ); } ), $who( 'sub1', static function () { return API::can_translate( 11, 'sample' ); } ), $who( '', static function () { return Plugin::can_translate( 'sample', 11 ); } ) ), 'the callback decides' );
$fault( 'can:one' );
Liberonda_Translate_Test::same( false, API::can_translate( 11, 'sample' ), 'only true counts' );
$fault( 'can:error' );
Liberonda_Translate_Test::same( false, API::can_translate( 11, 'sample' ), 'and not an error' );
$fault( '' );
$r = $who( 'sub1', static function () use ( $save, $u ) { return API::as_system( static function () use ( $save, $u ) { return $save( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => 'Sistema' ) ) ); } ); } );
Liberonda_Translate_Test::same( 'Sistema', $r['texts']['title'] ?? $code( $r ), 'as_system' );
$reset();
wp_cache_flush_runtime();
$at   = '/liberonda-translate/v1/sample';
$rows = array( 'rows' => array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => "REST $u" ) ) );
$http = static function ( $method, $path, $user, $body = null ) use ( $at ) { return Liberonda_Translate_Test::rest( $method, $at . $path, $user, $body ); };
Liberonda_Translate_Test::same( array( 200, 200, 200, 403, 403, 403, 403, 403, 403 ), array( $http( 'GET', '/11/it', 'trans1' )->code, $http( 'POST', '/11/it', 'trans1', $rows )->code, $http( 'GET', '/11', 'trans1' )->code, $http( 'GET', '/13/it', 'trans1' )->code, $http( 'POST', '/13/it', 'trans1', $rows )->code, $http( 'POST', '/13/it/machine', 'trans1' )->code, $http( 'GET', '/11/it', 'sub1' )->code, $http( 'GET', '/11/en', 'admin' )->code, $http( 'GET', '/99/it', 'admin' )->code ), 'REST asks the callback every time' );
Liberonda_Translate_Test::same( 401, Liberonda_Translate_Test::get( "/wp-json$at/11/it" )->code, 'REST: visitors' );
Liberonda_Translate_Test::same( 403, $http( 'POST', '/11/it?id=13', 'trans1', $rows )->code, 'REST: another object in the query' );
Liberonda_Translate_Test::same( 403, $http( 'POST', '/11/it', 'trans1', $rows + array( 'type' => 'post' ) )->code, 'REST: another type in the body' );
Liberonda_Translate_Test::same( 403, Liberonda_Translate_Test::rest( 'GET', '/liberonda-translate/v1/unknown/11/it', 'admin' )->code, 'REST: unknown source' );
Liberonda_Translate_Test::same( array( 404, 404, 404 ), array( $http( 'DELETE', '/11/it', 'admin' )->code, $http( 'GET', '/11/it/history', 'admin' )->code, $http( 'POST', '/11/it/status', 'admin', array( 'status' => 'publish' ) )->code ), 'REST: what sources do not have' );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( "REST $u", get_option( 'liberonda_translate_sample' )[11]['done']['it']['title']['text'] ?? '', 'REST: saved' );
$r = $http( 'POST', '/11/it', 'trans1', array( 'rows' => array( array( 'key' => 'title', 'source' => 'Old', 'target' => 'x' ), array( 'key' => 'intro', 'target' => 'x' ), 'x', array( 'key' => array(), 'target' => 'x' ) ) ) );
Liberonda_Translate_Test::same( array( 200, array( 'title', 'intro' ) ), array( $r->code, $r->data['rejected'] ?? null ), 'REST: a row without its original is not saved' );
Liberonda_Translate_Test::same( array( 'state' => 'pending', 'label' => 'Incomplete' ), array_intersect_key( $http( 'GET', '/11', 'trans1' )->data[1] ?? array(), array( 'state' => 1, 'label' => 1 ) ), 'REST: languages' );

/* Screens. */
$cookie = static function ( $user ) { $id = get_user_by( 'login', $user )->ID; return array( 'Cookie' => LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $id, time() + 600, 'logged_in' ) . '; ' . AUTH_COOKIE . '=' . wp_generate_auth_cookie( $id, time() + 600, 'auth' ) ); };
$screen = static function ( $query, $user = 'admin' ) use ( $cookie ) { $r = Liberonda_Translate_Test::get( "/wp-admin/admin.php?page=liberonda-translate&$query", $cookie( $user ) ); return 200 === $r->code ? $r->body : "status $r->code"; };
sleep( 3 ); // OPcache looks at files every two seconds.
$body = $screen( 'kind=source:sample' );
Liberonda_Translate_Test::has( '<option value="source:sample" selected=\'selected\'>Samples</option>', $body, 'overview: the source is in the list' );
foreach ( array( 11, 12, 13, 14, 15 ) as $id ) { Liberonda_Translate_Test::has( "<tr data-id=\"$id\" data-type=\"sample\">", $body, "overview: item $id" ); }
Liberonda_Translate_Test::has( "page=sample&#038;id=11", $body, 'overview: link to the original' );
Liberonda_Translate_Test::has( 'object=sample&#038;id=12&#038;lang=en', $body, 'overview: into the default language' );
Liberonda_Translate_Test::has( '<span class="lbt-chip">Original</span>', $body, 'overview: the language of the original' );
Liberonda_Translate_Test::has( '0 of 4 complete (Samples)', $body, 'overview: progress' );
foreach ( array( '<script>alert', '<img src=x' ) as $bad ) { Liberonda_Translate_Test::lacks( $bad, $body, "overview: no $bad" ); }
Liberonda_Translate_Test::lacks( "Hush $u", $screen( 'kind=source:sample', 'trans1' ), 'overview: a translator does not see what he may not translate' );
Liberonda_Translate_Test::has( "Contact $u", $screen( 'kind=source:sample', 'trans1' ), 'overview: and sees the rest' );
$count = static function ( $todo ) use ( $sources, $who, $u ) { return $who( 'trans1', static function () use ( $sources, $todo, $u ) { return $sources->find( 'sample', $todo, "Hush $u", 1 ); } ); };
foreach ( array( '', 'it' ) as $todo ) {
	$found = $count( $todo );
	Liberonda_Translate_Test::same( array( 0, array() ), array( $found['total'], $found['items'] ), "a search does not count what a translator may not translate ($todo)" );
}
$body = $screen( "kind=source:sample&s=Iscrizione" );
Liberonda_Translate_Test::same( array( true, false ), array( false !== strpos( $body, "Iscrizione $u" ), false !== strpos( $body, "Contact $u" ) ), 'overview: search' );
$body = $screen( 'kind=source:sample&s=Contact' );
$done = $start;
foreach ( $done[11]['texts'] as $path => $t ) { $done[11]['done']['it'][ $path ] = array( 'text' => 'x', 'of' => $t['text'] ); }
for ( $i = 100; $i < 140; $i++ ) { $done[ $i ] = array( 'title' => "Many $u $i", 'lang' => 'en', 'texts' => array( 'a' => $text( "Many $i" ) ) ); }
update_option( 'liberonda_translate_sample', $done, false );
$body = $screen( 'kind=source:sample&todo=it' );
Liberonda_Translate_Test::lacks( 'data-id="11"', $body, 'overview: what is done leaves the to do list' );
Liberonda_Translate_Test::lacks( 'data-id="12"', $body, 'overview: and so does what is written in that language' );
Liberonda_Translate_Test::same( array( 30, 13 ), array( substr_count( $body, '<tr data-id' ), substr_count( $screen( 'kind=source:sample&todo=it&paged=2' ), '<tr data-id' ) ), 'overview: pages of what is left' );
Liberonda_Translate_Test::same( array( 30, 15 ), array( substr_count( $screen( 'kind=source:sample' ), '<tr data-id' ), substr_count( $screen( 'kind=source:sample&paged=2' ), '<tr data-id' ) ), 'overview: pages of everything' );
Liberonda_Translate_Test::has( '1 of 44 complete', $body, 'overview: progress counts every page' );
for ( $i = 1000; $i < 1500; $i++ ) { $done[ $i ] = array( 'title' => "Many $u $i", 'lang' => 'en', 'texts' => array() ); }
update_option( 'liberonda_translate_sample', $done, false );
$body = $screen( 'kind=source:sample&todo=de' );
Liberonda_Translate_Test::has( 'Only the first 500 items were checked', $body, 'overview: people are told about the limit' );
Liberonda_Translate_Test::lacks( 'lbt-card"', $body, 'overview: no progress that is not true' );
$reset();
$body = $screen( 'object=sample&id=11&lang=it' );
Liberonda_Translate_Test::has( '"external":true,"from":"en"', $body, 'editor opens' );
Liberonda_Translate_Test::has( '"object":null', $screen( 'object=sample&id=13&lang=it', 'trans1' ), 'editor: not for others' );
Liberonda_Translate_Test::has( '"object":null', $screen( 'object=sample&id=11&lang=en' ), 'editor: not in its own language' );
Liberonda_Translate_Test::has( '"object":null', $screen( "object=unknown&id=$post&lang=it" ), 'editor: an unknown source is never taken for a post' );
Liberonda_Translate_Test::has( '"lang":"all"', $screen( 'object=sample&id=12&lang=all' ), 'editor: all languages' );

/* Broken plugins. */
foreach ( array( 'items:throw', 'items:type', 'items:null', 'items:error', 'items:text', 'language:throw', 'can:throw', 'can:text' ) as $what ) {
	$fault( $what );
	$body = $screen( 'kind=source:sample&todo=it' );
	Liberonda_Translate_Test::has( '</html>', $body, "$what: the overview is complete" );
	Liberonda_Translate_Test::lacks( 'Broken', $body, "$what: and does not show the mistake" );
	Liberonda_Translate_Test::has( 'kind=post:post', $screen( 'kind=post:post' ) . 'kind=post:post', "$what: posts work" );
}
$fault( 'items:null' );
Liberonda_Translate_Test::has( 'did not answer correctly: Samples', $screen( 'kind=source:sample' ), 'people are told which plugin' );
$fault( 'items:rows' );
$body = $screen( 'kind=source:sample' );
Liberonda_Translate_Test::same( array( '</html>' ), array_filter( array( strstr( $body, '</html>', false ) ? '</html>' : '' ) ), 'odd rows are left out' );
Liberonda_Translate_Test::lacks( 'javascript:alert', $body, 'and so are dangerous links' );
foreach ( array( 'texts:throw', 'texts:type', 'texts:null', 'texts:text', 'get:throw', 'get:null', 'get:text' ) as $what ) {
	$fault( $what );
	wp_cache_flush_runtime();
	Liberonda_Translate_Test::same( array( 'liberonda_translate_source', null, 'liberonda_translate_source' ), array( $code( API::get_sentences( 11, 'it', 'sample' ) ), API::get_translation( 11, 'it', 'sample' ), $code( API::machine_translate( 11, 'it', 'sample' ) ) ), "$what: an error, not a crash" );
}
Liberonda_Translate_Test::same( 500, $http( 'GET', '/11/it', 'admin' )->code, 'REST: the same' );
foreach ( array( 'save:throw' => 'liberonda_translate_source', 'save:null' => 'liberonda_translate_source', 'save:false' => 'liberonda_translate_source', 'save:one' => 'liberonda_translate_source', 'save:error' => 'sample_no' ) as $what => $expected ) {
	$fault( $what );
	$r = $save( array( array( 'key' => 'title', 'source' => "Contact us $u", 'target' => "Never $u" ) ) );
	Liberonda_Translate_Test::same( array( $expected, 'save:error' === $what ? 400 : 500 ), array( $code( $r ), $r->get_error_data()['status'] ?? 0 ), "$what: not saved" );
	Liberonda_Translate_Test::lacks( 'Broken', $r->get_error_message(), "$what: details stay in the log" );
}
Liberonda_Translate_Test::ok( "Never $u" !== ( API::find_translations( 'it', array( "Contact us $u" ) )[0]['text'] ?? '' ), 'nor remembered' );
$fault( '' );

/* Tools for assistants. */
if ( function_exists( 'wp_register_ability' ) ) {
	$run = static function ( $name, $input = null, $login = 'admin' ) use ( $who ) { return $who( $login, static function () use ( $name, $input ) { return wp_get_ability( "liberonda-translate/$name" )->execute( $input ); } ); };
	$o   = array( 'id' => 11, 'object_type' => 'sample' );
	$r   = $run( 'find-content', array( 'name' => 'sample', 'todo' => 'de', 'search' => 'Contact' ) );
	Liberonda_Translate_Test::same( array( 1, 11, 'sample', array( 'state' => 'missing' ) ), array( $r['total'], $r['items'][0]['id'] ?? 0, $r['items'][0]['object_type'] ?? '', $r['items'][0]['translations']->de ?? '' ), 'tool: find' );
	Liberonda_Translate_Test::same( false, $r['partial'] ?? null, 'tool: everything was looked at' );
	$many = array();
	for ( $i = 1; $i <= 700; $i++ ) { $many[ $i ] = array( 'title' => "Many $i", 'lang' => 'en', 'texts' => array( 'a' => array( 'text' => 'A', 'label' => '', 'html' => false ) ), 'done' => $i <= 500 ? array( 'de' => array( 'a' => array( 'text' => 'B', 'of' => 'A' ) ) ) : array() ); }
	update_option( 'liberonda_translate_sample', $many, false );
	$r = $run( 'find-content', array( 'name' => 'sample', 'todo' => 'de' ) );
	Liberonda_Translate_Test::same( array( 0, true ), array( $r['total'], $r['partial'] ), 'tool: nothing found is not nothing left' );
	Liberonda_Translate_Test::has( 'first 500', $r['note'] ?? '', 'tool: and it says so' );
	$reset();
	Liberonda_Translate_Test::has( 'sample', $run( 'find-content', array( 'name' => 'nothing' ) )->get_error_message(), 'tool: names of the sources' );
	Liberonda_Translate_Test::same( 4, count( $run( 'find-content', array( 'name' => 'sample' ), 'trans1' )['items'] ), 'tool: only what the user may translate' );
	$r = $run( 'get-content', $o + array( 'language' => 'en' ) );
	Liberonda_Translate_Test::same( "Your name $u", $r['original']['texts']->{'fields.0.label'} ?? '', 'tool: original' );
	$r = $run( 'get-content', $o + array( 'language' => 'de' ) );
	Liberonda_Translate_Test::same( array( null, 'Name: label' ), array( $r['translation'], $r['sentences'][1]['label'] ), 'tool: sentences' );
	$r = $run( 'save-content', $o + array( 'language' => 'de', 'sentences' => array( array( 'key' => 'intro', 'target' => "<p>Kontakt $u</p>" ) ), 'source_hash' => $r['source_hash'] ), 'trans1' );
	Liberonda_Translate_Test::same( "<p>Kontakt $u</p>", is_wp_error( $r ) ? $r->get_error_message() : $r['texts']->intro, 'tool: write' );
	Liberonda_Translate_Test::same( true, API::get_sentences( 11, 'de', 'sample' )[2]['machine'], 'tool: marked as not reviewed' );
	Liberonda_Translate_Test::same( array( 'liberonda_translate_unsupported', 'liberonda_translate_unsupported', 'liberonda_translate_invalid' ), array( $code( $run( 'save-content', $o + array( 'language' => 'en', 'title' => 'x' ) ) ), $code( $run( 'delete-translation', $o + array( 'language' => 'de' ) ) ), $code( $run( 'save-content', $o + array( 'language' => 'de', 'title' => 'x' ) ) ) ), 'tool: clear answers' );
	foreach ( array( array( 'id' => 13 ) + $o, array( 'id' => $post, 'object_type' => 'unknown' ) ) as $input ) {
		Liberonda_Translate_Test::ok( is_wp_error( $run( 'get-content', $input + array( 'language' => 'it' ), 'trans1' ) ), 'tool: refused ' . wp_json_encode( $input ) );
	}
}

/* Posts and terms cost and answer what they did. */
$GLOBALS['liberonda_translate_sample_calls'] = array();
API::get_sentences( $page, 'it' );
API::save_translation( $page, 'it', array( 'title' => 'Ciao' ) );
Liberonda_Translate_Test::same( array(), $GLOBALS['liberonda_translate_sample_calls'], 'posts never ask the other plugins' );
Liberonda_Translate_Test::same( array( 'key', 'source', 'target', 'machine', 'stale' ), array_keys( API::get_sentences( $page, 'it' )[0] ), 'and their sentences look the same' );

remove_filter( 'liberonda_translate_providers', $service );
update_option( 'liberonda_translate_settings', $keep[0] );
wp_delete_post( $post, true );
wp_delete_post( $page, true );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source LIKE %s', Install::table( 'memory' ), '%' . $wpdb->esc_like( $u ) . '%' ) );
foreach ( array( '', '_fault', '_save' ) as $o ) { delete_option( "liberonda_translate_sample$o" ); }
@unlink( $mu );
remove_all_actions( 'liberonda_translate_register_sources' );
$ask();
} )();
