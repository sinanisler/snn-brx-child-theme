<?php
/**
 * Passwords and API keys, encrypted in the database. The key comes from the salts of wp-config.php, or from the
 * constant SNN_MAIL_CRYPT_KEY for sites that change their salts. A copy of the database alone cannot read them.
 * After a move to other salts open() returns null: the screen then asks for the key again, nothing is overwritten.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Crypt {

	const MARK = 'snn1:';

	private static function key() {
		return hash( 'sha256', 'snn-mail|' . ( defined( 'SNN_MAIL_CRYPT_KEY' ) ? SNN_MAIL_CRYPT_KEY : wp_salt( 'secure_auth' ) ), true );
	}

	public static function close( $text ) {
		if ( '' === (string) $text ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::MARK . base64_encode( $nonce . sodium_crypto_secretbox( (string) $text, $nonce, self::key() ) );
	}

	/** The text; '' when there is none; null when it cannot be read with the salts of this site. */
	public static function open( $sealed ) {
		if ( '' === (string) $sealed ) {
			return '';
		}
		if ( ! str_starts_with( (string) $sealed, self::MARK ) ) {
			return null;
		}
		$raw = base64_decode( substr( $sealed, strlen( self::MARK ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES - 1 ) {
			return null;
		}
		$text = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		return false === $text ? null : $text;
	}
}
