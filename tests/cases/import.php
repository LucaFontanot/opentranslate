<?php
// phpcs:ignoreFile -- Test code.
// Fixtures copy what each plugin stores: Polylang 3.9.3 and TranslatePress 3.4.5 as observed in a
// real installation, the earlier plugin from its own schema, WPML from its public documentation.
use OpenTranslate\Importer;
use OpenTranslate\Install;
use OpenTranslate\Languages;
use OpenTranslate\Plugin;
( static function () { // Keeps the variables of the runner safe.
global $wpdb;
$x     = $wpdb->prefix;
$v     = Plugin::versions();
$l     = Plugin::languages();
$saved = get_option( Languages::OPTION );
$drop  = static function () use ( $wpdb, $x ) {
	foreach ( $wpdb->get_col( "SHOW TABLES WHERE Tables_in_{$wpdb->dbname} REGEXP '^{$x}(wpot|icl|trp)_'" ) as $t ) { $wpdb->query( "DROP TABLE `$t`" ); }
	foreach ( array( 'polylang', 'icl_sitepress_settings', 'trp_settings' ) as $o ) { delete_option( $o ); }
	$wpdb->query( "DELETE t, tt FROM {$x}terms t JOIN {$x}term_taxonomy tt ON tt.term_id=t.term_id WHERE tt.taxonomy IN ('language','term_language','post_translations','term_translations')" );
	$wpdb->query( "DELETE r FROM {$x}term_relationships r LEFT JOIN {$x}term_taxonomy tt ON tt.term_taxonomy_id=r.term_taxonomy_id WHERE tt.term_id IS NULL" );
};
$reset = static function ( $locales = array( 'en_US' ) ) use ( $wpdb, $l, $drop ) {
	$drop();
	foreach ( get_posts( array( 'post_type' => array( 'post', 'page', 'wp_block' ), 'numberposts' => -1, 'post_status' => array( 'any', 'trash' ) ) ) as $p ) { wp_delete_post( $p->ID, true ); }
	foreach ( array( 'news', 'notizie', 'sola', 'offers' ) as $slug ) { $old = get_term_by( 'slug', $slug, 'category' ); $old && wp_delete_term( $old->term_id, 'category' ); }
	foreach ( Install::TABLES as $t ) { $wpdb->query( 'TRUNCATE ' . Install::table( $t ) ); }
	$l->save( array_map( array( Languages::class, 'from_locale' ), $locales ) );
	wp_cache_flush();
};
$run   = static function ( $key, $dry = false ) {
	$total = array( 'steps' => 0, 'notes' => array(), 'counts' => array() );
	$next  = 0;
	do {
		$s = Importer::run( $key, $next, $dry );
		if ( is_wp_error( $s ) ) { $total['notes'][] = $s->get_error_message(); break; }
		foreach ( $s['counts'] as $k => $n ) { $total['counts'][ $k ] = ( $total['counts'][ $k ] ?? 0 ) + $n; }
		$total['notes'] = array_merge( $total['notes'], $s['notes'] );
		$next           = $s['next'];
	} while ( ! $s['done'] && ++$total['steps'] < 500 );
	ksort( $total['counts'] );
	$total['notes'] = implode( "\n", $total['notes'] );
	wp_cache_flush();
	return $total;
};
$live  = static function () use ( $l ) { $l->save( array_map( static function ( $r ) { return array( 'live' => true ) + $r; }, array_values( $l->all() ) ) ); };
// Everything that belongs to WordPress or the other plugin.
$state = static function () use ( $wpdb, $x ) {
	$sum = array();
	foreach ( $wpdb->get_col( 'SHOW TABLES' ) as $t ) {
		if ( false === strpos( $t, 'opentranslate_' ) && "{$x}options" !== $t ) { $sum[ $t ] = $wpdb->get_row( "CHECKSUM TABLE `$t`", ARRAY_N )[1]; }
	}
	return $sum + array( 'o' => $wpdb->get_col( "SELECT MD5(option_value) FROM {$x}options WHERE option_name IN ('polylang','icl_sitepress_settings','trp_settings') ORDER BY option_name" ) );
};
$tr    = static function ( $lang ) use ( $wpdb ) {
	$list = array();
	foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT s.domain, s.context, s.original, t.translation FROM %i s JOIN %i t ON t.string_id=s.id WHERE t.lang=%s', Install::table( 'strings' ), Install::table( 'string_translations' ), $lang ) ) as $r ) { $list[ "$r->domain|$r->context|$r->original" ] = $r->translation; }
	ksort( $list );
	return $list;
};
$P     = static function ( $s ) { return "<!-- wp:paragraph -->\n<p>$s</p>\n<!-- /wp:paragraph -->"; };
$mk    = static function ( $type, $title, $slug, $content, $more = array() ) { return OT_Test::post( $more + array( 'post_type' => $type, 'post_title' => $title, 'post_name' => $slug, 'post_content' => $content ) ); };
$cat   = static function ( $name, $slug, $desc = '' ) { return wp_insert_term( $name, 'category', array( 'slug' => $slug, 'description' => $desc ) ); };

/* Polylang. */
$reset();
$pll = static function ( $name, $slug, $tax, $desc = '', $order = 0 ) use ( $wpdb, $x ) {
	$wpdb->insert( "{$x}terms", array( 'name' => $name, 'slug' => $slug, 'term_group' => $order ) );
	$id = $wpdb->insert_id;
	$wpdb->insert( "{$x}term_taxonomy", array( 'term_id' => $id, 'taxonomy' => $tax, 'description' => $desc ) );
	return array( $id, $wpdb->insert_id );
};
$lt = array();
foreach ( array( 'it' => 'it_IT', 'en' => 'en_US', 'de' => 'de_DE' ) as $code => $locale ) {
	$lt[ $code ]          = $pll( strtoupper( $code ), $code, 'language', serialize( array( 'locale' => $locale, 'rtl' => false, 'flag_code' => $code ) ) );
	$lt[ "t$code" ]       = $pll( strtoupper( $code ), "pll_$code", 'term_language' );
}
$group = static function ( $kind, array $ids ) use ( $wpdb, $x, $pll, $lt ) {
	$t = count( $ids ) > 1 ? $pll( uniqid( 'pll_' ), uniqid( 'pll_' ), $kind . '_translations', serialize( $ids ) )[1] : 0;
	foreach ( $ids as $code => $id ) {
		$wpdb->insert( "{$x}term_relationships", array( 'object_id' => $id, 'term_taxonomy_id' => $lt[ ( 'term' === $kind ? 't' : '' ) . $code ][1] ) );
		if ( $t ) { $wpdb->insert( "{$x}term_relationships", array( 'object_id' => $id, 'term_taxonomy_id' => $t ) ); }
	}
};
update_option( 'polylang', array( 'default_lang' => 'en', 'force_lang' => 1, 'hide_default' => true, 'version' => '3.9.3' ) );
$c_en = $cat( 'News', 'news', 'All news' ); $c_it = $cat( 'Notizie', 'notizie', 'Tutte' ); $c_only = $cat( 'Sola', 'sola' );
$group( 'term', array( 'en' => $c_en['term_id'], 'it' => $c_it['term_id'] ) );
$group( 'term', array( 'it' => $c_only['term_id'] ) );
$pat   = $mk( 'wp_block', 'Pattern', 'pattern', $P( 'Pattern english' ) ); $pat_it = $mk( 'wp_block', 'Schema', 'schema', $P( 'Pattern italiano' ) );
$group( 'post', array( 'en' => $pat, 'it' => $pat_it ) );
$about = $mk( 'page', 'About us', 'about-us', $P( 'Hello <strong>world</strong>' ) . $P( 'Second' ) ); $about_it = $mk( 'page', 'Chi siamo', 'chi-siamo', $P( 'Ciao <strong>mondo</strong>' ) . $P( 'Secondo \\ "x"' ) );
$about_de = $mk( 'page', 'Über uns', 'uber-uns', '<p>Ganz anders</p>', array( 'post_status' => 'draft' ) );
$group( 'post', array( 'de' => $about_de, 'en' => $about, 'it' => $about_it ) );
update_post_meta( $about, '_yoast_wpseo_title', 'SEO about' ); update_post_meta( $about_it, '_yoast_wpseo_title', 'SEO chi siamo' ); update_post_meta( $about_it, '_other', 'private' );
$team = $mk( 'page', 'Team', 'team', $P( 'Team text' ) . '<!-- wp:block {"ref":' . $pat . '} /-->', array( 'post_parent' => $about ) ); $team_it = $mk( 'page', 'Squadra', 'squadra', $P( 'Testo squadra' ) . '<!-- wp:block {"ref":' . $pat_it . '} /-->', array( 'post_parent' => $about_it ) );
$group( 'post', array( 'en' => $team, 'it' => $team_it ) );
$open = $mk( 'post', 'Open', 'open', 'Open body' ); $locked = $mk( 'post', 'Segreto', 'segreto', 'TESTO SEGRETO', array( 'post_password' => 'pw' ) );
$group( 'post', array( 'en' => $open, 'it' => $locked ) );
// The wanted slug belongs to a different English post: it must not be taken over.
$offer = $mk( 'post', 'Offer', 'offer', 'Offer body' ); $promo_it = $mk( 'page', 'Promo', 'promo', 'Corpo promo' ); $promo_en = $mk( 'post', 'Promo sale', 'promo', 'English promo' );
wp_update_post( array( 'ID' => $promo_it, 'post_type' => 'post' ) ); $wpdb->update( "{$x}posts", array( 'post_name' => 'promo' ), array( 'ID' => $promo_it ) ); $wpdb->update( "{$x}posts", array( 'post_name' => 'promo' ), array( 'ID' => $promo_en ) );
$group( 'post', array( 'en' => $offer, 'it' => $promo_it ) );
$o1 = $mk( 'post', 'Senza', 'senza', 'Solo it' ); $o2 = $mk( 'post', 'Ohne', 'ohne', 'Nur de' ); $o3 = $mk( 'post', 'Da solo', 'da-solo', 'Solo' );
$group( 'post', array( 'it' => $o1, 'de' => $o2 ) ); $group( 'post', array( 'it' => $o3 ) );
$bin = $mk( 'post', 'Binned', 'binned', 'x' ); $bin_it = $mk( 'post', 'Cestinato', 'cestinato', 'y' ); $group( 'post', array( 'en' => $bin, 'it' => $bin_it ) ); wp_trash_post( $bin_it );
$pll( 'evil', 'evil', 'post_translations', 'O:8:"stdClass":2:{s:2:"en";i:' . $about . ';s:2:"it";i:' . $o3 . ';}' );
$pll( 'broken', 'broken', 'post_translations', 'a:2:{s:2:"en";i' );
add_term_meta( $lt['it'][0], '_pll_strings_translations', array( array( get_option( 'blogname' ), 'Sito di prova' ), array( 'Somewhere', 'Da qualche parte' ) ) );
wp_cache_flush();
$before = $state();
OT_Test::ok( isset( Importer::available()['polylang'] ) && ! isset( Importer::available()['wpml'], Importer::available()['translatepress'], Importer::available()['legacy'] ), 'only the plugin with data is offered' );
$dry = $run( 'polylang', true );
OT_Test::same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Install::table( 'versions' ) ), 'dry run writes no version' );
OT_Test::same( array( 'en' ), array_keys( $l->all() ), 'dry run adds no language' );
$r = $run( 'polylang' );
OT_Test::same( $dry['counts'], $r['counts'], 'dry run announces what the import does' );
OT_Test::same( array( 'languages' => 2, 'no_original' => 4, 'posts' => 6, 'strings' => 1, 'strings_unplaced' => 1, 'terms' => 1 ), $r['counts'], 'polylang counts' );
OT_Test::same( array( 'en', 'it', 'de' ), array_keys( $l->all() ), 'default language first' );
OT_Test::same( array( 'en' ), array_keys( $l->live() ), 'new languages are hidden' );
OT_Test::has( "#$o1, #$o2", $r['notes'], 'posts without an original are listed' ); OT_Test::has( "#$o3", $r['notes'], 'also those in no group' ); OT_Test::has( "#{$c_only['term_id']}", $r['notes'], 'and terms' );
OT_Test::has( '6 separate posts', $r['notes'], 'old posts are announced, without the ones that must be kept' );
$row = $v->get( 'post', $about, 'it' );
OT_Test::same( array( 'Chi siamo', 'chi-siamo', 'publish', 'linked', '0', $P( 'Ciao <strong>mondo</strong>' ) . $P( 'Secondo \\ "x"' ) ), array( $row->title, $row->slug, $row->status, $row->mode, (string) $row->pending, $row->content ), 'post becomes a linked version with its exact slug and content' );
OT_Test::same( array( '_yoast_wpseo_title' => 'SEO chi siamo' ), $v->meta( 'post', $about, 'it' ), 'only translatable meta' );
$row = $v->get( 'post', $about, 'de' ); OT_Test::same( array( 'draft', 'free' ), array( $row->status, $row->mode ), 'draft with another layout stays a free draft' );
OT_Test::same( 'draft', $v->get( 'post', $open, 'it' )->status, 'password protected text does not become public' );
OT_Test::same( 'promo-2', $v->get( 'post', $offer, 'it' )->slug, 'a slug of an unrelated post is not taken' );
OT_Test::has( '{"ref":' . $pat . '}', $v->get( 'post', $team, 'it' )->content, 'patterns point to the original' );
OT_Test::same( null, $v->get( 'post', $bin, 'it' ), 'trash is ignored' );
$row = $v->get( 'term', $c_en['term_id'], 'it' ); OT_Test::same( array( 'Notizie', 'Tutte', 'notizie' ), array( $row->title, $row->content, $row->slug ), 'term' );
OT_Test::same( array( 'option||' . get_option( 'blogname' ) => 'Sito di prova' ), $tr( 'it' ), 'site title' );
OT_Test::same( $before, $state(), 'WordPress and Polylang data are untouched' );
$again = $run( 'polylang' );
OT_Test::same( array( 'no_original' => 4, 'skipped' => 8, 'strings_unplaced' => 1 ), $again['counts'], 'second run adds nothing' );
$v->delete( 'post', $team, 'it' ); $v->save( 'post', $about, 'it', array( 'title' => 'Mio' ) );
OT_Test::same( 1, $run( 'polylang' )['counts']['posts'] ?? 0, 'an interrupted import resumes' );
OT_Test::same( 'Mio', $v->get( 'post', $about, 'it' )->title, 'later work is kept' );
$v->save( 'post', $about, 'it', array( 'title' => 'Chi siamo' ) );
OT_Test::same( 'chi-siamo', $v->get( 'post', $about, 'it' )->slug, 'the slug survives later saves (needs Versions::save() to keep an unchanged slug)' );
$live();
$h = OT_Test::get( '/it/chi-siamo/' ); OT_Test::same( 200, $h->code, 'same address as in Polylang' ); OT_Test::has( 'Ciao', $h->body, 'translated content' ); OT_Test::has( 'hreflang="en" href="' . get_option( 'home' ) . '/about-us/"', $h->body, 'linked to its original' );
$h = OT_Test::get( '/it/chi-siamo/squadra/' ); OT_Test::has( 'Pattern italiano', $h->body, 'child page and synced pattern' );
OT_Test::same( 200, OT_Test::get( '/it/category/notizie/' )->code, 'category address' );
OT_Test::lacks( 'TESTO SEGRETO', OT_Test::get( '/it/open/' )->body, 'protected text is not served' );
foreach ( array( $about_it, $team_it ) as $id ) { wp_trash_post( $id ); }
OT_Test::has( 'Ciao', OT_Test::get( '/it/chi-siamo/' )->body, 'still served after the old posts are in the trash' );

// Paging: more groups than one step.
$many = array();
for ( $i = 0; $i < 55; $i++ ) { $many[ $i ] = $mk( 'post', "N$i", "n-$i", "Text $i" ); $group( 'post', array( 'en' => $many[ $i ], 'it' => $mk( 'post', "T$i", "t-$i", "Testo $i" ) ) ); }
wp_cache_flush();
$r = $run( 'polylang' ); OT_Test::same( 55, $r['counts']['posts'] ?? 0, 'every page of groups is read' ); OT_Test::same( 't-54', $v->get( 'post', $many[54], 'it' )->slug, 'last one' );

// Different default language.
$l->save( array( Languages::from_locale( 'it_IT' ), Languages::from_locale( 'en_US' ) ) );
$r = $run( 'polylang' ); OT_Test::same( array( 'errors' => 1 ), $r['counts'], 'refuses when the default languages differ' ); OT_Test::has( 'default language', $r['notes'], 'and says why' );

/* WPML, from the documented schema. */
$reset();
$wpdb->query( "CREATE TABLE {$x}icl_languages (id int NOT NULL AUTO_INCREMENT PRIMARY KEY, code varchar(7) NOT NULL, english_name varchar(128) NOT NULL, major tinyint NOT NULL DEFAULT 0, active tinyint NOT NULL, default_locale varchar(35), tag varchar(35), encode_url tinyint NOT NULL DEFAULT 0, UNIQUE KEY code (code))" );
$wpdb->query( "CREATE TABLE {$x}icl_languages_translations (id int NOT NULL AUTO_INCREMENT PRIMARY KEY, language_code varchar(7), display_language_code varchar(7), name varchar(255))" );
$wpdb->query( "CREATE TABLE {$x}icl_locale_map (code varchar(7), locale varchar(35))" );
$wpdb->query( "CREATE TABLE {$x}icl_translations (translation_id bigint NOT NULL AUTO_INCREMENT PRIMARY KEY, element_type varchar(60) NOT NULL DEFAULT 'post_post', element_id bigint DEFAULT NULL, trid bigint NOT NULL, language_code varchar(7) NOT NULL, source_language_code varchar(7), UNIQUE KEY el (element_type,element_id), UNIQUE KEY trid_lang (trid,language_code))" );
$wpdb->query( "CREATE TABLE {$x}icl_strings (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, language varchar(7) NOT NULL, context varchar(160) NOT NULL, name varchar(160) NOT NULL, value longtext NOT NULL, string_package_id bigint unsigned, type varchar(40) NOT NULL DEFAULT 'LINE', title varchar(160), status tinyint NOT NULL, gettext_context text NOT NULL, domain_name_context_md5 varchar(32) NOT NULL DEFAULT '')" );
$wpdb->query( "CREATE TABLE {$x}icl_string_translations (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, string_id bigint unsigned NOT NULL, language varchar(10) NOT NULL, status tinyint NOT NULL, value longtext, mo_string longtext, translator_id bigint unsigned)" );
$wpdb->query( "INSERT INTO {$x}icl_languages (code,english_name,active,default_locale) VALUES ('en','English',1,'en_US'),('fr','French',0,'fr_FR'),('it','Italian',1,'it_IT'),('pt-br','Portuguese, Brazil',1,'pt_BR')" );
$wpdb->query( "INSERT INTO {$x}icl_languages_translations (language_code,display_language_code,name) VALUES ('it','it','Italiano'),('it','en','Italian')" );
update_option( 'icl_sitepress_settings', array( 'default_language' => 'en', 'language_negotiation_type' => 1, 'urls' => array( 'directory_for_default_language' => 1 ), 'translation-management' => array( 'custom_fields_translation' => array( 'my_text' => 2, '_yoast_wpseo_title' => 2, '_sku' => 1 ) ) ) );
$icl = static function ( $type, array $ids ) use ( $wpdb, $x ) { static $t = 0; ++$t; foreach ( $ids as $c => $id ) { $wpdb->insert( "{$x}icl_translations", array( 'element_type' => $type, 'element_id' => $id, 'trid' => $t, 'language_code' => $c, 'source_language_code' => 'en' === $c ? null : 'en' ) ); } };
$c_en = $cat( 'News', 'news' ); $c_it = $cat( 'Notizie', 'notizie', 'Tutte' ); $icl( 'tax_category', array( 'en' => $c_en['term_taxonomy_id'], 'it' => $c_it['term_taxonomy_id'] ) );
$pg = $mk( 'page', 'About', 'about', $P( 'Hello' ) ); $pg_it = $mk( 'page', 'Info', 'info', $P( 'Ciao' ) ); $pg_br = $mk( 'page', 'Sobre', 'sobre', $P( 'Olá' ) ); $icl( 'post_page', array( 'en' => $pg, 'it' => $pg_it, 'pt-br' => $pg_br ) );
$alone = $mk( 'post', 'Sola', 'sola-it', 'x' ); $icl( 'post_post', array( 'it' => $alone ) );
$icl( 'post_attachment', array( 'en' => 999998, 'it' => 999999 ) );
$str = static function ( $domain, $name, $value, $it, $status = 10, $context = '', $package = null ) use ( $wpdb, $x ) {
	$wpdb->insert( "{$x}icl_strings", array( 'language' => 'en', 'context' => $domain, 'name' => $name, 'value' => $value, 'string_package_id' => $package, 'status' => $status, 'gettext_context' => $context ) );
	$wpdb->insert( "{$x}icl_string_translations", array( 'string_id' => $wpdb->insert_id, 'language' => 'it', 'status' => $status, 'value' => $it ) );
};
$str( 'woocommerce', md5( 'Cart' ), 'Cart', 'Carrello' ); $str( 'theme demo', 'demo: ' . md5( 'Read' ), 'Read', 'Leggi', 10, 'verb' ); $str( 'WP', 'Tagline', 'Just a tagline', 'Un motto' );
$str( 'Widgets', 'widget title - ' . md5( 'Recent' ), 'Recent', 'Recenti' ); $str( 'woocommerce', md5( 'Todo' ), 'Todo', 'Da fare', 0 ); $str( 'admin_texts_x', '[x]label', 'Label', 'Etichetta' ); $str( 'gutenberg-1', 'p1', 'Hello', 'Ciao', 10, '', 5 );
wp_cache_flush();
$before = $state(); $dry = $run( 'wpml', true ); $r = $run( 'wpml' );
OT_Test::same( $dry['counts'], $r['counts'], 'wpml dry run' );
OT_Test::same( array( 'languages' => 2, 'no_original' => 1, 'posts' => 2, 'strings' => 4, 'strings_unplaced' => 1, 'terms' => 1 ), $r['counts'], 'wpml counts' );
OT_Test::same( array( 'en', 'it', 'pt-br' ), array_keys( $l->all() ), 'active languages only' ); OT_Test::same( 'Italiano', $l->get( 'it' )['name'], 'native name' );
$row = $v->get( 'post', $pg, 'it' ); OT_Test::same( array( 'Info', 'info', 'linked' ), array( $row->title, $row->slug, $row->mode ), 'wpml page' ); OT_Test::same( 'sobre', $v->get( 'post', $pg, 'pt-br' )->slug, 'second language' );
OT_Test::same( 'notizie', $v->get( 'term', $c_en['term_id'], 'it' )->slug ?? '', 'wpml term, by term_taxonomy_id' );
OT_Test::same( array( 'demo|verb|Read' => 'Leggi', 'option||Just a tagline' => 'Un motto', 'widget||Recent' => 'Recenti', 'woocommerce||Cart' => 'Carrello' ), $tr( 'it' ), 'wpml strings' );
OT_Test::has( 'my_text', $r['notes'], 'custom fields to add are named' ); OT_Test::lacks( '_sku', $r['notes'], 'copied fields are not' ); OT_Test::has( 'prefix', $r['notes'], 'prefix of the default language is announced' ); OT_Test::has( "#$alone", $r['notes'], 'wpml post without original' );
OT_Test::same( $before, $state(), 'WPML data are untouched' );
OT_Test::same( array( 'no_original' => 1, 'skipped' => 7, 'strings_unplaced' => 1 ), $run( 'wpml' )['counts'], 'wpml second run adds nothing' );
$live(); OT_Test::has( 'Ciao', OT_Test::get( '/it/info/' )->body, 'wpml address' );

/* TranslatePress. */
$reset();
$wpdb->query( "CREATE TABLE {$x}trp_dictionary_en_us_it_it (id bigint AUTO_INCREMENT NOT NULL PRIMARY KEY, original longtext NOT NULL, translated longtext, status int DEFAULT 0, block_type int DEFAULT 0, original_id bigint, KEY index_name (original(100)))" );
$wpdb->query( "CREATE TABLE {$x}trp_gettext_it_it (id bigint AUTO_INCREMENT NOT NULL PRIMARY KEY, original longtext NOT NULL, translated longtext, domain longtext, status int, original_id bigint, plural_form int)" );
$wpdb->query( "CREATE TABLE {$x}trp_gettext_original_strings (id bigint AUTO_INCREMENT NOT NULL PRIMARY KEY, original text NOT NULL, domain text NOT NULL, context text, original_plural text)" );
$wpdb->query( "CREATE TABLE {$x}trp_slug_originals (id bigint AUTO_INCREMENT NOT NULL PRIMARY KEY, original varchar(255), type varchar(255))" );
$wpdb->query( "CREATE TABLE {$x}trp_slug_translations (id bigint AUTO_INCREMENT NOT NULL PRIMARY KEY, original_id bigint, translated varchar(255), language varchar(255), status int)" );
update_option( 'trp_settings', array( 'default-language' => 'en_US', 'translation-languages' => array( 'en_US', 'it_IT' ), 'publish-languages' => array( 'en_US', 'it_IT' ), 'url-slugs' => array( 'en_US' => 'en', 'it_IT' => 'it' ), 'add-subdirectory-to-default-language' => 'no' ) );
$dict = static function ( $o, $t, $status = 2, $block = 0 ) use ( $wpdb, $x ) { $wpdb->insert( "{$x}trp_dictionary_en_us_it_it", array( 'original' => $o, 'translated' => $t, 'status' => $status, 'block_type' => $block ) ); };
foreach ( array( 'our' => 'le nostre', 'nice' => 'belle', 'Read' => 'Leggi', 'now' => 'ora', 'Tom &#038; Jerry&#8217;s shop' => 'Il negozio di Tom &amp; Jerry', 'We don&#8217;t sell &#8220;fish&#8221; &amp; chips &#8212; really' => 'Non vendiamo pesce &amp; patatine', 'Half' => 'Mezzo', 'First line' => 'Prima riga', 'Second line' => 'Seconda riga', 'A big dog' => 'Un cane "grande"', 'Offers' => 'Offerte', 'Use &lt;b&gt; tags' => 'Usa i tag <b>' ) as $o => $t ) { $dict( $o, $t ); }
$dict( 'terms', 'condizioni automatiche', 1 ); $dict( 'terms', 'condizioni' ); $dict( 'known', '', 0 ); $dict( 'nice', 'macchina', 1 ); $dict( 'Classic', 'Classico', 1 );
$dict( 'Block <strong>merged</strong> text', 'Testo <strong>unito</strong>', 2, 1 ); $dict( 'Gone <b>x</b>', 'Andato', 2, 2 ); $dict( 'OUR', 'MAIUSCOLO' );
$shop = $mk( 'page', "Tom & Jerry's shop", 'shop-page', $P( "We don't sell \"fish\" &amp; chips -- really" ) . $P( 'Read <a href="/open/">our <em>nice</em> terms</a> now' ) . $P( 'Block <strong>merged</strong> text' ) . $P( 'Half <b>known</b>' ) . $P( 'Never translated' ) . $P( 'Use &lt;b&gt; tags' ) . '<!-- wp:image --><figure class="wp-block-image"><img src="/x.png" alt="A big dog"/></figure><!-- /wp:image -->' );
$old = $mk( 'post', 'Classic', 'classic', "First line\nSecond line" ); $none = $mk( 'post', 'Unknown', 'unknown', 'Nothing here' );
update_post_meta( $old, '_trp_automatically_translated_slug_it_IT', 'auto' ); update_post_meta( $old, '_trp_translated_slug_it_IT', 'classico-uno' );
$of = $cat( 'Offers', 'offers' );
$wpdb->query( "INSERT INTO {$x}trp_slug_originals (id,original,type) VALUES (1,'shop-page','post'),(2,'offers','term'),(3,'offers','post')" );
$wpdb->query( "INSERT INTO {$x}trp_slug_translations (original_id,translated,language,status) VALUES (1,'negozio','it_IT',2),(1,'laden','de_DE',2),(2,'offerte','it_IT',1),(3,'sbagliato','it_IT',2)" );
$wpdb->query( "INSERT INTO {$x}trp_gettext_original_strings (id,original,domain,context,original_plural) VALUES (1,'Search','default','trp_context',''),(2,'Search','default','submit button',''),(3,'%s item','shopx','trp_context','%s items'),(4,'File','shopx','trp_context',''),(5,'Bad','shopx','trp_context','')" );
$wpdb->query( "INSERT INTO {$x}trp_gettext_it_it (original,translated,domain,status,original_id,plural_form) VALUES ('Search','Trova','default',2,1,0),('Search','Cerca','default',1,2,0),('%s item','%s pezzo','shopx',2,3,0),('%s item','%s pezzi','shopx',2,3,1),('File','Da file','shopx',4,4,0),('Bad','Male %s','shopx',2,5,0)" );
wp_cache_flush();
$before = $state(); $r = $run( 'translatepress', true );
OT_Test::same( array( 2, 1, 0 ), array( $r['counts']['posts'] ?? 0, $r['counts']['terms'] ?? 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Install::table( 'versions' ) ) ), 'translatepress dry run' );
$r = $run( 'translatepress' );
OT_Test::same( array( 2, 1, 4, 1 ), array( $r['counts']['posts'] ?? 0, $r['counts']['terms'] ?? 0, $r['counts']['strings'] ?? 0, $r['counts']['strings_refused'] ?? 0 ), 'translatepress counts' );
$row = $v->get( 'post', $shop, 'it' );
OT_Test::same( array( 'linked', 'publish', 'negozio', '2' ), array( $row->mode, $row->status, $row->slug, (string) $row->pending ), 'linked version, two sentences pending' );
OT_Test::has( 'Non vendiamo pesce &amp; patatine', $row->content, 'typographic quotes and entities matched' );
OT_Test::has( 'Leggi <a href="/open/">le nostre <em>belle</em> condizioni</a> ora', $row->content, 'sentence rebuilt around its tags, human translation first, exact case' );
OT_Test::has( '<p>Testo <strong>unito</strong></p>', $row->content, 'merged block' );
OT_Test::has( '<p>Half <b>known</b></p>', $row->content, 'no half translated sentence' );
OT_Test::has( 'Usa i tag &lt;b&gt;', $row->content, 'escaped markup stays escaped' );
OT_Test::has( 'alt="Un cane &quot;grande&quot;"', $row->content, 'attribute' );
OT_Test::has( 'Tom &amp; Jerry', $row->title, 'title' );
$row = $v->get( 'post', $old, 'it' ); OT_Test::same( array( "Prima riga\nSeconda riga", 'classico-uno' ), array( $row->content, $row->slug ), 'classic content by line, slug from meta, manual first' );
OT_Test::same( null, $v->get( 'post', $none, 'it' ), 'no version when nothing matched' );
$row = $v->get( 'term', $of['term_id'], 'it' ); OT_Test::same( array( 'Offerte', 'offerte' ), array( $row->title, $row->slug ), 'translatepress term' );
OT_Test::same( array( 'default|submit button|Search' => 'Cerca', 'default||Search' => 'Trova', 'shopx||%s item' => '%s pezzo', 'shopx||%s items' => '%s pezzi' ), $tr( 'it' ), 'gettext, context and plural' );
OT_Test::same( $before, $state(), 'TranslatePress data are untouched' );
$r = $run( 'translatepress' ); OT_Test::same( array( 0, 0, 0, 7 ), array( $r['counts']['posts'] ?? 0, $r['counts']['terms'] ?? 0, $r['counts']['strings'] ?? 0, $r['counts']['skipped'] ), 'translatepress second run adds nothing' );
$live(); OT_Test::has( 'Non vendiamo', OT_Test::get( '/it/negozio/' )->body, 'translatepress address' );

/* Legacy. */
$reset();
$wpdb->query( "CREATE TABLE {$x}wpot_languages (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, code varchar(10) NOT NULL, locale varchar(15) NOT NULL, name varchar(60) NOT NULL, flag varchar(10) DEFAULT '', is_default tinyint NOT NULL DEFAULT 0, is_rtl tinyint NOT NULL DEFAULT 0, sort_order int NOT NULL DEFAULT 0, status enum('active','draft') NOT NULL DEFAULT 'active')" );
$wpdb->query( "CREATE TABLE {$x}wpot_content (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, object_id bigint unsigned NOT NULL, language_id int unsigned NOT NULL, title text, content longtext, excerpt text, updated_at datetime, updated_by bigint unsigned)" );
$wpdb->query( "CREATE TABLE {$x}wpot_slugs (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, object_id bigint unsigned NOT NULL, object_type varchar(20) NOT NULL DEFAULT 'post', language_id int unsigned NOT NULL, translated_slug varchar(200) NOT NULL)" );
$wpdb->query( "CREATE TABLE {$x}wpot_strings (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, original_hash char(32) NOT NULL, original_text longtext NOT NULL, context varchar(190) DEFAULT '', source_type enum('content','gettext','menu','widget','seo_meta','image_alt','slug','option') NOT NULL DEFAULT 'content', object_id bigint unsigned, domain varchar(60))" );
$wpdb->query( "CREATE TABLE {$x}wpot_translations (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, string_id bigint unsigned NOT NULL, language_id int unsigned NOT NULL, translated_text longtext, status enum('untranslated','draft','translated') NOT NULL DEFAULT 'untranslated')" );
$wpdb->query( "INSERT INTO {$x}wpot_languages (id,code,locale,name,is_default,sort_order) VALUES (3,'it','it_IT','Italiano',0,0),(7,'en','en_US','English',1,1)" );
$a = $mk( 'page', 'About', 'about', $P( 'Hello' ), array( 'post_excerpt' => 'Short' ) ); $b = $mk( 'post', 'Partial', 'partial', $P( 'Body' ) ); $s = $mk( 'post', 'Slug only', 'slug-only', 'Body' );
$wpdb->insert( "{$x}wpot_content", array( 'object_id' => $a, 'language_id' => 3, 'title' => 'Chi siamo', 'content' => $P( 'Ciao \\ "tu"' ), 'excerpt' => 'Corto' ) );
$wpdb->insert( "{$x}wpot_content", array( 'object_id' => $b, 'language_id' => 3, 'title' => 'Parziale', 'content' => null, 'excerpt' => null ) );
$wpdb->insert( "{$x}wpot_content", array( 'object_id' => 999999, 'language_id' => 3, 'title' => 'Orfano', 'content' => 'x' ) );
$t = $cat( 'News', 'news', 'All' );
$wpdb->query( "INSERT INTO {$x}wpot_slugs (object_id,object_type,language_id,translated_slug) VALUES ($a,'page',3,'chi-siamo'),($s,'post',3,'solo-slug'),({$t['term_id']},'term',3,'notizie')" );
$str = static function ( $type, $context, $text, $it, $object = null, $domain = null, $status = 'translated' ) use ( $wpdb, $x ) {
	$wpdb->insert( "{$x}wpot_strings", array( 'original_hash' => md5( $text . $context ), 'original_text' => $text, 'context' => $context, 'source_type' => $type, 'object_id' => $object, 'domain' => $domain ) );
	$wpdb->insert( "{$x}wpot_translations", array( 'string_id' => $wpdb->insert_id, 'language_id' => 3, 'translated_text' => $it, 'status' => $status ) );
};
$str( 'content', "term:{$t['term_id']}:name", 'News', 'Notizie', $t['term_id'] ); $str( 'content', "term:{$t['term_id']}:description", 'All', 'Tutte', $t['term_id'] );
$str( 'gettext', 'gettext:shopx', 'Cart', 'Carrello', null, 'shopx' ); $str( 'gettext', 'gettext:shopx:verb', 'Order', 'Ordina', null, 'shopx' ); $str( 'gettext', 'gettext:shopx:plural', '%s items', '%s pezzi', null, 'shopx' ); $str( 'gettext', 'gettext:shopx', 'Draft', 'Bozza', null, 'shopx', 'draft' );
$str( 'menu', 'menu:5:item:12:title', 'Contacts', 'Contatti', 12 ); $str( 'seo_meta', "post:$a:seo:yoast_title", 'SEO', 'SEO it', $a );
wp_cache_flush();
$before = $state(); $run( 'legacy', true ); $r = $run( 'legacy' );
OT_Test::same( array( 'languages' => 1, 'no_original' => 1, 'posts' => 3, 'seo' => 1, 'slug_only_drafts' => 1, 'strings' => 4, 'terms' => 1 ), $r['counts'], 'legacy counts' );
$row = $v->get( 'post', $a, 'it' ); OT_Test::same( array( 'Chi siamo', $P( 'Ciao \\ "tu"' ), 'Corto', 'chi-siamo', 'publish', 'linked' ), array( $row->title, $row->content, $row->excerpt, $row->slug, $row->status, $row->mode ), 'legacy version' );
$row = $v->get( 'post', $b, 'it' ); OT_Test::same( array( 'Parziale', 'linked', '1' ), array( $row->title, $row->mode, (string) $row->pending ), 'missing content follows the original and is pending' );
$row = $v->get( 'post', $s, 'it' ); OT_Test::same( array( 'solo-slug', 'draft' ), array( $row->slug, $row->status ), 'slug alone is kept as a draft' );
$row = $v->get( 'term', $t['term_id'], 'it' ); OT_Test::same( array( 'Notizie', 'Tutte', 'notizie' ), array( $row->title, $row->content, $row->slug ), 'legacy term' );
OT_Test::same( array( '_yoast_wpseo_title' => 'SEO it' ), $v->meta( 'post', $a, 'it' ), 'legacy SEO text' );
OT_Test::same( array( 'menu||Contacts' => 'Contatti', 'shopx|verb|Order' => 'Ordina', 'shopx||%s items' => '%s pezzi', 'shopx||Cart' => 'Carrello' ), $tr( 'it' ), 'legacy strings' );
OT_Test::same( $before, $state(), 'legacy data are untouched' );
$r = $run( 'legacy' ); OT_Test::same( array( 'no_original' => 1, 'skipped' => 8 ), $r['counts'], 'legacy second run adds nothing' );
$live(); OT_Test::has( 'Ciao', OT_Test::get( '/it/chi-siamo/' )->body, 'legacy address' );

$reset();
OT_Test::ok( is_wp_error( Importer::run( 'polylang', 0, false ) ), 'nothing to import' );
$l->save( $saved );
} )();
