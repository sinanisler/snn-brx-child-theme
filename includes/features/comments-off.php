<?php
/**
 * SNN Settings → Dashboard Settings → "Disable Comments Completely": nobody can comment anywhere (form, REST, XML-RPC,
 * pingbacks), and comments are shown nowhere. Nothing is deleted: they are back when the switch is off.
 *
 * WooCommerce stores product reviews as comments. They stay, unless "Disable product reviews too" is on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Whether comments are off, for one post or (without a post) in general. */
function snn_comments_off( $post = null ) {
	$options = (array) get_option( 'snn_other_settings' );
	if ( empty( $options['disable_comments_completely'] ) ) {
		return false;
	}
	return ! $post || 'product' !== get_post_type( $post ) || ! empty( $options['disable_product_reviews'] );
}

add_filter( 'comments_open', fn( $open, $id ) => snn_comments_off( $id ) ? false : $open, 20, 2 );
add_filter( 'pings_open', fn( $open, $id ) => snn_comments_off( $id ) ? false : $open, 20, 2 );
add_filter( 'comments_array', fn( $list, $id ) => snn_comments_off( $id ) ? array() : $list, 20, 2 );
add_filter( 'get_comments_number', fn( $number, $id ) => snn_comments_off( $id ) && ! is_admin() ? 0 : $number, 20, 2 );
add_filter( 'render_block_core/comments', fn( $html ) => snn_comments_off( get_the_ID() ) ? '' : $html );
add_filter( 'render_block_core/post-comments-form', fn( $html ) => snn_comments_off( get_the_ID() ) ? '' : $html );
add_filter( 'render_block_core/latest-comments', fn( $html ) => snn_comments_off() ? '' : $html );

/* Feeds: the links in the head and the feeds themselves */
add_filter( 'feed_links_show_comments_feed', fn( $show ) => snn_comments_off() ? false : $show );
add_filter( 'feed_links_extra_show_post_comments_feed', fn( $show ) => snn_comments_off( get_queried_object_id() ) ? false : $show );
add_action( 'template_redirect', function () {
	if ( is_comment_feed() && snn_comments_off( is_singular() ? get_queried_object_id() : null ) ) {
		wp_die( esc_html__( 'Comments are switched off on this website.', 'snn' ), '', array( 'response' => 404 ) );
	}
}, 1 );

/** REST: the list and single comments too. Moderators still reach the old ones. */
add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {
	if ( null === $result && snn_comments_off() && preg_match( '@^/wp/v2/comments(/|$)@i', $request->get_route() ) && ! current_user_can( 'moderate_comments' ) ) {
		return new WP_Error( 'rest_comments_off', __( 'Comments are switched off on this website.', 'snn' ), array( 'status' => 404 ) );
	}
	return $result;
}, 10, 3 );

/* The admin area: no menu, no bubble in the admin bar, no discussion panel, no recent comments */
add_action( 'admin_menu', function () {
	if ( snn_comments_off() ) {
		remove_menu_page( 'edit-comments.php' );
	}
}, 999 );
add_action( 'admin_bar_menu', function ( $bar ) {
	if ( snn_comments_off() ) {
		$bar->remove_node( 'comments' );
	}
}, 999 );
add_action( 'init', function () {
	foreach ( snn_comments_off() ? get_post_types_by_support( 'comments' ) : array() as $type ) {
		if ( 'product' !== $type || ! empty( ( (array) get_option( 'snn_other_settings' ) )['disable_product_reviews'] ) ) {
			remove_post_type_support( $type, 'comments' );
			remove_post_type_support( $type, 'trackbacks' );
		}
	}
}, 100 );
add_filter( 'dashboard_recent_comments_query_args', fn( $args ) => snn_comments_off() ? array( 'post_type' => 'snn_none' ) + $args : $args );

/** The name of the first version, for snippets that remove it. The work is done by the filters above. */
function snn_hide_comments_section() {
	if ( snn_comments_off() ) {
		echo '<style>#menu-comments { display: none !important; }</style>';
	}
}
add_action( 'admin_head', 'snn_hide_comments_section' );
