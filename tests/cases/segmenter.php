<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Segmenter as S;
use Liberonda\Translate\Machine;

$src = '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Hello world</h2><!-- /wp:heading -->

<!-- wp:paragraph --><p>We build <strong>great</strong> sites &amp; apps. <a href="/contact/">Contact us</a></p><!-- /wp:paragraph -->

<!-- wp:image {"id":3} --><figure class="wp-block-image"><img src="https://x.test/a.jpg" alt="A red car"/></figure><!-- /wp:image -->

<!-- wp:search {"label":"Search","buttonText":"Go now"} /-->
<!-- wp:code --><pre class="wp-block-code"><code>echo hello</code></pre><!-- /wp:code -->
<!-- wp:list --><ul><!-- wp:list-item --><li>One</li><!-- /wp:list-item --></ul><!-- /wp:list -->
[gallery ids="1,2"]';
$seg = array_values( S::extract( $src ) );
Liberonda_Translate_Test::same( array( 'Hello world', 'We build <strong>great</strong> sites &amp; apps. <a href="/contact/">Contact us</a>', 'A red car', 'Search', 'Go now', 'One' ), $seg, 'segments are whole sentences, without code, URLs or shortcodes' );
Liberonda_Translate_Test::same( $src, S::apply( $src, array() ), 'no translation returns identical bytes' );
$map = array( S::hash( 'A red car' ) => array( 't' => 'Un\'auto "rossa"' ), S::hash( 'Go now' ) => 'Vai "subito" -- <b>ora</b>', S::hash( 'Hello world' ) => 'Ciao mondo' );
$it  = S::apply( $src, $map );
Liberonda_Translate_Test::has( 'alt="Un&#039;auto &quot;rossa&quot;"', $it, 'attributes are escaped' );
$blocks = array_values( array_filter( parse_blocks( $it ), static function ( $b ) { return 'core/search' === $b['blockName']; } ) );
Liberonda_Translate_Test::same( 'Vai "subito" -- <b>ora</b>', $blocks[0]['attrs']['buttonText'], 'block JSON survives quotes, dashes and markup' );
Liberonda_Translate_Test::same( count( parse_blocks( $src ) ), count( parse_blocks( $it ) ), 'block structure is unchanged' );
Liberonda_Translate_Test::ok( is_array( S::align( $src, $it ) ), 'same structure aligns' );
Liberonda_Translate_Test::same( null, S::align( $src, $it . '<!-- wp:paragraph --><p>Extra</p><!-- /wp:paragraph -->' ), 'different structure does not align' );
Liberonda_Translate_Test::same( array( 'First paragraph.', 'Second one.' ), array_values( S::extract( "First paragraph.\n\nSecond one." ) ), 'classic content without tags splits on blank lines' );
Liberonda_Translate_Test::same( array(), S::extract( '<p>123 €</p><p>https://example.com</p><p>[form id="1"]</p>' ), 'numbers, URLs and shortcodes are skipped' );
$json = wp_json_encode( array( array( 'id' => 'a1', 'elType' => 'widget', 'settings' => array( 'title' => 'Big "title"', 'align' => 'center', 'editor' => '<p>One</p><p>Two</p>' ) ) ) );
Liberonda_Translate_Test::same( array( 'Big "title"', 'One', 'Two' ), array_values( S::extract( $json, true ) ), 'page builder JSON' );
$long = str_repeat( '<!-- wp:paragraph --><p>Lorem ipsum dolor sit amet <em>consectetur</em> é.</p><!-- /wp:paragraph -->', 5000 ) . '<p>' . str_repeat( 'long text ', 60000 ) . '</p>';
$t    = microtime( true );
Liberonda_Translate_Test::same( 2, count( S::extract( $long ) ), 'one megabyte of content does not hit PCRE limits' );
Liberonda_Translate_Test::ok( microtime( true ) - $t < 2, 'and is fast' );
Liberonda_Translate_Test::ok( Machine::is_faithful( 'Hi <a href="x">%s</a>', 'Ciao <a href="x">%s</a>' ), 'faithful translation accepted' );
Liberonda_Translate_Test::ok( ! Machine::is_faithful( 'Hi <a href="x">%s</a>', 'Ciao %s' ), 'lost tag rejected' );
Liberonda_Translate_Test::same( array( array( 'Hi', 'my', '' ), array( 'Post', 'my', 'noun' ), array( '%d item', 'my', '' ), array( '%d items', 'my', '' ) ), Liberonda\Translate\Strings::parse_php( '<?php __( "Hi", "my" ); _x( \'Post\', \'noun\', \'my\' ); _n( "%d item", "%d items", count( $a, 1 ), "my" ); __( $v, "my" ); __( "x" . "y", "my" );' ), 'gettext calls are found' );
