<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class WP_LOC_ACF {

    private const WPML_IGNORE_CUSTOM_FIELD = 0;
    private const WPML_COPY_CUSTOM_FIELD = 1;
    private const WPML_TRANSLATE_CUSTOM_FIELD = 2;
    private const WPML_COPY_ONCE_CUSTOM_FIELD = 3;

    private const ACFML_FIELD_GROUP_MODE_KEY = 'acfml_field_group_mode';

    private const ACFML_GROUP_MODE_TRANSLATION = 'translation';
    private const ACFML_GROUP_MODE_LOCALIZATION = 'localization';
    private const ACFML_GROUP_MODE_ADVANCED = 'advanced';

    private const FIELD_GROUP_MODE_COLUMN_KEY = 'wp_loc_acf_translation_option';
    private const FIELD_GROUP_MODES_OPTION = 'wp_loc_acf_field_group_modes';
    private const FIELD_TRANSLATION_MODES_BY_KEY_OPTION = 'wp_loc_acf_field_translation_modes_by_key';
    private static array $deferred_container_sync = [];
    private static bool $processing_deferred_container_sync = false;
    private static bool $processing_entity_field_sync = false;
    private static array $group_lookup_stack = [];
    private static array $group_lookup_cache = [];

    private const ACFML_MODE_DEFAULTS = [
        'text' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_TRANSLATE_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_TRANSLATE_CUSTOM_FIELD,
        ],
        'textarea' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_TRANSLATE_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_TRANSLATE_CUSTOM_FIELD,
        ],
        'number' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'range' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'email' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'url' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'password' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'image' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'file' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'wysiwyg' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_TRANSLATE_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_TRANSLATE_CUSTOM_FIELD,
        ],
        'oembed' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'gallery' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'select' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'checkbox' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'radio' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'button_group' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'true_false' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'google_map' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'date_picker' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'date_time_picker' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'time_picker' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'color_picker' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'icon_picker' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'message' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_TRANSLATE_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_TRANSLATE_CUSTOM_FIELD,
        ],
        'accordion' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'tab' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'group' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'repeater' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'flexible_content' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'clone' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'link' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'post_object' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'page_link' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'relationship' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'taxonomy' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
        'user' => [
            self::ACFML_GROUP_MODE_TRANSLATION => self::WPML_COPY_CUSTOM_FIELD,
            self::ACFML_GROUP_MODE_LOCALIZATION => self::WPML_COPY_ONCE_CUSTOM_FIELD,
        ],
    ];

    private function get_options_base_post_ids(): array {
        if ( ! function_exists( 'acf_get_options_pages' ) ) {
            return [ 'options' ];
        }

        $post_ids = [];
        $options_pages = acf_get_options_pages();

        if ( is_array( $options_pages ) ) {
            foreach ( $options_pages as $options_page ) {
                if ( ! empty( $options_page['post_id'] ) && is_string( $options_page['post_id'] ) ) {
                    $post_ids[] = $options_page['post_id'];
                }
            }
        }

        $post_ids[] = 'options';

        return array_values( array_unique( $post_ids ) );
    }

    private function get_translated_options_post_id( string $language, string $base_post_id = 'options' ): string {
        return "{$base_post_id}_{$language}";
    }

    private function get_context_locale(): string {
        if ( is_admin() ) {
            $locale = WP_LOC_Admin::get_admin_locale();
            if ( $locale ) {
                return $locale;
            }
        } else {
            $locale = wp_loc_get_current_locale();
            if ( $locale ) {
                return $locale;
            }
        }

        $default_lang = WP_LOC_Languages::get_default_language();
        $active = WP_LOC_Languages::get_active_languages();

        return $active[ $default_lang ]['locale'] ?? 'en_US';
    }

    private function is_options_post_id( $post_id ): bool {
        if ( ! is_string( $post_id ) ) {
            return false;
        }

        if ( $this->is_valid_acf_options_post_id( $post_id ) ) {
            return true;
        }

        return $this->get_base_options_post_id( $post_id ) !== null;
    }

    private function is_translated_options_post_id( $post_id ): bool {
        if ( ! is_string( $post_id ) ) {
            return false;
        }

        $base_post_id = $this->get_base_options_post_id( $post_id );

        return $base_post_id !== null && $post_id !== $base_post_id;
    }

    private function get_base_options_post_id( $post_id ): ?string {
        if ( ! is_string( $post_id ) ) {
            return null;
        }

        foreach ( $this->get_options_base_post_ids() as $base_post_id ) {
            if ( $post_id === $base_post_id ) {
                return $base_post_id;
            }

            if ( str_starts_with( $post_id, $base_post_id . '_' ) ) {
                return $base_post_id;
            }
        }

        return null;
    }

    private function get_options_post_id_language( $post_id ): ?string {
        if ( ! $this->is_translated_options_post_id( $post_id ) ) {
            return null;
        }

        $base_post_id = $this->get_base_options_post_id( $post_id );

        if ( ! $base_post_id ) {
            return null;
        }

        return substr( (string) $post_id, strlen( $base_post_id ) + 1 );
    }

    private function is_valid_acf_options_post_id( $post_id ): bool {
        if ( ! is_string( $post_id ) || ! function_exists( 'acf_get_options_pages' ) ) {
            return false;
        }

        return in_array( $post_id, $this->get_options_base_post_ids(), true );
    }

    private function get_language_locale( string $language ): ?string {
        $active = WP_LOC_Languages::get_active_languages();

        return $active[ $language ]['locale'] ?? null;
    }

    private function get_field_reference_key( string $field_name, string $base_post_id = 'options' ): ?string {
        $translatable_fields = get_option( 'wp_loc_acf_translatable_fields', [] );

        if ( ! empty( $translatable_fields[ $field_name ] ) ) {
            return (string) $translatable_fields[ $field_name ];
        }

        return get_option( "_{$base_post_id}_{$field_name}", null );
    }

    private function get_saved_field_modes_by_key(): array {
        $field_modes = get_option( self::FIELD_TRANSLATION_MODES_BY_KEY_OPTION, [] );

        return is_array( $field_modes ) ? $field_modes : [];
    }

    /**
     * @return array<string,array>
     */
    private function get_runtime_fields( $post_id ): array {
        if ( ! function_exists( 'acf_get_field_groups' ) ) {
            return [];
        }

        $context_post_id = $post_id;

        if ( is_string( $post_id ) && $this->is_translated_options_post_id( $post_id ) ) {
            $base_post_id = $this->get_base_options_post_id( $post_id );

            if ( $base_post_id ) {
                $context_post_id = $base_post_id;
            }
        }

        $field_groups = acf_get_field_groups( [ 'post_id' => $context_post_id ] );

        if ( ( ! is_array( $field_groups ) || empty( $field_groups ) ) && is_string( $context_post_id ) ) {
            $term_context = $this->get_term_context( $context_post_id );

            if ( $term_context ) {
                $field_groups = acf_get_field_groups( [ 'taxonomy' => $term_context['taxonomy'] ] );
            }
        }

        if ( ( ! is_array( $field_groups ) || empty( $field_groups ) ) && $this->get_user_entity_id( $context_post_id ) ) {
            $field_groups = $this->get_user_field_groups();
        }

        if ( ! is_array( $field_groups ) || empty( $field_groups ) ) {
            return [];
        }

        $runtime_fields = [];

        foreach ( $field_groups as $field_group ) {
            if ( ! is_array( $field_group ) ) {
                continue;
            }

            $this->iterate_group_fields( $field_group, function( array $field ) use ( &$runtime_fields ) {
                if ( empty( $field['name'] ) ) {
                    return;
                }

                $runtime_fields[ $field['name'] ] = $this->normalize_field_translation_settings( $field );
            } );
        }

        return $runtime_fields;
    }

    private function get_user_entity_id( $post_id ): ?int {
        if ( is_string( $post_id ) && preg_match( '/^user_(\d+)$/', $post_id, $matches ) ) {
            $resolved = (int) $matches[1];

            return $resolved > 0 ? $resolved : null;
        }

        return null;
    }

    private function get_user_field_groups(): array {
        if ( ! function_exists( 'acf_get_field_groups' ) ) {
            return [];
        }

        $field_groups = acf_get_field_groups();

        if ( ! is_array( $field_groups ) ) {
            return [];
        }

        return array_values( array_filter( $field_groups, function( $field_group ): bool {
            if ( ! is_array( $field_group ) || empty( $field_group['location'] ) || ! is_array( $field_group['location'] ) ) {
                return false;
            }

            foreach ( $field_group['location'] as $location_group ) {
                if ( ! is_array( $location_group ) ) {
                    continue;
                }

                foreach ( $location_group as $location_rule ) {
                    if ( is_array( $location_rule ) && ( $location_rule['param'] ?? '' ) === 'user_form' ) {
                        return true;
                    }
                }
            }

            return false;
        } ) );
    }

    private function get_runtime_field_modes( $post_id ): array {
        $runtime_fields = $this->get_runtime_fields( $post_id );

        if ( empty( $runtime_fields ) ) {
            $field_modes = get_option( 'wp_loc_acf_field_translation_modes', [] );

            return is_array( $field_modes ) ? $field_modes : [];
        }

        $field_modes = [];

        foreach ( $runtime_fields as $field_name => $field ) {
            $field_modes[ $field_name ] = $this->get_translation_mode( $field );
        }

        return $field_modes;
    }

    private function get_post_language( int $post_id ): ?string {
        $post = get_post( $post_id );

        if ( ! $post instanceof \WP_Post ) {
            return null;
        }

        return WP_LOC::instance()->db->get_element_language(
            $post_id,
            WP_LOC_DB::post_element_type( $post->post_type )
        );
    }

    private function map_attachment_id_to_language( int $attachment_id, string $target_lang ): int {
        if ( ! $attachment_id ) {
            return $attachment_id;
        }

        $translated_id = WP_LOC::instance()->db->get_element_translation(
            $attachment_id,
            WP_LOC_DB::post_element_type( 'attachment' ),
            $target_lang
        );

        return $translated_id ?: $attachment_id;
    }

    private function map_post_id_to_language( int $post_id, string $target_lang, array $field = [] ): int {
        if ( ! $post_id ) {
            return $post_id;
        }

        $post = get_post( $post_id );

        if ( ! $post instanceof \WP_Post ) {
            return $post_id;
        }

        if ( $post->post_type === 'attachment' ) {
            return $this->map_attachment_id_to_language( $post_id, $target_lang );
        }

        if ( ! $this->is_translatable_post_type_for_acf( $post->post_type ) ) {
            return $post_id;
        }

        $translated_id = WP_LOC::instance()->db->get_element_translation(
            $post_id,
            WP_LOC_DB::post_element_type( $post->post_type ),
            $target_lang
        );

        return $translated_id ?: $post_id;
    }

    private function map_term_id_to_language( int $term_id, string $target_lang, array $field = [] ): int {
        if ( ! $term_id ) {
            return $term_id;
        }

        $taxonomy = isset( $field['taxonomy'] ) && is_string( $field['taxonomy'] ) ? $field['taxonomy'] : '';

        if ( ! $taxonomy ) {
            $term = get_term( $term_id );
            $taxonomy = $term instanceof \WP_Term ? (string) $term->taxonomy : '';
        }

        if ( ! $taxonomy || ! WP_LOC_Terms::is_translatable( $taxonomy ) ) {
            return $term_id;
        }

        $translated_id = WP_LOC_Terms::get_term_translation( $term_id, $taxonomy, $target_lang );

        return $translated_id ?: $term_id;
    }

    private function map_scalar_field_value_to_language( $value, array $field, string $target_lang ) {
        $field_type = (string) ( $field['type'] ?? '' );

        return match ( $field_type ) {
            'image', 'file' => $this->map_attachment_field_value_to_language( $value, $target_lang ),
            'gallery' => $this->map_gallery_field_value_to_language( $value, $target_lang ),
            'post_object', 'page_link' => $this->map_post_field_value_to_language( $value, $field, $target_lang ),
            'relationship' => $this->map_post_list_field_value_to_language( $value, $field, $target_lang ),
            'taxonomy' => $this->map_term_field_value_to_language( $value, $field, $target_lang ),
            'nav_menu' => $this->map_nav_menu_field_value_to_language( $value, $target_lang ),
            default => $value,
        };
    }

    private function map_attachment_field_value_to_language( $value, string $target_lang ) {
        if ( is_numeric( $value ) ) {
            return $this->map_attachment_id_to_language( (int) $value, $target_lang );
        }

        if ( is_array( $value ) ) {
            $is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );

            if ( $is_list ) {
                foreach ( $value as $index => $item ) {
                    if ( is_numeric( $item ) ) {
                        $value[ $index ] = $this->map_attachment_id_to_language( (int) $item, $target_lang );
                    } elseif ( is_array( $item ) ) {
                        $value[ $index ] = $this->map_attachment_field_value_to_language( $item, $target_lang );
                    }
                }

                return $value;
            }

            if ( isset( $value['ID'] ) && is_numeric( $value['ID'] ) ) {
                $value['ID'] = $this->map_attachment_id_to_language( (int) $value['ID'], $target_lang );
            } elseif ( isset( $value['id'] ) && is_numeric( $value['id'] ) ) {
                $value['id'] = $this->map_attachment_id_to_language( (int) $value['id'], $target_lang );
            }
        }

        return $value;
    }

    private function map_gallery_field_value_to_language( $value, string $target_lang ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }

        foreach ( $value as $index => $item ) {
            $value[ $index ] = $this->map_attachment_field_value_to_language( $item, $target_lang );
        }

        return $value;
    }

    private function map_post_field_value_to_language( $value, array $field, string $target_lang ) {
        if ( is_numeric( $value ) ) {
            return $this->map_post_id_to_language( (int) $value, $target_lang, $field );
        }

        if ( is_array( $value ) ) {
            $is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );

            if ( $is_list ) {
                foreach ( $value as $index => $item ) {
                    $value[ $index ] = $this->map_post_field_value_to_language( $item, $field, $target_lang );
                }

                return $value;
            }

            if ( isset( $value['ID'] ) && is_numeric( $value['ID'] ) ) {
                $value['ID'] = $this->map_post_id_to_language( (int) $value['ID'], $target_lang, $field );
            } elseif ( isset( $value['id'] ) && is_numeric( $value['id'] ) ) {
                $value['id'] = $this->map_post_id_to_language( (int) $value['id'], $target_lang, $field );
            }
        }

        return $value;
    }

    private function map_post_list_field_value_to_language( $value, array $field, string $target_lang ) {
        if ( ! is_array( $value ) ) {
            return $this->map_post_field_value_to_language( $value, $field, $target_lang );
        }

        foreach ( $value as $index => $item ) {
            $value[ $index ] = $this->map_post_field_value_to_language( $item, $field, $target_lang );
        }

        return $value;
    }

    private function map_term_field_value_to_language( $value, array $field, string $target_lang ) {
        if ( is_numeric( $value ) ) {
            return $this->map_term_id_to_language( (int) $value, $target_lang, $field );
        }

        if ( is_array( $value ) ) {
            foreach ( $value as $index => $item ) {
                if ( is_numeric( $item ) ) {
                    $value[ $index ] = $this->map_term_id_to_language( (int) $item, $target_lang, $field );
                    continue;
                }

                if ( is_array( $item ) ) {
                    if ( isset( $item['term_id'] ) && is_numeric( $item['term_id'] ) ) {
                        $item['term_id'] = $this->map_term_id_to_language( (int) $item['term_id'], $target_lang, $field );
                    }

                    if ( isset( $item['ID'] ) && is_numeric( $item['ID'] ) ) {
                        $item['ID'] = $this->map_term_id_to_language( (int) $item['ID'], $target_lang, $field );
                    }

                    $value[ $index ] = $item;
                }
            }
        }

        return $value;
    }

    private function map_nav_menu_field_value_to_language( $value, string $target_lang ) {
        if ( is_numeric( $value ) ) {
            return $this->translate_nav_menu_id_for_context( (int) $value, $target_lang );
        }

        if ( is_array( $value ) ) {
            foreach ( $value as $index => $item ) {
                if ( is_numeric( $item ) ) {
                    $value[ $index ] = $this->translate_nav_menu_id_for_context( (int) $item, $target_lang );
                }
            }
        }

        return $value;
    }

    private function map_named_sub_fields_value_to_language( array $value, array $sub_fields, string $target_lang ): array {
        foreach ( $sub_fields as $sub_field ) {
            if ( empty( $sub_field['name'] ) ) {
                continue;
            }

            $sub_name = (string) $sub_field['name'];
            $sub_key = (string) ( $sub_field['key'] ?? '' );

            if ( array_key_exists( $sub_name, $value ) ) {
                $value[ $sub_name ] = $this->map_field_value_to_language( $value[ $sub_name ], $sub_field, $target_lang );
            }

            if ( $sub_key && array_key_exists( $sub_key, $value ) ) {
                $value[ $sub_key ] = $this->map_field_value_to_language( $value[ $sub_key ], $sub_field, $target_lang );
            }
        }

        return $value;
    }

    private function map_container_field_value_to_language( $value, array $field, string $target_lang ) {
        $field_type = (string) ( $field['type'] ?? '' );

        if ( in_array( $field_type, [ 'group', 'clone' ], true ) && is_array( $value ) && ! empty( $field['sub_fields'] ) ) {
            return $this->map_named_sub_fields_value_to_language( $value, $field['sub_fields'], $target_lang );
        }

        if ( $field_type === 'repeater' && is_array( $value ) && ! empty( $field['sub_fields'] ) ) {
            foreach ( $value as $row_index => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }

                $value[ $row_index ] = $this->map_named_sub_fields_value_to_language( $row, $field['sub_fields'], $target_lang );
            }
        }

        if ( $field_type === 'flexible_content' && is_array( $value ) && ! empty( $field['layouts'] ) ) {
            $layouts_by_name = [];

            foreach ( $field['layouts'] as $layout ) {
                if ( ! empty( $layout['name'] ) ) {
                    $layouts_by_name[ $layout['name'] ] = $layout;
                }
            }

            foreach ( $value as $row_index => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }

                $layout_name = isset( $row['acf_fc_layout'] ) ? (string) $row['acf_fc_layout'] : '';
                $layout = $layout_name && isset( $layouts_by_name[ $layout_name ] ) ? $layouts_by_name[ $layout_name ] : null;

                if ( ! is_array( $layout ) || empty( $layout['sub_fields'] ) ) {
                    continue;
                }

                $value[ $row_index ] = $this->map_named_sub_fields_value_to_language( $row, $layout['sub_fields'], $target_lang );
            }
        }

        return $value;
    }

    private function map_field_value_to_language( $value, array $field, ?string $target_lang ) {
        if ( ! $target_lang || ! is_array( $field ) ) {
            return $value;
        }

        $value = $this->map_container_field_value_to_language( $value, $field, $target_lang );

        return $this->map_scalar_field_value_to_language( $value, $field, $target_lang );
    }

    private function is_row_container_field( array $field ): bool {
        return in_array( (string) ( $field['type'] ?? '' ), [ 'repeater', 'flexible_content' ], true );
    }

    private function is_deferred_container_field( array $field ): bool {
        return in_array( (string) ( $field['type'] ?? '' ), [ 'group', 'clone', 'repeater', 'flexible_content' ], true );
    }

    private function get_parent_field( array $field ): ?array {
        $parent = $field['parent'] ?? null;

        if ( ! $parent || ! is_string( $parent ) || ! function_exists( 'acf_get_field' ) ) {
            return null;
        }

        $parent_field = acf_get_field( $parent );

        return is_array( $parent_field ) ? $parent_field : null;
    }

    private function get_row_container_ancestor_field( array $field ): ?array {
        $current = $field;

        while ( is_array( $current ) ) {
            if ( $this->is_row_container_field( $current ) ) {
                return $current;
            }

            $current = $this->get_parent_field( $current );
        }

        return null;
    }

    private function get_deferred_container_ancestor_field( array $field ): ?array {
        $current = $field;

        while ( is_array( $current ) ) {
            if ( $this->is_deferred_container_field( $current ) ) {
                return $current;
            }

            $current = $this->get_parent_field( $current );
        }

        return null;
    }

    private function sync_row_container_structure_from_post_source( int $source_post_id, int $target_post_id, array $container_field ): void {
        if ( empty( $container_field['name'] ) ) {
            return;
        }

        $field_name = (string) $container_field['name'];
        $root_value = get_post_meta( $source_post_id, $field_name, true );
        update_post_meta( $target_post_id, $field_name, $root_value );

        if ( ! empty( $container_field['key'] ) ) {
            update_post_meta( $target_post_id, "_{$field_name}", $container_field['key'] );
        }

        if ( ( $container_field['type'] ?? '' ) !== 'flexible_content' ) {
            return;
        }

        $row_count = (int) $root_value;

        for ( $index = 0; $index < $row_count; $index++ ) {
            $layout_key = "{$field_name}_{$index}_acf_fc_layout";
            $layout_name = get_post_meta( $source_post_id, $layout_key, true );

            if ( $layout_name !== '' && $layout_name !== null ) {
                update_post_meta( $target_post_id, $layout_key, $layout_name );
            }
        }
    }

    private function sync_row_container_structure_from_term_source( int $source_term_id, int $target_term_id, array $container_field ): void {
        if ( empty( $container_field['name'] ) ) {
            return;
        }

        $field_name = (string) $container_field['name'];
        $root_value = get_term_meta( $source_term_id, $field_name, true );
        update_term_meta( $target_term_id, $field_name, $root_value );

        if ( ! empty( $container_field['key'] ) ) {
            update_term_meta( $target_term_id, "_{$field_name}", $container_field['key'] );
        }

        if ( ( $container_field['type'] ?? '' ) !== 'flexible_content' ) {
            return;
        }

        $row_count = (int) $root_value;

        for ( $index = 0; $index < $row_count; $index++ ) {
            $layout_key = "{$field_name}_{$index}_acf_fc_layout";
            $layout_name = get_term_meta( $source_term_id, $layout_key, true );

            if ( $layout_name !== '' && $layout_name !== null ) {
                update_term_meta( $target_term_id, $layout_key, $layout_name );
            }
        }
    }

    private function queue_deferred_container_sync( $post_id, array $field ): void {
        // A container inside another one is stored under a flattened name, so it is copied with the outer one.
        $container_field = null;
        $current = $this->get_deferred_container_ancestor_field( $field );

        while ( $current ) {
            $container_field = $current;
            $parent = $this->get_parent_field( $current );
            $current = $parent ? $this->get_deferred_container_ancestor_field( $parent ) : null;
        }

        if ( ! $container_field || empty( $container_field['key'] ) ) {
            return;
        }

        $queue_key = is_scalar( $post_id ) ? (string) $post_id : '';

        if ( $queue_key === '' ) {
            return;
        }

        self::$deferred_container_sync[ $queue_key ][ (string) $container_field['key'] ] ??= [
            'field' => $this->normalize_field_translation_settings( $container_field ),
        ];
    }

    /**
     * The whole stored value of a field, in the form acf_update_value() takes. Outside the admin
     * acf_get_value() leaves out the disabled layouts of flexible content, so rows are read one by one.
     */
    private function get_stored_field_value( $post_id, array $field ) {
        if ( empty( $field['name'] ) || ! $this->is_row_container_field( $field ) ) {
            return acf_get_value( $post_id, $field );
        }

        $stored = acf_get_metadata( $post_id, $field['name'] );
        $rows = [];

        if ( $field['type'] === 'flexible_content' ) {
            $layouts = array_column( (array) ( $field['layouts'] ?? [] ), 'sub_fields', 'name' );
            $layout_meta = acf_get_metadata( $post_id, "_{$field['name']}_layout_meta" );

            foreach ( is_array( $stored ) ? array_values( $stored ) : [] as $index => $layout ) {
                $rows[ $index ] = [ 'acf_fc_layout' => $layout ];

                if ( in_array( $index, (array) ( $layout_meta['disabled'] ?? [] ), true ) ) {
                    $rows[ $index ]['acf_fc_layout_disabled'] = 1;
                }

                if ( ! empty( $layout_meta['renamed'][ $index ] ) ) {
                    $rows[ $index ]['acf_fc_layout_custom_label'] = $layout_meta['renamed'][ $index ];
                }

                $rows[ $index ] += $this->get_stored_row( $post_id, $field, $index, (array) ( $layouts[ $layout ] ?? [] ) );
            }

            return $rows;
        }

        for ( $index = 0, $count = is_numeric( $stored ) ? (int) $stored : 0; $index < $count; $index++ ) {
            $rows[ $index ] = $this->get_stored_row( $post_id, $field, $index, (array) ( $field['sub_fields'] ?? [] ) );
        }

        return $rows;
    }

    private function get_stored_row( $post_id, array $field, int $index, array $sub_fields ): array {
        $row = [];

        foreach ( $sub_fields as $sub_field ) {
            if ( ! empty( $sub_field['name'] ) && ! empty( $sub_field['key'] ) ) {
                $sub_field['name'] = "{$field['name']}_{$index}_{$sub_field['name']}";
                $row[ $sub_field['key'] ] = $this->get_stored_field_value( $post_id, $sub_field );
            }
        }

        return $row;
    }

    /**
     * Write a field to a translation through ACF. ACF takes the rows of a paginated repeater for
     * edits of the stored ones and would append them, so the whole value is written without paging.
     */
    private function update_translation_field_value( $post_id, array $field, $value ): void {
        if ( ( $field['type'] ?? '' ) === 'repeater' ) {
            $field['pagination'] = 0;
        }

        acf_update_value( $value, $post_id, $field );
        $this->finalize_container_root_value_after_update( $post_id, $field, $value );
    }

    private function persist_field_root_value( $post_id, array $field, $value ): void {
        if ( empty( $field['name'] ) ) {
            return;
        }

        $field_name = (string) $field['name'];
        $term_context = $this->get_term_context( $post_id );

        if ( $term_context ) {
            update_term_meta( $term_context['term_id'], $field_name, $value );
            return;
        }

        $post_entity_id = $this->get_post_entity_id( $post_id );

        if ( $post_entity_id ) {
            update_post_meta( $post_entity_id, $field_name, $value );
            return;
        }

        if ( $this->is_options_post_id( $post_id ) ) {
            update_option( "{$post_id}_{$field_name}", $value );
        }
    }

    private function finalize_container_root_value_after_update( $post_id, array $field, $value ): void {
        if ( ( $field['type'] ?? '' ) !== 'repeater' ) {
            return;
        }

        $row_count = is_array( $value ) ? count( $value ) : 0;
        $this->persist_field_root_value( $post_id, $field, (string) $row_count );
    }

    private function get_flexible_layout_sequence( $value ): array {
        if ( ! is_array( $value ) ) {
            return [];
        }

        $layouts = [];

        foreach ( $value as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }

            $layout_name = isset( $row['acf_fc_layout'] ) ? (string) $row['acf_fc_layout'] : '';

            if ( $layout_name === '' ) {
                continue;
            }

            $layouts[] = $layout_name;
        }

        return $layouts;
    }

    private function persist_options_value_to_base_post_id( string $base_post_id, array $field, $value ): void {
        if ( $this->is_deferred_container_field( $field ) ) {
            $this->persist_options_value_manually( $base_post_id, $field, $value );
            return;
        }

        if ( function_exists( 'acf_update_value' ) ) {
            acf_update_value( $value, $base_post_id, $field );
            $this->finalize_container_root_value_after_update( $base_post_id, $field, $value );
            return;
        }

        if ( ! empty( $field['name'] ) ) {
            update_option( "{$base_post_id}_{$field['name']}", wp_unslash( $value ) );
        }

        if ( ! empty( $field['key'] ) && ! empty( $field['name'] ) ) {
            update_option( "_{$base_post_id}_{$field['name']}", $field['key'] );
        }

        $this->finalize_container_root_value_after_update( $base_post_id, $field, $value );
    }

    private function get_field_sub_value( $value, array $field, ?string $parent_name = null ) {
        if ( ! is_array( $value ) ) {
            return null;
        }

        $field_name = (string) ( $field['name'] ?? '' );
        $original_name = (string) ( $field['_name'] ?? '' );
        $field_key = (string) ( $field['key'] ?? '' );

        if ( $field_name !== '' && array_key_exists( $field_name, $value ) ) {
            return $value[ $field_name ];
        }

        if ( $original_name !== '' && array_key_exists( $original_name, $value ) ) {
            return $value[ $original_name ];
        }

        if ( $field_key !== '' && array_key_exists( $field_key, $value ) ) {
            return $value[ $field_key ];
        }

        if ( $parent_name && $field_name !== '' ) {
            $prefix = $parent_name . '_';

            if ( str_starts_with( $field_name, $prefix ) ) {
                $derived_name = substr( $field_name, strlen( $prefix ) );

                if ( $derived_name !== '' && array_key_exists( $derived_name, $value ) ) {
                    return $value[ $derived_name ];
                }
            }
        }

        return null;
    }

    private function persist_options_value_manually( string $post_id, array $field, $value, ?string $path = null ): void {
        if ( empty( $field['name'] ) ) {
            return;
        }

        $field_name = $path ?: (string) $field['name'];
        $field_type = (string) ( $field['type'] ?? '' );
        $field_key = (string) ( $field['key'] ?? '' );

        if ( in_array( $field_type, [ 'group', 'clone' ], true ) ) {
            update_option( "{$post_id}_{$field_name}", '' );

            if ( $field_key !== '' ) {
                update_option( "_{$post_id}_{$field_name}", $field_key );
            }

            foreach ( $field['sub_fields'] ?? [] as $sub_field ) {
                if ( ! is_array( $sub_field ) || empty( $sub_field['name'] ) ) {
                    continue;
                }

                $sub_value = $this->get_field_sub_value( $value, $sub_field, (string) ( $field['name'] ?? '' ) );
                $this->persist_options_value_manually(
                    $post_id,
                    $sub_field,
                    $sub_value,
                    $field_name . '_' . $sub_field['name']
                );
            }

            return;
        }

        if ( $field_type === 'repeater' ) {
            $rows = is_array( $value ) ? array_values( $value ) : [];
            update_option( "{$post_id}_{$field_name}", (string) count( $rows ) );

            if ( $field_key !== '' ) {
                update_option( "_{$post_id}_{$field_name}", $field_key );
            }

            foreach ( $rows as $index => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }

                foreach ( $field['sub_fields'] ?? [] as $sub_field ) {
                    if ( ! is_array( $sub_field ) || empty( $sub_field['name'] ) ) {
                        continue;
                    }

                    $sub_value = $this->get_field_sub_value( $row, $sub_field, (string) ( $field['name'] ?? '' ) );
                    $this->persist_options_value_manually(
                        $post_id,
                        $sub_field,
                        $sub_value,
                        "{$field_name}_{$index}_{$sub_field['name']}"
                    );
                }
            }

            return;
        }

        if ( $field_type === 'flexible_content' ) {
            $rows = is_array( $value ) ? array_values( $value ) : [];
            update_option( "{$post_id}_{$field_name}", $this->get_flexible_layout_sequence( $rows ) );

            if ( $field_key !== '' ) {
                update_option( "_{$post_id}_{$field_name}", $field_key );
            }

            $layouts_by_name = [];

            foreach ( $field['layouts'] ?? [] as $layout ) {
                if ( is_array( $layout ) && ! empty( $layout['name'] ) ) {
                    $layouts_by_name[ $layout['name'] ] = $layout;
                }
            }

            foreach ( $rows as $index => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }

                $layout_name = isset( $row['acf_fc_layout'] ) ? (string) $row['acf_fc_layout'] : '';

                if ( $layout_name === '' ) {
                    continue;
                }

                update_option( "{$post_id}_{$field_name}_{$index}_acf_fc_layout", $layout_name );

                $layout = $layouts_by_name[ $layout_name ] ?? null;

                if ( ! is_array( $layout ) ) {
                    continue;
                }

                foreach ( $layout['sub_fields'] ?? [] as $sub_field ) {
                    if ( ! is_array( $sub_field ) || empty( $sub_field['name'] ) ) {
                        continue;
                    }

                    $sub_value = $this->get_field_sub_value( $row, $sub_field, (string) ( $field['name'] ?? '' ) );
                    $this->persist_options_value_manually(
                        $post_id,
                        $sub_field,
                        $sub_value,
                        "{$field_name}_{$index}_{$sub_field['name']}"
                    );
                }
            }

            return;
        }

        // The value comes from acf_update_value() and is slashed, as ACF expects: ACF's own options
        // write (acf_update_metadata()) unslashes it, so this one does too. Without that every save
        // of the page added backslashes before the quotes in the rows of a language's container.
        update_option( "{$post_id}_{$field_name}", wp_unslash( $value ) );

        if ( $field_key !== '' ) {
            update_option( "_{$post_id}_{$field_name}", $field_key );
        }
    }

    private function persist_entity_meta_value_manually( string $meta_type, int $entity_id, array $field, $value, ?string $path = null ): void {
        if ( empty( $field['name'] ) ) {
            return;
        }

        $field_name = $path ?: (string) $field['name'];
        $field_type = (string) ( $field['type'] ?? '' );
        $field_key = (string) ( $field['key'] ?? '' );

        $write_meta = static function( string $key, $meta_value ) use ( $meta_type, $entity_id ): void {
            if ( $meta_type === 'term' ) {
                update_term_meta( $entity_id, $key, $meta_value );
                return;
            }

            update_post_meta( $entity_id, $key, $meta_value );
        };

        if ( in_array( $field_type, [ 'group', 'clone' ], true ) ) {
            $write_meta( $field_name, '' );

            if ( $field_key !== '' ) {
                $write_meta( "_{$field_name}", $field_key );
            }

            foreach ( $field['sub_fields'] ?? [] as $sub_field ) {
                if ( ! is_array( $sub_field ) || empty( $sub_field['name'] ) ) {
                    continue;
                }

                $sub_value = $this->get_field_sub_value( $value, $sub_field, (string) ( $field['name'] ?? '' ) );
                $this->persist_entity_meta_value_manually(
                    $meta_type,
                    $entity_id,
                    $sub_field,
                    $sub_value,
                    $field_name . '_' . $sub_field['name']
                );
            }

            return;
        }

        if ( $field_type === 'repeater' ) {
            $rows = is_array( $value ) ? array_values( $value ) : [];
            $write_meta( $field_name, (string) count( $rows ) );

            if ( $field_key !== '' ) {
                $write_meta( "_{$field_name}", $field_key );
            }

            foreach ( $rows as $index => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }

                foreach ( $field['sub_fields'] ?? [] as $sub_field ) {
                    if ( ! is_array( $sub_field ) || empty( $sub_field['name'] ) ) {
                        continue;
                    }

                    $sub_value = $this->get_field_sub_value( $row, $sub_field, (string) ( $field['name'] ?? '' ) );
                    $this->persist_entity_meta_value_manually(
                        $meta_type,
                        $entity_id,
                        $sub_field,
                        $sub_value,
                        "{$field_name}_{$index}_{$sub_field['name']}"
                    );
                }
            }

            return;
        }

        if ( $field_type === 'flexible_content' ) {
            $rows = is_array( $value ) ? array_values( $value ) : [];
            $write_meta( $field_name, $this->get_flexible_layout_sequence( $rows ) );

            if ( $field_key !== '' ) {
                $write_meta( "_{$field_name}", $field_key );
            }

            $layouts_by_name = [];

            foreach ( $field['layouts'] ?? [] as $layout ) {
                if ( is_array( $layout ) && ! empty( $layout['name'] ) ) {
                    $layouts_by_name[ $layout['name'] ] = $layout;
                }
            }

            foreach ( $rows as $index => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }

                $layout_name = isset( $row['acf_fc_layout'] ) ? (string) $row['acf_fc_layout'] : '';

                if ( $layout_name === '' ) {
                    continue;
                }

                $write_meta( "{$field_name}_{$index}_acf_fc_layout", $layout_name );

                $layout = $layouts_by_name[ $layout_name ] ?? null;

                if ( ! is_array( $layout ) ) {
                    continue;
                }

                foreach ( $layout['sub_fields'] ?? [] as $sub_field ) {
                    if ( ! is_array( $sub_field ) || empty( $sub_field['name'] ) ) {
                        continue;
                    }

                    $sub_value = $this->get_field_sub_value( $row, $sub_field, (string) ( $field['name'] ?? '' ) );
                    $this->persist_entity_meta_value_manually(
                        $meta_type,
                        $entity_id,
                        $sub_field,
                        $sub_value,
                        "{$field_name}_{$index}_{$sub_field['name']}"
                    );
                }
            }

            return;
        }

        $write_meta( $field_name, $value );

        if ( $field_key !== '' ) {
            $write_meta( "_{$field_name}", $field_key );
        }
    }

    private function get_canonical_field_definition( array $field ): array {
        if ( ! empty( $field['key'] ) && function_exists( 'acf_get_field' ) ) {
            $resolved_field = acf_get_field( $field['key'] );

            if ( is_array( $resolved_field ) ) {
                return $this->normalize_field_translation_settings( $resolved_field );
            }
        }

        return $this->normalize_field_translation_settings( $field );
    }

    private function is_readonly_translated_options_field( $post_id, array $field ): bool {
        if ( ! is_string( $post_id ) || ! $this->is_translated_options_post_id( $post_id ) ) {
            return false;
        }

        return $this->get_translation_mode( $field ) === 'shared';
    }

    private function is_post_translation_source( int $post_id ): bool {
        $post = get_post( $post_id );

        if ( ! $post instanceof \WP_Post || ! $this->is_translatable_post_type_for_acf( $post->post_type ) ) {
            return true;
        }

        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $trid = WP_LOC::instance()->db->get_trid( $post_id, $element_type );

        if ( ! $trid ) {
            return true;
        }

        $translations = WP_LOC::instance()->db->get_element_translations( $trid, $element_type );
        $current_lang = WP_LOC::instance()->db->get_element_language( $post_id, $element_type );

        if ( ! $current_lang || empty( $translations[ $current_lang ] ) ) {
            return true;
        }

        return empty( $translations[ $current_lang ]->source_language_code );
    }

    private function is_term_translation_source( int $term_id, string $taxonomy ): bool {
        if ( ! WP_LOC_Terms::is_translatable( $taxonomy ) ) {
            return true;
        }

        $translations = WP_LOC_Terms::get_term_translations( $term_id, $taxonomy );
        $current_lang = WP_LOC_Terms::get_term_language( $term_id, $taxonomy );

        if ( ! $current_lang || empty( $translations[ $current_lang ] ) ) {
            return true;
        }

        return empty( $translations[ $current_lang ]->source_language_code );
    }

    private function is_readonly_translated_entity_field( $post_id, array $field ): bool {
        if ( self::$processing_entity_field_sync ) {
            return false;
        }

        if ( $this->get_translation_mode( $field ) !== 'shared' ) {
            return false;
        }

        $term_context = $this->get_term_context( $post_id );

        if ( $term_context ) {
            return ! $this->is_term_translation_source( $term_context['term_id'], $term_context['taxonomy'] );
        }

        $post_entity_id = $this->get_post_entity_id( $post_id );

        return $post_entity_id ? ! $this->is_post_translation_source( $post_entity_id ) : false;
    }

    private function get_translatable_option_value( string $language, string $field_name, string $base_post_id = 'options' ) {
        $translated_post_id = $this->get_translated_options_post_id( $language, $base_post_id );
        $value = get_option( "{$translated_post_id}_{$field_name}", false );

        if ( $value !== false ) {
            return $value;
        }

        $locale = $this->get_language_locale( $language ) ?: $this->get_context_locale();

        if ( $locale ) {
            $legacy_value = get_option( "{$base_post_id}_{$locale}_{$field_name}", false );

            if ( $legacy_value !== false ) {
                update_option( "{$translated_post_id}_{$field_name}", $legacy_value );
                return $legacy_value;
            }

            $legacy_value = get_option( "_{$base_post_id}_{$locale}_{$field_name}", false );
            if ( $legacy_value !== false ) {
                return $legacy_value;
            }
        }

        return false;
    }

    private function build_options_meta( string $post_id ): array {
        if ( ! function_exists( 'acf_get_option_meta' ) ) {
            return [];
        }

        $all_meta = acf_get_option_meta( $post_id );
        $meta = [];

        foreach ( $all_meta as $key => $value ) {
            if ( isset( $all_meta[ "_{$key}" ] ) ) {
                $meta[ $key ] = $value[0];
                $meta[ "_{$key}" ] = $all_meta[ "_{$key}" ][0];
            }
        }

        return $meta;
    }

    private function translated_options_field_has_stored_value( string $post_id, string $field_name ): bool {
        $meta = $this->build_options_meta( $post_id );

        if ( array_key_exists( $field_name, $meta ) || array_key_exists( "_{$field_name}", $meta ) ) {
            return true;
        }

        $prefix = "{$field_name}_";

        foreach ( array_keys( $meta ) as $meta_key ) {
            if ( is_string( $meta_key ) && str_starts_with( $meta_key, $prefix ) ) {
                return true;
            }
        }

        return false;
    }

    private function build_post_meta( int $post_id ): array {
        $all_meta = get_post_meta( $post_id );
        $meta = [];

        foreach ( $all_meta as $key => $value ) {
            if ( isset( $all_meta[ "_{$key}" ] ) ) {
                $meta[ $key ] = $value[0] ?? '';
                $meta[ "_{$key}" ] = $all_meta[ "_{$key}" ][0] ?? '';
            }
        }

        return $meta;
    }

    private function build_user_meta( int $user_id ): array {
        $all_meta = get_user_meta( $user_id );
        $meta = [];

        foreach ( $all_meta as $key => $value ) {
            $meta[ $key ] = $value[0] ?? '';
        }

        return $meta;
    }

    private function get_language_meta_suffix( string $language ): string {
        return WP_LOC_DB::to_db_language_code( $language ) ?: $language;
    }

    private function get_user_translated_meta_key( string $field_name, string $language ): string {
        return $field_name . '_' . $this->get_language_meta_suffix( $language );
    }

    private function get_user_acf_context_language(): string {
        return $this->get_context_language();
    }

    private function is_user_translatable_field( array $field ): bool {
        return ! empty( $field['name'] ) && $this->get_translation_mode( $field ) === 'translatable';
    }

    private function get_user_field_reference( int $user_id, string $field_name ): ?string {
        $reference = get_user_meta( $user_id, "_{$field_name}", true );

        return is_string( $reference ) && $reference !== '' ? $reference : null;
    }

    private function persist_user_translated_value( int $user_id, string $language, array $field, $value ): void {
        if ( empty( $field['name'] ) ) {
            return;
        }

        $field_name = (string) $field['name'];
        $translated_key = $this->get_user_translated_meta_key( $field_name, $language );

        update_user_meta( $user_id, $translated_key, $value );

        if ( ! empty( $field['key'] ) ) {
            update_user_meta( $user_id, "_{$translated_key}", (string) $field['key'] );
        }
    }

    /**
     * Called when the default language changes from $from to $to (slugs). Values of the default
     * language live in the base rows — {post_id}_{field} for options pages, {field} in user meta —
     * and the other languages' in their own rows: {post_id}_{slug}_{field} and {field}_{code}.
     * For every translatable top-level field that $to has a value of its own, $to's rows become
     * the base rows and the old base rows become $from's. A field $to has no value for showed
     * the base value as its fallback and keeps showing it; shared fields keep one base value.
     * Base values keep the IDs of the default language, so the ones that stay are mapped to $to.
     *
     * @return array{options: int, users: int} Moved fields on options pages, and user rows.
     */
    public function move_default_language_values( string $from, string $to ): array {
        return [
            'options' => $this->move_options_page_default_values( $from, $to ),
            'users'   => $this->move_user_default_values( $from, $to ),
        ];
    }

    /**
     * Top-level fields of the given field groups as name => field, with translation settings.
     *
     * @return array<string,array>
     */
    private function get_top_level_fields( array $field_groups ): array {
        $fields = [];

        foreach ( $field_groups as $field_group ) {
            $group_fields = is_array( $field_group ) && function_exists( 'acf_get_fields' ) ? acf_get_fields( $field_group ) : [];

            foreach ( (array) $group_fields as $field ) {
                if ( is_array( $field ) && ! empty( $field['name'] ) ) {
                    $fields[ (string) $field['name'] ] = $this->normalize_field_translation_settings( $field );
                }
            }
        }

        return $fields;
    }

    /**
     * The top-level field a stored row name (without its post_id/language prefix) belongs to:
     * the field itself ({name}) or its sub-values ({name}_0_sub, {name}_sub). The longest
     * matching name wins, so "title_extra" is not taken for a sub-value of "title".
     */
    private function get_row_owner_field( string $rest, array $names_longest_first ): ?string {
        foreach ( $names_longest_first as $name ) {
            if ( $rest === $name || str_starts_with( $rest, $name . '_' ) ) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The top-level field a stored row belongs to. The row's reference (the field key ACF stores
     * in "_{row}") decides: a key of the field or of its sub-fields — a clone's composite key by
     * its clone field — gives the field, a key no field has any more gives none. A row without a
     * reference is placed by its name.
     */
    private function get_option_row_owner( string $rest, ?string $reference, array $names_longest_first, array $key_owners ): ?string {
        if ( $reference === null || $reference === '' ) {
            return $this->get_row_owner_field( $rest, $names_longest_first );
        }

        $candidates = $key_owners[ $reference ] ?? [];

        for ( $offset = 0; ( $position = strpos( $reference, '_field_', $offset ) ) !== false; $offset = $position + 1 ) {
            $candidates = array_merge( $candidates, $key_owners[ substr( $reference, 0, $position ) ] ?? [] );
        }

        // A key can belong to several fields (a clone repeats the keys it clones), and under the
        // base prefix "{slug}_{field}" rows carry the field's key but belong to a language: the
        // field whose name the row starts with wins, the longest one.
        $owner = null;

        foreach ( array_unique( $candidates ) as $candidate ) {
            if ( ( $rest === $candidate || str_starts_with( $rest, $candidate . '_' ) ) && strlen( $candidate ) > strlen( (string) $owner ) ) {
                $owner = $candidate;
            }
        }

        return $owner;
    }

    /**
     * Field key => names of the top-level fields it belongs to, for every field of the given field groups.
     *
     * @return array<string,string[]>
     */
    private function get_field_key_owners( array $field_groups ): array {
        $owners = [];

        foreach ( $field_groups as $field_group ) {
            $fields = is_array( $field_group ) && function_exists( 'acf_get_fields' ) ? acf_get_fields( $field_group ) : [];

            foreach ( (array) $fields as $top_field ) {
                if ( ! is_array( $top_field ) || empty( $top_field['name'] ) ) {
                    continue;
                }

                $walk = static function ( array $field ) use ( &$walk, &$owners, $top_field ): void {
                    if ( ! empty( $field['key'] ) ) {
                        $owners[ (string) $field['key'] ][] = (string) $top_field['name'];
                    }

                    foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub_field ) {
                        if ( is_array( $sub_field ) ) {
                            $walk( $sub_field );
                        }
                    }

                    foreach ( (array) ( $field['layouts'] ?? [] ) as $layout ) {
                        foreach ( (array) ( $layout['sub_fields'] ?? [] ) as $sub_field ) {
                            if ( is_array( $sub_field ) ) {
                                $walk( $sub_field );
                            }
                        }
                    }
                };

                $walk( $top_field );
            }
        }

        return $owners;
    }

    /**
     * Rows of one field under one prefix, value and reference rows, keyed by their name after the
     * prefix (references with a leading "_").
     *
     * @param array<string,string> $option_rows option name => value of the options page's rows
     * @return array<string,string> key => full option name
     */
    private function collect_field_option_rows( array $option_rows, string $prefix, string $field_name, array $names_longest_first, array $key_owners ): array {
        $rows = [];

        foreach ( array_keys( $option_rows ) as $option_name ) {
            $option_name = (string) $option_name;
            $reference = str_starts_with( $option_name, '_' . $prefix ) ? '_' : '';

            if ( ! $reference && ! str_starts_with( $option_name, $prefix ) ) {
                continue;
            }

            $rest = substr( $option_name, strlen( $reference . $prefix ) );
            $field_key = $option_rows[ '_' . $prefix . $rest ] ?? null;

            if ( $this->get_option_row_owner( $rest, is_string( $field_key ) ? $field_key : null, $names_longest_first, $key_owners ) === $field_name ) {
                $rows[ $reference . $rest ] = $option_name;
            }
        }

        return $rows;
    }

    private function move_options_page_default_values( string $from, string $to ): int {
        global $wpdb;

        if ( ! function_exists( 'acf_get_field_groups' ) ) {
            return 0;
        }

        $field_groups = (array) acf_get_field_groups();
        $fields = $this->get_top_level_fields( $field_groups );

        if ( ! $fields ) {
            return 0;
        }

        $key_owners = $this->get_field_key_owners( $field_groups );
        $names = array_map( 'strval', array_keys( $fields ) );
        usort( $names, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
        $to_locale = $this->get_language_locale( $to );
        $from_locale = $this->get_language_locale( $from );
        $moved = 0;
        $touched = [];

        foreach ( array_unique( $this->get_options_base_post_ids() ) as $base_post_id ) {
            $option_rows = [];

            foreach ( (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                $wpdb->esc_like( $base_post_id . '_' ) . '%',
                $wpdb->esc_like( '_' . $base_post_id . '_' ) . '%'
            ) ) as $row ) {
                $option_rows[ (string) $row->option_name ] = (string) $row->option_value;
            }

            foreach ( $fields as $field_name => $field ) {
                $field_name = (string) $field_name;
                $base_rows = $this->collect_field_option_rows( $option_rows, "{$base_post_id}_", $field_name, $names, $key_owners );

                // Shared and untranslated fields keep one value for all languages, stored with the
                // IDs of the default language: they become the new default language's IDs.
                if ( ! in_array( $this->get_translation_mode( $field ), [ 'translatable', 'copy_once' ], true ) ) {
                    $this->map_option_rows_to_language( $base_rows, [], $to, $touched );
                    continue;
                }

                $to_rows = $this->collect_field_option_rows( $option_rows, "{$base_post_id}_{$to}_", $field_name, $names, $key_owners );

                if ( ! isset( $to_rows[ $field_name ] ) && $to_locale && $to_locale !== $to ) {
                    // Values saved before options pages were keyed by slug.
                    $to_rows = $this->collect_field_option_rows( $option_rows, "{$base_post_id}_{$to_locale}_", $field_name, $names, $key_owners );
                }

                if ( ! isset( $to_rows[ $field_name ] ) ) {
                    // $to showed the base value as its fallback, with its own IDs, and keeps
                    // showing it; $from falls back to the same value, mapped back to its IDs.
                    $this->map_option_rows_to_language( $base_rows, [], $to, $touched );
                    continue;
                }

                $stale_rows = $this->collect_field_option_rows( $option_rows, "{$base_post_id}_{$from}_", $field_name, $names, $key_owners );

                if ( $from_locale && $from_locale !== $from ) {
                    $stale_rows += $this->collect_field_option_rows( $option_rows, "{$base_post_id}_{$from_locale}_", $field_name, $names, $key_owners );
                }

                foreach ( $stale_rows as $option_name ) {
                    $wpdb->delete( $wpdb->options, [ 'option_name' => $option_name ] );
                    $touched[] = $option_name;
                }

                // The old base rows become $from's, exactly as they are.
                foreach ( $base_rows as $key => $option_name ) {
                    $from_name = $this->prefixed_option_row_name( $key, "{$base_post_id}_{$from}_" );

                    $wpdb->query( $wpdb->prepare(
                        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) SELECT %s, option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
                        $from_name,
                        $option_name
                    ) );
                    $touched[] = $from_name;
                }

                if ( ! isset( $base_rows[ $field_name ] ) ) {
                    // $from had no value and showed it empty; without a row of its own it would
                    // now fall back to $to's value.
                    $wpdb->insert( $wpdb->options, [ 'option_name' => "{$base_post_id}_{$from}_{$field_name}", 'option_value' => '', 'autoload' => 'no' ] );
                    $touched[] = "{$base_post_id}_{$from}_{$field_name}";
                }

                // Sub-values $to has none of were its fallback, shown with its own IDs.
                $this->map_option_rows_to_language( $base_rows, $to_rows, $to, $touched );

                foreach ( $to_rows as $key => $option_name ) {
                    $base_name = $this->prefixed_option_row_name( $key, "{$base_post_id}_" );

                    $wpdb->delete( $wpdb->options, [ 'option_name' => $base_name ] );
                    $wpdb->update( $wpdb->options, [ 'option_name' => $base_name ], [ 'option_name' => $option_name ] );
                    $touched[] = $base_name;
                    $touched[] = $option_name;
                }

                $moved++;
            }
        }

        if ( $touched ) {
            foreach ( array_unique( $touched ) as $option_name ) {
                wp_cache_delete( $option_name, 'options' );
            }

            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        }

        return $moved;
    }

    /** A collected row key ("rest" or "_rest") under another prefix, keeping the reference underscore. */
    private function prefixed_option_row_name( string $key, string $prefix ): string {
        return str_starts_with( $key, '_' ) ? '_' . $prefix . substr( $key, 1 ) : $prefix . $key;
    }

    /**
     * Map the stored IDs of option rows (value rows, skipping the keys in $except) to their
     * translations in $language. Each row's field comes from its reference row; containers keep
     * their row counts.
     */
    private function map_option_rows_to_language( array $rows, array $except, string $language, array &$touched ): void {
        global $wpdb;

        if ( ! function_exists( 'acf_get_field' ) ) {
            return;
        }

        foreach ( $rows as $key => $option_name ) {
            if ( str_starts_with( (string) $key, '_' ) || isset( $except[ $key ] ) ) {
                continue;
            }

            $field_key = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_' . $option_name ) );
            $field = is_string( $field_key ) && $field_key !== '' ? acf_get_field( $field_key ) : null;

            if ( ! is_array( $field ) || $this->is_deferred_container_field( $field ) ) {
                continue;
            }

            $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option_name ) );

            if ( $raw === null || $raw === '' ) {
                continue;
            }

            $value = maybe_unserialize( $raw );
            $mapped = $this->map_field_value_to_language( $value, $field, $language );

            if ( (string) maybe_serialize( $mapped ) !== (string) $raw ) {
                $wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $mapped ) ], [ 'option_name' => $option_name ] );
                $touched[] = $option_name;
            }
        }
    }

    private function move_user_default_values( string $from, string $to ): int {
        global $wpdb;

        $to_suffix = $this->get_language_meta_suffix( $to );
        $from_suffix = $this->get_language_meta_suffix( $from );
        $moved = 0;
        $users = [];

        foreach ( $this->get_top_level_fields( $this->get_user_field_groups() ) as $field_name => $field ) {
            $field_name = (string) $field_name;

            // User values are stored whole under one key; container sub-values stay in the base.
            if ( ! $this->is_user_translatable_field( $field ) || in_array( $field['type'] ?? '', [ 'repeater', 'group', 'flexible_content', 'clone' ], true ) ) {
                continue;
            }

            $to_key = "{$field_name}_{$to_suffix}";
            $from_key = "{$field_name}_{$from_suffix}";
            $user_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s",
                $to_key
            ) ) );

            foreach ( $user_ids as $user_id ) {
                $wpdb->query( $wpdb->prepare(
                    "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key IN (%s, %s)",
                    $user_id,
                    $from_key,
                    "_{$from_key}"
                ) );

                if ( ! $wpdb->update( $wpdb->usermeta, [ 'meta_key' => $from_key ], [ 'user_id' => $user_id, 'meta_key' => $field_name ] ) ) {
                    // $from had no value; an empty row keeps it from falling back to $to's.
                    $wpdb->insert( $wpdb->usermeta, [ 'user_id' => $user_id, 'meta_key' => $from_key, 'meta_value' => '' ] );
                }

                $wpdb->query( $wpdb->prepare(
                    "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value) SELECT user_id, %s, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
                    "_{$from_key}",
                    $user_id,
                    "_{$field_name}"
                ) );
                $wpdb->update( $wpdb->usermeta, [ 'meta_key' => $field_name ], [ 'user_id' => $user_id, 'meta_key' => $to_key ] );
                $wpdb->delete( $wpdb->usermeta, [ 'user_id' => $user_id, 'meta_key' => "_{$to_key}" ] );
                $users[ $user_id ] = true;
                $moved++;
            }
        }

        foreach ( array_keys( $users ) as $user_id ) {
            wp_cache_delete( $user_id, 'user_meta' );
        }

        return $moved;
    }

    public function __construct() {
        add_action( 'add_meta_boxes', [ $this, 'register_field_group_mode_meta_box' ] );
        add_action( 'acf/render_field_settings', [ $this, 'add_translation_mode_setting' ] );
        add_filter( 'acf/load_field_group', [ $this, 'inject_field_group_mode' ], 20 );
        add_filter( 'acf/pre_update_field_group', [ $this, 'prepare_field_group_mode_for_save' ], 20 );
        add_filter( 'acf/pre_save_json_file', [ $this, 'inject_field_group_mode_into_json_export' ], 20 );
        add_filter( 'acf/update_field', [ $this, 'sync_wpml_compat_field_settings' ], 20 );
        add_action( 'acf/update_field_group', [ $this, 'save_field_group_mode' ], 5 );
        add_filter( 'acf/pre_load_reference', [ $this, 'handle_pre_load_reference' ], 10, 3 );
        add_filter( 'acf/validate_post_id', [ $this, 'handle_validate_post_id' ], 10, 2 );
        add_filter( 'acf/pre_update_value', [ $this, 'handle_pre_update_value' ], 10, 4 );
        add_filter( 'acf/update_value', [ $this, 'handle_update_value' ], 10, 3 );
        add_filter( 'acf/update_value/type=nav_menu', [ $this, 'normalize_nav_menu_field_value_on_save' ], 20, 3 );
        add_filter( 'acf/load_field', [ $this, 'handle_load_field' ] );
        add_filter( 'acf/prepare_field', [ $this, 'prepare_readonly_choice_field' ], 20 );
        add_filter( 'acf/load_field/type=nav_menu', [ $this, 'filter_nav_menu_field_choices' ], 30 );
        add_filter( 'acf/fields/post_object/query', [ $this, 'filter_post_choice_query' ], 20, 3 );
        add_filter( 'acf/fields/page_link/query', [ $this, 'filter_post_choice_query' ], 20, 3 );
        add_filter( 'acf/fields/relationship/query', [ $this, 'filter_post_choice_query' ], 20, 3 );
        add_filter( 'acf/fields/taxonomy/query', [ $this, 'filter_taxonomy_choice_query' ], 20, 3 );
        add_filter( 'acf/pre_load_meta', [ $this, 'handle_pre_load_meta' ], 10, 2 );
        add_filter( 'acf/pre_load_value', [ $this, 'handle_pre_load_value' ], 10, 3 );
        add_filter( 'acf/load_value/type=nav_menu', [ $this, 'translate_nav_menu_field_value' ], 20, 3 );
        add_action( 'acf/save_post', [ $this, 'sync_deferred_container_fields' ], 20 );
        add_action( 'acf/update_field_group', [ $this, 'save_translatable_fields_config' ], 20 );
        add_filter( 'manage_acf-field-group_posts_columns', [ $this, 'add_field_group_mode_column' ], 11 );
        add_action( 'manage_acf-field-group_posts_custom_column', [ $this, 'render_field_group_mode_column' ], 10, 2 );
        add_action( 'personal_options', [ $this, 'render_user_profile_language_field' ] );
        add_action( 'show_user_profile', [ $this, 'render_user_profile_language_field' ] );
        add_action( 'edit_user_profile', [ $this, 'render_user_profile_language_field' ] );
        add_filter( 'wp_redirect', [ $this, 'preserve_user_profile_language_redirect' ], 10, 2 );
    }

    public function render_user_profile_language_field(): void {
        if ( ! is_admin() ) {
            return;
        }

        $language = $this->get_user_acf_context_language();

        if ( ! $language ) {
            return;
        }

        printf(
            '<input type="hidden" name="wp_loc_edit_lang" value="%s">',
            esc_attr( $language )
        );
    }

    public function preserve_user_profile_language_redirect( string $location, int $status ): string {
        unset( $status );

        if ( empty( $_POST['wp_loc_edit_lang'] ) || ! is_scalar( $_POST['wp_loc_edit_lang'] ) ) {
            return $location;
        }

        if ( strpos( $location, 'profile.php' ) === false && strpos( $location, 'user-edit.php' ) === false ) {
            return $location;
        }

        $language = WP_LOC_Routing::normalize_language_context( sanitize_text_field( wp_unslash( (string) $_POST['wp_loc_edit_lang'] ) ) );

        if ( ! $language ) {
            return $location;
        }

        return add_query_arg( 'wp_loc_lang', $language, $location );
    }

    private function get_context_language(): string {
        $request_language = $this->get_requested_language_context();

        if ( $request_language ) {
            return $request_language;
        }

        return WP_LOC_Routing::is_frontend_ajax_request() || ! is_admin()
            ? wp_loc_get_current_lang()
            : wp_loc_get_admin_lang();
    }

    private function get_requested_language_context(): ?string {
        foreach ( [ 'wp_loc_edit_lang', 'wpml_edit_lang', 'wp_loc_lang', 'lang', 'wpml_lang', '_wpml_lang' ] as $key ) {
            if ( empty( $_REQUEST[ $key ] ) || ! is_scalar( $_REQUEST[ $key ] ) ) {
                continue;
            }

            $language = WP_LOC_Routing::normalize_language_context( sanitize_text_field( wp_unslash( (string) $_REQUEST[ $key ] ) ) );

            if ( $language ) {
                return $language;
            }
        }

        return null;
    }

    private function get_acf_query_context_language( $post_id = null ): string {
        if ( $post_id === null || $post_id === '' ) {
            $post_id = $this->get_current_admin_acf_post_id();
        }

        $post_entity_id = $this->get_post_entity_id( $post_id );
        if ( $post_entity_id ) {
            $post_lang = $this->get_post_language( $post_entity_id );
            if ( $post_lang ) {
                return $post_lang;
            }
        }

        $term_context = $this->get_term_context( $post_id );
        if ( $term_context ) {
            $term_lang = WP_LOC_Terms::get_term_language( $term_context['term_id'], $term_context['taxonomy'] );
            if ( $term_lang ) {
                return $term_lang;
            }
        }

        if ( $this->is_options_post_id( $post_id ) ) {
            $options_lang = $this->get_options_post_id_language( $post_id );
            if ( $options_lang ) {
                return $options_lang;
            }
        }

        return $this->get_context_language();
    }

    private function get_post_types_from_acf_query_args( array $args ): array {
        $post_type = $args['post_type'] ?? [];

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

    private function get_taxonomies_from_acf_field( array $field, array $args = [] ): array {
        $taxonomy = $args['taxonomy'] ?? ( $field['taxonomy'] ?? [] );

        if ( is_string( $taxonomy ) ) {
            $taxonomy = [ $taxonomy ];
        }

        if ( ! is_array( $taxonomy ) || empty( $taxonomy ) ) {
            return [];
        }

        return array_values( array_filter( array_map( 'sanitize_key', $taxonomy ) ) );
    }

    private function get_post_entity_id( $post_id ): ?int {
        if ( is_numeric( $post_id ) ) {
            $resolved = (int) $post_id;

            return $resolved > 0 ? $resolved : null;
        }

        if ( is_string( $post_id ) && preg_match( '/^post_(\d+)$/', $post_id, $matches ) ) {
            $resolved = (int) $matches[1];

            return $resolved > 0 ? $resolved : null;
        }

        return null;
    }

    private function get_term_context( $post_id ): ?array {
        if ( ! function_exists( 'acf_decode_post_id' ) ) {
            return null;
        }

        $decoded = acf_decode_post_id( $post_id );

        if ( empty( $decoded['type'] ) || $decoded['type'] !== 'term' || empty( $decoded['id'] ) ) {
            return null;
        }

        global $wpdb;

        $term_id = (int) $decoded['id'];
        $taxonomy = $wpdb->get_var( $wpdb->prepare(
            "SELECT taxonomy FROM {$wpdb->term_taxonomy} WHERE term_id = %d ORDER BY term_taxonomy_id ASC LIMIT 1",
            $term_id
        ) );

        if ( ! is_string( $taxonomy ) || $taxonomy === '' || ! WP_LOC_Terms::is_translatable( $taxonomy ) ) {
            return null;
        }

        return [
            'term_id'  => $term_id,
            'taxonomy' => $taxonomy,
            'post_id'  => $taxonomy . '_' . $term_id,
        ];
    }

    private function get_current_admin_acf_post_id() {
        if ( ! is_admin() ) {
            return null;
        }

        foreach ( [ '_acf_post_id', 'post_id', 'post', 'post_ID' ] as $key ) {
            if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) {
                $value = sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) );
                return is_numeric( $value ) ? (int) $value : $value;
            }

            if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ) {
                $value = sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) );
                return is_numeric( $value ) ? (int) $value : $value;
            }
        }

        if ( isset( $_GET['tag_ID'], $_GET['taxonomy'] ) && is_scalar( $_GET['tag_ID'] ) && is_scalar( $_GET['taxonomy'] ) ) {
            $term_id = (int) $_GET['tag_ID'];
            $taxonomy = sanitize_key( wp_unslash( (string) $_GET['taxonomy'] ) );

            if ( $term_id > 0 && taxonomy_exists( $taxonomy ) ) {
                return "{$taxonomy}_{$term_id}";
            }
        }

        if ( empty( $_GET['page'] ) || ! is_scalar( $_GET['page'] ) ) {
            return null;
        }

        $page = sanitize_key( wp_unslash( (string) $_GET['page'] ) );
        if ( ! function_exists( 'acf_get_options_pages' ) ) {
            return null;
        }

        foreach ( (array) acf_get_options_pages() as $options_page ) {
            $menu_slug = isset( $options_page['menu_slug'] ) ? sanitize_key( (string) $options_page['menu_slug'] ) : '';

            if ( $menu_slug !== $page ) {
                continue;
            }

            $base_post_id = ! empty( $options_page['post_id'] ) && is_string( $options_page['post_id'] )
                ? $options_page['post_id']
                : 'options';
            $current_language = $this->get_context_language();
            $default_language = WP_LOC_Languages::get_default_language();

            return $current_language && $current_language !== $default_language
                ? $this->get_translated_options_post_id( $current_language, $base_post_id )
                : $base_post_id;
        }

        return null;
    }

    private function get_term_acf_post_id( int $term_id, string $taxonomy ): string {
        return $taxonomy . '_' . $term_id;
    }

    private function get_term_translation_targets( int $term_id, string $taxonomy ): array {
        $translations = WP_LOC_Terms::get_term_translations( $term_id, $taxonomy );
        $targets = [];

        foreach ( $translations as $translation ) {
            $target_id = WP_LOC_Terms::get_term_id_from_taxonomy_id( (int) ( $translation->element_id ?? 0 ), $taxonomy );

            if ( $target_id && $target_id !== $term_id ) {
                $targets[] = (int) $target_id;
            }
        }

        return $targets;
    }

    private function sync_shared_term_field_value( int $term_id, string $taxonomy, array $field, $value ): void {
        if ( empty( $field['key'] ) || ! function_exists( 'acf_update_value' ) ) {
            return;
        }

        if ( ! $this->is_term_translation_source( $term_id, $taxonomy ) ) {
            return;
        }

        $field = $this->get_canonical_field_definition( $field );
        $row_container = $this->get_row_container_ancestor_field( $field );

        static $syncing = [];

        $source_key = $taxonomy . ':' . $term_id . ':' . $field['key'];

        if ( isset( $syncing[ $source_key ] ) ) {
            return;
        }

        $syncing[ $source_key ] = true;

        foreach ( $this->get_term_translation_targets( $term_id, $taxonomy ) as $target_id ) {
            $target_key = $taxonomy . ':' . $target_id . ':' . $field['key'];

            if ( isset( $syncing[ $target_key ] ) ) {
                continue;
            }

            $target_lang = WP_LOC_Terms::get_term_language( $target_id, $taxonomy );
            $target_value = $this->map_field_value_to_language( $value, $field, $target_lang );

            $syncing[ $target_key ] = true;
            $was_processing = self::$processing_entity_field_sync;
            self::$processing_entity_field_sync = true;

            if ( in_array( (string) ( $field['type'] ?? '' ), [ 'group', 'clone' ], true ) ) {
                $this->persist_entity_meta_value_manually( 'term', $target_id, $field, $target_value );
            } else {
                $this->update_translation_field_value( $this->get_term_acf_post_id( $target_id, $taxonomy ), $field, $target_value );
            }

            self::$processing_entity_field_sync = $was_processing;

            if ( $this->is_row_container_field( $field ) ) {
                $this->sync_row_container_structure_from_term_source( $term_id, $target_id, $field );
            }

            if ( $row_container && ( $row_container['key'] ?? '' ) !== ( $field['key'] ?? '' ) ) {
                $this->sync_row_container_structure_from_term_source( $term_id, $target_id, $row_container );
            }

            unset( $syncing[ $target_key ] );
        }

        unset( $syncing[ $source_key ] );
    }

    private function sync_copy_once_term_field_value( int $term_id, string $taxonomy, array $field, $value ): void {
        if ( empty( $field['key'] ) || empty( $field['name'] ) || ! function_exists( 'acf_update_value' ) ) {
            return;
        }

        if ( ! $this->is_term_translation_source( $term_id, $taxonomy ) ) {
            return;
        }

        $field = $this->get_canonical_field_definition( $field );
        $row_container = $this->get_row_container_ancestor_field( $field );

        static $syncing = [];

        $source_key = $taxonomy . ':' . $term_id . ':' . $field['key'] . ':copy_once';

        if ( isset( $syncing[ $source_key ] ) ) {
            return;
        }

        $syncing[ $source_key ] = true;

        foreach ( $this->get_term_translation_targets( $term_id, $taxonomy ) as $target_id ) {
            $target_key = $taxonomy . ':' . $target_id . ':' . $field['key'] . ':copy_once';

            if ( isset( $syncing[ $target_key ] ) || metadata_exists( 'term', $target_id, $field['name'] ) ) {
                continue;
            }

            $target_lang = WP_LOC_Terms::get_term_language( $target_id, $taxonomy );
            $target_value = $this->map_field_value_to_language( $value, $field, $target_lang );

            $syncing[ $target_key ] = true;
            $was_processing = self::$processing_entity_field_sync;
            self::$processing_entity_field_sync = true;

            if ( in_array( (string) ( $field['type'] ?? '' ), [ 'group', 'clone' ], true ) ) {
                $this->persist_entity_meta_value_manually( 'term', $target_id, $field, $target_value );
            } else {
                $this->update_translation_field_value( $this->get_term_acf_post_id( $target_id, $taxonomy ), $field, $target_value );
            }

            self::$processing_entity_field_sync = $was_processing;

            if ( $this->is_row_container_field( $field ) ) {
                $this->sync_row_container_structure_from_term_source( $term_id, $target_id, $field );
            }

            if ( $row_container && ( $row_container['key'] ?? '' ) !== ( $field['key'] ?? '' ) ) {
                $this->sync_row_container_structure_from_term_source( $term_id, $target_id, $row_container );
            }

            unset( $syncing[ $target_key ] );
        }

        unset( $syncing[ $source_key ] );
    }

    private function get_term_copy_once_source_id( int $term_id, string $taxonomy, array $field ): ?int {
        if ( empty( $field['name'] ) ) {
            return null;
        }

        if ( metadata_exists( 'term', $term_id, $field['name'] ) ) {
            return null;
        }

        $translations = WP_LOC_Terms::get_term_translations( $term_id, $taxonomy );
        $current_lang = WP_LOC_Terms::get_term_language( $term_id, $taxonomy );

        if ( ! $current_lang || empty( $translations[ $current_lang ] ) ) {
            return null;
        }

        $source_lang = $translations[ $current_lang ]->source_language_code ?? null;

        if ( ! $source_lang ) {
            return null;
        }

        return WP_LOC_Terms::get_term_translation( $term_id, $taxonomy, $source_lang );
    }

    private function get_term_shared_source_id( int $term_id, string $taxonomy, array $field, bool $ignore_existing_value = false ): ?int {
        if ( empty( $field['name'] ) ) {
            return null;
        }

        if ( ! $ignore_existing_value && metadata_exists( 'term', $term_id, $field['name'] ) ) {
            return null;
        }

        $translations = WP_LOC_Terms::get_term_translations( $term_id, $taxonomy );
        $current_lang = WP_LOC_Terms::get_term_language( $term_id, $taxonomy );

        if ( ! $current_lang || empty( $translations[ $current_lang ] ) ) {
            return null;
        }

        $source_lang = $translations[ $current_lang ]->source_language_code ?? null;

        if ( ! $source_lang ) {
            return null;
        }

        return WP_LOC_Terms::get_term_translation( $term_id, $taxonomy, $source_lang );
    }

    private function build_term_meta( int $term_id ): array {
        $all_meta = get_term_meta( $term_id );
        $meta = [];

        foreach ( $all_meta as $key => $value ) {
            if ( isset( $all_meta[ "_{$key}" ] ) ) {
                $meta[ $key ] = $value[0] ?? '';
                $meta[ "_{$key}" ] = $all_meta[ "_{$key}" ][0] ?? '';
            }
        }

        return $meta;
    }

    private function get_translatable_post_types_for_acf(): array {
        static $cached = null;

        if ( is_array( $cached ) ) {
            return $cached;
        }

        $saved = get_option( WP_LOC_Admin_Settings::OPTION_KEY );
        $cached = is_array( $saved ) && ! empty( $saved ) ? $saved : [ 'post', 'page' ];

        return $cached;
    }

    private function is_translatable_post_type_for_acf( string $post_type ): bool {
        return in_array( $post_type, $this->get_translatable_post_types_for_acf(), true );
    }

    private function get_post_translation_targets( int $post_id ): array {
        $post = get_post( $post_id );

        if ( ! $post instanceof \WP_Post || ! $this->is_translatable_post_type_for_acf( $post->post_type ) ) {
            return [];
        }

        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $trid = WP_LOC::instance()->db->get_trid( $post_id, $element_type );

        if ( ! $trid ) {
            return [];
        }

        $translations = WP_LOC::instance()->db->get_element_translations( $trid, $element_type );
        $targets = [];

        foreach ( $translations as $translation ) {
            $target_id = isset( $translation->element_id ) ? (int) $translation->element_id : 0;

            if ( $target_id > 0 && $target_id !== $post_id && get_post( $target_id ) instanceof \WP_Post ) {
                $targets[] = $target_id;
            }
        }

        return $targets;
    }

    private function sync_shared_post_field_value( int $post_id, array $field, $value ): void {
        if ( empty( $field['key'] ) || ! function_exists( 'acf_update_value' ) ) {
            return;
        }

        if ( ! $this->is_post_translation_source( $post_id ) ) {
            return;
        }

        $field = $this->get_canonical_field_definition( $field );
        $row_container = $this->get_row_container_ancestor_field( $field );

        static $syncing = [];

        $source_key = $post_id . ':' . $field['key'];

        if ( isset( $syncing[ $source_key ] ) ) {
            return;
        }

        $syncing[ $source_key ] = true;

        foreach ( $this->get_post_translation_targets( $post_id ) as $target_id ) {
            $target_key = $target_id . ':' . $field['key'];

            if ( isset( $syncing[ $target_key ] ) ) {
                continue;
            }

            $target_lang = $this->get_post_language( $target_id );
            $target_value = $this->map_field_value_to_language( $value, $field, $target_lang );

            $syncing[ $target_key ] = true;
            $was_processing = self::$processing_entity_field_sync;
            self::$processing_entity_field_sync = true;

            if ( in_array( (string) ( $field['type'] ?? '' ), [ 'group', 'clone' ], true ) ) {
                $this->persist_entity_meta_value_manually( 'post', $target_id, $field, $target_value );
            } else {
                $this->update_translation_field_value( $target_id, $field, $target_value );
            }

            self::$processing_entity_field_sync = $was_processing;

            if ( $this->is_row_container_field( $field ) ) {
                $this->sync_row_container_structure_from_post_source( $post_id, $target_id, $field );
            }

            if ( $row_container && ( $row_container['key'] ?? '' ) !== ( $field['key'] ?? '' ) ) {
                $this->sync_row_container_structure_from_post_source( $post_id, $target_id, $row_container );
            }

            unset( $syncing[ $target_key ] );
        }

        unset( $syncing[ $source_key ] );
    }

    private function sync_copy_once_post_field_value( int $post_id, array $field, $value ): void {
        if ( empty( $field['key'] ) || empty( $field['name'] ) || ! function_exists( 'acf_update_value' ) ) {
            return;
        }

        if ( ! $this->is_post_translation_source( $post_id ) ) {
            return;
        }

        $field = $this->get_canonical_field_definition( $field );
        $row_container = $this->get_row_container_ancestor_field( $field );

        static $syncing = [];

        $source_key = $post_id . ':' . $field['key'] . ':copy_once';

        if ( isset( $syncing[ $source_key ] ) ) {
            return;
        }

        $syncing[ $source_key ] = true;

        foreach ( $this->get_post_translation_targets( $post_id ) as $target_id ) {
            $target_key = $target_id . ':' . $field['key'] . ':copy_once';

            if ( isset( $syncing[ $target_key ] ) || metadata_exists( 'post', $target_id, $field['name'] ) ) {
                continue;
            }

            $target_lang = $this->get_post_language( $target_id );
            $target_value = $this->map_field_value_to_language( $value, $field, $target_lang );

            $syncing[ $target_key ] = true;
            $was_processing = self::$processing_entity_field_sync;
            self::$processing_entity_field_sync = true;

            if ( in_array( (string) ( $field['type'] ?? '' ), [ 'group', 'clone' ], true ) ) {
                $this->persist_entity_meta_value_manually( 'post', $target_id, $field, $target_value );
            } else {
                $this->update_translation_field_value( $target_id, $field, $target_value );
            }

            self::$processing_entity_field_sync = $was_processing;

            if ( $this->is_row_container_field( $field ) ) {
                $this->sync_row_container_structure_from_post_source( $post_id, $target_id, $field );
            }

            if ( $row_container && ( $row_container['key'] ?? '' ) !== ( $field['key'] ?? '' ) ) {
                $this->sync_row_container_structure_from_post_source( $post_id, $target_id, $row_container );
            }

            unset( $syncing[ $target_key ] );
        }

        unset( $syncing[ $source_key ] );
    }

    private function get_post_copy_once_source_id( int $post_id, array $field ): ?int {
        $post = get_post( $post_id );

        if ( ! $post instanceof \WP_Post || ! $this->is_translatable_post_type_for_acf( $post->post_type ) ) {
            return null;
        }

        if ( empty( $field['name'] ) ) {
            return null;
        }

        if ( metadata_exists( 'post', $post_id, $field['name'] ) ) {
            return null;
        }

        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $trid = WP_LOC::instance()->db->get_trid( $post_id, $element_type );

        if ( ! $trid ) {
            return null;
        }

        $translations = WP_LOC::instance()->db->get_element_translations( $trid, $element_type );
        $current_lang = WP_LOC::instance()->db->get_element_language( $post_id, $element_type );

        if ( ! $current_lang || empty( $translations[ $current_lang ] ) ) {
            return null;
        }

        $source_lang = $translations[ $current_lang ]->source_language_code ?? null;

        if ( ! $source_lang ) {
            return null;
        }

        if ( ! empty( $translations[ $source_lang ]->element_id ) ) {
            return (int) $translations[ $source_lang ]->element_id;
        }

        return null;
    }

    private function get_post_shared_source_id( int $post_id, array $field, bool $ignore_existing_value = false ): ?int {
        $post = get_post( $post_id );

        if ( ! $post instanceof \WP_Post || ! $this->is_translatable_post_type_for_acf( $post->post_type ) ) {
            return null;
        }

        if ( empty( $field['name'] ) ) {
            return null;
        }

        if ( ! $ignore_existing_value && metadata_exists( 'post', $post_id, $field['name'] ) ) {
            return null;
        }

        $element_type = WP_LOC_DB::post_element_type( $post->post_type );
        $trid = WP_LOC::instance()->db->get_trid( $post_id, $element_type );

        if ( ! $trid ) {
            return null;
        }

        $translations = WP_LOC::instance()->db->get_element_translations( $trid, $element_type );
        $current_lang = WP_LOC::instance()->db->get_element_language( $post_id, $element_type );

        if ( ! $current_lang || empty( $translations[ $current_lang ] ) ) {
            return null;
        }

        $source_lang = $translations[ $current_lang ]->source_language_code ?? null;

        if ( ! $source_lang ) {
            return null;
        }

        if ( ! empty( $translations[ $source_lang ]->element_id ) ) {
            return (int) $translations[ $source_lang ]->element_id;
        }

        return null;
    }

    private function translate_nav_menu_id_for_context( int $menu_id, ?string $target_lang = null ): int {
        if ( ! $menu_id || ! is_nav_menu( $menu_id ) ) {
            return $menu_id;
        }

        $target_lang = $target_lang ?: $this->get_context_language();
        $translated_menu_id = WP_LOC_Terms::get_term_translation( $menu_id, 'nav_menu', $target_lang );

        return $translated_menu_id ?: $menu_id;
    }

    private function normalize_nav_menu_id_to_default( int $menu_id ): int {
        if ( ! $menu_id || ! is_nav_menu( $menu_id ) ) {
            return $menu_id;
        }

        $default_lang = WP_LOC_Languages::get_default_language();
        $default_menu_id = WP_LOC_Terms::get_term_translation( $menu_id, 'nav_menu', $default_lang );

        return $default_menu_id ?: $menu_id;
    }

    public function register_field_group_mode_meta_box(): void {
        add_meta_box(
            'wp-loc-acf-field-group-setup',
            esc_html__( 'Multilingual Setup', 'wp-loc' ),
            [ $this, 'render_field_group_mode_meta_box' ],
            'acf-field-group',
            'normal',
            'high'
        );
    }

    public function render_field_group_mode_meta_box( WP_Post $post ): void {
        $field_group = function_exists( 'acf_get_field_group' ) ? acf_get_field_group( $post->ID ) : [];
        $current_mode = $this->get_field_group_mode( is_array( $field_group ) ? $field_group : [] );

        wp_nonce_field( 'wp_loc_save_acf_field_group_mode', 'wp_loc_acf_field_group_mode_nonce' );

        $modes = [
            self::ACFML_GROUP_MODE_TRANSLATION => [
                'label' => __( 'Same fields across languages', 'wp-loc' ),
                'description' => __( 'Translate content while keeping the same field structure across all languages. Field order, layouts, and field types stay aligned.', 'wp-loc' ),
            ],
            self::ACFML_GROUP_MODE_LOCALIZATION => [
                'label' => __( 'Different fields across languages', 'wp-loc' ),
                'description' => __( 'Allow a different field structure per language. Field order, layouts, and even field availability can vary between translations.', 'wp-loc' ),
            ],
            self::ACFML_GROUP_MODE_ADVANCED => [
                'label' => __( 'Expert', 'wp-loc' ),
                'description' => __( 'Manually control translation preferences for each field in the group. Best for migrated field groups or advanced setups.', 'wp-loc' ),
            ],
        ];
        ?>
        <div class="wp-loc-acfml-setup">
            <p class="wp-loc-acfml-setup__intro">
                <?php echo esc_html__( 'Select a translation option for this field group.', 'wp-loc' ); ?>
            </p>
            <div class="wp-loc-acfml-setup__list">
                <?php foreach ( $modes as $mode => $config ) : ?>
                    <label class="wp-loc-acfml-mode-row">
                        <input
                            type="radio"
                            name="wp_loc_acf_field_group_mode"
                            value="<?php echo esc_attr( $mode ); ?>"
                            <?php checked( $current_mode, $mode ); ?>
                        />
                        <span class="wp-loc-acfml-mode-row__content">
                            <span class="wp-loc-acfml-mode-row__title"><?php echo esc_html( $config['label'] ); ?></span>
                            <span class="wp-loc-acfml-mode-row__description"><?php echo esc_html( $config['description'] ); ?></span>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }

    public function inject_field_group_mode( $field_group ) {
        if ( ! is_array( $field_group ) ) {
            return $field_group;
        }

        $field_group[ self::ACFML_FIELD_GROUP_MODE_KEY ] = $this->get_field_group_mode( $field_group );

        return $field_group;
    }

    public function prepare_field_group_mode_for_save( array $field_group ): array {
        $mode = $this->get_requested_field_group_mode();

        if ( ! $mode ) {
            $mode = $this->get_field_group_mode( $field_group );
        }

        $field_group[ self::ACFML_FIELD_GROUP_MODE_KEY ] = $mode;

        return $field_group;
    }

    public function inject_field_group_mode_into_json_export( array $post ): array {
        if ( empty( $post['key'] ) || ! is_string( $post['key'] ) || ! str_starts_with( $post['key'], 'group_' ) ) {
            return $post;
        }

        $post[ self::ACFML_FIELD_GROUP_MODE_KEY ] = $this->get_field_group_mode( $post );

        if ( ! empty( $post['fields'] ) && is_array( $post['fields'] ) ) {
            $post['fields'] = array_map( [ $this, 'normalize_field_translation_settings' ], $post['fields'] );
        }

        return $post;
    }

    /**
     * Add "Translation Mode" setting to ACF field settings
     */
    public function add_translation_mode_setting( array $field ): void {
        if ( empty( $field['name'] ) ) return;

        $is_group_managed = $this->is_group_managed_field( $field );

        if ( $is_group_managed ) {
            return;
        }

        $current_mode = $this->get_translation_mode( $field );

        acf_render_field_setting( $field, [
            'label'         => __( 'Translation preferences', 'wp-loc' ),
            'instructions'  => __( 'What to do with field value when the post, term, or options page is translated.', 'wp-loc' ),
            'name'          => 'translation_mode',
            'type'          => 'radio',
            'choices'       => [
                'none'         => _x( "Don't translate", 'ACF field translation preference', 'wp-loc' ),
                'shared'       => _x( 'Copy', 'ACF field translation preference', 'wp-loc' ),
                'copy_once'    => _x( 'Copy once', 'ACF field translation preference', 'wp-loc' ),
                'translatable' => _x( 'Translate', 'ACF field translation preference', 'wp-loc' ),
            ],
            'layout'        => 'vertical',
            'value'         => $current_mode,
            'default_value' => $current_mode ?: 'none',
            'ui'            => 0,
        ], true );
    }

    public function add_field_group_mode_column( array $columns ): array {
        $columns[ self::FIELD_GROUP_MODE_COLUMN_KEY ] = __( 'Translation Option', 'wp-loc' );

        return $columns;
    }

    public function render_field_group_mode_column( string $column, int $post_id ): void {
        if ( $column !== self::FIELD_GROUP_MODE_COLUMN_KEY ) {
            return;
        }

        if ( ! function_exists( 'acf_get_field_group' ) ) {
            echo '&mdash;';
            return;
        }

        $field_group = acf_get_field_group( $post_id );

        if ( ! is_array( $field_group ) ) {
            echo '&mdash;';
            return;
        }

        echo esc_html( $this->get_field_group_mode_label( $this->get_field_group_mode( $field_group ) ) );
    }

    public function save_field_group_mode( array $field_group ): void {
        $field_group_id = (int) ( $field_group['ID'] ?? 0 );
        $field_group_key = isset( $field_group['key'] ) && is_string( $field_group['key'] ) ? $field_group['key'] : '';

        $mode = $this->get_requested_field_group_mode();

        if ( ! $mode ) {
            $mode = $this->get_field_group_mode( $field_group );
        }

        if ( $field_group_id ) {
            update_post_meta( $field_group_id, self::ACFML_FIELD_GROUP_MODE_KEY, $mode );
        }

        if ( $field_group_key ) {
            $stored_modes = get_option( self::FIELD_GROUP_MODES_OPTION, [] );

            if ( ! is_array( $stored_modes ) ) {
                $stored_modes = [];
            }

            $stored_modes[ $field_group_key ] = $mode;
            update_option( self::FIELD_GROUP_MODES_OPTION, $stored_modes );
        }

        $field_group[ self::ACFML_FIELD_GROUP_MODE_KEY ] = $mode;

        if ( $mode !== self::ACFML_GROUP_MODE_ADVANCED ) {
            $this->overwrite_all_field_preferences_with_group_mode( $field_group, $mode );
        }
    }

    public function sync_wpml_compat_field_settings( array $field ): array {
        return $this->normalize_field_translation_settings( $field );
    }

    /**
     * Handle saving ACF field values — route to language-specific option for translatable fields
     */
    public function handle_pre_update_value( $null, $value, $post_id, array $field ) {
        if ( ! is_array( $field ) || ! isset( $field['name'] ) ) {
            return $null;
        }

        $canonical_field = $this->get_canonical_field_definition( $field );
        $user_id = $this->get_user_entity_id( $post_id );

        if ( $user_id && $this->is_user_translatable_field( $canonical_field ) ) {
            $language = $this->get_user_acf_context_language();
            $default_language = WP_LOC_Languages::get_default_language();

            if ( $language && $language !== $default_language ) {
                $this->persist_user_translated_value( $user_id, $language, $canonical_field, $value );
                return true;
            }
        }

        if ( $this->is_readonly_translated_entity_field( $post_id, $canonical_field ) ) {
            return true;
        }

        if ( ! is_string( $post_id ) || ! $this->is_translated_options_post_id( $post_id ) ) {
            return $null;
        }

        $this->warn_untranslatable_options_write( $post_id, $canonical_field );

        if ( $this->is_readonly_translated_options_field( $post_id, $canonical_field ) ) {
            return true;
        }

        $deferred_container = $this->get_deferred_container_ancestor_field( $canonical_field );

        if ( ! $deferred_container ) {
            return $null;
        }

        $is_container_root = ( $deferred_container['key'] ?? '' ) === ( $canonical_field['key'] ?? '' );

        if ( ! $is_container_root ) {
            return true;
        }

        $translation_mode = $this->get_translation_mode( $canonical_field );

        if ( $translation_mode === 'none' ) {
            $base_post_id = $this->get_base_options_post_id( $post_id );
            $default_language = WP_LOC_Languages::get_default_language();
            $base_value = $this->map_field_value_to_language( $value, $canonical_field, $default_language );

            if ( $base_post_id ) {
                $this->persist_options_value_to_base_post_id( $base_post_id, $canonical_field, $base_value );
            }

            return true;
        }

        if ( in_array( $translation_mode, [ 'translatable', 'copy_once' ], true ) ) {
            $this->persist_options_value_manually( $post_id, $canonical_field, $value );
            return true;
        }

        return $null;
    }

    /**
     * A script that writes update_field( …, 'options_{lang}' ) means "this language's value". For a
     * field that is not translatable that is not what happens: a "none" field keeps one value for
     * every language, so the write replaces it everywhere, and a "shared" field is edited only in
     * the default language, so the write is dropped. Say so to the developer (WP_DEBUG). Saving the
     * options page itself (acf/save_post) is the intended flow and stays quiet.
     */
    private function warn_untranslatable_options_write( string $post_id, array $field ): void {
        static $warned = [];

        if ( doing_action( 'acf/save_post' ) || empty( $field['name'] ) ) {
            return;
        }

        // Sub-values of a container follow the container, which gets its own call.
        $container = $this->get_deferred_container_ancestor_field( $field );

        if ( $container && ( $container['key'] ?? '' ) !== ( $field['key'] ?? '' ) ) {
            return;
        }

        $mode = $this->get_translation_mode( $field );

        if ( ! in_array( $mode, [ 'none', 'shared' ], true ) || isset( $warned[ $post_id . '|' . $field['name'] ] ) ) {
            return;
        }

        $warned[ $post_id . '|' . $field['name'] ] = true;
        $base_post_id = $this->get_base_options_post_id( $post_id ) ?? 'options';

        $message = $mode === 'none'
            /* translators: 1: field name, 2: language post_id like options_ar, 3: base post_id like options */
            ? sprintf( __( 'The ACF field "%1$s" is not translatable, so this write to "%2$s" replaced its value for every language (it is stored on "%3$s"). To keep a value per language, set the field, or its field group, to a translatable mode.', 'wp-loc' ), $field['name'], $post_id, $base_post_id )
            /* translators: 1: field name, 2: language post_id like options_ar, 3: base post_id like options */
            : sprintf( __( 'The ACF field "%1$s" is shared: its value is edited only in the default language, so this write to "%2$s" was ignored. Write it to "%3$s", or make the field translatable.', 'wp-loc' ), $field['name'], $post_id, $base_post_id );

        // Field names and post_ids are ACF identifiers (letters, digits, _ and -), nothing to escape.
        _doing_it_wrong( 'update_field', $message, '1.13.3' );
    }

    public function handle_update_value( $value, $post_id, array $field ) {
        if ( ! is_array( $field ) || ! isset( $field['name'] ) ) return $value;

        $canonical_field = $this->get_canonical_field_definition( $field );
        $translation_mode = $this->get_translation_mode( $canonical_field );
        $deferred_container = $this->get_deferred_container_ancestor_field( $canonical_field );
        $is_container_root = $deferred_container && ( $deferred_container['key'] ?? '' ) === ( $canonical_field['key'] ?? '' );

        if ( $this->is_readonly_translated_entity_field( $post_id, $canonical_field ) ) {
            return $value;
        }

        if ( $this->is_readonly_translated_options_field( $post_id, $canonical_field ) ) {
            return null;
        }

        if ( $deferred_container && $this->is_options_post_id( $post_id ) && $this->is_translated_options_post_id( $post_id ) ) {
            if ( $is_container_root ) {
                if ( $translation_mode === 'none' ) {
                    $base_post_id = $this->get_base_options_post_id( $post_id );
                    $default_language = WP_LOC_Languages::get_default_language();
                    $base_value = $this->map_field_value_to_language( $value, $canonical_field, $default_language );

                    if ( $base_post_id ) {
                        $this->persist_options_value_to_base_post_id( $base_post_id, $canonical_field, $base_value );
                    }
                } elseif ( in_array( $translation_mode, [ 'translatable', 'copy_once' ], true ) ) {
                    $this->persist_options_value_manually( (string) $post_id, $canonical_field, $value );
                }
            }

            return null;
        }

        if ( $deferred_container ) {
            $this->queue_deferred_container_sync( $post_id, $canonical_field );
        }

        $term_context = $this->get_term_context( $post_id );

        if ( $term_context ) {
            if ( $deferred_container ) {
                return $value;
            }

            if ( $this->is_mirrored_to_translations( $translation_mode ) ) {
                $this->sync_shared_term_field_value( $term_context['term_id'], $term_context['taxonomy'], $canonical_field, $value );
            } elseif ( $translation_mode === 'copy_once' ) {
                $this->sync_copy_once_term_field_value( $term_context['term_id'], $term_context['taxonomy'], $canonical_field, $value );
            }

            return $value;
        }

        if ( ! $this->is_options_post_id( $post_id ) ) {
            $post_entity_id = $this->get_post_entity_id( $post_id );

            if ( $deferred_container ) {
                return $value;
            }

            if ( $post_entity_id && $this->is_mirrored_to_translations( $translation_mode ) ) {
                $this->sync_shared_post_field_value( $post_entity_id, $canonical_field, $value );
            } elseif ( $post_entity_id && $translation_mode === 'copy_once' ) {
                $this->sync_copy_once_post_field_value( $post_entity_id, $canonical_field, $value );
            }

            return $value;
        }

        if ( $translation_mode === 'none' && $this->is_translated_options_post_id( $post_id ) ) {
            $base_post_id = $this->get_base_options_post_id( $post_id );
            $default_language = WP_LOC_Languages::get_default_language();
            $base_value = $this->map_field_value_to_language( $value, $canonical_field, $default_language );

            if ( $base_post_id ) {
                $this->persist_options_value_to_base_post_id( $base_post_id, $canonical_field, $base_value );
            }

            return null;
        }

        if ( $translation_mode === 'none' ) {
            return $value;
        }

        if ( in_array( $translation_mode, [ 'translatable', 'copy_once' ], true ) ) {
            return $value;
        }

        return $value;
    }

    public function sync_deferred_container_fields( $post_id ): void {
        $queue_key = is_scalar( $post_id ) ? (string) $post_id : '';

        if ( $queue_key === '' || self::$processing_deferred_container_sync || empty( self::$deferred_container_sync[ $queue_key ] ) ) {
            return;
        }

        self::$processing_deferred_container_sync = true;
        $queued_fields = self::$deferred_container_sync[ $queue_key ];
        unset( self::$deferred_container_sync[ $queue_key ] );

        foreach ( $queued_fields as $queued_field ) {
            if ( ! is_array( $queued_field ) || empty( $queued_field['field'] ) || ! is_array( $queued_field['field'] ) ) {
                continue;
            }

            $field = $queued_field['field'];
            $field = $this->normalize_field_translation_settings( $field );
            $translation_mode = $this->get_translation_mode( $field );

            if ( $this->is_readonly_translated_options_field( $post_id, $field ) ) {
                continue;
            }

            if ( $this->is_readonly_translated_entity_field( $post_id, $field ) ) {
                continue;
            }

            if ( ! in_array( $translation_mode, [ 'none', 'shared', 'copy_once' ], true ) ) {
                continue;
            }

            // acf/update_value gets the rows already saved and replaced by their number, so read them
            // back. The writers below expect slashed values.
            $value = function_exists( 'acf_get_value' ) ? wp_slash( $this->get_stored_field_value( $post_id, $field ) ) : null;

            if ( $value === null ) {
                continue;
            }

            $term_context = $this->get_term_context( $post_id );

            if ( $term_context ) {
                if ( $this->is_mirrored_to_translations( $translation_mode ) ) {
                    $this->sync_shared_term_field_value( $term_context['term_id'], $term_context['taxonomy'], $field, $value );
                } elseif ( $translation_mode === 'copy_once' ) {
                    $this->sync_copy_once_term_field_value( $term_context['term_id'], $term_context['taxonomy'], $field, $value );
                }

                continue;
            }

            if ( ! $this->is_options_post_id( $post_id ) ) {
                $post_entity_id = $this->get_post_entity_id( $post_id );

                if ( ! $post_entity_id ) {
                    continue;
                }

                if ( $this->is_mirrored_to_translations( $translation_mode ) ) {
                    $this->sync_shared_post_field_value( $post_entity_id, $field, $value );
                } elseif ( $translation_mode === 'copy_once' ) {
                    $this->sync_copy_once_post_field_value( $post_entity_id, $field, $value );
                }

                continue;
            }

            if ( $this->is_translated_options_post_id( $post_id ) && $translation_mode === 'none' ) {
                $base_post_id = $this->get_base_options_post_id( $post_id );
                $default_language = WP_LOC_Languages::get_default_language();
                $base_value = $this->map_field_value_to_language( $value, $field, $default_language );

                if ( $base_post_id ) {
                    $this->persist_options_value_to_base_post_id( $base_post_id, $field, $base_value );
                }
            }
        }

        self::$processing_deferred_container_sync = false;
    }

    /**
     * Make shared fields readonly only on translated entities.
     */
    public function handle_load_field( array $field ): array {
        if ( ! is_admin() ) return $field;

        $field = $this->normalize_field_translation_settings( $field );

        if ( ! isset( $field['name'] ) ) {
            return $field;
        }

        $translation_mode = $field['translation_mode'] ?? $this->get_translation_mode( $field );

        if ( $translation_mode !== 'shared' ) {
            return $field;
        }

        $context_post_id = $this->get_current_admin_acf_post_id();
        $should_disable = $context_post_id !== null && (
            $this->is_readonly_translated_options_field( $context_post_id, $field )
            || $this->is_readonly_translated_entity_field( $context_post_id, $field )
        );

        if ( $should_disable ) {
            $field['readonly'] = 1;
            $field['disabled'] = 1;
            if ( in_array( $field['type'] ?? '', [ 'checkbox', 'radio' ], true ) ) {
                $field['_wp_loc_readonly_choices'] = true;
                $field = $this->prepare_readonly_choice_field( $field );
            }
            $field['wrapper']['class'] = ( $field['wrapper']['class'] ?? '' ) . ' acf-disabled';
        }

        return $field;
    }

    /**
     * ACF checkbox/radio use disabled choice values, unlike scalar input flags.
     * Prepare runs after the current value is loaded, including custom choices.
     */
    public function prepare_readonly_choice_field( $field ) {
        // Earlier prepare filters may hide a field by returning false.
        if ( ! is_array( $field ) || ! is_admin() || empty( $field['_wp_loc_readonly_choices'] )
            || ! in_array( $field['type'] ?? '', [ 'checkbox', 'radio' ], true ) ) {
            return $field;
        }

        $disabled = is_array( $field['disabled'] ?? null ) ? $field['disabled'] : [];
        $collect = static function ( array $choices ) use ( &$collect, &$disabled ): void {
            foreach ( $choices as $value => $label ) {
                if ( is_array( $label ) ) {
                    $collect( $label );
                } else {
                    $disabled[] = (string) $value;
                }
            }
        };
        $collect( is_array( $field['choices'] ?? null ) ? $field['choices'] : [] );
        foreach ( (array) ( $field['value'] ?? [] ) as $value ) {
            if ( is_scalar( $value ) ) {
                $disabled[] = (string) $value;
            }
        }
        if ( $field['type'] === 'radio' && ! empty( $field['other_choice'] ) ) {
            $disabled[] = 'other';
        }
        $field['disabled'] = array_values( array_unique( array_map( 'strval', array_filter( $disabled, 'is_scalar' ) ) ) );

        return $field;
    }

    /**
     * Keep ACF post picker fields scoped to the current editor language.
     */
    public function filter_post_choice_query( array $args, array $field, $post_id ): array {
        $post_types = $this->get_post_types_from_acf_query_args( $args );
        $has_translatable_post_type = false;

        foreach ( $post_types as $post_type ) {
            if ( WP_LOC_Admin_Settings::is_translatable( $post_type ) ) {
                $has_translatable_post_type = true;
                break;
            }
        }

        if ( ! $has_translatable_post_type ) {
            return $args;
        }

        $lang = $this->get_acf_query_context_language( $post_id );

        if ( ! $lang || $lang === 'all' ) {
            return $args;
        }

        $args['lang'] = $lang;
        $args['suppress_filters'] = false;

        return $args;
    }

    /**
     * Keep ACF taxonomy picker fields scoped to the current editor language.
     */
    public function filter_taxonomy_choice_query( array $args, array $field, $post_id ): array {
        $taxonomies = $this->get_taxonomies_from_acf_field( $field, $args );
        $has_translatable_taxonomy = false;

        foreach ( $taxonomies as $taxonomy ) {
            if ( WP_LOC_Terms::is_translatable( $taxonomy ) ) {
                $has_translatable_taxonomy = true;
                break;
            }
        }

        if ( ! $has_translatable_taxonomy ) {
            return $args;
        }

        $lang = $this->get_acf_query_context_language( $post_id );

        if ( ! $lang || $lang === 'all' ) {
            return $args;
        }

        $args['lang'] = $lang;

        return $args;
    }

    /**
     * Keep ACF nav menu field choices scoped to the current editor language.
     */
    public function filter_nav_menu_field_choices( array $field ): array {
        if ( empty( $field['choices'] ) || ! is_array( $field['choices'] ) ) {
            return $field;
        }

        $lang = $this->get_acf_query_context_language();

        if ( ! $lang || $lang === 'all' ) {
            return $field;
        }

        foreach ( $field['choices'] as $menu_id => $label ) {
            if ( ! is_numeric( $menu_id ) ) {
                continue;
            }

            $menu_lang = WP_LOC_Terms::get_term_language( (int) $menu_id, 'nav_menu' );

            if ( $menu_lang && $menu_lang !== $lang ) {
                unset( $field['choices'][ $menu_id ] );
            }
        }

        return $field;
    }

    /**
     * Load language-specific value for translatable ACF options fields
     */
    public function handle_pre_load_reference( $reference, string $field_name, $post_id ) {
        if ( $reference === null ) {
            $user_id = $this->get_user_entity_id( $post_id );

            if ( $user_id ) {
                $base_reference = $this->get_user_field_reference( $user_id, $field_name );

                if ( $base_reference ) {
                    return $base_reference;
                }
            }
        }

        $term_context = $this->get_term_context( $post_id );

        if ( $reference === null && $term_context ) {
            $field_stub = [ 'name' => $field_name ];
            $source_term_id = $this->get_term_copy_once_source_id(
                $term_context['term_id'],
                $term_context['taxonomy'],
                $field_stub
            );

            if ( ! $source_term_id ) {
                $source_term_id = $this->get_term_shared_source_id(
                    $term_context['term_id'],
                    $term_context['taxonomy'],
                    $field_stub
                );
            }

            if ( $source_term_id ) {
                $base_reference = get_term_meta( $source_term_id, "_{$field_name}", true );

                if ( is_string( $base_reference ) && $base_reference !== '' ) {
                    return $base_reference;
                }
            }
        }

        if ( $reference !== null || ! $this->is_translated_options_post_id( $post_id ) ) {
            return $reference;
        }

        $base_post_id = $this->get_base_options_post_id( $post_id );

        if ( ! $base_post_id ) {
            return $reference;
        }

        $base_reference = get_option( "_{$base_post_id}_{$field_name}", null );

        return is_string( $base_reference ) && $base_reference !== '' ? $base_reference : $reference;
    }

    public function handle_pre_load_value( $null, $post_id, array $field ) {
        $user_id = $this->get_user_entity_id( $post_id );

        if ( $user_id && $this->is_user_translatable_field( $field ) ) {
            $language = $this->get_user_acf_context_language();
            $default_language = WP_LOC_Languages::get_default_language();

            if ( $language && $language !== $default_language && ! empty( $field['name'] ) ) {
                $translated_key = $this->get_user_translated_meta_key( (string) $field['name'], $language );

                if ( metadata_exists( 'user', $user_id, $translated_key ) ) {
                    return get_user_meta( $user_id, $translated_key, true );
                }
            }

            return $null;
        }

        $post_entity_id = $this->get_post_entity_id( $post_id );
        $current_post_lang = $post_entity_id ? $this->get_post_language( $post_entity_id ) : null;
        $options_language = $this->is_options_post_id( $post_id ) ? $this->get_options_post_id_language( $post_id ) : null;

        if ( $post_entity_id && in_array( $this->get_translation_mode( $field ), [ 'none', 'shared' ], true ) ) {
            $source_post_id = $this->get_post_shared_source_id(
                $post_entity_id,
                $field,
                $this->get_translation_mode( $field ) === 'shared'
            );

            if ( $source_post_id ) {
                $source_value = null;

                if ( function_exists( 'acf_get_value' ) ) {
                    $source_value = acf_get_value( $source_post_id, $field );
                } else {
                    $source_value = get_post_meta( $source_post_id, $field['name'], true );
                }

                return $this->map_field_value_to_language( $source_value, $field, $current_post_lang );
            }
        }

        if ( $post_entity_id && $this->get_translation_mode( $field ) === 'copy_once' ) {
            $source_post_id = $this->get_post_copy_once_source_id( $post_entity_id, $field );

            if ( $source_post_id ) {
                $source_value = null;

                if ( function_exists( 'acf_get_value' ) ) {
                    $source_value = acf_get_value( $source_post_id, $field );
                } else {
                    $source_value = get_post_meta( $source_post_id, $field['name'], true );
                }

                return $this->map_field_value_to_language( $source_value, $field, $current_post_lang );
            }
        }

        $term_context = $this->get_term_context( $post_id );
        $current_term_lang = $term_context ? WP_LOC_Terms::get_term_language( $term_context['term_id'], $term_context['taxonomy'] ) : null;

        if ( $term_context ) {
            $translation_mode = $this->get_translation_mode( $field );

            if ( in_array( $translation_mode, [ 'none', 'shared' ], true ) ) {
                $shared_term_id = $this->get_term_shared_source_id(
                    $term_context['term_id'],
                    $term_context['taxonomy'],
                    $field,
                    $translation_mode === 'shared'
                );

                if ( $shared_term_id ) {
                    if ( function_exists( 'acf_get_value' ) ) {
                        $source_value = acf_get_value( $this->get_term_acf_post_id( $shared_term_id, $term_context['taxonomy'] ), $field );
                    } else {
                        $source_value = get_term_meta( $shared_term_id, $field['name'], true );
                    }

                    return $this->map_field_value_to_language( $source_value, $field, $current_term_lang );
                }
            }

            if ( $translation_mode === 'copy_once' ) {
                $source_term_id = $this->get_term_copy_once_source_id( $term_context['term_id'], $term_context['taxonomy'], $field );

                if ( $source_term_id ) {
                    if ( function_exists( 'acf_get_value' ) ) {
                        $source_value = acf_get_value( $this->get_term_acf_post_id( $source_term_id, $term_context['taxonomy'] ), $field );
                    } else {
                        $source_value = get_term_meta( $source_term_id, $field['name'], true );
                    }

                    return $this->map_field_value_to_language( $source_value, $field, $current_term_lang );
                }
            }

            return $null;
        }

        if ( ! $this->is_options_post_id( $post_id ) || ! isset( $field['name'] ) ) {
            return $null;
        }

        $translation_mode = $this->get_translation_mode( $field );

        // A leaf field inside a translatable/copy_once container resolves to its own (usually
        // 'none') mode, which would wrongly fall back to the base language below. ACF rebuilds a
        // container by loading each flattened sub-field (e.g. {repeater}_0_label) via
        // acf_get_value(), so detect a translatable container ancestor and read the sub-value
        // from the translated options store instead of the base.
        if ( $this->is_translated_options_post_id( $post_id ) && $options_language ) {
            $container_ancestor = $this->get_deferred_container_ancestor_field( $field );
            $ancestor_is_self = $container_ancestor && ( $container_ancestor['key'] ?? '' ) === ( $field['key'] ?? '' );

            if ( $container_ancestor && ! $ancestor_is_self
                && in_array( $this->get_translation_mode( $container_ancestor ), [ 'translatable', 'copy_once' ], true ) ) {
                $base_post_id = $this->get_base_options_post_id( $post_id );

                if ( $base_post_id ) {
                    $value = $this->get_translatable_option_value( $options_language, (string) $field['name'], $base_post_id );

                    if ( $value !== false ) {
                        return $value;
                    }

                    // No translated sub-value stored yet — fall back to the base (copy behaviour).
                    return $this->map_field_value_to_language(
                        get_option( "{$base_post_id}_{$field['name']}", null ),
                        $field,
                        $options_language
                    );
                }
            }
        }

        if ( in_array( $translation_mode, [ 'none', 'shared' ], true ) && $this->is_translated_options_post_id( $post_id ) ) {
            $base_post_id = $this->get_base_options_post_id( $post_id );

            if ( $base_post_id ) {
                $source_value = null;

                if ( function_exists( 'acf_get_value' ) ) {
                    $source_value = acf_get_value( $base_post_id, $field );
                } else {
                    $source_value = get_option( "{$base_post_id}_{$field['name']}", null );
                }

                return $this->map_field_value_to_language( $source_value, $field, $options_language );
            }
        }

        if ( ! in_array( $translation_mode, [ 'translatable', 'copy_once' ], true ) ) {
            return $null;
        }

        $language = $options_language;
        $base_post_id = $this->get_base_options_post_id( $post_id );

        if ( ! $language || ! $base_post_id ) {
            return $null;
        }

        if ( $this->is_translated_options_post_id( $post_id ) && $this->is_deferred_container_field( $field ) ) {
            if ( $translation_mode === 'copy_once' && ! $this->translated_options_field_has_stored_value( (string) $post_id, (string) $field['name'] ) ) {
                $source_value = null;

                if ( function_exists( 'acf_get_value' ) ) {
                    $source_value = acf_get_value( $base_post_id, $field );
                } else {
                    $source_value = get_option( "{$base_post_id}_{$field['name']}", null );
                }

                return $this->map_field_value_to_language( $source_value, $field, $language );
            }

            return $null;
        }

        $value = $this->get_translatable_option_value( $language, $field['name'], $base_post_id );

        if ( $value !== false ) {
            return $value;
        }

        if ( $translation_mode === 'copy_once' ) {
            $source_value = null;

            if ( function_exists( 'acf_get_value' ) ) {
                $source_value = acf_get_value( $base_post_id, $field );
            } else {
                $source_value = get_option( "{$base_post_id}_{$field['name']}", null );
            }

            return $this->map_field_value_to_language( $source_value, $field, $language );
        }

        if ( $translation_mode === 'translatable' ) {
            $source_value = null;

            if ( function_exists( 'acf_get_value' ) ) {
                $source_value = acf_get_value( $base_post_id, $field );
            } else {
                $source_value = get_option( "{$base_post_id}_{$field['name']}", null );
            }

            if ( $source_value !== null && $source_value !== false && $source_value !== '' ) {
                return $this->map_field_value_to_language( $source_value, $field, $language );
            }
        }

        return $null;
    }

    /**
     * Inject localized ACF options meta so get_fields('options') sees translatable fields.
     */
    public function handle_pre_load_meta( $null, $post_id ) {
        $user_id = $this->get_user_entity_id( $post_id );

        if ( $user_id ) {
            $meta = $this->build_user_meta( $user_id );
            $language = $this->get_user_acf_context_language();
            $default_language = WP_LOC_Languages::get_default_language();

            if ( $language && $language !== $default_language ) {
                $runtime_fields = $this->get_runtime_fields( $post_id );

                foreach ( $runtime_fields as $field_name => $runtime_field ) {
                    if ( ! $this->is_user_translatable_field( $runtime_field ) ) {
                        continue;
                    }

                    $translated_key = $this->get_user_translated_meta_key( $field_name, $language );

                    if ( metadata_exists( 'user', $user_id, $translated_key ) ) {
                        $meta[ $field_name ] = get_user_meta( $user_id, $translated_key, true );
                    }

                    if ( empty( $meta[ "_{$field_name}" ] ) ) {
                        $reference = $this->get_user_field_reference( $user_id, $field_name );

                        if ( $reference ) {
                            $meta[ "_{$field_name}" ] = $reference;
                        }
                    }
                }
            }

            return $meta;
        }

        $term_context = $this->get_term_context( $post_id );

        if ( $term_context ) {
            $meta = $this->build_term_meta( $term_context['term_id'] );
            $runtime_fields = $this->get_runtime_fields( $term_context['post_id'] );
            $term_lang = WP_LOC_Terms::get_term_language( $term_context['term_id'], $term_context['taxonomy'] );

            foreach ( $runtime_fields as $field_name => $runtime_field ) {
                $mode = $this->get_translation_mode( $runtime_field );

                if ( $mode === 'copy_once' && ! metadata_exists( 'term', $term_context['term_id'], $field_name ) ) {
                    $source_term_id = $this->get_term_copy_once_source_id(
                        $term_context['term_id'],
                        $term_context['taxonomy'],
                        [ 'name' => $field_name ]
                    );

                    if ( $source_term_id ) {
                        $source_meta = $this->build_term_meta( $source_term_id );

                        if ( array_key_exists( $field_name, $source_meta ) ) {
                            $meta[ $field_name ] = $this->map_field_value_to_language( $source_meta[ $field_name ], $runtime_field, $term_lang );
                        }

                        if ( array_key_exists( "_{$field_name}", $source_meta ) ) {
                            $meta[ "_{$field_name}" ] = $source_meta[ "_{$field_name}" ];
                        }
                    }
                }

                if ( $mode === 'shared' || ( $mode === 'none' && ! metadata_exists( 'term', $term_context['term_id'], $field_name ) ) ) {
                    $shared_term_id = $this->get_term_shared_source_id(
                        $term_context['term_id'],
                        $term_context['taxonomy'],
                        [ 'name' => $field_name ],
                        $mode === 'shared'
                    );

                    if ( $shared_term_id ) {
                        $shared_meta = $this->build_term_meta( $shared_term_id );

                        if ( array_key_exists( $field_name, $shared_meta ) ) {
                            $meta[ $field_name ] = $this->map_field_value_to_language( $shared_meta[ $field_name ], $runtime_field, $term_lang );
                        }

                        if ( array_key_exists( "_{$field_name}", $shared_meta ) ) {
                            $meta[ "_{$field_name}" ] = $shared_meta[ "_{$field_name}" ];
                        }
                    }
                }
            }

            return $meta;
        }

        $post_entity_id = $this->get_post_entity_id( $post_id );

        if ( $post_entity_id ) {
            $meta = $this->build_post_meta( $post_entity_id );
            $runtime_fields = $this->get_runtime_fields( $post_entity_id );
            $post_lang = $this->get_post_language( $post_entity_id );

            foreach ( $runtime_fields as $field_name => $runtime_field ) {
                $mode = $this->get_translation_mode( $runtime_field );

                if ( ! in_array( $mode, [ 'none', 'shared', 'copy_once' ], true ) ) {
                    continue;
                }

                if ( $mode !== 'shared' && metadata_exists( 'post', $post_entity_id, $field_name ) ) {
                    continue;
                }

                $source_post_id = in_array( $mode, [ 'none', 'shared' ], true )
                    ? $this->get_post_shared_source_id( $post_entity_id, [ 'name' => $field_name ], $mode === 'shared' )
                    : $this->get_post_copy_once_source_id( $post_entity_id, [ 'name' => $field_name ] );

                if ( ! $source_post_id ) {
                    continue;
                }

                $source_meta = $this->build_post_meta( $source_post_id );

                if ( array_key_exists( $field_name, $source_meta ) ) {
                    $meta[ $field_name ] = $this->map_field_value_to_language( $source_meta[ $field_name ], $runtime_field, $post_lang );
                }

                if ( array_key_exists( "_{$field_name}", $source_meta ) ) {
                    $meta[ "_{$field_name}" ] = $source_meta[ "_{$field_name}" ];
                }
            }

            return $meta;
        }

        if ( ! $this->is_options_post_id( $post_id ) || ! function_exists( 'acf_decode_post_id' ) || ! function_exists( 'acf_get_option_meta' ) ) {
            return $null;
        }

        $decoded = acf_decode_post_id( $post_id );
        if ( empty( $decoded['type'] ) || $decoded['type'] !== 'option' || empty( $decoded['id'] ) ) {
            return $null;
        }

        if ( ! $this->is_translated_options_post_id( $decoded['id'] ) ) {
            return $null;
        }

        $language = $this->get_options_post_id_language( $decoded['id'] );
        $base_post_id = $this->get_base_options_post_id( $decoded['id'] );

        if ( ! $language || ! $base_post_id ) {
            return $null;
        }

        $base_meta = $this->build_options_meta( $base_post_id );
        $translated_meta = $this->build_options_meta( $decoded['id'] );
        $meta = $base_meta;
        $runtime_fields = $this->get_runtime_fields( $base_post_id );

        foreach ( $runtime_fields as $field_name => $runtime_field ) {
            $mode = $this->get_translation_mode( $runtime_field );

            if ( array_key_exists( $field_name, $meta ) && in_array( $mode, [ 'none', 'shared', 'copy_once' ], true ) ) {
                $meta[ $field_name ] = $this->map_field_value_to_language( $meta[ $field_name ], $runtime_field, $language );
            }

            if ( ! in_array( $mode, [ 'translatable', 'copy_once' ], true ) ) {
                continue;
            }

            if ( array_key_exists( $field_name, $translated_meta ) ) {
                $meta[ $field_name ] = $translated_meta[ $field_name ];
            } else {
                $localized_value = $this->get_translatable_option_value( $language, $field_name, $base_post_id );

                if ( $localized_value !== false ) {
                    $meta[ $field_name ] = $localized_value;
                } elseif ( $mode === 'copy_once' && array_key_exists( $field_name, $base_meta ) ) {
                    $meta[ $field_name ] = $this->map_field_value_to_language( $base_meta[ $field_name ], $runtime_field, $language );
                } elseif ( $mode === 'translatable' && array_key_exists( $field_name, $base_meta ) ) {
                    $meta[ $field_name ] = $this->map_field_value_to_language( $base_meta[ $field_name ], $runtime_field, $language );
                }
            }

            if ( ! empty( $translated_meta[ "_{$field_name}" ] ) ) {
                $meta[ "_{$field_name}" ] = $translated_meta[ "_{$field_name}" ];
            } else {
                $reference = $this->get_field_reference_key( $field_name, $base_post_id );
                if ( $reference ) {
                    $meta[ "_{$field_name}" ] = $reference;
                }
            }
        }

        return $meta;
    }

    /**
     * Route ACF options pages through a language-aware post_id like options_en/options_ru.
     */
    public function handle_validate_post_id( $post_id, $_post_id ) {
        if ( ! is_string( $post_id ) || ! $this->is_valid_acf_options_post_id( $post_id ) ) {
            return $post_id;
        }

        $current_language = $this->get_context_language();
        $default_language = WP_LOC_Languages::get_default_language();

        if ( ! $current_language || $current_language === $default_language ) {
            return $post_id;
        }

        if ( $this->is_translated_options_post_id( $post_id ) ) {
            return $post_id;
        }

        return $this->get_translated_options_post_id( $current_language, $post_id );
    }

    /**
     * Map ACF nav_menu field values to the menu translation for the current language context.
     */
    public function translate_nav_menu_field_value( $value, $post_id, array $field ) {
        if ( empty( $value ) ) {
            return $value;
        }

        if ( is_numeric( $value ) ) {
            return $this->translate_nav_menu_id_for_context( (int) $value );
        }

        if ( is_string( $value ) && ctype_digit( $value ) ) {
            return (string) $this->translate_nav_menu_id_for_context( (int) $value );
        }

        return $value;
    }

    /**
     * Persist canonical default-language menu IDs for nav_menu ACF fields unless the field is explicitly translatable.
     */
    public function normalize_nav_menu_field_value_on_save( $value, $post_id, array $field ) {
        if ( empty( $value ) ) {
            return $value;
        }

        if ( in_array( $this->get_translation_mode( $field ), [ 'translatable', 'copy_once' ], true ) ) {
            return $value;
        }

        if ( is_numeric( $value ) ) {
            return $this->normalize_nav_menu_id_to_default( (int) $value );
        }

        if ( is_string( $value ) && ctype_digit( $value ) ) {
            return (string) $this->normalize_nav_menu_id_to_default( (int) $value );
        }

        return $value;
    }

    /**
     * Save translatable fields configuration when ACF field group is updated
     */
    public function save_translatable_fields_config( array $field_group ): void {
        $translatable_fields = get_option( 'wp_loc_acf_translatable_fields', [] );
        $field_modes = get_option( 'wp_loc_acf_field_translation_modes', [] );
        $field_modes_by_key = $this->get_saved_field_modes_by_key();

        $this->iterate_group_fields( $field_group, function( array $field ) use ( &$field_modes, &$field_modes_by_key, &$translatable_fields ) {
            if ( empty( $field['name'] ) ) {
                return;
            }

            $mode = $this->get_translation_mode( $field );
            $field_modes[ $field['name'] ] = $mode;
            $field_modes_by_key[ $field['key'] ] = $mode;

            if ( in_array( $mode, [ 'translatable', 'copy_once' ], true ) ) {
                $translatable_fields[ $field['name'] ] = $field['key'];
            } else {
                unset( $translatable_fields[ $field['name'] ] );
            }
        } );

        update_option( 'wp_loc_acf_translatable_fields', $translatable_fields );
        update_option( 'wp_loc_acf_field_translation_modes', $field_modes );
        update_option( self::FIELD_TRANSLATION_MODES_BY_KEY_OPTION, $field_modes_by_key );
    }

    /**
     * Resolve the configured translation mode for a field.
     */
    /**
     * Whether saving a source post or term copies a field of this mode onto its translations.
     * shared always does; none ("Don't translate", also every field without a mode) does while
     * the ACF setting for unconfigured fields is on, which is the default.
     */
    private function is_mirrored_to_translations( string $translation_mode ): bool {
        return $translation_mode === 'shared'
            || ( $translation_mode === 'none' && WP_LOC_Admin_Settings::should_mirror_unconfigured_acf_fields() );
    }

    private function get_translation_mode( array $field ): string {
        if ( isset( $field['translation_mode'] ) && in_array( $field['translation_mode'], [ 'none', 'shared', 'copy_once', 'translatable' ], true ) ) {
            return $field['translation_mode'];
        }

        if ( isset( $field['wpml_cf_preferences'] ) ) {
            $mode = $this->wpml_preference_to_translation_mode( (int) $field['wpml_cf_preferences'] );

            if ( $mode !== null ) {
                return $mode;
            }
        }

        $field_modes_by_key = $this->get_saved_field_modes_by_key();

        if ( ! empty( $field['key'] ) && isset( $field_modes_by_key[ $field['key'] ] ) && in_array( $field_modes_by_key[ $field['key'] ], [ 'none', 'shared', 'copy_once', 'translatable' ], true ) ) {
            return $field_modes_by_key[ $field['key'] ];
        }

        if ( empty( $field['name'] ) ) {
            return $this->get_acfml_group_default_translation_mode( $field ) ?? 'none';
        }

        $field_modes = get_option( 'wp_loc_acf_field_translation_modes', [] );

        if ( isset( $field_modes[ $field['name'] ] ) && in_array( $field_modes[ $field['name'] ], [ 'none', 'shared', 'copy_once', 'translatable' ], true ) ) {
            return $field_modes[ $field['name'] ];
        }

        $translatable_fields = get_option( 'wp_loc_acf_translatable_fields', [] );

        if ( isset( $translatable_fields[ $field['name'] ] ) ) {
            return 'translatable';
        }

        return $this->get_acfml_group_default_translation_mode( $field ) ?? 'none';
    }

    private function get_requested_field_group_mode(): ?string {
        if (
            empty( $_POST['wp_loc_acf_field_group_mode_nonce'] ) ||
            ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_loc_acf_field_group_mode_nonce'] ) ), 'wp_loc_save_acf_field_group_mode' )
        ) {
            return null;
        }

        $mode = isset( $_POST['wp_loc_acf_field_group_mode'] )
            ? sanitize_key( wp_unslash( $_POST['wp_loc_acf_field_group_mode'] ) )
            : '';

        return $this->is_valid_field_group_mode( $mode ) ? $mode : null;
    }

    private function is_valid_field_group_mode( string $mode ): bool {
        return in_array(
            $mode,
            [
                self::ACFML_GROUP_MODE_TRANSLATION,
                self::ACFML_GROUP_MODE_LOCALIZATION,
                self::ACFML_GROUP_MODE_ADVANCED,
            ],
            true
        );
    }

    private function get_field_group_mode( array $field_group ): string {
        $mode = $field_group[ self::ACFML_FIELD_GROUP_MODE_KEY ] ?? null;

        if ( is_string( $mode ) && $this->is_valid_field_group_mode( $mode ) ) {
            return $mode;
        }

        $field_group_key = isset( $field_group['key'] ) && is_string( $field_group['key'] ) ? $field_group['key'] : '';

        if ( $field_group_key ) {
            $stored_modes = get_option( self::FIELD_GROUP_MODES_OPTION, [] );

            if ( is_array( $stored_modes ) ) {
                $stored_mode = $stored_modes[ $field_group_key ] ?? null;

                if ( is_string( $stored_mode ) && $this->is_valid_field_group_mode( $stored_mode ) ) {
                    return $stored_mode;
                }
            }
        }

        if ( ! empty( $field_group['local_file'] ) && is_string( $field_group['local_file'] ) ) {
            $file_mode = $this->get_field_group_mode_from_local_json_file( $field_group['local_file'] );

            if ( $file_mode ) {
                return $file_mode;
            }
        } elseif ( $field_group_key ) {
            // The database copy of a group that also lives in local JSON (edited there, not synced
            // yet) carries no mode: the JSON's mode holds, as ACF uses the JSON for the group itself.
            // Without this, loading the database copy (acf_get_field_groups() does) stamped it
            // "advanced", ACF cached that copy, and every field of a localization group read as "none".
            $local_mode = $this->get_local_json_field_group_mode( $field_group_key );

            if ( $local_mode ) {
                return $local_mode;
            }
        }

        $field_group_id = (int) ( $field_group['ID'] ?? 0 );

        if ( $field_group_id ) {
            $stored_mode = get_post_meta( $field_group_id, self::ACFML_FIELD_GROUP_MODE_KEY, true );

            if ( is_string( $stored_mode ) && $this->is_valid_field_group_mode( $stored_mode ) ) {
                return $stored_mode;
            }
        }

        return self::ACFML_GROUP_MODE_ADVANCED;
    }

    private function get_local_json_field_group_mode( string $field_group_key ): ?string {
        static $resolving = [];

        if ( isset( $resolving[ $field_group_key ] ) || ! function_exists( 'acf_is_local_field_group' ) || ! acf_is_local_field_group( $field_group_key ) ) {
            return null;
        }

        $resolving[ $field_group_key ] = true;

        try {
            $local = function_exists( 'acf_get_local_internal_post_type' )
                ? acf_get_local_internal_post_type( $field_group_key, 'acf-field-group' )
                : ( function_exists( 'acf_get_local_field_group' ) ? acf_get_local_field_group( $field_group_key ) : null );

            if ( ! is_array( $local ) ) {
                return null;
            }

            $mode = $local[ self::ACFML_FIELD_GROUP_MODE_KEY ] ?? null;

            if ( is_string( $mode ) && $this->is_valid_field_group_mode( $mode ) ) {
                return $mode;
            }

            return ! empty( $local['local_file'] ) && is_string( $local['local_file'] )
                ? $this->get_field_group_mode_from_local_json_file( $local['local_file'] )
                : null;
        } finally {
            unset( $resolving[ $field_group_key ] );
        }
    }

    private function get_field_group_mode_from_local_json_file( string $file ): ?string {
        if ( ! is_readable( $file ) ) {
            return null;
        }

        $decoded = json_decode( (string) file_get_contents( $file ), true );

        if ( ! is_array( $decoded ) ) {
            return null;
        }

        $mode = $decoded[ self::ACFML_FIELD_GROUP_MODE_KEY ] ?? null;

        return ( is_string( $mode ) && $this->is_valid_field_group_mode( $mode ) ) ? $mode : null;
    }

    private function get_field_group_mode_label( string $mode ): string {
        return match ( $mode ) {
            self::ACFML_GROUP_MODE_TRANSLATION => __( 'Same fields across languages', 'wp-loc' ),
            self::ACFML_GROUP_MODE_LOCALIZATION => __( 'Different fields across languages', 'wp-loc' ),
            default => __( 'Expert', 'wp-loc' ),
        };
    }

    private function is_group_managed_field( array $field ): bool {
        $group = $this->get_field_group_for_field( $field );

        if ( ! is_array( $group ) ) {
            return false;
        }

        $group_mode = $this->get_field_group_mode( $group );

        return in_array( $group_mode, [ self::ACFML_GROUP_MODE_TRANSLATION, self::ACFML_GROUP_MODE_LOCALIZATION ], true );
    }

    private function wpml_preference_to_translation_mode( int $preference ): ?string {
        return match ( $preference ) {
            self::WPML_TRANSLATE_CUSTOM_FIELD => 'translatable',
            self::WPML_COPY_CUSTOM_FIELD => 'shared',
            self::WPML_COPY_ONCE_CUSTOM_FIELD => 'copy_once',
            self::WPML_IGNORE_CUSTOM_FIELD => 'none',
            default => null,
        };
    }

    private function translation_mode_to_wpml_preference( string $mode ): int {
        return match ( $mode ) {
            'translatable' => self::WPML_TRANSLATE_CUSTOM_FIELD,
            'shared' => self::WPML_COPY_CUSTOM_FIELD,
            'copy_once' => self::WPML_COPY_ONCE_CUSTOM_FIELD,
            default => self::WPML_IGNORE_CUSTOM_FIELD,
        };
    }

    /**
     * Resolve the field group a field ultimately belongs to.
     *
     * Walking up from a sub-field means calling acf_get_field() on its
     * container, and that re-fires `acf/load_field` for the container — whose
     * own normalize_field_translation_settings() maps back over its sub_fields,
     * landing here again with the same parent. Nothing broke that cycle, so any
     * repeater/group field (an options page reproduces it every time) recursed
     * until PHP hit the memory limit: the page rendered its metabox title and
     * died before printing a single field.
     *
     * Two guards, in order:
     *  - a per-parent stack, so a lookup already in progress higher up the call
     *    chain returns null instead of re-entering;
     *  - a positive-result cache, so the repeated walks stay cheap. Only
     *    successful lookups are cached: a null may be the guard talking, and
     *    storing that would poison the entry for every later caller.
     */
    private function get_field_group_for_field( array $field ): ?array {
        $parent = $field['parent'] ?? null;

        if ( ! $parent || ! is_string( $parent ) ) {
            return null;
        }

        if ( isset( self::$group_lookup_cache[ $parent ] ) ) {
            return self::$group_lookup_cache[ $parent ];
        }

        if ( isset( self::$group_lookup_stack[ $parent ] ) ) {
            return null;
        }

        self::$group_lookup_stack[ $parent ] = true;

        try {
            $resolved = null;

            if ( function_exists( 'acf_get_field_group' ) ) {
                $group = acf_get_field_group( $parent );

                if ( is_array( $group ) && ! empty( $group['key'] ) ) {
                    $resolved = $group;
                }
            }

            if ( $resolved === null && function_exists( 'acf_get_field' ) ) {
                $parent_field = acf_get_field( $parent );

                if ( is_array( $parent_field ) ) {
                    $resolved = $this->get_field_group_for_field( $parent_field );
                }
            }
        } finally {
            unset( self::$group_lookup_stack[ $parent ] );
        }

        if ( is_array( $resolved ) ) {
            self::$group_lookup_cache[ $parent ] = $resolved;
        }

        return $resolved;
    }

    private function normalize_field_translation_settings( array $field ): array {
        $mode = $this->get_translation_mode( $field );
        $field['translation_mode'] = $mode;
        $field['wpml_cf_preferences'] = $this->translation_mode_to_wpml_preference( $mode );

        if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
            $field['sub_fields'] = array_map( [ $this, 'normalize_field_translation_settings' ], $field['sub_fields'] );
        }

        if ( ! empty( $field['layouts'] ) && is_array( $field['layouts'] ) ) {
            foreach ( $field['layouts'] as $layout_index => $layout ) {
                if ( empty( $layout['sub_fields'] ) || ! is_array( $layout['sub_fields'] ) ) {
                    continue;
                }

                $field['layouts'][ $layout_index ]['sub_fields'] = array_map(
                    [ $this, 'normalize_field_translation_settings' ],
                    $layout['sub_fields']
                );
            }
        }

        return $field;
    }

    private function iterate_group_fields( array $field_group, callable $callback ): void {
        $fields = function_exists( 'acf_get_fields' ) ? acf_get_fields( $field_group ) : [];

        if ( ! is_array( $fields ) ) {
            return;
        }

        $walker = function( array $fields ) use ( &$walker, $callback ): void {
            foreach ( $fields as $field ) {
                if ( ! is_array( $field ) ) {
                    continue;
                }

                $callback( $field );

                if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
                    $walker( $field['sub_fields'] );
                }

                if ( ! empty( $field['layouts'] ) && is_array( $field['layouts'] ) ) {
                    foreach ( $field['layouts'] as $layout ) {
                        if ( empty( $layout['sub_fields'] ) || ! is_array( $layout['sub_fields'] ) ) {
                            continue;
                        }

                        $walker( $layout['sub_fields'] );
                    }
                }
            }
        };

        $walker( $fields );
    }

    private function overwrite_all_field_preferences_with_group_mode( array $field_group, string $group_mode ): void {
        $this->iterate_group_fields( $field_group, function( array $field ) use ( $group_mode ) {
            $preference = $this->get_acfml_group_mode_default_preference( $field, $group_mode );

            if ( $preference === null ) {
                return;
            }

            $field['translation_mode'] = $this->wpml_preference_to_translation_mode( $preference ) ?? 'none';
            $field['wpml_cf_preferences'] = $preference;

            acf_update_field( $field );
        } );
    }

    private function get_acfml_group_mode_default_preference( array $field, string $group_mode ): ?int {
        $field_type = isset( $field['type'] ) ? (string) $field['type'] : '';

        if ( ! $field_type || empty( self::ACFML_MODE_DEFAULTS[ $field_type ][ $group_mode ] ) ) {
            return null;
        }

        return (int) apply_filters(
            'acfml_field_group_mode_field_translation_preference',
            self::ACFML_MODE_DEFAULTS[ $field_type ][ $group_mode ],
            $group_mode,
            $field
        );
    }

    private function get_acfml_group_default_translation_mode( array $field ): ?string {
        $group = $this->get_field_group_for_field( $field );

        if ( ! is_array( $group ) ) {
            return null;
        }

        $group_mode = $this->get_field_group_mode( $group );

        if ( ! in_array( $group_mode, [ self::ACFML_GROUP_MODE_TRANSLATION, self::ACFML_GROUP_MODE_LOCALIZATION ], true ) ) {
            return null;
        }

        $preference = $this->get_acfml_group_mode_default_preference( $field, $group_mode );

        if ( $preference === null ) {
            return null;
        }

        return $this->wpml_preference_to_translation_mode( $preference );
    }
}
