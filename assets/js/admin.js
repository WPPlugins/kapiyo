/* Kapiyo – admin app (depends on wp.apiFetch, wp.i18n, wp.hooks) */
(function () {
	'use strict';

	var cfg = window.WPEG || {};
	var wp = window.wp || {};
	var api = wp.apiFetch;
	var app = document.getElementById('wpeg-app');
	if (!app || !api) return;

	var __ = wp.i18n ? wp.i18n.__ : function (s) { return s; };
	var _n = wp.i18n ? wp.i18n._n : function (s, p, n) { return n === 1 ? s : p; };
	var sprintf = wp.i18n ? wp.i18n.sprintf : function (s) { var a = arguments, i = 1; return String(s).replace(/%(\d\$)?[sd]/g, function () { return a[i++]; }); };
	var hooks = wp.hooks || { applyFilters: function (n, v) { return v; }, doAction: function () {} };
	var TD = 'kapiyo';

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	function esc(v) {
		return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function h(html) {
		var t = document.createElement('template');
		t.innerHTML = html.trim();
		return t.content.firstElementChild;
	}
	var locale = cfg.locale || undefined;
	function fmt(d, opts) {
		try { return new Intl.DateTimeFormat(locale, opts).format(d); } catch (e) { return d.toDateString(); }
	}
	function dateParts(ymd) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd || '');
		if (!m) return null;
		var d = new Date(+m[1], +m[2] - 1, +m[3], 12);
		return { y: m[1], m: fmt(d, { month: 'short' }), d: +m[3], long: fmt(d, { day: 'numeric', month: 'long', year: 'numeric' }) };
	}
	function fmtDateTime(s) {
		var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s || '');
		if (!m) return '';
		var d = new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
		return fmt(d, { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });
	}
	function lower(s) { try { return String(s || '').toLocaleLowerCase(locale); } catch (e) { return String(s || '').toLowerCase(); } }
	function badgeUrl(params) {
		var q = new URLSearchParams(Object.assign({ action: 'wpeg_download_badge', _wpnonce: cfg.badgeNonce }, params));
		return cfg.adminPost + '?' + q.toString();
	}
	function csvUrl(eventId) {
		var q = new URLSearchParams({ action: 'wpeg_export_csv', _wpnonce: cfg.csvNonce });
		if (eventId) q.set('event', eventId);
		return cfg.adminPost + '?' + q.toString();
	}
	function errMsg(e) { return (e && e.message) || __('The action could not be completed.', TD); }

	/* Toast */
	var toastEl = h('<div class="wpeg-toast" role="status" aria-live="polite" hidden></div>');
	document.body.appendChild(toastEl);
	var toastTimer;
	function toast(msg, tone) {
		toastEl.textContent = msg;
		toastEl.className = 'wpeg-toast' + (tone ? ' is-' + tone : '');
		toastEl.hidden = false;
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { toastEl.hidden = true; }, tone === 'error' ? 6000 : 3500);
	}

	/* Modal (<dialog>) */
	function openDialog(opts) {
		var dlg = h(
			'<dialog class="wpeg-dialog' + (opts.wide ? ' is-wide' : '') + '">' +
				'<form method="dialog" class="wpeg-dialog__form" novalidate>' +
					'<header class="wpeg-dialog__head"><h2>' + esc(opts.title) + '</h2>' +
					'<button type="button" class="wpeg-dialog__x" data-close aria-label="' + esc(__('Close', TD)) + '">&times;</button></header>' +
					'<div class="wpeg-dialog__body">' + opts.body + '</div>' +
					'<p class="wpeg-dialog__error" role="alert"></p>' +
					'<footer class="wpeg-dialog__foot">' +
						'<button type="button" class="button" data-close>' + esc(__('Cancel', TD)) + '</button>' +
						'<button type="submit" class="button ' + (opts.danger ? 'wpeg-button-danger' : 'button-primary') + '">' + esc(opts.submit || __('Save', TD)) + '</button>' +
					'</footer>' +
				'</form>' +
			'</dialog>'
		);
		document.body.appendChild(dlg);
		var form = dlg.querySelector('form');
		var errorEl = dlg.querySelector('.wpeg-dialog__error');
		var submitBtn = dlg.querySelector('[type="submit"]');

		function close() { dlg.close(); }
		// While the media library is open the dialog is closed temporarily; do not remove it then.
		dlg.addEventListener('close', function () { if (!dlg.hasAttribute('data-picking')) dlg.remove(); });
		Array.prototype.forEach.call(dlg.querySelectorAll('[data-close]'), function (b) { b.addEventListener('click', close); });
		dlg.addEventListener('click', function (e) { if (e.target === dlg) close(); });

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			errorEl.textContent = '';
			var invalid = form.querySelector(':invalid');
			if (invalid) { invalid.focus(); errorEl.textContent = __('Please fill in the required fields.', TD); return; }
			submitBtn.disabled = true;
			Promise.resolve(opts.onSubmit(form))
				.then(function (keepOpen) { if (!keepOpen) close(); })
				.catch(function (err) { errorEl.textContent = errMsg(err); })
				.then(function () { submitBtn.disabled = false; });
		});

		dlg.showModal();
		var first = form.querySelector('[autofocus]') || form.querySelector('input:not([type=hidden]),select');
		if (first) first.focus();
		return dlg;
	}

	function val(form, name) {
		var el = form.elements[name];
		if (!el) return '';
		return el.type === 'checkbox' ? el.checked : el.value.trim();
	}

	/* Form building blocks, also used by add-ons through the hooks below. */
	function sel(name, opts, cur) {
		return '<select name="' + esc(name) + '">' + opts.map(function (o) {
			return '<option value="' + esc(o[0]) + '"' + (o[0] === cur ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
		}).join('') + '</select>';
	}
	function mediaField(name, label, help, e) {
		var id = e[name] || 0, url = e[name + '_url'] || '';
		return '<div class="wpeg-f wpeg-f--full wpeg-media" data-wpeg-media="' + esc(name) + '">' +
			'<span>' + esc(label) + '</span>' +
			'<input type="hidden" name="' + esc(name) + '" value="' + (id || '') + '">' +
			'<div class="wpeg-media__row"><span class="wpeg-media__preview' + (url ? '' : ' is-empty') + '">' + (url ? '<img src="' + esc(url) + '" alt="">' : esc(__('Not selected', TD))) + '</span>' +
			'<button type="button" class="button" data-wpeg-media-pick>' + esc(__('Choose image', TD)) + '</button>' +
			'<button type="button" class="button-link wpeg-media__clear" data-wpeg-media-clear' + (url ? '' : ' hidden') + '>' + esc(__('Remove', TD)) + '</button></div>' +
			'<small>' + esc(help) + '</small></div>';
	}

	cfg.ui = { esc: esc, sel: sel, mediaField: mediaField, toast: toast, val: val, openDialog: openDialog };

	function sourceLabel(source) {
		var labels = hooks.applyFilters('wpeg.sourceLabels', {
			form: __('From the form', TD),
			panel: __('Added by admin', TD)
		});
		return labels[source] || labels.form;
	}

	function statusChips(ev) {
		var chips = [];
		if (ev.status === 'inactive') chips.push('<span class="wpeg-chip is-muted">' + esc(__('Inactive', TD)) + '</span>');
		else if (ev.reg_status === 'closed') chips.push('<span class="wpeg-chip is-warn">' + esc(__('Registration closed', TD)) + '</span>');
		else if (ev.capacity && ev.total >= ev.capacity) chips.push('<span class="wpeg-chip is-warn">' + esc(__('Fully booked', TD)) + '</span>');
		else chips.push('<span class="wpeg-chip is-ok">' + esc(__('Registration open', TD)) + '</span>');
		chips.push('<span class="wpeg-chip' + (ev.generate_qr === 'yes' ? '' : ' is-off') + '">' + esc(ev.generate_qr === 'yes' ? __('QR on', TD) : __('QR off', TD)) + '</span>');
		chips.push('<span class="wpeg-chip' + (ev.generate_cert === 'yes' ? '' : ' is-off') + '">' + esc(ev.generate_cert === 'yes' ? __('Certificate on', TD) : __('Certificate off', TD)) + '</span>');
		if (ev.failed_scans) {
			chips.push('<a class="wpeg-chip is-err" href="' + esc(cfg.adminUrl + '?page=wpeg-log&event=' + ev.id + '&log_action=scan&result=error') + '">' +
				esc(sprintf(_n('%d failed scan', '%d failed scans', ev.failed_scans, TD), ev.failed_scans)) + '</a>');
		}
		return hooks.applyFilters('wpeg.eventChips', chips, ev).join('');
	}

	/* ------------------------------------------------------------------ */
	/* Events                                                              */
	/* ------------------------------------------------------------------ */

	var events = [];

	function loadEvents() {
		return api({ path: '/wpeg/v1/admin/events' }).then(function (list) { events = list || []; return events; });
	}

	function renderEventsPage() {
		app.innerHTML =
			'<div class="wpeg-head">' +
				'<h1 class="wp-heading-inline">' + esc(__('Events', TD)) + '</h1>' +
				'<button type="button" class="page-title-action" data-new>' + esc(__('New event', TD)) + '</button>' +
				(cfg.settingsUrl ? '<a class="wpeg-head__link" href="' + esc(cfg.settingsUrl) + '">' + esc(__('Settings', TD)) + '</a>' : '') +
			'</div>' +
			'<hr class="wp-header-end">' +
			'<div class="wpeg-events" data-list><p class="wpeg-loading">' + esc(__('Loading events…', TD)) + '</p></div>';

		app.querySelector('[data-new]').addEventListener('click', function () { editEvent(null); });
		loadEvents().then(drawEvents).catch(function (e) {
			app.querySelector('[data-list]').innerHTML = '<div class="notice notice-error"><p>' + esc(errMsg(e)) + '</p></div>';
		});
	}

	function drawEvents() {
		var list = app.querySelector('[data-list]');
		if (!events.length) {
			list.innerHTML =
				'<div class="wpeg-empty"><h2>' + esc(__('No events yet', TD)) + '</h2>' +
				'<p>' + esc(__('After you create an event, you can publish its registration form and door check-in page with one click.', TD)) + '</p>' +
				'<button type="button" class="button button-primary button-hero" data-first>' + esc(__('Create your first event', TD)) + '</button></div>';
			list.querySelector('[data-first]').addEventListener('click', function () { editEvent(null); });
			return;
		}

		list.innerHTML = '';
		events.forEach(function (ev) {
			var dp = dateParts(ev.date);
			var pct = ev.total ? Math.round(ev.checked / ev.total * 100) : 0;
			var cap = ev.capacity ? ' / ' + ev.capacity : '';
			var meta = [ev.time, ev.location].filter(Boolean).map(esc).join('<span class="wpeg-sep"></span>');
			var checkedText = sprintf(_n('%d person checked in', '%d people checked in', ev.checked, TD), ev.checked);
			var scanOn = hooks.applyFilters('wpeg.scannerEnabled', ev.generate_qr === 'yes', ev);

			var card = h(
				'<article class="wpeg-ev' + (ev.status === 'inactive' ? ' is-passive' : '') + '">' +
					'<div class="wpeg-ev__date">' +
						(dp ? '<span class="wpeg-ev__day">' + dp.d + '</span><span class="wpeg-ev__mon">' + esc(dp.m) + ' ' + dp.y + '</span>'
							: '<span class="wpeg-ev__mon">' + esc(__('No date', TD)) + '</span>') +
					'</div>' +
					'<div class="wpeg-ev__main">' +
						'<h2 class="wpeg-ev__title">' + esc(ev.title) + '</h2>' +
						(meta ? '<p class="wpeg-ev__meta">' + meta + '</p>' : '') +
						'<div class="wpeg-ev__chips">' + statusChips(ev) + '</div>' +
					'</div>' +
					'<div class="wpeg-ev__stats">' +
						'<p class="wpeg-ev__num"><strong>' + ev.total + '</strong>' + esc(cap) + ' ' + esc(_n('registration', 'registrations', ev.total, TD)) + '</p>' +
						'<div class="wpeg-meter" role="img" aria-label="' + esc(checkedText) + '"><span style="width:' + pct + '%"></span></div>' +
						'<p class="wpeg-ev__sub">' + esc(checkedText) + '</p>' +
					'</div>' +
					'<footer class="wpeg-ev__actions">' +
						'<a class="button" href="' + esc(cfg.adminUrl + '?page=wpeg-attendees&event=' + ev.id) + '">' + esc(__('Attendees', TD)) + '</a>' +
						'<button type="button" class="button" data-page="register">' + esc(ev.pages.register ? __('Registration page', TD) : __('Create registration page', TD)) + '</button>' +
						(scanOn ? '<button type="button" class="button" data-page="scan">' + esc(ev.pages.scan ? __('Door page', TD) : __('Create door page', TD)) + '</button>' : '') +
						(ev.total ? '<a class="button" target="_blank" rel="noopener" href="' + esc(badgeUrl({ event: ev.id })) + '">' + esc(__('All name badges', TD)) + '</a>' : '') +
						hooks.applyFilters('wpeg.eventActions', '', ev) +
						'<span class="wpeg-ev__spacer"></span>' +
						'<button type="button" class="button-link" data-copy title="' + esc(__('Copy shortcode', TD)) + '">' + esc(__('Shortcode', TD)) + '</button>' +
						'<button type="button" class="button-link" data-edit>' + esc(__('Edit', TD)) + '</button>' +
						'<button type="button" class="button-link wpeg-link-danger" data-delete>' + esc(__('Delete', TD)) + '</button>' +
					'</footer>' +
				'</article>'
			);

			card.querySelector('[data-edit]').addEventListener('click', function () { editEvent(ev); });
			card.querySelector('[data-delete]').addEventListener('click', function () { deleteEvent(ev); });
			card.querySelector('[data-copy]').addEventListener('click', function () {
				var sc = '[kapiyo_registration_form event_id="' + ev.id + '"]';
				(navigator.clipboard ? navigator.clipboard.writeText(sc) : Promise.reject())
					.then(function () { toast(sprintf(__('Shortcode copied: %s', TD), sc)); })
					.catch(function () { window.prompt(__('Shortcode', TD), sc); });
			});
			Array.prototype.forEach.call(card.querySelectorAll('[data-page]'), function (btn) {
				btn.addEventListener('click', function () { openPage(ev, btn.getAttribute('data-page'), btn); });
			});
			hooks.doAction('wpeg.eventCard', card, ev);
			list.appendChild(card);
		});
	}

	function openPage(ev, type, btn) {
		if (ev.pages[type]) { window.open(ev.pages[type], '_blank', 'noopener'); return; }
		btn.disabled = true;
		// Open the window on click so pop-up blockers do not stop it.
		var win = window.open('', '_blank');
		api({ path: '/wpeg/v1/admin/events/' + ev.id + '/page', method: 'POST', data: { type: type } })
			.then(function (r) {
				ev.pages[type] = r.url;
				if (win) { win.opener = null; win.location = r.url; }
				toast(type === 'register' ? __('Registration page published.', TD) : __('Door check-in page published.', TD), 'success');
				drawEvents();
			})
			.catch(function (e) { if (win) win.close(); toast(errMsg(e), 'error'); btn.disabled = false; });
	}

	function editEvent(ev) {
		var defaults = hooks.applyFilters('wpeg.eventDefaults', {
			title: '', date: '', time: '', location: '', capacity: 0, status: 'active', reg_status: 'open',
			generate_qr: 'yes', ticket_mail: 'yes', generate_cert: 'yes', signature: '', signer: '', badge_label: ''
		});
		var e = Object.assign({}, defaults, ev || {});

		var body =
			'<fieldset class="wpeg-fs"><legend>' + esc(__('Basics', TD)) + '</legend>' +
				'<label class="wpeg-f wpeg-f--full"><span>' + esc(__('Event name', TD)) + '</span><input name="title" required autofocus value="' + esc(e.title) + '"></label>' +
				'<label class="wpeg-f"><span>' + esc(__('Date', TD)) + '</span><input type="date" name="date" value="' + esc(e.date) + '"></label>' +
				'<label class="wpeg-f"><span>' + esc(__('Start time', TD)) + '</span><input type="time" name="time" value="' + esc(e.time) + '"></label>' +
				'<label class="wpeg-f wpeg-f--full"><span>' + esc(__('Venue', TD)) + '</span><input name="location" placeholder="' + esc(__('e.g. Main Campus, Conference Hall', TD)) + '" value="' + esc(e.location) + '"></label>' +
			'</fieldset>' +
			'<fieldset class="wpeg-fs"><legend>' + esc(__('Registration', TD)) + '</legend>' +
				'<label class="wpeg-f"><span>' + esc(__('Registration', TD)) + '</span>' + sel('reg_status', [['open', __('Open', TD)], ['closed', __('Closed', TD)]], e.reg_status) + '</label>' +
				'<label class="wpeg-f"><span>' + esc(__('Capacity', TD)) + '</span><input type="number" min="0" name="capacity" value="' + (e.capacity || '') + '" placeholder="' + esc(__('Unlimited', TD)) + '"></label>' +
				'<label class="wpeg-f wpeg-f--full"><span>' + esc(__('Event status', TD)) + '</span>' + sel('status', [['active', __('Active', TD)], ['inactive', __('Inactive – registration and door check-in are off', TD)]], e.status) +
				'<small>' + esc(__('To stop registrations, change only "Registration"; door check-in keeps working on the day of the event.', TD)) + '</small></label>' +
			'</fieldset>' +
			'<fieldset class="wpeg-fs"><legend>' + esc(__('Name badge and certificate', TD)) + '</legend>' +
				'<label class="wpeg-f"><span>' + esc(__('QR code check-in', TD)) + '</span>' + sel('generate_qr', [['yes', __('On', TD)], ['no', __('Off', TD)]], e.generate_qr) + '</label>' +
				'<label class="wpeg-f"><span>' + esc(__('Entry ticket email', TD)) + '</span>' + sel('ticket_mail', [['yes', __('Send the QR ticket on registration', TD)], ['no', __('Do not send (badges are handed out)', TD)]], e.ticket_mail || 'yes') + '</label>' +
				'<label class="wpeg-f"><span>' + esc(__('Badge label', TD)) + '</span><input name="badge_label" maxlength="30" placeholder="' + esc(__('Attendee', TD)) + '" value="' + esc(e.badge_label) + '"></label>' +
				'<label class="wpeg-f"><span>' + esc(__('Certificate of attendance', TD)) + '</span>' + sel('generate_cert', [['yes', __('Email it at check-in', TD)], ['no', __('Off', TD)]], e.generate_cert) + '</label>' +
				'<label class="wpeg-f"><span>' + esc(__('Signed by', TD)) + '</span><input name="signer" placeholder="' + esc(__('e.g. Dr. Jane Doe', TD)) + '" value="' + esc(e.signer) + '"></label>' +
				'<label class="wpeg-f"><span>' + esc(__('Signer title', TD)) + '</span><input name="signature" placeholder="' + esc(__('Organizing Committee Chair', TD)) + '" value="' + esc(e.signature) + '"></label>' +
			'</fieldset>';

		openDialog({
			title: ev ? __('Edit event', TD) : __('New event', TD),
			submit: ev ? __('Save changes', TD) : __('Create event', TD),
			wide: true,
			body: hooks.applyFilters('wpeg.eventForm', body, e, cfg.ui),
			onSubmit: function (form) {
				var data = hooks.applyFilters('wpeg.eventData', {
					id: ev ? ev.id : 0,
					title: val(form, 'title'), date: val(form, 'date'), time: val(form, 'time'), location: val(form, 'location'),
					capacity: parseInt(val(form, 'capacity'), 10) || 0,
					reg_status: val(form, 'reg_status'), status: val(form, 'status'),
					generate_qr: val(form, 'generate_qr'), ticket_mail: val(form, 'ticket_mail'), generate_cert: val(form, 'generate_cert'),
					badge_label: val(form, 'badge_label'), signer: val(form, 'signer'), signature: val(form, 'signature')
				}, form, val);
				return api({ path: '/wpeg/v1/admin/events', method: 'POST', data: data }).then(function () {
					toast(ev ? __('Event updated.', TD) : __('Event created.', TD), 'success');
					return loadEvents().then(drawEvents);
				});
			}
		});
	}

	function deleteEvent(ev) {
		openDialog({
			title: __('Delete event', TD),
			submit: __('Move to trash', TD),
			danger: true,
			body:
				'<p>' + sprintf(esc(__('%s and its generated pages will be moved to the trash. You can restore them from the trash for 30 days.', TD)), '<strong>' + esc(ev.title) + '</strong>') + '</p>' +
				(ev.total ? '<label class="wpeg-check"><input type="checkbox" name="with_attendees"> ' + esc(sprintf(_n('Also move %d attendee record to the trash', 'Also move %d attendee records to the trash', ev.total, TD), ev.total)) + '</label>' : ''),
			onSubmit: function (form) {
				return api({ path: '/wpeg/v1/admin/events/' + ev.id + '?with_attendees=' + (val(form, 'with_attendees') ? 1 : 0), method: 'DELETE' })
					.then(function () {
						toast(__('Event moved to the trash.', TD), 'success');
						return loadEvents().then(drawEvents);
					});
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Attendees                                                           */
	/* ------------------------------------------------------------------ */

	var state = { eventId: String(cfg.filterEvent || ''), status: '', q: '', rows: [], selected: new Set(), limit: 200 };

	function renderAttendeesPage() {
		app.innerHTML =
			'<div class="wpeg-head">' +
				'<h1 class="wp-heading-inline">' + esc(__('Attendees', TD)) + '</h1>' +
				'<button type="button" class="page-title-action" data-new>' + esc(__('New attendee', TD)) + '</button>' +
			'</div>' +
			'<hr class="wp-header-end">' +
			'<div class="wpeg-summary" data-summary hidden></div>' +
			'<div class="wpeg-toolbar">' +
				'<label class="screen-reader-text" for="wpeg-f-event">' + esc(__('Event', TD)) + '</label>' +
				'<select id="wpeg-f-event" data-f-event><option value="">' + esc(__('All events', TD)) + '</option></select>' +
				'<label class="screen-reader-text" for="wpeg-f-status">' + esc(__('Status', TD)) + '</label>' +
				'<select id="wpeg-f-status" data-f-status><option value="">' + esc(__('All statuses', TD)) + '</option><option value="checked_in">' + esc(__('Checked in', TD)) + '</option><option value="registered">' + esc(__('Not checked in', TD)) + '</option></select>' +
				'<label class="screen-reader-text" for="wpeg-f-q">' + esc(__('Search', TD)) + '</label>' +
				'<input type="search" id="wpeg-f-q" data-f-q placeholder="' + esc(__('Search name, email, phone, organization or code', TD)) + '">' +
				'<span class="wpeg-toolbar__spacer"></span>' +
				'<a class="button" data-csv href="#">' + esc(__('Download CSV', TD)) + '</a>' +
			'</div>' +
			'<div class="wpeg-bulk" data-bulk hidden>' +
				'<strong data-bulk-count></strong>' +
				'<button type="button" class="button" data-bulk-act="badge">' + esc(__('Download name badges', TD)) + '</button>' +
				'<button type="button" class="button" data-bulk-act="checkin">' + esc(__('Check in', TD)) + '</button>' +
				'<button type="button" class="button" data-bulk-act="undo">' + esc(__('Undo check-in', TD)) + '</button>' +
				'<button type="button" class="button" data-bulk-act="resend_reg">' + esc(__('Send registration email', TD)) + '</button>' +
				'<button type="button" class="button" data-bulk-act="resend_cert">' + esc(__('Send certificate email', TD)) + '</button>' +
				'<button type="button" class="button wpeg-button-danger" data-bulk-act="delete">' + esc(__('Move to trash', TD)) + '</button>' +
				'<button type="button" class="button-link" data-bulk-clear>' + esc(__('Clear selection', TD)) + '</button>' +
			'</div>' +
			'<table class="wp-list-table widefat striped wpeg-table">' +
				'<thead><tr>' +
					'<td class="check-column"><input type="checkbox" data-all aria-label="' + esc(__('Select all', TD)) + '"></td>' +
					'<th scope="col">' + esc(__('Attendee', TD)) + '</th><th scope="col">' + esc(__('Organization and job title', TD)) + '</th><th scope="col" data-col-event>' + esc(__('Event', TD)) + '</th>' +
					'<th scope="col">' + esc(__('Status', TD)) + '</th><th scope="col">' + esc(__('Registered', TD)) + '</th><th scope="col" class="wpeg-col-actions"><span class="screen-reader-text">' + esc(__('Actions', TD)) + '</span></th>' +
				'</tr></thead>' +
				'<tbody data-rows><tr><td colspan="7" class="wpeg-loading">' + esc(__('Loading attendees…', TD)) + '</td></tr></tbody>' +
			'</table>' +
			'<p class="wpeg-more" data-more hidden><button type="button" class="button">' + esc(__('Show more', TD)) + '</button></p>';

		var fEvent = app.querySelector('[data-f-event]');
		var fStatus = app.querySelector('[data-f-status]');
		var fQ = app.querySelector('[data-f-q]');

		fEvent.addEventListener('change', function () {
			state.eventId = fEvent.value;
			var url = new URL(window.location.href);
			if (state.eventId) url.searchParams.set('event', state.eventId); else url.searchParams.delete('event');
			history.replaceState(null, '', url);
			loadAttendees();
		});
		fStatus.addEventListener('change', function () { state.status = fStatus.value; state.limit = 200; drawRows(); });
		var qTimer;
		fQ.addEventListener('input', function () {
			clearTimeout(qTimer);
			qTimer = setTimeout(function () { state.q = lower(fQ.value.trim()); state.limit = 200; drawRows(); }, 150);
		});

		app.querySelector('[data-new]').addEventListener('click', function () { editAttendee(null); });
		app.querySelector('[data-all]').addEventListener('change', function (e) {
			filtered().slice(0, state.limit).forEach(function (r) { if (e.target.checked) state.selected.add(r.id); else state.selected.delete(r.id); });
			drawRows();
		});
		app.querySelector('[data-bulk-clear]').addEventListener('click', function () { state.selected.clear(); drawRows(); });
		Array.prototype.forEach.call(app.querySelectorAll('[data-bulk-act]'), function (b) {
			b.addEventListener('click', function () { bulk(b.getAttribute('data-bulk-act')); });
		});
		app.querySelector('[data-more] button').addEventListener('click', function () { state.limit += 200; drawRows(); });

		loadEvents().then(function () {
			events.forEach(function (ev) {
				var o = document.createElement('option');
				o.value = ev.id;
				o.textContent = ev.title;
				fEvent.appendChild(o);
			});
			fEvent.value = state.eventId;
			if (fEvent.value !== state.eventId) state.eventId = '';
			loadAttendees();
		}).catch(function (e) { toast(errMsg(e), 'error'); });
	}

	function loadAttendees() {
		state.selected.clear();
		var tbody = app.querySelector('[data-rows]');
		tbody.innerHTML = '<tr><td colspan="7" class="wpeg-loading">' + esc(__('Loading attendees…', TD)) + '</td></tr>';
		app.querySelector('[data-csv]').href = csvUrl(state.eventId);
		return api({ path: '/wpeg/v1/admin/attendees' + (state.eventId ? '?event_id=' + state.eventId : '') })
			.then(function (rows) { state.rows = rows || []; drawRows(); })
			.catch(function (e) { tbody.innerHTML = '<tr><td colspan="7">' + esc(errMsg(e)) + '</td></tr>'; });
	}

	function filtered() {
		return state.rows.filter(function (r) {
			if (state.status && r.status !== state.status) return false;
			if (state.q) {
				var hay = lower(hooks.applyFilters('wpeg.attendeeSearch', [r.name, r.email, r.phone, r.organization, r.job_title, r.code], r).join(' '));
				if (hay.indexOf(state.q) === -1) return false;
			}
			return true;
		});
	}

	function currentEvent() {
		for (var i = 0; i < events.length; i++) if (String(events[i].id) === String(state.eventId)) return events[i];
		return null;
	}

	function drawSummary() {
		var box = app.querySelector('[data-summary]');
		var ev = currentEvent();
		if (!ev) { box.hidden = true; return; }
		var total = state.rows.length;
		var inside = state.rows.filter(function (r) { return r.status === 'checked_in'; }).length;
		var dp = dateParts(ev.date);
		box.hidden = false;
		box.innerHTML =
			'<div class="wpeg-summary__ev"><h2>' + esc(ev.title) + '</h2><p>' +
				[dp ? dp.long : '', ev.time, ev.location].filter(Boolean).map(esc).join('<span class="wpeg-sep"></span>') + '</p></div>' +
			'<dl class="wpeg-summary__nums">' +
				'<div><dt>' + esc(__('Registered', TD)) + '</dt><dd>' + total + (ev.capacity ? '<small> / ' + ev.capacity + '</small>' : '') + '</dd></div>' +
				'<div><dt>' + esc(__('Checked in', TD)) + '</dt><dd>' + inside + '</dd></div>' +
				'<div><dt>' + esc(__('Not checked in', TD)) + '</dt><dd>' + (total - inside) + '</dd></div>' +
			'</dl>' +
			(total ? '<a class="button" target="_blank" rel="noopener" href="' + esc(badgeUrl({ event: ev.id })) + '">' + esc(__('All name badges', TD)) + '</a>' : '');
	}

	function drawRows() {
		drawSummary();
		var rows = filtered();
		var shown = rows.slice(0, state.limit);
		var tbody = app.querySelector('[data-rows]');
		var showEventCol = !state.eventId;
		app.querySelector('[data-col-event]').hidden = !showEventCol;

		if (!rows.length) {
			var empty = state.rows.length
				? __('No attendees match your search.', TD)
				: (state.eventId ? __('No registrations for this event yet. Registrations appear here once you share the registration page.', TD) : __('No registrations yet.', TD));
			tbody.innerHTML = '<tr><td colspan="7" class="wpeg-empty-row">' + esc(empty) + '</td></tr>';
		} else {
			tbody.innerHTML = shown.map(function (r) {
				var inside = r.status === 'checked_in';
				var subs = hooks.applyFilters('wpeg.attendeeMeta', [r.job_title].filter(Boolean), r);
				return '<tr data-id="' + r.id + '"' + (state.selected.has(r.id) ? ' class="is-selected"' : '') + '>' +
					'<th scope="row" class="check-column"><input type="checkbox" data-sel ' + (state.selected.has(r.id) ? 'checked' : '') + ' aria-label="' + esc(sprintf(__('Select %s', TD), r.name)) + '"></th>' +
					'<td><strong class="wpeg-name">' + esc(r.name) + '</strong>' + (r.email ? '<a class="wpeg-mail" href="mailto:' + esc(r.email) + '">' + esc(r.email) + '</a>' : '') + (r.phone ? '<a class="wpeg-sub" href="tel:' + esc(r.phone.replace(/[^0-9+]/g, '')) + '">' + esc(r.phone) + '</a>' : '') + '</td>' +
					'<td>' + esc(r.organization) + subs.map(function (s) { return '<span class="wpeg-sub">' + esc(s) + '</span>'; }).join('') + '</td>' +
					(showEventCol ? '<td>' + esc(r.event_name) + '</td>' : '') +
					'<td><span class="wpeg-chip ' + (inside ? 'is-ok' : 'is-muted') + '">' + esc(inside ? __('Checked in', TD) : __('Not checked in', TD)) + '</span>' +
						(inside && r.checkin_time ? '<span class="wpeg-sub">' + esc(fmtDateTime(r.checkin_time)) + '</span>' : '') + '</td>' +
					'<td><span class="wpeg-sub wpeg-sub--flat">' + esc(fmtDateTime(r.created)) + '</span><span class="wpeg-sub">' + esc(sourceLabel(r.source)) + '</span></td>' +
					'<td class="wpeg-col-actions">' +
						'<button type="button" class="button button-small" data-act="' + (inside ? 'undo' : 'checkin') + '">' + esc(inside ? __('Undo check-in', TD) : __('Check in', TD)) + '</button>' +
						'<a class="button button-small" target="_blank" rel="noopener" href="' + esc(badgeUrl({ ids: r.id })) + '">' + esc(__('Name badge', TD)) + '</a>' +
						'<button type="button" class="button-link" data-act="edit">' + esc(__('Edit', TD)) + '</button>' +
					'</td>' +
				'</tr>';
			}).join('');
		}

		var more = app.querySelector('[data-more]');
		more.hidden = rows.length <= state.limit;
		if (!more.hidden) {
			var rest = rows.length - state.limit;
			more.querySelector('button').textContent = sprintf(_n('Show more (%d more person)', 'Show more (%d more people)', rest, TD), rest);
		}

		var allBox = app.querySelector('[data-all]');
		allBox.checked = shown.length > 0 && shown.every(function (r) { return state.selected.has(r.id); });

		var bulkBar = app.querySelector('[data-bulk]');
		bulkBar.hidden = state.selected.size === 0;
		app.querySelector('[data-bulk-count]').textContent = sprintf(_n('%d person selected', '%d people selected', state.selected.size, TD), state.selected.size);

		Array.prototype.forEach.call(tbody.querySelectorAll('tr[data-id]'), function (tr) {
			var id = parseInt(tr.getAttribute('data-id'), 10);
			var row = state.rows.find(function (r) { return r.id === id; });
			tr.querySelector('[data-sel]').addEventListener('change', function (e) {
				if (e.target.checked) state.selected.add(id); else state.selected.delete(id);
				drawRows();
			});
			Array.prototype.forEach.call(tr.querySelectorAll('[data-act]'), function (b) {
				b.addEventListener('click', function () {
					var act = b.getAttribute('data-act');
					if (act === 'edit') { editAttendee(row); return; }
					b.disabled = true;
					runBulk(act, [id])
						.then(function () { toast(act === 'checkin' ? sprintf(__('Check-in recorded for %s.', TD), row.name) : sprintf(__('Check-in undone for %s.', TD), row.name), 'success'); })
						.catch(function () { b.disabled = false; });
				});
			});
		});
	}

	function runBulk(action, ids) {
		return api({ path: '/wpeg/v1/admin/attendees/bulk', method: 'POST', data: { action: action, ids: ids } })
			.then(function (r) { return loadAttendees().then(function () { return r; }); })
			.catch(function (e) { toast(errMsg(e), 'error'); throw e; });
	}

	function bulk(action) {
		var ids = Array.from(state.selected);
		if (!ids.length) return;
		if (action === 'badge') { window.open(badgeUrl({ ids: ids.join(',') }), '_blank', 'noopener'); return; }

		var n = ids.length;
		var labels = {
			checkin: [__('Check in', TD), sprintf(_n('A check-in will be recorded for %d person. For events with certificates, the certificate email is sent too.', 'A check-in will be recorded for %d people. For events with certificates, the certificate email is sent too.', n, TD), n)],
			undo: [__('Undo check-in', TD), sprintf(_n('The check-in record of %d person will be removed.', 'The check-in records of %d people will be removed.', n, TD), n)],
			resend_reg: [__('Send registration email', TD), sprintf(_n('The registration confirmation will be sent again to %d person.', 'The registration confirmation will be sent again to %d people.', n, TD), n)],
			resend_cert: [__('Send certificate email', TD), sprintf(_n('The certificate email will be sent to %d selected person if they have checked in.', 'The certificate email will be sent to those of the %d selected people who have checked in.', n, TD), n)],
			delete: [__('Move to trash', TD), sprintf(_n('%d attendee record will be moved to the trash.', '%d attendee records will be moved to the trash.', n, TD), n)]
		};
		openDialog({
			title: labels[action][0],
			submit: labels[action][0],
			danger: action === 'delete',
			body: '<p>' + esc(labels[action][1]) + '</p>',
			onSubmit: function () {
				return runBulk(action, ids).then(function (r) {
					var msg = r.queued
						? sprintf(_n('%d email queued; it will be sent within a few minutes.', '%d emails queued; they will be sent within a few minutes.', r.done, TD), r.done)
						: sprintf(_n('Done for %d person.', 'Done for %d people.', r.done, TD), r.done) + (r.skipped ? ' ' + sprintf(_n('%d skipped.', '%d skipped.', r.skipped, TD), r.skipped) : '');
					toast(msg, 'success');
				});
			}
		});
	}

	function editAttendee(row) {
		var r = Object.assign({ name: '', email: '', phone: '', organization: '', job_title: '', status: 'registered', event_id: state.eventId }, row || {});
		var opts = events.map(function (ev) {
			return '<option value="' + ev.id + '"' + (String(ev.id) === String(r.event_id) ? ' selected' : '') + '>' + esc(ev.title) + '</option>';
		}).join('');

		var body =
			'<div class="wpeg-fs wpeg-fs--plain">' +
				'<label class="wpeg-f wpeg-f--full"><span>' + esc(__('Event', TD)) + '</span><select name="event_id" required><option value="">' + esc(__('Choose', TD)) + '</option>' + opts + '</select></label>' +
				'<label class="wpeg-f wpeg-f--full"><span>' + esc(__('Full name', TD)) + '</span><input name="name" required autofocus value="' + esc(r.name) + '"></label>' +
				'<label class="wpeg-f wpeg-f--full"><span>' + esc(__('Email', TD)) + '</span><input type="email" name="email" required value="' + esc(r.email) + '"></label>' +
				'<label class="wpeg-f wpeg-f--full"><span>' + esc(__('Phone', TD)) + '</span><input type="tel" name="phone" value="' + esc(r.phone) + '"></label>' +
				'<label class="wpeg-f"><span>' + esc(__('Organization', TD)) + '</span><input name="organization" value="' + esc(r.organization) + '"></label>' +
				'<label class="wpeg-f"><span>' + esc(__('Job title', TD)) + '</span><input name="job_title" value="' + esc(r.job_title) + '"></label>' +
				hooks.applyFilters('wpeg.attendeeForm', '', r, cfg.ui) +
				'<label class="wpeg-f wpeg-f--full"><span>' + esc(__('Status', TD)) + '</span><select name="status">' +
					'<option value="registered"' + (r.status !== 'checked_in' ? ' selected' : '') + '>' + esc(__('Not checked in', TD)) + '</option>' +
					'<option value="checked_in"' + (r.status === 'checked_in' ? ' selected' : '') + '>' + esc(__('Checked in', TD)) + '</option></select></label>' +
				(row
					? '<p class="wpeg-f--full wpeg-code">' + esc(__('Door code:', TD)) + ' <code>' + esc(r.code) + '</code></p>'
					: '<label class="wpeg-check wpeg-f--full"><input type="checkbox" name="notify" checked> ' + esc(__('Send the registration confirmation email', TD)) + '</label>') +
			'</div>';

		openDialog({
			title: row ? __('Edit attendee', TD) : __('New attendee', TD),
			submit: row ? __('Save changes', TD) : __('Add attendee', TD),
			body: body,
			onSubmit: function (form) {
				var data = hooks.applyFilters('wpeg.attendeeData', {
					id: row ? row.id : 0,
					event_id: val(form, 'event_id'), name: val(form, 'name'), email: val(form, 'email'),
					organization: val(form, 'organization'), job_title: val(form, 'job_title'), status: val(form, 'status'),
					phone: val(form, 'phone'),
					notify: row ? false : val(form, 'notify')
				}, form, val);
				return api({ path: '/wpeg/v1/admin/attendees', method: 'POST', data: data }).then(function () {
					toast(row ? __('Attendee updated.', TD) : __('Attendee added.', TD), 'success');
					return loadAttendees();
				});
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Image picker for fields created with cfg.ui.mediaField (WordPress media library) */
	/* ------------------------------------------------------------------ */

	document.addEventListener('click', function (ev) {
		var box = ev.target.closest('[data-wpeg-media]');
		if (!box) return;
		var input = box.querySelector('input[type=hidden]');
		var prev = box.querySelector('.wpeg-media__preview');
		var clear = box.querySelector('[data-wpeg-media-clear]');
		if (ev.target.closest('[data-wpeg-media-clear]')) {
			input.value = '';
			prev.textContent = __('Not selected', TD); prev.classList.add('is-empty');
			clear.hidden = true;
			return;
		}
		if (!ev.target.closest('[data-wpeg-media-pick]')) return;
		if (!wp.media) { toast(__('The media library could not be loaded. Reload the page.', TD), 'error'); return; }
		var frame = wp.media({ title: __('Choose image', TD), button: { text: __('Use this image', TD) }, library: { type: 'image' }, multiple: false });
		// The event dialog is open in the browser's top layer (modal); the media library would sit behind it and
		// could not be clicked. Close the dialog while choosing and reopen it, with the entered values, afterwards.
		var dlg = box.closest('dialog');
		if (dlg && dlg.open) {
			dlg.setAttribute('data-picking', '1');
			dlg.close();
			frame.on('close', function () {
				setTimeout(function () {
					if (!dlg.isConnected) return;
					dlg.showModal();
					dlg.removeAttribute('data-picking');
					var btn = box.querySelector('[data-wpeg-media-pick]');
					if (btn) btn.focus();
				}, 0);
			});
		}
		frame.on('select', function () {
			var a = frame.state().get('selection').first().toJSON();
			var url = (a.sizes && (a.sizes.medium || a.sizes.full) || a).url;
			input.value = a.id;
			prev.innerHTML = '<img src="' + esc(url) + '" alt="">'; prev.classList.remove('is-empty');
			clear.hidden = false;
		});
		frame.open();
	});

	/* ------------------------------------------------------------------ */

	hooks.doAction('wpeg.init', cfg);
	if (cfg.page === 'attendees') renderAttendeesPage();
	else renderEventsPage();
})();
