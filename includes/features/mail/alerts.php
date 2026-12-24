<?php
/**
 * Lost mails are noticed: a notice in wp-admin until somebody closes it, and an optional webhook (Slack, Discord or
 * any address that takes JSON), at most once an hour. The webhook gets the number and the reason, no addresses.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Alerts {

	const OPTION = 'snn_mail_alert';

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_snn_mail_alert', array( __CLASS__, 'close' ) );
	}

	/** A mail is lost: no try is left. */
	public static function add( $why ) {
		$a    = get_option( self::OPTION );
		$a    = is_array( $a ) ? $a : array( 'count' => 0, 'since' => time(), 'told' => 0 );
		$text = preg_replace( '/[^\s<>:,;]+@[^\s<>:,;]+/', '…', (string) $why );
		++$a['count'];
		$a['why'] = mb_substr( trim( strtok( $text . "\n", "\n" ) ), 0, 300 );
		$hook     = SNN_Mail_Crypt::open( SNN_Mail_Settings::get( 'webhook' ) );
		if ( $hook && time() - (int) $a['told'] >= HOUR_IN_SECONDS ) {
			$a['told'] = time();
			self::tell( $hook, $a );
		}
		update_option( self::OPTION, $a, false );
	}

	private static function sentence( array $a ) {
		/* translators: %d: number of mails */
		return sprintf( _n( '%d email could not be sent.', '%d emails could not be sent.', $a['count'], 'snn' ), $a['count'] );
	}

	private static function tell( $url, array $a, $wait = false ) {
		$text = '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . self::sentence( $a ) . ' ' . $a['why'] . ' ' . admin_url( 'admin.php?page=' . SNN_Mail_Admin::LOGS );
		$key  = preg_match( '#^https://(\w+\.)?discord(app)?\.com/#', $url ) ? 'content' : 'text';
		return wp_safe_remote_post( $url, array( 'timeout' => 5, 'blocking' => $wait, 'headers' => array( 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( array( $key => $text ) ) ) );
	}

	/** The button "Test" of the screen. */
	public static function test() {
		$hook = SNN_Mail_Crypt::open( SNN_Mail_Settings::get( 'webhook' ) );
		if ( ! $hook ) {
			return new WP_Error( 'snn_mail_webhook', __( 'Save a webhook first.', 'snn' ), array( 'status' => 400 ) );
		}
		$r = self::tell( $hook, array( 'count' => 0, 'why' => __( 'This is only a test.', 'snn' ) ), true );
		if ( is_wp_error( $r ) || wp_remote_retrieve_response_code( $r ) >= 300 ) {
			return new WP_Error( 'snn_mail_webhook', is_wp_error( $r ) ? $r->get_error_message() : wp_remote_retrieve_response_code( $r ) . ' ' . wp_strip_all_tags( mb_substr( wp_remote_retrieve_body( $r ), 0, 200 ) ), array( 'status' => 400 ) );
		}
		return true;
	}

	public static function forget() {
		delete_option( self::OPTION );
	}

	public static function close() {
		check_admin_referer( 'snn_mail_alert' );
		if ( current_user_can( 'manage_options' ) ) {
			self::forget();
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$a = get_option( self::OPTION );
		if ( is_array( $a ) && ! empty( $a['count'] ) ) {
			$links = array();
			if ( snn_feature_enabled( 'snn-mail-logs' ) ) {
				$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . SNN_Mail_Admin::LOGS . '&show=failed' ) ) . '">' . esc_html__( 'Open Mail Logs', 'snn' ) . '</a>';
			}
			$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=snn_mail_alert' ), 'snn_mail_alert' ) ) . '">' . esc_html__( 'Close', 'snn' ) . '</a>';
			echo '<div class="notice notice-error"><p><strong>' . esc_html( self::sentence( $a ) ) . '</strong> ' . esc_html( $a['why'] ) . '</p><p>' . implode( ' &nbsp; ', $links ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( SNN_Mail::can_connect() && SNN_Mail_Settings::get( 'enabled' ) && in_array( 'main', SNN_Mail_Settings::unreadable(), true ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'The password or key for sending email can no longer be read.', 'snn' ) . '</strong> ' . esc_html__( 'This happens when the site moves or its security keys change. Until you enter it again, the server sends the mails itself and they may land in spam.', 'snn' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . SNN_Mail_Admin::PAGE ) ) . '">' . esc_html__( 'Enter it again', 'snn' ) . '</a></p></div>';
		}
	}
}
