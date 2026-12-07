<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Text direction of the content being edited in the admin.
 *
 * The admin interface follows the user's language, the content follows the language of the post,
 * term or options page being edited (the admin language WP-LOC syncs to it). When the two are
 * written in different directions — an Arabic post edited in an English admin, or the reverse —
 * the editing areas take the content's direction, so the text looks as it will on the site: the
 * block editor canvas, the classic editor and its title, the term name and description, and ACF
 * text, textarea and WYSIWYG fields. The rest of the interface stays as it is.
 */
class WP_LOC_Admin_Content_Direction {

	/** 'rtl' or 'ltr' once the screen edits content in the other direction than the interface. */
	private string $direction = '';

	public function __construct() {
		add_action( 'current_screen', [ $this, 'detect' ] );
	}

	public function detect( $screen ): void {
		if ( ! $screen instanceof \WP_Screen || ! $this->is_content_screen( $screen ) ) {
			return;
		}

		$locale = WP_LOC_Languages::get_language_locale( wp_loc_get_admin_lang() );
		$content_rtl = WP_LOC_Languages::is_rtl_locale( $locale );

		if ( $content_rtl === is_rtl() ) {
			return;
		}

		$this->direction = $content_rtl ? 'rtl' : 'ltr';

		add_filter( 'admin_body_class', [ $this, 'body_class' ] );
		add_filter( 'tiny_mce_before_init', [ $this, 'tinymce_direction' ] );
		add_filter( 'block_editor_settings_all', [ $this, 'block_editor_direction' ] );
	}

	private function is_content_screen( \WP_Screen $screen ): bool {
		if ( $screen->base === 'post' ) {
			$translatable = apply_filters( 'wp_loc_translatable_post_types', [ 'post', 'page' ] );

			return in_array( $screen->post_type, (array) $translatable, true );
		}

		if ( in_array( $screen->base, [ 'term', 'edit-tags' ], true ) ) {
			return $screen->taxonomy && WP_LOC_Terms::is_translatable( $screen->taxonomy );
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';

		return $page !== '' && function_exists( 'acf_get_options_page' ) && acf_get_options_page( $page );
	}

	public function body_class( $classes ): string {
		return trim( (string) $classes . ' wp-loc-content-' . $this->direction );
	}

	/** The classic editor and ACF WYSIWYG fields (both start TinyMCE from these settings). */
	public function tinymce_direction( $init ): array {
		$init = (array) $init;
		$init['directionality'] = $this->direction;

		return $init;
	}

	/** The block editor canvas, where the title and the blocks are typed (ACF blocks included). */
	public function block_editor_direction( $settings ): array {
		$settings = (array) $settings;
		$settings['styles'][] = [
			'css' => 'body { direction: ' . $this->direction . '; }'
				. ' .acf-field input[type="text"], .acf-field input:not([type]), .acf-field textarea { direction: ' . $this->direction . '; }',
		];

		return $settings;
	}
}
