<?php
/**
 * Checks for content created and filled by code (Memo #21: 15479–15482, 15457): the language of a
 * post created in one wp_insert_post() call, terms of another language assigned by ID, the mode of
 * a field group whose database copy lags behind its local definition, the warning for
 * update_field() into options_{lang}, and the text direction of languages.
 * Run on a site with at least two active languages, ACF Pro and no persistent object cache:
 * wp eval-file wp-content/plugins/wp-loc/tests/content-language.php
 * Every write happens inside a transaction that is rolled back; HTTP is blocked.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit; }
if ( ! class_exists( 'WP_LOC' ) ) { WP_CLI::error( 'Active WP LOC is required.' ); }
if ( wp_using_ext_object_cache() ) { WP_CLI::error( 'Run on a site without a persistent object cache.' ); }

global $wpdb;
add_filter( 'pre_http_request', static function () { return new WP_Error( 'blocked', 'Check blocked HTTP.' ); }, PHP_INT_MAX );
$assertions = 0;
$check = static function ( $condition, $message ) use ( &$assertions ) {
	$assertions++;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
};

$db = WP_LOC::instance()->db;
$default = WP_LOC_Languages::get_default_language();
$other = current( array_diff( array_keys( WP_LOC_Languages::get_active_languages() ), [ $default ] ) ) ?: null;
if ( ! $other ) { WP_CLI::error( 'A second active language is required.' ); }
$code_other = WP_LOC_DB::to_db_language_code( $other );
$admins = get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] );
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

$wpdb->query( 'START TRANSACTION' );

try {
	WP_CLI::log( 'a post created in one wp_insert_post() call (15482)' );
	update_option( WP_LOC_Admin_Settings::AUTO_CREATE_POST_TRANSLATIONS_OPTION_KEY, true );
	WP_LOC_Routing::switch_language( $default );
	$post = (int) wp_insert_post( [ 'post_title' => 'WPLOC content-language default', 'post_status' => 'publish', 'post_type' => 'post' ] );
	$check( $db->get_element_language( $post, 'post_post' ) === $default, "It is registered in the context language ({$default})" );
	$check( ! metadata_exists( 'post', $post, '_wp_loc_is_new' ), 'The new-post marker is gone' );
	$group = $db->get_element_translations( (int) $db->get_trid( $post, 'post_post' ), 'post_post' );
	$check( count( $group ) === 1, 'No translation copies are made for a post created by code, even with auto-creation on' );

	WP_LOC_Routing::switch_language( $other );
	$post_other = (int) wp_insert_post( [ 'post_title' => 'WPLOC content-language other', 'post_status' => 'draft', 'post_type' => 'page' ] );
	$check( $db->get_element_language( $post_other, 'post_page' ) === $other, "After wpml_switch_language it is registered in {$other}" );
	WP_LOC_Routing::switch_language( $default );

	$relabel = (int) wp_insert_post( [ 'post_title' => 'WPLOC content-language relabel', 'post_status' => 'publish', 'post_type' => 'post' ] );
	$db->set_element_language( $relabel, 'post_post', $other );
	$check( $db->get_element_language( $relabel, 'post_post' ) === $other, 'Code that sets the language right after the insert relabels the post' );

	$draft = (int) wp_insert_post( [ 'post_title' => 'WPLOC content-language auto-draft', 'post_status' => 'auto-draft', 'post_type' => 'post' ] );
	$check( $db->get_element_language( $draft, 'post_post' ) === null && metadata_exists( 'post', $draft, '_wp_loc_is_new' ), 'An auto-draft (post-new.php) waits for its first save' );
	wp_update_post( [ 'ID' => $draft, 'post_status' => 'draft', 'post_title' => 'WPLOC content-language saved draft' ] );
	$check( $db->get_element_language( $draft, 'post_post' ) === $default, 'Its first save registers it, as in the editor' );
	$group = $db->get_element_translations( (int) $db->get_trid( $draft, 'post_post' ), 'post_post' );
	$check( count( $group ) === count( WP_LOC_Languages::get_active_languages() ), 'The editor flow still creates the translation copies when auto-creation is on' );

	WP_CLI::log( 'terms of another language assigned by ID (15481)' );
	$term = wp_insert_term( 'WPLOC content-language term ' . $other, 'category' );
	$check( ! is_wp_error( $term ), 'A category was created' );
	$db->set_element_language( (int) $term['term_taxonomy_id'], 'tax_category', $other );
	clean_term_cache( (int) $term['term_id'], 'category' );
	$target = (int) wp_insert_post( [ 'post_title' => 'WPLOC content-language terms', 'post_status' => 'publish', 'post_type' => 'post' ] );
	$db->set_element_language( $target, 'post_post', $other );
	$assigned = wp_set_post_categories( $target, [ (int) $term['term_id'] ] );
	$raw = WP_LOC_Terms::without_language_filter( fn() => wp_get_object_terms( $target, 'category', [ 'fields' => 'ids' ] ) );
	$check( is_array( $assigned ) && in_array( (int) $term['term_id'], array_map( 'intval', $raw ), true ), "A {$other} category is assigned to a {$other} post from the {$default} context" );
	$check( (bool) term_exists( (int) $term['term_id'], 'category' ), 'term_exists() finds a term ID of another language' );
	$check( term_exists( 'WPLOC content-language term ' . $other, 'category' ) === null, 'term_exists() by name stays scoped to the context language' );

	WP_CLI::log( 'field group mode from local JSON when the database copy has none (15479)' );
	if ( function_exists( 'acf_add_local_field_group' ) ) {
		acf_add_local_field_group( [
			'key'                    => 'group_wploc_content_language',
			'title'                  => 'WP-LOC content language',
			'acfml_field_group_mode' => 'localization',
			'fields'                 => [ [ 'key' => 'field_wploc_cl_text', 'name' => 'wploc_cl_text', 'label' => 'T', 'type' => 'text' ] ],
			'location'               => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ] ] ],
		] );
		$acf = WP_LOC::instance()->acf;
		$group_mode = new ReflectionMethod( $acf, 'get_field_group_mode' );
		$group_mode->setAccessible( true );
		$database_copy = [ 'key' => 'group_wploc_content_language', 'ID' => 999999, 'title' => 'database copy without a mode' ];
		$check( $group_mode->invoke( $acf, $database_copy ) === 'localization', 'A database copy without a mode takes the mode of the local definition' );
		$check( $group_mode->invoke( $acf, [ 'key' => 'group_wploc_not_local', 'ID' => 999998 ] ) === 'advanced', 'A group that is not local still defaults to advanced' );
		$check( $group_mode->invoke( $acf, $database_copy + [ 'acfml_field_group_mode' => 'translation' ] ) === 'translation', 'A mode the group carries holds' );

		WP_CLI::log( 'update_field() into options_{lang} (15480)' );
		$page = array_key_first( (array) acf_get_options_pages() ) ?: 'wploc-test';
		acf_add_local_field_group( [
			'key'      => 'group_wploc_cl_options',
			'title'    => 'WP-LOC content language options',
			'fields'   => [
				[ 'key' => 'field_wploc_cl_none', 'name' => 'wploc_cl_none', 'label' => 'N', 'type' => 'text', 'translation_mode' => 'none' ],
				[ 'key' => 'field_wploc_cl_shared', 'name' => 'wploc_cl_shared', 'label' => 'S', 'type' => 'text', 'translation_mode' => 'shared' ],
				[ 'key' => 'field_wploc_cl_tr', 'name' => 'wploc_cl_tr', 'label' => 'T', 'type' => 'text', 'translation_mode' => 'translatable' ],
				[ 'key' => 'field_wploc_cl_form', 'name' => 'wploc_cl_form', 'label' => 'F', 'type' => 'text', 'translation_mode' => 'none' ],
			],
			'location' => [ [ [ 'param' => 'options_page', 'operator' => '==', 'value' => $page ] ] ],
		] );
		$notices = [];
		add_action( 'doing_it_wrong_run', static function ( $function, $message ) use ( &$notices ) { $notices[] = $function . ': ' . $message; }, 10, 2 );
		add_filter( 'doing_it_wrong_trigger_error', '__return_false' );
		update_field( 'field_wploc_cl_none', 'X', 'options_' . $other );
		update_field( 'field_wploc_cl_shared', 'X', 'options_' . $other );
		update_field( 'field_wploc_cl_tr', 'X', 'options_' . $other );
		$check( count( $notices ) === 2 && str_contains( $notices[0], 'wploc_cl_none' ) && str_contains( $notices[1], 'wploc_cl_shared' ), 'A none and a shared field written to options_' . $other . ' are reported, a translatable one is not: ' . implode( ' | ', $notices ) );
		update_field( 'field_wploc_cl_none', 'Y', 'options_' . $other );
		$check( count( $notices ) === 2, 'The same field is reported once per request' );
		$notices = [];
		add_action( 'acf/save_post', static function () use ( $other ) { update_field( 'field_wploc_cl_form', 'Z', 'options_' . $other ); }, 5 );
		do_action( 'acf/save_post', 'options_' . $other );
		$check( $notices === [], 'Saving the options page itself (acf/save_post) stays quiet' );
	} else {
		WP_CLI::log( '  ACF is not active here, skipped' );
	}

	WP_CLI::log( 'text direction (15457)' );
	foreach ( [ 'ar' => true, 'ar_EG' => true, 'he_IL' => true, 'fa_IR' => true, 'ckb' => true, 'ug_CN' => true, 'ur' => true, 'en_US' => false, 'uk' => false, 'pl_PL' => false ] as $locale => $rtl ) {
		$check( WP_LOC_Languages::is_rtl_locale( $locale ) === $rtl, "{$locale} is " . ( $rtl ? 'RTL' : 'LTR' ) );
	}
	add_filter( 'wp_loc_rtl_languages', static fn( $languages ) => array_merge( $languages, [ 'xx' ] ) );
	$check( WP_LOC_Languages::is_rtl_locale( 'xx_YY' ), 'The RTL list is filterable' );

	$frontend = WP_LOC::instance()->frontend;
	WP_LOC_Routing::switch_language( $default );
	$locale_default = str_replace( '_', '-', wp_loc_get_current_locale() );
	$out = $frontend->html_lang_attribute( 'lang="xx-XX" prefix="og: https://ogp.me/ns#"' );
	$check( $out === 'lang="' . $locale_default . '" prefix="og: https://ogp.me/ns#" dir="' . ( WP_LOC_Languages::is_rtl_locale( wp_loc_get_current_locale() ) ? 'rtl' : 'ltr' ) . '"', 'html attributes of other plugins are kept: ' . $out );
	$out = $frontend->html_lang_attribute( 'dir="rtl" lang="xx" xml:lang="xx"' );
	$check( substr_count( $out, 'dir=' ) === 1 && str_contains( $out, 'xml:lang="' . $locale_default . '"' ), 'dir is set once and xml:lang follows lang: ' . $out );

	WP_CLI::log( 'the login page (15491)' );
	$pagenow_before = $GLOBALS['pagenow'] ?? null;
	$GLOBALS['pagenow'] = 'wp-login.php';
	add_filter( 'determine_locale', $login_locale = static fn() => 'ar' );
	$out = $frontend->html_lang_attribute( 'lang="en-US"' );
	remove_filter( 'determine_locale', $login_locale );
	$GLOBALS['pagenow'] = $pagenow_before;
	$check( $out === 'lang="ar" dir="rtl"', 'The login page takes lang and dir from the language WordPress picked (wp_lang), not from the URL: ' . $out );
	$out = $frontend->html_lang_attribute( 'lang="xx"' );
	$check( str_starts_with( $out, 'lang="' . $locale_default . '"' ), 'Other pages keep the language of the URL: ' . $out );
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
}

WP_CLI::success( $assertions . ' checks passed.' );
