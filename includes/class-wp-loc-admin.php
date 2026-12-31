<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class WP_LOC_Admin {

    /** @var \WeakMap<\WP_Query, array{lang: string, element_type: string}> admin list queries and their language scope */
    private \WeakMap $language_scoped_queries;

    public function __construct() {
        $this->language_scoped_queries = new \WeakMap();

        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_bar_menu', [ $this, 'admin_bar_lang_switcher' ], 100 );
        add_action( 'admin_init', [ $this, 'handle_lang_switch' ] );
        add_action( 'admin_init', [ $this, 'sync_cookie_with_post' ] );
        add_action( 'pre_get_posts', [ $this, 'filter_posts_by_language' ] );
        add_action( 'add_meta_boxes', [ $this, 'add_translation_meta_box' ] );
        add_action( 'admin_init', [ $this, 'handle_create_translations' ] );
        add_filter( 'post_row_actions', [ $this, 'add_title_translate_action' ], 20, 2 );
        add_filter( 'page_row_actions', [ $this, 'add_title_translate_action' ], 20, 2 );
        add_action( 'wp_ajax_wp_loc_create_translation', [ $this, 'ajax_create_translation' ] );
        add_action( 'wp_ajax_wp_loc_refresh_metabox', [ $this, 'ajax_refresh_metabox' ] );
        add_action( 'wp_ajax_wp_loc_translate_post_title', [ $this, 'ajax_translate_post_title' ] );
        add_action( 'admin_init', [ $this, 'restrict_non_default_language_creation' ] );
        add_filter( 'get_sample_permalink_html', [ $this, 'add_lang_prefix_to_permalink' ], 10, 4 );
        add_filter( 'get_pages', [ $this, 'filter_pages_by_language' ] );
        add_filter( 'wp_link_query_args', [ $this, 'filter_link_query_by_language' ] );
        add_filter( 'wp_count_posts', [ $this, 'filter_count_posts' ], 10, 3 );
        add_action( 'current_screen', [ $this, 'filter_views_mine_count' ] );
        add_action( 'current_screen', [ $this, 'register_language_columns' ] );
        add_action( 'admin_footer-edit.php', [ $this, 'render_title_translate_modal' ] );
    }

    /**
     * Cache-busting version of a plugin CSS or JS file: its modification time.
     */
    public static function get_asset_version( string $file ): string {
        return file_exists( WP_LOC_PATH . $file ) ? (string) filemtime( WP_LOC_PATH . $file ) : WP_LOC_VERSION;
    }

    /**
     * Enqueue admin CSS and JS
     */
    public function enqueue_assets(): void {
        $screen = get_current_screen();
        $deps   = [ 'jquery' ];
        $admin_lang = self::get_admin_lang();
        $admin_locale = self::get_admin_locale();
        $gutenberg_languages = [];
        $gutenberg_title_translate = null;
        $classic_title_translate = null;
        $protected_category_term_ids = [];
        $hide_protected_term_delete_link = false;
        $disable_page_selects_message = '';
        $editing_post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;

        // Add wp-data dependency on post edit screens for Gutenberg metabox refresh
        if ( $screen && $editing_post_id && get_post( $editing_post_id ) ) {
            $editing_post = get_post( $editing_post_id );

            if ( $editing_post instanceof \WP_Post && $this->should_show_title_translate_for_post( $editing_post ) ) {
                $title_translate_config = [
                    'postId'      => $editing_post->ID,
                    'currentLang' => WP_LOC::instance()->db->get_element_language( $editing_post->ID, WP_LOC_DB::post_element_type( $editing_post->post_type ) ),
                    'targets'     => $this->get_title_translate_targets( $editing_post ),
                ];

                if ( $screen->is_block_editor() ) {
                    $gutenberg_title_translate = $title_translate_config;
                } else {
                    $classic_title_translate = $title_translate_config;
                }
            }
        }

        if ( $screen && $screen->is_block_editor() ) {
            $deps[] = 'wp-data';
            global $pagenow;
            $is_new_post_screen = $pagenow === 'post-new.php' && WP_LOC_Admin_Settings::is_translatable( (string) $screen->post_type );

            if ( $is_new_post_screen ) {
                $this->send_new_post_language_with_rest_requests( (string) $screen->post_type );
            }

            // A new post can switch its language only where new content may start in any language.
            if ( ( $editing_post_id && get_post( $editing_post_id ) ) || ( $is_new_post_screen && ! WP_LOC_Admin_Settings::should_restrict_new_content_to_default_language() ) ) {
                global $post;
                $base_url = remove_query_arg( [ 'paged', 'wp_loc_lang', 'wp_loc_new_post' ] );

                // After its first save the editor keeps these links, so they name the new post:
                // handle_lang_switch() then goes to its translation instead of another empty post.
                if ( $is_new_post_screen && $post instanceof \WP_Post ) {
                    $base_url = add_query_arg( 'wp_loc_new_post', $post->ID, $base_url );
                }

                foreach ( WP_LOC_Languages::get_active_languages() as $slug => $data ) {
                    $locale = $data['locale'] ?? $slug;

                    $gutenberg_languages[] = [
                        'code'   => $slug,
                        'name'   => WP_LOC_Languages::get_display_name( $slug ),
                        'flag'   => WP_LOC_Languages::get_flag_url( $locale ),
                        'url'    => $slug === $admin_lang ? '' : add_query_arg( 'wp_loc_lang', $slug, $base_url ),
                        'active' => $slug === $admin_lang,
                    ];
                }
            }
        }

        if ( $screen && $screen->id === 'options-reading' && $admin_lang !== WP_LOC_Languages::get_default_language() ) {
            $disable_page_selects_message = __( 'Auto-resolved from default language translation', 'wp-loc' );
        }

        if ( $screen && $screen->base === 'edit-tags' && ( $screen->taxonomy ?? '' ) === 'category' ) {
            foreach ( get_terms( [
                'taxonomy'   => 'category',
                'hide_empty' => false,
                'number'     => 0,
                'lang'       => 'all',
            ] ) as $term ) {
                if ( $term instanceof \WP_Term && WP_LOC_Terms::is_protected_term( (int) $term->term_id, 'category' ) ) {
                    $protected_category_term_ids[] = (int) $term->term_id;
                }
            }
        }

        if ( $screen && $screen->base === 'term' && isset( $_GET['tag_ID'], $_GET['taxonomy'] ) ) {
            $term_id = (int) $_GET['tag_ID'];
            $taxonomy = sanitize_key( $_GET['taxonomy'] );
            $hide_protected_term_delete_link = WP_LOC_Terms::is_protected_term( $term_id, $taxonomy );
        }

        wp_enqueue_style( 'wp-loc-admin', WP_LOC_URL . 'assets/css/admin.css', [], self::get_asset_version( 'assets/css/admin.css' ) );
        wp_enqueue_script( 'wp-loc-admin', WP_LOC_URL . 'assets/js/admin.js', $deps, self::get_asset_version( 'assets/js/admin.js' ), true );
        wp_localize_script( 'wp-loc-admin', 'wpLocAdmin', [
            'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'wp_loc_ajax' ),
            'adminLang'     => $admin_lang,
            'adminLangName' => WP_LOC_Languages::get_display_name( $admin_lang ),
            'adminLangFlag' => WP_LOC_Languages::get_flag_url( $admin_locale ),
            'gutenbergLanguages' => $gutenberg_languages,
            'gutenbergTitleTranslate' => $gutenberg_title_translate,
            'classicTitleTranslate' => $classic_title_translate,
            'browserTranslator' => WP_LOC_Admin_Settings::should_use_browser_translator(),
            'browserTranslatorTags' => WP_LOC_Admin_Settings::should_use_browser_translator() ? self::get_browser_translator_language_tags() : [],
            'disablePageSelectsMessage' => $disable_page_selects_message,
            'protectedCategoryTermIds' => $protected_category_term_ids,
            'hideProtectedTermDeleteLink' => $hide_protected_term_delete_link,
            'i18n' => [
                'requestFailed' => __( 'Request failed.', 'wp-loc' ),
                'browserTranslatorMissing' => __( "This browser has no built-in translator. Use desktop Chrome or turn the browser translator off in the AI settings.", 'wp-loc' ),
                'browserTranslatorPairMissing' => __( "Chrome's translator does not support this language pair.", 'wp-loc' ),
                'browserTranslatorDownloading' => __( 'Chrome is downloading the language model…', 'wp-loc' ),
                'editTranslation' => __( 'Edit translation', 'wp-loc' ),
                'translating' => __( 'Translating...', 'wp-loc' ),
                'previewRefreshed' => __( 'Preview refreshed.', 'wp-loc' ),
                'menuSyncComplete' => __( 'Menu sync complete.', 'wp-loc' ),
                'translateTitle' => __( 'Translate title', 'wp-loc' ),
                'translateTermName' => __( 'Translate term name', 'wp-loc' ),
                'chooseTargetLanguage' => __( 'Choose target language', 'wp-loc' ),
                'autoUpdateSlug' => __( 'Automatically update the slug from the translated title', 'wp-loc' ),
                'noTitleToTranslate' => __( 'There is no title to translate.', 'wp-loc' ),
                'noTermNameToTranslate' => __( 'There is no term name to translate.', 'wp-loc' ),
                'noAvailableTranslationTargets' => __( 'There are no available translation targets for this post.', 'wp-loc' ),
                'noAvailableTermTranslationTargets' => __( 'There are no available translation targets for this term.', 'wp-loc' ),
                'titleTranslateSuccess' => __( 'Title translated successfully.', 'wp-loc' ),
                'termNameTranslateSuccess' => __( 'Term name translated successfully.', 'wp-loc' ),
                'closeLabel' => __( 'Close', 'wp-loc' ),
                'confirmDeleteLanguage' => __( 'Delete this language? Its language files will also be removed from WordPress.', 'wp-loc' ),
                'confirmDeleteWpmlConfig' => __( 'Delete this legacy config file?', 'wp-loc' ),
            ],
        ] );
    }

    /**
     * The block editor keeps post-new.php as its URL until the first save, so its REST
     * requests name no post, and REST never gets the admin_lang cookie (path /wp-admin).
     * Send the new post's language with the requests that depend on it — the post's own
     * saves and autosaves, and the term requests of panels and blocks — as wp_loc_edit_lang.
     * The post's own GETs are left alone: they are preloaded, and the language does not
     * change what they return.
     */
    private function send_new_post_language_with_rest_requests( string $post_type ): void {
        global $post;

        if ( ! $post instanceof \WP_Post ) {
            return;
        }

        $lang = WP_LOC_Content::get_new_post_language( (int) $post->ID ) ?? self::get_admin_lang();
        $post_route = rest_get_route_for_post_type_items( $post_type );
        $write_routes = $post_route ? [ ltrim( $post_route, '/' ) . '/' . $post->ID ] : [];
        $term_routes = [];

        foreach ( WP_LOC_Terms::get_translatable_taxonomies() as $taxonomy ) {
            $taxonomy_route = rest_get_route_for_taxonomy_items( $taxonomy );

            if ( $taxonomy_route ) {
                $term_routes[] = ltrim( $taxonomy_route, '/' );
            }
        }

        wp_add_inline_script(
            'wp-api-fetch',
            sprintf(
                '( function ( lang, writeRoutes, termRoutes ) {
                    var targets = function ( path, routes ) {
                        return routes.some( function ( route ) {
                            return path === route || path.indexOf( route + "/" ) === 0 || path.indexOf( route + "?" ) === 0;
                        } );
                    };

                    wp.apiFetch.use( function ( options, next ) {
                        var path = typeof options.path === "string" ? options.path.replace( /^\//, "" ) : "";
                        var isRead = ( options.method || "GET" ).toUpperCase() === "GET";

                        if ( path && ( targets( path, termRoutes ) || ( ! isRead && targets( path, writeRoutes ) ) ) ) {
                            options = Object.assign( {}, options, {
                                path: options.path + ( options.path.indexOf( "?" ) === -1 ? "?" : "&" ) + "wp_loc_edit_lang=" + encodeURIComponent( lang )
                            } );
                        }

                        return next( options );
                    } );
                } )( %s, %s, %s );',
                wp_json_encode( $lang ),
                wp_json_encode( $write_routes ),
                wp_json_encode( $term_routes )
            ),
            'after'
        );
    }

    private function should_show_title_translate_for_post( \WP_Post $post ): bool {
        return WP_LOC_Admin_Settings::is_translatable( (string) $post->post_type );
    }

    public function add_title_translate_action( array $actions, \WP_Post $post ): array {
        if ( ! is_admin() || ! current_user_can( 'edit_post', $post->ID ) ) {
            return $actions;
        }

        if ( ! $this->should_show_title_translate_for_post( $post ) ) {
            return $actions;
        }

        $screen = get_current_screen();
        if ( ! $screen || $screen->base !== 'edit' ) {
            return $actions;
        }

        $db = WP_LOC::instance()->db;
        $targets = $this->get_title_translate_targets( $post );

        if ( empty( $targets ) ) {
            return $actions;
        }

        $actions['wp_loc_translate_title'] = sprintf(
            '<a href="#" class="wp-loc-translate-post-title" data-post-id="%1$d" data-current-title="%2$s" data-targets="%3$s">%4$s</a>',
            (int) $post->ID,
            esc_attr( $post->post_title ),
            esc_attr( wp_json_encode( $targets, JSON_UNESCAPED_UNICODE ) ),
            esc_html__( 'Translate title', 'wp-loc' )
        );

        return $actions;
    }

    private function get_title_translate_targets( \WP_Post $post ): array {
        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $trid = $db->get_trid( $post->ID, $element_type );

        if ( ! $trid ) {
            return [];
        }

        $current_lang = $db->get_element_language( $post->ID, $element_type );
        $translations = $db->get_element_translations( $trid, $element_type );
        $targets = [];

        foreach ( WP_LOC_Languages::get_active_languages() as $slug => $data ) {
            $target_post_id = $slug === $current_lang
                ? $post->ID
                : ( isset( $translations[ $slug ] ) ? (int) $translations[ $slug ]->element_id : 0 );

            if ( ! $target_post_id ) {
                continue;
            }

            $translated_post = get_post( $target_post_id );
            if ( ! $translated_post || ! current_user_can( 'edit_post', $translated_post->ID ) ) {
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

    public function render_title_translate_modal(): void {
        $screen = get_current_screen();

        if ( ! $screen || $screen->base !== 'edit' ) {
            return;
        }

        $post_type = $screen->post_type ?: 'post';
        if ( ! WP_LOC_Admin_Settings::is_translatable( $post_type ) ) {
            return;
        }
        ?>
        <div class="wp-loc-title-translate-modal" hidden>
            <div class="wp-loc-title-translate-modal__backdrop"></div>
            <div class="wp-loc-title-translate-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="wp-loc-title-translate-modal-title">
                <button type="button" class="wp-loc-title-translate-modal__close" aria-label="<?php echo esc_attr__( 'Close', 'wp-loc' ); ?>">×</button>
                <h2 id="wp-loc-title-translate-modal-title"><?php esc_html_e( 'Translate title', 'wp-loc' ); ?></h2>
                <p class="wp-loc-title-translate-modal__description"><?php esc_html_e( 'Choose target language', 'wp-loc' ); ?></p>
                <div class="wp-loc-title-translate-modal__targets"></div>
                <label class="wp-loc-title-translate-modal__slug-toggle">
                    <input type="checkbox" class="wp-loc-title-translate-update-slug" checked />
                    <span><?php esc_html_e( 'Automatically update the slug from the translated title', 'wp-loc' ); ?></span>
                </label>
                <div class="wp-loc-title-translate-modal__status" aria-live="polite"></div>
            </div>
        </div>
        <?php
    }

    /**
     * Get admin-selected language slug (from cookie)
     */
    public static function get_admin_lang(): string {
        $active = WP_LOC_Languages::get_active_languages();
        $cookie_locale = $_COOKIE['admin_lang'] ?? null;

        if ( $cookie_locale ) {
            foreach ( $active as $slug => $data ) {
                if ( ( $data['locale'] ?? '' ) === $cookie_locale ) {
                    return $slug;
                }
            }
        }

        return WP_LOC_Languages::get_default_language();
    }

    /**
     * Get admin-selected locale (from cookie)
     */
    public static function get_admin_locale(): string {
        return $_COOKIE['admin_lang'] ?? WP_LOC_Languages::get_language_locale( WP_LOC_Languages::get_default_language() );
    }

    /**
     * Admin bar language switcher
     */
    public function admin_bar_lang_switcher( $wp_admin_bar ): void {
        if ( ! is_admin() ) return;

        $active = WP_LOC_Languages::get_active_languages();
        if ( count( $active ) < 2 ) return;

        $selected_slug = self::get_admin_lang();
        $selected_locale = $active[ $selected_slug ]['locale'] ?? $selected_slug;
        $selected_flag = WP_LOC_Languages::get_flag_url( $selected_locale );

        $wp_admin_bar->add_node( [
            'id'    => 'wp_loc_lang_switcher',
            'title' => '<img src="' . esc_url( $selected_flag ) . '" />' . esc_html( WP_LOC_Languages::get_display_name( $selected_slug ) ),
            'meta'  => [ 'class' => 'wp-loc-lang-switcher' ],
        ] );

        foreach ( $active as $slug => $data ) {
            if ( $slug === $selected_slug ) continue;

            $locale = $data['locale'] ?? $slug;
            $flag = WP_LOC_Languages::get_flag_url( $locale );
            $url = add_query_arg( 'wp_loc_lang', $slug, remove_query_arg( 'paged' ) );

            $wp_admin_bar->add_node( [
                'id'     => 'wp_loc_lang_' . $slug,
                'title'  => '<img src="' . esc_url( $flag ) . '" />' . esc_html( WP_LOC_Languages::get_display_name( $slug ) ),
                'parent' => 'wp_loc_lang_switcher',
                'href'   => esc_url( $url ),
            ] );
        }
    }

    /**
     * Handle admin language switch
     */
    public function handle_lang_switch(): void {
        if ( ! isset( $_GET['wp_loc_lang'] ) ) return;

        $slug = sanitize_text_field( $_GET['wp_loc_lang'] );
        $active = WP_LOC_Languages::get_active_languages();

        if ( ! isset( $active[ $slug ] ) ) return;

        $locale = $active[ $slug ]['locale'] ?? $slug;
        setcookie( 'admin_lang', $locale, time() + DAY_IN_SECONDS * 30, ADMIN_COOKIE_PATH, COOKIE_DOMAIN );
        $_COOKIE['admin_lang'] = $locale;

        // If editing a post, redirect to its translation
        if ( isset( $_GET['post'], $_GET['action'] ) && $_GET['action'] === 'edit' ) {
            $post_id = (int) $_GET['post'];
            $post_type = get_post_type( $post_id );
            $element_type = WP_LOC_DB::post_element_type( $post_type );

            $translated_id = WP_LOC::instance()->db->get_element_translation( $post_id, $element_type, $slug );

            if ( $translated_id ) {
                wp_redirect( admin_url( 'post.php?post=' . $translated_id . '&action=edit' ) );
                exit;
            }
        }

        // The block editor's switcher on post-new.php, used after the new post was saved
        if ( isset( $_GET['wp_loc_new_post'] ) ) {
            $new_post = get_post( (int) $_GET['wp_loc_new_post'] );

            if ( $new_post instanceof \WP_Post && $new_post->post_status !== 'auto-draft' && current_user_can( 'edit_post', $new_post->ID ) ) {
                $translated_id = WP_LOC::instance()->db->get_element_translation( $new_post->ID, WP_LOC_DB::post_element_type( $new_post->post_type ), $slug );

                wp_redirect( admin_url( 'post.php?post=' . ( $translated_id ?: $new_post->ID ) . '&action=edit' ) );
                exit;
            }
        }

        // If editing a term, redirect to its translation
        if ( isset( $_GET['tag_ID'], $_GET['taxonomy'] ) ) {
            $term_id = (int) $_GET['tag_ID'];
            $taxonomy = sanitize_key( $_GET['taxonomy'] );

            if ( WP_LOC_Terms::is_translatable( $taxonomy ) ) {
                $translated_term_id = WP_LOC_Terms::get_term_translation( $term_id, $taxonomy, $slug );

                if ( $translated_term_id && $translated_term_id !== $term_id ) {
                    wp_redirect( WP_LOC_Terms::get_admin_edit_term_url( $translated_term_id, $taxonomy ) );
                    exit;
                }

                wp_redirect( WP_LOC_Terms::get_admin_edit_term_url( $term_id, $taxonomy ) );
                exit;
            }
        }

        // If on nav-menus.php, redirect to the menu translation in the selected admin language.
        global $pagenow;
        if ( $pagenow === 'nav-menus.php' ) {
            $menu_id = isset( $_GET['menu'] ) ? (int) $_GET['menu'] : 0;

            if ( ! $menu_id ) {
                $recently_edited = (int) get_user_option( 'nav_menu_recently_edited' );
                if ( $recently_edited && is_nav_menu( $recently_edited ) ) {
                    $menu_id = $recently_edited;
                }
            }

            if ( $menu_id && is_nav_menu( $menu_id ) ) {
                $term_taxonomy_id = WP_LOC_Terms::get_term_taxonomy_id( $menu_id, 'nav_menu' );
                $element_type = WP_LOC_DB::tax_element_type( 'nav_menu' );
                $target_menu_id = 0;

                if ( $term_taxonomy_id ) {
                    $translated_term_taxonomy_id = WP_LOC::instance()->db->get_element_translation( $term_taxonomy_id, $element_type, $slug );

                    if ( $translated_term_taxonomy_id ) {
                        $target_menu_id = (int) WP_LOC_Terms::get_term_id_from_taxonomy_id( $translated_term_taxonomy_id, 'nav_menu' );
                    }
                }

                if ( $target_menu_id ) {
                    wp_redirect( admin_url( 'nav-menus.php?menu=' . $target_menu_id ) );
                    exit;
                }

                wp_redirect( add_query_arg(
                    [
                        'action'                => 'edit',
                        'menu'                  => 0,
                        'wp_loc_menu_lang'      => $slug,
                        'wp_loc_nav_menu_trid'  => $term_taxonomy_id ? WP_LOC::instance()->db->get_trid( $term_taxonomy_id, $element_type ) : null,
                        'wp_loc_translation_of' => $menu_id,
                    ],
                    admin_url( 'nav-menus.php' )
                ) );
                exit;
            }
        }

        wp_redirect( remove_query_arg( [ 'wp_loc_lang', 'wp_loc_new_post' ] ) );
        exit;
    }

    /**
     * Sync admin_lang cookie when editing a post
     */
    public function sync_cookie_with_post(): void {
        global $pagenow;

        if ( $pagenow === 'term.php' && isset( $_GET['tag_ID'], $_GET['taxonomy'] ) ) {
            $term_id = (int) $_GET['tag_ID'];
            $taxonomy = sanitize_key( $_GET['taxonomy'] );

            if ( WP_LOC_Terms::is_translatable( $taxonomy ) ) {
                $lang = WP_LOC_Terms::get_term_language( $term_id, $taxonomy );

                if ( $lang ) {
                    $locale = WP_LOC_Languages::get_language_locale( $lang );

                    if ( ! isset( $_COOKIE['admin_lang'] ) || $_COOKIE['admin_lang'] !== $locale ) {
                        setcookie( 'admin_lang', $locale, time() + DAY_IN_SECONDS * 30, ADMIN_COOKIE_PATH, COOKIE_DOMAIN );
                        $_COOKIE['admin_lang'] = $locale;
                    }
                }
            }

            return;
        }

        if ( $pagenow !== 'post.php' || ! isset( $_GET['post'] ) ) return;

        $post_id = (int) $_GET['post'];
        $post = get_post( $post_id );
        if ( ! $post ) return;

        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $lang = WP_LOC::instance()->db->get_element_language( $post_id, $element_type );
        if ( ! $lang ) return;

        $locale = WP_LOC_Languages::get_language_locale( $lang );

        if ( ! isset( $_COOKIE['admin_lang'] ) || $_COOKIE['admin_lang'] !== $locale ) {
            setcookie( 'admin_lang', $locale, time() + DAY_IN_SECONDS * 30, ADMIN_COOKIE_PATH, COOKIE_DOMAIN );
            $_COOKIE['admin_lang'] = $locale;
        }
    }

    /**
     * Filter post list by current admin language
     */
    public function filter_posts_by_language( \WP_Query $query ): void {
        // The list query can run more than once in a request (WP_Posts_List_Table::prepare_items()
        // calls wp_edit_posts_query() again); each run is scoped afresh, with the language of the
        // moment, instead of stacking a second JOIN on the first.
        unset( $this->language_scoped_queries[ $query ] );

        if ( ! is_admin() || ! $query->is_main_query() ) return;

        $screen = get_current_screen();
        if ( ! $screen || ! in_array( $screen->base, [ 'edit' ], true ) ) return;

        $post_type = $query->get( 'post_type' ) ?: 'post';
        if ( is_array( $post_type ) ) $post_type = $post_type[0];

        if ( ! WP_LOC_Admin_Settings::is_translatable( $post_type ) ) return;

        $this->language_scoped_queries[ $query ] = [
            'lang'         => WP_LOC_DB::to_db_language_code( self::get_admin_lang() ) ?: self::get_admin_lang(),
            'element_type' => WP_LOC_DB::post_element_type( $post_type ),
        ];

        // Added on first use, as the per-query closures before them were: after the posts_join and
        // posts_where callbacks that other code registered at the same priority up to that point.
        if ( ! has_filter( 'posts_where', [ $this, 'where_post_language' ] ) ) {
            add_filter( 'posts_join', [ $this, 'join_post_language' ], 10, 2 );
            add_filter( 'posts_where', [ $this, 'where_post_language' ], 10, 2 );
        }
    }

    public function join_post_language( $join, \WP_Query $query ) {
        if ( ! isset( $this->language_scoped_queries[ $query ] ) ) {
            return $join;
        }

        global $wpdb;
        $table = WP_LOC::instance()->db->get_table();
        $element_type = $this->language_scoped_queries[ $query ]['element_type'];

        return $join . " LEFT JOIN {$table} AS wp_loc_t ON {$wpdb->posts}.ID = wp_loc_t.element_id AND wp_loc_t.element_type = '" . esc_sql( $element_type ) . "'";
    }

    public function where_post_language( $where, \WP_Query $query ) {
        if ( ! isset( $this->language_scoped_queries[ $query ] ) ) {
            return $where;
        }

        global $wpdb;

        return $where . $wpdb->prepare(
            " AND (wp_loc_t.language_code = %s OR wp_loc_t.language_code IS NULL)",
            $this->language_scoped_queries[ $query ]['lang']
        );
    }

    /**
     * Keep the native Insert/edit Link modal scoped to the current editor language.
     */
    public function filter_link_query_by_language( array $query ): array {
        if ( ! is_admin() ) {
            return $query;
        }

        $post_types = $this->get_link_query_post_types( $query );
        $has_translatable_post_type = false;

        foreach ( $post_types as $post_type ) {
            if ( WP_LOC_Admin_Settings::is_translatable( $post_type ) ) {
                $has_translatable_post_type = true;
                break;
            }
        }

        if ( ! $has_translatable_post_type ) {
            return $query;
        }

        $lang = ! empty( $query['lang'] ) && is_scalar( $query['lang'] )
            ? WP_LOC_Routing::normalize_language_context( (string) $query['lang'] )
            : $this->get_link_query_context_language();

        if ( ! $lang || $lang === 'all' ) {
            return $query;
        }

        $query['lang'] = $lang;
        $query['suppress_filters'] = false;

        return $query;
    }

    private function get_link_query_post_types( array $query ): array {
        $post_type = $query['post_type'] ?? [];

        if ( empty( $post_type ) || $post_type === 'any' ) {
            $post_type = get_post_types( [ 'public' => true ], 'names' );
        }

        if ( is_string( $post_type ) ) {
            $post_type = [ $post_type ];
        }

        if ( ! is_array( $post_type ) ) {
            return [];
        }

        return array_values( array_filter( array_map( 'sanitize_key', $post_type ) ) );
    }

    private function get_link_query_context_language(): ?string {
        $request_language = $this->get_language_from_request_args( $_REQUEST );

        if ( $request_language ) {
            return $request_language;
        }

        $request_context_language = $this->get_language_from_context_args( $_REQUEST );

        if ( $request_context_language ) {
            return $request_context_language;
        }

        $referer_context_language = $this->get_language_from_context_args( $this->get_referer_query_args() );

        if ( $referer_context_language ) {
            return $referer_context_language;
        }

        return self::get_admin_lang();
    }

    private function get_language_from_request_args( array $args ): ?string {
        foreach ( [ 'wp_loc_edit_lang', 'wpml_edit_lang', 'wp_loc_lang', 'lang', 'wpml_lang', '_wpml_lang' ] as $key ) {
            if ( empty( $args[ $key ] ) || ! is_scalar( $args[ $key ] ) ) {
                continue;
            }

            $language = WP_LOC_Routing::normalize_language_context( sanitize_text_field( wp_unslash( (string) $args[ $key ] ) ) );

            if ( $language ) {
                return $language;
            }
        }

        return null;
    }

    private function get_language_from_context_args( array $args ): ?string {
        foreach ( [ '_acf_post_id', 'post_id', 'post', 'post_ID' ] as $key ) {
            if ( empty( $args[ $key ] ) || ! is_numeric( $args[ $key ] ) ) {
                continue;
            }

            $language = $this->get_post_context_language( (int) $args[ $key ] );

            if ( $language ) {
                return $language;
            }
        }

        if ( ! empty( $args['tag_ID'] ) && ! empty( $args['taxonomy'] ) && is_numeric( $args['tag_ID'] ) && is_scalar( $args['taxonomy'] ) ) {
            $taxonomy = sanitize_key( wp_unslash( (string) $args['taxonomy'] ) );

            if ( $taxonomy && WP_LOC_Terms::is_translatable( $taxonomy ) ) {
                return WP_LOC_Terms::get_term_language( (int) $args['tag_ID'], $taxonomy );
            }
        }

        return null;
    }

    private function get_post_context_language( int $post_id ): ?string {
        $post = get_post( $post_id );

        if ( ! $post instanceof \WP_Post || ! WP_LOC_Admin_Settings::is_translatable( (string) $post->post_type ) ) {
            return null;
        }

        return WP_LOC::instance()->db->get_element_language( $post_id, WP_LOC_DB::post_element_type( (string) $post->post_type ) );
    }

    private function get_referer_query_args(): array {
        $referer = wp_get_referer();

        if ( ! $referer && ! empty( $_SERVER['HTTP_REFERER'] ) && is_scalar( $_SERVER['HTTP_REFERER'] ) ) {
            $referer = wp_unslash( (string) $_SERVER['HTTP_REFERER'] );
        }

        if ( ! $referer ) {
            return [];
        }

        $query = wp_parse_url( $referer, PHP_URL_QUERY );

        if ( ! is_string( $query ) || $query === '' ) {
            return [];
        }

        parse_str( $query, $args );

        return is_array( $args ) ? $args : [];
    }

    /**
     * Add translation meta box to post editor
     */
    public function add_translation_meta_box(): void {
        $post_types = apply_filters( 'wp_loc_translatable_post_types', [ 'post', 'page' ] );

        foreach ( $post_types as $post_type ) {
            add_meta_box(
                'wp_loc_translations',
                __( 'Translations', 'wp-loc' ),
                [ $this, 'render_translation_meta_box' ],
                $post_type,
                'side',
                'high'
            );
        }
    }

    /**
     * Render translation meta box
     */
    public function render_translation_meta_box( \WP_Post $post ): void {
        // Don't show for unsaved posts, only the language the new post will be saved in
        if ( $post->post_status === 'auto-draft' ) {
            $new_post_lang = WP_LOC_Content::get_new_post_language( $post->ID ) ?? self::get_admin_lang();

            /* translators: %s: language name */
            echo '<p class="wp-loc-metabox-message">' . esc_html( sprintf( __( 'This post will be created in %s.', 'wp-loc' ), WP_LOC_Languages::get_display_name( $new_post_lang ) ) ) . '</p>';
            echo '<p class="wp-loc-metabox-message">' . esc_html__( 'Save the post first to manage translations.', 'wp-loc' ) . '</p>';
            return;
        }

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $trid = $db->get_trid( $post->ID, $element_type );

        // No trid yet — post not registered, translations will be created on save
        if ( ! $trid ) {
            $url = add_query_arg( [
                'wp_loc_create_translations' => 1,
                '_wpnonce' => wp_create_nonce( 'wp_loc_create_translations_' . $post->ID ),
                'post'     => $post->ID,
            ] );
            echo '<a href="' . esc_url( $url ) . '" class="button button-primary wp-loc-create-translations">' . esc_html__( 'Create translations', 'wp-loc' ) . '</a>';
            return;
        }

        $translations = $db->get_element_translations( $trid, $element_type );

        // If some languages are missing translations, show create button
        $active = WP_LOC_Languages::get_active_languages();
        $missing = false;
        foreach ( array_keys( $active ) as $slug ) {
            if ( ! isset( $translations[ $slug ] ) ) {
                $missing = true;
                break;
            }
        }
        if ( $missing ) {
            $url = add_query_arg( [
                'wp_loc_create_translations' => 1,
                '_wpnonce' => wp_create_nonce( 'wp_loc_create_translations_' . $post->ID ),
                'post'     => $post->ID,
            ] );
            echo '<a href="' . esc_url( $url ) . '" class="button wp-loc-create-translations wp-loc-create-translations-gap">' . esc_html__( 'Create translations', 'wp-loc' ) . '</a>';
        }
        $current_lang = $db->get_element_language( $post->ID, $element_type );

        echo '<ul class="wp-loc-translations-list">';
        foreach ( $active as $slug => $data ) {
            $locale = $data['locale'] ?? $slug;
            $flag = WP_LOC_Languages::get_flag_url( $locale );
            $is_active = ( $slug === $current_lang );
            $has_translation = isset( $translations[ $slug ] );
            $translated_post = $has_translation ? get_post( $translations[ $slug ]->element_id ) : null;
            $edit_link = $has_translation ? get_edit_post_link( $translations[ $slug ]->element_id ) : '';
            $status = $translated_post ? $translated_post->post_status : '';

            $li_class = $is_active ? ' class="wp-loc-lang-active"' : '';

            echo '<li' . $li_class . '>';

            if ( $has_translation ) {
                $is_published = $translated_post && $translated_post->post_status === 'publish';
                $icon_class = $is_published ? 'wp-loc-t-published' : 'wp-loc-t-draft';
                $flag_img = '<img class="wp-loc-flag" src="' . esc_url( $flag ) . '" alt="" />';
                $pencil = '<span class="wp-loc-pencil">✎</span>';

                echo '<a href="' . esc_url( $edit_link ) . '" class="wp-loc-metabox-link" title="' . esc_attr__( 'Edit translation', 'wp-loc' ) . '">';
                echo '<span class="wp-loc-t ' . esc_attr( $icon_class ) . '" aria-hidden="true">' . $flag_img . $pencil . '</span>';
                echo '<span class="wp-loc-metabox-link-text">' . esc_html( WP_LOC_Languages::get_display_name( $slug ) ) . '</span>';
                echo '</a>';
            } else {
                echo '<img class="wp-loc-flag-small" src="' . esc_url( $flag ) . '" alt="" />';
                echo '<span class="wp-loc-lang-name-missing">' . esc_html( WP_LOC_Languages::get_display_name( $slug ) ) . '</span>';
                echo '<button type="button" class="button button-small wp-loc-create-single-translation" data-post-id="' . esc_attr( $post->ID ) . '" data-lang="' . esc_attr( $slug ) . '">';
                echo '+';
                echo '</button>';
            }

            if ( $is_active ) {
                echo '<span class="wp-loc-status-active">&#9679;</span>';
            } elseif ( $status ) {
                $status_label = $status === 'publish' ? '&#10003;' : ucfirst( $status );
                $status_class = $status === 'publish' ? 'wp-loc-status-published' : 'wp-loc-status-draft';
                echo '<span class="' . $status_class . '">' . $status_label . '</span>';
            }

            echo '</li>';
        }
        echo '</ul>';
    }

    /**
     * Handle create translations action
     */
    public function handle_create_translations(): void {
        if ( ! isset( $_GET['wp_loc_create_translations'], $_GET['_wpnonce'], $_GET['post'] ) ) return;

        $post_id = (int) $_GET['post'];
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        if ( ! wp_verify_nonce( $_GET['_wpnonce'], 'wp_loc_create_translations_' . $post_id ) ) return;

        WP_LOC::instance()->content->create_translations( $post_id );

        wp_redirect( admin_url( 'post.php?post=' . $post_id . '&action=edit' ) );
        exit;
    }

    /**
     * AJAX: create a single translation for a specific language
     */
    public function ajax_create_translation(): void {
        check_ajax_referer( 'wp_loc_ajax', 'nonce' );

        $post_id   = (int) ( $_POST['post_id'] ?? 0 );
        $lang_slug = sanitize_text_field( $_POST['lang'] ?? '' );

        if ( ! $post_id || ! $lang_slug ) {
            wp_send_json_error( [ 'message' => 'Missing parameters' ] );
        }

        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied' ] );
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            wp_send_json_error( [ 'message' => 'Post not found' ] );
        }

        $db           = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $current_lang = $db->get_element_language( $post_id, $element_type );
        $trid         = $db->get_trid( $post_id, $element_type );

        if ( ! $trid ) {
            $trid = $db->set_element_language( $post_id, $element_type, $current_lang ?: wp_loc_get_admin_lang() );
        }

        // Check if translation already exists
        $existing = $db->get_element_translations( $trid, $element_type );
        if ( isset( $existing[ $lang_slug ] ) ) {
            $existing_id = (int) $existing[ $lang_slug ]->element_id;
            wp_send_json_success( [
                'edit_url' => get_edit_post_link( $existing_id, 'raw' ),
                'status'   => get_post_status( $existing_id ),
            ] );
        }

        // Create the translation draft
        $content      = WP_LOC::instance()->content;
        $meta         = get_post_meta( $post_id );
        $thumbnail_id = get_post_thumbnail_id( $post_id );

        // The copy is registered by hand below, so WP-LOC's own save hooks stay out of it:
        // otherwise the slug-fix save ran the group sync FROM the half-made copy and replaced
        // the terms of every member, the source included, with core's default category.
        WP_LOC_Content::$suspend_new_post_registration = true;

        try {
            // Slashed: wp_insert_post() and add_post_meta() unslash, and these values come from the
            // database (see WP_LOC_Content::create_translations()).
            $duplicate_id = wp_insert_post( wp_slash( [
                'post_title'    => $post->post_title,
                'post_content'  => $post->post_content,
                'post_excerpt'  => $post->post_excerpt,
                'post_status'   => $post->post_status,
                'post_type'     => $post->post_type,
                'post_parent'   => $content->get_translated_parent_id( $post, $lang_slug ),
                'menu_order'    => $post->menu_order,
                'post_password' => $post->post_password,
                'post_author'   => $post->post_author,
                'post_date'     => $post->post_date,
                'post_date_gmt' => $post->post_date_gmt,
            ] ) );

            if ( $duplicate_id && ! is_wp_error( $duplicate_id ) ) {
                $source_lang = $current_lang ?: wp_loc_get_admin_lang();
                $db->set_element_language( $duplicate_id, $element_type, $lang_slug, $trid, $source_lang );

                // Copy meta — before the slug-fix save, for the same reason as in
                // WP_LOC_Content::create_translations(): save_post hooks on the registered
                // translation must already see the source meta.
                foreach ( $meta as $key => $values ) {
                    if ( str_starts_with( $key, '_wp_loc_' ) ) continue;
                    if ( $key === '_edit_lock' || $key === '_edit_last' ) continue;

                    foreach ( $values as $value ) {
                        add_post_meta( $duplicate_id, $key, wp_slash( maybe_unserialize( $value ) ) );
                    }
                }

                if ( $thumbnail_id ) {
                    $attachment_element_type = WP_LOC_DB::post_element_type( 'attachment' );
                    $translated_thumb = $db->get_element_translation( (int) $thumbnail_id, $attachment_element_type, $lang_slug );
                    set_post_thumbnail( $duplicate_id, $translated_thumb ?: $thumbnail_id );
                }

                // Fix slug — wp_insert_post may have added "-2" because icl_translations
                // registration happens after insert; now that language is set, re-apply original slug
                wp_update_post( [
                    'ID'        => $duplicate_id,
                    'post_name' => $post->post_name,
                ] );
            }
        } finally {
            WP_LOC_Content::$suspend_new_post_registration = false;
        }

        if ( ! $duplicate_id || is_wp_error( $duplicate_id ) ) {
            wp_send_json_error( [ 'message' => 'Failed to create post' ] );
        }

        $content->sync_terms_to_translation( $post_id, $duplicate_id, $lang_slug );

        /** This action is documented in includes/class-wp-loc-content.php */
        do_action( 'wp_loc_translation_created', $duplicate_id, $post_id, $lang_slug, $source_lang );

        wp_send_json_success( [
            'edit_url' => get_edit_post_link( $duplicate_id, 'raw' ),
            'status'   => get_post_status( $duplicate_id ),
        ] );
    }

    /**
     * AJAX: refresh translation metabox HTML
     */
    public function ajax_refresh_metabox(): void {
        check_ajax_referer( 'wp_loc_ajax', 'nonce' );

        $post_id = (int) ( $_POST['post_id'] ?? 0 );
        if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error();
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            wp_send_json_error();
        }

        ob_start();
        $this->render_translation_meta_box( $post );
        wp_send_json_success( [ 'html' => ob_get_clean() ] );
    }

    /**
     * The text the browser translator sent with a translate request, or null when the request
     * should be translated on the server. Only honoured while the browser translator setting is on.
     */
    public static function get_browser_translation( string $field ): ?string {
        if ( ! WP_LOC_Admin_Settings::should_use_browser_translator() || ! isset( $_POST[ $field ] ) || ! is_scalar( $_POST[ $field ] ) ) {
            return null;
        }

        $text = sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) );

        return $text !== '' ? $text : null;
    }

    /**
     * BCP 47 language tags for Chrome's Translator API, by WP-LOC slug: the primary subtag of the
     * locale (uk, en, ru, uz), Chinese split into zh and zh-Hant. Filter: wp_loc_browser_translator_language_tag.
     */
    private static function get_browser_translator_language_tags(): array {
        $tags = [];

        foreach ( WP_LOC_Languages::get_active_languages() as $slug => $data ) {
            $locale = (string) ( $data['locale'] ?? $slug );
            $tag = in_array( $locale, [ 'zh_TW', 'zh_HK' ], true ) ? 'zh-Hant' : strtolower( strtok( $locale, '_-' ) );
            $tags[ $slug ] = (string) apply_filters( 'wp_loc_browser_translator_language_tag', $tag, $slug, $locale );
        }

        return $tags;
    }

    public function ajax_translate_post_title(): void {
        check_ajax_referer( 'wp_loc_ajax', 'nonce' );

        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $target_lang = isset( $_POST['target_lang'] ) ? sanitize_key( (string) $_POST['target_lang'] ) : '';
        $should_update_slug = ! isset( $_POST['update_slug'] ) || rest_sanitize_boolean( $_POST['update_slug'] );
        $editor_context = ! empty( $_POST['editor_context'] ) && rest_sanitize_boolean( $_POST['editor_context'] );
        $current_post_only = ! empty( $_POST['current_post_only'] ) && rest_sanitize_boolean( $_POST['current_post_only'] );

        if ( ! $post_id || ! $target_lang ) {
            wp_send_json_error( [ 'message' => __( 'Missing required parameters.', 'wp-loc' ) ], 400 );
        }

        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to do that.', 'wp-loc' ) ], 403 );
        }

        $post = get_post( $post_id );
        if ( ! $post || ! WP_LOC_Admin_Settings::is_translatable( $post->post_type ) ) {
            wp_send_json_error( [ 'message' => __( 'Post not found.', 'wp-loc' ) ], 404 );
        }

        $source_title = trim( (string) $post->post_title );
        if ( $source_title === '' ) {
            wp_send_json_error( [ 'message' => __( 'There is no title to translate.', 'wp-loc' ) ], 400 );
        }

        $db = WP_LOC::instance()->db;
        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $source_lang = $db->get_element_language( $post_id, $element_type );

        if ( ! $source_lang ) {
            wp_send_json_error( [ 'message' => __( 'Source post language was not found.', 'wp-loc' ) ], 400 );
        }

        $translated_post_id = $current_post_only
            ? $post_id
            : (
                $source_lang === $target_lang
                    ? $post_id
                    : (int) $db->get_element_translation( $post_id, $element_type, $target_lang )
            );

        if ( ! $translated_post_id ) {
            wp_send_json_error( [ 'message' => __( 'Translation post was not found for the selected language.', 'wp-loc' ) ], 404 );
        }

        if ( ! current_user_can( 'edit_post', $translated_post_id ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to edit the translation post.', 'wp-loc' ) ], 403 );
        }

        $translated_post = get_post( $translated_post_id );
        if ( ! $translated_post ) {
            wp_send_json_error( [ 'message' => __( 'Translation post was not found for the selected language.', 'wp-loc' ) ], 404 );
        }

        $translated_title = self::get_browser_translation( 'translated_title' )
            ?? WP_LOC_AI::translate_content( $source_title, WP_LOC_AI::get_target_language_name( $target_lang ) );
        $translated_title = trim( wp_strip_all_tags( $translated_title ) );

        if ( $translated_title === '' ) {
            wp_send_json_error( [ 'message' => __( 'Title translation failed.', 'wp-loc' ) ], 500 );
        }

        $new_slug = (string) $post->post_name;

        if ( $should_update_slug ) {
            $new_slug = sanitize_title( $translated_title );
            $new_slug = wp_unique_post_slug(
                $new_slug,
                $post_id,
                (string) $post->post_status,
                (string) $post->post_type,
                (int) $post->post_parent
            );
        }

        if ( $editor_context ) {
            wp_send_json_success(
                [
                    'message'      => __( 'Title translated successfully.', 'wp-loc' ),
                    'new_title'    => $translated_title,
                    'new_slug'     => $new_slug,
                    'slug_updated' => $should_update_slug,
                    'target_lang'  => $target_lang,
                    'editor_only'  => true,
                ]
            );
        }

        $result = wp_update_post(
            wp_slash( [
                'ID'         => $translated_post_id,
                'post_title' => $translated_title,
            ] ),
            true
        );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ], 500 );
        }

        if ( $should_update_slug ) {
            $new_slug = sanitize_title( $translated_title );
            $new_slug = wp_unique_post_slug(
                $new_slug,
                $translated_post_id,
                (string) $translated_post->post_status,
                (string) $translated_post->post_type,
                (int) $translated_post->post_parent
            );

            wp_update_post(
                [
                    'ID'        => $translated_post_id,
                    'post_name' => $new_slug,
                ]
            );
        }

        wp_send_json_success(
            [
                'message'    => __( 'Title translated successfully.', 'wp-loc' ),
                'new_title'  => $translated_title,
                'new_slug'   => $new_slug,
                'slug_updated' => $should_update_slug,
                'target_lang'=> $target_lang,
                'edit_url'   => get_edit_post_link( $translated_post_id, 'raw' ),
            ]
        );
    }

    /**
     * Block creating new content when admin language is not default
     */
    public function restrict_non_default_language_creation(): void {
        $admin_lang = self::get_admin_lang();
        $default_lang = WP_LOC_Languages::get_default_language();

        if ( $admin_lang === $default_lang ) return;

        global $pagenow;

        // Nav menus start in the default language whatever the setting: Menu Sync and theme
        // locations treat the default-language menu as the master of its group.
        if ( $pagenow === 'nav-menus.php' ) {
            $this->restrict_non_default_language_menu_creation();
            return;
        }

        // The Customizer publishes new menus through admin-ajax.php. An error, not wp_die():
        // dying mid-publish would leave the rest of the changeset half-applied.
        if ( wp_doing_ajax() && ( $_REQUEST['action'] ?? '' ) === 'customize_save' ) {
            add_filter( 'pre_insert_term', function ( $term, $taxonomy ) {
                if ( $taxonomy !== 'nav_menu' || isset( $_REQUEST['trid'] ) || isset( $_REQUEST['wp_loc_source_term'] ) ) {
                    return $term;
                }

                return new WP_Error(
                    'wp_loc_default_language_only',
                    __( 'Creating new content is only available in the primary language of the site. Switch to the default language first.', 'wp-loc' )
                );
            }, 10, 2 );
        }

        if ( ! WP_LOC_Admin_Settings::should_restrict_new_content_to_default_language() ) return;

        // Block post-new.php for translatable post types only
        if ( $pagenow === 'post-new.php' ) {
            $new_post_type = $_GET['post_type'] ?? 'post';
            if ( ! WP_LOC_Admin_Settings::is_translatable( $new_post_type ) ) return;
            wp_die(
                __( 'Creating new content is only available in the primary language of the site. Switch to the default language first.', 'wp-loc' ),
                __( 'Action not allowed', 'wp-loc' ),
                [ 'back_link' => true ]
            );
        }

        // Block adding a new term on its taxonomy screen (but allow a translation via trid).
        // Terms created while a post is saved — a new tag typed in the editor, a category added
        // from its meta box — are left alone: dying there aborted the save after the post row
        // was written but before save_post, so meta fields and translation sync were lost.
        if ( ( $_REQUEST['action'] ?? '' ) === 'add-tag' ) {
            add_filter( 'pre_insert_term', function ( $term, $taxonomy ) {
                if ( ! WP_LOC_Terms::is_translatable( (string) $taxonomy ) || isset( $_REQUEST['trid'] ) || isset( $_REQUEST['wp_loc_source_term'] ) ) {
                    return $term;
                }

                $message = __( 'Creating new content is only available in the primary language of the site. Switch to the default language first.', 'wp-loc' );

                // The AJAX form shows the error text inline; the no-JS submit of edit-tags.php
                // would only say "Item not added.", and it has written nothing yet.
                if ( ! wp_doing_ajax() ) {
                    wp_die( $message, __( 'Action not allowed', 'wp-loc' ), [ 'back_link' => true ] );
                }

                return new WP_Error( 'wp_loc_default_language_only', $message );
            }, 10, 2 );
        }
    }

    /**
     * Block creating new menus in a non-default language, but allow creating a translation.
     */
    private function restrict_non_default_language_menu_creation(): void {
        // Block creating new terms (but allow if it's a translation via trid)
        add_filter( 'pre_insert_term', function ( $term ) {
            if ( isset( $_REQUEST['trid'] ) || isset( $_REQUEST['wp_loc_source_term'] ) ) {
                return $term;
            }
            wp_die(
                __( 'Creating new content is only available in the primary language of the site. Switch to the default language first.', 'wp-loc' ),
                __( 'Action not allowed', 'wp-loc' ),
                [ 'back_link' => true ]
            );
        } );

        $is_create_submit = isset( $_REQUEST['action'] ) && $_REQUEST['action'] === 'create-nav-menu';
        $is_create_screen = isset( $_REQUEST['action'] ) && $_REQUEST['action'] === 'edit' && isset( $_REQUEST['menu'] ) && (int) $_REQUEST['menu'] === 0;
        $has_any_menus = ! empty( wp_get_nav_menus() );

        if ( ! $has_any_menus ) {
            return;
        }

        if ( ( $is_create_submit || $is_create_screen ) && isset( $_REQUEST['wp_loc_translation_of'] ) ) {
            return;
        }

        if ( $is_create_submit || $is_create_screen ) {
            wp_die(
                __( 'Creating new content is only available in the primary language of the site. Switch to the default language first.', 'wp-loc' ),
                __( 'Action not allowed', 'wp-loc' ),
                [ 'back_link' => true ]
            );
        }
    }

    /**
     * Filter post counts to show only posts in the current admin language
     */
    public function filter_count_posts( $counts, $type, $perm ): object {
        if ( ! is_admin() ) return $counts;
        if ( ! WP_LOC_Admin_Settings::is_translatable( $type ) ) return $counts;

        $lang = WP_LOC_DB::to_db_language_code( self::get_admin_lang() ) ?: self::get_admin_lang();
        $element_type = WP_LOC_DB::post_element_type( $type );
        $table = WP_LOC::instance()->db->get_table();

        global $wpdb;

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.post_status, COUNT(*) AS num_posts
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$table} t ON p.ID = t.element_id AND t.element_type = %s
                 WHERE p.post_type = %s AND (t.language_code = %s OR t.language_code IS NULL)
                 GROUP BY p.post_status",
                $element_type,
                $type,
                $lang
            )
        );

        // Reset all counts to 0
        foreach ( get_post_stati() as $state ) {
            $counts->$state = 0;
        }

        // Fill in actual counts
        foreach ( $results as $row ) {
            $counts->{$row->post_status} = (int) $row->num_posts;
        }

        return $counts;
    }

    /**
     * Fix "Mine" count in post list views to respect language filter
     */
    public function filter_views_mine_count( $screen ): void {
        if ( ! $screen || $screen->base !== 'edit' ) return;

        $post_type = $screen->post_type ?: 'post';

        if ( ! WP_LOC_Admin_Settings::is_translatable( $post_type ) ) return;

        add_filter( "views_edit-{$post_type}", function ( $views ) use ( $post_type ) {
            if ( ! isset( $views['mine'] ) ) return $views;

            $lang = WP_LOC_DB::to_db_language_code( self::get_admin_lang() ) ?: self::get_admin_lang();
            $element_type = WP_LOC_DB::post_element_type( $post_type );
            $table = WP_LOC::instance()->db->get_table();

            global $wpdb;

            $count = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*)
                 FROM {$wpdb->posts} p
                 INNER JOIN {$table} t ON p.ID = t.element_id AND t.element_type = %s AND t.language_code = %s
                 WHERE p.post_type = %s
                   AND p.post_author = %d
                   AND p.post_status IN ('publish', 'draft', 'pending', 'private', 'future')",
                $element_type,
                $lang,
                $post_type,
                get_current_user_id()
            ) );

            $views['mine'] = preg_replace(
                '/\(\d+\)/',
                '(' . $count . ')',
                $views['mine']
            );

            return $views;
        } );
    }

    /**
     * Filter get_pages() to show only pages in the current admin language
     */
    public function filter_pages_by_language( array $pages ): array {
        if ( ! is_admin() ) return $pages;
        if ( ! WP_LOC_Admin_Settings::is_translatable( 'page' ) ) return $pages;

        $lang = self::get_admin_lang();
        $db = WP_LOC::instance()->db;

        return array_filter( $pages, function ( $page ) use ( $db, $lang ) {
            $element_type = WP_LOC_DB::post_element_type( $page->post_type );
            $page_lang = $db->get_element_language( $page->ID, $element_type );

            // Show pages without language assignment (not yet registered)
            if ( ! $page_lang ) return true;

            return $page_lang === $lang;
        } );
    }

    /**
     * Register language columns for translatable post types
     */
    public function register_language_columns( $screen ): void {
        if ( ! $screen || $screen->base !== 'edit' ) return;

        $post_type = $screen->post_type ?: 'post';
        if ( ! WP_LOC_Admin_Settings::is_translatable( $post_type ) ) return;

        $active = WP_LOC_Languages::get_active_languages();
        $admin_lang = self::get_admin_lang();
        $other_langs = array_diff_key( $active, [ $admin_lang => true ] );

        if ( empty( $other_langs ) ) return;

        // Single "Translations" column after title
        add_filter( "manage_{$post_type}_posts_columns", function ( $columns ) {
            $new_columns = [];
            foreach ( $columns as $key => $label ) {
                $new_columns[ $key ] = $label;
                if ( $key === 'title' ) {
                    $new_columns['wp_loc_translations'] = __( 'Translations', 'wp-loc' );
                }
            }
            return $new_columns;
        } );

        // Render: flag for each other language, pencil on hover
        add_action( "manage_{$post_type}_posts_custom_column", function ( $column, $post_id ) use ( $other_langs, $post_type ) {
            if ( $column !== 'wp_loc_translations' ) return;

            $db = WP_LOC::instance()->db;
            $element_type = WP_LOC_DB::post_element_type( $post_type );
            $current_lang = $db->get_element_language( $post_id, $element_type );

            // No language at all — render only the warning, no flag/+ links
            // (there is no source content to translate from yet).
            if ( ! $current_lang ) {
                $tip = WP_LOC_Admin_Settings::allow_list_language_editing()
                    ? esc_attr__( 'Language not assigned. Use Quick Edit or Bulk Edit to set a language.', 'wp-loc' )
                    : esc_attr__( 'Language not assigned.', 'wp-loc' );
                echo '<span class="wp-loc-t wp-loc-t-no-lang" title="' . $tip . '" aria-label="' . $tip . '">⚠</span>';
                return;
            }

            $items = [];
            foreach ( $other_langs as $slug => $data ) {
                $locale = $data['locale'] ?? $slug;
                $flag = WP_LOC_Languages::get_flag_url( $locale );
                $name = esc_attr( WP_LOC_Languages::get_display_name( $slug ) );
                $flag_img = '<img class="wp-loc-flag" src="' . esc_url( $flag ) . '" title="' . $name . '" />';
                $pencil = '<span class="wp-loc-pencil">✎</span>';

                $translated_id = $db->get_element_translation( $post_id, $element_type, $slug );

                if ( $translated_id ) {
                    $translated_post = get_post( $translated_id );
                    $edit_link = get_edit_post_link( $translated_id );
                    $is_published = $translated_post && $translated_post->post_status === 'publish';
                    $cls = $is_published ? 'wp-loc-t-published' : 'wp-loc-t-draft';
                    $items[] = '<a href="' . esc_url( $edit_link ) . '" class="wp-loc-t ' . $cls . '" title="' . esc_attr__( 'Edit translation', 'wp-loc' ) . '">' . $flag_img . $pencil . '</a>';
                } elseif ( ! WP_LOC_Admin_Settings::allow_list_quick_translations() ) {
                    $items[] = '<span class="wp-loc-t wp-loc-t-missing">' . $flag_img . '</span>';
                } else {
                    $create_title = sprintf(
                        /* translators: %s: language name */
                        esc_attr__( 'Create %s translation', 'wp-loc' ),
                        WP_LOC_Languages::get_display_name( $slug )
                    );
                    $plus = '<span class="wp-loc-pencil">+</span>';
                    $items[] = '<a href="#" class="wp-loc-t wp-loc-t-missing wp-loc-create-translation-link" data-post-id="' . esc_attr( $post_id ) . '" data-lang="' . esc_attr( $slug ) . '" title="' . $create_title . '" aria-label="' . $create_title . '">' . $flag_img . $plus . '</a>';
                }
            }

            echo implode( '', $items );
        }, 10, 2 );

    }

    /**
     * Add language prefix to permalink in post editor
     */
    public function add_lang_prefix_to_permalink( $html, $post_id, $new_title, $new_slug ) {
        $post_type = get_post_type( $post_id );
        if ( ! WP_LOC_Admin_Settings::is_translatable( $post_type ) ) return $html;

        $element_type = WP_LOC_DB::post_element_type( $post_type );
        $lang = WP_LOC::instance()->db->get_element_language( $post_id, $element_type );

        if ( ! $lang ) return $html;

        $default = WP_LOC_Languages::get_default_language();
        if ( $lang === $default ) return $html;

        $home = home_url();
        $prefixed = home_url( "/{$lang}" );

        // Replace only home_url() NOT already followed by /$lang/
        return preg_replace(
            '#' . preg_quote( $home, '#' ) . '(?!/' . preg_quote( $lang, '#' ) . '(?:/|"|\'|\s))#',
            $prefixed,
            $html
        );
    }
}

/**
 * Global helper: get admin-selected language slug
 */
function wp_loc_get_admin_lang(): string {
    return WP_LOC_Admin::get_admin_lang();
}
