<?php
/**
 * SNN Settings → SMTP Mail and SNN Settings → Mail Logs: two pages with one tab bar (owner, 23 Dec 2026).
 * Every tab is a normal link, so each has its own address. The content is drawn by assets/admin.js.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Admin {

	const PAGE = 'snn-smtp-settings';
	const LOGS = 'snn-mail-logs';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function menu() {
		if ( SNN_Mail::can_connect() ) {
			add_submenu_page( 'snn-settings', __( 'SMTP Mail', 'snn' ), __( 'SMTP Mail', 'snn' ), 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
		}
		if ( snn_feature_enabled( 'snn-mail-logs' ) ) {
			add_submenu_page( 'snn-settings', __( 'Mail Logs', 'snn' ), __( 'Mail Logs', 'snn' ), 'manage_options', self::LOGS, array( __CLASS__, 'page' ) );
		}
	}

	private static function tabs() {
		$tabs = array();
		if ( SNN_Mail::can_connect() ) {
			$tabs['connection'] = array( __( 'SMTP Mail', 'snn' ), 'page=' . self::PAGE );
		}
		if ( snn_feature_enabled( 'snn-mail-logs' ) ) {
			$tabs['logs'] = array( __( 'Mail Logs', 'snn' ), 'page=' . self::LOGS );
		}
		if ( SNN_Mail::can_connect() ) {
			$tabs['domain']   = array( __( 'Domain check', 'snn' ), 'page=' . self::PAGE . '&tab=domain' );
			$tabs['template'] = array( __( 'Custom Mail Template', 'snn' ), 'page=' . self::PAGE . '&tab=template' );
		}
		return $tabs;
	}

	private static function current() {
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( self::LOGS === $page ) {
			return 'logs';
		}
		$tab = sanitize_key( $_GET['tab'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		return self::PAGE === $page ? ( in_array( $tab, array( 'domain', 'template' ), true ) ? $tab : 'connection' ) : '';
	}

	public static function page() {
		$now  = self::current();
		$tabs = self::tabs();
		echo '<div class="wrap snn-seo snn-mail"><h1>' . esc_html( 'logs' === $now ? __( 'Mail Logs', 'snn' ) : __( 'SMTP Mail', 'snn' ) ) . '</h1>';
		// Notices of WordPress and plugins land under the title, above the tabs.
		echo '<hr class="wp-header-end">';
		if ( count( $tabs ) > 1 ) {
			echo '<nav class="snn-seo-tabs snn-mail-tabs" aria-label="' . esc_attr__( 'Mail', 'snn' ) . '">';
			foreach ( $tabs as $id => $t ) {
				echo '<a href="' . esc_url( admin_url( 'admin.php?' . $t[1] ) ) . '"' . ( $id === $now ? ' aria-current="page"' : '' ) . '>' . esc_html( $t[0] ) . '</a>';
			}
			echo '</nav>';
		}
		echo '<div id="snn-mail" data-tab="' . esc_attr( $now ) . '"><p class="snn-seo-soft">' . esc_html__( 'Loading…', 'snn' ) . '</p></div>';
		snn_mail_switch_form( 'old' );
		echo '</div>';
	}

	public static function assets() {
		$now = self::current();
		if ( '' === $now || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$shared = 'includes/features/mail/assets/shared.css';
		$dir    = 'includes/features/mail/assets/';
		wp_enqueue_style( 'snn-mail-shared', SNN_URL . $shared, array(), (string) filemtime( SNN_PATH . $shared ) );
		wp_enqueue_style( 'snn-mail', SNN_URL . $dir . 'admin.css', array( 'snn-mail-shared' ), SNN_Mail::version( 'assets/admin.css' ) );
		wp_enqueue_script( 'snn-mail', SNN_URL . $dir . 'admin.js', array( 'wp-element', 'wp-api-fetch', 'wp-i18n' ), SNN_Mail::version( 'assets/admin.js' ), true );
		wp_set_script_translations( 'snn-mail', 'snn', SNN_PATH . 'languages' );
		if ( 'logs' === $now ) {
			SNN_Mail_Queue::mend();
			$data = SNN_Mail_Rest::log_state( array( 'show' => sanitize_key( $_GET['show'] ?? '' ) ) ) + array( 'connect' => SNN_Mail::can_connect() ); // phpcs:ignore WordPress.Security.NonceVerification
		} else {
			$data = SNN_Mail_Rest::state() + array( 'template' => SNN_Mail_Template::get(), 'colors' => SNN_Mail_Template::COLORS, 'logo' => SNN_Mail_Template::logo( SNN_Mail_Template::get()['logo'] ), 'types' => SNN_Mail_Template::TYPES );
			if ( 'template' === $now ) {
				wp_enqueue_editor();
				wp_enqueue_media();
			}
		}
		wp_add_inline_script( 'snn-mail', 'window.snnMail = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}
}
