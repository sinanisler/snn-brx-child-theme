<?php
/**
 * The settings of SNN Mail: one option, snn_mail. A connection is a provider, a sender and the provider's fields (f).
 * Secret fields are encrypted (crypt.php) and never leave the server. The secret of a connection can also be a constant
 * in wp-config.php: SNN_MAIL_SECRET, and SNN_MAIL_SECRET_BACKUP for the backup.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Settings {

	const OPTION = 'snn_mail';
	/** The options of the older SMTP and log screens. */
	const OLD = array( 'custom_smtp_settings', 'snn_mail_logging_enabled', 'snn_mail_log_size_limit' );

	private static $now = null;

	public static function defaults() {
		return array( 'enabled' => false, 'main' => self::blank(), 'backup' => self::blank(), 'retry' => true, 'log' => true, 'keep' => 100, 'days' => 0, 'webhook' => '' );
	}

	private static function blank() {
		return array( 'provider' => '', 'from_email' => '', 'from_name' => '', 'force_email' => true, 'force_name' => false, 'reply_to' => '', 'f' => array() );
	}

	public static function flush() {
		self::$now = null;
	}

	/** As stored: secrets are encrypted. */
	public static function get( $key = null ) {
		if ( null === self::$now ) {
			$saved = get_option( self::OPTION );
			if ( ! is_array( $saved ) ) {
				$saved = self::from_old();
			}
			self::$now           = array_intersect_key( $saved, self::defaults() ) + self::defaults();
			self::$now['main']   = (array) self::$now['main'] + self::blank();
			self::$now['backup'] = (array) self::$now['backup'] + self::blank();
		}
		return null === $key ? self::$now : self::$now[ $key ];
	}

	/** The older settings in the new form. The old ones stay as they are, so "Back to the old mail settings" works. */
	private static function from_old() {
		$old = get_option( self::OLD[0] );
		$log = get_option( self::OLD[1], null );
		$max = get_option( self::OLD[2], null );
		if ( ! is_array( $old ) && null === $log && null === $max ) {
			return array();
		}
		$new = self::defaults();
		if ( null !== $log ) {
			$new['log'] = '1' === (string) $log;
		}
		if ( null !== $max ) {
			$new['keep'] = max( 10, min( 2000, (int) $max ) );
		}
		if ( is_array( $old ) && ! empty( $old['smtp_host'] ) ) {
			$enc  = strtolower( (string) ( $old['smtp_encryption'] ?? '' ) );
			$user = (string) ( $old['smtp_username'] ?? '' );
			$from = ! empty( $old['smtp_use_custom_from'] ) ? (string) ( $old['smtp_from_email'] ?? '' ) : '';
			if ( '' === $from && is_email( $user ) ) {
				$from = $user;
			}
			$new['enabled'] = ! empty( $old['enable_smtp'] );
			$new['main']    = array(
				'provider'    => 'smtp',
				'from_email'  => $from,
				'force_email' => '' !== $from,
				// The old screen always sent the name of the website.
				'from_name'   => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'force_name'  => true,
				'f'           => array(
					'host' => (string) $old['smtp_host'],
					// The older "None" used TLS when the server offered it.
					'enc'  => in_array( $enc, array( 'ssl', 'tls' ), true ) ? $enc : 'auto',
					'port' => (string) ( (int) ( $old['smtp_port'] ?? 0 ) ?: 25 ),
					'user' => $user,
					'pass' => SNN_Mail_Crypt::close( (string) ( $old['smtp_password'] ?? '' ) ),
				),
			) + self::blank();
		}
		update_option( self::OPTION, $new );
		return $new;
	}

	private static function constant_for( $slot ) {
		$name = 'backup' === $slot ? 'SNN_MAIL_SECRET_BACKUP' : 'SNN_MAIL_SECRET';
		return defined( $name ) ? (string) constant( $name ) : '';
	}

	/** A connection ready to use, or null: none chosen, or its secret cannot be read. */
	public static function connection( $slot ) {
		$c = self::get( $slot );
		$p = SNN_Mail_Providers::get( $c['provider'] );
		if ( ! $p ) {
			return null;
		}
		foreach ( $p['fields'] as $id => $field ) {
			$c['f'][ $id ] = (string) ( $c['f'][ $id ] ?? $field['default'] ?? '' );
			if ( ! empty( $field['secret'] ) ) {
				$open = '' !== self::constant_for( $slot ) ? self::constant_for( $slot ) : SNN_Mail_Crypt::open( $c['f'][ $id ] );
				if ( null === $open ) {
					return null;
				}
				$c['f'][ $id ] = $open;
			}
		}
		return $c;
	}

	/** The connections whose key has to be entered again (other salts in wp-config.php). */
	public static function unreadable() {
		$bad = array();
		foreach ( array( 'main', 'backup' ) as $slot ) {
			if ( SNN_Mail_Providers::get( self::get( $slot )['provider'] ) && null === self::connection( $slot ) ) {
				$bad[] = $slot;
			}
		}
		return $bad;
	}

	/** For the browser: no secret, only that there is one and, for long keys, its last four characters. */
	public static function safe() {
		$s = self::get();
		foreach ( array( 'main', 'backup' ) as $slot ) {
			$p            = SNN_Mail_Providers::get( $s[ $slot ]['provider'] );
			$s[ $slot ]['has'] = array();
			foreach ( $p ? $p['fields'] : array() as $id => $field ) {
				if ( empty( $field['secret'] ) ) {
					$s[ $slot ]['f'][ $id ] = (string) ( $s[ $slot ]['f'][ $id ] ?? $field['default'] ?? '' );
					continue;
				}
				$open = SNN_Mail_Crypt::open( $s[ $slot ]['f'][ $id ] ?? '' );
				$s[ $slot ]['has'][ $id ] = '' !== self::constant_for( $slot ) ? 'constant' : ( null === $open ? 'unreadable' : ( '' === $open ? '' : ( strlen( $open ) >= 24 && 'smtp' !== $s[ $slot ]['provider'] ? '•••• ' . substr( $open, -4 ) : '••••••••' ) ) );
				$s[ $slot ]['f'][ $id ]   = '';
			}
			$s[ $slot ]['f'] = (object) array_intersect_key( $s[ $slot ]['f'], $p ? $p['fields'] : array() );
		}
		$s['webhook'] = '' !== $s['webhook'];
		return $s;
	}

	/** Checks and stores what the screen sent. An empty secret means: keep the one there is. */
	public static function save( array $in ) {
		$now  = self::get();
		$next = $now;
		foreach ( array( 'enabled', 'retry', 'log' ) as $flag ) {
			if ( isset( $in[ $flag ] ) ) {
				$next[ $flag ] = rest_sanitize_boolean( $in[ $flag ] );
			}
		}
		if ( isset( $in['keep'] ) ) {
			$next['keep'] = max( 10, min( 2000, (int) $in['keep'] ) );
		}
		if ( isset( $in['days'] ) ) {
			$next['days'] = max( 0, min( 3650, (int) $in['days'] ) );
		}
		if ( isset( $in['webhook'] ) && is_string( $in['webhook'] ) ) {
			$url = esc_url_raw( trim( $in['webhook'] ), array( 'https' ) );
			if ( '' !== trim( $in['webhook'] ) && ! wp_http_validate_url( $url ) ) {
				return new WP_Error( 'snn_mail_webhook', __( 'The webhook must be an address that starts with https://.', 'snn' ), array( 'status' => 400 ) );
			}
			$next['webhook'] = SNN_Mail_Crypt::close( $url );
		}
		foreach ( array( 'main', 'backup' ) as $slot ) {
			if ( isset( $in[ $slot ] ) && is_array( $in[ $slot ] ) ) {
				$done = self::clean( $in[ $slot ], $now[ $slot ], $slot, 'main' === $slot && $next['enabled'] );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				$next[ $slot ] = $done;
			}
		}
		update_option( self::OPTION, $next );
		self::flush();
		SNN_Mail_Send::forget_faults();
		return true;
	}

	private static function clean( array $in, array $now, $slot, $needed ) {
		$out = self::blank();
		$bad = static fn( $text ) => new WP_Error( 'snn_mail_' . $slot, ( 'backup' === $slot ? __( 'Backup:', 'snn' ) . ' ' : '' ) . $text, array( 'status' => 400, 'slot' => $slot ) );
		$id  = sanitize_key( $in['provider'] ?? '' );
		$p   = SNN_Mail_Providers::get( $id );
		if ( ! $p ) {
			return $needed ? $bad( __( 'Choose a provider first.', 'snn' ) ) : $out;
		}
		$out['provider'] = $id;
		foreach ( array( 'from_email', 'reply_to' ) as $k ) {
			$mail = trim( (string) ( $in[ $k ] ?? '' ) );
			if ( '' !== $mail && ! is_email( $mail ) ) {
				/* translators: %s: what was typed */
				return $bad( sprintf( __( '%s is not an email address.', 'snn' ), $mail ) );
			}
			$out[ $k ] = $mail;
		}
		if ( '' === $out['from_email'] ) {
			return $bad( __( 'Enter the sender address.', 'snn' ) );
		}
		$out['from_name']   = sanitize_text_field( $in['from_name'] ?? '' );
		$out['force_email'] = ! empty( $p['mailbox'] ) || rest_sanitize_boolean( $in['force_email'] ?? true );
		$out['force_name']  = rest_sanitize_boolean( $in['force_name'] ?? false );
		foreach ( $p['fields'] as $f => $field ) {
			// A password may hold any character. Only line breaks and control characters are taken out.
			$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) ( $in['f'][ $f ] ?? '' ) ), empty( $field['secret'] ) || 'smtp' !== $id ? ' ' : '' );
			if ( ! empty( $field['secret'] ) ) {
				if ( '' === $value && ! empty( $in['clear'] ) && ! empty( $field['optional'] ) ) {
					$out['f'][ $f ] = '';
					continue;
				}
				if ( '' === $value && $now['provider'] === $id ) {
					$out['f'][ $f ] = (string) ( $now['f'][ $f ] ?? '' );
					$open           = '' !== self::constant_for( $slot ) ? 'x' : SNN_Mail_Crypt::open( $out['f'][ $f ] );
					if ( null === $open || ( '' === $open && empty( $field['optional'] ) ) ) {
						/* translators: %s: name of a field */
						return $bad( sprintf( null === $open ? __( 'Enter this again, it cannot be read any more: %s', 'snn' ) : __( 'Fill in: %s', 'snn' ), $field['label'] ) );
					}
					continue;
				}
				if ( 'gmail' === $id ) {
					$value = str_replace( ' ', '', $value );
				}
				if ( '' === $value && empty( $field['optional'] ) && '' === self::constant_for( $slot ) ) {
					return $bad( sprintf( __( 'Fill in: %s', 'snn' ), $field['label'] ) );
				}
				$out['f'][ $f ] = SNN_Mail_Crypt::close( $value );
				continue;
			}
			if ( isset( $field['options'] ) ) {
				$value = isset( $field['options'][ $value ] ) ? $value : $field['default'];
			}
			if ( 'host' === $f || 'domain' === $f ) {
				$value = strtolower( rtrim( preg_replace( '#^[a-z]+://#i', '', $value ), '/' ) );
				if ( '' !== $value && ! preg_match( '/^[a-z0-9._:\[\]-]+$/', $value ) ) {
					return $bad( sprintf( __( '%s is not a server name.', 'snn' ), $value ) );
				}
			}
			if ( 'port' === $f && ( (int) $value < 1 || (int) $value > 65535 ) ) {
				return $bad( __( 'The port is a number, for example 587.', 'snn' ) );
			}
			if ( 'microsoft' === $id && '' !== $value && ! preg_match( '/^[A-Za-z0-9.-]+$/', $value ) ) {
				return $bad( sprintf( __( 'This does not look right: %s', 'snn' ), $field['label'] ) );
			}
			if ( '' === $value && empty( $field['optional'] ) ) {
				return $bad( sprintf( __( 'Fill in: %s', 'snn' ), $field['label'] ) );
			}
			$out['f'][ $f ] = 'port' === $f ? (string) (int) $value : $value;
		}
		return $out;
	}
}
