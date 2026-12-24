<?php
/**
 * The "Custom Args (PHP)" field of the SNN Query element runs PHP. Bricks checks its own code fields when a page is
 * saved, but does not know this one. Here: only administrators, and people with Bricks' code execution right, may add
 * new PHP. Everything that is already on the website keeps running and can be saved, moved and copied by everybody.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function snn_custom_args_allowed() {
    // No user: WP-CLI, cron and imports, which have no visitor behind them.
    return ! is_user_logged_in() || current_user_can( 'manage_options' ) || ( class_exists( '\Bricks\Capabilities' ) && \Bricks\Capabilities::current_user_can_execute_code() );
}

/** Whether exactly this code is stored in any page, template, component or global element. */
function snn_custom_args_known( $code ) {
    global $wpdb;
    $like = '%' . $wpdb->esc_like( serialize( 'custom_args' ) . serialize( (string) $code ) ) . '%';
    return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key IN ('_bricks_page_header_2','_bricks_page_content_2','_bricks_page_footer_2') AND meta_value LIKE %s LIMIT 1", $like ) )
        || (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name IN ('bricks_components','bricks_global_elements') AND option_value LIKE %s LIMIT 1", $like ) );
}

/** The same data without new PHP. Walks through everything, because components keep their elements one level deeper. */
function snn_custom_args_clean( $data ) {
    if ( ! is_array( $data ) ) {
        return $data;
    }
    if ( ( $data['name'] ?? '' ) === 'snn-query-nestable' && ! empty( $data['settings']['custom_args'] ) && ! snn_custom_args_known( $data['settings']['custom_args'] ) ) {
        unset( $data['settings']['custom_args'] );
    }
    foreach ( $data as $key => $value ) {
        if ( is_array( $value ) ) {
            $data[ $key ] = snn_custom_args_clean( $value );
        }
    }
    return $data;
}

function snn_custom_args_guard_meta( $check, $post_id, $key, $value ) {
    static $busy = false;
    if ( $busy || null !== $check || ! in_array( $key, array( '_bricks_page_header_2', '_bricks_page_content_2', '_bricks_page_footer_2' ), true ) || ! is_array( $value ) || snn_custom_args_allowed() ) {
        return $check;
    }
    $clean = snn_custom_args_clean( $value );
    if ( $clean === $value ) {
        return $check;
    }
    $busy  = true;
    $check = update_metadata( 'post', $post_id, $key, wp_slash( $clean ) );
    $busy  = false;
    return $check;
}
add_filter( 'update_post_metadata', 'snn_custom_args_guard_meta', 20, 4 );
add_filter( 'add_post_metadata', 'snn_custom_args_guard_meta', 20, 4 );

foreach ( array( 'bricks_components', 'bricks_global_elements' ) as $snn_option ) {
    add_filter( 'pre_update_option_' . $snn_option, fn( $value ) => snn_custom_args_allowed() ? $value : snn_custom_args_clean( $value ) );
}
