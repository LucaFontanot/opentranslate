<?php
/**
 * Test runner. Usage: wp eval-file wp-content/plugins/liberonda-translate/tests/run.php [case...]
 *
 * Runs against the disposable site of docker-compose.test.yml: it creates and deletes content.
 *
 * @package Liberonda\Translate
 */

// phpcs:ignoreFile -- Test code.

if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Tests only run on a local environment.' );
}

final class Liberonda_Translate_Test {
	public static $pass = 0;
	public static $fail = array();

	public static function same( $expected, $actual, $label ) {
		if ( $expected === $actual ) {
			++self::$pass;
			return;
		}
		self::$fail[] = $label . "\n      expected " . var_export( $expected, true ) . "\n      got      " . substr( var_export( $actual, true ), 0, 600 );
	}

	public static function ok( $value, $label ) {
		self::same( true, (bool) $value, $label );
	}

	public static function has( $needle, $haystack, $label ) {
		if ( false !== strpos( (string) $haystack, $needle ) ) {
			++self::$pass;
			return;
		}
		self::$fail[] = $label . "\n      missing " . var_export( $needle, true );
	}

	public static function lacks( $needle, $haystack, $label ) {
		if ( false === strpos( (string) $haystack, $needle ) ) {
			++self::$pass;
			return;
		}
		self::$fail[] = $label . "\n      unexpected " . var_export( $needle, true );
	}

	/** Real HTTP request to the site. */
	public static function get( $path, $headers = array(), $args = array() ) {
		$home = wp_parse_url( get_option( 'home' ) );
		$host = $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$r    = wp_remote_request( 'http://wordpress' . $path, $args + array( 'method' => 'GET', 'redirection' => 0, 'timeout' => 30, 'headers' => $headers + array( 'Host' => $host ) ) );
		if ( is_wp_error( $r ) ) {
			return (object) array( 'code' => 0, 'body' => $r->get_error_message(), 'location' => '', 'headers' => array() );
		}
		return (object) array( 'code' => (int) wp_remote_retrieve_response_code( $r ), 'body' => wp_remote_retrieve_body( $r ), 'location' => (string) wp_remote_retrieve_header( $r, 'location' ), 'headers' => wp_remote_retrieve_headers( $r )->getAll() );
	}

	/** REST request authenticated with an application password. */
	public static function rest( $method, $path, $user, $body = null, $headers = array() ) {
		static $auth = array();
		if ( ! isset( $auth[ $user ] ) ) {
			$id            = get_user_by( 'login', $user )->ID;
			$auth[ $user ] = 'Basic ' . base64_encode( $user . ':' . WP_Application_Passwords::create_new_application_password( $id, array( 'name' => uniqid( 't' ) ) )[0] );
		}
		$r       = self::get( '/wp-json' . $path, $headers + array( 'Authorization' => $auth[ $user ], 'Content-Type' => 'application/json' ), array( 'method' => $method, 'body' => null === $body ? null : wp_json_encode( $body ) ) );
		$r->data = json_decode( $r->body, true );
		return $r;
	}

	public static function post( $args ) {
		return wp_insert_post( wp_slash( $args + array( 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1 ) ) );
	}

	public static function user( $login, $role ) {
		$user = get_user_by( 'login', $login );
		$id   = $user ? $user->ID : wp_create_user( $login, $login, $login . '@example.test' );
		( new WP_User( $id ) )->set_role( $role );
		return $id;
	}
}

wp_set_current_user( 1 );
if ( ! get_option( 'liberonda_translate_test_ready' ) ) {
	$l = Liberonda\Translate\Plugin::languages();
	$l->save( array( Liberonda\Translate\Languages::from_locale( 'en_US' ), Liberonda\Translate\Languages::from_locale( 'it_IT' ), Liberonda\Translate\Languages::from_locale( 'de_DE' ) ) );
	update_option( 'liberonda_translate_test_ready', 1 );
}

// WooCommerce and Elementor send the first visit to the dashboard after activation to their setup.
delete_transient( '_wc_activation_redirect' );
delete_option( 'elementor_onboarding_pending' );

$log    = WP_CONTENT_DIR . '/debug.log';
$before = file_exists( $log ) ? filesize( $log ) : 0;
$cases  = $args ? $args : array_map( static function ( $f ) { return basename( $f, '.php' ); }, glob( __DIR__ . '/cases/*.php' ) );
foreach ( $cases as $case ) {
	$n = Liberonda_Translate_Test::$pass;
	$f = count( Liberonda_Translate_Test::$fail );
	$t = microtime( true );
	require __DIR__ . "/cases/$case.php";
	WP_CLI::log( sprintf( '%-14s %3d passed %3d failed  %.1fs', $case, Liberonda_Translate_Test::$pass - $n, count( Liberonda_Translate_Test::$fail ) - $f, microtime( true ) - $t ) );
}
clearstatcache();
if ( file_exists( $log ) && filesize( $log ) > $before ) {
	$noise = array_filter( explode( "\n", (string) file_get_contents( $log, false, null, $before ) ), static function ( $line ) { return false !== stripos( $line, 'liberonda' ); } );
	if ( $noise ) {
		Liberonda_Translate_Test::$fail[] = "PHP log mentions the plugin:\n      " . implode( "\n      ", array_slice( array_unique( $noise ), 0, 5 ) );
	}
}
foreach ( Liberonda_Translate_Test::$fail as $message ) {
	WP_CLI::log( '  FAIL ' . $message );
}
Liberonda_Translate_Test::$fail ? WP_CLI::error( count( Liberonda_Translate_Test::$fail ) . ' failed, ' . Liberonda_Translate_Test::$pass . ' passed' ) : WP_CLI::success( Liberonda_Translate_Test::$pass . ' passed' );
