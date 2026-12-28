/* Tradu admin: inline editing, scans, queue runner, engine test. */
(function () {
	'use strict';
	var A = window.tradupressAdmin;
	if (!A) { return; }

	function api(path, body) {
		return fetch(A.rest + path, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': A.nonce },
			body: JSON.stringify(body || {})
		}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.message || ('HTTP ' + r.status)); } return j; }); });
	}

	function fmt(t) { var a = Array.prototype.slice.call(arguments, 1); return String(t).replace(/%(\d)\$s/g, function (m, n) { return a[n - 1]; }); }
	function num(n) { return Number(n).toLocaleString(); }

	var form = document.getElementById('tdp-strings-form');
	var lang = form ? form.getAttribute('data-lang') : '';

	/* System report: a click selects all of it, ready to copy. */
	document.addEventListener('click', function (e) {
		if (e.target && e.target.classList && e.target.classList.contains('tdp-select-all')) { e.target.select(); }
	});

	/* What a text was before, each version with one button to bring it back. */
	function make(tag, cls, text) { var n = document.createElement(tag); n.className = cls; n.textContent = text || ''; return n; }
	function showEarlier(box, versions) {
		var old = box.querySelector('.tdp-old');
		if (old) { old.remove(); }
		if (!versions.length) { return; }
		old = make('details', 'tdp-old');
		old.appendChild(make('summary', '', fmt(A.i18n.earlier, num(versions.length))));
		versions.forEach(function (v) {
			var item = make('div', 'tdp-version');
			var text = make('div', 'tdp-src', v.text);
			text.dir = 'auto';
			var button = make('button', 'button button-small tdp-restore', A.i18n.restore);
			button.type = 'button';
			button.setAttribute('aria-label', A.i18n.restore + ': ' + v.text);
			button.tdpText = v.text;
			item.appendChild(text);
			item.appendChild(make('p', 'description', v.info));
			item.appendChild(button);
			old.appendChild(item);
		});
		box.appendChild(old);
	}
	document.querySelectorAll('.tdp-inline[data-earlier]').forEach(function (box) { showEarlier(box, JSON.parse(box.getAttribute('data-earlier'))); });

	/* Inline edit in the list table. */
	document.addEventListener('click', function (e) {
		var save = e.target.closest('.tdp-save');
		var mt = e.target.closest('.tdp-mt');
		var restore = e.target.closest('.tdp-restore');
		if (!save && !mt && !restore) { return; }
		e.preventDefault();
		var box = e.target.closest('.tdp-inline');
		var id = parseInt(box.getAttribute('data-id'), 10);
		var msg = box.querySelector('.tdp-msg');
		var ta = box.querySelector('textarea');
		var badge = box.closest('tr').querySelector('.tdp-badge');
		var approved = badge.classList.contains('reviewed');
		if (mt && approved && !window.confirm(form.getAttribute('data-replace'))) { return; }
		if (restore && ta.classList.contains('is-dirty') && !window.confirm(A.i18n.replaceWithOld)) { return; }
		msg.textContent = A.i18n.working; msg.classList.remove('tdp-err');
		var p = mt
			? api('/machine', { ids: [id], lang: lang, replace: approved }).then(function (r) {
				if (!r.translations[id] || !r.stats || !r.stats.translated) { throw new Error(A.i18n.nothing); } // What it had is kept.
				return r.translations[id];
			})
			: api('/translation', { id: id, lang: lang, translation: restore ? restore.tdpText : ta.value, status: 3 });
		p.then(function (now) {
			ta.value = now.translation;
			msg.textContent = restore ? A.i18n.restored : A.i18n.saved; ta.classList.remove('is-dirty');
			var why = box.querySelector('.tdp-why');
			if (why) { why.remove(); }
			badge.className = 'tdp-badge ' + ['none', 'machine', 'fuzzy', 'reviewed'][now.status];
			badge.textContent = A.i18n.badges[now.status];
			badge.closest('td').querySelector('.tdp-origin').textContent = now.origin;
			showEarlier(box, now.earlier);
			if (restore) { ta.focus(); }
		}).catch(function (err) { msg.textContent = err.message; msg.classList.add('tdp-err'); });
	});
	document.addEventListener('keydown', function (e) {
		if (e.target.classList && e.target.classList.contains('tdp-ta') && e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
			e.preventDefault();
			e.target.closest('.tdp-inline').querySelector('.tdp-save').click();
		}
	});

	var progress = document.getElementById('tdp-progress');

	/* Scan all content, 25 posts at a time; resolves to the number of strings found. */
	function scanAll(show) {
		var total = 0;
		return (function step(offset) {
			return api('/scan', { offset: offset }).then(function (r) {
				total += r.strings;
				show(fmt(A.i18n.scanning, num(offset + r.posts), num(total)));
				return r.next ? step(r.next) : total;
			});
		})(0);
	}

	var scan = document.getElementById('tdp-scan');
	if (scan) {
		scan.addEventListener('click', function () {
			scan.disabled = true;
			var spin = document.getElementById('tdp-scan-spin');
			if (spin) { spin.classList.add('is-active'); }
			scanAll(function (t) { progress.textContent = t; }).then(function (total) {
				progress.textContent = fmt(A.i18n.scanDone, num(total));
				setTimeout(function () { location.reload(); }, 900);
			}).catch(function (e) { progress.textContent = e.message; scan.disabled = false; if (spin) { spin.classList.remove('is-active'); } });
		});
	}

	/* Import from another plugin, some seconds at a time. Without JavaScript the form does it in one go. */
	Array.prototype.forEach.call(document.querySelectorAll('.tdp-move-form'), function (f) {
		f.addEventListener('submit', function (e) {
			e.preventDefault();
			var button = f.querySelector('[type=submit]'), msg = f.querySelector('.tdp-move-msg'), spin = f.querySelector('.spinner'), from = f.getAttribute('data-from'), hide = f.getAttribute('data-do') === 'hide', total = 0;
			var tell = function (n) { msg.textContent = fmt(hide ? A.i18n.hiding : A.i18n.moving, num(n)); };
			var busy = function (on) { button.disabled = on; spin.classList.toggle('is-active', on); };
			msg.classList.remove('tdp-err');
			tell(0);
			busy(true);
			(function step(at) {
				return api('/migrate', hide ? { from: from, action: 'hide' } : { from: from, task: at.task, after: at.after }).then(function (r) {
					total = hide ? total + r.texts : r.texts;
					tell(total);
					return r.done ? r : step(r);
				});
			})({ task: 0, after: 0 }).then(function () {
				location.href = f.getAttribute('data-next');
			}).catch(function (err) { busy(false); msg.classList.add('tdp-err'); msg.textContent = fmt(A.i18n.moveFail, err.message); });
		});
	});

	/* First setup: save the languages, get the language packs, scan; all on this page. */
	var setup = document.getElementById('tdp-setup');
	if (setup) {
		var go = setup.querySelector('[type=submit]');
		var say = function (t, err) { var m = document.getElementById('tdp-setup-msg'); m.textContent = t; m.classList.toggle('tdp-err', !!err); };
		var ajax = function (data, background) {
			return fetch(A.ajax, { method: 'POST', credentials: 'same-origin', keepalive: !!background, body: data }).then(function (r) { return r.json(); })
				.then(function (j) { if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || 'HTTP error'); } });
		};
		var steps = document.querySelectorAll('.tdp-steps li');
		var busy = function (on) {
			/* Step 1, or step 2 while it saves and scans. */
			steps[0].classList.toggle('is-done', on);
			steps[on ? 0 : 1].removeAttribute('aria-current');
			steps[on ? 1 : 0].setAttribute('aria-current', 'step');
			 go.disabled = on; setup.classList.toggle('is-busy', on); setup.querySelector('.spinner').classList.toggle('is-active', on); };
		setup.addEventListener('submit', function (e) {
			e.preventDefault();
			if (!setup.querySelector('.tdp-lang input:checked')) { say(A.i18n.pickLang, true); setup.querySelector('.tdp-lang:not(.is-default) input').focus(); return; }
			var save = new FormData(setup);
			save.set('action', 'tradupress_setup');
			var packs = new FormData();
			packs.set('action', 'tradupress_setup');
			packs.set('step', 'packs');
			packs.set('_wpnonce', save.get('_wpnonce'));
			busy(true);
			say(A.i18n.working);
			ajax(save).then(function () {
				/* WordPress's own translations can take a minute and are a bonus: they download in the background, also after this page closes. */
				ajax(packs, true).catch(function () {});
				return scanAll(say);
			}).then(function (total) {
				if (!total) { busy(false); say(A.i18n.noText, true); return; }
				location.href = setup.getAttribute('data-next');
			}).catch(function (err) { busy(false); say(err.message, true); });
		});
		setup.addEventListener('change', function () { say(''); });
		/* The site's own language cannot be a translation. */
		var own = setup.querySelector('[name="tradupress[default_lang]"]');
		own.addEventListener('change', function () {
			setup.querySelectorAll('.tdp-lang').forEach(function (l) {
				var c = l.querySelector('input'), mine = c.value === own.value;
				l.classList.toggle('is-default', mine);
				if (mine && c.checked) { c.checked = false; c.dispatchEvent(new Event('change', { bubbles: true })); }
			});
		});
	}

	/* Translate whole site (background job): start, progress, pause / resume / stop. */
	var job = document.getElementById('tdp-job');
	if (job) {
		var dur = function (s) { var h = Math.floor(s / 3600), m = Math.max(1, Math.round((s % 3600) / 60)); return (h ? h + ' ' + A.i18n.hours + ' ' : '') + m + ' ' + A.i18n.minutes; };
		var timer = null;
		var render = function (p) {
			var active = p.state === 'running' || p.state === 'paused';
			job.querySelector('.tdp-job-start').hidden = active;
			job.querySelector('.tdp-job-run').hidden = !active;
			job.querySelector('.tdp-job-done').hidden = p.state !== 'done';
			job.querySelector('[data-job="pause"]').hidden = p.state !== 'running';
			job.querySelector('[data-job="resume"]').hidden = p.state !== 'paused';
			var box = job.querySelector('.tdp-job-langs');
			box.textContent = '';
			Object.keys(p.langs || {}).forEach(function (code) {
				var l = p.langs[code], total = l.words_done + l.words_left;
				var row = document.createElement('div');
				row.className = 'tdp-job-lang-row';
				var bar = document.createElement('progress');
				bar.max = Math.max(1, total);
				bar.value = l.words_done;
				var txt = document.createElement('span');
				txt.textContent = fmt(A.i18n.jobLang, l.name, num(l.words_done), num(l.words_left));
				row.appendChild(bar);
				row.appendChild(txt);
				box.appendChild(row);
			});
			var skip = job.querySelector('.tdp-job-skip');
			skip.hidden = !(p.skipped && p.skipped.length);
			skip.textContent = skip.hidden ? '' : fmt(A.i18n.jobSkip, p.skipped.join(', '));
			job.querySelector('.tdp-job-wait').textContent = p.waiting ? p.waiting.text : '';
			job.querySelector('.tdp-job-eta').textContent = p.eta ? fmt(A.i18n.jobEta, dur(p.eta)) : '';
			clearTimeout(timer);
			if (active) { timer = setTimeout(poll, 10000); }
		};
		var poll = function () {
			fetch(A.rest + '/site-job', { credentials: 'same-origin', headers: { 'X-WP-Nonce': A.nonce } })
				.then(function (r) { return r.json(); }).then(render).catch(function () { timer = setTimeout(poll, 30000); });
		};
		job.addEventListener('click', function (e) {
			var b = e.target.closest('[data-job]');
			if (!b) { return; }
			var action = b.getAttribute('data-job');
			if (action === 'stop' && !window.confirm(A.i18n.jobStop)) { return; }
			var body = { action: action };
			if (action === 'start') {
				body.langs = Array.prototype.map.call(job.querySelectorAll('.tdp-job-lang:checked'), function (c) { return c.value; });
			}
			b.disabled = true;
			api('/site-job', body).then(render).catch(function (err) { job.querySelector('.tdp-job-wait').textContent = err.message; })
				.then(function () { b.disabled = false; });
		});
		try { render(JSON.parse(job.getAttribute('data-progress'))); } catch (err) { poll(); }
	}

	/* "Translate this page" in the box of a post: count the words, then Start. */
	document.addEventListener('click', function (e) {
		var count = e.target.closest && e.target.closest('.tdp-page-count');
		if (!count) { return; }
		var plan = count.parentNode.querySelector('.tdp-page-plan');
		var line = function (text, cls) { var p = make('p', cls || '', text); plan.appendChild(p); return p; };
		var button = function (text, cls, click) { var b = make('button', 'button ' + cls, text); b.type = 'button'; b.addEventListener('click', click); plan.appendChild(b); return b; };
		var clear = function () { plan.textContent = ''; };
		var fail = function (err) { clear(); line(err.message, 'tdp-err'); count.disabled = false; };
		clear();
		line(A.i18n.working);
		count.disabled = true;
		api('/page-words', { id: parseInt(count.parentNode.getAttribute('data-post'), 10) }).then(function (r) {
			var todo = r.langs.filter(function (l) { return l.ids.length; });
			var words = todo.reduce(function (n, l) { return n + l.words; }, 0);
			clear();
			if (r.langs.length > 1 || !todo.length) { r.langs.forEach(function (l) { line(l.ids.length ? fmt(A.i18n.pageLang, l.name, num(l.words)) : fmt(A.i18n.pageLangDone, l.name)); }); }
			if (r.skipped.length) { line(fmt(A.i18n.jobSkip, r.skipped.join(', '))); }
			if (!todo.length) {
				if (r.langs.length || !r.skipped.length) { line(A.i18n.pageNothing); }
				count.disabled = false;
				return;
			}
			plan.appendChild(make('strong', '', fmt(A.i18n.pageTotal, num(words))));
			if (r.left !== null) { line(fmt(A.i18n.pageLeft, num(r.left)) + (r.left < words ? ' ' + A.i18n.pageTooMany : ''), r.left < words ? 'tdp-err' : ''); }
			line(A.i18n.pageSaved, 'description');
			button(A.i18n.start, 'button-primary', function () { run(todo); }).focus();
			button(A.i18n.cancel, '', function () { clear(); count.disabled = false; count.focus(); });
		}).catch(fail);

		function run(todo) {
			var left = 0, chain = Promise.resolve();
			clear();
			var now = line('');
			line(A.i18n.pageStay, 'description');
			todo.forEach(function (l) {
				var done = 0;
				var show = function () { now.textContent = fmt(A.i18n.pageRun, l.name, num(done), num(l.ids.length)); };
				chain = chain.then(show);
				for (var i = 0; i < l.ids.length; i += 40) {
					(function (ids) {
						chain = chain.then(function () { return api('/machine', { lang: l.code, ids: ids, missing: true }); }).then(function (r) {
							left += ids.filter(function (id) { return !r.translations[id]; }).length;
							done += ids.length;
							show();
						});
					})(l.ids.slice(i, i + 40));
				}
			});
			chain.then(function () {
				clear();
				line(left ? fmt(A.i18n.pageNotAll, num(left)) : A.i18n.pageDone, left ? 'tdp-err' : '');
				count.disabled = false;
			}).catch(fail);
		}
	});

	/* Engine test. */
	var test = document.getElementById('tdp-test-engine');
	if (test) {
		test.addEventListener('click', function () {
			var out = document.getElementById('tdp-test-result');
			var sel = document.getElementById('tdp-engine');
			var spin = document.getElementById('tdp-test-spin');
			out.textContent = A.i18n.working;
			if (spin) { spin.classList.add('is-active'); }
			api('/test-engine', { engine: sel ? sel.value : '' }).then(function (r) {
				out.textContent = '✔ ' + r.lang.toUpperCase() + ': ' + r.translation;
			}).catch(function (e) { out.textContent = '✖ ' + e.message; })
				.then(function () { if (spin) { spin.classList.remove('is-active'); } });
		});
	}

	/* Unsaved edits in the list: mark the box until it is saved. */
	document.addEventListener('input', function (e) {
		if (e.target.classList && e.target.classList.contains('tdp-ta')) {
			e.target.classList.add('is-dirty');
			var m = e.target.closest('.tdp-inline').querySelector('.tdp-msg');
			m.textContent = A.i18n.unsaved; m.classList.remove('tdp-err');
		}
	});

	/* Language picker in settings: live count, clear selection. */
	var boxes = document.querySelectorAll('.tdp-lang input[type=checkbox]');
	var cnt = document.querySelector('.tdp-lang-count');
	var updateCount = function () {
		if (!cnt) { return; }
		var n = document.querySelectorAll('.tdp-lang input:checked').length;
		cnt.textContent = fmt(A.i18n.langCount, n);
	};
	if (boxes.length) {
		Array.prototype.forEach.call(boxes, function (b) { b.addEventListener('change', updateCount); });
		updateCount();
		var clr = document.querySelector('.tdp-lang-clear');
		if (clr) { clr.addEventListener('click', function () { Array.prototype.forEach.call(boxes, function (b) { b.checked = false; }); updateCount(); }); }
	}

	/* Language filter in settings. */
	var lf = document.querySelector('.tdp-lang-filter');
	if (lf) {
		/* Enter in the search box must not send the form. */
		lf.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
		lf.addEventListener('input', function () {
			var q = lf.value.trim().toLowerCase();
			var more = document.querySelector('.tdp-lang-more');
			if (more) { more.open = !!q; }
			document.querySelectorAll('.tdp-lang').forEach(function (l) {
				l.style.display = !q || l.getAttribute('data-name').indexOf(q) !== -1 ? '' : 'none';
			});
		});
	}
})();
