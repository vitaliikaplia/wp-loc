<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class WP_LOC_Frontend {

    /** @var \WeakMap<\WP_Query, array{lang: string, post_types: string[]}> queries and their language scope */
    private \WeakMap $language_scoped_queries;

    public function __construct() {
        $this->language_scoped_queries = new \WeakMap();

        add_filter( 'language_attributes', [ $this, 'html_lang_attribute' ] );
        add_action( 'wp_head', [ $this, 'output_hreflang_tags' ] );
        add_action( 'pre_get_posts', [ $this, 'filter_posts_by_language' ] );
    }

    /**
     * Set lang (and xml:lang) and dir of <html> to the current language. Only these attributes
     * change: whatever WordPress, the theme or other plugins put there stays.
     */
    public function html_lang_attribute( string $output ): string {
        if ( is_admin() ) return $output;

        // The login page has no language in its URL: its language is the one WordPress picks from
        // the language selector (wp_lang), and determine_locale() knows it.
        $locale = self::is_login_page() ? determine_locale() : wp_loc_get_current_locale();
        $lang = esc_attr( str_replace( '_', '-', $locale ) );
        $dir = WP_LOC_Languages::is_rtl_locale( $locale ) ? 'rtl' : 'ltr';

        $output = (string) preg_replace( '/(^|\s)dir="[^"]*"/', '', $output );
        $output = (string) preg_replace( '/(^|\s)(xml:)?lang="[^"]*"/', '$1$2lang="' . $lang . '"', $output, -1, $replaced );

        if ( ! $replaced ) {
            $output = 'lang="' . $lang . '" ' . $output;
        }

        return trim( (string) preg_replace( '/\s+/', ' ', $output ) ) . ' dir="' . $dir . '"';
    }

    private static function is_login_page(): bool {
        return ( $GLOBALS['pagenow'] ?? '' ) === 'wp-login.php' || did_action( 'login_init' ) > 0;
    }

    /**
     * Output alternate hreflang tags and canonical tags.
     */
    public function output_hreflang_tags(): void {
        if ( is_admin() || is_404() || is_search() ) {
            return;
        }

        $alternates = $this->get_frontend_alternate_links();

        foreach ( $alternates as $hreflang => $url ) {
            echo '<link rel="alternate" hreflang="' . esc_attr( $hreflang ) . '" href="' . esc_url( $url ) . '" />' . "\n";
        }

        if ( is_singular() && ! $this->canonical_already_handled() ) {
            echo '<link rel="canonical" href="' . esc_url( get_permalink( get_queried_object_id() ) ) . '" />' . "\n";
        }
    }

    /**
     * Whether rel="canonical" is already printed for this request by someone else.
     *
     * A second canonical tag is never harmless: search engines see two competing
     * declarations for one URL and may discard both. WordPress core prints one
     * on every singular request all by itself, and an SEO plugin that wants to
     * own the tag removes that core hook first — so the hook is a reliable
     * signal for both cases. The plugin constants cover SEO plugins that keep
     * the core hook in place and filter its output instead.
     */
    private function canonical_already_handled(): bool {
        $handled = has_action( 'wp_head', 'rel_canonical' ) // WordPress core
            || defined( 'WPSEO_VERSION' )                  // Yoast SEO
            || class_exists( 'WPSEO_Frontend' )            // Yoast SEO (legacy)
            || function_exists( 'aioseo' )                 // All in One SEO
            || defined( 'AIOSEO_VERSION' )
            || class_exists( 'RankMath' )                  // Rank Math
            || defined( 'SEOPRESS_VERSION' )               // SEOPress
            || defined( 'SLIM_SEO_VER' )                   // Slim SEO
            || defined( 'THE_SEO_FRAMEWORK_VERSION' );

        /**
         * Filter whether wp-loc should skip printing its own canonical tag.
         *
         * @param bool $handled True when something else owns the canonical tag.
         */
        return (bool) apply_filters( 'wp_loc_canonical_already_handled', $handled );
    }

    /**
     * Build the hreflang map for the current request.
     *
     * The switcher is requested in SEO mode: its presentation options (hiding
     * the current language, hiding untranslated ones, falling back to the home
     * page, carrying the current query string) exist to keep a header dropdown
     * usable and would produce invalid annotations here.
     */
    private function get_frontend_alternate_links(): array {
        // Alternates name each language's version of the page itself: SEO mode drops the switcher's
        // display settings, its home-page fallback and the request's query arguments.
        $switcher = wp_loc_get_lang_switcher( [ 'seo' => true ] );

        if ( empty( $switcher ) ) {
            return [];
        }

        $alternates = [];
        $default_lang = WP_LOC_Languages::get_default_language();
        $default_url = '';

        foreach ( $switcher as $language ) {
            $code = sanitize_key( (string) ( $language['code'] ?? '' ) );
            $url = (string) ( $language['url'] ?? '' );

            if ( ! $code || ! $url ) {
                continue;
            }

            if ( array_key_exists( 'has_translation', $language ) && ! $language['has_translation'] ) {
                continue;
            }

            if ( $code === $default_lang ) {
                $default_url = $url;
            }

            $alternates[ $this->get_hreflang_for_language( $code ) ] = $url;
        }

        if ( $default_url ) {
            $alternates['x-default'] = $default_url;
        }

        return $alternates;
    }

    private function get_hreflang_for_language( string $language ): string {
        if ( $language === 'x-default' ) {
            return 'x-default';
        }

        $locale = WP_LOC_Languages::get_language_locale( $language );
        $hreflang = $locale ? str_replace( '_', '-', $locale ) : $language;

        /** Site-level override of the emitted hreflang value (e.g. `en-US` → `en`). */
        return (string) apply_filters( 'wp_loc_hreflang_code', $hreflang, $language );
    }

    /**
     * Filter frontend posts by current language
     */
    public function filter_posts_by_language( \WP_Query $query ): void {
        // Each run of a query is scoped afresh: a WP_Query object reused for another language
        // must not keep the conditions of its previous run.
        unset( $this->language_scoped_queries[ $query ] );

        if ( $query->get( 'suppress_filters' ) ) return;

        $lang_slug = $query->get( 'lang' ) ?: $this->get_query_context_language();
        if ( ! is_string( $lang_slug ) || $lang_slug === '' || $lang_slug === 'all' ) return;

        $active = WP_LOC_Languages::get_active_languages();
        if ( ! isset( $active[ $lang_slug ] ) ) return;
        $db_lang = WP_LOC_DB::to_db_language_code( $lang_slug ) ?: $lang_slug;

        $post_types = $this->get_query_post_types( $query );
        $filterable_post_types = array_values( array_filter(
            $post_types,
            static fn( string $post_type ): bool => WP_LOC_Admin_Settings::is_translatable( $post_type )
        ) );

        if ( empty( $filterable_post_types ) ) {
            return;
        }

        $this->language_scoped_queries[ $query ] = [
            'lang'       => $db_lang,
            'post_types' => $filterable_post_types,
        ];

        // Added on first use, as the per-query closures before them were: after the posts_join and
        // posts_where callbacks that other code registered at the same priority up to that point.
        if ( ! has_filter( 'posts_where', [ $this, 'where_post_language' ] ) ) {
            add_filter( 'posts_join', [ $this, 'join_post_language' ], 10, 2 );
            add_filter( 'posts_where', [ $this, 'where_post_language' ], 10, 2 );
        }
    }

    public function join_post_language( $join, \WP_Query $query ) {
        if ( ! isset( $this->language_scoped_queries[ $query ] ) || strpos( $join, 'wp_loc_ft' ) !== false ) {
            return $join;
        }

        global $wpdb;
        $table = WP_LOC::instance()->db->get_table();
        $element_types = array_map(
            static fn( string $post_type ): string => 'post_' . $post_type,
            $this->language_scoped_queries[ $query ]['post_types']
        );
        $quoted_element_types = "'" . implode( "','", array_map( 'esc_sql', $element_types ) ) . "'";
        $join .= " LEFT JOIN {$table} AS wp_loc_ft
            ON {$wpdb->posts}.ID = wp_loc_ft.element_id
            AND wp_loc_ft.element_type IN ({$quoted_element_types})";

        return $join;
    }

    public function where_post_language( $where, \WP_Query $query ) {
        if ( ! isset( $this->language_scoped_queries[ $query ] ) ) {
            return $where;
        }

        global $wpdb;
        $scope = $this->language_scoped_queries[ $query ];
        $quoted_post_types = "'" . implode( "','", array_map( 'esc_sql', $scope['post_types'] ) ) . "'";
        $where .= $wpdb->prepare(
            " AND (
                {$wpdb->posts}.post_type NOT IN ({$quoted_post_types})
                OR wp_loc_ft.language_code = %s
                OR wp_loc_ft.element_id IS NULL
            )",
            $scope['lang']
        );

        return $where;
    }

    private function get_query_context_language(): ?string {
        if ( WP_LOC_Routing::is_frontend_ajax_request() ) {
            return wp_loc_get_current_lang();
        }

        $is_editor_context = is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax();

        if ( $is_editor_context ) {
            $post_id = $this->get_admin_context_post_id();
            if ( ! $post_id ) {
                return null;
            }

            $post_type = get_post_type( $post_id );
            if ( ! $post_type || ! WP_LOC_Admin_Settings::is_translatable( $post_type ) ) {
                return null;
            }

            return WP_LOC::instance()->db->get_element_language( $post_id, WP_LOC_DB::post_element_type( $post_type ) );
        }

        return wp_loc_get_current_lang();
    }

    private function get_admin_context_post_id(): int {
        foreach ( [ 'post_id', 'post', 'post_ID', 'id' ] as $key ) {
            if ( isset( $_REQUEST[ $key ] ) && is_numeric( $_REQUEST[ $key ] ) ) {
                $post_id = absint( wp_unslash( $_REQUEST[ $key ] ) );
                if ( $post_id && get_post( $post_id ) ) {
                    return $post_id;
                }
            }
        }

        if ( function_exists( 'get_current_screen' ) ) {
            $screen = get_current_screen();
            if ( $screen && ! empty( $screen->is_block_editor ) && isset( $_GET['post'] ) && is_numeric( $_GET['post'] ) ) {
                $post_id = absint( wp_unslash( $_GET['post'] ) );
                if ( $post_id && get_post( $post_id ) ) {
                    return $post_id;
                }
            }
        }

        return 0;
    }

    private function get_query_post_types( \WP_Query $query ): array {
        $post_type = $query->get( 'post_type' );

        if ( empty( $post_type ) ) {
            return apply_filters( 'wp_loc_translatable_post_types', [ 'post', 'page' ] );
        }

        if ( $post_type === 'any' ) {
            return get_post_types( [ 'public' => true ], 'names' );
        }

        if ( is_array( $post_type ) ) {
            return array_values( array_filter( array_map( 'sanitize_key', $post_type ) ) );
        }

        return [ sanitize_key( (string) $post_type ) ];
    }
}

/**
 * Get language switcher data for templates
 *
 * Two very different consumers share this builder: the visible switcher, where
 * a dead-end link is worse than an approximate one, and hreflang annotations,
 * where an approximate URL is invalid data. Pass `[ 'seo' => true ]` to get the
 * literal picture — no display filtering, no home-page substitution and no
 * query string — which is the only form search engines accept.
 *
 * @param array $args {
 *     @type bool $query_args       Carry the request's query arguments (a search, filters) over to
 *                                  every language's URL. Default true.
 *     @type bool $display_settings Apply the switcher settings that hide the current language and
 *                                  untranslated ones. Default true.
 *     @type bool $seo              Build for hreflang annotations instead of the UI switcher: implies
 *                                  query_args and display_settings false, no home-page fallback, and
 *                                  only URLs that exist in each language. Default false.
 * }
 * @return array [ ['code' => 'uk', 'locale' => 'uk', 'active' => true, 'url' => '...', 'flag' => '...', 'name' => '...'], ... ]
 */
function wp_loc_get_lang_switcher( array $args = [] ): array {
    $args = wp_parse_args( $args, [ 'query_args' => true, 'display_settings' => true, 'seo' => false ] );
    $for_seo = (bool) $args['seo'];

    if ( $for_seo ) {
        $args['query_args'] = false;
        $args['display_settings'] = false;
    }

    $active = WP_LOC_Languages::get_active_languages();
    $current = wp_loc_get_current_lang();
    $default = WP_LOC_Languages::get_default_language();
    $db = WP_LOC::instance()->db;
    $hide_current = $args['display_settings'] && WP_LOC_Admin_Settings::hide_current_language_in_switcher();
    $hide_untranslated = $args['display_settings'] && WP_LOC_Admin_Settings::hide_untranslated_languages_in_switcher();
    $fallback_to_home = ! $for_seo && WP_LOC_Admin_Settings::fallback_untranslated_switcher_links_to_home();
    $keep_query_args = (bool) $args['query_args'];

    // Use raw home URL to avoid the home_url language prefix filter
    $home = rtrim( set_url_scheme( get_option( 'home' ) ), '/' );
    $build_home_url = static function ( string $code ) use ( $home, $default ): string {
        return $home . ( $code === $default ? '/' : "/{$code}/" );
    };
    $get_current_query_args = static function () use ( $keep_query_args ): array {
        if ( ! $keep_query_args ) {
            return [];
        }

        $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '/';
        $query = parse_url( $request_uri, PHP_URL_QUERY );

        if ( ! is_string( $query ) || $query === '' ) {
            return [];
        }

        $query_args = [];
        wp_parse_str( $query, $query_args );

        foreach ( [ 'lang', 'wp_loc_lang', 'wpml_lang', '_wpml_lang', 'icl_language', 'ICL_LANGUAGE_CODE' ] as $language_arg ) {
            unset( $query_args[ $language_arg ] );
        }

        // An empty `s` still matters: `?s=` is the (not yet submitted) search page, and dropping it
        // would send the switcher to the language home instead of the search page.
        return array_filter(
            $query_args,
            static fn( $value, $key ): bool => $key === 's' || ( $value !== null && $value !== '' ),
            ARRAY_FILTER_USE_BOTH
        );
    };
    // wp_parse_str() hands back decoded keys and values, and add_query_arg() does not encode them
    // again: a search for "a&b", "C++" or "#1" would otherwise split, turn into spaces or end the URL.
    $encode_query_args = static function ( array $query_args ) use ( &$encode_query_args ): array {
        $encoded = [];

        foreach ( $query_args as $key => $value ) {
            $encoded[ urlencode( (string) $key ) ] = is_array( $value ) ? $encode_query_args( $value ) : urlencode( (string) $value );
        }

        return $encoded;
    };
    $append_current_query_args = static function ( string $url ) use ( $get_current_query_args, $encode_query_args ): string {
        $query_args = $get_current_query_args();

        return empty( $query_args ) ? $url : add_query_arg( $encode_query_args( $query_args ), $url );
    };
    $get_clean_request_path = static function () use ( $active ): string {
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '/';
        $uri_path = trim( (string) parse_url( $request_uri, PHP_URL_PATH ), '/' );

        if ( $uri_path === '' ) {
            return '';
        }

        $segments = explode( '/', $uri_path );
        $uri_lang_prefix = array_key_exists( $segments[0] ?? '', $active ) ? $segments[0] : null;
        $clean_segments = $uri_lang_prefix ? array_slice( $segments, 1 ) : $segments;

        return trim( implode( '/', $clean_segments ), '/' );
    };
    $build_url_for_clean_path = static function ( string $code, string $clean_path ) use ( $home, $default, $append_current_query_args ): string {
        $prefix = ( $code === $default ) ? '' : $code;
        $full_path = trim( trim( $prefix . '/' . trim( $clean_path, '/' ), '/' ), '/' );
        $url = $home . ( $full_path ? '/' . $full_path . '/' : '/' );

        return $append_current_query_args( $url );
    };
    $add_pagination_to_url = static function ( string $url ): string {
        $paged = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );

        if ( $paged < 2 ) {
            return $url;
        }

        return trailingslashit( $url ) . user_trailingslashit( 'page/' . $paged, 'paged' );
    };
    $append_switcher_item = static function ( array &$switcher, string $code, array $data, string $url, bool $has_translation = true ) use ( $current, $hide_current, $hide_untranslated ) : void {
        if ( $hide_current && $code === $current ) {
            return;
        }

        if ( $hide_untranslated && ! $has_translation && $code !== $current ) {
            return;
        }

        $locale = $data['locale'] ?? $code;

        $switcher[] = [
            'code'            => $code,
            'locale'          => $locale,
            'active'          => $code === $current,
            'url'             => $url,
            'flag'            => WP_LOC_Languages::get_flag_url( $locale ),
            'name'            => WP_LOC_Languages::get_display_name( $code ),
            'has_translation' => $has_translation,
        ];
    };

    $switcher = [];

    // Front page
    if ( is_front_page() ) {
        foreach ( $active as $code => $data ) {
            $append_switcher_item( $switcher, $code, $data, $append_current_query_args( $build_home_url( $code ) ) );
        }
        return $switcher;
    }

    // Posts page configured via Settings > Reading
    if ( get_option( 'show_on_front' ) === 'page' && is_home() && ! is_front_page() ) {
        $posts_page_id = (int) get_option( 'page_for_posts' );

        foreach ( $active as $code => $data ) {
            $url = $build_home_url( $code );
            $translated_posts_page_id = $posts_page_id ? $db->get_element_translation( $posts_page_id, WP_LOC_DB::post_element_type( 'page' ), $code ) : 0;
            $target_page_id = $translated_posts_page_id ?: $posts_page_id;
            $has_translation = (bool) $translated_posts_page_id || $code === $current;

            if ( $target_page_id ) {
                $url = get_permalink( $target_page_id );
            }

            if ( ! $translated_posts_page_id && $fallback_to_home ) {
                $url = $build_home_url( $code );
            }

            $append_switcher_item( $switcher, $code, $data, $append_current_query_args( $add_pagination_to_url( $url ) ), $has_translation );
        }

        return $switcher;
    }

    // Term archives with translations
    if ( is_category() || is_tag() || is_tax() ) {
        $queried_term = get_queried_object();

        if ( $queried_term instanceof \WP_Term && WP_LOC_Terms::is_translatable( $queried_term->taxonomy ) ) {
            foreach ( $active as $code => $data ) {
                $url = $build_home_url( $code );

                // Ask the translation table directly. get_term_url_for_language()
                // answers with the language home page when a term has no sibling,
                // so its return value cannot tell "translated" from "missing".
                $translated_term_id = WP_LOC_Terms::get_term_translation( (int) $queried_term->term_id, $queried_term->taxonomy, $code );
                $has_translation = (bool) $translated_term_id || $code === $current;
                $translated_link = WP_LOC_Terms::get_term_url_for_language( (int) $queried_term->term_id, $queried_term->taxonomy, $code );

                if ( $translated_link ) {
                    $url = $append_current_query_args( $add_pagination_to_url( $translated_link ) );
                }

                $append_switcher_item( $switcher, $code, $data, $url, $has_translation );
            }

            return $switcher;
        }

        // A non-translatable taxonomy has one shared set of terms, and routing
        // resolves the same term under every language prefix. The archive
        // therefore exists in each language at the same path.
        if ( $queried_term instanceof \WP_Term ) {
            $clean_path = $get_clean_request_path();

            foreach ( $active as $code => $data ) {
                // $clean_path already carries any /page/N/ segment from the request.
                $append_switcher_item( $switcher, $code, $data, $build_url_for_clean_path( $code, $clean_path ) );
            }

            return $switcher;
        }
    }

    // Shared WordPress archive contexts: keep the same archive/search path under each language.
    if ( is_author() || is_search() || is_date() || is_post_type_archive() ) {
        $clean_path = $get_clean_request_path();

        if ( $clean_path !== '' || is_search() ) {
            foreach ( $active as $code => $data ) {
                $append_switcher_item( $switcher, $code, $data, $build_url_for_clean_path( $code, $clean_path ) );
            }

            return $switcher;
        }
    }

    // Singular posts with translations
    $current_post_id = get_queried_object_id();
    $post_type = get_post_type( $current_post_id );
    $element_type = $post_type ? WP_LOC_DB::post_element_type( $post_type ) : '';
    $trid = $current_post_id && $element_type ? $db->get_trid( $current_post_id, $element_type ) : null;

    if ( $trid ) {
        $translations = $db->get_element_translations( $trid, $element_type );

        $urls = [];
        foreach ( $translations as $slug => $row ) {
            if ( ! isset( $active[ $slug ] ) ) continue;

            $translated_post = get_post( $row->element_id );
            if ( ! $translated_post ) continue;

            // The page being viewed is always its own language's URL, though an attachment page
            // has the status inherit and a private post or a preview is not published either.
            if ( (int) $row->element_id !== $current_post_id && $translated_post->post_status !== 'publish' ) continue;

            $urls[ $slug ] = get_permalink( $row->element_id );
        }

        foreach ( $active as $code => $data ) {
            $has_translation = isset( $urls[ $code ] ) || $code === $current;
            $url = $urls[ $code ] ?? $build_home_url( $code );

            if ( ! isset( $urls[ $code ] ) && ! $fallback_to_home ) {
                $url = $home . ( $code === $default ? '/' : "/{$code}/" );
            }

            $append_switcher_item( $switcher, $code, $data, $append_current_query_args( $url ), $has_translation );
        }

        return $switcher;
    }

    // Fallback: replace language prefix in current URL
    $clean_path = $get_clean_request_path();

    // Nothing here identified a translation group, so whether the same path
    // resolves under another language prefix is unknown. A switcher may guess;
    // an annotation may not, and claiming a language a page does not have is
    // what makes several pages compete for one language. Self-reference only.
    if ( $for_seo ) {
        $data = $active[ $current ] ?? [];

        if ( $data ) {
            $append_switcher_item( $switcher, $current, $data, $build_url_for_clean_path( $current, $clean_path ) );
        }

        return $switcher;
    }

    foreach ( $active as $code => $data ) {
        $url = ( $fallback_to_home && ! empty( $clean_path ) )
            ? $build_home_url( $code )
            : $build_url_for_clean_path( $code, $clean_path );

        $append_switcher_item( $switcher, $code, $data, $url );
    }

    return $switcher;
}

/**
 * Get frontend language switcher HTML markup.
 */
function wp_loc_get_language_switcher_html(): string {
    $languages = wp_loc_get_lang_switcher();

    if ( empty( $languages ) ) {
        return '';
    }

    $show_flags = WP_LOC_Admin_Settings::show_switcher_flags();
    $show_names = WP_LOC_Admin_Settings::show_switcher_names();
    $html = '<ul class="languageSwitcher">';

    foreach ( $languages as $lang ) {
        $item_class = $lang['active'] ? ' class="active"' : '';

        $html .= '<li' . $item_class . '>';
        $html .= '<a href="' . esc_url( $lang['url'] ) . '">';

        if ( $show_flags && ! empty( $lang['flag'] ) ) {
            $html .= '<img src="' . esc_url( $lang['flag'] ) . '" alt="' . esc_attr( $lang['name'] ) . '" />';
            if ( $show_names ) {
                $html .= ' ';
            }
        }

        if ( $show_names ) {
            $html .= esc_html( $lang['name'] );
        } else {
            $html .= '<span class="screen-reader-text">' . esc_html( $lang['name'] ) . '</span>';
        }
        $html .= '</a>';
        $html .= '</li>';
    }

    $html .= '</ul>';

    return $html;
}

/**
 * Output frontend language switcher HTML markup.
 */
function wp_loc_the_language_switcher(): void {
    echo wp_loc_get_language_switcher_html();
}
