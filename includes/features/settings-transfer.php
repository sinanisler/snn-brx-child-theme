<?php
/**
 * SNN Settings → Export / Import: the settings of this theme as one file, for the next website.
 * Never in the file: passwords and keys, log entries, code snippets, redirects.
 * An import changes only the chosen groups, keeps the passwords and keys that are here, and can be undone once.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** What can be moved. A name ending in * stands for everything that begins like that. */
function snn_transfer_groups() {
    return array(
        'types'     => array( __( 'Post types, taxonomies and custom fields', 'snn' ), array( 'snn_custom_post_types', 'snn_taxonomies', 'snn_custom_fields', 'snn_options_page_icons' ) ),
        'content'   => array( __( 'Values of the options pages', 'snn' ), array( 'snn_opt_*' ) ),
        'dashboard' => array( __( 'Dashboard, editor, login page and media', 'snn' ), array( 'snn_menu_title', 'snn_disabled_features', 'snn_other_settings', 'snn_revision_settings', 'snn_editor_settings', 'snn_block_editor_settings', 'snn_media_settings', 'ls_login_custom_text', 'ls_login_background_image_url', 'ls_login_redirect_url' ) ),
        'security'  => array( __( 'Security', 'snn' ), array( 'snn_security_options' ) ),
        'seo'       => array( __( 'SEO', 'snn' ), array( 'snn_seo_*' ) ),
        'cookies'   => array( __( 'Cookie banner', 'snn' ), array( 'snn_cookie_settings_options' ) ),
        'design'    => array( __( 'Interactions, animations and accessibility', 'snn' ), array( 'snn_interactions_settings', 'snn_accessibility_settings' ) ),
        'mail'      => array( __( 'Mail (old mail settings)', 'snn' ), array( 'custom_smtp_settings', 'snn_mail_customizer_settings', 'snn_mail_logging_enabled', 'snn_mail_log_size_limit' ) ),
        'logs'      => array( __( 'Settings of the logs, without the entries', 'snn' ), array( 'snn_404_logging_enabled', 'snn_404_log_size_limit', 'snn_disable_bot_logging', 'snn_bot_logging_blocklist', 'snn_search_logging_enabled', 'snn_search_log_size_limit', 'snn_days_to_keep_logs', 'snn_max_logs_to_keep', 'snn_activity_log_enable', 'snn_activity_log_limit', 'snn_log_*' ) ),
    );
}

/** The group a setting belongs to, or '': then it is never exported and never imported. */
function snn_transfer_group_of( $name ) {
    if ( 'snn_seo_rewrite_version' === $name || snn_transfer_is_secret( $name ) ) {
        return '';
    }
    foreach ( snn_transfer_groups() as $key => $group ) {
        foreach ( $group[1] as $rule ) {
            if ( $rule === $name || ( '*' === substr( $rule, -1 ) && 0 === strpos( $name, substr( $rule, 0, -1 ) ) ) ) {
                return $key;
            }
        }
    }
    return '';
}

function snn_transfer_is_secret( $name ) {
    // Contents of an options page are named by the owner ("snn_opt_api_key"): the same rule keeps them out.
    return (bool) preg_match( '/passw|_pass$|^pass$|secret|token|api_?key|private_?key|license|licence|_key$/i', (string) $name );
}

function snn_transfer_strip( $value ) {
    if ( is_array( $value ) ) {
        foreach ( $value as $key => $item ) {
            if ( is_string( $key ) && snn_transfer_is_secret( $key ) && ! is_array( $item ) ) {
                unset( $value[ $key ] );
            } else {
                $value[ $key ] = snn_transfer_strip( $item );
            }
        }
    }
    return $value;
}

function snn_transfer_export( array $groups ) {
    global $wpdb;
    $data = array();
    foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'snn\\_%' OR option_name LIKE 'ls\\_login\\_%' OR option_name = 'custom_smtp_settings' ORDER BY option_name" ) as $name ) {
        if ( in_array( snn_transfer_group_of( $name ), $groups, true ) ) {
            $data[ $name ] = snn_transfer_strip( get_option( $name ) );
        }
    }
    return array( 'snn_brx_settings' => 1, 'theme' => wp_get_theme()->get( 'Version' ), 'from' => home_url(), 'date' => gmdate( 'c' ), 'options' => $data );
}

/** The settings of a file that may be imported, or an error. */
function snn_transfer_read( $json ) {
    $file = json_decode( (string) $json, true );
    if ( ! is_array( $file ) || 1 !== ( $file['snn_brx_settings'] ?? 0 ) || ! is_array( $file['options'] ?? null ) ) {
        return new WP_Error( 'file', __( 'This is not a settings file of this theme. Nothing was changed.', 'snn' ) );
    }
    return array_filter( $file['options'], fn( $name ) => is_string( $name ) && '' !== snn_transfer_group_of( $name ), ARRAY_FILTER_USE_KEY );
}

/** Passwords and keys that are here stay, because the file has none. */
function snn_transfer_keep_secrets( $new, $old ) {
    if ( is_array( $new ) && is_array( $old ) ) {
        foreach ( $old as $key => $item ) {
            if ( is_string( $key ) && snn_transfer_is_secret( $key ) && ! is_array( $item ) ) {
                $new[ $key ] = $item;
            }
        }
    }
    return $new;
}

function snn_transfer_import( array $options, array $groups ) {
    $before = array();
    $write  = array();
    foreach ( $options as $name => $value ) {
        if ( ! in_array( snn_transfer_group_of( $name ), $groups, true ) ) {
            continue;
        }
        $old   = get_option( $name, null );
        // A setting that is a list here must not become a text, or the pages that read it break.
        if ( is_array( $old ) !== is_array( $value ) && null !== $old && '' !== $old && false !== $old ) {
            continue;
        }
        $value = snn_transfer_keep_secrets( snn_transfer_strip( $value ), $old );
        if ( 'snn_security_options' === $name ) {
            // Turnstile without its keys, and a login address nobody here knows, would only cause trouble.
            if ( 'turnstile' === ( $value['captcha_type'] ?? '' ) && empty( $value['turnstile_secret_key'] ) ) {
                $value['captcha_type'] = $old['captcha_type'] ?? 'none';
            }
            foreach ( array( 'enable_custom_login_url', 'custom_login_slug' ) as $key ) {
                unset( $value[ $key ] );
                if ( isset( $old[ $key ] ) ) {
                    $value[ $key ] = $old[ $key ];
                }
            }
        }
        $before[ $name ] = $old;
        $write[ $name ]  = $value;
    }
    if ( ! $write ) {
        return 0;
    }
    // Saving the Dashboard Settings also sets this option of WordPress.
    if ( isset( $write['snn_other_settings'] ) ) {
        $before['comment_registration'] = get_option( 'comment_registration', null );
    }
    // First the way back, then the change. The clean-up of each settings page runs, as if somebody had pressed Save.
    update_option( 'snn_settings_before_import', array( 'date' => time(), 'options' => $before ), false );
    foreach ( $write as $name => $value ) {
        update_option( $name, $value );
    }
    return count( $write );
}

function snn_transfer_undo() {
    $saved = get_option( 'snn_settings_before_import' );
    if ( empty( $saved['options'] ) ) {
        return false;
    }
    foreach ( $saved['options'] as $name => $value ) {
        // Exactly the old value: the clean-up of the settings pages would fill in defaults.
        remove_all_filters( 'sanitize_option_' . $name );
        null === $value ? delete_option( $name ) : update_option( $name, $value );
    }
    delete_option( 'snn_settings_before_import' );
    return true;
}

add_action( 'admin_menu', function () {
    add_submenu_page( 'snn-settings', __( 'Export / Import', 'snn' ), __( 'Export / Import', 'snn' ), 'manage_options', 'snn-export-import', 'snn_transfer_page' );
}, 30 );

/** The download has to come before WordPress prints anything. */
add_action( 'admin_init', function () {
    if ( ! isset( $_POST['snn_transfer_export'] ) || ! current_user_can( 'manage_options' ) ) {
        return;
    }
    check_admin_referer( 'snn_transfer' );
    nocache_headers();
    header( 'Content-Type: application/json; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename=snn-settings-' . sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . wp_date( 'Y-m-d' ) . '.json' );
    echo wp_json_encode( snn_transfer_export( array_map( 'sanitize_key', (array) ( $_POST['groups'] ?? array() ) ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    exit;
} );

function snn_transfer_page() {
    $note = '';
    $type = 'success';
    $can  = current_user_can( 'unfiltered_html' ); // The cookie banner holds scripts.
    if ( isset( $_POST['snn_transfer_undo'] ) && check_admin_referer( 'snn_transfer' ) ) {
        snn_transfer_undo();
        $note = __( 'The settings from before the import are back.', 'snn' );
    } elseif ( isset( $_POST['snn_transfer_import'] ) && check_admin_referer( 'snn_transfer' ) && $can ) {
        $path    = $_FILES['file']['tmp_name'] ?? '';
        $options = snn_transfer_read( $path && is_uploaded_file( $path ) && filesize( $path ) < 5 * MB_IN_BYTES ? file_get_contents( $path ) : '' );
        if ( is_wp_error( $options ) ) {
            $note = $options->get_error_message();
            $type = 'error';
        } else {
            /* translators: %d: number of settings */
            $note = sprintf( __( '%d settings imported. Passwords and keys are not in the file, so please check Mail and Security.', 'snn' ), snn_transfer_import( $options, array_map( 'sanitize_key', (array) ( $_POST['groups'] ?? array() ) ) ) );
        }
    }
    $saved = get_option( 'snn_settings_before_import' );
    $boxes = function () {
        echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'What', 'snn' ) . '</legend>';
        foreach ( snn_transfer_groups() as $key => $group ) {
            // The values of the options pages belong to one website, so they are off.
            printf( '<p><label><input type="checkbox" name="groups[]" value="%1$s"%2$s> %3$s</label></p>', esc_attr( $key ), 'content' === $key ? '' : ' checked', esc_html( $group[0] ) );
        }
        echo '</fieldset>';
    };
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Export / Import', 'snn' ); ?></h1>
        <?php if ( $note ) : ?><div class="notice notice-<?php echo esc_attr( $type ); ?>"><p><?php echo esc_html( $note ); ?></p></div><?php endif; ?>
        <h2><?php esc_html_e( 'Export', 'snn' ); ?></h2>
        <form method="post">
            <?php wp_nonce_field( 'snn_transfer' ); $boxes(); ?>
            <p class="description"><?php esc_html_e( 'Passwords, keys, the login address, code snippets, redirects and log entries are never moved.', 'snn' ); ?></p>
            <?php submit_button( __( 'Download settings', 'snn' ), 'primary', 'snn_transfer_export' ); ?>
        </form>
        <h2><?php esc_html_e( 'Import', 'snn' ); ?></h2>
        <?php if ( $can ) : ?>
        <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field( 'snn_transfer' ); ?>
            <p><label for="snn-transfer-file"><?php esc_html_e( 'Settings file', 'snn' ); ?></label><br><input type="file" id="snn-transfer-file" name="file" accept=".json,application/json" required></p>
            <?php $boxes(); ?>
            <p class="description"><?php esc_html_e( 'The chosen settings of this website are replaced by those in the file. You can undo the last import.', 'snn' ); ?></p>
            <?php submit_button( __( 'Import settings', 'snn' ), 'secondary', 'snn_transfer_import' ); ?>
        </form>
        <?php else : ?>
            <p><?php esc_html_e( 'Your account may not import settings.', 'snn' ); ?></p>
        <?php endif; ?>
        <?php if ( ! empty( $saved['options'] ) ) : ?>
        <form method="post">
            <?php wp_nonce_field( 'snn_transfer' ); /* translators: %s: date and time */ ?>
            <p><?php echo esc_html( sprintf( __( 'Last import: %s', 'snn' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $saved['date'] ) ) ); ?></p>
            <?php submit_button( __( 'Undo the last import', 'snn' ), 'secondary', 'snn_transfer_undo' ); ?>
        </form>
        <?php endif; ?>
    </div>
    <?php
}
