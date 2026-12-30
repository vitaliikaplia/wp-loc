<?php
/**
 * Rows of ACF repeaters and flexible content reach the translations (Memo #21, issues/acf).
 * ACF replaces the rows with their number before acf/update_value reaches WP-LOC, and up to 1.13.5
 * that number was copied: every save of the source deleted the rows of its translations and left
 * the row count behind.
 * Run on a site with at least two active languages, ACF Pro and no persistent object cache:
 * wp eval-file wp-content/plugins/wp-loc/tests/acf-rows.php
 * Every write happens inside a transaction that is rolled back; HTTP is blocked.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit; }
if ( ! class_exists( 'WP_LOC' ) ) { WP_CLI::error( 'Active WP LOC is required.' ); }
if ( ! class_exists( 'acf_field_repeater' ) ) { WP_CLI::error( 'Active ACF Pro is required.' ); }
if ( wp_using_ext_object_cache() ) { WP_CLI::error( 'Run on a site without a persistent object cache.' ); }

global $wpdb;
add_filter( 'pre_http_request', static function () { return new WP_Error( 'blocked', 'Check blocked HTTP.' ); }, PHP_INT_MAX );
$assertions = 0;
$failures = [];
$check = static function ( $condition, $message ) use ( &$assertions, &$failures ) {
	$assertions++;
	if ( ! $condition ) { $failures[] = $message; WP_CLI::warning( 'FAIL: ' . $message ); }
};

$db = WP_LOC::instance()->db;
$default = WP_LOC_Languages::get_default_language();
$other = current( array_diff( array_keys( WP_LOC_Languages::get_active_languages() ), [ $default ] ) ) ?: null;
if ( ! $other ) { WP_CLI::error( 'A second active language is required.' ); }
$admins = get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] );
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

$text = static fn( string $key, string $name ) => [ 'key' => "field_wploc_rows_{$key}", 'name' => $name, 'label' => $name, 'type' => 'text' ];
$repeater = static fn( string $key, string $mode, array $extra = [] ) => $extra + [
	'key' => "field_wploc_rows_{$key}", 'name' => "wploc_rows_{$key}", 'label' => $key, 'type' => 'repeater', 'translation_mode' => $mode,
	'sub_fields' => [ $text( "{$key}_text", 'text' ) ],
];
$fields = [
	$repeater( 'shared', 'shared' ),
	$repeater( 'none', 'none' ),
	$repeater( 'once', 'copy_once' ),
	$repeater( 'own', 'translatable' ),
	$repeater( 'paged', 'shared', [ 'pagination' => 1, 'rows_per_page' => 2 ] ),
	$repeater( 'outer', 'shared', [ 'sub_fields' => [
		$text( 'outer_text', 'text' ),
		$repeater( 'inner', 'shared', [ 'name' => 'inner' ] ),
		[ 'key' => 'field_wploc_rows_outer_post', 'name' => 'post', 'label' => 'post', 'type' => 'post_object', 'post_type' => [ 'post' ], 'return_format' => 'id' ],
	] ] ),
	[ 'key' => 'field_wploc_rows_group', 'name' => 'wploc_rows_group', 'label' => 'group', 'type' => 'group', 'translation_mode' => 'shared', 'sub_fields' => [
		$text( 'group_text', 'text' ),
		$repeater( 'group_rep', 'shared', [ 'name' => 'rep' ] ),
	] ],
	[ 'key' => 'field_wploc_rows_flex', 'name' => 'wploc_rows_flex', 'label' => 'flex', 'type' => 'flexible_content', 'translation_mode' => 'shared', 'layouts' => [
		[ 'key' => 'layout_wploc_rows_a', 'name' => 'a', 'label' => 'A', 'sub_fields' => [ $text( 'flex_a', 'text' ) ] ],
		[ 'key' => 'layout_wploc_rows_b', 'name' => 'b', 'label' => 'B', 'sub_fields' => [ $text( 'flex_b', 'title' ) ] ],
	] ],
];
acf_add_local_field_group( [
	'key' => 'group_wploc_rows', 'title' => 'WP-LOC rows', 'fields' => $fields,
	'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ] ], [ [ 'param' => 'taxonomy', 'operator' => '==', 'value' => 'category' ] ] ],
] );
$key = static fn( string $name ) => "field_wploc_rows_{$name}";
$rows = static function ( string $name, array $texts ) use ( $key ) {
	$rows = [];
	foreach ( $texts as $i => $value ) { $rows[ "row-{$i}" ] = [ $key( "{$name}_text" ) => $value ]; }
	return $rows;
};
// What the editing form does: slashed values in $_POST['acf'], saved by acf_save_post().
$save = static function ( $acf_id, array $values ) {
	$_POST['acf'] = wp_slash( $values );
	acf_save_post( $acf_id );
	unset( $_POST['acf'] );
	wp_cache_flush();
	acf_get_store( 'values' )->reset();
};
$typed = 'Path C:\dir, "quotes" and \u003cb\u003e';

$wpdb->query( 'START TRANSACTION' );

try {
	WP_LOC_Routing::switch_language( $default );
	update_option( WP_LOC_Admin_Settings::AUTO_CREATE_POST_TRANSLATIONS_OPTION_KEY, false );
	update_option( WP_LOC_Admin_Settings::AUTO_CREATE_TERM_TRANSLATIONS_OPTION_KEY, false );
	update_option( 'wp_loc_acf_mirror_unconfigured_fields', true );

	$make_pair = static function ( string $title ) use ( $db, $other, $check ) {
		$source = (int) wp_insert_post( [ 'post_title' => $title, 'post_status' => 'publish', 'post_type' => 'post' ] );
		( new WP_LOC_CLI_Backfill() )->create_translations( [], [ 'include' => (string) $source, 'lang' => $other, 'status' => 'publish' ] );
		$copy = (int) $db->get_element_translation( $source, 'post_post', $other );
		$check( $copy && $copy !== $source, "{$title}: the pair exists" );
		return [ $source, $copy ];
	};
	[ $source, $copy ] = $make_pair( 'WP-LOC rows' );
	[ $related, $related_copy ] = $make_pair( 'WP-LOC rows related' );

	$raw = static fn( int $id, string $name ) => get_post_meta( $id, $name, true );
	$texts = static function ( int $id, string $name ) use ( $raw ) {
		$texts = [];
		for ( $i = 0, $count = (int) $raw( $id, $name ); $i < $count; $i++ ) { $texts[] = metadata_exists( 'post', $id, "{$name}_{$i}_text" ) ? $raw( $id, "{$name}_{$i}_text" ) : null; }
		return $texts;
	};
	$is = static function ( $actual, $expected, string $message ) use ( $check ) {
		$check( $actual === $expected, $message . ': ' . wp_json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	};

	WP_CLI::log( 'first save of the source' );
	$save( $source, [
		$key( 'shared' ) => $rows( 'shared', [ $typed, 'two', 'three' ] ),
		$key( 'none' )   => $rows( 'none', [ 'one', 'two' ] ),
		$key( 'once' )   => $rows( 'once', [ 'one', 'two' ] ),
		$key( 'own' )    => $rows( 'own', [ 'one', 'two' ] ),
		$key( 'paged' )  => [ 'a1' => [ $key( 'paged_text' ) => '1' ], 'a2' => [ $key( 'paged_text' ) => '2' ], 'a3' => [ $key( 'paged_text' ) => '3' ] ],
		$key( 'outer' )  => [
			'row-0' => [ $key( 'outer_text' ) => 'outer 0', $key( 'inner' ) => $rows( 'inner', [ 'in 0', 'in 1' ] ), $key( 'outer_post' ) => (string) $related ],
			'row-1' => [ $key( 'outer_text' ) => 'outer 1', $key( 'inner' ) => $rows( 'inner', [ 'in 2' ] ), $key( 'outer_post' ) => '' ],
		],
		$key( 'group' )  => [ $key( 'group_text' ) => $typed, $key( 'group_rep' ) => $rows( 'group_rep', [ $typed, 'g two' ] ) ],
		$key( 'flex' )   => [ 'row-0' => [ 'acf_fc_layout' => 'a', $key( 'flex_a' ) => $typed ], 'row-1' => [ 'acf_fc_layout' => 'b', $key( 'flex_b' ) => 'title' ] ],
	] );
	$is( $texts( $source, 'wploc_rows_shared' ), [ $typed, 'two', 'three' ], 'The source stores its rows as typed' );
	$is( $texts( $copy, 'wploc_rows_shared' ), [ $typed, 'two', 'three' ], 'shared repeater: the rows reach the translation as typed' );
	$is( $raw( $copy, '_wploc_rows_shared_0_text' ), $key( 'shared_text' ), 'shared repeater: the sub field keeps its reference' );
	$is( $texts( $copy, 'wploc_rows_none' ), [ 'one', 'two' ], 'unconfigured repeater: the rows are mirrored' );
	$is( get_field( 'wploc_rows_none', $copy ), [ [ 'text' => 'one' ], [ 'text' => 'two' ] ], 'unconfigured repeater: get_field() on the translation shows the rows' );
	$is( $texts( $copy, 'wploc_rows_once' ), [ 'one', 'two' ], 'copy_once repeater: an empty translation gets the rows' );
	$is( get_field( 'wploc_rows_once', $copy ), [ [ 'text' => 'one' ], [ 'text' => 'two' ] ], 'copy_once repeater: get_field() on the translation shows the rows' );
	$check( ! metadata_exists( 'post', $copy, 'wploc_rows_own' ), 'translatable repeater: nothing is copied' );
	$is( $texts( $copy, 'wploc_rows_paged' ), [ '1', '2', '3' ], 'paginated repeater: the rows reach the translation' );
	$is( [ $raw( $copy, 'wploc_rows_outer_0_text' ), $raw( $copy, 'wploc_rows_outer_1_text' ) ], [ 'outer 0', 'outer 1' ], 'nested repeater: the outer rows reach the translation' );
	$is( [ $texts( $copy, 'wploc_rows_outer_0_inner' ), $texts( $copy, 'wploc_rows_outer_1_inner' ) ], [ [ 'in 0', 'in 1' ], [ 'in 2' ] ], 'nested repeater: the inner rows reach the translation' );
	$is( (int) $raw( $copy, 'wploc_rows_outer_0_post' ), $related_copy, 'nested repeater: a related post is mapped to the language of the translation' );
	$check( ! metadata_exists( 'post', $copy, 'inner' ) && ! metadata_exists( 'post', $copy, 'rep' ), 'A nested container leaves no value under its bare name' );
	$is( $raw( $copy, 'wploc_rows_group_text' ), $typed, 'group: the text keeps its backslashes' );
	$is( $texts( $copy, 'wploc_rows_group_rep' ), [ $typed, 'g two' ], 'group: the rows of a repeater inside reach the translation' );
	$is( $raw( $copy, 'wploc_rows_flex' ), [ 'a', 'b' ], 'flexible content: the layouts reach the translation' );
	$is( [ $raw( $copy, 'wploc_rows_flex_0_text' ), $raw( $copy, 'wploc_rows_flex_1_title' ) ], [ $typed, 'title' ], 'flexible content: the rows reach the translation' );

	WP_CLI::log( 'the translation and then the source are edited' );
	$save( $copy, [ $key( 'once' ) => $rows( 'once', [ 'translated' ] ), $key( 'own' ) => $rows( 'own', [ 'translated' ] ), $key( 'shared' ) => '' ] );
	$is( $texts( $copy, 'wploc_rows_shared' ), [ $typed, 'two', 'three' ], 'shared repeater: a save of the translation does not touch the rows' );
	$is( $texts( $source, 'wploc_rows_shared' ), [ $typed, 'two', 'three' ], 'shared repeater: a save of the translation does not touch the source' );
	$save( $source, [
		$key( 'shared' ) => $rows( 'shared', [ 'only' ] ),
		$key( 'none' )   => '',
		$key( 'once' )   => $rows( 'once', [ 'changed' ] ),
		$key( 'own' )    => $rows( 'own', [ 'changed' ] ),
		// Only the changed rows of a paginated repeater are submitted.
		$key( 'paged' )  => [ 'row-1' => [ $key( 'paged_text' ) => '2 changed', 'acf_changed' => '1' ], 'row-2' => [ 'acf_deleted' => '1' ] ],
		$key( 'flex' )   => [ 'row-1' => [ 'acf_fc_layout' => 'b', $key( 'flex_b' ) => 'title' ] ],
	] );
	$is( $texts( $copy, 'wploc_rows_shared' ), [ 'only' ], 'shared repeater: removed rows leave the translation' );
	$check( ! metadata_exists( 'post', $copy, 'wploc_rows_shared_1_text' ) && ! metadata_exists( 'post', $copy, 'wploc_rows_shared_2_text' ), 'shared repeater: no orphan rows stay in the translation' );
	$is( $texts( $copy, 'wploc_rows_none' ), [], 'unconfigured repeater: emptied with the source' );
	$is( $texts( $copy, 'wploc_rows_once' ), [ 'translated' ], 'copy_once repeater: the rows of the translation stay' );
	$is( $texts( $copy, 'wploc_rows_own' ), [ 'translated' ], 'translatable repeater: the rows of the translation stay' );
	$is( $texts( $source, 'wploc_rows_paged' ), [ '1', '2 changed' ], 'paginated repeater: the source keeps the rows that were not submitted' );
	$is( $texts( $copy, 'wploc_rows_paged' ), [ '1', '2 changed' ], 'paginated repeater: the translation has the same rows, none twice' );
	$is( [ $raw( $copy, 'wploc_rows_flex' ), $raw( $copy, 'wploc_rows_flex_0_title' ) ], [ [ 'b' ], 'title' ], 'flexible content: a removed layout leaves the translation' );

	WP_CLI::log( 'disabled and renamed layouts' );
	$save( $source, [ $key( 'flex' ) => [
		'row-0' => [ 'acf_fc_layout' => 'a', 'acf_fc_layout_disabled' => '1', $key( 'flex_a' ) => 'hidden' ],
		'row-1' => [ 'acf_fc_layout' => 'a', 'acf_fc_layout_custom_label' => 'Label', $key( 'flex_a' ) => 'shown' ],
	] ] );
	$is( [ $raw( $copy, 'wploc_rows_flex_0_text' ), $raw( $copy, 'wploc_rows_flex_1_text' ) ], [ 'hidden', 'shown' ], 'flexible content: a disabled layout keeps its place in the translation' );
	$is( $raw( $copy, '_wploc_rows_flex_layout_meta' ), $raw( $source, '_wploc_rows_flex_layout_meta' ), 'flexible content: disabled and renamed layouts are the same in the translation' );

	WP_CLI::log( 'copying of unconfigured fields switched off' );
	update_option( 'wp_loc_acf_mirror_unconfigured_fields', false );
	$save( $copy, [ $key( 'none' ) => $rows( 'none', [ 'own row' ] ) ] );
	$save( $source, [ $key( 'none' ) => $rows( 'none', [ 'source row' ] ) ] );
	$is( $texts( $copy, 'wploc_rows_none' ), [ 'own row' ], 'unconfigured repeater: the translation keeps its rows' );
	update_option( 'wp_loc_acf_mirror_unconfigured_fields', true );

	WP_CLI::log( 'terms' );
	$term = wp_insert_term( 'WP-LOC rows ' . wp_generate_password( 6, false ), 'category' );
	$term_id = (int) ( $term['term_id'] ?? 0 );
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $die = static fn() => static function () { throw new RuntimeException( 'wp_die' ); } );
	$_POST = $_REQUEST = [ 'nonce' => wp_create_nonce( 'wp_loc_ajax' ), 'term_id' => (string) $term_id, 'taxonomy' => 'category', 'lang' => $other ];
	ob_start();
	try { WP_LOC::instance()->terms->ajax_create_term_translation(); } catch ( RuntimeException $e ) {}
	ob_end_clean();
	$_POST = $_REQUEST = [];
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $die );
	$term_copy = (int) WP_LOC_Terms::get_term_translation( $term_id, 'category', $other );
	$check( $term_copy && $term_copy !== $term_id, 'The term pair exists' );
	foreach ( [ [ $typed, 'two' ], [ 'only' ] ] as $expected ) {
		$save( "term_{$term_id}", [ $key( 'shared' ) => $rows( 'shared', $expected ), $key( 'none' ) => $rows( 'none', $expected ) ] );
		foreach ( [ 'shared', 'none' ] as $mode ) {
			$found = [];
			for ( $i = 0; $i < 3; $i++ ) { if ( metadata_exists( 'term', $term_copy, "wploc_rows_{$mode}_{$i}_text" ) ) { $found[] = get_term_meta( $term_copy, "wploc_rows_{$mode}_{$i}_text", true ); } }
			$is( $found, $expected, "{$mode} repeater of a term: the rows reach the translation" );
			$is( (int) get_term_meta( $term_copy, "wploc_rows_{$mode}", true ), count( $expected ), "{$mode} repeater of a term: the row count matches" );
		}
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
}

if ( $failures ) {
	WP_CLI::error( count( $failures ) . ' of ' . $assertions . ' checks failed.' );
}
WP_CLI::success( $assertions . ' checks passed.' );
