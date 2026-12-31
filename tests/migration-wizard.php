<?php
/**
 * Checks that the migration wizard is offered only on a site that had WPML, and that every language
 * WP-LOC or WordPress offers with a country has a flag file. Run on a site without WPML traces:
 * wp eval-file wp-content/plugins/wp-loc/tests/migration-wizard.php
 *
 * Each trace is created, checked and removed again; the wizard status is put back at the end.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit; }
if ( ! class_exists( 'WP_LOC_DB_Optimization_Wizard' ) ) { WP_CLI::error( 'Active WP LOC is required.' ); }
if ( WP_LOC_DB_Optimization_Wizard::has_legacy_data() ) { WP_CLI::error( 'Run on a site without WPML traces.' ); }

global $wpdb;
$assertions = 0;
$check = static function ( $condition, $message ) use ( &$assertions ) {
	$assertions++;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
};

$status_key = 'wp_loc_db_optimization_wizard_status';
$table = $wpdb->prefix . 'icl_translations';
$initial_status = get_option( $status_key, null );
$initial_settings = get_option( 'icl_sitepress_settings', null );
$cache = new ReflectionProperty( 'WP_LOC_DB_Optimization_Wizard', 'legacy_data' );
$should_show = new ReflectionMethod( 'WP_LOC_DB_Optimization_Wizard', 'should_show' );
$wizard = WP_LOC::instance()->db_optimization_wizard ?: new WP_LOC_DB_Optimization_Wizard();
$legacy = static function () use ( $cache ): bool {
	$cache->setValue( null, null );
	return WP_LOC_DB_Optimization_Wizard::has_legacy_data();
};
// What an administrator gets on an admin page with this status: [ popup shown, status afterwards ].
$popup = static function ( string $status ) use ( $status_key, $wizard, $should_show, $legacy ): array {
	update_option( $status_key, $status );
	$legacy();
	return [ $should_show->invoke( $wizard ), get_option( $status_key ) ];
};

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
set_current_screen( 'dashboard' );
$post_id = 0;

try {
	// No traces: WP-LOC's own table with rows, its settings and post meta that came with imported content.
	$check( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) > 0, 'The site needs translation rows for this check.' );
	$post_id = (int) wp_insert_post( [ 'post_title' => 'WP-LOC wizard test', 'post_status' => 'draft' ] );
	add_post_meta( $post_id, '_wpml_word_count', '1' );
	add_post_meta( $post_id, '_icl_lang_duplicate_of', '1' );
	$check( ! $legacy(), 'WP-LOC data and imported post meta must not count as WPML.' );
	$check( WP_LOC_DB_Optimization_Wizard::initial_status() === 'not_needed', 'First activation without WPML: not_needed.' );
	$check( $popup( 'pending' ) === [ false, 'not_needed' ], 'A pending status without WPML must not open the popup.' );
	update_option( $status_key, 'pending' );
	$check( ! WP_LOC_DB_Optimization_Wizard::is_offered(), 'No Wizard link without WPML.' );
	delete_option( $status_key );
	$check( ! $should_show->invoke( $wizard ), 'No popup without a status and without WPML.' );

	$traces = [
		'option icl_*'       => [ static fn() => add_option( 'icl_sitepress_version', '4.6', '', false ), static fn() => delete_option( 'icl_sitepress_version' ) ],
		'option wpml_*'      => [ static fn() => add_option( 'wpml_config_index_updated', '1', '', false ), static fn() => delete_option( 'wpml_config_index_updated' ) ],
		'option WPML(...)'   => [ static fn() => add_option( 'WPML(TM)', [ 1 ], '', false ), static fn() => delete_option( 'WPML(TM)' ) ],
		'option acfml_*'     => [ static fn() => add_option( 'acfml_field_name_patterns', [ 1 ], '', false ), static fn() => delete_option( 'acfml_field_name_patterns' ) ],
		'sitepress settings' => [ static fn() => update_option( 'icl_sitepress_settings', (array) $initial_settings + [ 'setup_complete' => 1 ] ), static fn() => $initial_settings === null ? delete_option( 'icl_sitepress_settings' ) : update_option( 'icl_sitepress_settings', $initial_settings ) ],
		'table icl_*'        => [ static fn() => $wpdb->query( "CREATE TABLE {$wpdb->prefix}icl_languages (id int)" ), static fn() => $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}icl_languages" ) ],
		'WPML table index'   => [ static fn() => $wpdb->query( "ALTER TABLE {$table} ADD KEY el_type_id (element_type, element_id)" ), static fn() => $wpdb->query( "ALTER TABLE {$table} DROP KEY el_type_id" ) ],
	];

	foreach ( $traces as $name => [ $add, $remove ] ) {
		try {
			$add();
			$check( $legacy(), "{$name}: must count as WPML." );
			$check( WP_LOC_DB_Optimization_Wizard::initial_status() === 'pending', "{$name}: first activation arms the wizard." );
			$check( $popup( 'pending' ) === [ true, 'pending' ], "{$name}: the popup must open." );
			$check( WP_LOC_DB_Optimization_Wizard::is_offered(), "{$name}: Wizard link." );
			$check( $popup( 'dismissed' ) === [ false, 'dismissed' ], "{$name}: a dismissed popup stays closed." );
			$check( $popup( 'completed' ) === [ false, 'completed' ], "{$name}: a completed popup stays closed." );
			$check( ! WP_LOC_DB_Optimization_Wizard::is_offered(), "{$name}: no Wizard link once completed." );
		} finally {
			$remove();
		}

		$check( ! $legacy(), "{$name}: the trace is removed." );
	}

	// Flags: every built-in language, and WordPress's formal and informal variants.
	$locales = array_merge( array_column( WP_LOC_Language_Registry::get_language_options(), 'locale' ), [ 'de_DE_formal', 'de_CH_informal', 'nl_NL_formal', 'pt_PT_ao90' ] );
	foreach ( $locales as $locale ) {
		$file = basename( WP_LOC_Languages::get_flag_url( $locale ) );
		$check( is_file( WP_LOC_PATH . 'assets/flags/' . $file ), "{$locale}: no flag file {$file}." );
	}
} catch ( Throwable $e ) {
	$failure = $e->getMessage();
} finally {
	if ( $post_id ) { wp_delete_post( $post_id, true ); }
	$initial_status === null ? delete_option( $status_key ) : update_option( $status_key, $initial_status );
	$cache->setValue( null, null );
}

if ( isset( $failure ) ) { WP_CLI::error( $failure ); }
WP_CLI::success( "{$assertions} checks passed." );
