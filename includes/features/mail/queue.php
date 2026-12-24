<?php
/**
 * Mails that wait for another try, and mails sent again by hand. Tries after 1, 5 and 30 minutes, by WP-Cron.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Queue {

	const HOOK   = 'snn_mail_retry';
	const DELAYS = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS );

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	public static function plan( $id, $tries ) {
		$at = time() + self::DELAYS[ $tries ];
		SNN_Mail_Log::set( $id, array( 'status' => 'waiting', 'tries' => $tries, 'next_try' => gmdate( 'Y-m-d H:i:s', $at ) ) );
		wp_schedule_single_event( $at, self::HOOK, array( (int) $id ) );
	}

	/** Only one process may send a mail. */
	private static function claim( $id, array $from ) {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'sending', next_try = %s WHERE id = %d AND status IN ($in)", array_merge( array( SNN_Mail_Log::table(), gmdate( 'Y-m-d H:i:s' ), (int) $id ), $from ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** One planned try. */
	public static function run( $id ) {
		if ( ! self::claim( $id, array( 'waiting' ) ) ) {
			return;
		}
		$row   = SNN_Mail_Log::row( $id );
		$tries = (int) $row['tries'] + 1;
		$done  = self::go( $id, $row['data'] );
		if ( ! is_wp_error( $done ) ) {
			return;
		}
		if ( 'temporary' === $done->get_error_code() && $tries < count( self::DELAYS ) ) {
			SNN_Mail_Log::set( $id, array( 'error' => $done->get_error_message() ) );
			self::plan( $id, $tries );
			return;
		}
		SNN_Mail_Log::set( $id, array( 'status' => 'failed', 'tries' => $tries, 'error' => $done->get_error_message() ), $row['data'] );
		SNN_Mail_Alerts::add( $done->get_error_message() );
	}

	/** Sends a stored mail and notes a success in its row. True or WP_Error( temporary | permanent ). */
	private static function go( $id, array $data ) {
		try {
			$m = SNN_Mail_Log::unpack( $data );
			if ( ! $m->preSend() ) {
				return new WP_Error( 'permanent', $m->ErrorInfo );
			}
			self::$result = null;
			self::quietly( $m );
			SNN_Mail_Log::set( $id, array( 'status' => 'sent', 'provider' => self::$result ?? '', 'error' => '', 'created' => gmdate( 'Y-m-d H:i:s' ) ), $data );
			return true;
		} catch ( Exception $e ) {
			return new WP_Error( ! empty( $e->temporary ) ? 'temporary' : 'permanent', $e->getMessage() );
		}
	}

	/** Set by the log: a queued mail has its row already. */
	public static $result = null;
	public static $quiet  = false;

	private static function quietly( SNN_Mailer $m ) {
		self::$quiet = true;
		try {
			SNN_Mail_Send::deliver( $m, true );
		} finally {
			self::$quiet = false;
		}
	}

	/** By hand: "Try now" for a waiting or failed mail, "Send again" for a sent one, also to another address. */
	public static function again( $id, $to = '' ) {
		$row = SNN_Mail_Log::row( $id );
		if ( ! $row ) {
			return new WP_Error( 'snn_mail_gone', __( 'This mail is no longer in the log.', 'snn' ), array( 'status' => 404 ) );
		}
		if ( $row['private'] && 'waiting' !== $row['status'] ) {
			return new WP_Error( 'snn_mail_private', __( 'This mail had a private link that is no longer stored. Ask for a new one, for example on the login page.', 'snn' ), array( 'status' => 400 ) );
		}
		$data = $row['data'];
		if ( '' !== $to ) {
			if ( ! is_email( $to ) ) {
				/* translators: %s: what was typed */
				return new WP_Error( 'snn_mail_to', sprintf( __( '%s is not an email address.', 'snn' ), $to ), array( 'status' => 400 ) );
			}
			$data['to']  = array( array( $to, '' ) );
			$data['cc']  = array();
			$data['bcc'] = array();
		}
		if ( ! empty( $data['foreign'] ) ) {
			$data = self::from_arguments( $data );
		}
		// A mail that never went out keeps its row.
		if ( '' === $to && in_array( $row['status'], array( 'waiting', 'failed' ), true ) ) {
			if ( ! self::claim( $id, array( 'waiting', 'failed' ) ) ) {
				return new WP_Error( 'snn_mail_busy', __( 'This mail is being sent right now.', 'snn' ), array( 'status' => 409 ) );
			}
			wp_clear_scheduled_hook( self::HOOK, array( (int) $id ) );
			$done = self::go( $id, $data );
			if ( is_wp_error( $done ) ) {
				SNN_Mail_Log::set( $id, array( 'error' => $done->get_error_message() ) );
				if ( 'waiting' === $row['status'] && 'temporary' === $done->get_error_code() ) {
					self::plan( $id, (int) $row['tries'] );
				} else {
					SNN_Mail_Log::set( $id, array( 'status' => 'failed' ), $row['data'] );
				}
				return new WP_Error( 'snn_mail_failed', $done->get_error_message(), array( 'status' => 400 ) );
			}
			return array( 'missing' => array() );
		}
		$missing = array();
		try {
			$m = SNN_Mail_Log::unpack( $data, $missing );
			$m->preSend();
			SNN_Mail_Send::deliver( $m );
		} catch ( Exception $e ) {
			return new WP_Error( 'snn_mail_failed', $e->getMessage(), array( 'status' => 400 ) );
		}
		return array( 'missing' => $missing );
	}

	/** A mail logged from the arguments of wp_mail(): sender, copies and reply address are still headers. */
	private static function from_arguments( array $d ) {
		$rest = array();
		$read = static function ( $text ) {
			return preg_match( '/^(.*)<([^>]+)>\s*$/', $text, $p ) ? array( trim( $p[2] ), trim( $p[1], " \"" ) ) : array( trim( $text ), '' );
		};
		$d['from'] = array( '', '' );
		foreach ( $d['headers'] ?? array() as $h ) {
			$name = strtolower( $h[0] );
			if ( 'from' === $name ) {
				$d['from'] = $read( $h[1] );
			} elseif ( 'reply-to' === $name ) {
				$d['reply'][] = $read( $h[1] );
			} elseif ( ( 'cc' === $name || 'bcc' === $name ) && ! isset( $d[ $name ] ) ) {
				$d[ $name ] = array_map( $read, explode( ',', $h[1] ) );
			} elseif ( ! in_array( $name, array( 'content-type', 'mime-version', 'to', 'cc', 'bcc' ), true ) ) {
				$rest[] = $h;
			}
		}
		$d['headers'] = $rest;
		$d['to']      = array_map( static fn( $p ) => '' === $p[1] ? $read( $p[0] ) : $p, $d['to'] );
		if ( '' === $d['from'][0] ) {
			$d['from'] = array( 'wordpress@' . preg_replace( '/^www\./', '', (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) ), 'WordPress' );
		}
		return $d;
	}

	/** Puts mails back on the plan whose WP-Cron event got lost, and ends the ones that stopped halfway. */
	public static function mend() {
		global $wpdb;
		$old = gmdate( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', error = %s WHERE status = 'sending' AND next_try < %s", SNN_Mail_Log::table(), __( 'Sending stopped halfway. The mail may have gone out.', 'snn' ), $old ) );
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'waiting' AND next_try < %s", SNN_Mail_Log::table(), gmdate( 'Y-m-d H:i:s' ) ) ) as $id ) {
			if ( ! wp_next_scheduled( self::HOOK, array( (int) $id ) ) ) {
				wp_schedule_single_event( time(), self::HOOK, array( (int) $id ) );
			}
		}
	}
}
