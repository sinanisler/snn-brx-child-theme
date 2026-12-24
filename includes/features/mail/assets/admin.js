/**
 * SNN Settings → SMTP Mail (connection, domain check, template) and SNN Settings → Mail Logs.
 * The tab bar is drawn by admin.php. Data: window.snnMail. Routes: snn/v1/mail and snn/v1/mail-log (rest.php).
 */
( function ( wp ) {
	const { createElement: h, Fragment, useState, useEffect, useRef } = wp.element;
	const { __, sprintf } = wp.i18n;
	const start = window.snnMail || {};
	const post = ( path, data ) => wp.apiFetch( { path: '/snn/v1/' + path, method: 'POST', data } );
	let uid = 0;
	const useId = () => useState( () => 'snn-mail-' + ++uid )[ 0 ];

	const Card = ( { title, text, children, ...rest } ) => h( 'section', { className: 'snn-seo-card', ...rest }, title && h( 'h2', null, title ), text && h( 'p', null, text ), children );
	const Button = ( { primary, link, danger, ...p } ) => h( 'button', { type: 'button', className: ( link ? 'button-link' : 'button' ) + ( primary ? ' button-primary' : '' ) + ( danger ? ' button-link-delete' : '' ), ...p } );
	const Message = ( { kind, children, onClose } ) => h( 'div', { className: 'snn-seo-message is-' + kind, role: kind === 'error' ? 'alert' : 'status' }, h( 'span', null, children ), onClose && h( Button, { link: true, onClick: onClose }, __( 'Close', 'snn' ) ) );
	const Toggle = ( { on, onChange, label, note } ) => h( 'label', { className: 'snn-seo-switch' },
		h( 'input', { type: 'checkbox', className: 'snn-seo-toggle', checked: !! on, onChange: ( e ) => onChange( e.target.checked ) } ),
		h( 'span', null, h( 'b', null, label ), note && h( 'em', null, note ) ) );

	function Field( { label, value, onChange, note, options, type = 'text', ...rest } ) {
		const id = useId();
		const common = { id, value: value === undefined || value === null ? '' : value, onChange: ( e ) => onChange( e.target.value ), ...rest };
		return h( 'div', { className: 'snn-seo-field' }, h( 'label', { htmlFor: id }, label ),
			options ? h( 'select', common, options.map( ( o ) => h( 'option', { key: o[ 0 ], value: o[ 0 ] }, o[ 1 ] ) ) ) : h( 'input', { type, ...common } ),
			note && h( 'small', null, note ) );
	}

	/** A password or key. The stored one never comes to the browser: there is only a mark that it exists. */
	function Secret( { label, value, has, onChange } ) {
		const id = useId();
		const [ open, setOpen ] = useState( ! has || has === 'unreadable' );
		const [ show, setShow ] = useState( false );
		useEffect( () => { setOpen( ! has || has === 'unreadable' ); }, [ has ] );
		if ( has === 'constant' ) {
			return h( 'div', { className: 'snn-seo-field' }, h( 'span', { className: 'snn-seo-label' }, label ), h( 'small', null, __( 'Set in wp-config.php.', 'snn' ) ) );
		}
		if ( ! open ) {
			return h( 'div', { className: 'snn-seo-field' }, h( 'span', { className: 'snn-seo-label' }, label ),
				h( 'div', { className: 'snn-mail-secret' }, h( 'code', null, has ), h( Button, { onClick: () => setOpen( true ), 'aria-label': sprintf( __( 'Change: %s', 'snn' ), label ) }, __( 'Change', 'snn' ) ) ),
				h( 'small', null, __( 'Saved encrypted.', 'snn' ) ) );
		}
		return h( 'div', { className: 'snn-seo-field' }, h( 'label', { htmlFor: id }, label ),
			h( 'div', { className: 'snn-mail-secret' },
				h( 'input', { id, type: show ? 'text' : 'password', value: value || '', autoComplete: 'new-password', spellCheck: false, onChange: ( e ) => onChange( e.target.value ) } ),
				h( Button, { onClick: () => setShow( ! show ), 'aria-pressed': show }, show ? __( 'Hide', 'snn' ) : __( 'Show', 'snn' ) ) ),
			has === 'unreadable' ? h( 'small', { className: 'is-wrong' }, __( 'The saved one can no longer be read, because the security keys of the site changed. Enter it again.', 'snn' ) )
				: has && h( 'small', null, __( 'Leave it empty to keep the saved one.', 'snn' ) ) );
	}

	/* Connection */

	const FIRST = [ 'microsoft', 'ses', 'brevo', 'sendgrid', 'mailgun', 'gmail', 'resend', 'postmark' ];
	const PORTS = { tls: '587', ssl: '465', none: '25' };
	const byId = ( id ) => start.providers.find( ( p ) => p.id === id );

	/** Another provider: its fields start empty, the sender stays. What was typed before comes back. */
	function switchTo( conn, id, drafts, from ) {
		drafts[ conn.provider ] = { f: conn.f, has: conn.has };
		const p = byId( id );
		const back = drafts[ id ] || { f: Object.fromEntries( ( p ? p.fields : [] ).map( ( f ) => [ f.id, f.default || '' ] ) ), has: {} };
		return { ...conn, provider: id, ...back, from_email: conn.from_email || from || start.me };
	}

	function Tiles( { value, onPick } ) {
		const [ more, setMore ] = useState( false );
		const tile = ( p ) => h( 'button', { key: p.id, type: 'button', className: 'snn-mail-tile', 'aria-pressed': value === p.id, onClick: () => onPick( p.id ) }, h( 'b', null, p.name ), h( 'span', null, p.id === 'smtp' ? p.needs : p.kind.toUpperCase() + ' · ' + p.needs ) );
		const rest = start.providers.filter( ( p ) => ! FIRST.includes( p.id ) && p.id !== 'smtp' );
		const picked = rest.find( ( p ) => p.id === value );
		return h( 'div', { className: 'snn-mail-tiles', role: 'group', 'aria-label': __( 'Provider', 'snn' ) },
			FIRST.map( ( id ) => tile( byId( id ) ) ),
			more ? rest.map( tile ) : picked && tile( picked ),
			! more && h( 'button', { type: 'button', className: 'snn-mail-tile', 'aria-expanded': false, onClick: () => setMore( true ) }, h( 'b', null, __( 'More providers', 'snn' ) ), h( 'span', null, sprintf( __( '%d others', 'snn' ), rest.length - ( picked ? 1 : 0 ) ) ) ),
			tile( byId( 'smtp' ) ) );
	}

	function Connection( { conn, set } ) {
		const p = byId( conn.provider );
		if ( ! p ) {
			return null;
		}
		const put = ( k, v ) => {
			const f = { ...conn.f, [ k ]: v };
			// The port follows the encryption, but only when it was a usual one.
			if ( k === 'enc' && ( ! f.port || Object.values( PORTS ).includes( String( f.port ) ) ) ) {
				f.port = PORTS[ v ] || f.port;
			}
			set( { ...conn, f } );
		};
		const old = /office365\.com|outlook\.com/i.test( conn.f.host || '' );
		return h( 'div', { className: 'snn-mail-form' },
			h( 'div', null,
				old && h( Message, { kind: 'error' }, __( 'Microsoft is ending password logins for SMTP at the end of December 2026. Choose Microsoft 365 above instead.', 'snn' ) ),
				p.fields.map( ( f ) => f.secret
					? h( Secret, { key: p.id + f.id, label: f.label, value: conn.f[ f.id ], has: ( conn.has || {} )[ f.id ], onChange: ( v ) => put( f.id, v ) } )
					: h( Field, { key: p.id + f.id, label: f.label + ( f.optional ? ' ' + __( '(optional)', 'snn' ) : '' ), value: conn.f[ f.id ], options: f.options, placeholder: f.placeholder, onChange: ( v ) => put( f.id, v ), autoComplete: 'off', spellCheck: false, inputMode: f.id === 'port' ? 'numeric' : undefined } ) ),
				h( 'div', { className: 'snn-seo-two' },
					h( Field, { label: p.mailbox ? __( 'Sender mailbox', 'snn' ) : __( 'From address', 'snn' ), type: 'email', value: conn.from_email, onChange: ( v ) => set( { ...conn, from_email: v } ), placeholder: 'info@example.com' } ),
					h( Field, { label: __( 'From name', 'snn' ), value: conn.from_name, onChange: ( v ) => set( { ...conn, from_name: v } ), placeholder: start.site } ) ),
				h( 'details', null, h( 'summary', null, __( 'More about the sender', 'snn' ) ),
					! p.mailbox && h( Toggle, { on: conn.force_email, onChange: ( v ) => set( { ...conn, force_email: v } ), label: __( 'Always use this From address', 'snn' ), note: __( 'Recommended. Most providers refuse other addresses. Forms can still set the reply address.', 'snn' ) } ),
					h( Toggle, { on: conn.force_name, onChange: ( v ) => set( { ...conn, force_name: v } ), label: __( 'Always use this From name', 'snn' ), note: __( 'Off: forms and the shop keep the name they set.', 'snn' ) } ),
					h( Field, { label: __( 'Reply address (optional)', 'snn' ), type: 'email', value: conn.reply_to, onChange: ( v ) => set( { ...conn, reply_to: v } ), note: __( 'Used when a mail does not bring one.', 'snn' ) } ) ) ),
			h( 'aside', { className: 'snn-mail-guide' }, h( 'h3', null, sprintf( __( 'How to set up %s', 'snn' ), p.name ) ),
				h( 'ol', null, p.guide.map( ( g, i ) => h( 'li', { key: i }, g ) ) ),
				h( 'p', null, p.kind === 'api' ? __( 'API: works on every host.', 'snn' ) : __( 'SMTP: your host must allow outgoing mail ports. If the test cannot connect, take a provider marked API.', 'snn' ) ),
				p.note && h( 'p', null, p.note ),
				p.server && h( 'p', { className: 'snn-seo-soft' }, sprintf( __( 'Server: %s, already filled in.', 'snn' ), p.fields.some( ( f ) => f.id === 'host' ) ? ( conn.f.host || '' ) + ':' + p.server.split( ':' )[ 1 ] : p.server ) ),
				p.link && h( 'p', null, h( 'a', { href: p.link, target: '_blank', rel: 'noopener' }, sprintf( __( 'Open %s', 'snn' ), p.name ), ' ↗' ) ) ) );
	}

	const LOGS = 'admin.php?page=snn-mail-logs';
	const Health = ( { line } ) => h( 'p', { className: 'snn-mail-health is-' + line[ 0 ], role: 'status' }, h( 'i', { 'aria-hidden': true } ), h( 'span', null, line[ 1 ], line[ 2 ] && h( Fragment, null, ' ', h( 'a', { href: LOGS }, __( 'Open Mail Logs', 'snn' ) ) ) ) );

	function Steps( { steps } ) {
		const [ copied, setCopied ] = useState( false );
		const text = steps.join( '\n' );
		return h( 'details', null, h( 'summary', null, __( 'Every step', 'snn' ) ), h( 'pre', null, text ),
			h( 'p', null, h( Button, { onClick: () => navigator.clipboard.writeText( text ).then( () => { setCopied( true ); setTimeout( () => setCopied( false ), 2000 ); } ) }, copied ? __( 'Copied', 'snn' ) : __( 'Copy', 'snn' ) ) ) );
	}

	function ConnectionPage() {
		const plain = ( s ) => ( { ...s, webhook: undefined } );
		const [ saved, setSaved ] = useState( plain( start.settings ) );
		const [ s, setS ] = useState( saved );
		const [ hook, setHook ] = useState( null );
		const [ hasHook, setHasHook ] = useState( start.settings.webhook );
		const [ note, setNote ] = useState( null );
		const [ busy, setBusy ] = useState( '' );
		const [ to, setTo ] = useState( start.me );
		const [ slot, setSlot ] = useState( 'main' );
		const [ test, setTest ] = useState( null );
		const [ health, setHealth ] = useState( start.health );
		const drafts = useRef( { main: {}, backup: {} } );
		const top = useRef();
		const dirty = JSON.stringify( s ) !== JSON.stringify( saved ) || hook !== null;
		useEffect( () => {
			const ask = ( e ) => { if ( dirty ) { e.preventDefault(); } };
			window.addEventListener( 'beforeunload', ask );
			return () => window.removeEventListener( 'beforeunload', ask );
		}, [ dirty ] );
		const setConn = ( k ) => ( c ) => setS( { ...s, [ k ]: c } );
		const fail = ( e ) => { setNote( [ 'error', e.message ] ); top.current.scrollIntoView( { block: 'start', behavior: 'smooth' } ); };
		const save = () => {
			setBusy( 'save' );
			setNote( null );
			return post( 'mail', { do: 'save', settings: { enabled: s.enabled, retry: s.retry, main: s.main, backup: s.backup, ...( hook !== null ? { webhook: hook } : {} ) } } ).then( ( d ) => {
				const next = plain( d.settings );
				drafts.current = { main: {}, backup: {} };
				setSaved( next ); setS( next ); setHook( null ); setHasHook( d.settings.webhook ); setHealth( d.health );
				setNote( [ 'good', __( 'Saved.', 'snn' ) ] );
				return true;
			}, ( e ) => { fail( e ); return false; } ).finally( () => setBusy( '' ) );
		};
		const run = () => {
			setTest( null );
			( dirty ? save() : Promise.resolve( true ) ).then( ( ok ) => {
				if ( ok ) {
					setBusy( 'test' );
					post( 'mail', { do: 'test', to, slot } ).then( ( d ) => { setTest( d ); setHealth( d.health ); }, ( e ) => setTest( { ok: false, error: e.message, steps: [] } ) ).finally( () => setBusy( '' ) );
				}
			} );
		};
		const pick = ( k ) => ( id ) => {
			const c = switchTo( s[ k ], id, drafts.current[ k ], s.main.from_email );
			setS( { ...s, [ k ]: c, enabled: k === 'main' && ! s.main.provider ? true : s.enabled } );
		};
		const ready = !! s.main.provider;
		return h( 'div', { ref: top },
			h( Health, { line: health } ),
			start.other && h( Message, { kind: 'error' }, sprintf( __( '%s is active too. Only one of them should send your mail: turn that plugin off, or turn sending off here.', 'snn' ), start.other ) ),
			note && h( Message, { kind: note[ 0 ], onClose: () => setNote( null ) }, note[ 1 ] ),
			h( Card, { title: __( 'Send email with', 'snn' ), text: __( 'Without a provider this server sends the mail itself, and it often lands in spam.', 'snn' ) },
				h( Tiles, { value: s.main.provider, onPick: pick( 'main' ) } ),
				ready && h( Toggle, { on: s.enabled, onChange: ( v ) => setS( { ...s, enabled: v } ), label: sprintf( __( 'Send all email of this website with %s', 'snn' ), byId( s.main.provider ).name ) } ) ),
			ready && h( Card, { title: byId( s.main.provider ).name }, h( Connection, { conn: s.main, set: setConn( 'main' ) } ) ),
			ready && h( Card, { title: __( 'Send a test email', 'snn' ), text: dirty ? __( 'Your changes are saved first.', 'snn' ) : __( 'Shows every step, so you see what is wrong.', 'snn' ) },
				h( 'form', { className: 'snn-mail-test', onSubmit: ( e ) => { e.preventDefault(); run(); } },
					h( Field, { label: __( 'To', 'snn' ), type: 'email', value: to, onChange: setTo, required: true } ),
					s.backup.provider && h( Field, { label: __( 'With', 'snn' ), value: slot, onChange: setSlot, options: [ [ 'main', byId( s.main.provider ).name ], [ 'backup', byId( s.backup.provider ).name + ' ' + __( '(backup)', 'snn' ) ] ] } ),
					h( 'button', { type: 'submit', className: 'button button-primary', disabled: !! busy }, busy === 'test' ? __( 'Sending…', 'snn' ) : __( 'Send test email', 'snn' ) ) ),
				test && h( 'div', { className: 'snn-mail-result' },
					test.ok ? h( Message, { kind: 'good' }, h( 'b', null, sprintf( __( 'Sent to %s.', 'snn' ), test.to ) ), ' ', sprintf( __( '%1$s took it in %2$s seconds. Look into the inbox, and into spam.', 'snn' ), test.provider, test.seconds ),
							h( 'em', null, h( 'a', { href: 'admin.php?page=snn-smtp-settings&tab=domain' }, __( 'Next: check your domain, so your mails do not land in spam', 'snn' ), ' →' ) ) )
						: h( Message, { kind: 'error' }, h( 'b', null, __( 'Not sent.', 'snn' ) ), ' ', test.error, test.hint && h( 'em', null, test.hint ) ),
					test.other && h( Message, { kind: 'error' }, test.other ),
					test.steps.length > 0 && h( Steps, { steps: test.steps } ) ) ),
			ready && h( Card, { title: __( 'When sending fails', 'snn' ) },
				h( Toggle, { on: s.retry, onChange: ( v ) => setS( { ...s, retry: v } ), label: __( 'Try again by itself', 'snn' ), note: __( 'After 1, 5 and 30 minutes, when the provider was busy or could not be reached. Wrong keys and wrong addresses are not tried again.', 'snn' ) } ),
				h( 'div', { className: 'snn-mail-backup' },
					h( Field, { label: __( 'Backup provider', 'snn' ), value: s.backup.provider, onChange: pick( 'backup' ), options: [ [ '', __( 'None', 'snn' ) ], ...start.providers.map( ( p ) => [ p.id, p.name ] ) ], note: __( 'Sends at once when the first one fails.', 'snn' ) } ),
					s.backup.provider && h( Connection, { conn: s.backup, set: setConn( 'backup' ) } ) ),
				h( 'div', { className: 'snn-seo-field' }, h( 'span', { className: 'snn-seo-label' }, __( 'Tell me in Slack or Discord (optional)', 'snn' ) ),
					hasHook && hook === null
						? h( 'div', { className: 'snn-mail-secret' }, h( 'code', null, __( 'Webhook saved', 'snn' ) ), h( Button, { disabled: !! busy, onClick: () => post( 'mail', { do: 'webhook' } ).then( () => setNote( [ 'good', __( 'Test message sent.', 'snn' ) ] ), fail ) }, __( 'Test', 'snn' ) ), h( Button, { onClick: () => setHook( '' ) }, __( 'Change', 'snn' ) ) )
						: h( 'input', { type: 'text', 'aria-label': __( 'Webhook address', 'snn' ), value: hook || '', placeholder: 'https://hooks.slack.com/…', onChange: ( e ) => setHook( e.target.value === '' && ! hasHook ? null : e.target.value ) } ),
					h( 'small', null, __( 'The address of an incoming webhook. A lost mail also shows a notice in the dashboard. At most one message an hour, without addresses.', 'snn' ) ) ) ),
			dirty && h( 'div', { className: 'snn-seo-save' }, h( 'span', null, __( 'Not saved yet', 'snn' ) ), h( Button, { onClick: () => { setS( saved ); setHook( null ); drafts.current = { main: {}, backup: {} }; } }, __( 'Undo', 'snn' ) ), h( Button, { primary: true, disabled: !! busy, onClick: save }, busy === 'save' ? __( 'Saving…', 'snn' ) : __( 'Save changes', 'snn' ) ) )
		);
	}

	/* Mail Logs */

	const STATUS = { sent: __( 'Sent', 'snn' ), failed: __( 'Failed', 'snn' ), waiting: __( 'Waiting', 'snn' ), sending: __( 'Sending', 'snn' ), unknown: __( 'Result unknown', 'snn' ) };

	function Mail( { id, act, busy } ) {
		const [ m, setM ] = useState( null );
		const [ to, setTo ] = useState( '' );
		useEffect( () => { post( 'mail-log', { do: 'view', id } ).then( setM, ( e ) => setM( { error: e.message, bad: true } ) ); }, [ id ] );
		if ( ! m || m.bad ) {
			return h( 'p', { className: 'snn-seo-soft' }, m ? m.error : __( 'Loading…', 'snn' ) );
		}
		const line = ( label, text ) => text && h( Fragment, null, h( 'dt', null, label ), h( 'dd', null, text ) );
		const safe = '<meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data: https:; style-src \'unsafe-inline\'"><base target="_blank">';
		const gone = m.files.filter( ( f ) => ! f.there );
		const again = m.status !== 'waiting' && m.status !== 'failed';
		return h( 'div', { className: 'snn-mail-open' },
			h( 'dl', null, line( __( 'From', 'snn' ), m.sender ), line( __( 'To', 'snn' ), m.to || m.recipients ), line( 'Cc', m.cc ), line( 'Bcc', m.bcc ), line( __( 'Time', 'snn' ), m.time ), line( __( 'Reply to', 'snn' ), m.reply ),
				line( __( 'Files', 'snn' ), m.files.map( ( f ) => f.name ).join( ', ' ) ), line( __( 'Sent with', 'snn' ), m.provider ), line( __( 'Answer', 'snn' ), m.error ) ),
			m.html ? h( 'iframe', { sandbox: '', title: m.subject, srcDoc: safe + m.body } ) : h( 'pre', null, m.body ),
			m.headers.length > 0 && h( 'details', null, h( 'summary', null, __( 'Headers', 'snn' ) ), h( 'pre', null, m.headers.join( '\n' ) ) ),
			m.private && ! [ 'waiting', 'sending' ].includes( m.status )
				? h( 'p', { className: 'snn-seo-soft' }, __( 'This mail had a private link, for example to set a password. It is not stored, so the mail cannot be sent again.', 'snn' ) )
				: h( 'form', { className: 'snn-mail-again', onSubmit: ( e ) => { e.preventDefault(); act( { do: 'again', id, to }, to ? sprintf( __( 'Sent to %s.', 'snn' ), to ) : __( 'Sent again.', 'snn' ) ); } },
					h( 'input', { type: 'email', value: to, onChange: ( e ) => setTo( e.target.value ), placeholder: __( 'Another address (optional)', 'snn' ), 'aria-label': __( 'Another address (optional)', 'snn' ) } ),
					h( 'button', { type: 'submit', className: 'button', disabled: busy }, to || again ? __( 'Send again', 'snn' ) : __( 'Try now', 'snn' ) ),
					gone.length > 0 && h( 'small', null, sprintf( __( 'Goes without files that no longer exist: %s', 'snn' ), gone.map( ( f ) => f.name ).join( ', ' ) ) ) ) );
	}

	function LogPage() {
		const [ d, setD ] = useState( start );
		const [ find, setFind ] = useState( '' );
		const [ open, setOpen ] = useState( 0 );
		const [ note, setNote ] = useState( null );
		const [ busy, setBusy ] = useState( false );
		const first = useRef( true );
		const query = ( more ) => ( { find, show: d.show, page: d.page, ...more } );
		const act = ( body, good ) => {
			setBusy( true );
			setNote( null );
			return post( 'mail-log', { ...query(), ...body } ).then( ( x ) => {
				setD( { ...x, connect: start.connect } );
				if ( good ) {
					setNote( [ 'good', good + ( x.missing && x.missing.length ? ' ' + sprintf( __( 'Without these files, they no longer exist: %s', 'snn' ), x.missing.join( ', ' ) ) : '' ) ] );
				}
			}, ( e ) => { setNote( [ 'error', e.message ] ); return post( 'mail-log', query() ).then( ( x ) => setD( { ...x, connect: start.connect } ), () => {} ); } ).finally( () => setBusy( false ) );
		};
		useEffect( () => {
			if ( first.current ) { first.current = false; return undefined; }
			const t = setTimeout( () => act( { page: 1 } ), 300 );
			return () => clearTimeout( t );
		}, [ find ] );
		const filter = ( id, label ) => h( 'button', { key: id, type: 'button', className: 'button' + ( d.show === id ? ' is-on' : '' ), 'aria-pressed': d.show === id, onClick: () => { setOpen( 0 ); act( { show: id, page: 1 } ); } }, label, ' ', h( 'span', null, d.counts[ id ] ) );
		const set = d.settings;
		return h( Fragment, null,
			note && h( Message, { kind: note[ 0 ], onClose: () => setNote( null ) }, note[ 1 ] ),
			! set.log && h( Message, { kind: 'error' }, __( 'The log is off. New mails are not listed.', 'snn' ) ),
			h( 'div', { className: 'snn-seo-bar snn-mail-bar' },
				filter( 'all', __( 'All', 'snn' ) ), filter( 'sent', STATUS.sent ), filter( 'failed', STATUS.failed ), filter( 'waiting', STATUS.waiting ), ( d.counts.unknown > 0 || d.show === 'unknown' ) && filter( 'unknown', STATUS.unknown ),
				h( 'input', { type: 'search', className: 'is-wide', placeholder: __( 'Subject or address', 'snn' ), 'aria-label': __( 'Search', 'snn' ), value: find, onChange: ( e ) => { setOpen( 0 ); setFind( e.target.value ); } } ),
				h( Button, { disabled: busy, onClick: () => act( {} ) }, __( 'Refresh', 'snn' ) ) ),
			h( Card, null, d.rows.length === 0
				? h( 'p', { className: 'snn-seo-soft', style: { margin: 0 } }, find || d.show !== 'all' ? __( 'Nothing found.', 'snn' ) : __( 'No mails yet. Every mail this website sends will be listed here.', 'snn' ) )
				: h( 'table', { className: 'snn-mail-log' },
					h( 'thead', null, h( 'tr', null, h( 'th', null, __( 'Status', 'snn' ) ), h( 'th', null, __( 'Subject', 'snn' ) ), h( 'th', null, __( 'To', 'snn' ) ), h( 'th', null, __( 'Time', 'snn' ) ), h( 'th', null, h( 'span', { className: 'screen-reader-text' }, __( 'Actions', 'snn' ) ) ) ) ),
					h( 'tbody', null, d.rows.map( ( r ) => h( Fragment, { key: r.id },
						h( 'tr', { className: open === r.id ? 'is-open' : '' },
							h( 'td', null, h( 'b', { className: 'snn-mail-status is-' + r.status }, STATUS[ r.status ] || r.status ), r.when && h( 'em', null, r.when ) ),
							h( 'td', null, h( 'button', { type: 'button', className: 'button-link', 'aria-expanded': open === r.id, onClick: () => setOpen( open === r.id ? 0 : r.id ) }, r.subject || __( '(no subject)', 'snn' ) ), r.status !== 'sent' && r.error && h( 'em', null, r.error ), r.hint && h( 'em', { className: 'is-hint' }, r.hint ), r.status === 'unknown' && h( 'em', null, __( 'Another plugin or code took this mail and did not say if it was sent.', 'snn' ) ), r.status === 'sent' && r.provider && h( 'em', null, r.provider ) ),
							h( 'td', null, r.recipients ), h( 'td', { title: r.time }, r.ago ),
							h( 'td', null,
								[ 'failed', 'waiting' ].includes( r.status ) && ! ( r.private && r.status === 'failed' ) && h( Button, { disabled: busy, onClick: () => act( { do: 'again', id: r.id }, __( 'Sent.', 'snn' ) ) }, __( 'Try now', 'snn' ) ),
								h( Button, { onClick: () => setOpen( open === r.id ? 0 : r.id ) }, open === r.id ? __( 'Close', 'snn' ) : __( 'Open', 'snn' ) ),
								h( Button, { link: true, danger: true, disabled: busy, 'aria-label': sprintf( __( 'Delete: %s', 'snn' ), r.subject ), onClick: () => window.confirm( r.status === 'waiting' ? __( 'This mail has not been sent yet. Delete it?', 'snn' ) : __( 'Delete this mail from the log?', 'snn' ) ) && act( { do: 'delete', id: r.id } ) }, __( 'Delete', 'snn' ) ) ) ),
						open === r.id && h( 'tr', { className: 'snn-mail-detail' }, h( 'td', { colSpan: 5 }, h( Mail, { key: r.id + r.status, id: r.id, act, busy } ) ) ) ) ) ) ),
				d.pages > 1 && h( 'div', { className: 'snn-mail-pages' }, h( Button, { disabled: busy || d.page < 2, onClick: () => act( { page: d.page - 1 } ) }, __( 'Newer', 'snn' ) ), h( 'span', null, sprintf( __( 'Page %1$d of %2$d', 'snn' ), d.page, d.pages ) ), h( Button, { disabled: busy || d.page >= d.pages, onClick: () => act( { page: d.page + 1 } ) }, __( 'Older', 'snn' ) ) ) ),
			h( Card, { title: __( 'What is kept', 'snn' ) },
				h( Toggle, { on: set.log, onChange: ( v ) => act( { do: 'settings', settings: { log: v } } ), label: __( 'List the mails this website sends', 'snn' ), note: __( 'The log holds names, addresses and texts of your visitors. Links that log somebody in are not stored.', 'snn' ) } ),
				h( 'div', { className: 'snn-seo-two' },
					h( Field, { label: __( 'Keep the last', 'snn' ), value: set.keep, onChange: ( v ) => act( { do: 'settings', settings: { keep: parseInt( v, 10 ) } } ), options: [ ...new Set( [ 50, 100, 250, 500, 1000, set.keep ] ) ].sort( ( a, b ) => a - b ).map( ( n ) => [ n, sprintf( __( '%d mails', 'snn' ), n ) ] ) } ),
					h( Field, { label: __( 'Delete after', 'snn' ), value: set.days, onChange: ( v ) => act( { do: 'settings', settings: { days: parseInt( v, 10 ) } } ), options: [ ...new Set( [ 0, 7, 14, 30, 90, set.days ] ) ].sort( ( a, b ) => a - b ).map( ( n ) => [ n, n ? sprintf( __( '%d days', 'snn' ), n ) : __( 'Never', 'snn' ) ] ) } ) ),
				d.counts.all > 0 && h( 'p', { style: { margin: 0 } }, h( Button, { link: true, danger: true, disabled: busy, onClick: () => window.confirm( d.counts.waiting ? __( 'Empty the log? Mails that wait for another try are deleted too and will not be sent.', 'snn' ) : __( 'Empty the log?', 'snn' ) ) && act( { do: 'clear' }, __( 'The log is empty.', 'snn' ) ) }, __( 'Empty the log', 'snn' ) ) ) )
		);
	}

	/* Domain check */

	const STATE = { good: __( 'Good', 'snn' ), look: __( 'Please check', 'snn' ), bad: __( 'To do', 'snn' ), info: __( 'Note', 'snn' ) };

	function Copy( { label, text } ) {
		const [ done, setDone ] = useState( false );
		return h( Fragment, null, h( 'dt', null, label ), h( 'dd', null, h( 'code', null, text ), h( Button, { 'aria-label': sprintf( __( 'Copy: %s', 'snn' ), label ), onClick: () => navigator.clipboard.writeText( text ).then( () => { setDone( true ); setTimeout( () => setDone( false ), 2000 ); } ) }, done ? __( 'Copied', 'snn' ) : __( 'Copy', 'snn' ) ) ) );
	}

	const Add = ( { row, old } ) => h( 'div', { className: 'snn-mail-add' }, h( 'b', null, old ? __( 'Replace it with this record', 'snn' ) : __( 'Add this record at your domain provider', 'snn' ) ),
		h( 'dl', null, h( 'dt', null, __( 'Type', 'snn' ) ), h( 'dd', null, h( 'code', null, 'TXT' ) ), h( Copy, { label: __( 'Name', 'snn' ), text: row[ 0 ] } ), h( Copy, { label: __( 'Value', 'snn' ), text: row[ 1 ] } ) ),
		h( 'small', null, row[ 0 ].startsWith( '_dmarc.' ) ? __( 'Some domain providers add your domain themselves. Then enter only the part before it, for example _dmarc.', 'snn' ) : __( 'Some domain providers add your domain themselves. Then enter @ as the name.', 'snn' ) ) );

	function DomainPage() {
		const [ d, setD ] = useState( null );
		const [ error, setError ] = useState( '' );
		const [ busy, setBusy ] = useState( true );
		const load = () => { setBusy( true ); setError( '' ); post( 'mail', { do: 'domain' } ).then( setD, ( e ) => { setD( null ); setError( e.message ); } ).finally( () => setBusy( false ) ); };
		useEffect( load, [] );
		if ( error ) {
			return h( Card, { title: __( 'Domain check', 'snn' ) }, h( 'p', { style: { margin: 0 } }, error, ' ', h( 'a', { href: 'admin.php?page=snn-smtp-settings' }, __( 'Go to SMTP Mail', 'snn' ) ) ) );
		}
		if ( ! d ) {
			return h( 'p', { className: 'snn-seo-soft' }, __( 'Asking DNS…', 'snn' ) );
		}
		return h( Card, { title: d.domain, text: sprintf( __( 'Mail servers look at these records to decide between inbox and spam. Checked for %s.', 'snn' ), d.provider ) },
			h( 'ul', { className: 'snn-mail-dns' }, d.rows.map( ( r ) => h( 'li', { key: r[ 1 ] }, h( 'b', { className: 'snn-mail-state is-' + r[ 0 ] }, STATE[ r[ 0 ] ] ), h( 'div', null, h( 'h3', null, r[ 1 ] ), h( 'p', null, r[ 2 ] ), r[ 3 ] && h( 'pre', null, r[ 3 ] ), r[ 4 ] && h( Add, { row: r[ 4 ], old: !! r[ 3 ] } ) ) ) ) ),
			h( Button, { disabled: busy, onClick: load }, busy ? __( 'Asking DNS…', 'snn' ) : __( 'Check again', 'snn' ) ) );
	}

	/* Template */

	function TemplatePage() {
		const [ saved, setSaved ] = useState( start.template );
		const [ t, setT ] = useState( start.template );
		const [ html, setHtml ] = useState( '' );
		const [ logo, setLogo ] = useState( start.logo );
		const [ to, setTo ] = useState( start.me );
		const [ sending, setSending ] = useState( false );
		const [ note, setNote ] = useState( null );
		const last = useRef( t );
		last.current = t;
		const dirty = JSON.stringify( t ) !== JSON.stringify( saved );
		const box = useRef();
		useEffect( () => {
			const wait = setTimeout( () => post( 'mail', { do: 'preview', template: t } ).then( ( d ) => setHtml( d.html ), () => {} ), 400 );
			return () => clearTimeout( wait );
		}, [ t ] );
		useEffect( () => {
			const ask = ( e ) => { if ( dirty ) { e.preventDefault(); } };
			window.addEventListener( 'beforeunload', ask );
			return () => window.removeEventListener( 'beforeunload', ask );
		}, [ dirty ] );
		useEffect( () => {
			const put = ( v ) => { if ( v !== last.current.body_content ) { setT( { ...last.current, body_content: v } ); } };
			const area = box.current;
			const typed = () => put( area.value );
			area.addEventListener( 'input', typed );
			// WordPress prints its editor after this file.
			const rich = () => wp.oldEditor && window.tinymce && wp.oldEditor.initialize( 'snn-mail-body', { quicktags: true, tinymce: { toolbar1: 'formatselect,bold,italic,bullist,numlist,link,alignleft,aligncenter,alignright,undo,redo', height: 260, setup: ( ed ) => ed.on( 'change keyup undo redo SetContent', ( e ) => { if ( ! ( e.type === 'setcontent' && e.initial ) ) { put( ed.getContent() ); } } ) } } );
			if ( document.readyState === 'complete' ) { rich(); } else { window.addEventListener( 'load', rich, { once: true } ); }
			return () => wp.oldEditor && wp.oldEditor.remove( 'snn-mail-body' );
		}, [] );
		const save = () => {
			setNote( null );
			post( 'mail', { do: 'template', template: t } ).then( ( d ) => { setT( d.template ); setSaved( d.template ); setNote( [ 'good', __( 'Saved.', 'snn' ) ] ); }, ( e ) => setNote( [ 'error', e.message ] ) );
		};
		const send = ( e ) => {
			e.preventDefault();
			setSending( true );
			setNote( null );
			post( 'mail', { do: 'template-test', template: t, to } ).then( () => setNote( [ 'good', sprintf( __( 'Sent to %s.', 'snn' ), to ) ] ), ( x ) => setNote( [ 'error', x.message ] ) ).finally( () => setSending( false ) );
		};
		const pick = () => {
			const frame = wp.media( { title: __( 'Logo', 'snn' ), button: { text: __( 'Use as logo', 'snn' ) }, library: { type: start.types }, multiple: false } );
			frame.on( 'select', () => {
				const a = frame.state().get( 'selection' ).first().toJSON();
				if ( ! start.types.includes( a.mime ) ) {
					setNote( [ 'error', __( 'Take a PNG, JPG or GIF. Many mail programs do not show other pictures.', 'snn' ) ] );
					return;
				}
				setLogo( { url: a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url, name: a.filename } );
				setT( { ...last.current, logo: a.id } );
			} );
			frame.open();
		};
		const color = ( k, label ) => h( 'label', { className: 'snn-mail-color', key: k }, h( 'input', { type: 'color', value: t[ k ], onChange: ( e ) => setT( { ...t, [ k ]: e.target.value } ) } ), h( 'span', null, label ), t[ k ] !== start.colors[ k ] && h( Button, { link: true, onClick: () => setT( { ...t, [ k ]: start.colors[ k ] } ) }, __( 'Reset', 'snn' ) ) );
		return h( Fragment, null,
			note && h( Message, { kind: note[ 0 ], onClose: () => setNote( null ) }, note[ 1 ] ),
			h( Card, null, h( Toggle, { on: t.enabled, onChange: ( v ) => setT( { ...t, enabled: v } ), label: __( 'Use this template for plain emails', 'snn' ), note: __( 'For WordPress and simple forms. Mails with a design of their own, like the ones of WooCommerce, stay as they are.', 'snn' ) } ) ),
			h( 'div', { className: 'snn-mail-template' },
				h( 'div', null, h( Card, { title: __( 'Logo', 'snn' ) },
					logo && t.logo ? h( Fragment, null,
						h( 'button', { type: 'button', className: 'snn-mail-logo', onClick: pick, 'aria-label': __( 'Change the logo', 'snn' ) }, h( 'img', { src: logo.url, alt: '' } ), h( 'span', null, logo.name ) ),
						h( 'div', { className: 'snn-seo-two' },
							h( Field, { label: __( 'Width in px', 'snn' ), type: 'number', min: 40, max: 528, value: t.logo_width, onChange: ( v ) => setT( { ...t, logo_width: v === '' ? '' : parseInt( v, 10 ) } ) } ),
							h( Field, { label: __( 'Position', 'snn' ), value: t.logo_align, onChange: ( v ) => setT( { ...t, logo_align: v } ), options: [ [ 'left', __( 'Left', 'snn' ) ], [ 'center', __( 'Center', 'snn' ) ] ] } ) ),
						h( Button, { link: true, danger: true, onClick: () => setT( { ...t, logo: 0 } ) }, __( 'Remove the logo', 'snn' ) ) )
						: h( Button, { onClick: pick }, __( 'Choose a logo', 'snn' ) ) ),
				h( Card, { title: __( 'Text around the mail', 'snn' ) },
					h( 'textarea', { id: 'snn-mail-body', ref: box, rows: 12, defaultValue: t.body_content, 'aria-label': __( 'Text around the mail', 'snn' ) } ),
					h( 'p', { className: 'snn-seo-soft' }, h( 'code', null, '{content}' ), ' ', __( 'the mail itself', 'snn' ), ' · ', h( 'code', null, '{site_name}' ), ' · ', h( 'code', null, '{site_url}' ), ' · ', h( 'code', null, '{current_year}' ) ),
					h( 'div', { className: 'snn-mail-colors' }, color( 'body_bg_color', __( 'Background', 'snn' ) ), color( 'content_bg_color', __( 'Content', 'snn' ) ), color( 'text_color', __( 'Text', 'snn' ) ), color( 'link_color', __( 'Links', 'snn' ) ) ) ) ),
				h( Card, { title: __( 'Preview', 'snn' ) }, h( 'iframe', { sandbox: '', title: __( 'Preview', 'snn' ), srcDoc: html } ),
					h( 'form', { className: 'snn-mail-test', onSubmit: send }, h( Field, { label: __( 'Send me this design', 'snn' ), type: 'email', required: true, value: to, onChange: setTo } ), h( 'button', { type: 'submit', className: 'button', disabled: sending }, sending ? __( 'Sending…', 'snn' ) : __( 'Send', 'snn' ) ) ) ) ),
			dirty && h( 'div', { className: 'snn-seo-save' }, h( 'span', null, __( 'Not saved yet', 'snn' ) ), h( Button, { primary: true, onClick: save }, __( 'Save changes', 'snn' ) ) ) );
	}

	const root = document.getElementById( 'snn-mail' );
	if ( root ) {
		// On a phone the tabs scroll: show the one that is open.
		const tabs = document.querySelector( '.snn-mail-tabs' );
		const now = tabs && tabs.querySelector( '[aria-current]' );
		if ( now ) {
			tabs.scrollLeft = now.offsetLeft - tabs.offsetLeft - ( tabs.clientWidth - now.offsetWidth ) / 2;
		}
		const page = { connection: ConnectionPage, logs: LogPage, domain: DomainPage, template: TemplatePage }[ root.dataset.tab ];
		wp.element.createRoot( root ).render( h( page ) );
	}
} )( window.wp );
