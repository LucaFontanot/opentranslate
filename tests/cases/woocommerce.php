<?php
// phpcs:ignoreFile -- Test code.
use Liberonda\Translate\Plugin;
if ( ! class_exists( 'WooCommerce' ) ) { WP_CLI::log( 'woocommerce    skipped, the plugin is not active' ); return; }
( static function () { // Own scope: the runner uses short variable names too.
$v = Plugin::versions();
$B = get_option( 'home' );
global $wpdb;

// Emails sent by the web server and by this process are written to a file.
$mu  = WPMU_PLUGIN_DIR . '/lbt-test-mail.php';
$box = WP_CONTENT_DIR . '/lbt-test-mail.jsonl';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $mu, '<?php add_filter( "pre_wp_mail", function ( $x, $a ) { file_put_contents( WP_CONTENT_DIR . "/lbt-test-mail.jsonl", wp_json_encode( $a ) . "\n", FILE_APPEND ); return true; }, 10, 2 ); add_filter( "wc_session_use_secure_cookie", "__return_false" );' );
if ( ! has_filter( 'pre_wp_mail' ) ) { require $mu; }
$mails = static function ( $to ) use ( $box ) {
	$out = array();
	foreach ( file_exists( $box ) ? file( $box ) : array() as $line ) { $m = json_decode( $line, true ); if ( $to === $m['to'] ) { $out[] = $m; } }
	return $out;
};
$row = static function ( $id ) use ( $wpdb ) { return $wpdb->get_row( $wpdb->prepare( "SELECT post_title, post_content, post_excerpt, post_name FROM $wpdb->posts WHERE ID=%d", $id ), ARRAY_A ); };

// Shop setup.
WC_Install::create_pages();
foreach ( array( 'woocommerce_coming_soon' => 'no', 'woocommerce_enable_guest_checkout' => 'yes', 'woocommerce_manage_stock' => 'yes', 'woocommerce_default_country' => 'IT', 'woocommerce_email_footer_text' => 'Thank you, friend', 'woocommerce_new_order_settings' => array( 'enabled' => 'yes', 'recipient' => 'shop@example.test' ), 'woocommerce_customer_processing_order_settings' => array( 'enabled' => 'yes', 'subject' => 'We got order {order_number}', 'heading' => 'Hooray' ), 'woocommerce_cod_settings' => array( 'enabled' => 'yes', 'title' => 'Pay at the door', 'description' => 'Give cash to the courier', 'instructions' => 'Have exact change ready' ) ) as $k => $x ) { update_option( $k, $x ); }
WC()->payment_gateways()->init(); // Loaded before the settings above were written.
foreach ( WC_Shipping_Zones::get_zones() as $z ) { ( new WC_Shipping_Zone( $z['id'] ) )->delete(); }
$zone = new WC_Shipping_Zone(); $zone->set_zone_name( 'All' ); $zone->save();
$inst = $zone->add_shipping_method( 'flat_rate' );
update_option( "woocommerce_flat_rate_{$inst}_settings", array( 'title' => 'By van', 'tax_status' => 'none', 'cost' => '5' ) );
$pages = array();
foreach ( array( 'shop' => array( 'Negozio', 'negozio' ), 'cart' => array( 'Carrello', 'carrello' ), 'checkout' => array( 'Cassa', 'cassa' ), 'myaccount' => array( 'Il mio account', 'mio-account' ) ) as $k => $x ) {
	$pages[ $k ] = wc_get_page_id( $k );
	$v->save( 'post', $pages[ $k ], 'it', array( 'title' => $x[0], 'slug' => $x[1], 'status' => 'publish' ) );
}
if ( ! taxonomy_exists( 'pa_lbtcolor' ) ) {
	if ( ! wc_attribute_taxonomy_id_by_name( 'lbtcolor' ) ) { wc_create_attribute( array( 'name' => 'Color', 'slug' => 'lbtcolor' ) ); }
	register_taxonomy( 'pa_lbtcolor', array( 'product' ), array( 'public' => false ) );
}
$term = static function ( $name, $tax, $it ) use ( $v ) {
	$t  = get_term_by( 'slug', sanitize_title( "lbt $name" ), $tax );
	$id = $t ? $t->term_id : wp_insert_term( $name, $tax, array( 'slug' => sanitize_title( "lbt $name" ) ) )['term_id'];
	$v->save( 'term', $id, 'it', array( 'title' => $it, 'slug' => sanitize_title( $it ), 'status' => 'publish' ) );
	return $id;
};
$red  = $term( 'Red', 'pa_lbtcolor', 'Rosso' );
$cat  = $term( 'Shirts', 'product_cat', 'Magliette' );
$tag  = $term( 'Summer', 'product_tag', 'Estate' );
$u    = uniqid();
$p    = new WC_Product_Simple();
$p->set_props( array( 'name' => 'Blue mug', 'slug' => "blue-mug-$u", 'description' => 'Mug long text', 'short_description' => 'Mug short text', 'regular_price' => '10', 'purchase_note' => 'Wash by hand', 'category_ids' => array( $cat ), 'tag_ids' => array( $tag ), 'manage_stock' => true, 'stock_quantity' => 50 ) );
$mug = $p->save();
$v->save( 'post', $mug, 'it', array( 'title' => 'Tazza blu', 'content' => 'Testo lungo tazza', 'excerpt' => 'Testo breve tazza', 'slug' => "tazza-blu-$u", 'status' => 'publish' ) );
$v->set_meta( 'post', $mug, 'it', '_purchase_note', 'Lavare a mano' );
$p  = new WC_Product_Variable();
$a1 = new WC_Product_Attribute(); $a1->set_id( wc_attribute_taxonomy_id_by_name( 'pa_lbtcolor' ) ); $a1->set_name( 'pa_lbtcolor' ); $a1->set_options( array( $red ) ); $a1->set_visible( true ); $a1->set_variation( true );
$a2 = new WC_Product_Attribute(); $a2->set_name( 'Fabric' ); $a2->set_options( array( 'Heavy cotton', 'Linen' ) ); $a2->set_visible( true ); $a2->set_variation( true );
$p->set_props( array( 'name' => 'Shirt', 'slug' => "shirt-$u", 'attributes' => array( $a1, $a2 ), 'category_ids' => array( $cat ) ) );
$shirt = $p->save();
$v->save( 'post', $shirt, 'it', array( 'title' => 'Camicia', 'slug' => "camicia-$u", 'status' => 'publish' ) );
$p = new WC_Product_Variation();
$p->set_props( array( 'parent_id' => $shirt, 'attributes' => array( 'pa_lbtcolor' => 'lbt-red', 'fabric' => 'Linen' ), 'regular_price' => '20', 'description' => 'Cut for summer days', 'manage_stock' => true, 'stock_quantity' => 9 ) );
$var = $p->save();
$plain = new WC_Product_Simple(); $plain->set_props( array( 'name' => 'Plain spoon', 'regular_price' => '1', 'slug' => "spoon-$u" ) ); $plain = $plain->save();
WC_Product_Variable::sync( $shirt );

// Shop strings.
$s = Plugin::get( 'strings' );
Liberonda_Translate_Test::ok( isset( $s->sources()['shop'] ), 'shop texts can be scanned' );
$s->scan( 'shop' );
$texts = array( 'Color' => 'Colore', 'Fabric' => 'Tessuto', 'Heavy cotton' => 'Cotone pesante', 'Linen' => 'Lino', 'Cut for summer days' => 'Taglio estivo', 'Pay at the door' => 'Paga alla porta', 'Give cash to the courier' => 'Contanti al corriere', 'Have exact change ready' => 'Prepara gli spiccioli', 'By van' => 'Col furgone', 'Thank you, friend' => 'Grazie, amico', 'We got order {order_number}' => 'Abbiamo ricevuto ordine {order_number}', 'Hooray' => 'Evviva' );
foreach ( $texts as $en => $it ) {
	$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE domain = %s AND original = %s', Liberonda\Translate\Install::table( 'strings' ), 'shop', $en ) );
	Liberonda_Translate_Test::ok( $id, "scan finds: $en" );
	$s->translate( (int) $id, 'it', $it );
}
flush_rewrite_rules( false );
wp_cache_flush_runtime();
$before = array( $row( $mug ), $row( $shirt ), $row( $var ) );

// Product pages.
$r = Liberonda_Translate_Test::get( "/it/product/tazza-blu-$u/" );
Liberonda_Translate_Test::same( 200, $r->code, 'translated product URL' );
foreach ( array( 'Tazza blu', 'Testo lungo tazza', 'Testo breve tazza', 'Magliette', 'Estate' ) as $x ) { Liberonda_Translate_Test::has( $x, $r->body, "product page: $x" ); }
foreach ( array( 'Blue mug', 'Mug long text', 'Mug short text', '>Shirts<', '>Summer<' ) as $x ) { Liberonda_Translate_Test::lacks( $x, $r->body, "product page without: $x" ); }
Liberonda_Translate_Test::has( $B . '/it/negozio/', $r->body, 'links to the shop keep the language' );
$r = Liberonda_Translate_Test::get( "/it/product/camicia-$u/" );
foreach ( array( 'Camicia', 'Colore', 'Tessuto', '>Rosso<', '>Lino<', 'value="Linen"', 'Cotone pesante' ) as $x ) { Liberonda_Translate_Test::has( $x, $r->body, "variable product: $x" ); }
Liberonda_Translate_Test::has( 'Taglio estivo', $r->body, 'variation description' );
Liberonda_Translate_Test::lacks( 'Cut for summer', $r->body, 'no original variation description' );
$r = Liberonda_Translate_Test::get( "/product/shirt-$u/" );
Liberonda_Translate_Test::has( 'Cut for summer', $r->body, 'original variation description in the default language' );
Liberonda_Translate_Test::lacks( 'Rosso', $r->body, 'no translated attribute in the default language' );

// WooCommerce keeps terms and widgets in the object cache, which is persistent on many sites.
$in    = static function ( $lang, $f ) { return Plugin::languages()->in( $lang, $f ); };
$names = static function () use ( $shirt ) { return array( wc_get_product_terms( $shirt, 'pa_lbtcolor' )[0]->name, wc_get_product_terms( $shirt, 'pa_lbtcolor', array( 'fields' => 'names' ) )[0] ); };
$subs  = static function () { return wp_list_pluck( woocommerce_get_product_subcategories( 0 ), 'name' ); };
clean_post_cache( $shirt );
Liberonda_Translate_Test::same( array( array( 'Rosso', 'Rosso' ), array( 'Red', 'Red' ), array( 'Rosso', 'Rosso' ) ), array( $in( 'it', $names ), $in( 'en', $names ), $in( 'it', $names ) ), 'terms in the cache do not cross languages' );
Liberonda_Translate_Test::ok( in_array( 'Magliette', $in( 'it', $subs ), true ) && in_array( 'Shirts', $in( 'en', $subs ), true ) && in_array( 'Magliette', $in( 'it', $subs ), true ), 'subcategories do not either' );
$widget = static function () { ob_start(); $w = new WC_Widget_Products(); $w->widget_id = 'woocommerce_products-7'; $w->widget( array( 'widget_id' => 'woocommerce_products-7', 'before_widget' => '', 'after_widget' => '', 'before_title' => '', 'after_title' => '' ), array( 'number' => 9, 'show' => '', 'orderby' => 'date', 'order' => 'desc', 'hide_free' => 0, 'show_hidden' => 0, 'title' => 'x' ) ); return ob_get_clean(); };
( new WC_Widget_Products() )->flush_widget_cache();
Liberonda_Translate_Test::has( 'Tazza blu', $in( 'it', $widget ), 'product widget in Italian' );
Liberonda_Translate_Test::has( 'Blue mug', $in( 'en', $widget ), 'product widget in the default language' );
Liberonda_Translate_Test::has( 'Tazza blu', $in( 'it', $widget ), 'and in Italian again' );

// Lists.
$r = Liberonda_Translate_Test::get( '/it/negozio/' );
Liberonda_Translate_Test::same( 200, $r->code, 'translated shop URL' );
Liberonda_Translate_Test::has( 'Tazza blu', $r->body, 'shop lists translated names' );
Liberonda_Translate_Test::lacks( 'Blue mug', $r->body, 'shop without original names' );
Liberonda_Translate_Test::has( 'hreflang="en" href="' . $B . '/shop/"', $r->body, 'shop hreflang en' );
Liberonda_Translate_Test::has( 'hreflang="it" href="' . $B . '/it/negozio/"', $r->body, 'shop hreflang it' );
$r = Liberonda_Translate_Test::get( '/it/product-category/magliette/' );
Liberonda_Translate_Test::same( 200, $r->code, 'translated category URL' );
Liberonda_Translate_Test::has( 'Camicia', $r->body, 'category lists translated names' );
// Rules regenerated by a visit in Italian must be those of the original.
delete_option( 'rewrite_rules' );
Liberonda_Translate_Test::get( '/it/negozio/' );
wp_cache_flush_runtime();
Liberonda_Translate_Test::ok( isset( get_option( 'rewrite_rules' )['shop/?$'] ), 'rewrite rules keep the original shop address' );
Liberonda_Translate_Test::same( 200, Liberonda_Translate_Test::get( '/shop/' )->code, 'original shop still works' );

// Cart through the Store API.
$call = static function ( $lang, $method, $path, $token = '', $body = null ) {
	$h = array( 'Content-Type' => 'application/json' );
	if ( $token ) { $h['Cart-Token'] = $token; }
	$r       = Liberonda_Translate_Test::get( $lang . '/wp-json/wc/store/v1' . $path, $h, array( 'method' => $method, 'body' => null === $body ? null : wp_json_encode( $body ) ) );
	$r->data = json_decode( $r->body, true );
	return $r;
};
$r     = $call( '/it', 'GET', '/cart' );
$token = $r->headers['cart-token'] ?? '';
Liberonda_Translate_Test::ok( $token, 'cart token' );
$call( '/it', 'POST', '/cart/add-item', $token, array( 'id' => $mug, 'quantity' => 1 ) );
$r = $call( '/it', 'POST', '/cart/add-item', $token, array( 'id' => $var, 'quantity' => 1, 'variation' => array( array( 'attribute' => 'pa_lbtcolor', 'value' => 'lbt-red' ), array( 'attribute' => 'Fabric', 'value' => 'Linen' ) ) ) );
$r = $call( '/it', 'GET', '/cart', $token );
Liberonda_Translate_Test::same( array( 'Tazza blu', 'Camicia' ), array_column( $r->data['items'] ?? array(), 'name' ), 'cart names' );
$x = wp_json_encode( $r->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
foreach ( array( 'Colore', 'Rosso', 'Tessuto', 'Lino', '/it/product/' ) as $t ) { Liberonda_Translate_Test::has( $t, $x, "cart: $t" ); }
$en = $call( '', 'GET', '/cart', $token );
Liberonda_Translate_Test::same( array( 'Blue mug', 'Shirt' ), array_column( $en->data['items'] ?? array(), 'name' ), 'same cart in the default language' );
Liberonda_Translate_Test::ok( ( $en->headers['cart-hash'] ?? 1 ) !== ( $r->headers['cart-hash'] ?? 1 ), 'cached carts are not shared by languages' );

// Order in Italian.
$address = array( 'first_name' => 'Anna', 'last_name' => 'Rossi', 'address_1' => 'Via Roma 1', 'city' => 'Roma', 'state' => 'RM', 'postcode' => '00100', 'country' => 'IT', 'email' => "anna-$u@example.test", 'phone' => '061234567' );
$r = $call( '/it', 'POST', '/cart/update-customer', $token, array( 'billing_address' => $address, 'shipping_address' => array_diff_key( $address, array( 'email' => 1 ) ) ) );
Liberonda_Translate_Test::has( 'Col furgone', $r->body, 'shipping method' );
@unlink( $box );
$r = $call( '/it', 'POST', '/checkout', $token, array( 'billing_address' => $address, 'shipping_address' => array_diff_key( $address, array( 'email' => 1 ) ), 'payment_method' => 'cod' ) );
Liberonda_Translate_Test::same( 200, $r->code, 'order placed: ' . substr( $r->body, 0, 200 ) );
Liberonda_Translate_Test::has( '/it/cassa/order-received/', $r->data['payment_result']['redirect_url'] ?? '', 'thank you page keeps the language' );
wp_cache_flush_runtime();
$order = wc_get_order( $r->data['order_id'] ?? 0 );
Liberonda_Translate_Test::same( 'it', $order ? $order->get_meta( '_liberonda_translate_lang' ) : '', 'language stored on the order' );
$names = array(); $raw = array();
foreach ( $order ? $order->get_items() : array() as $i ) { $names[] = $i->get_name(); $raw[] = $i->get_name( 'edit' ); }
Liberonda_Translate_Test::same( array( 'Blue mug', 'Shirt' ), array_map( static function ( $n ) { return strtok( $n, '-' ) === $n ? $n : trim( strtok( $n, '-' ) ); }, $names ), 'the shop reads the original names' );
Liberonda_Translate_Test::has( 'Tazza blu', implode( '|', $raw ), 'the item keeps what the customer saw' );
$path = wp_parse_url( $r->data['payment_result']['redirect_url'] ?? $B, PHP_URL_PATH ) . '?key=' . ( $order ? $order->get_order_key() : '' );
$r    = Liberonda_Translate_Test::get( $path );
foreach ( array( 'Tazza blu', 'Lavare a mano', 'Prepara gli spiccioli' ) as $x ) { Liberonda_Translate_Test::has( $x, $r->body, "thank you page: $x" ); }

$mine = $mails( "anna-$u@example.test" );
Liberonda_Translate_Test::same( 1, count( $mine ), 'one email to the customer' );
$mine = $mine[0] ?? array( 'subject' => '', 'message' => '' );
Liberonda_Translate_Test::same( 'Abbiamo ricevuto ordine ' . ( $order ? $order->get_id() : '' ), $mine['subject'], 'subject in Italian' );
foreach ( array( 'Evviva', 'Tazza blu', 'Camicia', 'Rosso', 'Prodotto', 'Paga alla porta', 'Prepara gli spiccioli', 'Grazie, amico', 'Lavare a mano' ) as $x ) { Liberonda_Translate_Test::has( $x, $mine['message'], "customer email: $x" ); }
foreach ( array( 'Blue mug', '>Product<', 'Thanks for', 'Thank you' ) as $x ) { Liberonda_Translate_Test::lacks( $x, $mine['message'], "customer email without: $x" ); }
$shop = $mails( 'shop@example.test' );
Liberonda_Translate_Test::same( 1, count( $shop ), 'one email to the shop' );
$shop = $shop[0] ?? array( 'subject' => '', 'message' => '' );
foreach ( array( 'Blue mug', 'Product', 'Thank you, friend', 'Congratulations' ) as $x ) { Liberonda_Translate_Test::has( $x, $shop['message'], "shop email: $x" ); }
foreach ( array( 'Tazza', 'Prodotto', 'Rosso', 'Complimenti' ) as $x ) { Liberonda_Translate_Test::lacks( $x, $shop['message'], "shop email without: $x" ); }

// The shop completes the order in the default language.
@unlink( $box );
if ( $order ) { $order->update_status( 'completed' ); }
$mine = $mails( "anna-$u@example.test" )[0] ?? array( 'subject' => '', 'message' => '' );
foreach ( array( 'Tazza blu', 'Prodotto', 'Grazie, amico' ) as $x ) { Liberonda_Translate_Test::has( $x, $mine['message'], "completed email: $x" ); }
Liberonda_Translate_Test::lacks( 'Thanks for', $mine['message'], 'completed email default text' );
Liberonda_Translate_Test::same( array( 'en', 'en_US', 'Product' ), array( Plugin::languages()->current(), determine_locale(), __( 'Product', 'woocommerce' ) ), 'the request goes back to its language' );

// Default language order.
$r     = $call( '', 'GET', '/cart' );
$token = $r->headers['cart-token'] ?? '';
$call( '', 'POST', '/cart/add-item', $token, array( 'id' => $mug, 'quantity' => 1 ) );
$address['email'] = "bob-$u@example.test";
$r = $call( '', 'POST', '/checkout', $token, array( 'billing_address' => $address, 'shipping_address' => array_diff_key( $address, array( 'email' => 1 ) ), 'payment_method' => 'cod' ) );
$o = wc_get_order( $r->data['order_id'] ?? 0 );
Liberonda_Translate_Test::same( '', $o ? $o->get_meta( '_liberonda_translate_lang' ) : null, 'no language stored for the default one' );
Liberonda_Translate_Test::has( 'We got order', $mails( "bob-$u@example.test" )[0]['subject'] ?? '', 'default language email' );

// Classic cart and checkout, with cookies.
$cp = Liberonda_Translate_Test::post( array( 'post_type' => 'page', 'post_title' => 'Classic', 'post_name' => "classic-$u", 'post_content' => '[woocommerce_cart][woocommerce_checkout]' ) );
$v->save( 'post', $cp, 'it', array( 'title' => 'Classico', 'slug' => "classico-$u", 'status' => 'publish' ) );
$jar = array();
$web = static function ( $path, $body = null ) use ( &$jar ) {
	$r = Liberonda_Translate_Test::get( $path, array( 'Cookie' => implode( '; ', array_map( static function ( $k, $x ) { return "$k=$x"; }, array_keys( $jar ), $jar ) ) ), array( 'method' => $body ? 'POST' : 'GET', 'body' => $body ) );
	foreach ( (array) ( $r->headers['set-cookie'] ?? array() ) as $c ) { list( $k, $x ) = explode( '=', strtok( $c, ';' ), 2 ); $jar[ $k ] = $x; }
	return $r;
};
$r = $web( '/it/?wc-ajax=add_to_cart', array( 'product_id' => $mug, 'quantity' => 1 ) );
Liberonda_Translate_Test::has( 'Tazza blu', $r->body, 'mini cart fragment in Italian' );
$r = $web( '/it/?wc-ajax=get_refreshed_fragments', array( 'time' => 1 ) );
Liberonda_Translate_Test::has( 'Tazza blu', $r->body, 'refreshed fragments in Italian' );
$r = $web( "/it/classico-$u/" );
foreach ( array( 'Tazza blu', 'Paga alla porta', 'Contanti al corriere' ) as $x ) { Liberonda_Translate_Test::has( $x, $r->body, "classic checkout: $x" ); }
preg_match( '/name="woocommerce-process-checkout-nonce" value="([^"]+)"/', $r->body, $m );
$post = array( 'woocommerce-process-checkout-nonce' => $m[1] ?? '', 'payment_method' => 'cod' );
foreach ( $address as $k => $x ) { $post[ "billing_$k" ] = $x; }
$post['billing_email'] = "carla-$u@example.test";
$r = json_decode( $web( '/it/?wc-ajax=checkout', $post )->body, true );
Liberonda_Translate_Test::same( 'success', $r['result'] ?? '', 'classic order placed ' . wp_strip_all_tags( $r['messages'] ?? '' ) );
$o = wc_get_order( $r['order_id'] ?? 0 );
Liberonda_Translate_Test::same( 'it', $o ? $o->get_meta( '_liberonda_translate_lang' ) : null, 'classic order language' );
Liberonda_Translate_Test::has( 'Abbiamo ricevuto', $mails( "carla-$u@example.test" )[0]['subject'] ?? '', 'classic order email' );

// Nothing above may have reached the originals, not even reads and stock changes in Italian.
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( $before, array( $row( $mug ), $row( $shirt ), $row( $var ) ), 'originals are untouched' );
Liberonda_Translate_Test::same( 'Wash by hand', get_post_meta( $mug, '_purchase_note', true ), 'original purchase note' );

// The product data box cannot be saved from a language.
if ( ! function_exists( 'wp_set_auth_cookie' ) ) { return; }
$exp  = time() + 600;
$sess = WP_Session_Tokens::get_instance( 1 )->create( $exp );
$jar  = array( 'wordpress_' . COOKIEHASH => rawurlencode( wp_generate_auth_cookie( 1, $exp, 'auth', $sess ) ), LOGGED_IN_COOKIE => rawurlencode( wp_generate_auth_cookie( 1, $exp, 'logged_in', $sess ) ) );
$r = $web( "/wp-admin/post.php?post=$mug&action=edit&liberonda_translate_lang=it" );
Liberonda_Translate_Test::has( 'Testo breve tazza', $r->body, 'product editor opens the version' );
Liberonda_Translate_Test::lacks( 'id="_regular_price"', $r->body, 'shared product data is not editable in a language' );
preg_match( '/id="_wpnonce" name="_wpnonce" value="([^"]+)"/', $r->body, $m );
preg_match( '/name="woocommerce_meta_nonce" value="([^"]+)"/', $r->body, $n );
$r = $web( '/wp-admin/post.php', array( 'action' => 'editpost', 'post_ID' => $mug, 'post_type' => 'product', 'liberonda_translate_lang' => 'it', '_wpnonce' => $m[1] ?? '', 'woocommerce_meta_nonce' => $n[1] ?? '', 'post_title' => 'Tazza nuova', 'content' => 'Lungo nuovo', 'excerpt' => 'Breve nuovo', 'post_status' => 'publish' ) );
Liberonda_Translate_Test::same( 302, $r->code, 'product saved in Italian' );
wp_cache_flush_runtime();
Liberonda_Translate_Test::same( $before[0], $row( $mug ), 'saving in Italian leaves the original' );
Liberonda_Translate_Test::same( array( 'Tazza nuova', 'Lungo nuovo', 'Breve nuovo' ), array( $v->get( 'post', $mug, 'it' )->title, $v->get( 'post', $mug, 'it' )->content, $v->get( 'post', $mug, 'it' )->excerpt ), 'version saved from the product editor' );
$p = wc_get_product( $mug );
Liberonda_Translate_Test::same( array( '10', 'Wash by hand' ), array( $p->get_regular_price(), $p->get_purchase_note() ), 'price and note survive' );

foreach ( array( $cp, $mug, $var, $shirt, $plain ) as $id ) { wp_delete_post( $id, true ); }
@unlink( $mu ); @unlink( $box );
} )();
