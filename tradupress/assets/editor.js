/* Tradu visual editor (vanilla JS, no dependencies). */
(function () {
	'use strict';
	// The data block is printed at the end of <body>, after footer scripts: wait for the DOM.
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
	function start() {
	var el = document.getElementById('tradupress-editor-data');
	if (!el) { return; }
	var D = JSON.parse(el.textContent);
	var units = D.units;
	// Interface text comes translated from PHP (D.i18n); English is the fallback.
	var I = D.i18n || {};
	function t(k, en) { return I[k] || en; }
	function fmt(str) { var a = Array.prototype.slice.call(arguments, 1); return str.replace(/%(?:(\d)\$)?s/g, function (m, n) { return n ? a[n - 1] : a.shift(); }); }
	var byHash = {};
	units.forEach(function (u) { byHash[u.h] = u; });

	var KIND = { text: t('kindText', 'Text'), alt: t('kindAlt', 'Image alt text'), title: t('kindTitle', 'Tooltip (title)'), placeholder: t('kindPlaceholder', 'Placeholder'), 'aria-label': t('kindAria', 'Screen-reader label'), value: t('kindValue', 'Button'), content: t('kindContent', 'Meta / SEO'), label: t('kindLabel', 'Label') };
	var STATUS = { 0: [t('stUntranslated', 'Untranslated'), 'none'], 1: [t('stMachine', 'Machine'), 'machine'], 2: [t('stReview', 'Needs review'), 'fuzzy'], 3: [t('stReviewed', 'Reviewed'), 'reviewed'], 9: [t('stNative', 'Language pack'), 'native'] };

	function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
	function chips(s) {
		return esc(s).replace(/&lt;(\/?)(\d+)(\/?)&gt;/g, function (m, a, n, b) {
			return '<span class="tdp-ph" title="' + esc(t('markup', 'Inline markup — keep it around the matching words')) + '">' + (a ? '/' : '') + n + (b ? '/' : '') + '</span>';
		});
	}
	function render(t, ph) {
		ph = ph || {};
		var out = '', open = {};
		t.split(/(<\/?\d+\/?>)/).forEach(function (p) {
			var m = /^<(\/?)(\d+)(\/?)>$/.exec(p);
			if (!m) { out += esc(p).replace(/&quot;/g, '"'); return; }
			var n = m[2], d = ph[n];
			if (!d) { return; }
			if (d.v) { out += d.v; }
			else if (m[1]) { if (open[n]) { out += d.c; delete open[n]; } }
			else if (!open[n]) { out += d.o; open[n] = true; }
		});
		Object.keys(open).reverse().forEach(function (n) { out += ph[n].c; });
		return out;
	}
	function api(path, body) {
		return fetch(D.rest + path, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': D.nonce },
			body: JSON.stringify(body)
		}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.message || ('HTTP ' + r.status)); } return j; }); });
	}
	function ident(u) { return u.id ? { id: u.id } : { hash: u.h, source: u.source }; }

	/* ---------- Sidebar ---------- */
	var side = document.createElement('aside');
	side.id = 'tdp-editor';
	side.setAttribute('translate', 'no');
	side.setAttribute('aria-label', t('editor', 'Translation editor'));
	var langOpts = D.langs.map(function (l) { return '<option value="' + esc(l.url) + '"' + (l.code === D.lang ? ' selected' : '') + '>' + esc(l.name) + '</option>'; }).join('');
	side.innerHTML =
		'<header class="tdp-e-head"><div class="tdp-e-brand">Tradu</div>' +
		'<label class="tdp-e-sr" for="tdp-e-lang">' + esc(t('language', 'Language')) + '</label><select id="tdp-e-lang">' + langOpts + '</select>' +
		'<a class="tdp-e-exit" href="' + esc(D.exitUrl) + '">' + esc(t('close', 'Close')) + '</a></header>' +
		'<div class="tdp-e-tools"><input type="search" id="tdp-e-search" placeholder="' + esc(t('search', 'Search text on this page…')) + '" aria-label="' + esc(t('searchLabel', 'Search')) + '">' +
		'<select id="tdp-e-filter" aria-label="' + esc(t('filterLabel', 'Filter')) + '"><option value="all">' + esc(t('all', 'All')) + '</option>' +
		[0, 2, 1, 3, 9].map(function (k) { return '<option value="' + k + '">' + esc(STATUS[k][0]) + '</option>'; }).join('') + '</select></div>' +
		'<div class="tdp-e-progress" aria-live="polite"></div>' +
		'<div class="tdp-e-list" role="list"></div>' +
		'<footer class="tdp-e-foot">' +
		(D.engine ? '<button type="button" class="tdp-e-btn primary tdp-e-all" aria-describedby="tdp-e-plan">' + esc(t('translateAll', 'Translate this page')) + '</button><span class="tdp-e-note" id="tdp-e-plan" role="status"></span>' : '<span class="tdp-e-note">' + esc(t('tipConnect', 'Tip: connect Tradu Cloud in Settings to translate automatically.')) + '</span>') +
		'<a href="' + esc(D.listUrl) + '">' + esc(t('listView', 'All strings (list view)')) + '</a>' +
		'<span class="tdp-e-note">' + esc(t('clickHint', 'Click any text on the page to edit it. Alt+click follows links.')) + '</span></footer>' +
		'<div class="tdp-e-toast" role="status" aria-live="polite"></div>';
	document.body.appendChild(side);
	document.documentElement.classList.add('tdp-editing');

	var list = side.querySelector('.tdp-e-list');
	var toast = side.querySelector('.tdp-e-toast');
	var allBtn = side.querySelector('.tdp-e-all');
	var planNote = side.querySelector('#tdp-e-plan');
	function say(msg, bad) {
		toast.textContent = msg; toast.className = 'tdp-e-toast show' + (bad ? ' bad' : '');
		clearTimeout(say.t); say.t = setTimeout(function () { toast.className = 'tdp-e-toast'; }, 3500);
	}

	function status(u) { return u.t ? u.st : (u.nat ? 9 : 0); }

	/* Typed but not saved: kept while other text is open, marked in the list, and asked about before the page closes. */
	function unsaved(u) { return typeof u.draft === 'string'; }
	function unsavedBadge() { return '<span class="tdp-e-badge unsaved">' + esc(t('unsaved', 'Not saved yet')) + '</span>'; }
	function setDraft(u, text, item) {
		var was = unsaved(u);
		u.draft = text === (u.t || u.fz || '') ? null : text;
		if (unsaved(u) === was) { return; }
		var b = item.querySelector('.tdp-e-row .unsaved');
		if (b) { b.remove(); } else { item.querySelector('.tdp-e-row .tdp-e-badge').insertAdjacentHTML('afterend', unsavedBadge()); }
		progress();
	}
	window.addEventListener('beforeunload', function (e) {
		if (units.some(unsaved)) { e.preventDefault(); e.returnValue = ''; }
	});

	function progress() {
		var open = units.filter(unsaved).length;
		var mine = units.filter(function (u) { return !u.nat || u.t; });
		var done = mine.filter(function (u) { return u.t; }).length;
		var nat = units.length - mine.length;
		side.querySelector('.tdp-e-progress').innerHTML = '<div class="tdp-e-bar"><span style="width:' + (mine.length ? Math.round(done * 100 / mine.length) : 100) + '%"></span></div>' + esc(fmt(t('progress', '%1$s / %2$s translated on this page'), done, mine.length)) + (nat ? ' · ' + esc(fmt(t('progressNative', '%s already translated by WordPress language packs'), nat)) : '') + (open ? ' · <strong>' + esc(fmt(t('unsavedCount', '%s not saved yet'), open)) + '</strong>' : '');
		plan();
	}

	function rowHtml(u) {
		var st = STATUS[status(u)];
		return '<button type="button" class="tdp-e-row" aria-expanded="false">' +
			'<span class="tdp-e-badge ' + st[1] + '">' + esc(st[0]) + '</span>' + (unsaved(u) ? unsavedBadge() : '') +
			(u.kind !== 'text' ? '<span class="tdp-e-kind">' + esc(KIND[u.kind] || u.kind) + '</span>' : '') +
			'<span class="tdp-e-src">' + chips(u.source) + '</span>' +
			(u.t ? '<span class="tdp-e-tr">' + chips(u.t) + '</span>' : (u.fz ? '<span class="tdp-e-tr tdp-e-fz">≈ ' + chips(u.fz) + '</span>' : '')) +
			'</button>';
	}

	function draw() {
		var q = side.querySelector('#tdp-e-search').value.toLowerCase();
		var f = side.querySelector('#tdp-e-filter').value;
		list.innerHTML = '';
		units.forEach(function (u) {
			if (f === 'all' && u.nat && !u.t && !q) { return; }
			if (f !== 'all' && String(status(u)) !== f) { return; }
			if (q && (u.source + ' ' + u.t).toLowerCase().indexOf(q) === -1) { return; }
			var item = document.createElement('div');
			item.className = 'tdp-e-item';
			item.setAttribute('role', 'listitem');
			item.dataset.h = u.h;
			item.innerHTML = rowHtml(u);
			list.appendChild(item);
		});
		if (!list.children.length) {
			var empty = document.createElement('p');
			empty.className = 'tdp-e-empty';
			empty.textContent = (q || f !== 'all') ? t('noMatch', 'Nothing matches. Clear the search or choose “All”.') : t('noText', 'No translatable text found on this page.');
			list.appendChild(empty);
		}
		progress();
	}

	function refreshPage(u) {
		if (u.kind !== 'text') { return; }
		document.querySelectorAll('tdp-t[data-tdp="' + u.h + '"]').forEach(function (n) {
			n.innerHTML = render(u.t || u.source, u.ph);
			n.removeAttribute('data-tdp-missing');
		});
	}

	/* What the text was before, each with one button to bring it back. */
	function earlierHtml(u) {
		if (!u.old.length) { return ''; }
		return '<details class="tdp-e-old"><summary>' + esc(fmt(t('earlier', 'Earlier versions (%1$s)'), u.old.length)) + '</summary>' + u.old.map(function (v, i) {
			return '<div class="tdp-e-version"><div dir="auto">' + chips(v.text) + '</div><div class="tdp-e-hint">' + esc(v.info) + '</div>' +
				'<button type="button" class="tdp-e-btn tdp-e-restore" data-i="' + i + '" aria-label="' + esc(t('restore', 'Restore') + ': ' + v.text.replace(/<\/?\d+\/?>/g, '')) + '">' + esc(t('restore', 'Restore')) + '</button></div>';
		}).join('') + '</details>';
	}

	function openItem(item) {
		var u = byHash[item.dataset.h];
		list.querySelectorAll('.tdp-e-item.open').forEach(function (o) { if (o !== item) { closeItem(o); } });
		if (item.classList.contains('open')) { return; }
		item.classList.add('open');
		item.querySelector('.tdp-e-row').setAttribute('aria-expanded', 'true');
		var hasPh = /<\/?\d+\/?>/.test(u.source);
		var box = document.createElement('div');
		box.className = 'tdp-e-edit';
		box.innerHTML =
			'<div class="tdp-e-label">' + esc(t('original', 'Original')) + '</div><div class="tdp-e-orig">' + chips(u.source) + '</div>' +
			'<label class="tdp-e-label" for="tdp-e-ta-' + u.h + '">' + esc(D.langName) + '</label>' +
			'<textarea id="tdp-e-ta-' + u.h + '" rows="' + Math.min(10, Math.max(3, Math.ceil(u.source.length / 40))) + '" dir="auto"></textarea>' +
			(hasPh ? '<div class="tdp-e-hint">' + esc(t('hint', 'Numbers like <1>…</1> are bold text, links etc. Keep them around the words they belong to — you can move them.')) + '</div>' : '') +
			'<div class="tdp-e-warn" hidden></div>' +
			'<div class="tdp-e-actions"><button type="button" class="tdp-e-btn primary tdp-e-save">' + esc(t('save', 'Save')) + ' <kbd>Ctrl+Enter</kbd></button>' +
			(D.engine ? '<button type="button" class="tdp-e-btn tdp-e-mt">' + esc(t('machine', 'Machine translate')) + '</button>' : '') +
			(u.t && u.st !== 3 ? '<button type="button" class="tdp-e-btn tdp-e-ok">' + esc(t('markReviewed', 'Mark reviewed')) + '</button>' : '') + '</div>' + earlierHtml(u);
		item.appendChild(box);
		var ta = box.querySelector('textarea');
		ta.value = unsaved(u) ? u.draft : (u.t || u.fz || '');
		ta.focus();
		ta.addEventListener('input', function () { setDraft(u, ta.value, item); check(u, ta, box); });
		ta.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); save(u, ta.value, 3, item, true); }
			if (e.key === 'Escape') { closeItem(item); }
		});
		box.querySelector('.tdp-e-save').addEventListener('click', function () { save(u, ta.value, 3, item, false); });
		var mt = box.querySelector('.tdp-e-mt');
		if (mt) {
			mt.addEventListener('click', function () {
				var approved = u.t && u.st === 3;
				var ask = approved ? t('replaceReviewed', 'A person approved this translation. Replace it with a machine translation?') : (unsaved(u) ? t('replaceTyped', 'Replace the text you typed with a machine translation?') : '');
				if (!ask || window.confirm(ask)) { machine(u, item, approved); }
			});
		}
		box.querySelectorAll('.tdp-e-restore').forEach(function (b) {
			b.addEventListener('click', function () {
				if (!unsaved(u) || window.confirm(t('replaceWithOld', 'Replace the text you typed with this earlier version?'))) { save(u, u.old[b.dataset.i].text, 3, item, false, true); }
			});
		});
		var ok = box.querySelector('.tdp-e-ok');
		if (ok) { ok.addEventListener('click', function () { save(u, u.t, 3, item, false); }); }
		highlight(u.h, true);
		check(u, ta, box);
	}

	function check(u, ta, box) {
		var need = (u.source.match(/<\/?\d+\/?>/g) || []);
		var have = (ta.value.match(/<\/?\d+\/?>/g) || []);
		var missing = need.filter(function (p) { return have.indexOf(p) === -1; });
		var w = box.querySelector('.tdp-e-warn');
		if (ta.value && missing.length) { w.hidden = false; w.textContent = fmt(t('missing', 'Missing markup: %s (that formatting or link will be dropped).'), missing.join(' ')); }
		else { w.hidden = true; }
		var ok = box.querySelector('.tdp-e-ok');
		if (ok) { ok.hidden = unsaved(u); } // It approves the saved text, not the one being typed: that is what Save does.
	}

	function closeItem(item) {
		var wasFocused = item.contains(document.activeElement);
		item.classList.remove('open');
		var b = item.querySelector('.tdp-e-edit');
		if (b) { b.remove(); }
		item.querySelector('.tdp-e-row').setAttribute('aria-expanded', 'false');
		if (wasFocused) { item.querySelector('.tdp-e-row').focus(); }
	}

	function redrawItem(item, u) {
		var wasOpen = item.classList.contains('open');
		item.innerHTML = rowHtml(u);
		item.classList.remove('open');
		if (wasOpen) { openItem(item); }
	}

	function save(u, text, st, item, next, restored) {
		var body = ident(u); body.lang = D.lang; body.translation = text; body.status = st;
		var typed = u.draft;
		api('/translation', body).then(function (r) {
			u.id = r.id; u.t = r.translation; u.st = r.status; u.fz = ''; u.old = r.earlier;
			if (u.draft === text || (restored && u.draft === typed)) { u.draft = null; } // Typing went on meanwhile: that part is not saved yet.
			refreshPage(u);
			if (restored) { redrawItem(item, u); } else { closeItem(item); item.innerHTML = rowHtml(u); }
			progress();
			say(restored ? t('restored', 'Restored') : (u.t ? t('saved', 'Saved') : t('removed', 'Translation removed')));
			if (next) {
				var n = item.nextElementSibling;
				if (n) { openItem(n); n.scrollIntoView({ block: 'nearest' }); }
			}
		}).catch(function (e) { say(e.message, true); });
	}

	function machine(u, item, replace) {
		var body = u.id ? { ids: [u.id] } : { hash: u.h, source: u.source };
		body.lang = D.lang; body.replace = !!replace;
		var typed = u.draft; // Replaced by the answer; what is typed from now on is not.
		say(t('translating', 'Translating…'));
		return api('/machine', body).then(function (r) {
			var keys = Object.keys(r.translations || {});
			var t = keys.length ? r.translations[keys[0]] : null;
			var ok = t && r.stats && r.stats.translated > 0; // Otherwise the text it had was kept.
			if (!u.id && keys.length) { u.id = parseInt(keys[0], 10); }
			if (t) { u.t = t.translation; u.st = t.status; u.fz = ''; u.old = t.earlier; refreshPage(u); }
			if (item) { if (ok && u.draft === typed) { u.draft = null; } redrawItem(item, u); }
			progress();
			say(ok ? I.machined || 'Machine translated' : I.nothing || 'Nothing returned', !ok);
		}).catch(function (e) { say(e.message, true); });
	}

	/* "Translate this page": the words are counted before anything is sent. */
	var running = false;
	function missing() { return units.filter(function (u) { return !u.t && !u.nat; }); }
	function plan() {
		if (!allBtn) { return; }
		var todo = missing(), words = todo.reduce(function (n, u) { return n + u.w; }, 0);
		allBtn.hidden = !todo.length;
		if (!running) { planNote.textContent = todo.length ? fmt(t('toTranslate', 'About %1$s words are not translated yet. They are sent to %2$s.'), words.toLocaleString(), D.engine) : t('allDone', 'Everything on this page is translated'); }
	}
	function translateAll() {
		var todo = missing();
		if (running || !todo.length) { return; }
		var withId = todo.filter(function (u) { return u.id; });
		var noId = todo.filter(function (u) { return !u.id; });
		var tried = 0;
		var step = function (n) { tried += n; planNote.textContent = fmt(t('pageProgress', 'Translating: %1$s of %2$s texts…'), tried, todo.length); };
		var chain = Promise.resolve();
		running = true; allBtn.disabled = true; step(0);
		for (var i = 0; i < withId.length; i += 40) {
			(function (chunk) {
				chain = chain.then(function () {
					return api('/machine', { lang: D.lang, missing: true, ids: chunk.map(function (u) { return u.id; }) }).then(function (r) {
						chunk.forEach(function (u) {
							var now = r.translations[u.id];
							if (now) {
								u.t = now.translation; u.st = now.status; u.fz = ''; u.old = now.earlier; refreshPage(u);
								var item = list.querySelector('.tdp-e-item[data-h="' + u.h + '"]');
								if (item && !item.classList.contains('open')) { item.innerHTML = rowHtml(u); } // An open one may have typed text in it.
							}
						});
						step(chunk.length); progress();
					});
				});
			})(withId.slice(i, i + 40));
		}
		noId.forEach(function (u) {
			chain = chain.then(function () {
				return api('/machine', { lang: D.lang, hash: u.h, source: u.source }).then(function (r) {
					var id = Object.keys(r.translations || {})[0], now = id && r.translations[id];
					if (id) { u.id = parseInt(id, 10); }
					if (now) { u.t = now.translation; u.st = now.status; u.fz = ''; u.old = now.earlier; refreshPage(u); }
					step(1);
				});
			});
		});
		chain.then(function () {
			var rest = todo.filter(function (u) { return !u.t; }).length;
			say(rest ? fmt(t('notAll', '%s texts could not be translated. Try again, or translate them by hand.'), rest) : t('done', 'Done'), !!rest);
		}).catch(function (e) { say(e.message, true); }).then(function () {
			running = false; allBtn.disabled = false;
			if (!list.querySelector('.tdp-e-item.open')) { draw(); } else { progress(); }
		});
	}

	function highlight(h, scroll) {
		document.querySelectorAll('tdp-t.tdp-hl').forEach(function (n) { n.classList.remove('tdp-hl'); });
		var nodes = document.querySelectorAll('tdp-t[data-tdp="' + h + '"]');
		nodes.forEach(function (n) { n.classList.add('tdp-hl'); });
		if (scroll && nodes[0] && nodes[0].scrollIntoView) { nodes[0].scrollIntoView({ block: 'center', behavior: 'smooth' }); }
	}

	list.addEventListener('click', function (e) {
		var row = e.target.closest('.tdp-e-row');
		if (!row) { return; }
		var item = row.parentNode;
		if (item.classList.contains('open')) { closeItem(item); } else { openItem(item); }
	});
	side.querySelector('#tdp-e-search').addEventListener('input', draw);
	side.querySelector('#tdp-e-filter').addEventListener('change', draw);
	side.querySelector('#tdp-e-lang').addEventListener('change', function (e) {
		var url = e.target.value;
		// The page may stay (text that is not saved yet): then the list still has to show its language.
		e.target.value = e.target.querySelector('option[selected]').value;
		location.href = url;
	});
	if (allBtn) { allBtn.addEventListener('click', translateAll); }

	/* Click text on the page -> open it in the sidebar. */
	document.addEventListener('click', function (e) {
		if (side.contains(e.target) || e.altKey) { return; }
		var t = e.target.closest && e.target.closest('tdp-t');
		if (!t) { return; }
		e.preventDefault(); e.stopPropagation();
		side.querySelector('#tdp-e-search').value = '';
		side.querySelector('#tdp-e-filter').value = 'all';
		draw();
		var item = list.querySelector('.tdp-e-item[data-h="' + t.getAttribute('data-tdp') + '"]');
		if (item) { openItem(item); item.scrollIntoView({ block: 'center' }); }
	}, true);

	draw();
	/* A page nobody has opened yet: what looked like text of a language pack is text without a translation. */
	if (D.unread) {
		api('/page-read', { id: D.unread }).then(function (r) {
			units.forEach(function (u) { if (u.nat && r.ids[u.h]) { u.nat = false; u.id = r.ids[u.h]; } });
			if (list.querySelector('.tdp-e-item.open')) { progress(); } else { draw(); }
		}).catch(function () {}); // The editor works without it.
	}
}
})();
