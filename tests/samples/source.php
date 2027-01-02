<?php
// phpcs:ignoreFile -- Test code.
/**
 * A small plugin whose objects are translated through Liberonda Translate. The tests load it themselves,
 * and as a must-use plugin for requests to the site. Everything is in the option "liberonda_translate_sample":
 * id => title, lang, texts (path => text, label, html), done (language => path => text, of).
 * The option "liberonda_translate_sample_fault" makes a callback fail: "items:throw", "texts:null", "save:error"...
 */

add_action( 'liberonda_translate_register_sources', static function () {
	$all   = static function () { return (array) get_option( 'liberonda_translate_sample', array() ); };
	$fault = static function ( $name ) {
		list( $where, $what ) = explode( ':', get_option( 'liberonda_translate_sample_fault', '' ) . ':' );
		if ( $where !== $name ) { return false; }
		if ( 'throw' === $what ) { throw new RuntimeException( "Broken $name <script>alert(1)</script>" ); }
		if ( 'type' === $what ) { strlen( array() ); }
		return $what;
	};
	$answers = array( 'null' => null, 'text' => 'nonsense', 'false' => false, 'rows' => array( 'items' => array( null, 'x', array(), array( 'id' => 'abc' ), array( 'id' => -4 ), array( 'id' => 7, 'title' => array( 'x' ), 'status' => 'odd', 'edit_url' => 'javascript:alert(1)' ) ), 'total' => 'many' ), 'error' => new WP_Error( 'sample_no', 'The sample says no.' ), 'one' => 1 );
	$state   = static function ( $row, $lang ) {
		$have = $row['done'][ $lang ] ?? array();
		$left = 0;
		foreach ( $row['texts'] as $path => $text ) { $left += ( $have[ $path ]['of'] ?? null ) === $text['text'] ? 0 : 1; }
		return ! $have ? 'missing' : ( $left ? 'pending' : ( $row['draft'] ?? false ? 'draft' : 'done' ) );
	};
	$with = static function ( $name, $callback ) use ( $fault, $answers ) {
		return static function ( ...$args ) use ( $name, $callback, $fault, $answers ) {
			$GLOBALS['liberonda_translate_sample_calls'][] = array( $name, $args );
			$what = $fault( $name );
			return $what ? $answers[ $what ] : $callback( ...$args );
		};
	};
	$args = array(
		'label'    => 'Samples',
		'singular' => 'Sample',
		'live'     => 'draft' !== get_option( 'liberonda_translate_sample_save' ),
		'items'    => $with( 'items', static function ( array $query ) use ( $all, $state ) {
			$list = $all();
			if ( $query['ids'] ) { $list = array_intersect_key( $list, array_flip( $query['ids'] ) ); }
			if ( '' !== $query['search'] ) { $list = array_filter( $list, static function ( $row ) use ( $query ) { return false !== stripos( $row['title'], $query['search'] ); } ); }
			$items = array();
			foreach ( array_slice( $list, ( $query['page'] - 1 ) * $query['per_page'], $query['per_page'], true ) as $id => $row ) {
				$status = array();
				foreach ( array( 'en', 'it', 'de' ) as $lang ) { if ( $lang !== $row['lang'] ) { $status[ $lang ] = $state( $row, $lang ); } }
				$items[] = array( 'id' => $id, 'title' => $row['title'], 'edit_url' => admin_url( "admin.php?page=sample&id=$id" ), 'language' => $row['lang'], 'status' => $status );
			}
			return array( 'items' => $items, 'total' => count( $list ) );
		} ),
		'texts'    => $with( 'texts', static function ( int $id ) use ( $all ) { return array_map( static function ( $t ) { if ( 'BROKEN BYTES' === ( $t['text'] ?? '' ) ) { $t['text'] = "\xff\xfe"; } return 'NO ARRAY' === ( $t['text'] ?? '' ) ? 'x' : $t; }, $all()[ $id ]['texts'] ?? array() ); } ),
		'language' => $with( 'language', static function ( int $id ) use ( $all ) { return $all()[ $id ]['lang'] ?? ''; } ),
		'get'      => $with( 'get', static function ( int $id, string $lang ) use ( $all ) {
			$row  = $all()[ $id ];
			$list = array();
			foreach ( $row['done'][ $lang ] ?? array() as $path => $text ) { $list[ $path ] = array( 'text' => $text['text'], 'pending' => $text['of'] !== ( $row['texts'][ $path ]['text'] ?? null ) ); }
			return $list;
		} ),
		'save'     => $with( 'save', static function ( int $id, string $lang, array $texts, array $sources ) use ( $all ) {
			$list = $all();
			$no   = array_filter( $texts, static function ( $text ) { return false !== strpos( $text, 'FORBIDDEN' ); } );
			if ( $no ) { return new WP_Error( 'sample_shape', 'Some texts are refused.', array( 'paths' => array_map( static function () { return 'The original has no <b>such</b> address.'; }, $no ) ) ); }
			$no = array_filter( $texts, static function ( $text ) { return false !== strpos( $text, 'LISTED' ); } );
			if ( $no ) { return new WP_Error( 'sample_list', 'Not this one.', array( 'paths' => array_keys( $no ) ) ); }
			foreach ( $texts as $path => $text ) {
				if ( ( $list[ $id ]['texts'][ $path ]['text'] ?? null ) !== $sources[ $path ] ) { return new WP_Error( 'sample_changed', 'Changed meanwhile.', array( 'status' => 409 ) ); }
				if ( '' === $text ) { unset( $list[ $id ]['done'][ $lang ][ $path ] ); } else { $list[ $id ]['done'][ $lang ][ $path ] = array( 'text' => $text, 'of' => $sources[ $path ] ); }
			}
			update_option( 'liberonda_translate_sample', $list, false );
			return true;
		} ),
		'can'      => $with( 'can', static function ( int $id ) use ( $all ) {
			$row = $all()[ $id ] ?? null;
			return $row && ( current_user_can( 'manage_options' ) || ( empty( $row['secret'] ) && current_user_can( 'liberonda_translate_translate' ) ) );
		} ),
	);
	$GLOBALS['liberonda_translate_sample_registered'] = array(
		'good'     => Liberonda\Translate\API::register_source( 'sample', $args ),
		'again'    => @Liberonda\Translate\API::register_source( 'sample', $args ),
		'post'     => @Liberonda\Translate\API::register_source( 'post', $args ),
		'page'     => @Liberonda\Translate\API::register_source( 'page', $args ),
		'long'     => @Liberonda\Translate\API::register_source( str_repeat( 'a', 21 ), $args ),
		'odd'      => @Liberonda\Translate\API::register_source( "Sam/ple\n", $args ),
		'no label' => @Liberonda\Translate\API::register_source( 'nolabel', array( 'label' => '<b></b>' ) + $args ),
		'no can'   => @Liberonda\Translate\API::register_source( 'nocan', array( 'can' => 'nothing_like_this' ) + $args ),
	);
} );
// What the tests break on purpose is not a problem of the plugin.
add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
add_filter( 'doing_it_wrong_trigger_error', '__return_false' );
