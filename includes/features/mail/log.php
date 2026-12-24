<?php
/**
 * The log: one row per mail in the table {prefix}snn_mail_log. On by default, the last 100 mails.
 *
 * status: sent, failed, waiting (another try is planned), sending (a retry is running), unknown (another plugin or
 * PHP took the mail and said nothing). data: the mail itself as JSON, so it can be shown, retried and sent again.
 * Files are kept only while a mail waits or has failed. Links that log somebody in are taken out of finished mails.
 * With the log off, only waiting mails are stored, and removed when they are done.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Mail_Log {

	const VERSION = '1';
	const TYPE    = 'snn_mail_logs';
	/** The most a waiting mail may weigh with its files. */
	const MAX = 10 * MB_IN_BYTES;

	/** The mail wp_mail() is working on: its arguments, until one of the ends below is reached. */
	private static $open = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'old_type' ) );
		add_action( 'admin_init', array( __CLASS__, 'install' ) );
		add_filter( 'wp_mail', array( __CLASS__, 'begin' ), PHP_INT_MAX );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'succeeded' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'failed' ) );
		add_action( 'shutdown', array( __CLASS__, 'close' ) );
	}

	public static function on() {
		return snn_feature_enabled( 'snn-mail-logs' ) && SNN_Mail_Settings::get( 'log' );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'snn_mail_log';
	}

	/* The table, and the rows of the older log. */

	public static function old_type() {
		if ( self::VERSION !== get_option( 'snn_mail_log_version' ) ) {
			register_post_type( self::TYPE, array( 'public' => false, 'show_ui' => false ) );
		}
	}

	public static function install() {
		if ( self::VERSION === get_option( 'snn_mail_log_version' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created datetime NOT NULL,
			status varchar(10) NOT NULL,
			subject text NOT NULL,
			sender varchar(320) NOT NULL DEFAULT '',
			recipients text NOT NULL,
			provider varchar(80) NOT NULL DEFAULT '',
			error text NOT NULL,
			tries tinyint(3) unsigned NOT NULL DEFAULT 0,
			next_try datetime DEFAULT NULL,
			private tinyint(1) NOT NULL DEFAULT 0,
			data longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status)
		) " . $wpdb->get_charset_collate() );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) ) !== self::table() ) {
			return;
		}
		update_option( 'snn_mail_log_version', self::VERSION );
		$old = get_posts( array( 'post_type' => self::TYPE, 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) );
		foreach ( $old as $i => $post ) {
			if ( $i >= count( $old ) - SNN_Mail_Settings::get( 'keep' ) ) {
				$meta = static fn( $k ) => (string) get_post_meta( $post->ID, $k, true );
				$text = $meta( 'message' );
				self::insert( array(
					'created'    => get_gmt_from_date( $post->post_date ),
					'status'     => 'unknown',
					'subject'    => $meta( 'subject' ),
					'sender'     => $meta( 'from' ),
					'recipients' => $meta( 'to' ),
				), array( 'to' => array( array( $meta( 'to' ), '' ) ), 'subject' => $meta( 'subject' ), 'body' => $text, 'type' => preg_match( '/<[a-z][\s\S]*>/i', $text ) ? 'text/html' : 'text/plain' ), true );
			}
			// The old entries stay where they are: somebody may switch back.
		}
	}

	/* The course of a mail. */

	public static function begin( $args ) {
		self::close();
		if ( is_array( $args ) ) {
			self::$open = $args;
		}
		return $args;
	}

	/** The mail of our own mailer has an end. False when it could not be stored. */
	public static function done( SNN_Mailer $m, $status, $provider, $error = '' ) {
		self::$open = null;
		// A mail of the queue has its row already.
		if ( SNN_Mail_Queue::$quiet ) {
			SNN_Mail_Queue::$result = $provider;
			return true;
		}
		$waiting = 'waiting' === $status;
		if ( ! $waiting && ! self::on() ) {
			return false;
		}
		try {
			$data = self::pack( $m, 'sent' !== $status );
		} catch ( Exception $e ) {
			if ( $waiting ) {
				return false;
			}
			$data = self::pack( $m, false );
		}
		$id = self::insert( array(
			'status'     => $status,
			'subject'    => $m->Subject,
			'sender'     => self::person( array( $m->From, $m->FromName ) ),
			'recipients' => implode( ', ', array_keys( $m->getAllRecipientAddresses() ) ),
			'provider'   => $provider,
			'error'      => $error,
		), $data );
		if ( $id && $waiting ) {
			SNN_Mail_Queue::plan( $id, 0 );
		}
		return (bool) $id;
	}

	/* A mail that went another way: only its arguments are known. */

	public static function succeeded() {
		self::end( 'sent' );
	}

	public static function failed( $error ) {
		if ( self::$open && ! SNN_Mail::$test ) {
			SNN_Mail_Alerts::add( is_wp_error( $error ) ? $error->get_error_message() : '' );
		}
		self::end( 'failed', is_wp_error( $error ) ? $error->get_error_message() : '' );
	}

	public static function close() {
		self::end( 'unknown' );
	}

	private static function end( $status, $error = '' ) {
		$a          = self::$open;
		self::$open = null;
		if ( ! $a || ! self::on() ) {
			return;
		}
		$list = static fn( $v ) => array_values( array_filter( array_map( 'trim', is_array( $v ) ? array_map( 'strval', $v ) : preg_split( '/[\n,]/', (string) $v ) ) ) );
		$head = is_array( $a['headers'] ?? '' ) ? array_map( 'strval', $a['headers'] ) : preg_split( '/\r?\n/', (string) ( $a['headers'] ?? '' ) );
		$from = '';
		$rest = array();
		$html = 'text/html' === apply_filters( 'wp_mail_content_type', 'text/plain' );
		foreach ( array_filter( $head ) as $line ) {
			if ( 0 === stripos( $line, 'from:' ) ) {
				$from = trim( substr( $line, 5 ) );
			}
			$html   = $html || preg_match( '#^content-type:\s*text/html#i', $line );
			$rest[] = array_pad( array_map( 'trim', explode( ':', $line, 2 ) ), 2, '' );
		}
		$files = array();
		foreach ( $list( is_array( $a['attachments'] ?? '' ) ? $a['attachments'] : str_replace( ',', "\n", (string) ( $a['attachments'] ?? '' ) ) ) as $path ) {
			$files[] = array( 'name' => basename( $path ), 'path' => $path );
		}
		self::insert( array(
			'status'     => $status,
			'subject'    => (string) ( $a['subject'] ?? '' ),
			'sender'     => $from,
			'recipients' => implode( ', ', $list( $a['to'] ?? '' ) ),
			'error'      => $error,
		), array( 'from' => $from ? array( $from, '' ) : array( '', '' ), 'to' => array_map( static fn( $t ) => array( $t, '' ), $list( $a['to'] ?? '' ) ), 'subject' => (string) ( $a['subject'] ?? '' ), 'body' => (string) ( $a['message'] ?? '' ), 'type' => $html ? 'text/html' : 'text/plain', 'headers' => $rest, 'files' => $files, 'foreign' => true ) );
	}

	/* A mail as data, and back. */

	private static function person( array $p ) {
		return '' === trim( (string) $p[1] ) ? $p[0] : trim( $p[1] ) . ' <' . $p[0] . '>';
	}

	/** $files: also the content of the files. Throws when that is too much. */
	private static function pack( SNN_Mailer $m, $files ) {
		$data = array(
			'from'    => $m->snn_from,
			'to'      => array_values( $m->getToAddresses() ),
			'cc'      => array_values( $m->getCcAddresses() ),
			'bcc'     => array_values( $m->getBccAddresses() ),
			'reply'   => array_values( $m->getReplyToAddresses() ),
			'subject' => $m->Subject,
			'body'    => $m->Body,
			'alt'     => $m->AltBody,
			'type'    => $m->ContentType,
			'charset' => $m->CharSet,
			'headers' => array_values( $m->getCustomHeaders() ),
			'files'   => array(),
		);
		$size = strlen( $m->Body );
		foreach ( $m->getAttachments() as $a ) {
			$file = array( 'name' => (string) ( '' !== (string) $a[2] ? $a[2] : $a[1] ), 'mime' => (string) $a[4], 'cid' => 'inline' === $a[6] ? (string) $a[7] : '' );
			if ( ! $a[5] ) {
				$file['path'] = $a[0];
			}
			if ( $files ) {
				$content = $a[5] ? $a[0] : (string) file_get_contents( $a[0] );
				$size   += strlen( $content );
				if ( $size > self::MAX ) {
					throw new Exception( 'too large' );
				}
				$file['content'] = base64_encode( $content );
			}
			$data['files'][] = $file;
		}
		return $data;
	}

	/** A mailer filled with a stored mail. $lost gets the names of files that are gone. */
	public static function unpack( array $d, &$lost = array() ) {
		$m    = SNN_Mail::new_mailer();
		$lost = array();
		$m->CharSet     = $d['charset'] ?? 'UTF-8';
		$m->Encoding    = '8bit';
		$m->Subject     = $d['subject'] ?? '';
		$m->Body        = $d['body'] ?? '';
		$m->AltBody     = $d['alt'] ?? '';
		$m->ContentType = $d['type'] ?? 'text/plain';
		foreach ( array( 'to' => 'addAddress', 'cc' => 'addCC', 'bcc' => 'addBCC', 'reply' => 'addReplyTo' ) as $k => $add ) {
			foreach ( $d[ $k ] ?? array() as $p ) {
				try {
					$m->$add( $p[0], $p[1] );
				} catch ( Exception $e ) {
					continue;
				}
			}
		}
		foreach ( $d['headers'] ?? array() as $h ) {
			$m->addCustomHeader( $h[0], $h[1] );
		}
		foreach ( $d['files'] ?? array() as $f ) {
			$content = isset( $f['content'] ) ? base64_decode( $f['content'] ) : ( ! empty( $f['path'] ) && is_readable( $f['path'] ) ? file_get_contents( $f['path'] ) : false );
			if ( false === $content ) {
				$lost[] = $f['name'];
			} elseif ( '' !== ( $f['cid'] ?? '' ) ) {
				$m->addStringEmbeddedImage( $content, $f['cid'], $f['name'], 'base64', $f['mime'] ?? '' );
			} else {
				$m->addStringAttachment( $content, $f['name'], 'base64', $f['mime'] ?? '' );
			}
		}
		$m->isMail();
		$m->From     = $d['from'][0] ?? '';
		$m->FromName = $d['from'][1] ?? '';
		SNN_Mail::prepare( $m );
		return $m;
	}

	/** Links that log somebody in or change an account. The key of a shop order is not one of them. */
	private static function hide_links( $text, &$found = false ) {
		return (string) preg_replace_callback( '~https?://[^\s"\'<>]+~i', static function ( $url ) use ( &$found ) {
			$login = preg_match( '~login|reset|password|passwort|magic|auth|confirm|activate|newuseremail|action=rp~i', $url[0] );
			return preg_replace_callback( '~([?&;](?:amp;|#038;)?(?:' . ( $login ? 'key|token|hash|code|confirm_key|newuseremail|adminhash|reset_key|rp_key' : 'reset_key|rp_key|adminhash|newuseremail|confirm_key|login_token' ) . ')=)(?!wc_order_)[^&\s"\'<>]+~i', static function ( $p ) use ( &$found ) {
				$found = true;
				return $p[1] . '•••';
			}, $url[0] );
		}, $text );
	}

	/* Rows. */

	private static function encode( array $data, $status, &$private ) {
		// The mail is finished: nobody needs its secret links any more.
		foreach ( array( 'body', 'alt' ) as $k ) {
			$clean = self::hide_links( (string) ( $data[ $k ] ?? '' ), $private );
			if ( in_array( $status, array( 'sent', 'failed', 'unknown' ), true ) ) {
				$data[ $k ] = $clean;
			}
		}
		return (string) wp_json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE );
	}

	private static function insert( array $row, array $data, $old = false ) {
		global $wpdb;
		self::install();
		$private = false;
		$row    += array( 'created' => gmdate( 'Y-m-d H:i:s' ), 'provider' => '', 'error' => '' );
		$row['data']       = self::encode( $data, $row['status'], $private );
		$row['private']    = $private ? 1 : 0;
		$row['sender']     = mb_substr( $row['sender'], 0, 320 );
		$row['error']      = mb_substr( $row['error'], 0, 2000 );
		$row['recipients'] = mb_substr( $row['recipients'], 0, 10000 );
		$quiet             = $wpdb->suppress_errors();
		$ok                = $wpdb->insert( self::table(), $row );
		$id                = (int) $wpdb->insert_id;
		$wpdb->suppress_errors( $quiet );
		if ( ! $old ) {
			self::tidy();
		}
		return $ok ? $id : 0;
	}

	/** Changes a row. With $status sent the files go, and with the log off the row too. */
	public static function set( $id, array $row, $data = null ) {
		global $wpdb;
		$status = $row['status'] ?? '';
		if ( in_array( $status, array( 'sent', 'failed' ), true ) && ! self::on() ) {
			$wpdb->delete( self::table(), array( 'id' => $id ) );
			return;
		}
		if ( in_array( $status, array( 'sent', 'failed' ), true ) && is_array( $data ) ) {
			if ( 'sent' === $status ) {
				foreach ( $data['files'] ?? array() as $i => $f ) {
					unset( $data['files'][ $i ]['content'] );
				}
			}
			$private     = false;
			$row['data'] = self::encode( $data, $status, $private );
		}
		if ( isset( $row['error'] ) ) {
			$row['error'] = mb_substr( $row['error'], 0, 2000 );
		}
		$wpdb->update( self::table(), $row, array( 'id' => $id ) );
	}

	public static function row( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		if ( $row ) {
			$row['data'] = (array) json_decode( $row['data'], true );
		}
		return $row;
	}

	/** The newest rows stay. A waiting mail is never removed. */
	public static function tidy() {
		global $wpdb;
		$keep = (int) SNN_Mail_Settings::get( 'keep' );
		$last = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE status NOT IN ('waiting','sending') ORDER BY id DESC LIMIT 1 OFFSET %d", self::table(), $keep ) );
		if ( $last ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id <= %d AND status NOT IN ('waiting','sending')", self::table(), $last ) );
		}
		$days = (int) SNN_Mail_Settings::get( 'days' );
		if ( $days ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE created < %s AND status NOT IN ('waiting','sending')", self::table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		}
	}

	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) );
		wp_clear_scheduled_hook( SNN_Mail_Queue::HOOK, array( (int) $id ) );
	}

	public static function clear() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) );
		wp_unschedule_hook( SNN_Mail_Queue::HOOK );
	}

	/** A page of the log for the screen. */
	public static function page( array $q ) {
		global $wpdb;
		self::install();
		self::tidy();
		$where = '1=1';
		$args  = array( self::table() );
		if ( '' !== (string) ( $q['find'] ?? '' ) ) {
			$like   = '%' . $wpdb->esc_like( $q['find'] ) . '%';
			$where .= ' AND ( subject LIKE %s OR recipients LIKE %s OR sender LIKE %s )';
			array_push( $args, $like, $like, $like );
		}
		$counts = array( 'all' => 0, 'sent' => 0, 'failed' => 0, 'waiting' => 0, 'unknown' => 0 );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) n FROM %i WHERE $where GROUP BY status", $args ) ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$counts['all'] += (int) $c->n;
			$group          = 'sending' === $c->status ? 'waiting' : $c->status;
			if ( isset( $counts[ $group ] ) ) {
				$counts[ $group ] += (int) $c->n;
			}
		}
		$show = (string) ( $q['show'] ?? '' );
		if ( 'waiting' === $show ) {
			$where .= " AND status IN ('waiting','sending')";
		} elseif ( isset( $counts[ $show ] ) && 'all' !== $show ) {
			$where .= ' AND status = %s';
			$args[] = $show;
		} else {
			$show = 'all';
		}
		$size  = 20;
		$pages = max( 1, (int) ceil( $counts[ $show ] / $size ) );
		$page  = max( 1, min( $pages, (int) ( $q['page'] ?? 1 ) ) );
		array_push( $args, $size, ( $page - 1 ) * $size );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, created, status, subject, sender, recipients, provider, error, tries, next_try, private FROM %i WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array( 'rows' => array_map( array( __CLASS__, 'for_screen' ), $rows ), 'counts' => $counts, 'page' => $page, 'pages' => $pages, 'show' => $show );
	}

	public static function for_screen( array $row ) {
		$at          = strtotime( $row['created'] . ' UTC' );
		$row['id']   = (int) $row['id'];
		$row['time'] = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at );
		$row['ago']  = self::ago( $at );
		$row['private'] = (bool) $row['private'];
		$row['tries']   = (int) $row['tries'];
		$row['hint']    = '';
		if ( 'waiting' === $row['status'] ) {
			$left        = strtotime( $row['next_try'] . ' UTC' ) - time();
			/* translators: %d: minutes */
			$row['when'] = $left > 0 ? sprintf( _n( 'Next try in %d minute', 'Next try in %d minutes', (int) ceil( $left / 60 ), 'snn' ), (int) ceil( $left / 60 ) ) : __( 'Next try with the next visit', 'snn' );
		}
		if ( 'failed' === $row['status'] && '' !== $row['error'] ) {
			// The error starts with the name of the provider that said it. The settings may have changed since.
			foreach ( SNN_Mail_Providers::all() as $id => $p ) {
				if ( str_starts_with( $row['error'], $p['name'] . ': ' ) ) {
					$c           = SNN_Mail_Settings::get( 'main' );
					$row['hint'] = SNN_Mail_Providers::hint( $id, $row['error'], $c['provider'] === $id ? $c : array() );
					break;
				}
			}
		}
		unset( $row['created'], $row['next_try'], $row['data'] );
		return $row;
	}

	/** "5 minutes ago" for the last week, then the date. */
	private static function ago( $at ) {
		$gone = time() - $at;
		if ( $gone < MINUTE_IN_SECONDS ) {
			return __( 'Just now', 'snn' );
		}
		/* translators: %s: a time, for example "5 minutes" */
		return $gone < WEEK_IN_SECONDS ? sprintf( __( '%s ago', 'snn' ), human_time_diff( $at ) ) : wp_date( get_option( 'date_format' ), $at );
	}

	/** Does mail work? One line for the top of the screen: state (good, bad, look, info), text, link to the log or not. */
	public static function health() {
		$c = SNN_Mail_Settings::get( 'main' );
		$p = SNN_Mail_Providers::get( $c['provider'] );
		if ( ! $p ) {
			return array( 'info', __( 'Not set up yet. Choose a provider below.', 'snn' ), false );
		}
		if ( ! SNN_Mail_Settings::get( 'enabled' ) ) {
			/* translators: %s: name of a mail provider */
			return array( 'info', sprintf( __( 'Sending with %s is switched off. This server sends the mails itself.', 'snn' ), $p['name'] ), false );
		}
		if ( in_array( 'main', SNN_Mail_Settings::unreadable(), true ) ) {
			return array( 'bad', __( 'Not working. The saved key can no longer be read, enter it again.', 'snn' ), false );
		}
		global $wpdb;
		self::install();
		// A mail without a provider went out before this was set up.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT created, status, provider FROM %i WHERE status IN ('failed','waiting','sending') OR ( status = 'sent' AND provider <> '' ) ORDER BY id DESC LIMIT 1", self::table() ) );
		if ( ! $row ) {
			/* translators: %s: name of a mail provider */
			return array( 'info', sprintf( __( 'Set up with %s. No mail sent yet: send a test email to see if it works.', 'snn' ), $p['name'] ), false );
		}
		$ago = self::ago( strtotime( $row->created . ' UTC' ) );
		$ago = mb_strtolower( mb_substr( $ago, 0, 1 ) ) . mb_substr( $ago, 1 );
		$log = snn_feature_enabled( 'snn-mail-logs' );
		if ( 'sent' === $row->status ) {
			/* translators: 1: a time, for example "5 minutes ago", 2: name of a mail provider */
			return array( 'good', sprintf( __( 'Working. Last mail sent %1$s with %2$s.', 'snn' ), $ago, $row->provider ), $log );
		}
		return 'failed' === $row->status
			/* translators: %s: a time, for example "5 minutes ago" */
			? array( 'bad', sprintf( __( 'The last mail could not be sent (%s).', 'snn' ), $ago ), $log )
			: array( 'look', __( 'The provider did not answer. The last mail waits for another try.', 'snn' ), $log );
	}

	/** One mail opened on the screen. */
	public static function view( $id ) {
		$row = self::row( $id );
		if ( ! $row ) {
			return null;
		}
		$d    = $row['data'];
		$html = 'text/html' === ( $d['type'] ?? '' ) || '' !== (string) ( $d['alt'] ?? '' );
		$line = static fn( $k ) => implode( ', ', array_map( array( __CLASS__, 'person' ), $d[ $k ] ?? array() ) );
		return self::for_screen( $row ) + array(
			'html'    => $html,
			'body'    => self::hide_links( (string) ( $d['body'] ?? '' ) ),
			'to'      => $line( 'to' ),
			'cc'      => $line( 'cc' ),
			'bcc'     => $line( 'bcc' ),
			'reply'   => $line( 'reply' ),
			'headers' => array_map( static fn( $h ) => $h[0] . ': ' . $h[1], $d['headers'] ?? array() ),
			'files'   => array_map( static fn( $f ) => array( 'name' => $f['name'], 'there' => isset( $f['content'] ) || ( ! empty( $f['path'] ) && is_readable( $f['path'] ) ) ), $d['files'] ?? array() ),
		);
	}
}
