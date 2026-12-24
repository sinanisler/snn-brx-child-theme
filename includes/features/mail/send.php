<?php
/**
 * One mail on its way out: main connection, backup, queue, log. deliver() is the only place that decides.
 *
 * A mail server that does not answer is left alone for five minutes, so one visitor waits for it and not every one.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Send {

	const DOWN = 'snn_mail_down_';
	const REST = 5 * MINUTE_IN_SECONDS;

	/** The connections to try, in order. None: WordPress sends as it would without us. */
	public static function slots() {
		if ( SNN_Mail::$test ) {
			return SNN_Mail_Settings::connection( SNN_Mail::$test['slot'] ) ? array( SNN_Mail::$test['slot'] ) : array();
		}
		if ( ! SNN_Mail::can_connect() || ! SNN_Mail_Settings::get( 'enabled' ) ) {
			return array();
		}
		return array_values( array_filter( array( 'main', 'backup' ), array( 'SNN_Mail_Settings', 'connection' ) ) );
	}

	/** Fills in sender and server. Called before the mail is put together. */
	public static function apply( $m, $slot, array $c ) {
		$p = SNN_Mail_Providers::get( $c['provider'] );
		list( $from, $name ) = $m instanceof SNN_Mailer ? $m->snn_from : array( $m->From, $m->FromName );
		$host                = preg_replace( '/^www\./', '', (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );
		if ( '' !== $c['from_email'] && ( $c['force_email'] || 'wordpress@' . $host === $from ) ) {
			$from = $c['from_email'];
		}
		if ( $c['force_name'] && '' !== $c['from_name'] ) {
			$name = $c['from_name'];
		} elseif ( '' === $name || 'WordPress' === $name ) {
			$name = '' !== $c['from_name'] ? $c['from_name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		}
		$m->From     = $from;
		$m->FromName = $name;
		if ( '' !== $c['reply_to'] && ! $m->getReplyToAddresses() ) {
			$m->addReplyTo( $c['reply_to'] );
		}
		if ( $m instanceof SNN_Mailer ) {
			$m->snn_slot = $slot;
		}
		if ( 'api' === $p['kind'] ) {
			$m->Mailer = 'snn';
			return;
		}
		$f              = $c['f'];
		$enc            = $f['enc'] ?? $p['enc'];
		$user           = 'smtp' === $c['provider'] || '' === $p['user'] ? (string) ( $f['user'] ?? '' ) : ( '=pass' === $p['user'] ? $f['pass'] : $p['user'] );
		$m->isSMTP();
		$m->Host        = $f['host'] ?? $p['host'];
		$m->Port        = (int) ( $f['port'] ?? $p['port'] );
		$m->SMTPSecure  = in_array( $enc, array( 'ssl', 'tls' ), true ) ? $enc : '';
		$m->SMTPAutoTLS = 'none' !== $enc;
		$m->SMTPAuth    = '' !== $user;
		$m->Username    = $user;
		$m->Password    = $f['pass'] ?? '';
		$m->Timeout     = 10;
		$m->SMTPDebug   = 0;
		if ( SNN_Mail::$test ) {
			$m->SMTPDebug   = 2;
			$m->Debugoutput = static function ( $text ) {
				if ( SNN_Mail::$test ) {
					SNN_Mail::$test['steps'][] = trim( $text );
				}
			};
		}
	}

	/** Sends a finished mail. True: sent, or kept for another try. Throws when it is lost. */
	public static function deliver( SNN_Mailer $m, $queued = false ) {
		$slots = self::slots();
		if ( ! $slots || '' === $m->snn_slot ) {
			try {
				$m->send_native();
			} catch ( PHPMailer\PHPMailer\Exception $e ) {
				SNN_Mail_Log::done( $m, 'failed', '', $e->getMessage() );
				throw $e;
			}
			SNN_Mail_Log::done( $m, 'sent', '' );
			return true;
		}
		$errors    = array();
		$temporary = false;
		$last      = null;
		foreach ( $slots as $slot ) {
			$c    = SNN_Mail_Settings::connection( $slot );
			$name = SNN_Mail_Providers::get( $c['provider'] )['name'];
			$down = $queued || SNN_Mail::$test ? false : get_transient( self::DOWN . $slot );
			// Skipping is only safe when the mail is not lost by it.
			if ( $down && ( SNN_Mail_Settings::get( 'retry' ) || $slot !== end( $slots ) ) ) {
				$errors[]  = $name . ': ' . $down;
				$temporary = true;
				continue;
			}
			try {
				if ( $m->snn_slot !== $slot ) {
					self::apply( $m, $slot, $c );
					$m->preSend();
				}
				self::hand_over( $m, $c );
				delete_transient( self::DOWN . $slot );
				SNN_Mail_Log::done( $m, 'sent', $name . ( 'backup' === $slot ? ' ' . __( '(backup)', 'snn' ) : '' ), implode( "\n", $errors ) );
				return true;
			} catch ( PHPMailer\PHPMailer\Exception $e ) {
				$last     = $e;
				$errors[] = $name . ': ' . trim( $e->getMessage() );
				if ( $e instanceof SNN_Mail_Error ) {
					$temporary = $temporary || $e->temporary;
					if ( $e->network && ! SNN_Mail::$test ) {
						set_transient( self::DOWN . $slot, mb_substr( trim( $e->getMessage() ), 0, 200 ), self::REST );
					}
					if ( $e->partly ) {
						// Some recipients have it. Sending again would reach them twice.
						$temporary = false;
						break;
					}
				}
			}
		}
		$text = implode( "\n", $errors );
		if ( $temporary && ! $queued && ! SNN_Mail::$test && SNN_Mail_Settings::get( 'retry' ) && SNN_Mail_Log::done( $m, 'waiting', '', $text ) ) {
			return true;
		}
		if ( ! $queued ) {
			SNN_Mail_Log::done( $m, 'failed', '', $text );
			if ( ! SNN_Mail::$test ) {
				SNN_Mail_Alerts::add( $text );
			}
		}
		$lost            = SNN_Mail_Error::make( $text );
		$lost->temporary = $temporary;
		throw $lost;
	}

	/** One try with one connection. Every fault comes out as an SNN_Mail_Error that knows if trying again helps. */
	private static function hand_over( SNN_Mailer $m, array $c ) {
		if ( 'api' === SNN_Mail_Providers::get( $c['provider'] )['kind'] ) {
			SNN_Mail_Api::send( $m, $c );
			return;
		}
		$m->smtpClose();
		$server       = $m->getSMTPInstance();
		$server->code = 0;
		$server->said = '';
		try {
			$m->send_native();
		} catch ( SNN_Mail_Error $e ) {
			throw $e;
		} catch ( PHPMailer\PHPMailer\Exception $e ) {
			$code = $server->code;
			$text = trim( $e->getMessage() );
			if ( $code && ! str_contains( $text, (string) $code ) ) {
				$text .= ' ' . $server->said;
			}
			$login = $m->is_login_error( $text );
			$m->smtpClose();
			$is = array();
			if ( PHPMailer\PHPMailer\PHPMailer::STOP_CONTINUE === $e->getCode() && count( $m->getAllRecipientAddresses() ) > 1 ) {
				$is[] = 'partly';
			} elseif ( preg_match( '/certificate|enable_crypto/i', $text ) ) {
				$is = array();
			} elseif ( $code >= 400 && $code < 500 ) {
				$is[] = 'temporary';
			} elseif ( ! $code && ! $login ) {
				$is = array( 'temporary', 'network' );
			}
			throw SNN_Mail_Error::make( $text, $is );
		}
	}

	public static function forget_faults() {
		delete_transient( self::DOWN . 'main' );
		delete_transient( self::DOWN . 'backup' );
	}
}
