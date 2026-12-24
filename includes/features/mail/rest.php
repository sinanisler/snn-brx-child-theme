<?php
/**
 * The routes of the screens, for admins only: snn/v1/mail (connection, domain, template) and snn/v1/mail-log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Rest {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$admin = static fn() => current_user_can( 'manage_options' );
		if ( SNN_Mail::can_connect() ) {
			register_rest_route( 'snn/v1', '/mail', array( 'methods' => 'GET,POST', 'callback' => array( __CLASS__, 'mail' ), 'permission_callback' => $admin ) );
		}
		if ( snn_feature_enabled( 'snn-mail-logs' ) ) {
			register_rest_route( 'snn/v1', '/mail-log', array( 'methods' => 'GET,POST', 'callback' => array( __CLASS__, 'log' ), 'permission_callback' => $admin ) );
		}
	}

	/** What the screens start with. */
	public static function state() {
		$list = array();
		foreach ( SNN_Mail_Providers::all() as $id => $p ) {
			$fields = array();
			foreach ( $p['fields'] as $k => $f ) {
				if ( isset( $f['options'] ) ) {
					$f['options'] = array_map( null, array_map( 'strval', array_keys( $f['options'] ) ), array_values( $f['options'] ) );
				}
				$fields[] = array( 'id' => $k ) + $f;
			}
			$list[] = array( 'id' => $id, 'name' => $p['name'], 'kind' => $p['kind'], 'needs' => $p['needs'], 'link' => $p['link'], 'guide' => $p['guide'], 'note' => $p['note'] ?? '', 'mailbox' => ! empty( $p['mailbox'] ), 'server' => isset( $p['host'] ) ? $p['host'] . ':' . $p['port'] : '', 'fields' => $fields );
		}
		return array(
			'settings'  => SNN_Mail_Settings::safe(),
			'providers' => $list,
			'health'    => SNN_Mail_Log::health(),
			'other'     => SNN_Mail::other_plugin(),
			'me'        => wp_get_current_user()->user_email,
			'site'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'logs'      => snn_feature_enabled( 'snn-mail-logs' ),
		);
	}

	public static function mail( WP_REST_Request $r ) {
		$more = array();
		$done = true;
		if ( 'POST' === $r->get_method() ) {
			switch ( (string) $r['do'] ) {
				case 'save':
					$done = SNN_Mail_Settings::save( (array) $r['settings'] );
					break;
				case 'test':
					return self::test( 'backup' === $r['slot'] ? 'backup' : 'main', trim( (string) $r['to'] ) );
				case 'webhook':
					$done = SNN_Mail_Alerts::test();
					break;
				case 'domain':
					return SNN_Mail_Domain::check();
				case 'template':
					$done = SNN_Mail_Template::save( (array) $r['template'] );
					$more = array( 'template' => SNN_Mail_Template::get() );
					break;
				case 'template-test':
					$done = SNN_Mail_Template::send( (array) $r['template'], trim( (string) $r['to'] ) );
					return is_wp_error( $done ) ? $done : array( 'ok' => true );
				case 'preview':
					return array( 'html' => SNN_Mail_Template::preview( (array) $r['template'] ) );
			}
		}
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return $more + self::state();
	}

	/** Sends a test through one connection and tells every step. */
	private static function test( $slot, $to ) {
		if ( ! is_email( $to ) ) {
			return new WP_Error( 'snn_mail_to', __( 'Enter the address the test goes to.', 'snn' ), array( 'status' => 400 ) );
		}
		$c = SNN_Mail_Settings::connection( $slot );
		if ( ! $c ) {
			return new WP_Error( 'snn_mail_none', __( 'Set up this connection first.', 'snn' ), array( 'status' => 400 ) );
		}
		$p              = SNN_Mail_Providers::get( $c['provider'] );
		$why            = '';
		$note           = static function ( $e ) use ( &$why ) {
			$why = $e->get_error_message();
		};
		SNN_Mail::$test = array( 'slot' => $slot, 'steps' => array() );
		$foreign        = '';
		$look           = static function ( $m ) use ( &$foreign ) {
			$foreign = $m instanceof SNN_Mailer ? '' : get_class( $m );
		};
		add_action( 'wp_mail_failed', $note );
		add_action( 'phpmailer_init', $look, 999 );
		$start = microtime( true );
		$name  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: name of the website */
		$sent = wp_mail( $to, sprintf( __( 'Test email from %s', 'snn' ), $name ), sprintf( __( "It works. This email was sent with %1\$s from the website %2\$s.\n\nUmlauts and signs: ä ö ü ß € ✓", 'snn' ), $p['name'], home_url() ) );
		$steps          = SNN_Mail::$test['steps'];
		SNN_Mail::$test = null;
		remove_action( 'wp_mail_failed', $note );
		remove_action( 'phpmailer_init', $look, 999 );
		$secrets = array();
		foreach ( $p['fields'] as $k => $f ) {
			if ( ! empty( $f['secret'] ) && strlen( $c['f'][ $k ] ) > 3 ) {
				array_push( $secrets, $c['f'][ $k ], base64_encode( $c['f'][ $k ] ) );
			}
		}
		$steps = array_map( static fn( $s ) => str_replace( $secrets, '•••', wp_check_invalid_utf8( $s, true ) ), $steps );
		return array(
			'ok'       => $sent,
			'error'    => $sent ? '' : $why,
			'hint'     => $sent ? '' : SNN_Mail_Providers::hint( $c['provider'], $why, $c ),
			'steps'    => $steps,
			'provider' => $p['name'],
			'from'     => $c['from_email'],
			'to'       => $to,
			'health'   => SNN_Mail_Log::health(),
			'seconds'  => round( microtime( true ) - $start, 1 ),
			/* translators: %s: name of a plugin */
			'other'    => '' !== $foreign || ( $sent && ! $steps ) ? sprintf( __( 'This test went through %s, not through this connection.', 'snn' ), SNN_Mail::other_plugin() ?: ( $foreign ?: __( 'another plugin', 'snn' ) ) ) : '',
		);
	}

	public static function log( WP_REST_Request $r ) {
		$more = array();
		$id   = (int) $r['id'];
		if ( 'POST' === $r->get_method() ) {
			$done = true;
			switch ( (string) $r['do'] ) {
				case 'view':
					$mail = SNN_Mail_Log::view( $id );
					return $mail ? $mail : new WP_Error( 'snn_mail_gone', __( 'This mail is no longer in the log.', 'snn' ), array( 'status' => 404 ) );
				case 'again':
					$done = SNN_Mail_Queue::again( $id, trim( (string) $r['to'] ) );
					if ( is_array( $done ) ) {
						$more = $done;
					}
					break;
				case 'delete':
					SNN_Mail_Log::delete( $id );
					break;
				case 'clear':
					SNN_Mail_Log::clear();
					break;
				case 'settings':
					$done = SNN_Mail_Settings::save( array_intersect_key( (array) $r['settings'], array( 'log' => 1, 'keep' => 1, 'days' => 1 ) ) );
			}
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		SNN_Mail_Log::install();
		SNN_Mail_Queue::mend();
		return $more + self::log_state( array( 'find' => (string) $r['find'], 'show' => (string) $r['show'], 'page' => (int) $r['page'] ) );
	}

	public static function log_state( array $q ) {
		return SNN_Mail_Log::page( $q ) + array( 'settings' => array_intersect_key( SNN_Mail_Settings::get(), array( 'log' => 1, 'keep' => 1, 'days' => 1, 'retry' => 1 ) ) );
	}
}
