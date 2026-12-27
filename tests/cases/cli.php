<?php
// phpcs:ignoreFile -- Test code. The service is replaced inside the child process.
use OpenTranslate\Plugin;
( static function () {
global $wpdb;
$keep = array( get_option( 'opentranslate_settings', array() ), get_option( 'opentranslate_credentials', array() ), array_values( Plugin::languages()->all() ) );
$u    = uniqid();
$mock = get_temp_dir() . "ot-cli-$u.php";
file_put_contents( $mock, '<?php WP_CLI::add_wp_hook( "pre_http_request", static function ( $pre, $args ) { $b = json_decode( $args["body"], true ); $bad = false !== strpos( implode( $b["text"] ), "Failing" ); return array( "headers" => array(), "cookies" => array(), "response" => array( "code" => $bad ? 429 : 200, "message" => "" ), "body" => json_encode( array( "translations" => array_map( static function ( $t ) { return array( "text" => "IT $t" ); }, $b["text"] ) ) ) ); }, 1, 2 );' );
$run = static function ( $command ) use ( $mock ) {
	$r = WP_CLI::runcommand( 'opentranslate ' . $command . " --require=$mock", array( 'return' => 'all', 'exit_error' => false, 'launch' => true ) );
	wp_cache_flush_runtime();
	return array( $r->return_code, $r->stdout . $r->stderr );
};
$check = static function ( $code, $text, $command ) use ( $run ) {
	list( $c, $out ) = $run( $command );
	OT_Test::same( $code, $c, "$command: exit code" );
	OT_Test::has( $text, $out, "$command: output" );
	return $out;
};
$check( 0, 'Italiano', 'languages' );
OT_Test::same( 'yes', json_decode( $run( 'languages --format=json' )[1], true )[1]['live'] ?? '', 'languages as JSON' );
$check( 1, 'not a WordPress locale', "add-language 'x y'" );
$check( 1, 'unique code', 'add-language it_IT' );
$check( 0, 'Added fr.', 'add-language fr_FR --hidden' );
OT_Test::same( array( 'fr' => false ), array_slice( wp_list_pluck( get_option( 'opentranslate_languages' ), 'live', 'code' ), -1 ), 'the hidden language is stored' );
$check( 0, 'Added es-419.', 'add-language es_MX --code=ES_419' );
update_option( 'opentranslate_languages', $keep[2] );

$one = OT_Test::post( array( 'post_title' => "Uno $u", 'post_content' => "<p>Body $u</p>" ) );
$bad = OT_Test::post( array( 'post_title' => "Failing $u", 'post_content' => '' ) );
update_option( 'opentranslate_settings', array() );
$check( 1, 'Choose a machine translation service', "translate it --ids=$one" );
update_option( 'opentranslate_settings', array( 'machine_provider' => 'deepl' ) );
update_option( 'opentranslate_credentials', array( 'deepl' => array( 'key' => 'secret-key' ) ) );
$check( 1, 'it, de', 'translate xx' );
$check( 1, 'into', 'translate en' );
$check( 1, 'Not a translatable post type: nope', 'translate it --post_type=nope' );
$check( 0, '1 translated.', "translate it --ids=$one" );
$version = Plugin::versions()->get( 'post', $one, 'it' );
OT_Test::same( array( "IT Uno $u", 'draft' ), array( $version->title ?? '', $version->status ?? '' ), 'the version is a draft' );
$out = $check( 1, 'Too many requests', "translate it --ids=$bad" );
OT_Test::lacks( 'secret-key', $out, 'the key is not printed' );
$check( 1, '1 translated, 1 failed', "translate it --ids=$bad,$one" );
$check( 1, 'could not be found', 'translate it --ids=999999999' );

$check( 0, 'site', 'scan' );
$check( 0, 'new strings', 'scan site' );
$check( 1, 'nope: Unknown source', 'scan nope' );
$check( 0, '', 'import' );
$check( 1, 'Nothing to import', 'import nope --dry-run' );

unlink( $mock );
wp_delete_post( $one, true ); wp_delete_post( $bad, true );
update_option( 'opentranslate_settings', $keep[0] );
update_option( 'opentranslate_credentials', $keep[1] );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source LIKE %s', OpenTranslate\Install::table( 'memory' ), "%$u%" ) );
} )();
