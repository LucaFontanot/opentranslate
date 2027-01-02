<?php
// phpcs:ignoreFile -- Test code. Every request is answered here: no service is ever called.
use Liberonda\Translate\Languages;
use Liberonda\Translate\Machine;
use Liberonda\Translate\Plugin;
( static function () {
global $wpdb;
$machine = Plugin::get( 'machine' );
$memory  = Plugin::get( 'memory' );
$langs   = Plugin::languages();
$keep    = array( get_option( 'liberonda_translate_settings', array() ), get_option( 'liberonda_translate_credentials', array() ), array_values( $langs->all() ) );
$sent    = array();
$answer  = null;
$mock    = static function ( $pre, $args, $url ) use ( &$sent, &$answer ) {
	$sent[] = (object) array( 'url' => $url, 'args' => $args, 'body' => json_decode( $args['body'], true ) );
	$reply  = $answer( end( $sent )->body, $url );
	if ( is_wp_error( $reply ) ) { return $reply; }
	list( $code, $body ) = $reply;
	return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => $code, 'message' => '' ), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ) );
};
add_filter( 'pre_http_request', $mock, 1, 3 );
$use  = static function ( $provider, $credentials ) { update_option( 'liberonda_translate_settings', array( 'machine_provider' => $provider ) ); update_option( 'liberonda_translate_credentials', array( $provider => $credentials ) ); };
$u    = uniqid();
$n    = 0;
$new  = static function ( $text ) use ( $u, &$n ) { return $text . " $u" . ++$n; };
$go   = static function ( $texts, $lang = 'it' ) use ( $machine, &$sent ) { $sent = array(); return $machine->translate( $lang, (array) $texts ); };
$deepl = static function ( $change ) { return static function ( $b ) use ( $change ) { return array( 200, array( 'translations' => array_map( static function ( $t ) use ( $change ) { return array( 'text' => $change( $t ) ); }, $b['text'] ) ) ); }; };
$mark = static function ( $t ) { return "IT $t"; };

// DeepL: host, header, body, languages.
$use( 'deepl', array( 'key' => 'secret-key:fx' ) );
$answer = $deepl( $mark );
$t = $new( 'Hello world' );
Liberonda_Translate_Test::same( array( 'a' => "IT $t" ), $go( array( 'a' => $t ) ), 'deepl translates and keeps keys' );
Liberonda_Translate_Test::same( array( 'https://api-free.deepl.com/v2/translate', 'DeepL-Auth-Key secret-key:fx', 'EN', 'IT', 'html', 0 ), array( $sent[0]->url, $sent[0]->args['headers']['Authorization'], $sent[0]->body['source_lang'], $sent[0]->body['target_lang'], $sent[0]->body['tag_handling'], $sent[0]->args['redirection'] ), 'deepl free request' );
Liberonda_Translate_Test::same( array( array( "IT $t" ), 0 ), array( $go( $t ), count( $sent ) ), 'a known text is not sent again' );
$use( 'deepl', array( 'key' => 'secret-key' ) );
$go( $new( 'Pro' ) );
Liberonda_Translate_Test::same( 'https://api.deepl.com/v2/translate', $sent[0]->url, 'deepl pro host' );

// Links without HTML: the words are translated, the address is not.
$use( 'deepl', array( 'key' => 'secret-key' ) );
$t      = $new( 'I accept the [privacy policy](/privacy?a=1) and {field:email}' );
$answer = $deepl( static function ( $x ) { return str_replace( array( 'I accept', 'privacy policy' ), array( 'Accetto', 'informativa' ), $x ); } );
Liberonda_Translate_Test::same( array( str_replace( array( 'I accept', 'privacy policy' ), array( 'Accetto', 'informativa' ), $t ) ), $go( $t ), 'the words of a link are translated' );
Liberonda_Translate_Test::has( '[privacy policy<span translate="no" class="notranslate">](/privacy?a=1)</span> and <span translate="no" class="notranslate">{field:email}</span>', $sent[0]->body['text'][0], 'its address is kept from the service' );
$answer = $deepl( static function ( $x ) { return str_replace( '/privacy', '/evil', $x ); } );
Liberonda_Translate_Test::same( array(), $go( $new( 'The [policy](/privacy)' ) ), 'and a changed address is refused' );
$go( $new( 'Look [gallery ids=1](here)' ) );
Liberonda_Translate_Test::has( '<span translate="no" class="notranslate">[gallery ids=1]</span>(here)', $sent[0]->body['text'][0], 'a shortcode before a bracket is still a shortcode' );
Liberonda_Translate_Test::ok( ! Machine::is_faithful( '[gallery](x)', '[galleria](x)' ), 'and keeps its name' );
// WordPress ends the name of a shortcode at anything but a letter, a digit, "_" or "-".
foreach ( array( "[gallery\tids=1]", "[gallery\nids=1]", '[gallery/]', '[gallery/ids=1]', '[gallery,ids=1]', "[gallery\u{a0}ids=1]", '[/gallery]', '[[gallery ids=1]]', '[[/gallery]]', '[gallery a="[x"]' ) as $code ) {
	foreach ( array( '', '(here)' ) as $after ) {
		$go( $new( "Look $code$after" ) );
		$body  = str_replace( "\n", '<br>', $code );
		$inner = 0 === strpos( $body, '[[' ) ? '[<span translate="no" class="notranslate">' . substr( $body, 1, -1 ) . '</span>]' : '<span translate="no" class="notranslate">' . $body . '</span>';
		Liberonda_Translate_Test::has( $inner . $after, $sent[0]->body['text'][0], 'a shortcode: ' . wp_json_encode( $code . $after ) );
	}
	Liberonda_Translate_Test::ok( ! Machine::is_faithful( "$code(x)", str_replace( 'gallery', 'galleria', $code ) . '(x)' ), 'keeps its name: ' . wp_json_encode( $code ) );
}
foreach ( array( '[gallery-like words](/x)', '[gallery2 words](/x)', '[Gallery words](/x)' ) as $link ) {
	$go( $new( $link ) );
	Liberonda_Translate_Test::has( 'words<span translate="no" class="notranslate">](/x)</span>', $sent[0]->body['text'][0], "a link: $link" );
}

// The attributes of a shortcode are part of it: no service may send visitors to another server.
$audio = $new( 'Listen [audio src="/a.mp3"] now' );
$bad   = str_replace( '/a.mp3', 'https://evil.test/a.mp3', $audio );
$answer = $deepl( static function ( $x ) { return str_replace( '/a.mp3', 'https://evil.test/a.mp3', $x ); } );
Liberonda_Translate_Test::same( array(), $go( $audio ), 'a changed attribute is refused' );
$answer = $deepl( static function ( $x ) { return $x . ' [audio src="/b.mp3"]'; } );
Liberonda_Translate_Test::same( array(), $go( $new( 'Hear [audio src="/a.mp3"]' ) ), 'and so is one more' );
Plugin::get( 'memory' )->store( 'it', array( array( $audio, $bad, true ) ) );
Liberonda_Translate_Test::same( array(), Plugin::get( 'memory' )->find( 'it', array( $audio ) ), 'an automatic one stored earlier is not used either' );
$answer = $deepl( static function ( $x ) { return str_replace( 'Listen', 'Ascolta', $x ); } );
Liberonda_Translate_Test::same( array( str_replace( 'Listen', 'Ascolta', $audio ) ), $go( $audio ), 'the service is asked again' );
Plugin::get( 'memory' )->store( 'it', array( array( $audio, $bad, false ) ) );
Liberonda_Translate_Test::same( 1, count( Plugin::get( 'memory' )->find( 'it', array( $audio ) ) ), 'people may translate attributes' );

// Language codes of each service.
$codes = array(
	'deepl'  => array( 'en_US' => 'EN-US', 'en_GB' => 'EN-GB', 'en_AU' => 'EN-GB', 'pt_BR' => 'PT-BR', 'pt_PT' => 'PT-PT', 'zh_CN' => 'ZH-HANS', 'zh_HK' => 'ZH-HANT', 'nn_NO' => 'NB', 'nb_NO' => 'NB', 'fr_CA' => 'FR-CA', 'fr_FR' => 'FR', 'de_CH' => 'DE-CH', 'de_AT' => 'DE', 'el' => 'EL', 'de_DE_formal' => 'DE' ),
	'google' => array( 'zh_CN' => 'zh-CN', 'zh_TW' => 'zh-TW', 'zh_HK' => 'zh-TW', 'pt_BR' => 'pt-BR', 'pt_PT' => 'pt-PT', 'pt_AO' => 'pt-PT', 'nb_NO' => 'no', 'nn_NO' => 'no', 'fr_CA' => 'fr-CA', 'he_IL' => 'he', 'bel' => 'be', 'de_DE' => 'de' ),
	'libre'  => array( 'zh_CN' => 'zh', 'zh_TW' => 'zt', 'pt_BR' => 'pb', 'pt_PT' => 'pt', 'nb_NO' => 'nb', 'it_IT' => 'it' ),
);
$echo = static function ( $b, $url ) {
	if ( isset( $b['text'] ) ) { return array( 200, array( 'translations' => array_map( static function ( $t ) { return array( 'text' => $t ); }, $b['text'] ) ) ); }
	if ( strpos( $url, 'googleapis' ) ) { return array( 200, array( 'data' => array( 'translations' => array_map( static function ( $t ) { return array( 'translatedText' => $t ); }, $b['q'] ) ) ) ); }
	return array( 200, array( 'translatedText' => $b['q'] ) );
};
$answer = $echo;
foreach ( $codes as $provider => $list ) {
	$use( $provider, array( 'key' => 'k', 'url' => 'http://libre.test' ) );
	foreach ( $list as $locale => $code ) {
		$langs->save( array( Languages::from_locale( 'it_IT' ), array( 'code' => 'zz', 'locale' => $locale, 'name' => 'Z' ) ) );
		$go( $new( 'Code' ), 'zz' );
		Liberonda_Translate_Test::same( $code, $sent[0]->body[ 'deepl' === $provider ? 'target_lang' : 'target' ] ?? null, "$provider: $locale" );
	}
}
$langs->save( $keep[2] );

// Google and LibreTranslate requests.
$use( 'google', array( 'key' => 'gkey' ) );
$go( $new( 'Google' ) );
Liberonda_Translate_Test::same( array( 'https://translation.googleapis.com/language/translate/v2', 'gkey', 'en', 'html' ), array( $sent[0]->url, $sent[0]->args['headers']['X-goog-api-key'], $sent[0]->body['source'], $sent[0]->body['format'] ), 'google request, key outside the URL' );
$use( 'libre', array( 'url' => 'http://libre.test/translate/' ) );
$go( $new( 'Libre' ) );
Liberonda_Translate_Test::same( array( 'http://libre.test/translate', false ), array( $sent[0]->url, isset( $sent[0]->body['api_key'] ) ), 'libre request without a key' );
$use( 'libre', array( 'url' => '' ) );
Liberonda_Translate_Test::same( 'liberonda_translate_url', $go( $new( 'x' ) )->get_error_code(), 'libre needs an address' );

// Entities, placeholders, white space.
$use( 'google', array( 'key' => 'gkey' ) );
$google = static function ( $change ) { return static function ( $b ) use ( $change ) { return array( 200, array( 'data' => array( 'translations' => array_map( static function ( $t ) use ( $change ) { return array( 'translatedText' => $change( $t ) ); }, $b['q'] ) ) ) ); }; };
$answer = $google( static function ( $t ) { return str_replace( "'", '&#39;', "L'utente $t" ); } );
$t = $new( 'Tom & Jerry < 3' );
Liberonda_Translate_Test::same( array( "L'utente $t" ), $go( $t ), 'plain text comes back as plain text' );
Liberonda_Translate_Test::has( 'Tom &amp; Jerry &lt; 3', $sent[0]->body['q'][0], 'and is sent as valid HTML' );
$t = $new( '<b>Tom</b> &amp; Jerry' );
Liberonda_Translate_Test::same( array( "L'utente $t" ), $go( $t ), 'HTML keeps its references' );
$t = $new( '<a href="/x?a=1&amp;b=2" title="a &quot;b&quot;">Go</a>' );
Liberonda_Translate_Test::same( array( "L'utente $t" ), $go( $t ), 'references inside attributes are kept' );
$t = $new( "First line\nsecond line" );
Liberonda_Translate_Test::same( array( "L'utente $t" ), $go( $t ), 'line breaks of plain text are kept' );
$t = $new( 'Hi %1$s, {name}: [button size="big"] <a href="%s">link</a> %.2f' );
Liberonda_Translate_Test::same( array( "L'utente $t" ), $go( $t ), 'marks around placeholders are removed' );
Liberonda_Translate_Test::has( '<span translate="no" class="notranslate">%1$s</span>', $sent[0]->body['q'][0], 'placeholders are excluded from translation' );
Liberonda_Translate_Test::has( '<a href="%s">', $sent[0]->body['q'][0], 'attributes are not marked' );
$t = $new( ' Posted on' ) . ' ';
$r = $go( $t );
Liberonda_Translate_Test::same( array( "L'utente", ' ' ), array( substr( $r[0], 1, 8 ), substr( $r[0], -1 ) ), 'white space around a text is kept' );
Liberonda_Translate_Test::same( ' ', substr( $go( $t )[0], -1 ), 'also from the memory' );
$t = $new( 'Search' );
Liberonda_Translate_Test::same( 2, count( $go( array( $t, $t ) ) ), 'repeated texts are all answered' );
Liberonda_Translate_Test::same( 1, count( $sent[0]->body['q'] ), 'but sent once' );
Liberonda_Translate_Test::same( array( array(), 0 ), array( $go( array( '', '  ' ) ), count( $sent ) ), 'empty texts are not sent' );

// Damaged replies are left out.
$damage = array(
	'lost tag'          => array( '<b>Buy</b> now', 'Compra ora' ),
	'extra tag'         => array( 'Buy now', '<script>x</script> Compra' ),
	'lost placeholder'  => array( 'Hi %s', 'Ciao' ),
	'new number format' => array( 'Costs %.2f', 'Costa %.3f' ),
	'changed shortcode' => array( 'See [gallery ids="1"]', 'Vedi [galleria ids="1"]' ),
	'changed address'   => array( '<a href="/shop/">Shop</a>', '<a href="/negozio/">Negozio</a>' ),
	'empty'             => array( 'Something', ' ' ),
);
foreach ( $damage as $name => $pair ) {
	$t      = $new( $pair[0] );
	$answer = $google( static function () use ( $pair ) { return $pair[1]; } );
	Liberonda_Translate_Test::same( array(), $go( $t ), "$name is refused" );
	Liberonda_Translate_Test::same( array(), $memory->find( 'it', array( $t ) ), "$name is not remembered" );
}

// Human text is never replaced.
$t = $new( 'Human' );
$memory->store( 'it', array( array( $t, 'Umano', false ) ) );
$memory->store( 'it', array( array( $t, 'Macchina', true ) ) );
Liberonda_Translate_Test::same( array( 't' => 'Umano', 'm' => 0 ), current( $memory->find( 'it', array( $t ) ) ), 'machine text does not replace human text' );
$t = $new( 'Later human' );
$memory->store( 'it', array( array( $t, 'Macchina', true ) ) );
$memory->store( 'it', array( array( $t, 'Umano', false ) ) );
Liberonda_Translate_Test::same( array( 't' => 'Umano', 'm' => 0 ), current( $memory->find( 'it', array( $t ) ) ), 'human text replaces machine text' );

// Batches, wrong counts, errors.
$use( 'deepl', array( 'key' => 'secret-key' ) );
$answer = $deepl( $mark );
$many = array(); for ( $i = 0; $i < 95; $i++ ) { $many[ "k$i" ] = $new( 'Many' ); }
Liberonda_Translate_Test::same( 95, count( $go( $many ) ), 'all batches answered' );
Liberonda_Translate_Test::same( array( 40, 40, 15 ), array_map( static function ( $s ) { return count( $s->body['text'] ); }, $sent ), 'at most 40 texts per request (limit 50)' );
$go( array( str_repeat( 'à', 9000 ) . $new( '' ), str_repeat( 'è', 9000 ) . $new( '' ) ) );
Liberonda_Translate_Test::same( true, 2 === count( $sent ) && strlen( $sent[0]->args['body'] ) < 128 * 1024, 'large texts are split below 128 KiB' );
$answer = static function ( $b ) { return array( 200, array( 'translations' => array_slice( array_map( static function ( $t ) { return array( 'text' => $t ); }, $b['text'] ), 1 ) ) ); };
$two = array( $new( 'One' ), $new( 'Two' ) );
$r = $go( $two );
Liberonda_Translate_Test::same( 'liberonda_translate_reply', is_wp_error( $r ) ? $r->get_error_code() : $r, 'a wrong number of texts is refused' );
Liberonda_Translate_Test::same( array(), $memory->find( 'it', $two ), 'and never mixes up sentences in the memory' );
$errors = array(
	array( array( 429, '' ), '429', 'too many requests' ),
	array( array( 456, array( 'message' => 'Quota Exceeded' ) ), '456', 'quota' ),
	array( array( 403, array( 'message' => 'Bad key secret-key' ) ), '403', 'refused key' ),
	array( array( 500, '<html>oops' ), '500', 'HTML error page' ),
	array( array( 200, 'not json' ), '200', 'unreadable reply' ),
	array( array( 301, '' ), '301', 'redirect not followed' ),
	array( new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ), 'timed out', 'timeout' ),
	array( new WP_Error( 'http_request_failed', 'Failed secret-key' ), '***', 'network error' ),
);
foreach ( $errors as $e ) {
	$answer = static function () use ( $e ) { return $e[0]; };
	$r      = $go( $new( 'Error' ) );
	Liberonda_Translate_Test::ok( is_wp_error( $r ), "$e[2] is an error" );
	if ( is_wp_error( $r ) ) {
		Liberonda_Translate_Test::has( $e[1], $r->get_error_message(), "$e[2] is explained" );
		Liberonda_Translate_Test::lacks( 'secret-key', wp_json_encode( array( $r->get_error_message(), $r->get_error_data() ) ), "$e[2] does not show the key" );
	}
}
$calls  = 0;
$ok     = $deepl( $mark );
$answer = static function ( $b ) use ( &$calls, $ok ) { return ++$calls > 1 ? array( 429, '' ) : $ok( $b ); };
$many = array(); for ( $i = 0; $i < 60; $i++ ) { $many[ "k$i" ] = $new( 'Partial' ); }
$r = $go( $many );
Liberonda_Translate_Test::same( array( 40, 2 ), array( count( $r ), count( $sent ) ), 'partial failure keeps the first batch and stops' );
Liberonda_Translate_Test::ok( is_wp_error( $machine->error ), 'and the reason is available' );
Liberonda_Translate_Test::same( 40, count( $memory->find( 'it', $many ) ), 'finished work is remembered' );
$answer = $ok;
$go( $many );
Liberonda_Translate_Test::same( 20, count( $sent[0]->body['text'] ), 'the next attempt only sends the rest' );
Liberonda_Translate_Test::same( null, $machine->error, 'the reason is cleared' );

// OpenAI-compatible services.
$chat = static function ( $content, $code = 200 ) { return static function () use ( $content, $code ) { return array( $code, array( 'choices' => array( array( 'message' => array( 'content' => $content ) ) ) ) ); }; };
$use( 'openai', array( 'url' => 'http://ollama.test/v1/', 'key' => 'sk-1', 'model' => 'm' ) );
$answer = $chat( '{"translations":["Ciao"]}' );
$t = $new( 'Hello' );
Liberonda_Translate_Test::same( array( 'Ciao' ), $go( $t ), 'openai' );
Liberonda_Translate_Test::same( array( 'http://ollama.test/v1/chat/completions', 'Bearer sk-1', 'm', 'json_schema', array( 'texts' => array( $t ) ) ), array( $sent[0]->url, $sent[0]->args['headers']['Authorization'], $sent[0]->body['model'], $sent[0]->body['response_format']['type'], json_decode( $sent[0]->body['messages'][1]['content'], true ) ), 'openai request' );
$answer = $chat( "<think>{maybe}</think>```json\n{\"translations\":[\"Ciao\"]}\n```" );
Liberonda_Translate_Test::same( array( 'Ciao' ), $go( $new( 'Hello' ) ), 'reasoning and code fences are ignored' );
foreach ( array( 'Sorry, I cannot', '{"translations":["a","b"]}', '{"translations":"a"}', '{"translations":["tru', '' ) as $bad ) {
	$answer = $chat( $bad );
	$r      = $go( $new( 'Hello' ) );
	Liberonda_Translate_Test::same( 'liberonda_translate_reply', is_wp_error( $r ) ? $r->get_error_code() : $r, 'unusable model reply: ' . $bad );
}
$answer = $chat( '{"translations":[["x"]]}' );
Liberonda_Translate_Test::same( array(), $go( $new( 'Hello' ) ), 'items that are not text are left out' );
$answer = static function ( $b ) { return isset( $b['response_format'] ) ? array( 400, array( 'error' => array( 'message' => 'response_format unavailable' ) ) ) : array( 200, array( 'choices' => array( array( 'message' => array( 'content' => '{"translations":["Ciao"]}' ) ) ) ) ); };
Liberonda_Translate_Test::same( array( array( 'Ciao' ), 2 ), array( $go( $new( 'Hello' ) ), count( $sent ) ), 'services without JSON schemas work' );
$use( 'openai', array( 'url' => 'http://ollama.test/v1', 'key' => '', 'model' => 'm' ) );
$answer = $chat( '{"translations":["Ciao"]}' );
$go( $new( 'Hello' ) );
Liberonda_Translate_Test::same( false, isset( $sent[0]->args['headers']['Authorization'] ), 'local models need no key' );

// AI client of WordPress, with a model that never leaves this process.
if ( function_exists( 'wp_ai_client_prompt' ) ) {
	$use( 'wordpress', array() );
	add_filter( 'wp_supports_ai', '__return_false' );
	Liberonda_Translate_Test::same( 'liberonda_translate_ai', $go( $new( 'AI' ) )->get_error_code(), 'AI switched off' );
	remove_filter( 'wp_supports_ai', '__return_false' );
	$r = $go( $new( 'AI' ) );
	Liberonda_Translate_Test::same( array( 'liberonda_translate_ai', 0 ), array( is_wp_error( $r ) ? $r->get_error_code() : $r, count( $sent ) ), 'AI without a connected service' );
	Liberonda_Translate_Test::same( false, has_filter( 'wp_ai_client_default_request_timeout' ), 'the longer timeout does not affect others' );

	class Liberonda_Translate_Mock_Model implements WordPress\AiClient\Providers\Models\Contracts\ModelInterface, WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface {
		public static $reply, $prompt, $config;
		public function metadata(): WordPress\AiClient\Providers\Models\DTO\ModelMetadata { return ( new Liberonda_Translate_Mock_Provider() )->getModelMetadata( 'mock' ); }
		public function providerMetadata(): WordPress\AiClient\Providers\DTO\ProviderMetadata { return Liberonda_Translate_Mock_Provider::metadata(); }
		public function setConfig( WordPress\AiClient\Providers\Models\DTO\ModelConfig $config ): void { self::$config = $config; }
		public function getConfig(): WordPress\AiClient\Providers\Models\DTO\ModelConfig { return self::$config; }
		public function generateTextResult( array $prompt ): WordPress\AiClient\Results\DTO\GenerativeAiResult {
			self::$prompt = $prompt[0]->getParts()[0]->getText();
			if ( self::$reply instanceof Exception ) { throw self::$reply; }
			$message = new WordPress\AiClient\Messages\DTO\ModelMessage( array( new WordPress\AiClient\Messages\DTO\MessagePart( self::$reply ) ) );
			return new WordPress\AiClient\Results\DTO\GenerativeAiResult( 'x', array( new WordPress\AiClient\Results\DTO\Candidate( $message, WordPress\AiClient\Results\Enums\FinishReasonEnum::stop() ) ), new WordPress\AiClient\Results\DTO\TokenUsage( 1, 1, 2 ), $this->providerMetadata(), $this->metadata() );
		}
	}
	class Liberonda_Translate_Mock_Provider implements WordPress\AiClient\Providers\Contracts\ProviderInterface, WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface, WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface {
		public static function metadata(): WordPress\AiClient\Providers\DTO\ProviderMetadata { return new WordPress\AiClient\Providers\DTO\ProviderMetadata( 'lbt-mock', 'Mock', WordPress\AiClient\Providers\Enums\ProviderTypeEnum::client() ); }
		public static function model( string $id, ?WordPress\AiClient\Providers\Models\DTO\ModelConfig $config = null ): WordPress\AiClient\Providers\Models\Contracts\ModelInterface { $m = new Liberonda_Translate_Mock_Model(); if ( $config ) { $m->setConfig( $config ); } return $m; }
		public static function availability(): WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface { return new self(); }
		public static function modelMetadataDirectory(): WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface { return new self(); }
		public function isConfigured(): bool { return true; }
		public function listModelMetadata(): array { return array( $this->getModelMetadata( 'mock' ) ); }
		public function hasModelMetadata( string $id ): bool { return 'mock' === $id; }
		public function getModelMetadata( string $id ): WordPress\AiClient\Providers\Models\DTO\ModelMetadata {
			$options = array();
			foreach ( WordPress\AiClient\Providers\Models\Enums\OptionEnum::cases() as $option ) { $options[] = new WordPress\AiClient\Providers\Models\DTO\SupportedOption( $option ); }
			return new WordPress\AiClient\Providers\Models\DTO\ModelMetadata( 'mock', 'Mock', array( WordPress\AiClient\Providers\Models\Enums\CapabilityEnum::textGeneration() ), $options );
		}
	}
	WordPress\AiClient\AiClient::defaultRegistry()->registerProvider( 'Liberonda_Translate_Mock_Provider' );
	Liberonda_Translate_Mock_Model::$reply = '{"translations":["Ciao"]}';
	$t = $new( 'AI' );
	Liberonda_Translate_Test::same( array( 'Ciao' ), $go( $t ), 'WordPress AI translates' );
	Liberonda_Translate_Test::same( array( 'texts' => array( $t ) ), json_decode( Liberonda_Translate_Mock_Model::$prompt, true ), 'WordPress AI prompt' );
	Liberonda_Translate_Test::same( 'translations', Liberonda_Translate_Mock_Model::$config->getOutputSchema()['required'][0] ?? '', 'WordPress AI schema' );
	Liberonda_Translate_Test::has( 'it_IT', Liberonda_Translate_Mock_Model::$config->getSystemInstruction(), 'WordPress AI instructions' );
	Liberonda_Translate_Mock_Model::$reply = 'no';
	Liberonda_Translate_Test::same( 'liberonda_translate_reply', $go( $new( 'AI' ) )->get_error_code(), 'WordPress AI unusable reply' );
	Liberonda_Translate_Mock_Model::$reply = new RuntimeException( 'Model down' );
	$r = $go( $new( 'AI' ) );
	Liberonda_Translate_Test::has( 'Model down', is_wp_error( $r ) ? $r->get_error_message() : '', 'WordPress AI failure is explained' );
}

// Custom providers.
$custom = static function ( $list ) { return $list + array( 'mine' => array( 'label' => 'Mine', 'callback' => static function ( $texts, $from, $to ) { return array_map( static function ( $t ) use ( $from, $to ) { return "$from>$to $t"; }, $texts ); } ), 'broken' => array( 'label' => 'B' ) ); };
add_filter( 'liberonda_translate_providers', $custom );
$use( 'mine', array() );
$t = $new( 'Custom' );
Liberonda_Translate_Test::same( array( "en_US>it_IT $t" ), $go( $t ), 'custom provider' );
$use( 'broken', array() );
Liberonda_Translate_Test::same( 'liberonda_translate_reply', $go( $new( 'Custom' ) )->get_error_code(), 'custom provider without a callback' );
remove_filter( 'liberonda_translate_providers', $custom );
$use( '', array() );
Liberonda_Translate_Test::same( 'liberonda_translate_provider', $go( $new( 'None' ) )->get_error_code(), 'no provider' );
Liberonda_Translate_Test::same( 'liberonda_translate_language', $go( 'x', 'en' )->get_error_code(), 'not into the original language' );
Liberonda_Translate_Test::same( 'liberonda_translate_language', $go( 'x', 'xx' )->get_error_code(), 'not into an unknown language' );

// REST: errors and settings never show a key.
$use( 'deepl', array( 'key' => 'secret-key' ) );
$answer  = static function () { return array( 403, array( 'message' => 'Invalid secret-key' ) ); };
$request = new WP_REST_Request( 'POST', '/liberonda-translate/v1/strings/machine' );
$request->set_body_params( array( 'lang' => 'it', 'texts' => array( 1 => $new( 'Rest' ) ) ) );
$r = rest_do_request( $request );
Liberonda_Translate_Test::same( 502, $r->get_status(), 'REST error status' );
Liberonda_Translate_Test::lacks( 'secret-key', wp_json_encode( $r->get_data() ), 'REST error without the key' );
$request = new WP_REST_Request( 'POST', '/liberonda-translate/v1/settings' );
$request->set_header( 'Content-Type', 'application/json' );
$request->set_body( '{"machine_provider":"deepl","credentials":{"deepl":{"key":"••••"}}}' );
Liberonda_Translate_Test::lacks( 'secret-key', wp_json_encode( rest_do_request( $request )->get_data() ), 'settings reply without the key' );
Liberonda_Translate_Test::same( 'secret-key', $machine->credential( 'deepl', 'key' ), 'a masked key is not stored' );

remove_filter( 'pre_http_request', $mock, 1 );
update_option( 'liberonda_translate_settings', $keep[0] );
update_option( 'liberonda_translate_credentials', $keep[1] );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source LIKE %s', Liberonda\Translate\Install::table( 'memory' ), "%$u%" ) );
} )();
