<?php
/**
 * Backslashes survive every copy WP-LOC makes (Memo #21: the create-translations report of
 * 2026-12-07). wp_insert_post(), add_post_meta(), wp_insert_term() and the other WordPress writers
 * expect slashed input and unslash it, so a value read from the database and passed on as it is
 * loses its backslashes: in the JSON of an ACF block "\u003cstrong\u003e" became "u003cstrong
 * u003e" and the HTML in the block's fields broke.
 * Run on a site with at least two active languages, ACF Pro and no persistent object cache:
 * wp eval-file wp-content/plugins/wp-loc/tests/slashes.php
 * Every write happens inside a transaction that is rolled back; HTTP is blocked.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit; }
if ( ! class_exists( 'WP_LOC' ) ) { WP_CLI::error( 'Active WP LOC is required.' ); }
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

// What ACF itself stores for a block whose field holds HTML, and other text with backslashes.
$content = <<<'HTML'
<!-- wp:acf/wploc-slashes {"name":"acf/wploc-slashes","data":{"text":"\u003cstrong\u003eBold\u003c/strong\u003e and \u0022quotes\u0022","_text":"field_wploc_slashes_text"},"mode":"preview"} /-->

<!-- wp:paragraph -->
<p>A path C:\Users\demo and a \backslash</p>
<!-- /wp:paragraph -->
HTML;
$title = 'Title with a \ backslash';
$excerpt = 'Excerpt \n stays literal';
$json_meta = '{"html":"\u003cem\u003eitalic\u003c/em\u003e","path":"C:\\\\dir"}';
$array_meta = [ 'pattern' => '/^\d+\.\d+$/', 'nested' => [ 'html' => '\u003cb\u003e' ] ];

$wpdb->query( 'START TRANSACTION' );

try {
	WP_LOC_Routing::switch_language( $default );
	$make_source = static function () use ( $content, $title, $excerpt, $json_meta, $array_meta ) {
		$id = (int) wp_insert_post( wp_slash( [ 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => $excerpt, 'post_status' => 'publish', 'post_type' => 'post' ] ) );
		update_post_meta( $id, '_wploc_slashes_json', wp_slash( $json_meta ) );
		update_post_meta( $id, '_wploc_slashes_array', wp_slash( $array_meta ) );
		return $id;
	};
	$copy_matches = static function ( int $copy_id, string $label ) use ( $check, $content, $title, $excerpt, $json_meta, $array_meta ) {
		$copy = get_post( $copy_id );
		$check( $copy instanceof WP_Post, "{$label}: the copy exists" );
		if ( ! $copy instanceof WP_Post ) { return; }
		$check( $copy->post_content === $content, "{$label}: the block JSON and the text keep their backslashes" );
		$blocks = parse_blocks( $copy->post_content );
		$check( ( $blocks[0]['attrs']['data']['text'] ?? '' ) === '<strong>Bold</strong> and "quotes"', "{$label}: the block field decodes to its HTML" );
		$check( $copy->post_title === $title, "{$label}: the title keeps its backslash" );
		$check( $copy->post_excerpt === $excerpt, "{$label}: the excerpt keeps its backslash" );
		$check( get_post_meta( $copy_id, '_wploc_slashes_json', true ) === $json_meta, "{$label}: JSON meta is copied byte for byte" );
		$check( get_post_meta( $copy_id, '_wploc_slashes_array', true ) === $array_meta, "{$label}: array meta is copied byte for byte" );
	};

	$source = $make_source();
	$check( get_post( $source )->post_content === $content, 'The source fixture is stored as written' );

	WP_CLI::log( 'wp wp-loc create-translations' );
	( new WP_LOC_CLI_Backfill() )->create_translations( [], [ 'include' => (string) $source, 'lang' => $other, 'status' => 'publish' ] );
	$copy = (int) $db->get_element_translation( $source, 'post_post', $other );
	$copy_matches( $copy, 'create-translations' );

	// Runs an admin AJAX handler: wp_send_json_*() ends in wp_die(), turned here into an exception.
	$ajax = static function ( callable $handler, array $request ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die = static fn() => static function () { throw new RuntimeException( 'wp_die' ); } );
		$_POST = $_REQUEST = $request + [ 'nonce' => wp_create_nonce( 'wp_loc_ajax' ) ];
		ob_start();
		try { $handler(); } catch ( RuntimeException $e ) {} finally {
			ob_end_clean();
			$_POST = $_REQUEST = [];
			remove_filter( 'wp_die_ajax_handler', $die );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
	};

	WP_CLI::log( 'the "+" button (admin AJAX)' );
	$source_ajax = $make_source();
	// The admin module is built only in wp-admin; the handler needs none of its state.
	$admin = WP_LOC::instance()->admin ?: ( new ReflectionClass( 'WP_LOC_Admin' ) )->newInstanceWithoutConstructor();
	$ajax( [ $admin, 'ajax_create_translation' ], [ 'post_id' => (string) $source_ajax, 'lang' => $other ] );
	$copy_matches( (int) $db->get_element_translation( $source_ajax, 'post_post', $other ), '"+" button' );

	WP_CLI::log( 'term copies' );
	$term_name = 'Term \ with a backslash';
	$term_description = '<p>Description C:\dir and \"escaped quotes\"</p>';
	$make_term = static function ( string $suffix ) use ( $term_name, $term_description ) {
		$term = wp_insert_term( wp_slash( $term_name . $suffix ), 'category', [ 'description' => wp_slash( $term_description ) ] );
		return is_wp_error( $term ) ? [] : $term;
	};
	$term_copy_matches = static function ( array $term, string $suffix, string $label ) use ( $check, $other ) {
		$check( $term !== [], "{$label}: the source term was created" );
		$created = $term ? (int) WP_LOC_Terms::get_term_translation( (int) $term['term_id'], 'category', $other ) : 0;
		$copy = $created ? WP_LOC_Terms::without_language_filter( fn() => get_term( $created, 'category' ) ) : null;
		$check( $copy instanceof WP_Term, "{$label}: the term copy exists" );
		if ( ! $copy instanceof WP_Term ) { return; }
		// Compared with the source as stored: core filters the description (kses) on the way in.
		$source = get_term( (int) $term['term_id'], 'category' );
		$check( str_contains( $source->name, chr( 92 ) ) && str_contains( $source->description, chr( 92 ) ), "{$label}: the source keeps its backslashes" );
		$check( str_starts_with( $copy->name, $source->name ), "{$label}: the name keeps its backslash: {$copy->name}" );
		$check( $copy->description === $source->description, "{$label}: the description keeps its backslashes: {$copy->description}" );
	};
	// Adding a term on the taxonomy screen (action add-tag) makes its copies.
	update_option( WP_LOC_Admin_Settings::AUTO_CREATE_TERM_TRANSLATIONS_OPTION_KEY, true );
	$method_before = $_SERVER['REQUEST_METHOD'] ?? null;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = $_REQUEST = [ 'action' => 'add-tag' ];
	$term = $make_term( ' A' );
	$_POST = $_REQUEST = [];
	$_SERVER['REQUEST_METHOD'] = $method_before;
	$term_copy_matches( $term, ' A', 'term added on its screen' );
	// The "+" next to a term.
	$term = $make_term( ' B' );
	$ajax( [ WP_LOC::instance()->terms, 'ajax_create_term_translation' ], [ 'term_id' => (string) ( $term['term_id'] ?? 0 ), 'taxonomy' => 'category', 'lang' => $other ] );
	$term_copy_matches( $term, ' B', 'term "+" button' );

	WP_CLI::log( 'attachment copies' );
	$media = WP_LOC::instance()->media;
	// Copies are made on add_attachment; to have an alt to copy, insert first and make them after.
	remove_action( 'add_attachment', [ $media, 'handle_new_attachment' ] );
	$attachment = (int) wp_insert_attachment( wp_slash( [ 'post_title' => 'Image \ title', 'post_excerpt' => 'Caption C:\dir', 'post_content' => '', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ] ), 'wploc-slashes.jpg' );
	update_post_meta( $attachment, '_wp_attachment_image_alt', wp_slash( 'Alt \ text' ) );
	$media->handle_new_attachment( $attachment );
	add_action( 'add_attachment', [ $media, 'handle_new_attachment' ] );
	$dup = get_post( (int) $db->get_element_translation( $attachment, 'post_attachment', $other ) );
	$check( $dup instanceof WP_Post && $dup->ID !== $attachment, 'The attachment got its language copy' );
	if ( $dup instanceof WP_Post ) {
		$check( $dup->post_title === 'Image \ title' && $dup->post_excerpt === 'Caption C:\dir', 'The attachment copy keeps the backslashes in its title and caption' );
		$check( get_post_meta( $dup->ID, '_wp_attachment_image_alt', true ) === 'Alt \ text', 'The attachment copy keeps the backslash in its alt' );
	}

	WP_CLI::log( 'translatable repeater on a language options page (ACF form save)' );
	if ( function_exists( 'acf_add_local_field_group' ) ) {
		$page = array_key_first( (array) acf_get_options_pages() ) ?: 'wploc-test';
		acf_add_local_field_group( [
			'key'      => 'group_wploc_slashes_options',
			'title'    => 'WP-LOC slashes options',
			'fields'   => [
				[ 'key' => 'field_wploc_sl_text', 'name' => 'wploc_sl_text', 'label' => 'T', 'type' => 'text', 'translation_mode' => 'translatable' ],
				[ 'key' => 'field_wploc_sl_rep', 'name' => 'wploc_sl_rep', 'label' => 'R', 'type' => 'repeater', 'translation_mode' => 'translatable', 'sub_fields' => [
					[ 'key' => 'field_wploc_sl_rep_text', 'name' => 'wploc_sl_rep_text', 'label' => 'RT', 'type' => 'text', 'translation_mode' => 'translatable' ],
				] ],
			],
			'location' => [ [ [ 'param' => 'options_page', 'operator' => '==', 'value' => $page ] ] ],
		] );
		$typed = 'He said "hi" \ ok';
		// A form submission reaches acf_update_value() slashed ($_POST['acf']).
		acf_update_value( wp_slash( $typed ), 'options_' . $other, acf_get_field( 'field_wploc_sl_text' ) );
		acf_update_value( wp_slash( [ 'row-0' => [ 'field_wploc_sl_rep_text' => $typed ] ] ), 'options_' . $other, acf_get_field( 'field_wploc_sl_rep' ) );
		$check( get_option( 'options_' . $other . '_wploc_sl_text' ) === $typed, 'A plain text field (ACF\'s own write) is stored as typed: ' . var_export( get_option( 'options_' . $other . '_wploc_sl_text' ), true ) );
		$check( get_option( 'options_' . $other . '_wploc_sl_rep_0_wploc_sl_rep_text' ) === $typed, 'A repeater sub field (WP-LOC\'s write) is stored as typed: ' . var_export( get_option( 'options_' . $other . '_wploc_sl_rep_0_wploc_sl_rep_text' ), true ) );
	} else {
		WP_CLI::log( '  ACF is not active here, skipped' );
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
}

if ( $failures ) {
	WP_CLI::error( count( $failures ) . ' of ' . $assertions . ' checks failed.' );
}
WP_CLI::success( $assertions . ' checks passed.' );
