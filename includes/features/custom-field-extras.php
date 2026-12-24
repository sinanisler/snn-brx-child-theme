<?php
/**
 * Additions to the custom fields (custom-field-settings.php). All are off until somebody fills them in, and nothing
 * stored by older versions changes: description, required, "note" (text between fields), icons of options pages, and
 * the tag {snn_date:field_name:format}.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** The help text under a field and the mark that it is required. */
function snn_field_after( $field ) {
    if ( ! empty( $field['description'] ) && 'note' !== $field['type'] ) {
        echo '<p class="description snn-field-description">' . wp_kses_post( $field['description'] ) . '</p>';
    }
    if ( ! empty( $field['required'] ) && ! in_array( $field['type'], array( 'note', 'true_false' ), true ) ) {
        $label = ! empty( $field['label'] ) ? $field['label'] : ucwords( str_replace( '_', ' ', $field['name'] ) );
        echo '<span class="snn-field-required" data-label="' . esc_attr( $label ) . '">' . esc_html__( 'Required', 'snn' ) . '</span>';
        add_action( 'admin_print_footer_scripts', 'snn_required_fields_script', 200 );
    }
}

/**
 * Empty required fields stop publishing and updating. Drafts can always be saved, and a value that is missing on an
 * older post only matters when somebody edits that post.
 */
function snn_required_fields_script() {
    static $done = false;
    if ( $done ) {
        return;
    }
    $done = true;
    ?>
    <style>.snn-field-required{display:inline-block;margin-top:4px;font-size:12px;color:#646970}.snn-field-required.is-empty{color:#b32d2e;font-weight:600}</style>
    <script>
    ( function () {
        var text = <?php echo wp_json_encode( __( 'Please fill in:', 'snn' ) . ' ' ); ?>;
        function box( mark ) { return mark.closest( '.snn-field-wrap, .form-field, tr' ); }
        function empty( mark ) {
            var found = false;
            box( mark ).querySelectorAll( 'input[name], select[name], textarea[name]' ).forEach( function ( el ) {
                if ( el.disabled || el.closest( '.repeater-template' ) ) { return; }
                if ( el.type === 'checkbox' || el.type === 'radio' ) { found = found || el.checked; return; }
                var editor = window.tinymce && el.id && tinymce.get( el.id ), value = editor && ! editor.isHidden() ? editor.getContent() : el.value;
                found = found || String( value ).trim() !== '';
            } );
            return ! found;
        }
        function missing() {
            return [].filter.call( document.querySelectorAll( '.snn-field-required' ), function ( mark ) {
                var is = empty( mark ); mark.classList.toggle( 'is-empty', is ); return is;
            } );
        }
        function names( list ) { return list.map( function ( m ) { return m.dataset.label; } ).join( ', ' ); }
        document.addEventListener( 'submit', function ( e ) {
            var form = e.target, by = e.submitter;
            if ( ! form.querySelector || ! form.querySelector( '.snn-field-required' ) || ( by && /^(save|wp-preview|deletepost)$/.test( by.name ) && by.id !== 'publish' ) ) { return; }
            var list = missing();
            if ( list.length ) { e.preventDefault(); e.stopImmediatePropagation(); box( list[0] ).scrollIntoView( { block: 'center' } ); window.alert( text + names( list ) ); }
        }, true );
        var data = window.wp && wp.data, editor = data && data.select( 'core/editor' );
        if ( ! editor || ! document.body.classList.contains( 'block-editor-page' ) ) { return; }
        var locked = false;
        function check() {
            var live = [ 'publish', 'future', 'private' ].indexOf( editor.getEditedPostAttribute( 'status' ) ) > -1 || ( editor.isPublishSidebarOpened && editor.isPublishSidebarOpened() );
            var list = live ? missing() : [];
            if ( !! list.length === locked ) { return; }
            locked = !! list.length;
            data.dispatch( 'core/editor' )[ locked ? 'lockPostSaving' : 'unlockPostSaving' ]( 'snn-required' );
            data.dispatch( 'core/notices' )[ locked ? 'createWarningNotice' : 'removeNotice' ]( locked ? text + names( list ) : 'snn-required', { id: 'snn-required', isDismissible: false } );
        }
        setInterval( check, 700 );
    } )();
    </script>
    <?php
}

/* Options pages: an icon for each group. Without one the icon stays as it was. */

function snn_options_page_icon( $group ) {
    $icons = get_option( 'snn_options_page_icons', array() );
    $icon  = is_array( $icons ) ? ( $icons[ $group ] ?? '' ) : '';
    return preg_match( '/^dashicons-[a-z0-9-]+$/', $icon ) ? $icon : 'dashicons-admin-settings';
}

/** Below the list of fields: one line for each options page. */
function snn_options_page_icons_form( $fields ) {
    $groups = array();
    foreach ( (array) $fields as $field ) {
        if ( ! empty( $field['options_page'] ) && ! empty( $field['group_name'] ) ) {
            $groups[ $field['group_name'] ] = snn_options_page_icon( $field['group_name'] );
        }
    }
    if ( ! $groups ) {
        return;
    }
    echo '<h2>' . esc_html__( 'Icons of the options pages', 'snn' ) . '</h2><p class="description"><a href="https://developer.wordpress.org/resource/dashicons/" target="_blank" rel="noopener">' . esc_html__( 'All names', 'snn' ) . '</a></p><table class="form-table" role="presentation">';
    foreach ( $groups as $group => $icon ) {
        $id = 'snn-icon-' . sanitize_title( $group );
        printf( '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><span class="dashicons %3$s" aria-hidden="true"></span> <input type="text" class="regular-text" id="%1$s" name="snn_options_page_icons[%2$s]" value="%3$s" placeholder="dashicons-admin-settings" oninput="this.previousElementSibling.className=\'dashicons \'+this.value.replace(/[^a-z0-9-]/g,\'\')"></td></tr>', esc_attr( $id ), esc_attr( $group ), esc_attr( $icon ) );
    }
    echo '</table>';
}

function snn_options_page_icons_save() {
    $icons = array();
    foreach ( (array) wp_unslash( $_POST['snn_options_page_icons'] ?? array() ) as $group => $icon ) { // phpcs:ignore WordPress.Security.NonceVerification -- checked by the caller.
        $icon = sanitize_html_class( trim( (string) $icon ) );
        if ( '' !== $icon && 'dashicons-admin-settings' !== $icon ) {
            $icons[ sanitize_text_field( $group ) ] = 0 === strpos( $icon, 'dashicons-' ) ? $icon : 'dashicons-' . $icon;
        }
    }
    if ( $icons || get_option( 'snn_options_page_icons' ) ) {
        update_option( 'snn_options_page_icons', $icons );
    }
}

/* {snn_date:field_name:j. F Y}: a date or time field in any format, also from an options page */

add_filter( 'bricks/dynamic_tags_list', function ( $tags ) {
    foreach ( (array) get_option( 'snn_custom_fields', array() ) as $field ) {
        if ( ! empty( $field['name'] ) && in_array( $field['type'] ?? '', array( 'date', 'time' ), true ) ) {
            $tags[] = array( 'name' => '{snn_date:' . $field['name'] . ':' . ( 'date' === $field['type'] ? 'j. F Y' : 'g:i a' ) . '}', 'label' => 'SNN Date: ' . ( ! empty( $field['label'] ) ? $field['label'] : $field['name'] ), 'group' => 'SNN' );
        }
    }
    return $tags;
} );

/** Reads a stored date. The field's own format first: a field may have been switched to another one later. */
function snn_date_to_time( $value, $format = '' ) {
    $value = trim( (string) $value );
    if ( '' === $value ) {
        return false;
    }
    $formats = array( 'YYYY-MM-DD' => '!Y-m-d', 'DD-MM-YYYY' => '!d-m-Y', 'DD.MM.YYYY' => '!d.m.Y', 'MM.DD.YYYY' => '!m.d.Y' );
    foreach ( array_filter( array_merge( array( $formats[ $format ] ?? '' ), array_values( $formats ), array( '!H:i', '!H:i:s' ) ) ) as $php ) {
        $date = DateTimeImmutable::createFromFormat( $php, $value, wp_timezone() );
        if ( $date && $date->format( ltrim( $php, '!' ) ) === $value ) {
            return $date->getTimestamp();
        }
    }
    return false;
}

function snn_date_tag_value( $name, $format, $post = null ) {
    $config = array();
    foreach ( (array) get_option( 'snn_custom_fields', array() ) as $field ) {
        if ( ( $field['name'] ?? '' ) === $name ) {
            $config = $field;
            break;
        }
    }
    $loop   = class_exists( '\Bricks\Query' ) && \Bricks\Query::is_looping() ? \Bricks\Query::get_loop_object() : null;
    $object = $loop instanceof WP_Term || $loop instanceof WP_User ? $loop : null;
    if ( $object instanceof WP_Term ) {
        $value = get_term_meta( $object->term_id, $name, true );
    } elseif ( $object instanceof WP_User ) {
        $value = get_user_meta( $object->ID, $name, true );
    } else {
        $id    = $loop instanceof WP_Post ? $loop->ID : ( $post instanceof WP_Post ? $post->ID : get_the_ID() );
        $value = $id ? get_post_meta( $id, $name, true ) : '';
        if ( '' === $value && get_queried_object() instanceof WP_Term && ! in_the_loop() ) {
            $value = get_term_meta( get_queried_object_id(), $name, true );
        }
    }
    if ( '' === $value || array() === $value ) {
        $value = get_option( 'snn_opt_' . $name, '' );
    }
    $format = '' !== $format ? $format : ( 'time' === ( $config['type'] ?? '' ) ? get_option( 'time_format' ) : get_option( 'date_format' ) );
    $out    = array();
    foreach ( (array) $value as $one ) {
        $time  = is_scalar( $one ) ? snn_date_to_time( $one, $config['date_format'] ?? '' ) : false;
        $out[] = false === $time ? ( is_scalar( $one ) ? (string) $one : '' ) : wp_date( $format, $time );
    }
    return implode( ', ', array_filter( $out, 'strlen' ) );
}

function snn_date_tag_replace( $content, $post = null ) {
    if ( ! is_string( $content ) || false === strpos( $content, '{snn_date:' ) ) {
        return $content;
    }
    return preg_replace_callback( '/\{snn_date:([a-z0-9_-]+)(?::([^{}]*))?\}/i', fn( $m ) => esc_html( snn_date_tag_value( $m[1], $m[2] ?? '', $post ) ), $content );
}
add_filter( 'bricks/dynamic_data/render_tag', 'snn_date_tag_replace', 20, 2 );
add_filter( 'bricks/dynamic_data/render_content', 'snn_date_tag_replace', 9, 2 );
add_filter( 'bricks/frontend/render_data', 'snn_date_tag_replace', 9, 2 );

/**
 * Saving many fields: PHP reads about 1000 values of one form and drops the rest without a word. Empty
 * descriptions are not sent, so a long list needs exactly as many values as before.
 */
add_action( 'admin_footer', function () {
    if ( 'snn-custom-fields' !== ( $_GET['page'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
        return;
    }
    echo '<script>document.addEventListener("submit",function(e){e.target.querySelectorAll(".cf-description").forEach(function(t){t.disabled=!t.value.trim()})})</script>';
} );
