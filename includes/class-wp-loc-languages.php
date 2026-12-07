<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class WP_LOC_Languages {

    public const DEFAULT_LANGUAGE_OPTION_KEY = 'wp_loc_default_language';

    private static $languages = null;
    private static $default_language = null;

    /**
     * Locale → preferred URL slug mapping.
     * Override the naive "first 2 chars of locale" logic.
     * Filterable via 'wp_loc_locale_slug_map'.
     */
    private static $locale_slug_map = [
        'uk'    => 'ua',  // Ukrainian → ua (country code, not language code)
        'en_US' => 'en',
        'en_GB' => 'en',
        'he_IL' => 'he',
        'zh_CN' => 'zh',
        'zh_TW' => 'zh-tw',
        'pt_BR' => 'pt-br',
        'pt_PT' => 'pt',
        'nb_NO' => 'no',
        'nn_NO' => 'nn',
    ];

    /**
     * Get the preferred slug for a given locale
     */
    public static function locale_to_slug( string $locale ): string {
        $map = apply_filters( 'wp_loc_locale_slug_map', self::$locale_slug_map );

        if ( isset( $map[ $locale ] ) ) {
            return $map[ $locale ];
        }

        if ( class_exists( 'WP_LOC_Language_Registry' ) ) {
            return WP_LOC_Language_Registry::slug_from_locale( $locale );
        }

        return strtolower( substr( $locale, 0, 2 ) );
    }

    public function __construct() {
        $this->ensure_current_language_exists();
        add_action( 'update_option_WPLANG', [ $this, 'on_wplang_change' ], 10, 2 );
        add_action( 'add_option_WPLANG', function ( $option, $value ): void {
            $this->on_wplang_change( '', $value );
        }, 10, 2 );
    }

    private function ensure_current_language_exists(): void {
        $langs = self::get_languages();

        if ( ! empty( $langs ) ) {
            return;
        }

        $locale = self::get_raw_option( 'WPLANG', 'en_US' ) ?: 'en_US';
        $slug = self::locale_to_slug( $locale );

        update_option( 'wp_loc_languages', [
            $slug => [
                'locale'       => $locale,
                'enabled'      => true,
                'display_name' => self::get_language_display_name( $locale ),
                'wpml_code'    => class_exists( 'WP_LOC_Language_Registry' ) ? WP_LOC_Language_Registry::wpml_code_from_locale( $locale ) : $slug,
            ],
        ] );

        self::$languages = null;
        self::$default_language = null;
    }

    /**
     * Get all configured languages
     *
     * @return array [ 'ua' => ['locale' => 'uk', 'enabled' => true, 'wpml_code' => 'uk'], 'en' => [...], ... ]
     */
    public static function get_languages(): array {
        if ( self::$languages !== null ) {
            return self::$languages;
        }

        // A generic pre_option filter that asks for the current language (WPML-era themes call
        // $sitepress->get_current_language() there) would land back here while get_option() runs:
        // answer that nested call from the raw row instead of looping.
        static $loading = false;

        if ( $loading ) {
            return self::with_wpml_codes( (array) self::get_raw_option( 'wp_loc_languages', [] ) );
        }

        $loading = true;

        try {
            $languages = get_option( 'wp_loc_languages', [] );
        } finally {
            $loading = false;
        }

        self::$languages = self::with_wpml_codes( is_array( $languages ) ? $languages : [] );

        return self::$languages;
    }

    private static function with_wpml_codes( array $languages ): array {
        foreach ( $languages as $slug => &$language ) {
            if ( is_array( $language ) && empty( $language['wpml_code'] ) ) {
                $language['wpml_code'] = class_exists( 'WP_LOC_Language_Registry' )
                    ? WP_LOC_Language_Registry::wpml_code_from_locale( (string) ( $language['locale'] ?? $slug ) )
                    : ( $slug === 'ua' ? 'uk' : sanitize_key( (string) $slug ) );
            }
        }
        unset( $language );

        return $languages;
    }

    /**
     * Get only active (enabled) languages
     */
    public static function get_active_languages(): array {
        return array_filter( self::get_languages(), fn( $lang ) => ! empty( $lang['enabled'] ) );
    }

    /**
     * Get default language slug
     */
    public static function get_default_language(): string {
        if ( self::$default_language !== null ) {
            return self::$default_language;
        }

        static $resolving = false;
        $languages = self::get_active_languages();
        if ( $resolving ) {
            return $languages ? array_key_first( $languages ) : 'en';
        }

        $resolving = true;
        $system_locale = self::get_raw_option( 'WPLANG', 'en_US' ) ?: 'en_US';
        $configured_default = sanitize_key( (string) self::get_raw_option( self::DEFAULT_LANGUAGE_OPTION_KEY, '' ) );

        if ( $configured_default && isset( $languages[ $configured_default ] ) && ! empty( $languages[ $configured_default ]['enabled'] ) ) {
            $resolving = false;
            return self::$default_language = $configured_default;
        }

        foreach ( $languages as $slug => $data ) {
            $locale = $data['locale'] ?? '';
            if ( $locale === $system_locale ) {
                $resolving = false;
                return self::$default_language = $slug;
            }
        }

        $resolving = false;
        return self::$default_language = ( $languages ? array_key_first( $languages ) : 'en' );
    }

    public static function set_default_language( string $slug ): bool {
        $slug = sanitize_key( $slug );
        $languages = self::get_active_languages();

        if ( ! $slug || ! isset( $languages[ $slug ] ) ) {
            return false;
        }

        update_option( self::DEFAULT_LANGUAGE_OPTION_KEY, $slug );
        self::$default_language = null;

        return true;
    }

    private static function get_raw_option( string $option, $default = false ) {
        global $wpdb;

        if ( ! $wpdb ) {
            return get_option( $option, $default );
        }

        if ( class_exists( 'WP_LOC_Options' ) ) {
            [ $exists, $value ] = WP_LOC_Options::get_unfiltered_option( $option );

            return $exists ? $value : $default;
        }

        $value = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $option
        ) );

        return $value === null ? $default : maybe_unserialize( $value );
    }

    /**
     * Get additional (non-default) language slugs
     */
    public static function get_additional_languages(): array {
        $default = self::get_default_language();
        $active = self::get_active_languages();
        return array_values( array_filter( array_keys( $active ), fn( $slug ) => $slug !== $default ) );
    }

    /**
     * Get WP locale for a language slug
     */
    public static function get_language_locale( string $slug ): string {
        $languages = self::get_languages();
        return $languages[ $slug ]['locale'] ?? $slug;
    }

    public static function get_wpml_code( string $slug ): string {
        $languages = self::get_languages();

        if ( ! empty( $languages[ $slug ]['wpml_code'] ) ) {
            return sanitize_key( (string) $languages[ $slug ]['wpml_code'] );
        }

        if ( class_exists( 'WP_LOC_Language_Registry' ) ) {
            return WP_LOC_Language_Registry::wpml_code_from_locale( (string) ( $languages[ $slug ]['locale'] ?? $slug ) );
        }

        return $slug === 'ua' ? 'uk' : sanitize_key( $slug );
    }

    /**
     * Get display name for a language slug (for switchers)
     */
    public static function get_display_name( string $slug ): string {
        $languages = self::get_languages();
        return $languages[ $slug ]['display_name'] ?? strtoupper( $slug );
    }

    /**
     * Get language slug for a WP locale
     */
    public static function get_language_slug( string $locale ): ?string {
        foreach ( self::get_languages() as $slug => $data ) {
            if ( ( $data['locale'] ?? '' ) === $locale ) {
                return $slug;
            }
        }
        return null;
    }

    /**
     * Get installed locales from .mo files
     */
    public static function get_installed_locales(): array {
        $base = WP_CONTENT_DIR . '/languages';
        $locales = [ 'en_US' ];

        foreach ( glob( "$base/*.mo" ) as $file ) {
            $basename = basename( $file, '.mo' );

            if ( str_starts_with( $basename, 'admin-' ) ) continue;
            if ( str_starts_with( $basename, 'admin-network-' ) ) continue;
            if ( str_starts_with( $basename, 'continents-cities' ) ) continue;
            if ( str_starts_with( $basename, 'network-' ) ) continue;

            $locales[] = $basename;
        }

        return array_unique( $locales );
    }

    /**
     * Languages written right to left, by the language part of the locale (ar_EG → ar). Filterable
     * via 'wp_loc_rtl_languages'.
     */
    private const RTL_LANGUAGES = [ 'ar', 'ary', 'arz', 'azb', 'ckb', 'dv', 'fa', 'haz', 'he', 'ks', 'nqo', 'ps', 'sd', 'skr', 'syr', 'ug', 'ur', 'yi' ];

    /**
     * Whether a locale is written right to left. The list covers the RTL locales of WordPress; for
     * the locale WordPress runs in, its own translation (is_rtl()) is asked too.
     */
    public static function is_rtl_locale( string $locale ): bool {
        $language = strtolower( (string) strtok( $locale, '_-' ) );
        $rtl_languages = (array) apply_filters( 'wp_loc_rtl_languages', self::RTL_LANGUAGES );

        if ( in_array( $language, $rtl_languages, true ) ) {
            return true;
        }

        return function_exists( 'is_rtl' ) && get_locale() === $locale && is_rtl();
    }

    /**
     * Get native display name for a locale
     */
    public static function get_language_display_name( string $locale ): string {
        if ( class_exists( 'WP_LOC_Language_Registry' ) ) {
            $normalized = WP_LOC_Language_Registry::normalize_external_language( '', $locale );

            if ( ! empty( $normalized['display_name'] ) ) {
                return $normalized['display_name'];
            }
        }

        if ( $locale === 'en_US' ) {
            return 'English';
        }

        if ( ! function_exists( 'wp_get_available_translations' ) ) {
            require_once ABSPATH . 'wp-admin/includes/translation-install.php';
        }

        $translations = wp_get_available_translations();

        if ( isset( $translations[ $locale ] ) ) {
            return $translations[ $locale ]['native_name'];
        }

        foreach ( $translations as $data ) {
            if ( str_starts_with( $data['language'], $locale ) ) {
                return $data['native_name'];
            }
        }

        return ucfirst( str_replace( '_', '-', $locale ) );
    }

    /**
     * Get flag URL for a language slug or locale
     */
    public static function get_flag_url( string $code ): string {
        if ( class_exists( 'WP_LOC_Language_Registry' ) ) {
            return esc_url( WP_LOC_URL . 'assets/flags/' . WP_LOC_Language_Registry::flag_from_locale( $code ) . '.svg' );
        }

        $exceptions = [
            'uk' => 'ua',
            'en' => 'us',
            'he' => 'il',
            'zh' => 'cn',
            'bel' => 'by',
        ];

        $code = strtolower( $code );

        if ( isset( $exceptions[ $code ] ) ) {
            $country_code = $exceptions[ $code ];
        } elseif ( strpos( $code, '_' ) !== false ) {
            [ , $country ] = explode( '_', $code, 2 );
            $country_code = strtolower( $country );
        } else {
            $country_code = $code;
        }

        return esc_url( WP_LOC_URL . 'assets/flags/' . $country_code . '.svg' );
    }

    /**
     * When the WordPress site language changes (Settings → General, WP-CLI), add or enable that
     * language. If the site language was the default language before, the new one becomes the
     * default, with its data (WP_LOC_Language_Setup::switch_default_language()), so the two stay
     * one setting. A site whose default language was set apart from the site language keeps it.
     */
    public function on_wplang_change( $old, $new ): void {
        $old_locale = (string) $old !== '' ? (string) $old : 'en_US';
        $new_locale = (string) $new !== '' ? (string) $new : 'en_US';

        if ( $old_locale === $new_locale ) {
            return;
        }

        $old_default = self::resolve_default_for_site_locale( $old_locale );
        $slug = WP_LOC_Language_Setup::register_language( $new_locale );

        update_option( 'wp_loc_flush_rewrite_rules', true );

        if ( WP_LOC_Language_Setup::is_switching() || $old_default === null || $old_default === $slug ) {
            return;
        }

        WP_LOC_Language_Setup::switch_default_language( $slug, $old_default, false );
    }

    /**
     * The default language as it was while the site language was $site_locale, if the two matched
     * (null if they did not).
     */
    private static function resolve_default_for_site_locale( string $site_locale ): ?string {
        $languages = self::get_active_languages();
        $configured = sanitize_key( (string) self::get_raw_option( self::DEFAULT_LANGUAGE_OPTION_KEY, '' ) );
        $default = null;

        if ( $configured && isset( $languages[ $configured ] ) ) {
            $default = $configured;
        } else {
            foreach ( $languages as $slug => $data ) {
                if ( ( $data['locale'] ?? '' ) === $site_locale ) {
                    $default = (string) $slug;
                    break;
                }
            }
        }

        if ( $default === null || ( $languages[ $default ]['locale'] ?? '' ) !== $site_locale ) {
            return null;
        }

        return $default;
    }

    /**
     * Reset static cache
     */
    public static function flush(): void {
        self::$languages = null;
        self::$default_language = null;
    }
}
