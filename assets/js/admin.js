/*
 * Viusoko Migration: admin controller.
 * Scoped to the .vwpm root. Vanilla JS, no dependencies.
 */
(function () {
	'use strict';
	var D = window.VWPM;
	var root = document.querySelector('.vwpm');
	if (!D || !root) { return; }
	var T = D.i18n;

	/* ------------------------------------------------------------ helpers */
	function $(s, c) { return (c || root).querySelector(s); }
	function $$(s, c) { return Array.prototype.slice.call((c || root).querySelectorAll(s)); }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function icon(n, cls) { return '<svg class="vwpm-i ' + (cls || '') + '" aria-hidden="true"><use href="#vi-' + n + '"></use></svg>'; }
	function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
	function bytes(b) {
		b = Number(b) || 0; var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
		while (b >= 1024 && i < 4) { b /= 1024; i++; }
		return (i === 0 ? Math.round(b) : b.toFixed(1)) + ' ' + u[i];
	}
	function dur(s) {
		s = Math.max(0, Math.round(s));
		if (s < 60) { return s + ' ' + T.seconds; }
		if (s < 3600) { return Math.floor(s / 60) + ' ' + T.minutes + ' ' + (s % 60) + ' ' + T.seconds; }
		return Math.floor(s / 3600) + ' ' + T.hours + ' ' + Math.floor((s % 3600) / 60) + ' ' + T.minutes;
	}
	function on(el, ev, fn) { if (el) { el.addEventListener(ev, fn); } }

	function form(data) {
		var fd = new FormData();
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (Array.isArray(v)) { v.forEach(function (x) { fd.append(k + '[]', x); }); }
			else if (v !== undefined && v !== null) { fd.append(k, v); }
		});
		return fd;
	}
	/** Authenticated admin-ajax call. */
	function api(action, data, opts) {
		var fd = form(Object.assign({ action: 'viusoko_wpm_' + action, _wpnonce: D.nonce }, data || {}));
		if (opts && opts.blob) { fd.append('chunk', opts.blob, 'chunk.bin'); }
		return fetch(D.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
			return r.text().then(function (t) {
				var j; try { j = JSON.parse(t); } catch (e) { var err = new Error(T.error); err.status = r.status; throw err; }
				if (!j.success) { var e2 = new Error((j.data && j.data.message) || T.error); e2.data = j.data || {}; e2.status = r.status; throw e2; }
				return j.data;
			});
		});
	}

	function toast(msg, type) {
		var box = $('#vwpm-toasts'); if (!box) { return null; }
		var t = document.createElement('div');
		t.className = 'vwpm-toast vwpm-toast--' + (type || 'ok');
		t.innerHTML = (type === 'busy' ? '<span class="vwpm-spin" aria-hidden="true"></span>' : icon(type === 'err' ? 'alert' : 'check')) + '<span>' + esc(msg) + '</span>';
		box.appendChild(t);
		if (type !== 'busy') { toastExpire(t, type); }
		return t;
	}
	function toastExpire(t, type) {
		setTimeout(function () { t.style.opacity = '0'; t.style.transition = 'opacity .3s'; setTimeout(function () { t.remove(); }, 320); }, type === 'err' ? 7000 : 3800);
	}
	/* Replace a "busy" toast with the real outcome, only once the server has answered. */
	function toastSettle(t, msg, type) {
		if (!t || !t.parentNode) { return toast(msg, type); }
		t.className = 'vwpm-toast vwpm-toast--' + (type || 'ok');
		t.innerHTML = icon(type === 'err' ? 'alert' : 'check') + '<span>' + esc(msg) + '</span>';
		toastExpire(t, type);
		return t;
	}
	function setBusy(b, state) { if (b) { b.classList.toggle('is-busy', !!state); b.setAttribute('aria-busy', state ? 'true' : 'false'); } }

	function modal(o) {
		return new Promise(function (resolve) {
			var m = document.createElement('div');
			m.className = 'vwpm-modal'; m.setAttribute('role', 'dialog'); m.setAttribute('aria-modal', 'true');
			var typed = o.typeWord ? '<div class="vwpm-modal__type"><label class="vwpm-field"><span>' + esc(T.typeToConfirm.replace('%s', o.typeWord)) + '</span><input class="vwpm-input" type="text" autocomplete="off" spellcheck="false"></label></div>' : '';
			m.innerHTML = '<div class="vwpm-modal__box"><div class="vwpm-modal__ic ' + (o.danger ? 'vwpm-modal__ic--danger' : '') + '">' + icon(o.icon || 'alert') + '</div><h3>' + esc(o.title) + '</h3><p>' + esc(o.body || '') + '</p>' + (o.html || '') + typed +
				'<div class="vwpm-modal__act"><button type="button" class="vwpm-btn" data-no>' + esc(o.no || T.cancel) + '</button><button type="button" class="vwpm-btn ' + (o.danger ? 'vwpm-btn--danger' : 'vwpm-btn--primary') + '" data-yes ' + (o.typeWord ? 'disabled' : '') + '>' + esc(o.yes || T.confirm) + '</button></div></div>';
			root.appendChild(m);
			var yes = $('[data-yes]', m), inp = $('input', m);
			function close(v) { document.removeEventListener('keydown', key); m.remove(); resolve(v); }
			function key(e) { if (e.key === 'Escape') { close(false); } }
			document.addEventListener('keydown', key);
			on(yes, 'click', function () { close(true); });
			on($('[data-no]', m), 'click', function () { close(false); });
			on(m, 'click', function (e) { if (e.target === m) { close(false); } });
			if (inp) { on(inp, 'input', function () { yes.disabled = inp.value.trim() !== o.typeWord; }); inp.focus(); } else { yes.focus(); }
		});
	}

	/* -------------------------------------------------------------- theme */
	function applyTheme(t) { root.setAttribute('data-theme', t); }
	(function theme() {
		var saved = null; try { saved = localStorage.getItem('vwpm-theme'); } catch (e) { /* ignore */ }
		if (saved === 'light' || saved === 'dark') { applyTheme(saved); }
		$$('[data-theme-set]').forEach(function (b) {
			on(b, 'click', function () { var v = b.getAttribute('data-theme-set'); applyTheme(v); try { localStorage.setItem('vwpm-theme', v); } catch (e) { /* ignore */ } });
		});
	}());

	/* ------------------------------------------------------ job overlay */
	var Job = { s: null, id: null, token: null, running: false, ov: null, lastPct: 0, useAjax: false, poll: null, t0: 0, hidden: false };

	function stageLabel(s, key) {
		var map = (s.type === 'import' || s.type === 'restore') ? T.stageImport : T.stage;
		return map[key] || key;
	}
	function buildOverlay() {
		var ov = document.createElement('div');
		ov.className = 'vwpm-overlay'; ov.setAttribute('role', 'dialog'); ov.setAttribute('aria-modal', 'true'); ov.setAttribute('aria-live', 'polite');
		ov.innerHTML = '<div class="vwpm-ov"><div class="vwpm-ov__main" data-main></div><div class="vwpm-ov__side"><h4>' + esc(T.stages) + '</h4><ol class="vwpm-steps" data-steps></ol><details class="vwpm-logbox"><summary>' + esc('Details') + '</summary><pre data-log></pre></details></div></div>';
		root.appendChild(ov);
		return ov;
	}
	function logoSvg() {
		return '<div class="vwpm-logoanim"><svg viewBox="0 0 76 76" aria-hidden="true"><circle class="ring2" cx="38" cy="38" r="33"/><circle class="ring" cx="38" cy="38" r="33"/><path class="v" d="M26 27l12 24 12-24"/></svg></div>';
	}
	function openJob(id, token, snap) {
		if (Job.running && Job.id === id) { showOverlay(); return; }
		Job.running = false;
		Job.id = id; Job.token = token; Job.s = snap || null; Job.lastPct = 0; Job.running = true; Job.t0 = Date.now(); Job.hidden = false;
		var old = $('.vwpm-overlay'); if (old) { old.remove(); }
		Job.ov = buildOverlay();
		var b = $('#vwpm-banner'); if (b) { b.innerHTML = ''; }
		document.documentElement.style.overflow = 'hidden';
		renderRunning(snap || { type: 'export', phases: [], percent: 0, counters: {}, unit: {}, status: 'pending' });
		drive();
	}
	function renderRunning(s) {
		var ov = Job.ov; if (!ov) { return; }
		var main = $('[data-main]', ov);
		var pct = Math.max(Job.lastPct, Number(s.percent) || 0); Job.lastPct = pct;
		var existing = $('[data-pct]', main);
		if (!existing) {
			main.innerHTML = '<div class="vwpm-ov__head">' + logoSvg() + '<div><div class="vwpm-ov__op" data-op></div><div class="vwpm-ov__stage" data-stage></div></div></div>' +
				'<div class="vwpm-ov__pct"><span data-pct>0</span><small>%</small></div>' +
				'<div class="vwpm-pbar" role="progressbar" aria-valuemin="0" aria-valuemax="100"><div class="vwpm-pbar__fill" data-fill></div><div class="vwpm-pbar__handle" data-handle></div></div>' +
				'<div class="vwpm-ov__item" data-item></div><div class="vwpm-stats" data-stats></div>' +
				'<div class="vwpm-ov__note" data-note></div>' +
				'<div class="vwpm-ov__actions"><button type="button" class="vwpm-btn" data-hide>' + esc(T.background) + '</button><button type="button" class="vwpm-btn vwpm-btn--danger-o" data-cancel>' + esc(T.cancel) + '</button></div>';
			on($('[data-hide]', main), 'click', hideOverlay);
			on($('[data-cancel]', main), 'click', cancelJob);
		}
		$('[data-op]', main).textContent = T.op[s.type] || '';
		var status = s.status;
		$('[data-stage]', main).textContent = (status === 'pending') ? T.working : stageLabel(s, s.phase || (s.phases[s.phases.length - 1] || {}).key);
		$('[data-pct]', main).textContent = pct >= 100 ? '100' : pct.toFixed(pct < 10 ? 1 : 0);
		$('[data-fill]', main).style.width = pct + '%';
		$('[data-handle]', main).style.left = 'calc(' + Math.min(pct, 100) + '% - ' + (pct * 0.08) + 'px)';
		$('.vwpm-pbar', main).setAttribute('aria-valuenow', Math.round(pct));
		$('[data-item]', main).textContent = s.item || '';
		var c = s.counters || {}, u = s.unit || {}, st = [];
		if (c.files_total > 0) { st.push([T.files, Number(c.files_done || 0).toLocaleString() + ' / ' + Number(c.files_total).toLocaleString()]); }
		if (c.tables_total > 0) { st.push([T.tables, (c.tables_done || 0) + ' / ' + c.tables_total]); }
		if (c.bytes_done > 0) { st.push([T.data, bytes(c.bytes_done) + (c.bytes_total > 0 ? ' / ' + bytes(c.bytes_total) : '')]); }
		var byteStage = ['database', 'files', 'verify', 'extract', 'package', 'validate', 'urls'].indexOf(s.phase) >= 0;
		if (s.speed && byteStage && s.phase !== 'urls') { st.push([T.speed, bytes(s.speed) + '/s']); }
		if (s.eta) { st.push([T.timeLeft, dur(s.eta)]); }
		st.push([T.elapsed, dur(Math.max(s.elapsed || 0, (Date.now() - Job.t0) / 1000))]);
		$('[data-stats]', main).innerHTML = st.map(function (x) { return '<div class="vwpm-stat"><span>' + esc(x[0]) + '</span><b>' + esc(x[1]) + '</b></div>'; }).join('');
		var note = $('[data-note]', main);
		note.className = 'vwpm-ov__note' + (s.critical ? ' is-crit' : '');
		note.innerHTML = s.critical ? icon('alert') + '<span>' + esc(T.critical) + '</span>' : icon('info') + '<span>' + esc(T.backgroundNote) + '</span>';
		var cb = $('[data-cancel]', main);
		cb.disabled = !s.can_cancel || !!s.cancel_asked; cb.title = s.critical ? T.cancelLocked : '';
		cb.textContent = s.cancel_asked ? T.cancelling : T.cancel;
		window.onbeforeunload = s.critical ? function (e) { e.preventDefault(); e.returnValue = ''; return ''; } : null;
		var steps = $('[data-steps]', ov);
		steps.innerHTML = (s.phases || []).map(function (p) {
			var cls = p.status === 'done' ? 'is-done' : (p.status === 'skipped' ? 'is-skip' : (p.key === s.phase && s.status !== 'failed' ? 'is-active' : (p.key === s.phase && s.status === 'failed' ? 'is-failed' : '')));
			return '<li class="' + cls + '"><span class="dot">' + icon('check') + '</span>' + esc(stageLabel(s, p.key)) + '</li>';
		}).join('');
		$('[data-log]', ov).textContent = (s.log || []).join('\n');
	}
	function hideOverlay() {
		if (!Job.ov) { return; }
		Job.hidden = true; Job.ov.hidden = true; document.documentElement.style.overflow = '';
		var b = $('#vwpm-banner');
		if (b && Job.running) {
			b.innerHTML = '<div class="vwpm-callout vwpm-callout--info">' + icon('bolt') + '<div><strong>' + esc(T.op[(Job.s || {}).type] || T.working) + '</strong> <span class="vwpm-link" style="display:inline" data-show-job role="button" tabindex="0">' + esc(T.viewProgress) + '</span></div></div>';
			on($('[data-show-job]', b), 'click', showOverlay);
		}
	}
	function showOverlay() { if (Job.ov) { Job.ov.hidden = false; Job.hidden = false; document.documentElement.style.overflow = 'hidden'; var b = $('#vwpm-banner'); if (b) { b.innerHTML = ''; } } }
	function closeOverlay() {
		if (Job.ov) { Job.ov.remove(); Job.ov = null; }
		document.documentElement.style.overflow = ''; window.onbeforeunload = null;
		var b = $('#vwpm-banner'); if (b) { b.innerHTML = ''; }
	}

	/** Talk to a running job through admin-ajax (token-authenticated). */
	function jobCall(op, extra) {
		var data = Object.assign({ job: Job.id, token: Job.token, op: op, _wpnonce: D.nonce }, extra || {});
		function viaAjax() {
			var fd = form(Object.assign({ action: 'viusoko_wpm_' + op }, data));
			return fetch(D.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(parse);
		}
		function parse(r) {
			return r.text().then(function (t) {
				var j; try { j = JSON.parse(t); } catch (e) { var x = new Error('bad'); x.status = r.status; x.fallback = true; throw x; }
				if (!j.success) { var y = new Error((j.data && j.data.message) || 'error'); y.status = r.status; y.fatal = r.status === 403; throw y; }
				return j.data;
			});
		}
		return viaAjax();
	}
	function drive() {
		if (Job.poll) { clearInterval(Job.poll); }
		Job.poll = setInterval(function () {
			if (!Job.running) { return; }
			jobCall('status').then(function (s) { if (Job.running && s && s.status && ['completed', 'failed', 'cancelled'].indexOf(s.status) < 0) { Job.s = s; renderRunning(s); } }).catch(function () { /* the tick loop reports connection problems */ });
		}, 1200);
		(async function loop() {
			var fails = 0;
			while (Job.running) {
				try {
					var s = await jobCall('tick', { budget: Math.max(2, Math.min(D.maxTime || 15, 6)) });
					fails = 0;
					Job.s = s;
					if (s.finished || ['completed', 'failed', 'cancelled'].indexOf(s.status) >= 0) { finish(s); return; }
					renderRunning(s);
					await sleep(s.busy ? 1000 : 120);
				} catch (e) {
					if (e.fatal) {
						// The job may have finished and been cleaned up; ask the server what is running now.
						Job.running = false; clearInterval(Job.poll);
						var again = await api('active_job').catch(function () { return null; });
						if (again && again.job) { openJob(again.job, again.token, again.snapshot); } else { toast(e.message, 'err'); closeOverlay(); }
						return;
					}
					fails++;
					var note = Job.ov && $('[data-note]', Job.ov);
					if (note) { note.className = 'vwpm-ov__note is-crit'; note.innerHTML = icon('alert') + '<span>' + esc(T.connLost) + '</span>'; }
					await sleep(Math.min(8000, 1000 * fails));
				}
			}
		}());
	}
	function cancelJob() {
		modal({ title: T.cancel + '?', body: '', yes: T.yes, no: T.no, danger: true }).then(function (ok) {
			if (!ok) { return; }
			jobCall('cancel').then(function (s) { Job.s = s; renderRunning(s); }).catch(function (e) { toast(e.message, 'err'); });
		});
	}

	function finish(s) {
		Job.running = false; clearInterval(Job.poll); window.onbeforeunload = null; Job.s = s;
		var ov = Job.ov; if (!ov) { return; }
		if (Job.hidden) { ov.hidden = false; document.documentElement.style.overflow = 'hidden'; }
		var b = $('#vwpm-banner'); if (b) { b.innerHTML = ''; }
		var main = $('[data-main]', ov);
		ov.className = 'vwpm-overlay vwpm-ov--done';
		renderRunning(Object.assign({}, s, { percent: s.status === 'completed' ? 100 : s.percent }));
		var r = s.result || {}, html = '', actions = '';
		var isImport = (s.type === 'import' || s.type === 'restore');
		if (s.status === 'completed') {
			var facts = '';
			if (r.package_size) { facts += '<div>' + esc(T.downloadPkg.split(' ')[0] === 'Download' ? 'Package size' : 'Package') + '<b>' + esc(bytes(r.package_size)) + '</b></div>'; }
			if (r.files !== undefined) { facts += '<div>' + esc(T.files) + '<b>' + Number(r.files).toLocaleString() + '</b></div>'; }
			if (r.tables !== undefined) { facts += '<div>' + esc(T.tables) + '<b>' + r.tables + '</b></div>'; }
			facts += '<div>' + esc(T.elapsed) + '<b>' + esc(dur(s.elapsed)) + '</b></div>';
			html = '<div class="vwpm-result"><div class="vwpm-result__ic">' + icon('check') + '</div><h3>' + esc(T.okTitle) + '</h3><p>' + esc(T.op[s.type] || '') + '.</p><div class="vwpm-result__facts">' + facts + '</div>' +
				(r.sha256 ? '<div class="vwpm-sha">SHA-256: ' + esc(r.sha256) + '</div>' : '') +
				(isImport && r.recovery_id ? '<p>' + esc(T.recoveryNote) + '</p>' : '') + (isImport && r.relogin ? '<p>' + esc(T.reloginNote) + '</p>' : '') +
				(s.warnings ? '<p>' + esc(T.warnings.replace('%s', s.warnings)) + '</p>' : '') +
				'<div class="vwpm-ov__actions" data-acts></div></div>';
			main.innerHTML = html;
			var acts = $('[data-acts]', main);
			if (!isImport && r.package_id) { addLinkBtn(acts, T.downloadPkg, 'download', 'package', r.package_id, true); }
			if (isImport) { addBtn(acts, r.relogin ? T.loginNew : T.openSite, r.relogin ? (r.home ? r.home.replace(/\/$/, '') + '/wp-login.php' : D.urls.login) : (r.home || D.urls.home), true, 'external'); }
			addLinkBtn(acts, T.downloadLog, 'file', 'log', s.id, false);
			addBtn(acts, isImport ? T.close : T.viewHistory, isImport ? '' : D.urls.history, false, 'check', isImport ? function () { location.reload(); } : null);
		} else if (s.status === 'cancelled') {
			main.innerHTML = '<div class="vwpm-result vwpm-result--cancel"><div class="vwpm-result__ic">' + icon('x') + '</div><h3>' + esc(T.cancelTitle) + '</h3><p>' + esc(T.failSafe) + '</p><div class="vwpm-ov__actions" data-acts></div></div>';
			addBtn($('[data-acts]', main), T.close, '', true, 'check', function () { location.reload(); });
		} else {
			var e = s.error || {}, done = [], todo = [];
			(s.phases || []).forEach(function (p) { (p.status === 'done' ? done : (p.status === 'skipped' ? [] : todo)).push(stageLabel(s, p.key)); });
			var unsafe = isImport && ['apply', 'cleanup', 'checks', 'complete'].indexOf(e.phase) >= 0;
			main.innerHTML = '<div class="vwpm-result vwpm-result--fail"><div class="vwpm-result__ic">' + icon('x') + '</div><h3>' + esc(T.failTitle) + '</h3><p><strong>' + esc(e.message || T.error) + '</strong></p>' + (e.hint ? '<p>' + esc(e.hint) + '</p>' : '') +
				'<div class="vwpm-result__list"><div><b>' + esc(T.failDone) + '</b><ul>' + (done.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') || '<li>—</li>') + '</ul></div><div><b>' + esc(T.failNotDone) + '</b><ul>' + todo.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></div></div>' +
				'<p>' + esc(unsafe ? T.failUnsafe : (isImport ? T.failSafe : '')) + '</p><div class="vwpm-ov__actions" data-acts></div></div>';
			var a2 = $('[data-acts]', main);
			addBtn(a2, T.retry, '', true, 'refresh', function () {
				jobCall('retry').then(function () { ov.className = 'vwpm-overlay'; Job.running = true; Job.lastPct = 0; renderRunning(Object.assign({}, s, { status: 'processing' })); drive(); }).catch(function (x) { toast(x.message, 'err'); });
			});
			addBtn(a2, T.discard, '', false, 'trash', function () { jobCall('cancel').then(function () { location.reload(); }).catch(function (x) { toast(x.message, 'err'); }); });
			addLinkBtn(a2, T.downloadLog, 'file', 'log', s.id, false);
		}
	}
	function addBtn(parent, label, href, primary, ic, fn) {
		var el = document.createElement(href ? 'a' : 'button');
		el.className = 'vwpm-btn' + (primary ? ' vwpm-btn--primary' : ''); el.innerHTML = icon(ic) + esc(label);
		if (href) { el.href = href; } else { el.type = 'button'; }
		if (fn) { on(el, 'click', fn); }
		parent.appendChild(el); return el;
	}
	function addLinkBtn(parent, label, ic, kind, id, primary) {
		var el = addBtn(parent, label, '', primary, ic);
		on(el, 'click', function () { api('link', { kind: kind, id: id }).then(function (d) { window.location.href = d.url; }).catch(function () { toast(T.error + ' (' + T.downloadLog + ': ' + (kind === 'log' ? D.urls.history : '') + ')', 'err'); }); });
	}
	function startJob(action, data, btn) {
		if (btn) { btn.disabled = true; setBusy(btn, true); }
		return api(action, data).then(function (d) { setBusy(btn, false); openJob(d.job, d.token, d.snapshot); }).catch(function (e) {
			setBusy(btn, false);
			if (e.data && e.data.active_job) { toast(T.busy, 'err'); resumeActive(); } else { toast(e.message + (e.data && e.data.hint ? ' ' + e.data.hint : ''), 'err'); }
			if (btn) { btn.disabled = false; }
		});
	}
	function resumeActive() {
		return api('active_job').then(function (d) { if (d && d.job) { openJob(d.job, d.token, d.snapshot); } }).catch(function () { /* nothing running */ });
	}

	/* -------------------------------------------------- system report UI */
	function renderChecks(el, list) {
		el.innerHTML = list.map(function (c) {
			var ic = c.status === 'pass' ? 'check' : (c.status === 'fail' ? 'x' : (c.status === 'warn' ? 'alert' : 'info'));
			return '<div class="vwpm-chk vwpm-chk--' + esc(c.status) + '"><span class="vwpm-chk__ic">' + icon(ic) + '</span><div class="vwpm-chk__t"><strong>' + esc(c.label) + '</strong>' + ((c.status === 'fail' || c.status === 'warn') && (c.hint || c.message) ? '<small>' + esc(c.hint || c.message) + '</small>' : '') + (c.message && c.status !== 'fail' && c.status !== 'warn' ? '<small>' + esc(c.message) + '</small>' : '') + '</div>' + (c.value ? '<span class="vwpm-chk__v">' + esc(c.value) + '</span>' : '') + '</div>';
		}).join('');
	}

	/* ------------------------------------------------------------- views */
	var views = {};

	views.dashboard = function () {
		function paint(d) {
			var total = d.install + d.db;
			var t = $('#vwpm-total'); if (t) { t.textContent = bytes(total); }
			var f = Math.max(0, d.install - d.uploads);
			var e = $('#vwpm-sz-files'); if (e) { e.textContent = bytes(f); }
			e = $('#vwpm-sz-uploads'); if (e) { e.textContent = bytes(d.uploads); }
			e = $('#vwpm-m-install'); if (e) { e.textContent = bytes(d.install); }
			e = $('#vwpm-m-uploads'); if (e) { e.textContent = bytes(d.uploads); }
			var m = $('#vwpm-meter'); if (m && total) {
				$('.vwpm-meter__seg--files', m).style.width = (100 * f / total) + '%';
				var up = $('.vwpm-meter__seg--uploads', m); up.style.left = (100 * f / total) + '%'; up.style.width = (100 * d.uploads / total) + '%';
				$('.vwpm-meter__fill', m).style.width = '100%'; $('.vwpm-meter__handle', m).style.left = 'calc(100% - 16px)';
			}
		}
		var running = false;
		async function measure(reset) {
			if (running) { return; } running = true;
			var t = $('#vwpm-total'); if (t) { t.textContent = T.calculating; }
			var first = !!reset;
			try {
				while (true) {
					var d = await api('measure', { reset: first ? 1 : 0 }); first = false;
					if (d.done) { paint(d); break; }
					if (t) { t.textContent = T.calculating + ' ' + Number(d.scanned).toLocaleString(); }
				}
			} catch (e) { toast(e.message, 'err'); }
			running = false;
		}
		var sz = D.sizes || {};
		if (!sz.install || (Date.now() / 1000 - (sz.time || 0)) > 6 * 3600) { measure(false); }
		on($('#vwpm-remeasure'), 'click', function () { measure(true); });
		$$('[data-quick-backup]').forEach(function (b) {
			on(b, 'click', function () { startJob('start_export', { type: b.getAttribute('data-quick-backup'), purpose: 'backup' }, b); });
		});
	};

	views.export = function () {
		var typeBox = $('#vwpm-ex-type'), custom = $('#vwpm-ex-custom'), loaded = false;
		function type() { return ($('input[name="ex_type"]:checked', typeBox) || {}).value || 'full'; }
		function sync() {
			$$('.vwpm-choice', typeBox).forEach(function (c) { c.classList.toggle('is-on', $('input', c).checked); });
			var isC = type() === 'custom'; custom.hidden = !isC; $('#vwpm-ex-n3').textContent = isC ? '3' : '2';
			if (isC && !loaded) { loaded = true; loadLists(); }
		}
		function loadLists() {
			api('lists').then(function (d) {
				$('#vwpm-folders').innerHTML = d.folders.map(function (f) { return '<label class="vwpm-pick"><input type="checkbox" value="' + esc(f.path) + '"><span>' + esc(f.label) + '</span></label>'; }).join('');
				$('#vwpm-tables').innerHTML = d.tables.map(function (t) { return '<label class="vwpm-pick"><input type="checkbox" value="' + esc(t.name) + '" ' + (t.prefixed ? '' : 'data-np="1"') + '><span>' + esc(t.name) + '</span><small>' + esc(t.size) + '</small></label>'; }).join('');
			}).catch(function (e) { toast(e.message, 'err'); });
		}
		$$('input[name="ex_type"]', typeBox).forEach(function (i) { on(i, 'change', sync); }); sync();
		$$('[data-filter]').forEach(function (inp) {
			on(inp, 'input', function () { var q = inp.value.toLowerCase(); $$('.vwpm-pick', $(inp.getAttribute('data-filter'))).forEach(function (p) { p.style.display = p.textContent.toLowerCase().indexOf(q) >= 0 ? '' : 'none'; }); });
		});
		function sys() {
			var el = $('#vwpm-sys'); el.innerHTML = '<div class="vwpm-skeleton"></div>';
			api('system').then(function (d) { renderChecks(el, d.checks); }).catch(function (e) { el.innerHTML = '<p class="vwpm-note">' + esc(e.message) + '</p>'; });
		}
		sys(); on($('#vwpm-sys-refresh'), 'click', sys);
		on($('#vwpm-ex-start'), 'click', function () {
			var t = type(), data = {
				type: t, purpose: 'export', include_core: $('#ex_core').checked ? 1 : 0,
				include_other_tables: $('#ex_other_tables').checked ? 1 : 0, exclude_dirs: $('#ex_exdirs').value, exclude_tables: $('#ex_extables').value, label: $('#ex_label').value
			};
			if (t === 'custom') {
				data.folders = $$('input:checked', $('#vwpm-folders')).map(function (i) { return i.value; });
				data.tables = $$('input:checked', $('#vwpm-tables')).map(function (i) { return i.value; });
				if (!data.folders.length && !data.tables.length) { toast(T.noItems, 'err'); return; }
			}
			startJob('start_export', data, this);
		});
	};

	views.import = function () {
		var S = { pkg: null, info: null, mode: 'full' };
		var s1 = $('#vwpm-im-s1'), s2 = $('#vwpm-im-s2'), s3 = $('#vwpm-im-s3');
		$$('[data-im-tab]').forEach(function (b) {
			on(b, 'click', function () {
				$$('[data-im-tab]').forEach(function (x) { x.classList.toggle('is-on', x === b); });
				var up = b.getAttribute('data-im-tab') === 'upload'; $('#vwpm-im-upload').hidden = !up; $('#vwpm-im-existing').hidden = up;
			});
		});
		var drop = $('#vwpm-drop'), file = $('#vwpm-file');
		on(drop, 'click', function () { file.click(); });
		on(drop, 'keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); file.click(); } });
		['dragenter', 'dragover'].forEach(function (ev) { on(drop, ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
		['dragleave', 'drop'].forEach(function (ev) { on(drop, ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
		on(drop, 'drop', function (e) { if (e.dataTransfer.files[0]) { upload(e.dataTransfer.files[0]); } });
		on(file, 'change', function () { if (file.files[0]) { upload(file.files[0]); } });

		async function upload(f) {
			if (!/\.vwm$/i.test(f.name)) { toast(T.wrongFile, 'err'); return; }
			var box = $('#vwpm-upl'), bar = $('#vwpm-upl-bar'), pct = $('#vwpm-upl-pct'), msg = $('#vwpm-upl-msg');
			box.hidden = false; $('#vwpm-upl-name').textContent = f.name; bar.style.width = '0'; pct.textContent = '0%'; msg.textContent = T.uploading + '…';
			try {
				var init = await api('upload_init', { name: f.name, size: f.size });
				var id = init.upload_id, chunk = init.chunk_size, off = 0, t0 = Date.now();
				while (off < f.size) {
					var blob = f.slice(off, Math.min(f.size, off + chunk)), ok = false, tries = 0;
					while (!ok) {
						try {
							var r = await api('upload_chunk', { upload_id: id, offset: off }, { blob: blob });
							off = r.received; ok = true;
						} catch (e) {
							tries++;
							if (tries > 6 || (e.status && e.status < 500 && e.status !== 0 && !(e.data && e.data.received !== undefined))) { throw e; }
							if (e.data && e.data.received !== undefined) { off = e.data.received; break; }
							await sleep(800 * tries);
							try { var st = await api('upload_status', { upload_id: id }); off = st.received; break; } catch (e2) { /* retry */ }
						}
					}
					var p = Math.min(100, 100 * off / f.size); bar.style.width = p + '%'; pct.textContent = Math.floor(p) + '%';
					msg.textContent = bytes(off) + ' / ' + bytes(f.size) + ' · ' + bytes(off / Math.max(1, (Date.now() - t0) / 1000)) + '/s';
				}
				msg.textContent = T.checking;
				var fin = await api('upload_finish', { upload_id: id });
				msg.textContent = T.uploadDone; validate(fin.package_id);
			} catch (e) { msg.textContent = e.message + (e.data && e.data.hint ? ' ' + e.data.hint : ''); toast(e.message, 'err'); }
		}
		on($('#vwpm-im-use'), 'click', function () { var r = $('input[name="im_pkg"]:checked'); if (!r) { toast(T.selectFile, 'err'); return; } validate(r.value); });

		function validate(id) {
			api('validate_package', { package_id: id }).then(function (d) {
				S.pkg = id; S.info = d; s1.hidden = true; s2.hidden = false; s3.hidden = false;
				var u = d.url_change;
				$('#vwpm-im-flow').innerHTML = '<div class="vwpm-flow__box"><span>' + esc('From') + '</span><strong>' + esc(d.source.url || '?') + '</strong><small>WordPress ' + esc(d.source.wp) + ' · PHP ' + esc(d.source.php) + '</small></div><div class="vwpm-flow__arrow">' + icon('arrow') + '</div><div class="vwpm-flow__box"><span>' + esc('To (this website)') + '</span><strong>' + esc(d.dest.url) + '</strong><small>WordPress ' + esc(d.dest.wp) + ' · PHP ' + esc(d.dest.php) + '</small></div>';
				var p = d.package;
				$('#vwpm-im-facts').innerHTML = [[T.files, Number(p.files).toLocaleString()], [T.tables, p.tables], ['Package', p.size_h], [T.files + ' (data)', p.bytes_h]].map(function (x) { return '<div class="vwpm-fact"><span>' + esc(x[0]) + '</span><b>' + esc(x[1]) + '</b></div>'; }).join('');
				var comps = $('#vwpm-im-comps');
				comps.innerHTML = d.components.map(function (c) { return '<label class="vwpm-comp ' + (c.available ? '' : 'is-off') + '"><input type="checkbox" value="' + esc(c.key) + '" ' + (c.available && c.default ? 'checked' : '') + ' ' + (c.available ? '' : 'disabled') + '><span>' + esc(c.label) + '</span></label>'; }).join('');
				renderChecks($('#vwpm-im-checks'), d.checks.concat([{ status: u.changes ? 'info' : 'pass', label: 'Website address', message: u.changes ? u.from + ' → ' + u.to + ' (updated everywhere automatically)' : 'Unchanged' }]));
				modeHelp(); $('#vwpm-im-start').disabled = !($('#im_confirm').checked && d.can_start);
				if (!d.can_start) { toast(T.error, 'err'); }
				window.scrollTo({ top: 0, behavior: 'smooth' });
			}).catch(function (e) { toast(e.message + (e.data && e.data.hint ? ' ' + e.data.hint : ''), 'err'); $('#vwpm-upl-msg') && ($('#vwpm-upl-msg').textContent = e.message); });
		}
		function modeHelp() {
			var h = { full: 'Database, plugins, themes, media and other files are replaced. This site’s WordPress core files and wp-config.php are kept.', database: 'Only the database (posts, pages, users, orders and settings) is replaced. Files stay as they are.', files: 'Only files are replaced. The database stays as it is.', selected: 'Tick exactly the parts you want to replace.' };
			$('#vwpm-im-modehelp').textContent = h[S.mode]; $('#vwpm-im-comps').hidden = S.mode !== 'selected';
		}
		$$('#vwpm-im-mode .vwpm-seg__b').forEach(function (b) { on(b, 'click', function () { S.mode = b.getAttribute('data-mode'); $$('#vwpm-im-mode .vwpm-seg__b').forEach(function (x) { x.classList.toggle('is-on', x === b); }); modeHelp(); }); });
		on($('#im_confirm'), 'change', function () { $('#vwpm-im-start').disabled = !(this.checked && S.info && S.info.can_start); });
		on($('#vwpm-im-back'), 'click', function () { s1.hidden = false; s2.hidden = true; s3.hidden = true; });
		on($('#vwpm-im-start'), 'click', function () {
			var comps = S.mode === 'selected' ? $$('input:checked', $('#vwpm-im-comps')).map(function (i) { return i.value; }) : [];
			if (S.mode === 'selected' && !comps.length) { toast(T.noItems, 'err'); return; }
			var btn = this;
			modal({ title: T.importTitle, body: T.importBody, danger: true, icon: 'alert', yes: T.importTitle.replace('?', ''), typeWord: T.replaceWord }).then(function (ok) {
				if (!ok) { return; }
				startJob('start_import', { package_id: S.pkg, mode: S.mode, components: comps, replace_urls: $('#im_urls').checked ? 1 : 0, www_equiv: $('#im_www').checked ? 1 : 0, expected_sha256: $('#im_sha').value, confirm: 1, purpose: 'import' }, btn);
			});
		});
		var pre = new URLSearchParams(location.search).get('package');
		if (pre) { validate(pre); }
	};

	views.backups = function () {
		var type = ($('#vwpm-bk-type .is-on') || {}).getAttribute ? $('#vwpm-bk-type .is-on').getAttribute('data-bk') : 'full';
		$$('#vwpm-bk-type .vwpm-seg__b').forEach(function (b) { on(b, 'click', function () { type = b.getAttribute('data-bk'); $$('#vwpm-bk-type .vwpm-seg__b').forEach(function (x) { x.classList.toggle('is-on', x === b); }); }); });
		on($('#vwpm-bk-start'), 'click', function () { startJob('start_export', { type: type, purpose: 'backup' }, this); });
		$$('[data-restore]').forEach(function (b) {
			on(b, 'click', function () {
				modal({ title: T.restoreTitle, body: T.restoreBody, icon: 'restore', yes: T.restore, danger: true, typeWord: T.replaceWord }).then(function (ok) {
					if (ok) { startJob('start_import', { package_id: b.getAttribute('data-restore'), purpose: 'restore', mode: 'full', replace_urls: 1, www_equiv: 1, confirm: 1 }, b); }
				});
			});
		});
		$$('[data-delete]').forEach(function (b) {
			on(b, 'click', function () {
				modal({ title: T.delPkg, body: T.delPkgBody, icon: 'trash', yes: T.delete, danger: true }).then(function (ok) {
					if (!ok) { return; }
					var dt = toast(T.deleting, 'busy'); api('delete_package', { package_id: b.getAttribute('data-delete') }).then(function () { var tr = b.closest('tr'); if (tr) { tr.remove(); } toastSettle(dt, T.deletedOk); }).catch(function (e) { toastSettle(dt, e.message, 'err'); });
				});
			});
		});
	};

	views.history = function () {
		$$('[data-toggle-row]').forEach(function (b) {
			on(b, 'click', function () { var d = b.closest('tr').nextElementSibling; var open = d.hidden; d.hidden = !open; b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
		});
	};

	views.settings = function () {
		$$('[data-stab]').forEach(function (b) {
			on(b, 'click', function () {
				var k = b.getAttribute('data-stab');
				$$('[data-stab]').forEach(function (x) { x.classList.toggle('is-on', x === b); });
				$$('[data-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== k; });
				var u = new URL(location.href); u.searchParams.set('tab', k); history.replaceState(null, '', u);
			});
		});
		$$('[data-privacy]').forEach(function (b) {
			on(b, 'click', function () {
				modal({ title: b.getAttribute('data-title') + '?', body: T.delPkgBody, danger: true, yes: T.yes, no: T.no }).then(function (ok) {
					if (!ok) { return; }
					var wt = toast(T.working, 'busy'); api('privacy', { op: b.getAttribute('data-privacy') }).then(function (d) { toastSettle(wt, d.message); if (b.getAttribute('data-privacy') === 'reset_settings') { setTimeout(function () { location.reload(); }, 900); } }).catch(function (e) { toastSettle(wt, e.message, 'err'); });
				});
			});
		});
	};

	/* Settings form posts normally to options.php; show progress until the page reloads with WordPress's own result notice. */
	(function savingState() {
		var f = $('#vwpm-settings-form'); if (!f) { return; }
		on(f, 'submit', function () {
			var b = $('button[type="submit"]', f); if (!b || b.classList.contains('is-busy')) { return; }
			var lbl = b.lastChild; setBusy(b, true);
			if (lbl && lbl.nodeType === 3 && T.saving) { lbl.nodeValue = T.saving; }
		});
	}());

	/* --------------------------------------------------------------- boot */
	if (views[D.view]) { views[D.view](); }
	resumeActive();
}());
