<?php
/**
 * Who can send the mail. kind api: api.php talks to the provider over https. kind smtp: a mail server with its address
 * already filled in, the user enters the login only. A new SMTP provider is one entry here.
 *
 * needs = what the user has to have at hand. No provider is recommended over another (owner).
 * Fields: secret = encrypted and never sent to the browser. user = a fixed user name. spf = what the domain's SPF
 * record needs, dkim = the usual names of its key (domain.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Providers {

	public static function get( $id ) {
		return self::all()[ $id ] ?? null;
	}

	public static function all() {
		static $all = null, $locale = '';
		if ( null !== $all && determine_locale() === $locale ) {
			return $all;
		}
		$locale = determine_locale();
		$key    = array( 'label' => __( 'API key', 'snn' ), 'secret' => true );
		$all    = array(
			'microsoft' => array(
				'needs'  => __( 'App ID and secret', 'snn' ),
				'name'   => 'Microsoft 365',
				'kind'   => 'api',
				'link'   => 'https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade',
				'mailbox' => true,
				'fields' => array(
					'tenant' => array( 'label' => __( 'Directory (tenant) ID', 'snn' ) ),
					'client' => array( 'label' => __( 'Application (client) ID', 'snn' ) ),
					'secret' => array( 'label' => __( 'Client secret (the value, not the ID)', 'snn' ), 'secret' => true ),
				),
				'guide'  => array(
					__( 'In Microsoft Entra, open App registrations and make a new app for this website. Copy its two IDs.', 'snn' ),
					__( 'API permissions: add Microsoft Graph, Application permissions, Mail.Send. Then press Grant admin consent.', 'snn' ),
					__( 'Certificates & secrets: make a client secret and copy its value. Note the day it ends.', 'snn' ),
					__( 'Important: this permission can send as every mailbox of the company. Ask the admin to limit the app to the mailbox below (Exchange: RBAC for Applications).', 'snn' ),
				),
				'note'   => __( 'For company accounts (Microsoft 365). Private outlook.com addresses cannot use it.', 'snn' ),
				'spf'    => 'spf.protection.outlook.com',
				'dkim'   => array( 'selector1', 'selector2' ),
			),
			'ses'       => array(
				'needs'  => __( 'Two keys', 'snn' ),
				'name'   => 'Amazon SES',
				'kind'   => 'api',
				'link'   => 'https://console.aws.amazon.com/ses/',
				'fields' => array(
					'access' => array( 'label' => __( 'Access key ID', 'snn' ) ),
					'secret' => array( 'label' => __( 'Secret access key', 'snn' ), 'secret' => true ),
					'region' => array( 'label' => __( 'Region', 'snn' ), 'default' => 'eu-central-1', 'options' => self::regions() ),
				),
				'guide'  => array(
					__( 'In Amazon SES, verify your domain and ask for production access. Before that, SES sends to verified addresses only.', 'snn' ),
					__( 'In IAM, make a user that may do ses:SendEmail and ses:SendRawEmail, and nothing else.', 'snn' ),
					__( 'Make an access key for this user. Choose the region where the domain is verified.', 'snn' ),
				),
			),
			'brevo'     => array(
				'needs'  => __( 'Paste a key', 'snn' ),
				'name'   => 'Brevo',
				'kind'   => 'api',
				'link'   => 'https://app.brevo.com/settings/keys/api',
				'fields' => array( 'key' => $key ),
				'guide'  => array(
					__( 'In Brevo, add your domain under Senders & Domains and follow the steps there.', 'snn' ),
					__( 'Under SMTP & API, make an API key (it starts with xkeysib-), not an SMTP key.', 'snn' ),
					__( 'If Brevo blocks unknown IP addresses, allow the address of this server under Security.', 'snn' ),
				),
				'dkim'   => array( 'brevo1', 'brevo2', 'mail' ),
			),
			'sendgrid'  => array(
				'needs'  => __( 'Paste a key', 'snn' ),
				'name'   => 'SendGrid',
				'kind'   => 'api',
				'link'   => 'https://app.sendgrid.com/settings/api_keys',
				'fields' => array(
					'key'    => $key,
					'region' => array( 'label' => __( 'Region', 'snn' ), 'default' => 'global', 'options' => array( 'global' => __( 'Global', 'snn' ), 'eu' => __( 'EU (only for EU accounts)', 'snn' ) ) ),
				),
				'guide'  => array(
					__( 'In SendGrid, authenticate your domain under Sender Authentication.', 'snn' ),
					__( 'Under API Keys, make a key with restricted access: Mail Send only.', 'snn' ),
					__( 'Copy it now. SendGrid shows it once.', 'snn' ),
				),
				'dkim'   => array( 's1', 's2' ),
			),
			'mailgun'   => array(
				'needs'  => __( 'Paste a key', 'snn' ),
				'name'   => 'Mailgun',
				'kind'   => 'api',
				'link'   => 'https://app.mailgun.com/mg/sending/domains',
				'fields' => array(
					'key'    => $key,
					'domain' => array( 'label' => __( 'Sending domain, as Mailgun shows it', 'snn' ), 'placeholder' => 'mg.example.com' ),
					'region' => array( 'label' => __( 'Region', 'snn' ), 'default' => 'us', 'options' => array( 'us' => 'US', 'eu' => 'EU' ) ),
				),
				'guide'  => array(
					__( 'In Mailgun, add your domain and wait until it is verified.', 'snn' ),
					__( 'Open the domain and make a sending key.', 'snn' ),
					__( 'Choose the region you see next to the domain.', 'snn' ),
				),
				'dkim'   => array( 'smtp', 'mta', 'k1', 'pic', 'email' ),
			),
			'gmail'     => self::smtp( 'Gmail', 'smtp.gmail.com', 'https://myaccount.google.com/apppasswords', array(
				__( 'Turn on 2-Step Verification in your Google account.', 'snn' ),
				__( 'Make an app password. Your normal password does not work here.', 'snn' ),
				__( 'The user name is your full Gmail address.', 'snn' ),
			), array( 'needs' => __( 'App password', 'snn' ), 'pass' => __( 'App password (16 letters)', 'snn' ), 'spf' => '_spf.google.com', 'dkim' => array( 'google' ) ) ),
			'resend'    => self::smtp( 'Resend', 'smtp.resend.com', 'https://resend.com/api-keys', array(
				__( 'Add your domain under Domains.', 'snn' ),
				__( 'Make an API key with sending access and paste it here.', 'snn' ),
			), array( 'user' => 'resend', 'pass' => $key['label'], 'dkim' => array( 'resend' ) ) ),
			'postmark'  => self::smtp( 'Postmark', 'smtp.postmarkapp.com', 'https://account.postmarkapp.com/servers', array(
				__( 'Verify your domain under Sender Signatures.', 'snn' ),
				__( 'Open your server, API Tokens, and copy the server token.', 'snn' ),
			), array( 'user' => '=pass', 'pass' => __( 'Server API token', 'snn' ) ) ),
			'strato'    => self::smtp( 'STRATO', 'smtp.strato.de', 'https://www.strato.de/apps/CustomerService', array( __( 'Use the address and the password of the mailbox.', 'snn' ) ), array( 'port' => 465, 'enc' => 'ssl' ) ),
			'hetzner'   => self::smtp( 'Hetzner', 'mail.your-server.de', 'https://konsoleh.hetzner.com', array( __( 'Use the address and the password of the mailbox.', 'snn' ) ) ),
			'hostinger' => self::smtp( 'Hostinger', 'smtp.hostinger.com', 'https://hpanel.hostinger.com/emails', array( __( 'Use the address and the password of the mailbox.', 'snn' ) ), array( 'port' => 465, 'enc' => 'ssl' ) ),
			'gmx'       => self::smtp( 'GMX', 'mail.gmx.net', 'https://www.gmx.net', array( __( 'In GMX, open Email, Settings, POP3/IMAP and allow access from other programs.', 'snn' ) ) ),
			'icloud'    => self::smtp( 'iCloud', 'smtp.mail.me.com', 'https://account.apple.com/account/manage', array( __( 'Make an app-specific password in your Apple account.', 'snn' ) ), array( 'needs' => __( 'App password', 'snn' ), 'pass' => __( 'App-specific password', 'snn' ), 'spf' => 'icloud.com', 'dkim' => array( 'sig1' ) ) ),
			'zoho'      => self::smtp( 'Zoho Mail', array( 'smtp.zoho.eu' => 'zoho.eu', 'smtp.zoho.com' => 'zoho.com', 'smtp.zoho.in' => 'zoho.in' ), 'https://accounts.zoho.eu/home#security/app_password', array( __( 'With two-factor login, make an app password under Security.', 'snn' ) ), array( 'port' => 465, 'enc' => 'ssl' ) ),
			'zeptomail' => self::smtp( 'ZeptoMail', array( 'smtp.zeptomail.eu' => 'zeptomail.eu', 'smtp.zeptomail.com' => 'zeptomail.com' ), 'https://zeptomail.zoho.eu', array( __( 'Open your Mail Agent, SMTP, and copy the password.', 'snn' ) ), array( 'user' => 'emailapikey', 'pass' => __( 'Password (send mail token)', 'snn' ) ) ),
			'mailjet'   => self::smtp( 'Mailjet', 'in-v3.mailjet.com', 'https://app.mailjet.com/account/apikeys', array( __( 'Copy the API key and the secret key from Account settings.', 'snn' ) ), array( 'needs' => __( 'Two keys', 'snn' ), 'user_label' => $key['label'], 'pass' => __( 'Secret key', 'snn' ), 'dkim' => array( 'mailjet' ) ) ),
			'smtp2go'   => self::smtp( 'SMTP2GO', 'mail.smtp2go.com', 'https://app.smtp2go.com/sending/smtp_users', array( __( 'Make an SMTP user under Sending, SMTP Users.', 'snn' ) ), array( 'needs' => __( 'User name and password', 'snn' ), 'port' => 2525 ) ),
			'mailersend' => self::smtp( 'MailerSend', 'smtp.mailersend.net', 'https://app.mailersend.com/domains', array( __( 'Open your domain, SMTP, and make a user.', 'snn' ) ), array( 'needs' => __( 'User name and password', 'snn' ), 'dkim' => array( 'mlsend2', 'mlsend' ) ) ),
			'emailit'   => self::smtp( 'Emailit', 'smtp.emailit.com', 'https://app.emailit.com', array( __( 'Make a credential of the type SMTP and paste its key here.', 'snn' ) ), array( 'user' => 'emailit', 'pass' => $key['label'] ) ),
			'elastic'   => self::smtp( 'Elastic Email', 'smtp.elasticemail.com', 'https://app.elasticemail.com/marketing/settings/new/manage-smtp', array( __( 'Make SMTP credentials under Settings, Manage SMTP.', 'snn' ) ), array( 'needs' => __( 'User name and password', 'snn' ), 'port' => 2525 ) ),
			'mailtrap'  => self::smtp( 'Mailtrap', 'live.smtp.mailtrap.io', 'https://mailtrap.io/sending/domains', array( __( 'Open your sending domain, Integration, Transactional stream, and copy the password.', 'snn' ) ), array( 'user' => 'api', 'pass' => __( 'Password (API token)', 'snn' ) ) ),
			'smtp'      => array(
				'needs'  => __( 'Your own server', 'snn' ),
				'name'   => __( 'Other SMTP', 'snn' ),
				'kind'   => 'smtp',
				'link'   => '',
				'fields' => array(
					'host' => array( 'label' => __( 'Mail server', 'snn' ), 'placeholder' => 'mail.example.com' ),
					'enc'  => array( 'label' => __( 'Encryption', 'snn' ), 'default' => 'tls', 'options' => array( 'tls' => 'TLS (587)', 'ssl' => 'SSL (465)', 'auto' => __( 'Automatic', 'snn' ), 'none' => __( 'None', 'snn' ) ) ),
					'port' => array( 'label' => __( 'Port', 'snn' ), 'default' => '587' ),
					'user' => array( 'label' => __( 'User name', 'snn' ), 'optional' => true ),
					'pass' => array( 'label' => __( 'Password or API key', 'snn' ), 'secret' => true, 'optional' => true ),
				),
				'guide'  => array( __( 'You find these in the help pages of your host. The user name is often the full email address. Leave both empty for a server without a login.', 'snn' ) ),
			),
		);
		return $all;
	}

	/** Fills in what all ready SMTP settings share. $host with several addresses becomes a choice. */
	private static function smtp( $name, $host, $link, array $guide, array $more = array() ) {
		$fields = array();
		if ( is_array( $host ) ) {
			$fields['host'] = array( 'label' => __( 'Your account is at', 'snn' ), 'default' => array_key_first( $host ), 'options' => $host );
		}
		if ( ! isset( $more['user'] ) ) {
			$fields['user'] = array( 'label' => $more['user_label'] ?? __( 'User name', 'snn' ) );
		}
		$fields['pass'] = array( 'label' => $more['pass'] ?? __( 'Password', 'snn' ), 'secret' => true );
		return array(
			'name'   => $name,
			'kind'   => 'smtp',
			'needs'  => $more['needs'] ?? ( isset( $more['user'] ) ? __( 'Paste a key', 'snn' ) : __( 'Email and password', 'snn' ) ),
			'link'   => $link,
			'host'   => is_array( $host ) ? array_key_first( $host ) : $host,
			'port'   => $more['port'] ?? 587,
			'enc'    => $more['enc'] ?? 'tls',
			'user'   => $more['user'] ?? '',
			'fields' => $fields,
			'guide'  => $guide,
			'spf'    => $more['spf'] ?? '',
			'dkim'   => $more['dkim'] ?? array(),
		);
	}

	private static function regions() {
		$ids = array( 'eu-central-1' => 'Frankfurt', 'eu-central-2' => 'Zurich', 'eu-west-1' => 'Ireland', 'eu-west-2' => 'London', 'eu-west-3' => 'Paris', 'eu-north-1' => 'Stockholm', 'eu-south-1' => 'Milan', 'us-east-1' => 'N. Virginia', 'us-east-2' => 'Ohio', 'us-west-1' => 'N. California', 'us-west-2' => 'Oregon', 'ca-central-1' => 'Canada', 'sa-east-1' => 'São Paulo', 'ap-south-1' => 'Mumbai', 'ap-southeast-1' => 'Singapore', 'ap-southeast-2' => 'Sydney', 'ap-southeast-3' => 'Jakarta', 'ap-northeast-1' => 'Tokyo', 'ap-northeast-2' => 'Seoul', 'ap-northeast-3' => 'Osaka', 'me-south-1' => 'Bahrain', 'il-central-1' => 'Tel Aviv', 'af-south-1' => 'Cape Town' );
		foreach ( $ids as $id => $place ) {
			$ids[ $id ] = "$place ($id)";
		}
		return $ids;
	}

	/** What to do about an error, in plain words, or ''. */
	public static function hint( $provider, $error, array $connection = array() ) {
		$e    = strtolower( $error );
		$host = strtolower( (string) ( $connection['f']['host'] ?? '' ) );
		$auth = str_contains( $e, 'authenticate' ) || str_contains( $e, strtolower( __( 'SMTP Error: Could not authenticate.' ) ) ) || str_contains( $e, '535' ) || str_contains( $e, '401' );
		if ( preg_match( '/office365\.com|outlook\.com/', $host ) && ( $auth || str_contains( $e, '5.7.' ) ) ) {
			return __( 'Microsoft is ending password logins for SMTP. Choose Microsoft 365 as the provider instead.', 'snn' );
		}
		if ( 'gmail' === $provider && $auth ) {
			return __( 'Gmail needs an app password, not your normal password.', 'snn' );
		}
		if ( 'microsoft' === $provider ) {
			if ( str_contains( $e, 'aadsts7000215' ) || str_contains( $e, 'aadsts7000222' ) ) {
				return __( 'The client secret is wrong or has ended. Make a new one and copy its value, not its ID.', 'snn' );
			}
			if ( str_contains( $e, 'aadsts700016' ) || str_contains( $e, 'aadsts90002' ) || str_contains( $e, 'aadsts900023' ) ) {
				return __( 'Compare both IDs with the overview page of your app.', 'snn' );
			}
			if ( str_contains( $e, '403' ) || str_contains( $e, 'accessdenied' ) ) {
				return __( 'Add the Application permission Mail.Send (not Delegated) and press Grant admin consent. If the app is limited to some mailboxes, this one must be among them.', 'snn' );
			}
			if ( str_contains( $e, '404' ) ) {
				return __( 'The sender address must be a mailbox of this Microsoft 365 account.', 'snn' );
			}
		}
		if ( 'ses' === $provider && str_contains( $e, 'not verified' ) ) {
			return __( 'Verify your domain in this region. A new SES account sends to verified addresses only, until Amazon gives production access.', 'snn' );
		}
		if ( 'ses' === $provider && ( str_contains( $e, 'signature' ) || str_contains( $e, 'security token' ) ) ) {
			return __( 'The access key or the secret key is wrong. An SMTP password of SES does not work here.', 'snn' );
		}
		if ( 'brevo' === $provider && str_contains( $e, 'ip address' ) ) {
			return __( 'Allow the IP address of this server in Brevo, under Security, Authorised IPs.', 'snn' );
		}
		if ( 'sendgrid' === $provider && str_contains( $e, 'verified sender' ) ) {
			return __( 'The sender address must belong to a domain you authenticated in SendGrid.', 'snn' );
		}
		if ( 'mailgun' === $provider && ( str_contains( $e, '404' ) || str_contains( $e, '401' ) ) ) {
			return __( 'Check the key, the domain and the region (US or EU). A domain in the EU is not found in the US.', 'snn' );
		}
		if ( str_contains( $e, 'certificate' ) || str_contains( $e, 'enable_crypto' ) ) {
			return __( 'The certificate of the mail server does not fit its name. Ask your host for the right server name.', 'snn' );
		}
		if ( $auth ) {
			return 'api' === ( self::get( $provider )['kind'] ?? '' ) ? __( 'The provider refused the key. Copy it again, or make a new one.', 'snn' ) : __( 'The provider refused the login. Check the user name and the password or key.', 'snn' );
		}
		if ( str_contains( $e, strtolower( __( 'SMTP Error: Could not connect to SMTP host.' ) ) ) || str_contains( $e, 'could not connect' ) || str_contains( $e, 'timed out' ) || str_contains( $e, 'failed to connect' ) ) {
			return 'smtp' === ( self::get( $provider )['kind'] ?? '' )
				? __( 'No connection to the mail server. Check its name and port. Many hosts block mail ports: a provider marked API works there.', 'snn' )
				: __( 'This server could not reach the provider. Ask your host if outgoing connections are blocked.', 'snn' );
		}
		return '';
	}
}
