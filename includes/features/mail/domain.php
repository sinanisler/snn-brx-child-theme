<?php
/**
 * The domain of the sender: SPF, DKIM and DMARC, read from its public DNS and explained in plain words.
 * What cannot be known from outside is said so. A row: state (good, look, bad, info), name, text, the record found,
 * and the record to add as array( name, value ).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Domain {

	/** The TXT records of a name; null when DNS did not answer. */
	private static function txt( $name ) {
		$given = apply_filters( 'snn_mail_dns', null, $name );
		if ( null !== $given ) {
			return $given;
		}
		$found = @dns_get_record( $name, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return is_array( $found ) ? array_values( array_filter( array_map( static fn( $r ) => isset( $r['entries'] ) ? implode( '', $r['entries'] ) : ( $r['txt'] ?? '' ), $found ) ) ) : null;
	}

	/** Free mail services: nobody else can send for them. */
	const FREE = array(
		'gmail.com' => 'gmail', 'googlemail.com' => 'gmail', 'gmx.de' => 'gmx', 'gmx.net' => 'gmx', 'gmx.at' => 'gmx', 'gmx.ch' => 'gmx', 'web.de' => '', 'outlook.com' => '', 'hotmail.com' => '', 'live.com' => '', 'yahoo.com' => '', 'icloud.com' => 'icloud', 'me.com' => 'icloud', 't-online.de' => '',
	);

	public static function check( $slot = 'main' ) {
		$c = SNN_Mail_Settings::get( $slot );
		$p = SNN_Mail_Providers::get( $c['provider'] );
		if ( ! $p || ! str_contains( $c['from_email'], '@' ) ) {
			return new WP_Error( 'snn_mail_domain', __( 'Set up a connection with a sender address first.', 'snn' ), array( 'status' => 400 ) );
		}
		$domain = strtolower( substr( strrchr( $c['from_email'], '@' ), 1 ) );
		$out    = array( 'domain' => $domain, 'provider' => $p['name'], 'rows' => array() );
		if ( isset( self::FREE[ $domain ] ) ) {
			$fits          = self::FREE[ $domain ] === $c['provider'];
			$out['rows'][] = $fits
				/* translators: %s: name of a mail provider */
				? array( 'good', __( 'Sender', 'snn' ), sprintf( __( '%s signs the mails of its own addresses. For a company website an address of your own domain looks better.', 'snn' ), $p['name'] ) )
				/* translators: 1: domain, 2: mail provider */
				: array( 'bad', __( 'Sender', 'snn' ), sprintf( __( 'Nobody but %1$s itself may send for addresses at %1$s. Mails through %2$s will land in spam or be refused. Use an address of your own domain.', 'snn' ), $domain, $p['name'] ) );
			return $out;
		}
		if ( ! str_contains( $domain, '.' ) || preg_match( '/\.(test|local|localhost|invalid)$/', $domain ) ) {
			/* translators: %s: domain */
			$out['rows'][] = array( 'bad', __( 'Sender', 'snn' ), sprintf( __( '%s is not a public domain. Mail servers will refuse it.', 'snn' ), $domain ) );
			return $out;
		}
		$out['rows'][] = self::spf( $domain, $p, $c );
		$out['rows'][] = self::dkim( $domain, $p );
		$out['rows'][] = self::dmarc( $domain );
		return $out;
	}

	private static function quiet_dns( $name ) {
		return array( 'info', $name, __( 'DNS did not answer. Try again later.', 'snn' ) );
	}

	private static function spf( $domain, array $p, array $c ) {
		$txt = self::txt( $domain );
		if ( null === $txt ) {
			return self::quiet_dns( 'SPF' );
		}
		$spf  = array_values( array_filter( $txt, static fn( $t ) => preg_match( '/^v=spf1(\s|$)/i', trim( $t ) ) ) );
		$need = $p['spf'] ?? '';
		if ( count( $spf ) > 1 ) {
			return array( 'bad', 'SPF', __( 'There are two SPF records. Only one is allowed, otherwise none counts. Join them into one.', 'snn' ), implode( "\n", $spf ) );
		}
		if ( ! $spf ) {
			if ( '' !== $need ) {
				/* translators: %s: mail provider */
				return array( 'bad', 'SPF', sprintf( __( 'Missing. It says that %s may send for your domain.', 'snn' ), $p['name'] ), '', array( $domain, "v=spf1 include:$need ~all" ) );
			}
			return 'api' === $p['kind']
				/* translators: %s: mail provider */
				? array( 'info', 'SPF', sprintf( __( 'No record. %s sends with an address of its own, so DKIM and DMARC are what counts.', 'snn' ), $p['name'] ) )
				: array( 'look', 'SPF', __( 'Missing. Ask your mail provider for its SPF record and add it.', 'snn' ) );
		}
		if ( preg_match( '/^v=spf1\s+[-~]all$/i', trim( $spf[0] ) ) ) {
			return array( 'bad', 'SPF', __( 'The record says that nobody may send for this domain. Your mail provider has to be in it.', 'snn' ), $spf[0], '' === $need ? null : array( $domain, "v=spf1 include:$need ~all" ) );
		}
		$count = 0;
		$found = '' !== $need && self::includes( $spf[0], $need, $count );
		if ( '' === $need ) {
			return 'smtp' === $p['kind']
				? array( 'look', 'SPF', __( 'There is a record. Check that it names your mail provider.', 'snn' ), $spf[0] )
				: array( 'good', 'SPF', __( 'There is a record.', 'snn' ), $spf[0] );
		}
		return $found
			/* translators: %s: mail provider */
			? array( 'good', 'SPF', sprintf( __( '%s may send for your domain.', 'snn' ), $p['name'] ), $spf[0] )
			/* translators: %s: mail provider */
			: array( 'bad', 'SPF', sprintf( __( 'The record does not name %s.', 'snn' ), $p['name'] ), $spf[0], array( $domain, self::with( $spf[0], "include:$need" ) ) );
	}

	/** The same record with one more sender: it goes before the closing "all" or "redirect=". */
	private static function with( $record, $add ) {
		$new = preg_replace( '/\s+([-~?+]?all|redirect=\S+)(?=\s|$)/i', " $add $1", trim( $record ), 1, $n );
		return $n ? $new : trim( $record ) . " $add";
	}

	/** Is $need among the includes, also the ones inside other includes? SPF allows ten look-ups. */
	private static function includes( $record, $need, &$count ) {
		if ( ! preg_match_all( '/(?:include:|redirect=)(\S+)/i', $record, $all ) ) {
			return false;
		}
		foreach ( $all[1] as $name ) {
			if ( strtolower( $name ) === $need ) {
				return true;
			}
		}
		foreach ( $all[1] as $name ) {
			if ( ++$count > 10 ) {
				return false;
			}
			foreach ( (array) self::txt( $name ) as $t ) {
				if ( 0 === stripos( $t, 'v=spf1' ) && self::includes( $t, $need, $count ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function dkim( $domain, array $p ) {
		foreach ( $p['dkim'] ?? array() as $selector ) {
			foreach ( (array) self::txt( "$selector._domainkey.$domain" ) as $t ) {
				if ( preg_match( '/\bp=[A-Za-z0-9+\/]{20}/', str_replace( ' ', '', $t ) ) ) {
					return array( 'good', 'DKIM', __( 'Your mails are signed.', 'snn' ), "$selector._domainkey.$domain" );
				}
			}
		}
		return empty( $p['dkim'] )
			/* translators: %s: mail provider */
			? array( 'info', 'DKIM', sprintf( __( 'Cannot be checked from here for %s, because the name of its key is different for every account. Its dashboard shows if your domain is verified.', 'snn' ), $p['name'] ) )
			/* translators: %s: mail provider */
			: array( 'look', 'DKIM', sprintf( __( 'No key found under the usual names of %s. Open its dashboard and check that your domain is verified there.', 'snn' ), $p['name'] ) );
	}

	private static function dmarc( $domain ) {
		$name = $domain;
		$seen = false;
		// A subdomain without a record of its own uses the one of its domain.
		while ( substr_count( $name, '.' ) >= 1 ) {
			$txt = self::txt( "_dmarc.$name" );
			$seen = $seen || null !== $txt;
			foreach ( (array) $txt as $t ) {
				if ( 0 === stripos( trim( $t ), 'v=DMARC1' ) ) {
					return array( 'good', 'DMARC', preg_match( '/\bp=none/i', $t ) ? __( 'There is a record. It only watches (p=none), which is fine to start with.', 'snn' ) : __( 'There is a record.', 'snn' ), $t );
				}
			}
			$name = substr( strstr( $name, '.' ), 1 );
		}
		return $seen ? array( 'bad', 'DMARC', __( 'Missing. Gmail and Yahoo ask for it.', 'snn' ), '', array( "_dmarc.$domain", 'v=DMARC1; p=none' ) ) : self::quiet_dns( 'DMARC' );
	}
}
