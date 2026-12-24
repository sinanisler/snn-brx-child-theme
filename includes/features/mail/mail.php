<?php
/**
 * SNN Mail: how WordPress sends its mail, and what became of it.
 *
 * wp_mail() stays in charge. Before it makes its mailer, install() hands it ours (mailer.php), so forms and
 * WooCommerce need nothing. SNN_Mail_Send tries the main connection, then the backup; a fault that passes puts the
 * mail in the queue. Every mail has one row in the log, with its result. All settings are one option, snn_mail.
 * Two features share this folder: snn-smtp-settings (connection, domain check, template) and snn-mail-logs (the log).
 * Docs: docs/mail.md.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail {

	/** Set while a test mail is sent: array( 'slot' => main|backup, 'steps' => what was said ). */
	public static $test = null;

	public static function init() {
		add_filter( 'pre_wp_mail', array( __CLASS__, 'install' ), 1 );
		add_action( 'phpmailer_init', array( __CLASS__, 'prepare' ) );
	}

	/** The connection part is on. The log can be on without it. */
	public static function can_connect() {
		return snn_feature_enabled( 'snn-smtp-settings' );
	}

	/** Another plugin that sends the mail, or ''. */
	public static function other_plugin() {
		$names = array(
			'WPMS_PLUGIN_VER'            => 'WP Mail SMTP',
			'FLUENTMAIL_PLUGIN_VERSION'  => 'FluentSMTP',
			'EasyWPSMTP_PLUGIN_VERSION'  => 'Easy WP SMTP',
			'POST_SMTP_VER'              => 'Post SMTP',
			'SUREMAILS_VERSION'          => 'SureMail',
			'GOSMTP_VERSION'             => 'GoSMTP',
		);
		foreach ( $names as $constant => $name ) {
			if ( defined( $constant ) ) {
				return $name;
			}
		}
		return '';
	}

	/** Runs before wp_mail() makes its mailer. A mailer of another plugin stays. */
	public static function install( $answer = null ) {
		global $phpmailer;
		self::load_mailer();
		if ( ! is_object( $phpmailer ) || in_array( get_class( $phpmailer ), array( 'WP_PHPMailer', 'PHPMailer\PHPMailer\PHPMailer' ), true ) ) {
			$phpmailer = self::new_mailer(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		return $answer;
	}

	public static function load_mailer() {
		if ( ! class_exists( 'SNN_Mailer', false ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
			require_once __DIR__ . '/mailer.php';
		}
	}

	public static function new_mailer() {
		self::load_mailer();
		$m             = new SNN_Mailer( true );
		$m::$validator = static function ( $email ) {
			return (bool) is_email( $email );
		};
		return $m;
	}

	public static function prepare( $m ) {
		// The mail server sets the envelope sender. WordPress 6.9 sets one that many hosts refuse.
		$m->Sender = '';
		$slots     = SNN_Mail_Send::slots();
		if ( $m instanceof SNN_Mailer ) {
			$m->snn_slot = '';
			$m->snn_from = array( $m->From, $m->FromName );
		}
		if ( $slots ) {
			$connection = SNN_Mail_Settings::connection( $slots[0] );
			// The mailer of another plugin knows SMTP only.
			if ( $m instanceof SNN_Mailer || 'api' !== SNN_Mail_Providers::get( $connection['provider'] )['kind'] ) {
				SNN_Mail_Send::apply( $m, $slots[0], $connection );
			}
		}
	}

	public static function version( $file ) {
		return (string) filemtime( __DIR__ . '/' . $file );
	}
}

foreach ( array( 'crypt', 'providers', 'settings', 'send', 'api', 'log', 'queue', 'alerts', 'domain', 'template', 'rest', 'admin' ) as $snn_mail_part ) {
	require_once __DIR__ . '/' . $snn_mail_part . '.php';
}
unset( $snn_mail_part );

SNN_Mail::init();
SNN_Mail_Log::init();
SNN_Mail_Queue::init();
SNN_Mail_Alerts::init();
SNN_Mail_Template::init();
SNN_Mail_Rest::init();
SNN_Mail_Admin::init();
