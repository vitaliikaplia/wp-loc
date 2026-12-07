<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class WP_LOC_Terms {

    private static bool $adjusting_term = false;
    private static bool $translating_term_link = false;
    private static bool $cascading_delete = false;
    private static bool $creating_translations = false;
    private static bool $syncing_parent = false;
    private static int $query_filter_suspension_depth = 0;
    private static ?string $term_link_lang_override = null;
    private static ?string $rest_edited_post_language = null;
    private static bool $rest_edited_post_language_resolved = false;

    public function __construct() {
        add_action( 'created_term', [ $this, 'register_term_language' ], 10, 3 );
        add_action( 'edited_term', [ $this, 'register_term_language' ], 10, 3 );
        add_action( 'created_term', [ $this, 'auto_create_term_translations' ], 20, 3 );
        add_action( 'edited_term', [ $this, 'sync_term_parent_translations' ], 20, 3 );
        add_action( 'admin_init', [ $this, 'guard_protected_term_deletion' ] );
        add_action( 'admin_init', [ $this, 'normalize_bulk_delete_request' ], 1 );
        add_action( 'delete_term', [ $this, 'cascade_delete_term_translations' ], 5, 5 );
        add_action( 'delete_term', [ $this, 'delete_term_language' ], 10, 4 );
        add_action( 'clean_term_cache', [ $this, 'forget_cleaned_term_ids' ], 10, 2 );
        add_action( 'create_term', [ $this, 'forget_created_or_deleted_term_ids' ], 0, 3 );
        add_action( 'delete_term', [ $this, 'forget_created_or_deleted_term_ids' ], 0, 3 );
        add_action( 'split_shared_term', [ $this, 'forget_split_term_ids' ], 0, 4 );

        add_action( 'wp_ajax_wp_loc_create_term_translation', [ $this, 'ajax_create_term_translation' ] );
        add_action( 'wp_ajax_wp_loc_refresh_term_translations', [ $this, 'ajax_refresh_term_translations' ] );
        add_action( 'wp_ajax_wp_loc_translate_term_name', [ $this, 'ajax_translate_term_name' ] );
        add_action( 'admin_notices', [ $this, 'render_protected_term_delete_notice' ] );
        add_action( 'current_screen', [ $this, 'register_admin_ui' ] );
        // Late, so term IDs that themes and plugins put into the query on pre_get_posts are translated too.
        add_action( 'pre_get_posts', [ $this, 'translate_term_queries' ], 1000 );
        add_action( 'init', [ $this, 'maybe_rebuild_term_hierarchy_cache' ], 999 );
        add_filter( 'pre_update_option', [ $this, 'keep_term_hierarchy_language_complete' ], 10, 2 );
        add_filter( 'get_terms', [ $this, 'sort_admin_terms_by_default_language_name' ], 10, 4 );
        add_filter( 'get_terms', [ $this, 'prime_listed_term_translations' ], 20 );
        add_filter( 'terms_clauses', [ $this, 'filter_terms_clauses' ], 10, 3 );
        add_filter( 'term_exists_default_query_args', [ $this, 'unscope_term_id_lookup' ], 10, 2 );
        add_filter( 'wp_unique_term_slug', [ $this, 'allow_duplicate_term_slugs' ], 99, 3 );
        add_filter( 'wp_insert_term_duplicate_term_check', [ $this, 'filter_duplicate_term_check' ], 10, 5 );
        add_filter( 'get_term', [ $this, 'adjust_term_to_current_language' ], 1, 2 );
        add_filter( 'get_edit_term_link', [ $this, 'add_lang_to_edit_term_link' ], 10, 4 );
        add_filter( 'term_link', [ $this, 'translate_term_link' ], 10, 3 );
    }

    /**
     * Get translatable taxonomies.
     */
    public static function get_translatable_taxonomies(): array {
        $default_taxonomies = [ 'category', 'post_tag' ];

        return apply_filters( 'wp_loc_translatable_taxonomies', $default_taxonomies );
    }

    /**
     * Run an internal term operation without language-scoping its lookups or objects.
     *
     * @return mixed
     */
    public static function without_language_filter( callable $callback ) {
        self::$query_filter_suspension_depth++;

        try {
            return $callback();
        } finally {
            self::$query_filter_suspension_depth = max( 0, self::$query_filter_suspension_depth - 1 );
        }
    }

    /**
     * Build a raw admin edit URL for a term without relying on get_edit_term_link(),
     * which internally calls get_term() and can be affected by language filters.
     */
    public static function get_admin_edit_term_url( int $term_id, string $taxonomy, ?string $lang = null ): string {
        $args = [
            'taxonomy' => $taxonomy,
            'tag_ID'   => $term_id,
        ];

        if ( isset( $_GET['post_type'] ) ) {
            $args['post_type'] = sanitize_key( $_GET['post_type'] );
        }

        if ( $lang ) {
            $args['wp_loc_lang'] = $lang;
        }

        return add_query_arg( $args, admin_url( 'term.php' ) );
    }

    /**
     * Check if taxonomy is translatable.
     */
    public static function is_translatable( string $taxonomy ): bool {
        return in_array( $taxonomy, self::get_translatable_taxonomies(), true );
    }

    /**
     * Check whether a term belongs to the protected default-term translation group.
     */
    public static function is_protected_term( int $term_id, string $taxonomy ): bool {
        $default_term_id = 0;

        if ( $taxonomy === 'category' ) {
            $default_term_id = (int) get_option( 'default_category' );
        } else {
            $taxonomy_object = get_taxonomy( $taxonomy );

            if ( ! empty( $taxonomy_object->default_term ) ) {
                $default_term_id = (int) get_option( 'default_term_' . $taxonomy );
            }
        }

        if ( ! $default_term_id ) {
            return false;
        }

        if ( $term_id === $default_term_id ) {
            return true;
        }

        if ( ! self::is_translatable( $taxonomy ) ) {
            return false;
        }

        $default_term_taxonomy_id = self::get_term_taxonomy_id( $default_term_id, $taxonomy );
        $term_taxonomy_id = self::get_term_taxonomy_id( $term_id, $taxonomy );

        if ( ! $default_term_taxonomy_id || ! $term_taxonomy_id ) {
            return false;
        }

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );

        return $db->get_trid( $default_term_taxonomy_id, $element_type ) === $db->get_trid( $term_taxonomy_id, $element_type );
    }

    /**
     * Get term_taxonomy_id by term_id.
     *
     * Both directions of the term_id ↔ term_taxonomy_id mapping are cached in the wp_loc group
     * ("tt_id_{taxonomy}_{term_id}" and "term_id_{taxonomy}_{term_taxonomy_id}", a miss as 0): every
     * term translation and language lookup goes through them, and a persistent object cache never
     * sees a raw $wpdb query. A pair only changes when a term is created, deleted or split, and
     * forget_term_ids() runs on each of those.
     */
    public static function get_term_taxonomy_id( int $term_id, string $taxonomy ): ?int {
        $cached = wp_cache_get( "tt_id_{$taxonomy}_{$term_id}", 'wp_loc' );
        if ( $cached !== false ) {
            return $cached ? (int) $cached : null;
        }

        global $wpdb;

        $term_taxonomy_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s LIMIT 1",
            $term_id,
            $taxonomy
        ) );

        self::cache_term_ids( [ $term_id => $term_taxonomy_id ], [], $taxonomy );

        return $term_taxonomy_id ?: null;
    }

    /**
     * Get term_id by term_taxonomy_id.
     */
    public static function get_term_id_from_taxonomy_id( int $term_taxonomy_id, string $taxonomy ): ?int {
        $cached = wp_cache_get( "term_id_{$taxonomy}_{$term_taxonomy_id}", 'wp_loc' );
        if ( $cached !== false ) {
            return $cached ? (int) $cached : null;
        }

        global $wpdb;

        $term_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d AND taxonomy = %s LIMIT 1",
            $term_taxonomy_id,
            $taxonomy
        ) );

        self::cache_term_ids( [], [ $term_taxonomy_id => $term_id ], $taxonomy );

        return $term_id ?: null;
    }

    /**
     * Cache looked-up term_id → term_taxonomy_id and term_taxonomy_id → term_id results; a found
     * pair is cached in both directions.
     */
    private static function cache_term_ids( array $term_taxonomy_ids_by_term_id, array $term_ids_by_term_taxonomy_id, string $taxonomy ): void {
        $values = [];

        foreach ( $term_taxonomy_ids_by_term_id as $term_id => $term_taxonomy_id ) {
            $values[ "tt_id_{$taxonomy}_{$term_id}" ] = (int) $term_taxonomy_id;
            if ( $term_taxonomy_id ) {
                $values[ "term_id_{$taxonomy}_{$term_taxonomy_id}" ] = (int) $term_id;
            }
        }

        foreach ( $term_ids_by_term_taxonomy_id as $term_taxonomy_id => $term_id ) {
            $values[ "term_id_{$taxonomy}_{$term_taxonomy_id}" ] = (int) $term_id;
            if ( $term_id ) {
                $values[ "tt_id_{$taxonomy}_{$term_id}" ] = (int) $term_taxonomy_id;
            }
        }

        if ( count( $values ) === 1 ) {
            wp_cache_set( key( $values ), current( $values ), 'wp_loc' );
        } elseif ( $values ) {
            wp_cache_set_multiple( $values, 'wp_loc' );
        }
    }

    /**
     * Load the ID pairs and translation groups of many terms of one taxonomy in a few queries, so
     * that translating them one by one afterwards — a tax query, a sitemap, a term list — hits only
     * the cache. With $load_translations the translated terms' languages and objects are loaded
     * too, for callers that go on to build their links.
     */
    public static function prime_term_translations( array $term_ids, string $taxonomy, bool $load_translations = false ): void {
        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );

        self::prime_term_ids( 'term_id', $term_ids, $taxonomy );

        $term_taxonomy_ids = array_filter( WP_LOC_DB::get_cached_ids( $term_ids, "tt_id_{$taxonomy}_" ) );
        if ( ! $term_taxonomy_ids ) {
            return;
        }

        $db->prime_elements( $term_taxonomy_ids, $element_type );

        $translated_term_taxonomy_ids = [];
        foreach ( WP_LOC_DB::get_cached_ids( $term_taxonomy_ids, "trid_{$element_type}_" ) as $trid ) {
            if ( ! $trid ) {
                continue;
            }

            foreach ( $db->get_element_translations( (int) $trid, $element_type ) as $translation ) {
                $translated_term_taxonomy_ids[] = (int) $translation->element_id;
            }
        }

        self::prime_term_ids( 'term_taxonomy_id', $translated_term_taxonomy_ids, $taxonomy );

        if ( $load_translations ) {
            $db->prime_elements( $translated_term_taxonomy_ids, $element_type );
            _prime_term_caches( array_filter( WP_LOC_DB::get_cached_ids( $translated_term_taxonomy_ids, "term_id_{$taxonomy}_" ) ), false );
        }
    }

    /**
     * get_terms: a listed term usually gets its language checked or its link built next, one term
     * at a time — load the whole list's translation groups at once first.
     */
    public function prime_listed_term_translations( $terms ) {
        if ( is_array( $terms ) ) {
            self::prime_term_list_translations( $terms );
        }

        return $terms;
    }

    /**
     * Prime the translations of the WP_Term objects in a list, per taxonomy (see prime_term_translations()).
     */
    public static function prime_term_list_translations( array $terms, bool $load_translations = false ): void {
        $term_ids_by_taxonomy = [];
        foreach ( $terms as $term ) {
            if ( $term instanceof \WP_Term && self::is_translatable( $term->taxonomy ) ) {
                $term_ids_by_taxonomy[ $term->taxonomy ][] = (int) $term->term_id;
            }
        }

        foreach ( $term_ids_by_taxonomy as $taxonomy => $term_ids ) {
            if ( count( $term_ids ) > 1 ) {
                self::prime_term_translations( $term_ids, $taxonomy, $load_translations );
            }
        }
    }

    /**
     * Cache the ID pairs of many terms by term_id or by term_taxonomy_id; already cached ones are skipped.
     */
    private static function prime_term_ids( string $field, array $ids, string $taxonomy ): void {
        global $wpdb;

        $by_term_id = $field === 'term_id';
        $missing = WP_LOC_DB::uncached_ids( $ids, $by_term_id ? "tt_id_{$taxonomy}_" : "term_id_{$taxonomy}_" );

        foreach ( array_chunk( $missing, 500 ) as $chunk ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT term_id, term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND " . ( $by_term_id ? 'term_id' : 'term_taxonomy_id' ) . ' IN (' . implode( ',', $chunk ) . ')',
                $taxonomy
            ) );

            $found = array_fill_keys( $chunk, 0 );
            foreach ( $rows as $row ) {
                $found[ $by_term_id ? (int) $row->term_id : (int) $row->term_taxonomy_id ] = $by_term_id ? (int) $row->term_taxonomy_id : (int) $row->term_id;
            }

            $by_term_id
                ? self::cache_term_ids( $found, [], $taxonomy )
                : self::cache_term_ids( [], $found, $taxonomy );
        }
    }

    /**
     * Drop cached ID pairs of terms whose term_taxonomy row was added, deleted or split. Hooked to
     * clean_term_cache (term IDs), so plugins that change rows with their own SQL and then clean the
     * term cache are covered too; the term_taxonomy_ids, when known, clear their own direction.
     */
    public static function forget_term_ids( array $term_ids, string $taxonomy, array $term_taxonomy_ids = [] ): void {
        foreach ( $term_ids as $term_id ) {
            $term_id = (int) $term_id;
            $term_taxonomy_id = wp_cache_get( "tt_id_{$taxonomy}_{$term_id}", 'wp_loc' );

            if ( $term_taxonomy_id ) {
                $term_taxonomy_ids[] = (int) $term_taxonomy_id;
            }

            wp_cache_delete( "tt_id_{$taxonomy}_{$term_id}", 'wp_loc' );
        }

        foreach ( array_unique( array_map( 'intval', $term_taxonomy_ids ) ) as $term_taxonomy_id ) {
            wp_cache_delete( "term_id_{$taxonomy}_{$term_taxonomy_id}", 'wp_loc' );
        }
    }

    /**
     * clean_term_cache: also fired by hand from plugins, so its arguments are not trusted to be typed.
     */
    public function forget_cleaned_term_ids( $term_ids, $taxonomy ): void {
        if ( is_string( $taxonomy ) && $taxonomy !== '' ) {
            self::forget_term_ids( (array) $term_ids, $taxonomy );
        }
    }

    /**
     * create_term and delete_term: a fresh or removed pair may still be cached as a miss or a hit.
     */
    public function forget_created_or_deleted_term_ids( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
        self::forget_term_ids( [ $term_id ], $taxonomy, [ $term_taxonomy_id ] );
    }

    /**
     * split_shared_term: the term_taxonomy row now belongs to the new term_id.
     */
    public function forget_split_term_ids( int $old_term_id, int $new_term_id, int $term_taxonomy_id, string $taxonomy ): void {
        self::forget_term_ids( [ $old_term_id, $new_term_id ], $taxonomy, [ $term_taxonomy_id ] );
    }

    /**
     * Get current language for term context.
     *
     * A block-editor REST request belongs to an editing session, so its context is
     * the edited post's language — exactly what the classic editor gets from the
     * admin language. Without that branch REST falls into the frontend language
     * (is_admin() is false there), which is how a translated post's editor ended
     * up showing the default-language term tree.
     */
    public static function get_context_language(): string {
        $editor_lang = self::get_rest_edited_post_language();

        if ( $editor_lang ) {
            return $editor_lang;
        }

        return WP_LOC_Routing::is_frontend_ajax_request() || ! is_admin()
            ? wp_loc_get_current_lang()
            : wp_loc_get_admin_lang();
    }

    /**
     * Language of the post whose block editor issued the current REST request.
     *
     * Gutenberg loads taxonomy trees over REST, where is_admin() is false, so the
     * generic context resolved to the FRONTEND language — a translated post's
     * editor showed the wrong-language term tree, none of the post's real terms
     * matched a visible checkbox, and the next save submitted an empty set
     * (the wipe that 1.8.2's sync guard now contains; the classic editor was
     * never affected because its metabox renders on a real admin screen).
     * The terms collection request does not carry the post, so it is recovered
     * from an explicit ?post= arg when present, otherwise from the editor
     * screen's referer (post.php?post=ID); a new post's editor on post-new.php
     * sends its language as wp_loc_edit_lang. Returns null outside REST or when no
     * post context can be recovered — callers then fall back to the old context.
     *
     * Memoized: `get_term` runs this once per term, and the answer cannot change
     * within a request.
     */
    private static function get_rest_edited_post_language(): ?string {
        // REST_REQUEST is defined during dispatch, while term queries also run
        // earlier in the same request (init and friends). Answering "no editor
        // context" for those early calls is right, but it must NEVER be cached:
        // memoizing it poisoned every later call in the request and left the
        // block editor with the default-language tree again (measured).
        if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
            return null;
        }

        if ( self::$rest_edited_post_language_resolved ) {
            return self::$rest_edited_post_language;
        }

        self::$rest_edited_post_language_resolved = true;
        self::$rest_edited_post_language = null;

        $post_id = 0;

        if ( isset( $_GET['post'] ) && is_numeric( $_GET['post'] ) ) {
            $post_id = (int) $_GET['post'];
        }

        if ( ! $post_id ) {
            $referer = wp_get_referer();

            if ( $referer && str_contains( (string) $referer, 'post.php' ) ) {
                parse_str( (string) wp_parse_url( (string) $referer, PHP_URL_QUERY ), $referer_args );

                if ( ! empty( $referer_args['post'] ) && is_numeric( $referer_args['post'] ) ) {
                    $post_id = (int) $referer_args['post'];
                }
            }
        }

        $post = $post_id ? get_post( $post_id ) : null;

        if ( $post instanceof \WP_Post ) {
            $lang = WP_LOC::instance()->db->get_element_language( (int) $post->ID, WP_LOC_DB::post_element_type( $post->post_type ) )
                ?: WP_LOC_Content::get_new_post_language( (int) $post->ID );
        } else {
            // post-new.php keeps its URL until the first save, so its requests name no post;
            // its editor sends its language along instead (WP_LOC_Admin::enqueue_assets()).
            $edit_lang = $_REQUEST['wp_loc_edit_lang'] ?? '';
            $lang = is_scalar( $edit_lang ) ? WP_LOC_Routing::normalize_language_context( sanitize_text_field( wp_unslash( (string) $edit_lang ) ) ) : null;
        }

        self::$rest_edited_post_language = $lang ?: null;

        return self::$rest_edited_post_language;
    }

    /**
     * Build a frontend URL from the raw home option without reapplying the current-language home_url() filter.
     */
    private static function build_raw_frontend_url( string $path = '/', ?string $scheme = null ): string {
        $raw_home = set_url_scheme( get_option( 'home' ), $scheme );
        return rtrim( $raw_home, '/' ) . '/' . ltrim( $path, '/' );
    }

    /**
     * Get term translations keyed by language for a term_id.
     *
     * @return array<string,\stdClass>
     */
    public static function get_term_translations( int $term_id, string $taxonomy ): array {
        $term_taxonomy_id = self::get_term_taxonomy_id( $term_id, $taxonomy );
        if ( ! $term_taxonomy_id ) {
            return [];
        }

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );
        $trid = $db->get_trid( $term_taxonomy_id, $element_type );

        if ( ! $trid ) {
            return [];
        }

        return $db->get_element_translations( $trid, $element_type );
    }

    /**
     * Translate a term_id to another language.
     */
    public static function get_term_translation( int $term_id, string $taxonomy, string $target_lang ): ?int {
        $term_taxonomy_id = self::get_term_taxonomy_id( $term_id, $taxonomy );
        if ( ! $term_taxonomy_id ) return null;

        $translated_term_taxonomy_id = WP_LOC::instance()->db->get_element_translation(
            $term_taxonomy_id,
            WP_LOC_DB::tax_element_type( $taxonomy ),
            $target_lang
        );

        if ( ! $translated_term_taxonomy_id ) {
            return null;
        }

        if ( $translated_term_taxonomy_id === $term_taxonomy_id ) {
            return $term_id;
        }

        return self::get_term_id_from_taxonomy_id( $translated_term_taxonomy_id, $taxonomy );
    }

    /**
     * Find a term by slug, taxonomy, parent and language.
     */
    public static function find_term_by_slug_and_language( string $slug, string $taxonomy, string $lang, int $parent = 0 ): ?\WP_Term {
        global $wpdb;

        if ( ! self::is_translatable( $taxonomy ) ) {
            $term = get_term_by( 'slug', $slug, $taxonomy );
            return $term instanceof \WP_Term ? $term : null;
        }

        $table = WP_LOC::instance()->db->get_table();
        $db_lang = WP_LOC_DB::to_db_language_code( $lang ) ?: $lang;
        $term_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT t.term_id
             FROM {$wpdb->terms} t
             INNER JOIN {$wpdb->term_taxonomy} tt
                ON tt.term_id = t.term_id
               AND tt.taxonomy = %s
               AND tt.parent = %d
             INNER JOIN {$table} tr
                ON tr.element_id = tt.term_taxonomy_id
               AND tr.element_type = %s
               AND tr.language_code = %s
             WHERE t.slug = %s
             LIMIT 1",
            $taxonomy,
            $parent,
            WP_LOC_DB::tax_element_type( $taxonomy ),
            $db_lang,
            $slug
        ) );

        if ( ! $term_id ) {
            return null;
        }

        self::$adjusting_term = true;
        $term = get_term( (int) $term_id, $taxonomy );
        self::$adjusting_term = false;

        return $term instanceof \WP_Term ? $term : null;
    }

    /**
     * Resolve a hierarchical term path to a term in a specific language.
     */
    public static function find_term_by_path_and_language( string $path, string $taxonomy, string $lang ): ?\WP_Term {
        $segments = array_values( array_filter( array_map( 'sanitize_title', explode( '/', trim( $path, '/' ) ) ) ) );

        if ( empty( $segments ) ) {
            return null;
        }

        $parent = 0;
        $term = null;

        foreach ( $segments as $segment ) {
            $term = self::find_term_by_slug_and_language( $segment, $taxonomy, $lang, $parent );

            if ( ! $term ) {
                return null;
            }

            $parent = (int) $term->term_id;
        }

        return $term;
    }

    /**
     * Generate a unique placeholder term name for an auto-created translation.
     */
    private static function generate_unique_term_name( \WP_Term $term, string $taxonomy, string $lang_slug, int $parent = 0 ): string {
        $base_name = sprintf(
            '%s (%s)',
            $term->name,
            WP_LOC_Languages::get_display_name( $lang_slug )
        );

        $candidate = $base_name;
        $suffix = 2;

        while ( term_exists( $candidate, $taxonomy, $parent ) ) {
            $candidate = "{$base_name} {$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Generate a unique slug for an auto-created term translation.
     */
    private static function generate_unique_term_slug( \WP_Term $term, string $taxonomy, string $lang_slug ): string {
        $base_slug = sanitize_title( $term->slug ?: $term->name );
        $base_slug = $base_slug ? "{$base_slug}-{$lang_slug}" : $lang_slug;
        $candidate = $base_slug;
        $suffix = 2;

        while ( get_term_by( 'slug', $candidate, $taxonomy ) ) {
            $candidate = "{$base_slug}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Get the intended language while saving or creating a term.
     */
    private static function get_term_save_language( string $taxonomy, int $term_id = 0 ): string {
        $active = WP_LOC_Languages::get_active_languages();

        if ( ! $term_id && ! empty( $_REQUEST['tax_ID'] ) ) {
            $term_id = (int) $_REQUEST['tax_ID'];
        }

        if ( ! $term_id && ! empty( $_REQUEST['tag_ID'] ) ) {
            $term_id = (int) $_REQUEST['tag_ID'];
        }

        foreach ( [ 'wp_loc_lang', 'lang' ] as $key ) {
            $candidate = isset( $_REQUEST[ $key ] ) ? sanitize_key( (string) $_REQUEST[ $key ] ) : '';

            if ( $candidate && isset( $active[ $candidate ] ) ) {
                return $candidate;
            }
        }

        if ( $term_id ) {
            $existing_lang = self::get_term_language( $term_id, $taxonomy );

            if ( $existing_lang ) {
                return $existing_lang;
            }
        }

        return self::get_context_language();
    }

    /**
     * Check whether a term slug already exists within a specific language context.
     */
    private static function term_slug_exists_in_language( string $slug, string $taxonomy, string $lang, int $parent = 0, int $exclude_term_id = 0 ): bool {
        global $wpdb;

        $table = WP_LOC::instance()->db->get_table();
        $db_lang = WP_LOC_DB::to_db_language_code( $lang ) ?: $lang;
        $sql = "SELECT t.term_id
                FROM {$wpdb->terms} t
                INNER JOIN {$wpdb->term_taxonomy} tt
                    ON tt.term_id = t.term_id
                   AND tt.taxonomy = %s
                   AND tt.parent = %d
                INNER JOIN {$table} tr
                    ON tr.element_id = tt.term_taxonomy_id
                   AND tr.element_type = %s
                   AND tr.language_code = %s
                WHERE t.slug = %s";

        $params = [
            $taxonomy,
            $parent,
            WP_LOC_DB::tax_element_type( $taxonomy ),
            $db_lang,
            $slug,
        ];

        if ( $exclude_term_id > 0 ) {
            $sql .= ' AND t.term_id != %d';
            $params[] = $exclude_term_id;
        }

        $sql .= ' LIMIT 1';

        return (bool) $wpdb->get_var( $wpdb->prepare( $sql, ...$params ) );
    }

    /**
     * Generate a unique term slug within a language.
     */
    private static function generate_unique_slug_for_language( string $slug, string $taxonomy, string $lang, int $parent = 0, int $exclude_term_id = 0 ): string {
        $base_slug = sanitize_title( $slug );
        $candidate = $base_slug;
        $suffix = 2;

        while ( self::term_slug_exists_in_language( $candidate, $taxonomy, $lang, $parent, $exclude_term_id ) ) {
            $candidate = _truncate_post_slug( $base_slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . "-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Get language code for a term.
     */
    public static function get_term_language( int $term_id, string $taxonomy ): ?string {
        $term_taxonomy_id = self::get_term_taxonomy_id( $term_id, $taxonomy );
        if ( ! $term_taxonomy_id ) return null;

        return WP_LOC::instance()->db->get_element_language(
            $term_taxonomy_id,
            WP_LOC_DB::tax_element_type( $taxonomy )
        );
    }

    /**
     * Get the language of a term object through the term_taxonomy_id it already carries.
     */
    private static function get_term_object_language( \WP_Term $term ): ?string {
        $term_taxonomy_id = (int) $term->term_taxonomy_id;

        if ( ! $term_taxonomy_id ) {
            return self::get_term_language( (int) $term->term_id, (string) $term->taxonomy );
        }

        return WP_LOC::instance()->db->get_element_language( $term_taxonomy_id, WP_LOC_DB::tax_element_type( (string) $term->taxonomy ) );
    }

    /**
     * Get a translated term object.
     */
    public static function get_translated_term( int $term_id, string $taxonomy, ?string $target_lang = null ): ?\WP_Term {
        $target_lang = $target_lang ?: self::get_context_language();
        $translated_term_id = self::get_term_translation( $term_id, $taxonomy, $target_lang );

        if ( ! $translated_term_id ) {
            return null;
        }

        $term = get_term( $translated_term_id, $taxonomy );

        return $term instanceof \WP_Term ? $term : null;
    }

    /**
     * Build a frontend URL for a term in a specific language.
     */
    public static function get_term_url_for_language( int $term_id, string $taxonomy, string $target_lang ): string {
        if ( ! self::is_translatable( $taxonomy ) ) {
            $term_link = get_term_link( $term_id, $taxonomy );
            return is_wp_error( $term_link ) ? '' : $term_link;
        }

        $translated_term_id = self::get_term_translation( $term_id, $taxonomy, $target_lang );

        if ( ! $translated_term_id ) {
            $default = WP_LOC_Languages::get_default_language();
            return self::build_raw_frontend_url( $target_lang === $default ? '/' : "/{$target_lang}/" );
        }

        self::$adjusting_term = true;
        $translated_term = get_term( $translated_term_id, $taxonomy );
        self::$adjusting_term = false;

        if ( ! $translated_term instanceof \WP_Term ) {
            return '';
        }

        $previous_override = self::$term_link_lang_override;
        self::$term_link_lang_override = $target_lang;
        self::$adjusting_term = true;
        $term_link = get_term_link( $translated_term, $taxonomy );
        self::$adjusting_term = false;
        self::$term_link_lang_override = $previous_override;

        return is_wp_error( $term_link ) ? '' : $term_link;
    }

    /**
     * Register term language in icl_translations.
     */
    public function register_term_language( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
        if ( ! self::is_translatable( $taxonomy ) ) return;
        if ( self::$creating_translations ) return;

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );

        if ( $db->get_element_language( $term_taxonomy_id, $element_type ) ) {
            return;
        }

        $trid = isset( $_REQUEST['trid'] ) ? (int) $_REQUEST['trid'] : null;
        $source_lang = null;

        if ( ! empty( $_REQUEST['wp_loc_source_term'] ) ) {
            $source_term_id = (int) $_REQUEST['wp_loc_source_term'];
            $source_term_taxonomy_id = self::get_term_taxonomy_id( $source_term_id, $taxonomy );

            if ( $source_term_taxonomy_id ) {
                $source_lang = $db->get_element_language( $source_term_taxonomy_id, $element_type );
                $trid = $trid ?: $db->get_trid( $source_term_taxonomy_id, $element_type );
            }
        }

        $language_code = sanitize_text_field( $_REQUEST['lang'] ?? '' );
        if ( ! $language_code ) {
            $language_code = self::get_context_language();
        }

        $db->set_element_language( $term_taxonomy_id, $element_type, $language_code, $trid, $source_lang );
    }

    /**
     * Auto-create missing translations for a newly created term.
     */
    public function auto_create_term_translations( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
        if ( ! self::is_translatable( $taxonomy ) || self::$creating_translations ) {
            return;
        }

        if ( ! $this->should_auto_create_term_translations() ) {
            return;
        }

        $term = get_term( $term_id, $taxonomy );
        if ( ! $term instanceof \WP_Term ) {
            return;
        }

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );
        $current_lang = $db->get_element_language( $term_taxonomy_id, $element_type ) ?: self::get_term_save_language( $taxonomy, $term_id );
        $trid = $db->get_trid( $term_taxonomy_id, $element_type );

        if ( ! $trid ) {
            $trid = $db->set_element_language( $term_taxonomy_id, $element_type, $current_lang );
        }

        $existing = $db->get_element_translations( $trid, $element_type );
        $langs_to_create = array_diff(
            array_keys( WP_LOC_Languages::get_active_languages() ),
            array_keys( $existing )
        );

        if ( empty( $langs_to_create ) ) {
            return;
        }

        self::$creating_translations = true;

        foreach ( $langs_to_create as $lang_slug ) {
            if ( $lang_slug === $current_lang ) {
                continue;
            }

            $parent = 0;
            if ( is_taxonomy_hierarchical( $taxonomy ) && $term->parent ) {
                $translated_parent = self::get_term_translation( (int) $term->parent, $taxonomy, $lang_slug );
                $parent = $translated_parent ?: 0;
            }

            $previous_lang = $_REQUEST['lang'] ?? null;
            $previous_wp_loc_lang = $_REQUEST['wp_loc_lang'] ?? null;
            $_REQUEST['lang'] = $lang_slug;
            $_REQUEST['wp_loc_lang'] = $lang_slug;

            // Slashed: wp_insert_term() unslashes the name and the description.
            $inserted = wp_insert_term( wp_slash( $term->name ), $taxonomy, [
                'description' => wp_slash( $term->description ),
                'parent'      => $parent,
                'slug'        => $term->slug,
            ] );

            if ( $previous_lang !== null ) {
                $_REQUEST['lang'] = $previous_lang;
            } else {
                unset( $_REQUEST['lang'] );
            }

            if ( $previous_wp_loc_lang !== null ) {
                $_REQUEST['wp_loc_lang'] = $previous_wp_loc_lang;
            } else {
                unset( $_REQUEST['wp_loc_lang'] );
            }

            if ( is_wp_error( $inserted ) || empty( $inserted['term_taxonomy_id'] ) ) {
                continue;
            }

            $db->set_element_language(
                (int) $inserted['term_taxonomy_id'],
                $element_type,
                $lang_slug,
                $trid,
                $current_lang
            );

            /**
             * Fires after a translation copy of a term has been created and linked.
             *
             * @param int    $new_term_id  New translation term ID.
             * @param int    $term_id      Source term ID.
             * @param string $taxonomy     Taxonomy.
             * @param string $lang_slug    Language of the new translation.
             * @param string $current_lang Language of the source term.
             */
            do_action( 'wp_loc_term_translation_created', (int) $inserted['term_id'], $term_id, $taxonomy, $lang_slug, $current_lang );
        }

        self::$creating_translations = false;
    }

    /**
     * Remove term language data when term is deleted.
     */
    public function delete_term_language( int $term_id, int $term_taxonomy_id, string $taxonomy, $deleted_term ): void {
        if ( ! self::is_translatable( $taxonomy ) ) return;

        WP_LOC::instance()->db->delete_element( $term_taxonomy_id, WP_LOC_DB::tax_element_type( $taxonomy ) );
    }

    /**
     * Keep translated parent terms in sync across all term translations.
     */
    public function sync_term_parent_translations( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
        if ( self::$syncing_parent || ! self::is_translatable( $taxonomy ) || ! is_taxonomy_hierarchical( $taxonomy ) ) {
            return;
        }

        $term = get_term( $term_id, $taxonomy );
        if ( ! $term instanceof \WP_Term ) {
            return;
        }

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );
        $trid = $db->get_trid( $term_taxonomy_id, $element_type );

        if ( ! $trid ) {
            return;
        }

        $translations = $db->get_element_translations( $trid, $element_type );
        if ( count( $translations ) < 2 ) {
            return;
        }

        $source_lang = $db->get_element_language( $term_taxonomy_id, $element_type ) ?: self::get_term_save_language( $taxonomy, $term_id );
        $source_parent = (int) $term->parent;

        self::$syncing_parent = true;

        foreach ( $translations as $lang_slug => $translation ) {
            $translated_term_taxonomy_id = (int) $translation->element_id;
            $translated_term_id = self::get_term_id_from_taxonomy_id( $translated_term_taxonomy_id, $taxonomy );

            if ( ! $translated_term_id || $translated_term_id === $term_id ) {
                continue;
            }

            $target_parent = 0;
            if ( $source_parent ) {
                $target_parent = $lang_slug === $source_lang
                    ? $source_parent
                    : ( self::get_term_translation( $source_parent, $taxonomy, $lang_slug ) ?: 0 );
            }

            $previous_lang = $_REQUEST['lang'] ?? null;
            $previous_wp_loc_lang = $_REQUEST['wp_loc_lang'] ?? null;
            $_REQUEST['lang'] = $lang_slug;
            $_REQUEST['wp_loc_lang'] = $lang_slug;

            self::$adjusting_term = true;
            wp_update_term( $translated_term_id, $taxonomy, [ 'parent' => $target_parent ] );
            self::$adjusting_term = false;

            if ( $previous_lang !== null ) {
                $_REQUEST['lang'] = $previous_lang;
            } else {
                unset( $_REQUEST['lang'] );
            }

            if ( $previous_wp_loc_lang !== null ) {
                $_REQUEST['wp_loc_lang'] = $previous_wp_loc_lang;
            } else {
                unset( $_REQUEST['wp_loc_lang'] );
            }
        }

        self::$syncing_parent = false;
    }

    /**
     * Cascade term deletion to all translations in the same trid.
     */
    public function cascade_delete_term_translations( int $term_id, int $term_taxonomy_id, string $taxonomy, $deleted_term, array $object_ids ): void {
        if ( self::$cascading_delete || ! self::is_translatable( $taxonomy ) ) {
            return;
        }

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );
        $trid = $db->get_trid( $term_taxonomy_id, $element_type );

        if ( ! $trid ) {
            return;
        }

        $translations = $db->get_element_translations( $trid, $element_type );

        if ( count( $translations ) < 2 ) {
            return;
        }

        self::$cascading_delete = true;
        $original_admin_lang_cookie = $_COOKIE['admin_lang'] ?? null;

        foreach ( $translations as $translation ) {
            $translated_term_taxonomy_id = (int) $translation->element_id;

            if ( $translated_term_taxonomy_id === $term_taxonomy_id ) {
                continue;
            }

            $translated_term_id = self::get_term_id_from_taxonomy_id( $translated_term_taxonomy_id, $taxonomy );

            if ( ! $translated_term_id ) {
                continue;
            }

            $translation_lang = (string) ( $translation->language_code ?? '' );
            if ( $translation_lang ) {
                $translation_locale = WP_LOC_Languages::get_language_locale( $translation_lang );
                $_COOKIE['admin_lang'] = $translation_locale;
            }

            wp_delete_term( $translated_term_id, $taxonomy );
        }

        if ( $original_admin_lang_cookie !== null ) {
            $_COOKIE['admin_lang'] = $original_admin_lang_cookie;
        } else {
            unset( $_COOKIE['admin_lang'] );
        }

        self::$cascading_delete = false;
    }

    /**
     * Filter term queries by current language.
     */
    public function filter_terms_clauses( array $clauses, array $taxonomies, array $args ): array {
        if ( empty( $taxonomies ) || $this->should_skip_terms_filter() ) {
            return $clauses;
        }

        $translatable_taxonomies = array_values( array_filter(
            $taxonomies,
            fn( $taxonomy ) => self::is_translatable( $taxonomy )
        ) );

        if ( empty( $translatable_taxonomies ) ) {
            return $clauses;
        }

        $lang = $args['lang'] ?? null;

        if ( ! $lang && $this->is_term_save_request() ) {
            $primary_taxonomy = is_array( $translatable_taxonomies ) ? (string) reset( $translatable_taxonomies ) : '';

            if ( $primary_taxonomy ) {
                $lang = self::get_term_save_language( $primary_taxonomy );
            }
        }

        $lang = $lang ?: self::get_context_language();

        if ( ! $lang || $lang === 'all' ) {
            return $clauses;
        }
        $db_lang = WP_LOC_DB::to_db_language_code( $lang ) ?: $lang;

        global $wpdb;

        $element_types = array_map(
            fn( $taxonomy ) => 'tax_' . $taxonomy,
            $translatable_taxonomies
        );

        $quoted_element_types = "'" . implode( "','", array_map( 'esc_sql', $element_types ) ) . "'";
        $translations_table = WP_LOC::instance()->db->get_table();

        $clauses['join'] .= " LEFT JOIN {$translations_table} wp_loc_terms_tr
            ON wp_loc_terms_tr.element_id = tt.term_taxonomy_id
            AND wp_loc_terms_tr.element_type IN ({$quoted_element_types})";

        $clauses['where'] .= $wpdb->prepare(
            " AND (
                ( wp_loc_terms_tr.element_type IN ({$quoted_element_types}) AND wp_loc_terms_tr.language_code = %s )
                OR wp_loc_terms_tr.element_type IS NULL
            )",
            $db_lang
        );

        return $clauses;
    }

    /**
     * Use default-language term names as the stable sort key in the admin term list.
     */
    private function should_sort_admin_terms_by_default_language_name( array $taxonomies, array $args ): bool {
        if ( ! is_admin() ) {
            return false;
        }

        global $pagenow;

        if ( $pagenow !== 'edit-tags.php' ) {
            return false;
        }

        $requested_taxonomy = sanitize_key( $_REQUEST['taxonomy'] ?? '' );

        if ( ! $requested_taxonomy || ! in_array( $requested_taxonomy, $taxonomies, true ) ) {
            return false;
        }

        $orderby = (string) ( $args['orderby'] ?? '' );

        return $orderby === '' || $orderby === 'name';
    }

    /**
     * Stabilize admin term list ordering across languages using the default-language term name.
     */
    public function sort_admin_terms_by_default_language_name( $terms, $taxonomies, $args, $term_query ) {
        if ( ! is_array( $terms ) || empty( $terms ) ) {
            return $terms;
        }

        $taxonomies = (array) $taxonomies;
        $translatable_taxonomies = array_values( array_filter(
            $taxonomies,
            fn( $taxonomy ) => self::is_translatable( (string) $taxonomy )
        ) );

        if ( empty( $translatable_taxonomies ) || ! $this->should_sort_admin_terms_by_default_language_name( $translatable_taxonomies, (array) $args ) ) {
            return $terms;
        }

        if ( ( $args['fields'] ?? 'all' ) !== 'all' ) {
            return $terms;
        }

        $order = strtoupper( (string) ( $args['order'] ?? 'ASC' ) ) === 'DESC' ? 'DESC' : 'ASC';
        $default_lang = WP_LOC_Languages::get_default_language();
        $name_cache = [];

        usort( $terms, function ( $a, $b ) use ( $default_lang, $order, &$name_cache ) {
            if ( ! $a instanceof \WP_Term || ! $b instanceof \WP_Term ) {
                return 0;
            }

            $a_key = $this->get_default_language_sort_name( $a, $default_lang, $name_cache );
            $b_key = $this->get_default_language_sort_name( $b, $default_lang, $name_cache );
            $comparison = strcasecmp( $a_key, $b_key );

            if ( $comparison === 0 ) {
                $comparison = strcasecmp( $a->name, $b->name );
            }

            if ( $comparison === 0 ) {
                $comparison = $a->term_id <=> $b->term_id;
            }

            return $order === 'DESC' ? -$comparison : $comparison;
        } );

        return $terms;
    }

    /**
     * Resolve the default-language term name used as the stable admin sort key.
     */
    private function get_default_language_sort_name( \WP_Term $term, string $default_lang, array &$cache ): string {
        $cache_key = $term->taxonomy . ':' . $term->term_id;

        if ( isset( $cache[ $cache_key ] ) ) {
            return $cache[ $cache_key ];
        }

        $sort_name = $term->name;

        if ( self::is_translatable( $term->taxonomy ) ) {
            $default_term = self::get_translated_term( (int) $term->term_id, $term->taxonomy, $default_lang );

            if ( $default_term instanceof \WP_Term ) {
                $sort_name = $default_term->name;
            }
        }

        $cache[ $cache_key ] = (string) $sort_name;

        return $cache[ $cache_key ];
    }

    /**
     * Allow the same term slug in different languages.
     */
    public function allow_duplicate_term_slugs( string $slug, $term, string $original_slug ): string {
        if ( ! is_object( $term ) || empty( $term->taxonomy ) || ! self::is_translatable( $term->taxonomy ) ) {
            return $slug;
        }

        if ( $slug === $original_slug ) {
            return $slug;
        }

        $term_id = ! empty( $term->term_id ) ? (int) $term->term_id : 0;
        $parent = ! empty( $term->parent ) ? (int) $term->parent : 0;
        $lang = self::get_term_save_language( $term->taxonomy, $term_id );

        return self::generate_unique_slug_for_language( $original_slug, $term->taxonomy, $lang, $parent, $term_id );
    }

    /**
     * Skip the final duplicate-term check when the colliding slug belongs to another language.
     */
    public function filter_duplicate_term_check( $duplicate_term, string $term, string $taxonomy, array $args, int $tt_id ) {
        if ( ! $duplicate_term || ! self::is_translatable( $taxonomy ) ) {
            return $duplicate_term;
        }

        $term_id = $tt_id ? ( self::get_term_id_from_taxonomy_id( $tt_id, $taxonomy ) ?: 0 ) : 0;
        $lang = self::get_term_save_language( $taxonomy, $term_id );
        $parent = isset( $args['parent'] ) ? (int) $args['parent'] : 0;

        if ( ! self::term_slug_exists_in_language( $duplicate_term->slug, $taxonomy, $lang, $parent, $term_id ) ) {
            return null;
        }

        return $duplicate_term;
    }

    /**
     * Skip term SQL filtering for internal/core lookups that should remain raw.
     */
    private function should_skip_terms_filter(): bool {
        if ( self::$query_filter_suspension_depth > 0 ) {
            return true;
        }

        $trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 );
        $functions = array_map(
            static function ( array $frame ): string {
                return $frame['function'] ?? '';
            },
            $trace
        );

        foreach ( [ '_get_term_hierarchy', 'wp_get_object_terms' ] as $function ) {
            if ( in_array( $function, $functions, true ) ) {
                return true;
            }
        }

        if ( in_array( 'get_term_by', $functions, true ) && ! $this->is_term_save_request() ) {
            return true;
        }

        return false;
    }

    /**
     * Whether the current admin request is creating or updating a term.
     */
    private function is_term_save_request(): bool {
        if ( strtoupper( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
            return false;
        }

        $taxonomy = sanitize_key( $_REQUEST['taxonomy'] ?? '' );

        if ( ! $taxonomy || ! self::is_translatable( $taxonomy ) ) {
            return false;
        }

        $action = sanitize_key( $_REQUEST['action'] ?? '' );

        return in_array( $action, [ 'editedtag', 'add-tag', 'inline-save-tax' ], true );
    }

    /**
     * Whether the current term creation request should auto-create sibling translations.
     */
    private function should_auto_create_term_translations(): bool {
        if ( ! WP_LOC_Admin_Settings::should_auto_create_term_translations() ) {
            return false;
        }

        if ( strtoupper( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
            return false;
        }

        if ( ! empty( $_REQUEST['wp_loc_source_term'] ) || ! empty( $_REQUEST['trid'] ) ) {
            return false;
        }

        $action = sanitize_key( $_REQUEST['action'] ?? '' );

        return $action === 'add-tag';
    }

    /**
     * Register admin UI hooks for translatable taxonomy screens.
     */
    public function register_admin_ui( $screen ): void {
        if ( ! $screen || empty( $screen->taxonomy ) || ! self::is_translatable( $screen->taxonomy ) ) {
            return;
        }

        $taxonomy = $screen->taxonomy;

        if ( $screen->base === 'edit-tags' ) {
            add_filter( "manage_edit-{$taxonomy}_columns", [ $this, 'add_terms_translation_column' ] );
            add_filter( "manage_{$taxonomy}_custom_column", [ $this, 'render_terms_translation_column' ], 10, 3 );
            add_filter( 'manage_categories_columns', [ $this, 'filter_category_checkbox_column' ] );
            add_filter( "{$taxonomy}_row_actions", [ $this, 'filter_term_row_actions' ], 10, 2 );
            add_action( "{$taxonomy}_add_form_fields", [ $this, 'render_term_translation_add_form' ] );
            add_action( 'quick_edit_custom_box', [ $this, 'render_term_quick_edit_hidden_fields' ], 10, 3 );
        }

        if ( $screen->base === 'term' ) {
            add_action( "{$taxonomy}_term_edit_form_top", [ $this, 'render_term_edit_hidden_fields' ], 10, 2 );
            add_action( "{$taxonomy}_edit_form_fields", [ $this, 'render_term_translation_edit_form' ], 20, 2 );
        }
    }

    /**
     * Remove the Delete row action for protected default-term translations.
     */
    public function filter_term_row_actions( array $actions, \WP_Term $term ): array {
        if ( self::is_protected_term( (int) $term->term_id, $term->taxonomy ) ) {
            unset( $actions['delete'] );
        }

        $targets = $this->get_term_translate_targets( $term );

        if ( ! empty( $targets ) ) {
            $actions['wp_loc_translate_term_name'] = sprintf(
                '<a href="#" class="wp-loc-translate-term-name" data-term-id="%1$d" data-taxonomy="%2$s" data-current-title="%3$s" data-targets="%4$s">%5$s</a>',
                (int) $term->term_id,
                esc_attr( $term->taxonomy ),
                esc_attr( $term->name ),
                esc_attr( wp_json_encode( $targets, JSON_UNESCAPED_UNICODE ) ),
                esc_html__( 'Translate term name', 'wp-loc' )
            );
        }

        return $actions;
    }

    private function get_term_translate_targets( \WP_Term $term ): array {
        if ( ! self::is_translatable( $term->taxonomy ) ) {
            return [];
        }

        $current_lang = self::get_term_language( (int) $term->term_id, $term->taxonomy ) ?: self::get_context_language();
        $translations = self::get_term_translations( (int) $term->term_id, $term->taxonomy );
        $targets = [];

        foreach ( WP_LOC_Languages::get_active_languages() as $slug => $data ) {
            $target_term_id = $slug === $current_lang
                ? (int) $term->term_id
                : self::get_term_id_from_taxonomy_id( (int) ( $translations[ $slug ]->element_id ?? 0 ), $term->taxonomy );

            if ( ! $target_term_id ) {
                continue;
            }

            $targets[] = [
                'lang'       => $slug,
                'name'       => WP_LOC_Languages::get_display_name( $slug ),
                'flag'       => WP_LOC_Languages::get_flag_url( $data['locale'] ?? $slug ),
                'is_current' => $slug === $current_lang,
            ];
        }

        return $targets;
    }

    /**
     * Replace the bulk checkbox column header for categories so protected terms are not bulk-selectable.
     */
    public function filter_category_checkbox_column( array $columns ): array {
        if ( empty( $_REQUEST['taxonomy'] ) || sanitize_key( $_REQUEST['taxonomy'] ) !== 'category' ) {
            return $columns;
        }

        if ( isset( $columns['cb'] ) ) {
            $columns['cb'] = '&nbsp;';
        }

        return $columns;
    }

    /**
     * Block direct deletion requests for protected default-term translations.
     */
    public function guard_protected_term_deletion(): void {
        if ( ! is_admin() || empty( $_REQUEST['taxonomy'] ) ) {
            return;
        }

        $taxonomy = sanitize_key( $_REQUEST['taxonomy'] );

        if ( ! taxonomy_exists( $taxonomy ) ) {
            return;
        }

        $action = sanitize_key( $_REQUEST['action'] ?? '' );

        if ( ! in_array( $action, [ 'delete', 'bulk-delete' ], true ) ) {
            return;
        }

        $term_ids = [];

        if ( $action === 'delete' && isset( $_REQUEST['tag_ID'] ) ) {
            $term_ids[] = (int) $_REQUEST['tag_ID'];
        }

        if ( $action === 'bulk-delete' && ! empty( $_REQUEST['delete_tags'] ) ) {
            $term_ids = array_map( 'intval', (array) $_REQUEST['delete_tags'] );
        }

        $protected_ids = array_values( array_filter(
            $term_ids,
            fn( int $term_id ): bool => self::is_protected_term( $term_id, $taxonomy )
        ) );

        if ( empty( $protected_ids ) ) {
            return;
        }

        $redirect = admin_url( 'edit-tags.php?taxonomy=' . $taxonomy );

        if ( isset( $_REQUEST['post_type'] ) ) {
            $redirect = add_query_arg( 'post_type', sanitize_key( $_REQUEST['post_type'] ), $redirect );
        }

        wp_safe_redirect( add_query_arg( 'wp_loc_term_delete_blocked', 1, $redirect ) );
        exit;
    }

    /**
     * Reduce bulk delete requests to one representative term per translation group.
     */
    public function normalize_bulk_delete_request(): void {
        if ( ! is_admin() || empty( $_REQUEST['taxonomy'] ) ) {
            return;
        }

        $taxonomy = sanitize_key( $_REQUEST['taxonomy'] );

        if ( ! self::is_translatable( $taxonomy ) ) {
            return;
        }

        $action = sanitize_key( $_REQUEST['action'] ?? '' );

        if ( $action !== 'delete' || empty( $_REQUEST['delete_tags'] ) || ! is_array( $_REQUEST['delete_tags'] ) ) {
            return;
        }

        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );
        $db = WP_LOC::instance()->db;
        $seen_trids = [];
        $normalized_ids = [];

        foreach ( array_map( 'intval', (array) $_REQUEST['delete_tags'] ) as $term_id ) {
            if ( ! $term_id ) {
                continue;
            }

            $term_taxonomy_id = self::get_term_taxonomy_id( $term_id, $taxonomy );

            if ( ! $term_taxonomy_id ) {
                continue;
            }

            $trid = $db->get_trid( $term_taxonomy_id, $element_type );

            if ( $trid ) {
                if ( isset( $seen_trids[ $trid ] ) ) {
                    continue;
                }

                $seen_trids[ $trid ] = true;
            }

            $normalized_ids[] = $term_id;
        }

        $_REQUEST['delete_tags'] = $normalized_ids;
        $_POST['delete_tags'] = $normalized_ids;
    }

    /**
     * Show a notice when deletion of a protected default-term translation is blocked.
     */
    public function render_protected_term_delete_notice(): void {
        if ( empty( $_GET['wp_loc_term_delete_blocked'] ) ) {
            return;
        }

        echo '<div class="notice notice-warning is-dismissible"><p>' .
            esc_html__( 'This term cannot be deleted because it belongs to the default category translation group.', 'wp-loc' ) .
        '</p></div>';
    }

    /**
     * Add translations column to term list.
     */
    public function add_terms_translation_column( array $columns ): array {
        $new_columns = [];

        foreach ( $columns as $key => $label ) {
            $new_columns[ $key ] = $label;

            if ( $key === 'name' ) {
                $new_columns['wp_loc_translations'] = __( 'Translations', 'wp-loc' );
            }
        }

        return $new_columns;
    }

    /**
     * Render translations column in term list.
     */
    public function render_terms_translation_column( string $content, string $column_name, int $term_id ): string {
        if ( $column_name !== 'wp_loc_translations' ) {
            return $content;
        }

        $taxonomy = $_REQUEST['taxonomy'] ?? '';
        if ( ! $taxonomy || ! self::is_translatable( $taxonomy ) ) {
            return $content;
        }

        $translations = self::get_term_translations( $term_id, $taxonomy );
        $current_lang = self::get_context_language();
        $active = WP_LOC_Languages::get_active_languages();
        $other_langs = array_diff_key( $active, [ $current_lang => true ] );
        $items = [];

        foreach ( $other_langs as $slug => $data ) {
            $locale = $data['locale'] ?? $slug;
            $flag = WP_LOC_Languages::get_flag_url( $locale );
            $name = esc_attr( WP_LOC_Languages::get_display_name( $slug ) );
            $flag_img = '<img class="wp-loc-flag" src="' . esc_url( $flag ) . '" title="' . $name . '" />';
            $pencil = '<span class="wp-loc-pencil">✎</span>';

            if ( isset( $translations[ $slug ] ) ) {
                $translated_term_id = self::get_term_id_from_taxonomy_id( (int) $translations[ $slug ]->element_id, $taxonomy );
                $edit_link = $translated_term_id ? self::get_admin_edit_term_url( $translated_term_id, $taxonomy, $slug ) : '';

                if ( $edit_link ) {
                    $items[] = '<a href="' . esc_url( $edit_link ) . '" class="wp-loc-t wp-loc-t-published" title="' . esc_attr__( 'Edit translation', 'wp-loc' ) . '">' . $flag_img . $pencil . '</a>';
                    continue;
                }
            }

            if ( ! WP_LOC_Admin_Settings::allow_list_quick_translations() ) {
                $items[] = '<span class="wp-loc-t wp-loc-t-missing">' . $flag_img . '</span>';
                continue;
            }

            $create_title = sprintf(
                /* translators: %s: language name */
                esc_attr__( 'Create %s translation', 'wp-loc' ),
                WP_LOC_Languages::get_display_name( $slug )
            );
            $plus = '<span class="wp-loc-pencil">+</span>';
            $items[] = '<a href="#" class="wp-loc-t wp-loc-t-missing wp-loc-create-term-translation-link" data-term-id="' . esc_attr( $term_id ) . '" data-taxonomy="' . esc_attr( $taxonomy ) . '" data-lang="' . esc_attr( $slug ) . '" title="' . $create_title . '" aria-label="' . $create_title . '">' . $flag_img . $plus . '</a>';
        }

        return implode( '', $items );
    }

    /**
     * Render translation controls on term edit screen.
     */
    public function render_term_translation_edit_form( \WP_Term $term, string $taxonomy ): void {
        $active = WP_LOC_Languages::get_active_languages();
        if ( count( $active ) < 2 ) {
            return;
        }

        ?>
        <tr class="form-field">
            <th scope="row"><?php esc_html_e( 'Translations', 'wp-loc' ); ?></th>
            <td>
                <div id="wp-loc-term-translations" class="postbox">
                    <div class="inside">
                        <?php echo $this->get_term_translation_controls_html( $term, $taxonomy ); ?>
                    </div>
                </div>
            </td>
        </tr>
        <?php
    }

    /**
     * Build translation controls HTML for a term.
     */
    private function get_term_translation_controls_html( \WP_Term $term, string $taxonomy ): string {
        $active = WP_LOC_Languages::get_active_languages();
        $translations = self::get_term_translations( $term->term_id, $taxonomy );
        $current_lang = self::get_term_language( $term->term_id, $taxonomy ) ?: self::get_context_language();
        $db = WP_LOC::instance()->db;
        $term_taxonomy_id = self::get_term_taxonomy_id( $term->term_id, $taxonomy );
        $trid = $term_taxonomy_id ? $db->get_trid( $term_taxonomy_id, WP_LOC_DB::tax_element_type( $taxonomy ) ) : null;

        ob_start();
        ?>
        <ul class="wp-loc-translations-list">
            <?php foreach ( $active as $slug => $data ) : ?>
                <?php
                $locale = $data['locale'] ?? $slug;
                $flag = WP_LOC_Languages::get_flag_url( $locale );
                $is_active = $slug === $current_lang;
                $translated_term_taxonomy_id = isset( $translations[ $slug ] ) ? (int) $translations[ $slug ]->element_id : 0;
                $translated_term_id = $translated_term_taxonomy_id ? self::get_term_id_from_taxonomy_id( $translated_term_taxonomy_id, $taxonomy ) : 0;
                $edit_link = $translated_term_id ? self::get_admin_edit_term_url( $translated_term_id, $taxonomy, $slug ) : '';
                ?>
                <li<?php echo $is_active ? ' class="wp-loc-lang-active"' : ''; ?>>
                    <?php if ( $translated_term_id && $edit_link ) : ?>
                        <a href="<?php echo esc_url( $edit_link ); ?>" class="wp-loc-metabox-link" title="<?php echo esc_attr__( 'Edit translation', 'wp-loc' ); ?>">
                            <span class="wp-loc-t wp-loc-t-published" aria-hidden="true">
                                <img class="wp-loc-flag" src="<?php echo esc_url( $flag ); ?>" alt="" />
                                <span class="wp-loc-pencil">✎</span>
                            </span>
                            <span class="wp-loc-metabox-link-text"><?php echo esc_html( WP_LOC_Languages::get_display_name( $slug ) ); ?></span>
                        </a>
                    <?php else : ?>
                        <img class="wp-loc-flag-small" src="<?php echo esc_url( $flag ); ?>" alt="" />
                        <span class="wp-loc-lang-name-missing"><?php echo esc_html( WP_LOC_Languages::get_display_name( $slug ) ); ?></span>
                        <?php if ( $trid && ! $is_active ) : ?>
                            <button type="button"
                                    class="button button-small wp-loc-create-single-term-translation"
                                    data-term-id="<?php echo esc_attr( $term->term_id ); ?>"
                                    data-taxonomy="<?php echo esc_attr( $taxonomy ); ?>"
                                    data-lang="<?php echo esc_attr( $slug ); ?>">
                                +
                            </button>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ( $is_active ) : ?>
                        <span class="wp-loc-status-active">&#9679;</span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * AJAX: create a translation for a term in a target language.
     */
    public function ajax_create_term_translation(): void {
        check_ajax_referer( 'wp_loc_ajax', 'nonce' );

        $term_id = (int) ( $_POST['term_id'] ?? 0 );
        $taxonomy = sanitize_key( $_POST['taxonomy'] ?? '' );
        $lang_slug = sanitize_key( $_POST['lang'] ?? '' );

        if ( ! $term_id || ! $taxonomy || ! $lang_slug || ! taxonomy_exists( $taxonomy ) || ! self::is_translatable( $taxonomy ) ) {
            wp_send_json_error( [ 'message' => 'Missing parameters' ] );
        }

        $taxonomy_object = get_taxonomy( $taxonomy );
        $manage_cap = $taxonomy_object->cap->manage_terms ?? 'manage_categories';

        if ( ! current_user_can( $manage_cap ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied' ] );
        }

        $term = get_term( $term_id, $taxonomy );
        if ( ! $term instanceof \WP_Term ) {
            wp_send_json_error( [ 'message' => 'Term not found' ] );
        }

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::tax_element_type( $taxonomy );
        $term_taxonomy_id = self::get_term_taxonomy_id( $term_id, $taxonomy );

        if ( ! $term_taxonomy_id ) {
            wp_send_json_error( [ 'message' => 'Missing term taxonomy ID' ] );
        }

        $source_lang = $db->get_element_language( $term_taxonomy_id, $element_type ) ?: self::get_context_language();
        $trid = $db->get_trid( $term_taxonomy_id, $element_type );

        if ( ! $trid ) {
            $trid = $db->set_element_language( $term_taxonomy_id, $element_type, $source_lang );
        }

        $existing = $db->get_element_translations( $trid, $element_type );
        if ( isset( $existing[ $lang_slug ] ) ) {
            $existing_term_id = self::get_term_id_from_taxonomy_id( (int) $existing[ $lang_slug ]->element_id, $taxonomy );

            wp_send_json_success( [
                'edit_url' => $existing_term_id ? self::get_admin_edit_term_url( $existing_term_id, $taxonomy, $lang_slug ) : '',
            ] );
        }

        $parent = 0;
        if ( is_taxonomy_hierarchical( $taxonomy ) && $term->parent ) {
            $translated_parent = self::get_term_translation( (int) $term->parent, $taxonomy, $lang_slug );
            $parent = $translated_parent ?: 0;
        }

        self::$creating_translations = true;
        $previous_lang = $_REQUEST['lang'] ?? null;
        $previous_wp_loc_lang = $_REQUEST['wp_loc_lang'] ?? null;
        $_REQUEST['lang'] = $lang_slug;
        $_REQUEST['wp_loc_lang'] = $lang_slug;

        // Slashed: wp_insert_term() unslashes the name and the description.
        $inserted = wp_insert_term( wp_slash( self::generate_unique_term_name( $term, $taxonomy, $lang_slug, $parent ) ), $taxonomy, [
            'description' => wp_slash( $term->description ),
            'parent'      => $parent,
            'slug'        => $term->slug,
        ] );

        if ( $previous_lang !== null ) {
            $_REQUEST['lang'] = $previous_lang;
        } else {
            unset( $_REQUEST['lang'] );
        }

        if ( $previous_wp_loc_lang !== null ) {
            $_REQUEST['wp_loc_lang'] = $previous_wp_loc_lang;
        } else {
            unset( $_REQUEST['wp_loc_lang'] );
        }

        self::$creating_translations = false;

        if ( is_wp_error( $inserted ) || empty( $inserted['term_id'] ) || empty( $inserted['term_taxonomy_id'] ) ) {
            $message = is_wp_error( $inserted ) ? $inserted->get_error_message() : 'Failed to create term';
            wp_send_json_error( [ 'message' => $message ] );
        }

        $new_term_id = (int) $inserted['term_id'];
        $new_term_taxonomy_id = (int) $inserted['term_taxonomy_id'];

        $db->set_element_language( $new_term_taxonomy_id, $element_type, $lang_slug, $trid, $source_lang );

        /** This action is documented in includes/class-wp-loc-terms.php */
        do_action( 'wp_loc_term_translation_created', $new_term_id, $term_id, $taxonomy, $lang_slug, $source_lang );

        wp_send_json_success( [
            'edit_url' => self::get_admin_edit_term_url( $new_term_id, $taxonomy, $lang_slug ),
        ] );
    }

    /**
     * AJAX: refresh the term translation controls block.
     */
    public function ajax_refresh_term_translations(): void {
        check_ajax_referer( 'wp_loc_ajax', 'nonce' );

        $term_id = (int) ( $_POST['term_id'] ?? 0 );
        $taxonomy = sanitize_key( $_POST['taxonomy'] ?? '' );

        if ( ! $term_id || ! $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
            wp_send_json_error();
        }

        $taxonomy_object = get_taxonomy( $taxonomy );
        $manage_cap = $taxonomy_object->cap->manage_terms ?? 'manage_categories';

        if ( ! current_user_can( $manage_cap ) ) {
            wp_send_json_error();
        }

        $term = get_term( $term_id, $taxonomy );
        if ( ! $term instanceof \WP_Term ) {
            wp_send_json_error();
        }

        wp_send_json_success( [
            'html' => $this->get_term_translation_controls_html( $term, $taxonomy ),
        ] );
    }

    public function ajax_translate_term_name(): void {
        check_ajax_referer( 'wp_loc_ajax', 'nonce' );

        $term_id = isset( $_POST['term_id'] ) ? (int) $_POST['term_id'] : 0;
        $taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( (string) $_POST['taxonomy'] ) : '';
        $target_lang = isset( $_POST['target_lang'] ) ? sanitize_key( (string) $_POST['target_lang'] ) : '';

        if ( ! $term_id || ! $taxonomy || ! $target_lang || ! taxonomy_exists( $taxonomy ) ) {
            wp_send_json_error( [ 'message' => __( 'Missing required parameters.', 'wp-loc' ) ], 400 );
        }

        $taxonomy_object = get_taxonomy( $taxonomy );
        $manage_cap = $taxonomy_object->cap->manage_terms ?? 'manage_categories';

        if ( ! current_user_can( $manage_cap ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to do that.', 'wp-loc' ) ], 403 );
        }

        $term = get_term( $term_id, $taxonomy );
        if ( ! $term instanceof \WP_Term || ! self::is_translatable( $taxonomy ) ) {
            wp_send_json_error( [ 'message' => __( 'Term not found.', 'wp-loc' ) ], 404 );
        }

        $source_name = trim( (string) $term->name );
        if ( $source_name === '' ) {
            wp_send_json_error( [ 'message' => __( 'There is no term name to translate.', 'wp-loc' ) ], 400 );
        }

        $source_lang = self::get_term_language( (int) $term->term_id, $taxonomy ) ?: self::get_context_language();
        $target_term_id = (int) $term->term_id;

        if ( ! $target_term_id ) {
            wp_send_json_error( [ 'message' => __( 'Translation term was not found for the selected language.', 'wp-loc' ) ], 404 );
        }

        global $wpdb;

        $target_term_row = $wpdb->get_row( $wpdb->prepare(
            "SELECT t.term_id, t.slug, tt.parent
             FROM {$wpdb->terms} t
             INNER JOIN {$wpdb->term_taxonomy} tt
                ON tt.term_id = t.term_id
               AND tt.taxonomy = %s
             WHERE t.term_id = %d
             LIMIT 1",
            $taxonomy,
            $target_term_id
        ) );

        if ( ! $target_term_row ) {
            wp_send_json_error( [ 'message' => __( 'Translation term was not found for the selected language.', 'wp-loc' ) ], 404 );
        }

        $translated_name = trim( wp_strip_all_tags(
            WP_LOC_Admin::get_browser_translation( 'translated_title' )
                ?? WP_LOC_AI::translate_content( $source_name, WP_LOC_AI::get_target_language_name( $target_lang ) )
        ) );

        if ( $translated_name === '' ) {
            wp_send_json_error( [ 'message' => __( 'Term name translation failed.', 'wp-loc' ) ], 500 );
        }

        $translated_slug = self::generate_unique_slug_for_language(
            $translated_name,
            $taxonomy,
            $target_lang,
            isset( $target_term_row->parent ) ? (int) $target_term_row->parent : 0,
            $target_term_id
        );

        $result = $wpdb->update(
            $wpdb->terms,
            [
                'name' => $translated_name,
                'slug' => $translated_slug,
            ],
            [ 'term_id' => $target_term_id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );

        if ( $result === false ) {
            wp_send_json_error( [
                'message' => __( 'Term name translation failed.', 'wp-loc' ),
            ], 500 );
        }

        clean_term_cache( $target_term_id, $taxonomy );

        wp_send_json_success( [
            'message'     => __( 'Term name translated successfully.', 'wp-loc' ),
            'new_title'   => $translated_name,
            'new_slug'    => $translated_slug,
            'target_lang' => $target_lang,
        ] );
    }

    /**
     * Preserve translation context on the add-term form.
     */
    public function render_term_translation_add_form( string $taxonomy ): void {
        $trid = isset( $_GET['trid'] ) ? (int) $_GET['trid'] : 0;
        $lang = isset( $_GET['lang'] ) ? sanitize_key( $_GET['lang'] ) : self::get_context_language();
        $source_term = isset( $_GET['wp_loc_source_term'] ) ? (int) $_GET['wp_loc_source_term'] : 0;

        ?>
        <div class="form-field term-wp-loc-translation-context">
            <input type="hidden" name="lang" value="<?php echo esc_attr( $lang ); ?>" />
            <input type="hidden" name="wp_loc_lang" value="<?php echo esc_attr( $lang ); ?>" />
            <?php if ( $trid && $source_term ) : ?>
                <p>
                    <?php
                    printf(
                        esc_html__( 'Creating a translation in %s.', 'wp-loc' ),
                        esc_html( WP_LOC_Languages::get_display_name( $lang ) )
                    );
                    ?>
                </p>
                <input type="hidden" name="trid" value="<?php echo esc_attr( $trid ); ?>" />
                <input type="hidden" name="wp_loc_source_term" value="<?php echo esc_attr( $source_term ); ?>" />
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render hidden language fields on the term edit screen.
     */
    public function render_term_edit_hidden_fields( \WP_Term $term, string $taxonomy ): void {
        $lang = self::get_term_language( (int) $term->term_id, $taxonomy ) ?: self::get_context_language();
        $targets = $this->get_term_translate_targets( $term );

        echo '<input type="hidden" name="wp_loc_lang" value="' . esc_attr( $lang ) . '" />';

        if ( ! empty( $targets ) ) {
            echo '<div id="wp-loc-term-edit-translate-data" hidden'
                . ' data-term-id="' . esc_attr( (string) $term->term_id ) . '"'
                . ' data-taxonomy="' . esc_attr( $taxonomy ) . '"'
                . ' data-current-title="' . esc_attr( $term->name ) . '"'
                . ' data-targets="' . esc_attr( wp_json_encode( $targets, JSON_UNESCAPED_UNICODE ) ) . '"'
                . '></div>';
        }
    }

    /**
     * Render hidden language fields for term quick edit.
     */
    public function render_term_quick_edit_hidden_fields( string $column_name, string $screen, string $taxonomy ): void {
        static $rendered = false;

        if ( $rendered || $screen !== 'edit-tags' || ! self::is_translatable( $taxonomy ) || $column_name !== 'wp_loc_translations' ) {
            return;
        }

        $rendered = true;

        echo '<input type="hidden" name="wp_loc_lang" value="' . esc_attr( self::get_context_language() ) . '" />';
    }

    /**
     * Store {taxonomy}_children with the parents of every language.
     *
     * _get_term_hierarchy() builds the option from get_terms( 'fields' => 'id=>parent' ). The SQL filter
     * skips that lookup, but get_term() still adjusts each row to the context language, so the map
     * collapses to one language's IDs and get_term_children() — with it the include_children part of
     * 'cat' queries — finds no child terms in the other languages. Build it from the raw table instead.
     *
     * @param mixed  $value  New option value.
     * @param string $option Option name.
     * @return mixed
     */
    public function keep_term_hierarchy_language_complete( $value, $option ) {
        if ( ! is_array( $value ) || ! is_string( $option ) || substr( $option, -9 ) !== '_children' ) {
            return $value;
        }

        $taxonomy = substr( $option, 0, -9 );
        if ( ! taxonomy_exists( $taxonomy ) || ! is_taxonomy_hierarchical( $taxonomy ) || ! self::is_translatable( $taxonomy ) ) {
            return $value;
        }

        global $wpdb;

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT term_id, parent FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND parent > 0 ORDER BY term_id ASC",
            $taxonomy
        ) );

        $children = [];
        foreach ( (array) $rows as $row ) {
            $children[ (int) $row->parent ][] = (int) $row->term_id;
        }

        return $children;
    }

    /**
     * Rebuild the cached term hierarchies ({taxonomy}_children) once per plugin version.
     *
     * Hierarchies cached before keep_term_hierarchy_language_complete() existed — by an older WP-LOC
     * or by another multilingual plugin that scoped term queries to one language — hold a single
     * language's parents; rebuilding stores them through the filter above.
     */
    public function maybe_rebuild_term_hierarchy_cache(): void {
        // The plugin version each taxonomy was last rebuilt for. A taxonomy that is not registered
        // in this request (WP-CLI with --skip-themes, a theme that registers it late) waits for a
        // request that has it instead of being marked done with its old hierarchy still cached.
        $rebuilt = get_option( 'wp_loc_term_hierarchy_cache_version' );
        $rebuilt = is_array( $rebuilt ) ? $rebuilt : [];
        $changed = false;

        foreach ( self::get_translatable_taxonomies() as $taxonomy ) {
            if ( ( $rebuilt[ $taxonomy ] ?? null ) === WP_LOC_VERSION || ! taxonomy_exists( $taxonomy ) ) {
                continue;
            }

            if ( is_taxonomy_hierarchical( $taxonomy ) ) {
                clean_taxonomy_cache( $taxonomy );
            }

            $rebuilt[ $taxonomy ] = WP_LOC_VERSION;
            $changed = true;
        }

        if ( $changed ) {
            update_option( 'wp_loc_term_hierarchy_cache_version', $rebuilt );
        }
    }

    /**
     * Translate taxonomy-related query vars to the current language.
     */
    public function translate_term_queries( \WP_Query $query ): void {
        // Secondary queries count too (blocks and widgets running their own WP_Query with a term ID
        // stored on a page duplicated from another language), so the scope follows the frontend post
        // language filter: frontend and frontend AJAX, never the admin or the block-editor REST layer.
        if ( is_admin() && ! WP_LOC_Routing::is_frontend_ajax_request() ) {
            return;
        }

        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return;
        }

        // Unfiltered queries (get_posts() defaults) are translated as well: their term look-ups are
        // language-scoped like any other, so a term ID from another language would match nothing.

        $lang = $query->get( 'lang' ) ?: wp_loc_get_current_lang();
        if ( ! is_string( $lang ) || $lang === '' || $lang === 'all' ) {
            return;
        }

        $this->translate_tax_query_terms( $query, $lang );
        $this->translate_core_tax_query_vars( $query, $lang );
    }

    /**
     * Translate term IDs inside tax_query.
     */
    private function translate_tax_query_terms( \WP_Query $query, string $lang ): void {
        $tax_query = $query->get( 'tax_query' );

        if ( ! is_array( $tax_query ) ) {
            return;
        }

        $translate_clause = function ( array $clause ) use ( $lang, &$translate_clause ) {
            // A nested group, with or without its own 'relation': the test WP_Tax_Query uses.
            $is_first_order = array_key_exists( 'terms', $clause ) || array_key_exists( 'taxonomy', $clause )
                || array_key_exists( 'include_children', $clause ) || array_key_exists( 'field', $clause )
                || array_key_exists( 'operator', $clause );

            if ( ! $is_first_order ) {
                foreach ( $clause as $key => $value ) {
                    if ( is_array( $value ) ) {
                        $clause[ $key ] = $translate_clause( $value );
                    }
                }

                return $clause;
            }

            $taxonomy = is_string( $clause['taxonomy'] ?? null ) ? $clause['taxonomy'] : '';
            $field = strtolower( (string) ( $clause['field'] ?? 'term_id' ) );

            // Slugs and names are looked up in the query's language already; anything else that
            // WP_Tax_Query does not know is a term ID to it.
            if ( ! $taxonomy || ! self::is_translatable( $taxonomy ) || in_array( $field, [ 'slug', 'name' ], true ) ) {
                return $clause;
            }

            $terms = array_map( 'intval', (array) ( $clause['terms'] ?? [] ) );
            $translated_terms = [];

            if ( count( $terms ) > 1 ) {
                $field === 'term_taxonomy_id'
                    ? WP_LOC::instance()->db->prime_elements( $terms, WP_LOC_DB::tax_element_type( $taxonomy ) )
                    : self::prime_term_translations( $terms, $taxonomy );
            }

            foreach ( $terms as $term_id ) {
                $translated_terms[] = $field === 'term_taxonomy_id'
                    ? ( WP_LOC::instance()->db->get_element_translation( $term_id, WP_LOC_DB::tax_element_type( $taxonomy ), $lang ) ?: $term_id )
                    : ( self::get_term_translation( $term_id, $taxonomy, $lang ) ?: $term_id );
            }

            $clause['terms'] = $translated_terms;

            return $clause;
        };

        foreach ( $tax_query as $key => $clause ) {
            if ( is_array( $clause ) ) {
                $tax_query[ $key ] = $translate_clause( $clause );
            }
        }

        $query->set( 'tax_query', $tax_query );
    }

    /**
     * Translate common core category/tag query vars.
     */
    private function translate_core_tax_query_vars( \WP_Query $query, string $lang ): void {
        $map = [
            'cat'               => 'category',
            'category__in'      => 'category',
            'category__and'     => 'category',
            'category__not_in'  => 'category',
            'tag_id'            => 'post_tag',
            'tag__in'           => 'post_tag',
            'tag__and'          => 'post_tag',
            'tag__not_in'       => 'post_tag',
        ];

        foreach ( $map as $query_var => $taxonomy ) {
            $value = $query->get( $query_var );

            if ( empty( $value ) || ! self::is_translatable( $taxonomy ) ) {
                continue;
            }

            $translated_value = $this->translate_query_var_term_ids( $value, $taxonomy, $lang );
            $query->set( $query_var, $translated_value );
        }
    }

    /**
     * Translate term IDs in a WP_Query var while preserving scalar/csv formats.
     */
    private function translate_query_var_term_ids( $value, string $taxonomy, string $lang ) {
        $is_csv = is_string( $value );
        $terms = $is_csv ? array_filter( array_map( 'trim', explode( ',', $value ) ) ) : (array) $value;

        if ( count( $terms ) > 1 ) {
            self::prime_term_translations( array_map( static fn( $term_id ) => abs( (int) $term_id ), $terms ), $taxonomy );
        }

        $translated_terms = [];
        foreach ( $terms as $term_id ) {
            $sign = (int) $term_id < 0 ? -1 : 1;
            $absolute_term_id = abs( (int) $term_id );
            $translated_term_id = self::get_term_translation( $absolute_term_id, $taxonomy, $lang ) ?: $absolute_term_id;
            $translated_terms[] = $sign * $translated_term_id;
        }

        if ( $is_csv ) {
            return implode( ',', $translated_terms );
        }

        return is_scalar( $value ) ? ( $translated_terms[0] ?? 0 ) : $translated_terms;
    }

    /**
     * Adjust a term object to the current language.
     */
    /**
     * term_exists() checks a term ID before wp_set_object_terms() (wp_set_post_terms(),
     * wp_set_post_categories()) assigns it. Whether an ID exists does not depend on the language:
     * scoped to the request's language, terms of another language were dropped without an error
     * when code assigned them to a post of that language (WP-CLI, imports, cron). Names and slugs
     * stay scoped, since each language may have its own term with the same name.
     */
    public function unscope_term_id_lookup( array $defaults, $term ): array {
        if ( is_int( $term ) ) {
            $defaults['lang'] = 'all';
        }

        return $defaults;
    }

    /** Whether the current call comes from term_exists(), which must get back the very term it asked for. */
    private static function is_inside_term_exists(): bool {
        foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 ) as $frame ) {
            if ( ( $frame['function'] ?? '' ) === 'term_exists' && ! isset( $frame['class'] ) ) {
                return true;
            }
        }

        return false;
    }

    public function adjust_term_to_current_language( $term, $taxonomy ) {
        if ( self::$adjusting_term || self::$query_filter_suspension_depth > 0 || ! $term instanceof \WP_Term ) return $term;
        if ( is_admin() ) return $term;

        // Block-editor REST requests are an editing session, not frontend output:
        // the term query is already scoped to the edited post's language, and the
        // editor must receive the exact terms it asked for. Swapping each term for
        // its translation here is what made a translated post's category panel show
        // the default language even once the query itself was scoped correctly —
        // get_term() re-mapped every row back. The classic editor never adjusts
        // (is_admin above), so this keeps both editors identical.
        if ( self::get_rest_edited_post_language() ) return $term;
        if ( ! $taxonomy || ! self::is_translatable( $taxonomy ) ) return $term;

        $disable_adjust = apply_filters( 'wpml_disable_term_adjust_id', false, $term );
        if ( $disable_adjust ) return $term;

        $target_lang = self::get_context_language();

        // Terms of a language-scoped query are in the target language already: one language
        // lookup settles them without loading the translation group.
        if ( self::get_term_object_language( $term ) === $target_lang ) {
            return $term;
        }

        if ( self::is_inside_term_exists() ) {
            return $term;
        }

        $translated_term_id = self::get_term_translation( (int) $term->term_id, $taxonomy, $target_lang );

        if ( ! $translated_term_id || $translated_term_id === (int) $term->term_id ) {
            return $term;
        }

        self::$adjusting_term = true;
        $translated_term = get_term( $translated_term_id, $taxonomy );
        self::$adjusting_term = false;

        return $translated_term instanceof \WP_Term ? $translated_term : $term;
    }

    /**
     * Add language context to edit-term links.
     */
    public function add_lang_to_edit_term_link( string $link, int $term_id, string $taxonomy, string $object_type ): string {
        if ( ! self::is_translatable( $taxonomy ) ) {
            return $link;
        }

        $lang = self::get_term_language( $term_id, $taxonomy );
        $default_lang = WP_LOC_Languages::get_default_language();
        $current_lang = self::get_context_language();
        $lang = $lang ?: $default_lang;

        if ( $lang !== $default_lang || $current_lang !== $default_lang ) {
            $link = add_query_arg( 'wp_loc_lang', $lang, $link );
        }

        return $link;
    }

    /**
     * Translate term links to the current language and add the URL prefix.
     */
    public function translate_term_link( string $termlink, $term, string $taxonomy ): string {
        if ( self::$translating_term_link || ! self::is_translatable( $taxonomy ) ) {
            return $termlink;
        }

        $term = is_object( $term ) ? $term : get_term( (int) $term, $taxonomy );
        if ( ! $term instanceof \WP_Term ) {
            return $termlink;
        }

        $term_lang = $term->taxonomy === $taxonomy ? self::get_term_object_language( $term ) : self::get_term_language( (int) $term->term_id, $taxonomy );
        $lang = self::$term_link_lang_override ?: ( is_admin() ? ( $term_lang ?: self::get_context_language() ) : wp_loc_get_current_lang() );
        $default = WP_LOC_Languages::get_default_language();

        if ( ! $lang ) {
            return $termlink;
        }

        $translated_term = null;

        // A term already in the link language is its own translation.
        if ( ! is_admin() && $term_lang !== $lang ) {
            $translated_term = self::get_translated_term( (int) $term->term_id, $taxonomy, $lang );
        }

        if ( $translated_term && (int) $translated_term->term_id !== (int) $term->term_id ) {
            self::$adjusting_term = true;
            self::$translating_term_link = true;
            $termlink = get_term_link( $translated_term, $taxonomy );
            self::$translating_term_link = false;
            self::$adjusting_term = false;
        }

        if ( is_wp_error( $termlink ) ) {
            return '';
        }

        $path = parse_url( $termlink, PHP_URL_PATH );
        if ( ! $path ) {
            return $termlink;
        }

        $normalized_path = '/' . ltrim( $path, '/' );

        foreach ( WP_LOC_Languages::get_additional_languages() as $lang_code ) {
            $lang_prefix = '/' . $lang_code . '/';

            if ( str_starts_with( $normalized_path, $lang_prefix ) ) {
                $normalized_path = '/' . ltrim( substr( $normalized_path, strlen( $lang_prefix ) ), '/' );
                break;
            }
        }

        if ( $lang !== $default && ! str_starts_with( $normalized_path, '/' . $lang . '/' ) ) {
            $normalized_path = '/' . $lang . $normalized_path;
        }

        $url_scheme = wp_parse_url( $termlink, PHP_URL_SCHEME );

        return self::build_raw_frontend_url( trailingslashit( ltrim( $normalized_path, '/' ) ), $url_scheme ?: null );
    }
}
