/**
 * Cookie consent in the browser. front.php prints this in the head, with its settings in window.snnConsentData.
 *
 * The page is the same for everybody (page caches): listed scripts and frames arrive switched off, the banner arrives
 * hidden. This file reads the visitor's choice, switches on what was allowed and shows the banner when something is open.
 * A choice is stored per service under a key made from its code and kind, never by position: moving a service changes
 * nothing, a new or changed service is asked about again.
 */
(function (W, D) {
	'use strict';
	var C = W.snnConsentData;
	if (!C || W.snnConsent) { return; }
	var NAME = 'snn_consent', ran = {}, ready = false, banner, overlay, back = null;
	var open = C.items.filter(function (i) { return i.kind !== 'necessary'; });
	var asked = open.length ? open.map(function (i) { return i.k; }) : ['notice'];
	var choice = read();

	/* The stored choice */

	function cookie(name) {
		var hit = ('; ' + D.cookie).split('; ' + name + '=');
		return hit.length > 1 ? hit.pop().split(';')[0] : '';
	}
	function write(name, value, days, path, domain) {
		D.cookie = name + '=' + value + ';path=' + path + ';max-age=' + days * 86400 + ';SameSite=Lax' + (domain ? ';domain=' + domain : '') + (location.protocol === 'https:' ? ';Secure' : '');
	}
	function read() {
		var out = {};
		try { out = JSON.parse(decodeURIComponent(cookie(NAME))).c || {}; } catch (e) {
			// The banner before December 2026: only "Deny" can be trusted, a "yes" was stored by position.
			if (cookie('snn_cookie_accepted') === 'false') { asked.forEach(function (k) { out[k] = 0; }); save(out); } else if (cookie('snn_cookie_accepted')) { write('snn_cookie_accepted', '', 0, '/'); }
		}
		if (cookie('snn_cookie_services')) { write('snn_cookie_services', '', 0, '/'); }
		return out;
	}
	function save(map) {
		write(NAME, encodeURIComponent(JSON.stringify({ v: 1, t: Math.round(Date.now() / 1000), c: map })), 365, C.path);
		// The cookie of the first version, for snippets that read it: true, false or custom. This file only uses it once, above.
		var yes = asked.filter(function (k) { return map[k] === 1; }).length;
		write('snn_cookie_accepted', yes === asked.length ? 'true' : (yes ? 'custom' : 'false'), 365, '/');
	}
	function allowed(key) { return choice[key] === 1; }
	function complete() { return asked.every(function (k) { return k in choice; }); }
	function kind(name) { return open.some(function (i) { return i.kind === name && allowed(i.k); }); }

	/* Google and Microsoft: "denied" first, then the answer for each kind */

	function tell(first) {
		var stats = kind('statistics') ? 'granted' : 'denied', ads = kind('marketing') ? 'granted' : 'denied';
		if (C.google) {
			W.dataLayer = W.dataLayer || [];
			W.gtag = W.gtag || function () { W.dataLayer.push(arguments); };
			if (first) { W.gtag('consent', 'default', { analytics_storage: 'denied', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', wait_for_update: 500 }); }
			if (!first || complete()) { W.gtag('consent', 'update', { analytics_storage: stats, ad_storage: ads, ad_user_data: ads, ad_personalization: ads }); }
		}
		if (C.clarity) {
			W.clarity = W.clarity || function () { (W.clarity.q = W.clarity.q || []).push(arguments); };
			W.clarity('consentv2', { ad_Storage: ads, analytics_Storage: stats });
		}
	}

	/* Which listed service an address belongs to: the same rule as SNN_Cookie_Consent::match() */

	function plain(url) { return url.replace(/^(https?:)?\/\/(www\.)?/i, ''); }
	function match(url) {
		if (!url || !C.items.length) { return []; }
		var full = url, path, exact = [], loose = [];
		try { full = new URL(url, D.baseURI).href; } catch (e) {}
		full = plain(full); path = full.split(/[?#]/)[0];
		open.forEach(function (i) {
			if (!i.url) { return; }
			var want = plain(i.url);
			if (full.indexOf(want) === 0) { exact.push(i.k); } else if (path.indexOf(want.split(/[?#]/)[0]) === 0) { loose.push(i.k); }
		});
		return exact.length ? exact : loose;
	}

	/* Scripts and frames that other scripts add later */

	function guard(node) {
		if (!node || node.nodeType !== 1 && node.nodeType !== 11) { return; }
		var list = node.querySelectorAll ? [].slice.call(node.querySelectorAll('script[src],iframe[src]')) : [];
		if (/^(SCRIPT|IFRAME)$/.test(node.nodeName)) { list.push(node); }
		list.forEach(function (el) {
			if (el.hasAttribute('data-snn-consent')) { return; }
			var src = el.getAttribute('src'), keys = match(src);
			if (!keys.length || keys.every(allowed)) { return; }
			el.setAttribute('data-snn-consent', keys.join(' '));
			if (el.nodeName === 'SCRIPT') {
				el.setAttribute('data-snn-type', el.getAttribute('type') || '');
				el.type = 'text/plain';
			} else {
				el.setAttribute('data-snn-src', src);
				el.removeAttribute('src');
				if (ready && el.isConnected) { cover(el); }
			}
		});
	}
	if (open.some(function (i) { return i.url; })) {
		[[Node.prototype, ['appendChild', 'insertBefore', 'replaceChild']], [Element.prototype, ['append', 'prepend', 'before', 'after', 'replaceWith']]].forEach(function (part) {
			part[1].forEach(function (name) {
				var was = part[0][name];
				if (!was) { return; }
				part[0][name] = function () { for (var i = 0; i < arguments.length; i++) { guard(arguments[i]); } return was.apply(this, arguments); };
			});
		});
		new MutationObserver(function (list) {
			list.forEach(function (m) {
				if (m.type === 'attributes') { if (m.target.nodeName === 'IFRAME') { guard(m.target); } return; }
				[].forEach.call(m.addedNodes, function (n) {
					guard(n);
					if (!ready || n.nodeType !== 1) { return; }
					(n.nodeName === 'IFRAME' ? [n] : [].slice.call(n.querySelectorAll('iframe[data-snn-src]'))).forEach(function (f) { if (f.hasAttribute('data-snn-src') && f.isConnected) { cover(f); } });
				});
			});
		}).observe(D.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['src'] });
	}

	/* Switching on */

	function copy(old) {
		var s = D.createElement('script'), type = old.getAttribute('data-snn-type');
		[].forEach.call(old.attributes, function (a) { if (a.name !== 'type' && a.name.indexOf('data-snn-') !== 0) { s.setAttribute(a.name, a.value); } });
		if (old.hasAttribute('data-snn-consent') ? type : old.type) { s.type = old.hasAttribute('data-snn-consent') ? type : old.type; }
		if (old.src && !old.hasAttribute('async')) { s.async = false; } // keeps the order of the page
		s.onload = old.onload; s.onerror = old.onerror; s.text = old.text || '';
		return s;
	}
	/** The code of a service, one part after the other: an external script is loaded before the next part runs. */
	function run(item) {
		if (ran[item.k]) { return; }
		ran[item.k] = 1;
		var box = D.createElement('div'), top = D.createDocumentFragment(), parts;
		box.innerHTML = item.code; parts = [].slice.call(box.childNodes);
		(function next() {
			var part = parts.shift(), s;
			if (!part) { return; }
			if (part.nodeName !== 'SCRIPT') { place(part); return next(); }
			s = copy(part);
			if (s.src && !s.hasAttribute('async') && !s.hasAttribute('defer')) { s.addEventListener('load', next); s.addEventListener('error', next); place(s); } else { place(s); next(); }
		})();
		function place(n) {
			if (item.pos === 'head') { if (n.nodeType === 1) { D.head.appendChild(n); } } else if (item.pos === 'body_top') { top.appendChild(n); D.body.insertBefore(top, D.body.firstChild); } else { D.body.appendChild(n); }
		}
	}
	function apply() {
		C.items.forEach(function (i) { if (i.code && (i.kind === 'necessary' || allowed(i.k))) { run(i); } });
		[].forEach.call(D.querySelectorAll('[data-snn-consent]'), function (el) {
			if (!el.getAttribute('data-snn-consent').split(' ').every(allowed)) { if (el.nodeName === 'IFRAME') { cover(el); } return; }
			if (el.nodeName === 'SCRIPT') { el.parentNode.replaceChild(copy(el), el); return; }
			if (el.snnCover) { el.snnCover.remove(); el.snnCover = null; el.style.display = el.snnDisplay; }
			el.removeAttribute('data-snn-consent');
			el.src = el.getAttribute('data-snn-src');
			el.removeAttribute('data-snn-src');
		});
		D.dispatchEvent(new CustomEvent('snn:consent', { detail: { functional: kind('functional'), statistics: kind('statistics'), marketing: kind('marketing') } }));
	}

	/** What stands in the place of a frame that is still switched off: the reason and a button for just this one. */
	function cover(el) {
		if (el.snnCover) { return; }
		var style = getComputedStyle(el), box = D.createElement('div'), text = D.createElement('p'), button = D.createElement('button');
		box.className = 'snn-frame-cover';
		box.style.width = el.getAttribute('width') && !/%/.test(el.getAttribute('width')) ? parseInt(el.getAttribute('width'), 10) + 'px' : '100%';
		if (style.position === 'absolute') { box.style.cssText = 'position:absolute;inset:0;width:auto'; } else { box.style.minHeight = Math.max(120, el.offsetHeight || parseInt(el.getAttribute('height'), 10) || 0) + 'px'; }
		text.textContent = C.text.frame; button.type = 'button'; button.textContent = C.text.allow;
		if (el.title) { button.setAttribute('aria-label', C.text.allow + ': ' + el.title); }
		button.addEventListener('click', function () {
			el.getAttribute('data-snn-consent').split(' ').forEach(function (k) { choice[k] = 1; });
			save(choice); tell(); apply(); if (complete()) { hide(); }
		});
		box.appendChild(text); box.appendChild(button);
		el.snnDisplay = el.style.display; el.snnCover = box;
		el.parentNode.insertBefore(box, el.nextSibling);
		el.style.display = 'none';
	}

	/* The banner */

	function choose(pick) {
		var before = asked.filter(allowed), next = {};
		asked.forEach(function (k) { next[k] = pick(k) ? 1 : 0; });
		choice = next; save(next); tell(); sweep();
		// What already runs cannot be stopped: the page starts again without it.
		if (before.some(function (k) { return !allowed(k); })) { location.reload(); return; }
		apply(); hide();
	}
	/** The cookies of well-known services go when their kind is not allowed. */
	function sweep() {
		var names = [], hosts = [''], parts = location.hostname.split('.');
		if (!kind('statistics')) { names.push('_ga', '_gid', '_gat', '_clck', '_clsk', '_hj', '_pk_'); }
		if (!kind('marketing')) { names.push('_gcl', '_fbp', '_fbc', '_uet', '_ttp'); }
		while (parts.length > 1) { hosts.push('.' + parts.join('.')); parts.shift(); }
		D.cookie.split('; ').forEach(function (c) {
			var name = c.split('=')[0];
			if (names.some(function (n) { return name.indexOf(n) === 0; })) { hosts.forEach(function (h) { write(name, '', 0, '/', h); }); }
		});
	}
	function details(on) {
		banner.classList.toggle('is-open', on);
		banner.querySelector('.snn-preferences').setAttribute('aria-expanded', on ? 'true' : 'false');
	}
	function show(again) {
		if (!banner) { return; }
		[].forEach.call(banner.querySelectorAll('.snn-service-toggle:not(:disabled)'), function (t) { t.checked = allowed(t.getAttribute('data-key')); });
		if (again) { details(true); }
		if (D.body.firstChild !== banner) { D.body.insertBefore(banner, D.body.firstChild); } // first for the keyboard
		banner.hidden = false; if (overlay) { overlay.hidden = false; }
		link(false);
		if (again || overlay) { banner.focus(); }
	}
	function hide() {
		if (!banner) { return; }
		banner.hidden = true; if (overlay) { overlay.hidden = true; }
		details(false); link(true);
		if (back && back.isConnected) { back.focus(); }
		back = null;
	}
	function link(on) {
		var l = D.getElementById('snn-cookie-link');
		if (l) { l.hidden = !on || !!D.querySelector('.snn-cookie-change:not(#snn-cookie-link)'); }
	}
	function start() {
		ready = true;
		banner = D.getElementById('snn-cookie-banner'); overlay = D.getElementById('snn-cookie-overlay');
		apply();
		if (!banner) { return; }
		banner.querySelector('.snn-accept').addEventListener('click', function () { choose(function () { return true; }); });
		banner.querySelector('.snn-deny').addEventListener('click', function () { choose(function () { return false; }); });
		banner.querySelector('.snn-preferences').addEventListener('click', function () {
			details(true);
			var first = banner.querySelector('.snn-service-toggle:not(:disabled)'); if (first) { first.focus(); }
		});
		banner.querySelector('.snn-save').addEventListener('click', function () {
			choose(function (k) { var t = banner.querySelector('.snn-service-toggle[data-key="' + k + '"]'); return t ? t.checked : k === 'notice'; });
		});
		banner.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && complete()) { hide(); }
			if (e.key !== 'Tab' || !overlay) { return; }
			var can = [].filter.call(banner.querySelectorAll('a[href],button,input:not(:disabled)'), function (x) { return x.offsetParent; }), last = can[can.length - 1];
			if (e.shiftKey && (D.activeElement === can[0] || D.activeElement === banner)) { e.preventDefault(); last.focus(); } else if (!e.shiftKey && D.activeElement === last) { e.preventDefault(); can[0].focus(); }
		});
		D.addEventListener('click', function (e) {
			var l = e.target.closest && e.target.closest('.snn-cookie-change');
			if (l) { e.preventDefault(); back = l; show(true); }
		});
		if (complete()) { link(true); } else { show(false); }
	}

	W.snnConsent = { open: function () { show(true); }, allows: kind };
	tell(true);
	if (D.readyState === 'loading') { D.addEventListener('DOMContentLoaded', start); } else { start(); }
})(window, document);
