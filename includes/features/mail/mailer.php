<?php
/**
 * The mailer wp_mail() works with (loaded by SNN_Mail::load_mailer(), after PHPMailer). WordPress fills it, then
 * send() calls postSend(): there the mail goes to SNN_Mail_Send instead of to PHP's mail().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mailer extends WP_PHPMailer {

	/** The connection it is filled for: '', main or backup. */
	public $snn_slot = '';
	/** Sender address and name as the mail brought them. */
	public $snn_from = array( '', '' );

	public function postSend() {
		return SNN_Mail_Send::deliver( $this );
	}

	/** The way PHPMailer sends: SMTP or PHP's mail(). */
	public function send_native() {
		return parent::postSend();
	}

	/** The finished mail with line ends as the standard asks for. $bcc: also name the hidden recipients (Microsoft reads them there and removes them). */
	public function mime( $bcc = false ) {
		$mime = $this->getSentMIMEMessage();
		if ( $bcc && $this->getBccAddresses() ) {
			$mime = rtrim( $this->addrAppend( 'Bcc', $this->getBccAddresses() ) ) . "\n" . $mime;
		}
		return preg_replace( '/\r\n|\r|\n/', "\r\n", $mime );
	}

	/** Did the login fail? The text is in the language of the site. */
	public function is_login_error( $text ) {
		return str_contains( $text, self::lang( 'authenticate' ) );
	}

	/** PHPMailer forgets the refusal when it says goodbye, so ours remembers it. */
	public function getSMTPInstance() {
		if ( ! $this->smtp instanceof SNN_Mail_SMTP ) {
			$this->smtp = new SNN_Mail_SMTP();
		}
		return $this->smtp;
	}
}

class SNN_Mail_SMTP extends PHPMailer\PHPMailer\SMTP {

	/** The last refusal: its code (0: the server did not answer) and its words. */
	public $code = 0;
	public $said = '';

	protected function setError( $message, $detail = '', $smtp_code = '', $smtp_code_ex = '' ) {
		if ( (int) $smtp_code >= 400 && (int) $smtp_code < 600 ) {
			$this->code = (int) $smtp_code;
			$this->said = trim( $smtp_code . ' ' . $smtp_code_ex . ' ' . trim( $detail ) );
		}
		parent::setError( $message, $detail, $smtp_code, $smtp_code_ex );
	}
}

/** A mail that did not go out. temporary: it may work later. network: no answer at all. partly: some have got it. */
class SNN_Mail_Error extends PHPMailer\PHPMailer\Exception {

	public $temporary = false;
	public $network   = false;
	public $partly    = false;

	public static function make( $text, array $is = array() ) {
		$e = new self( $text, PHPMailer\PHPMailer\PHPMailer::STOP_CRITICAL );
		foreach ( $is as $what ) {
			$e->$what = true;
		}
		return $e;
	}
}
