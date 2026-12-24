<?php
/**
 * The mail system of a website: the old one (smtp-settings.php, mail-logging.php) or the new one (mail/).
 * Nobody is moved by an update. An administrator switches, takes the settings along, and can switch back:
 * the old settings and log entries are never changed or removed by the new system.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function snn_mail_is_new() {
    return 'new' === get_option( 'snn_mail_system' );
}

/** The button on each of the two screens. $to: new or old. */
function snn_mail_switch_form( $to ) {
    ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:16px 0;padding:12px 16px;border:1px solid #c3c4c7;background:#fff;max-width:760px">
        <input type="hidden" name="action" value="snn_mail_switch"><input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
        <?php wp_nonce_field( 'snn_mail_switch' ); ?>
        <?php if ( 'new' === $to ) : ?>
            <p style="margin-top:0"><strong><?php esc_html_e( 'New mail system', 'snn' ); ?></strong><br><?php esc_html_e( 'Microsoft 365 without a password login, a backup connection, failed mails are sent again, and a log with results. Your settings are taken along, and you can switch back at any time.', 'snn' ); ?></p>
            <button class="button button-secondary"><?php esc_html_e( 'Switch to the new mail system', 'snn' ); ?></button>
        <?php else : ?>
            <button class="button-link"><?php esc_html_e( 'Back to the old mail settings', 'snn' ); ?></button>
        <?php endif; ?>
    </form>
    <?php
}

add_action( 'admin_post_snn_mail_switch', function () {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You are not allowed to do this.', 'snn' ), '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'snn_mail_switch' );
    update_option( 'snn_mail_system', 'new' === ( $_POST['to'] ?? '' ) ? 'new' : 'old', true );
    wp_safe_redirect( admin_url( 'admin.php?page=snn-smtp-settings' ) );
    exit;
} );
