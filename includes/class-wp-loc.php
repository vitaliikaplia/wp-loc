<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class WP_LOC {

    private static $instance = null;

    public $db;
    public $languages;
    public $routing;
    public $admin;
    public $admin_languages;
    public $language_editor;
    public $content;
    public $frontend;
    public $options;
    public $compat;
    public $acf;
    public $admin_settings;
    public $media;
    public $terms;
    public $timber;
    public $menus;
    public $menu_sync;
    public $db_optimization_wizard;
    public $github_updater;
    public $ai;
    public $yoast;
    public $duplicate_post;
    public $abilities;
    public $content_direction;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_includes();
        $this->init_modules();
    }

    private function load_includes() {
        $includes = [
            'class-wp-loc-db',
            'class-wp-loc-language-registry',
            'class-wp-loc-languages',
            'class-wp-loc-routing',
            'class-wp-loc-admin',
            'class-wp-loc-admin-languages',
            'class-wp-loc-admin-language-editor',
            'class-wp-loc-admin-settings',
            'class-wp-loc-content',
            'class-wp-loc-frontend',
            'class-wp-loc-options',
            'class-wp-loc-compat',
            'class-wp-loc-media',
            'class-wp-loc-terms',
            'class-wp-loc-timber',
            'class-wp-loc-menus',
            'class-wp-loc-ai',
            'class-wp-loc-menu-sync',
            'class-wp-loc-db-optimization-wizard',
            'class-wp-loc-language-setup',
            'class-wp-loc-admin-content-direction',
            'class-wp-loc-github-updater',
            'class-wp-loc-duplicate-post',
            'class-wp-loc-translation-tools',
            'class-wp-loc-abilities',
        ];

        foreach ( $includes as $file ) {
            require_once WP_LOC_PATH . "includes/{$file}.php";
        }

        if ( ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Meta' ) ) && WP_LOC_Admin_Settings::is_yoast_compat_enabled() ) {
            require_once WP_LOC_PATH . 'includes/class-wp-loc-yoast.php';
        }

        if ( class_exists( 'ACF' ) && WP_LOC_Admin_Settings::is_acf_compat_enabled() ) {
            require_once WP_LOC_PATH . 'includes/class-wp-loc-acf.php';
        }

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            require_once WP_LOC_PATH . 'includes/class-wp-loc-cli-backfill.php';
            require_once WP_LOC_PATH . 'includes/class-wp-loc-cli-translate.php';
            WP_CLI::add_command( 'wp-loc', 'WP_LOC_CLI_Backfill' );
            WP_CLI::add_command( 'wp-loc translate', 'WP_LOC_CLI_Translate' );
        }
    }

    private function init_modules() {
        $this->db             = new WP_LOC_DB();
        $this->languages      = new WP_LOC_Languages();
        $this->routing        = new WP_LOC_Routing();
        $this->content        = new WP_LOC_Content();
        $this->frontend       = new WP_LOC_Frontend();
        $this->options        = new WP_LOC_Options();

        // Settings loads on both admin and frontend (filter + is_translatable helper)
        $this->admin_settings  = new WP_LOC_Admin_Settings();
        $this->media           = new WP_LOC_Media();
        $this->terms           = new WP_LOC_Terms();
        $this->timber          = new WP_LOC_Timber();
        $this->menus           = new WP_LOC_Menus();
        $this->ai              = new WP_LOC_AI();
        $this->github_updater  = new WP_LOC_GitHub_Updater();
        $this->abilities       = new WP_LOC_Abilities();

        if ( ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Meta' ) ) && WP_LOC_Admin_Settings::is_yoast_compat_enabled() ) {
            $this->yoast = new WP_LOC_Yoast();
        }

        if ( is_admin() ) {
            $this->admin           = new WP_LOC_Admin();
            $this->admin_languages = new WP_LOC_Admin_Languages();
            $this->language_editor = new WP_LOC_Admin_Language_Editor();
            $this->menu_sync       = new WP_LOC_Menu_Sync();
            $this->db_optimization_wizard = new WP_LOC_DB_Optimization_Wizard();
            $this->duplicate_post  = new WP_LOC_Duplicate_Post();
            $this->content_direction = new WP_LOC_Admin_Content_Direction();
        }

        // Compatibility layer (only when no other multilingual plugin is active)
        if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
            $this->compat = new WP_LOC_Compat();
        }

        if ( class_exists( 'ACF' ) && WP_LOC_Admin_Settings::is_acf_compat_enabled() ) {
            $this->acf = new WP_LOC_ACF();
        }
    }
}
