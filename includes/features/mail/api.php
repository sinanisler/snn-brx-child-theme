<?php
/**
 * The five APIs. Microsoft, Amazon SES and Mailgun take the finished mail as it is; Brevo and SendGrid take its parts.
 * A new API: a method with the name of the provider that calls post() and throws on a fault.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Api {

	public static function send( SNN_Mailer $m, array $c ) {
		if ( SNN_Mail::$test ) {
			/* translators: %s: name of a mail provider */
			SNN_Mail::$test['steps'][] = sprintf( __( 'Sending through the API of %s', 'snn' ), SNN_Mail_Providers::get( $c['provider'] )['name'] );
		}
		call_user_func( array( __CLASS__, $c['provider'] ), $m, $c['f'], $c );
	}

	/* One request. Returns the answer's text, throws SNN_Mail_Error. */

	private static function post( $url, array $headers, $body, array $good ) {
		$url    = apply_filters( 'snn_mail_api_url', $url );
		$answer = wp_remote_post( $url, array( 'headers' => $headers, 'body' => $body, 'timeout' => 20, 'redirection' => 0 ) );
		if ( is_wp_error( $answer ) ) {
			self::step( $url, $answer->get_error_message() );
			throw SNN_Mail_Error::make( $answer->get_error_message(), array( 'temporary', 'network' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $answer );
		$text = (string) wp_remote_retrieve_body( $answer );
		self::step( $url, $code );
		if ( in_array( $code, $good, true ) ) {
			return $text;
		}
		$busy = in_array( $code, array( 408, 425, 429 ), true ) || $code >= 500;
		throw SNN_Mail_Error::make( $code . ' ' . self::reason( $text ), $busy ? array( 'temporary' ) : array() );
	}

	private static function step( $url, $result ) {
		if ( SNN_Mail::$test ) {
			SNN_Mail::$test['steps'][] = 'POST ' . strtok( $url, '?' ) . ' -> ' . $result;
		}
	}

	/** The provider's own words out of its answer. */
	private static function reason( $text ) {
		$j = json_decode( $text, true );
		if ( is_array( $j ) ) {
			$found = array(
				$j['error_description'] ?? null,
				is_array( $j['error'] ?? null ) ? trim( ( $j['error']['code'] ?? '' ) . ': ' . ( $j['error']['message'] ?? '' ), ': ' ) : null,
				is_array( $j['errors'][0] ?? null ) ? ( $j['errors'][0]['message'] ?? null ) : null,
				$j['message'] ?? $j['Message'] ?? null,
			);
			foreach ( $found as $one ) {
				if ( is_string( $one ) && '' !== $one ) {
					$text = $one;
					break;
				}
			}
		}
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );
		return mb_substr( '' === $text ? __( 'No reason given.', 'snn' ) : $text, 0, 400 );
	}

	/* The finished mail. */

	private static function microsoft( SNN_Mailer $m, array $f, array $c, $again = false ) {
		$mime = base64_encode( $m->mime( true ) );
		if ( strlen( $mime ) > 4 * MB_IN_BYTES ) {
			throw SNN_Mail_Error::make( __( 'Microsoft takes mails of up to 3 MB with their attachments. This one is larger.', 'snn' ) );
		}
		try {
			self::post( 'https://graph.microsoft.com/v1.0/users/' . rawurlencode( $c['from_email'] ) . '/sendMail', array( 'Authorization' => 'Bearer ' . self::microsoft_token( $f, $again ), 'Content-Type' => 'text/plain' ), $mime, array( 202 ) );
		} catch ( SNN_Mail_Error $e ) {
			// The token was withdrawn before its time: one try with a new one.
			if ( ! $again && str_starts_with( $e->getMessage(), '401' ) ) {
				self::microsoft( $m, $f, $c, true );
				return;
			}
			throw $e;
		}
	}

	/** The app signs in with its own secret: nobody has to log in, nothing has to be renewed. The token lives an hour. */
	private static function microsoft_token( array $f, $fresh ) {
		$cache = 'snn_mail_ms_' . md5( implode( '|', array( $f['tenant'], $f['client'], $f['secret'] ) ) );
		$token = $fresh ? '' : SNN_Mail_Crypt::open( (string) get_transient( $cache ) );
		if ( $token ) {
			return $token;
		}
		$answer = json_decode( self::post( 'https://login.microsoftonline.com/' . rawurlencode( $f['tenant'] ) . '/oauth2/v2.0/token', array(), array(
			'grant_type'    => 'client_credentials',
			'client_id'     => $f['client'],
			'client_secret' => $f['secret'],
			'scope'         => 'https://graph.microsoft.com/.default',
		), array( 200 ) ), true );
		if ( empty( $answer['access_token'] ) ) {
			throw SNN_Mail_Error::make( __( 'Microsoft gave no token.', 'snn' ), array( 'temporary' ) );
		}
		set_transient( $cache, SNN_Mail_Crypt::close( $answer['access_token'] ), max( 60, (int) ( $answer['expires_in'] ?? 3600 ) - 300 ) );
		return $answer['access_token'];
	}

	private static function ses( SNN_Mailer $m, array $f ) {
		$to   = array();
		$kind = array( 'ToAddresses' => $m->getToAddresses(), 'CcAddresses' => $m->getCcAddresses(), 'BccAddresses' => $m->getBccAddresses() );
		foreach ( $kind as $k => $list ) {
			if ( $list ) {
				$to[ $k ] = array_column( $list, 0 );
			}
		}
		$host = 'email.' . $f['region'] . '.amazonaws.com';
		$path = '/v2/email/outbound-emails';
		$body = wp_json_encode( array( 'Destination' => $to, 'Content' => array( 'Raw' => array( 'Data' => base64_encode( $m->mime() ) ) ) ) );
		$head = self::sign( 'POST', $host, $path, $body, array( 'content-type' => 'application/json' ), $f['access'], $f['secret'], $f['region'], 'ses', gmdate( 'Ymd\THis\Z' ) );
		self::post( 'https://' . $host . $path, $head, $body, array( 200 ) );
	}

	/** AWS Signature Version 4 for a request without a query. Returns the headers to send. */
	public static function sign( $method, $host, $path, $body, array $headers, $access, $secret, $region, $service, $time ) {
		$day     = substr( $time, 0, 8 );
		$headers = array( 'host' => $host, 'x-amz-date' => $time ) + $headers;
		ksort( $headers );
		$lines = '';
		foreach ( $headers as $k => $v ) {
			$lines .= $k . ':' . trim( $v ) . "\n";
		}
		$names   = implode( ';', array_keys( $headers ) );
		$scope   = "$day/$region/$service/aws4_request";
		$request = "$method\n$path\n\n$lines\n$names\n" . hash( 'sha256', $body );
		$key     = 'AWS4' . $secret;
		foreach ( array( $day, $region, $service, 'aws4_request' ) as $part ) {
			$key = hash_hmac( 'sha256', $part, $key, true );
		}
		$sig = hash_hmac( 'sha256', "AWS4-HMAC-SHA256\n$time\n$scope\n" . hash( 'sha256', $request ), $key );
		unset( $headers['host'] );
		return $headers + array( 'authorization' => "AWS4-HMAC-SHA256 Credential=$access/$scope, SignedHeaders=$names, Signature=$sig" );
	}

	private static function mailgun( SNN_Mailer $m, array $f ) {
		$line = 'snn' . bin2hex( random_bytes( 12 ) );
		$body = '';
		// Everyone who gets it. The mail itself names only the visible ones.
		foreach ( array_keys( $m->getAllRecipientAddresses() ) as $to ) {
			$body .= "--$line\r\nContent-Disposition: form-data; name=\"to\"\r\n\r\n$to\r\n";
		}
		$body .= "--$line\r\nContent-Disposition: form-data; name=\"message\"; filename=\"message.eml\"\r\nContent-Type: message/rfc822\r\n\r\n" . $m->mime() . "\r\n--$line--\r\n";
		self::post( 'https://api' . ( 'eu' === $f['region'] ? '.eu' : '' ) . '.mailgun.net/v3/' . rawurlencode( $f['domain'] ) . '/messages.mime', array(
			'Authorization' => 'Basic ' . base64_encode( 'api:' . $f['key'] ),
			'Content-Type'  => 'multipart/form-data; boundary=' . $line,
		), $body, array( 200 ) );
	}

	/* The parts of the mail. */

	private static function brevo( SNN_Mailer $m, array $f ) {
		$p    = self::parts( $m );
		$who  = static fn( $list ) => array_map( static fn( $a ) => '' === trim( $a[1] ) ? array( 'email' => $a[0] ) : array( 'email' => $a[0], 'name' => mb_substr( trim( $a[1] ), 0, 70 ) ), array_values( $list ) );
		$body = array( 'sender' => array_filter( array( 'email' => $m->From, 'name' => mb_substr( $m->FromName, 0, 70 ) ) ), 'subject' => $m->Subject, 'to' => $who( $m->getToAddresses() ), 'cc' => $who( $m->getCcAddresses() ), 'bcc' => $who( $m->getBccAddresses() ) );
		// Brevo wants a visible recipient.
		if ( ! $body['to'] ) {
			$body['to'] = $body['cc'] ? $body['cc'] : $body['bcc'];
			unset( $body[ $body['cc'] ? 'cc' : 'bcc' ] );
		}
		if ( $p['reply'] ) {
			$body['replyTo'] = $who( $p['reply'] )[0];
		}
		$files = array();
		foreach ( $p['files'] as $i => $file ) {
			$name = $file['name'];
			// Brevo shows a picture inside the mail when the file has the name the mail asks for.
			if ( '' !== $file['cid'] && str_contains( $p['html'], 'cid:' . $file['cid'] ) ) {
				$name      = 'image-' . ( $i + 1 ) . '.' . ( pathinfo( $name, PATHINFO_EXTENSION ) ?: 'png' );
				$p['html'] = str_replace( 'cid:' . $file['cid'], 'cid:' . $name, $p['html'] );
			}
			$files[] = array( 'name' => $name, 'content' => base64_encode( $file['content'] ) );
		}
		$body += array( 'htmlContent' => $p['html'], 'textContent' => $p['text'], 'attachment' => $files, 'headers' => $p['headers'] );
		self::post( 'https://api.brevo.com/v3/smtp/email', array( 'api-key' => $f['key'], 'Content-Type' => 'application/json', 'Accept' => 'application/json' ), self::json( array_filter( $body ) ), array( 200, 201, 202 ) );
	}

	private static function sendgrid( SNN_Mailer $m, array $f ) {
		$p    = self::parts( $m );
		$who  = static fn( $list ) => array_map( static fn( $a ) => array_filter( array( 'email' => $a[0], 'name' => trim( $a[1] ) ) ), array_values( $list ) );
		$to   = array_filter( array( 'to' => $who( $m->getToAddresses() ), 'cc' => $who( $m->getCcAddresses() ), 'bcc' => $who( $m->getBccAddresses() ) ) );
		if ( empty( $to['to'] ) ) {
			$from     = isset( $to['cc'] ) ? 'cc' : 'bcc';
			$to['to'] = $to[ $from ];
			unset( $to[ $from ] );
		}
		$text = array();
		foreach ( array( 'text' => 'text/plain', 'html' => 'text/html' ) as $k => $type ) {
			if ( '' !== $p[ $k ] ) {
				$text[] = array( 'type' => $type, 'value' => $p[ $k ] );
			}
		}
		$files = array();
		foreach ( $p['files'] as $file ) {
			$files[] = array_filter( array( 'content' => base64_encode( $file['content'] ), 'filename' => $file['name'], 'type' => $file['type'], 'disposition' => '' !== $file['cid'] ? 'inline' : 'attachment', 'content_id' => $file['cid'] ) );
		}
		$body = array_filter( array( 'personalizations' => array( $to ), 'from' => array_filter( array( 'email' => $m->From, 'name' => $m->FromName ) ), 'reply_to_list' => $who( $p['reply'] ), 'subject' => $m->Subject, 'content' => $text, 'attachments' => $files, 'headers' => $p['headers'] ) );
		self::post( 'https://api' . ( 'eu' === $f['region'] ? '.eu' : '' ) . '.sendgrid.com/v3/mail/send', array( 'Authorization' => 'Bearer ' . $f['key'], 'Content-Type' => 'application/json' ), self::json( $body ), array( 200, 202 ) );
	}

	private static function json( array $body ) {
		return wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
	}

	/** Text, HTML, own headers, reply addresses and files of a mail. */
	public static function parts( SNN_Mailer $m ) {
		$type = strtolower( $m->ContentType );
		$utf8 = static fn( $text ) => in_array( strtolower( $m->CharSet ), array( '', 'utf-8', 'utf8' ), true ) || ! function_exists( 'mb_convert_encoding' ) ? $text : (string) mb_convert_encoding( $text, 'UTF-8', $m->CharSet );
		$out  = array( 'html' => '', 'text' => '', 'headers' => array(), 'reply' => array_values( $m->getReplyToAddresses() ), 'files' => array() );
		if ( '' !== (string) $m->AltBody ) {
			$out['html'] = $utf8( $m->Body );
			$out['text'] = $utf8( $m->AltBody );
		} elseif ( str_starts_with( $type, 'multipart/' ) && preg_match( '/boundary="?([^";]+)"?/i', $m->ContentType, $b ) ) {
			// A plugin put the parts together itself.
			foreach ( explode( '--' . $b[1], $m->Body ) as $part ) {
				list( $head, $text ) = array_pad( preg_split( '/\r?\n\r?\n/', ltrim( $part ), 2 ), 2, '' );
				if ( preg_match( '#content-type:\s*text/(plain|html)#i', $head, $k ) ) {
					$text = preg_match( '/transfer-encoding:\s*base64/i', $head ) ? (string) base64_decode( $text ) : ( preg_match( '/transfer-encoding:\s*quoted-printable/i', $head ) ? quoted_printable_decode( $text ) : $text );
					$out[ 'html' === strtolower( $k[1] ) ? 'html' : 'text' ] = trim( $utf8( $text ) );
				}
			}
			if ( '' === $out['html'] . $out['text'] ) {
				$out['text'] = $utf8( $m->Body );
			}
		} else {
			$out[ 'text/html' === $type ? 'html' : 'text' ] = $utf8( $m->Body );
		}
		foreach ( $m->getCustomHeaders() as $h ) {
			$name = trim( $h[0] );
			if ( ! preg_match( '/^(content-|to$|cc$|bcc$|from$|subject$|reply-to$|date$|message-id$|received$|dkim-signature$|x-sg-|mime-version$)/i', $name ) ) {
				$out['headers'][ $name ] = trim( str_replace( array( "\r", "\n" ), ' ', $h[1] ) );
			}
		}
		foreach ( $m->getAttachments() as $a ) {
			$content = $a[5] ? $a[0] : ( is_readable( $a[0] ) ? file_get_contents( $a[0] ) : false );
			if ( false === $content ) {
				/* translators: %s: name of a file */
				throw SNN_Mail_Error::make( sprintf( __( 'The attachment %s cannot be read.', 'snn' ), $a[2] ) );
			}
			$out['files'][] = array( 'name' => (string) ( '' !== (string) $a[2] ? $a[2] : $a[1] ), 'type' => (string) $a[4], 'content' => $content, 'cid' => 'inline' === $a[6] ? (string) $a[7] : '' );
		}
		return $out;
	}
}
