/* Kapiyo – registration form */
(function () {
	'use strict';

	var __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : function (s) { return s; };

	var MESSAGES = {
		name: __('Enter your full name.', 'kapiyo'),
		email: __('Enter a valid email address.', 'kapiyo'),
		organization: __('Enter your organization.', 'kapiyo'),
		phone: __('Enter a valid phone number.', 'kapiyo'),
		consent: __('Please accept the privacy notice to continue.', 'kapiyo'),
		required: __('This field is required.', 'kapiyo')
	};

	function init(root) {
		var form = root.querySelector('.wpeg-form');
		var defaultPanel = root.querySelector('.wpeg-done');
		if (!form || !defaultPanel) return;

		var done = defaultPanel;
		var panels = root.querySelectorAll('.wpeg-done');
		var button = form.querySelector('.wpeg-button');
		var label = button.querySelector('.wpeg-button__label');
		var idleLabel = label.textContent;
		var formError = form.querySelector('.wpeg-form__error');
		var startedAt = Date.now();
		var busy = false;

		/* Cloudflare Turnstile (a placeholder is in the form when keys are set). */
		var tsBox = form.querySelector('[data-wpeg-turnstile]');
		var tsWidget = null;
		var tsToken = '';
		function tsRender() {
			if (!tsBox || tsWidget !== null) return;
			if (!window.turnstile) { setTimeout(tsRender, 300); return; }
			tsWidget = window.turnstile.render(tsBox, {
				sitekey: tsBox.getAttribute('data-sitekey'),
				action: tsBox.getAttribute('data-action'),
				size: 'flexible',
				callback: function (t) { tsToken = t; setError('turnstile', ''); },
				'expired-callback': function () { tsToken = ''; },
				'error-callback': function () { tsToken = ''; }
			});
		}
		function tsReset() {
			tsToken = '';
			if (tsWidget !== null && window.turnstile) window.turnstile.reset(tsWidget);
		}
		tsRender();

		function field(name) { return form.elements[name]; }

		/* Fields that take part in validation: every named control except the honeypot. */
		function fieldNames() {
			var names = [];
			Array.prototype.forEach.call(form.elements, function (el) {
				if (el.name && el.name !== 'website' && names.indexOf(el.name) === -1 && el.type !== 'hidden') names.push(el.name);
			});
			return names;
		}

		function setError(name, text) {
			var input = field(name);
			var wrap = input && input.closest && input.closest('.wpeg-field');
			var slot = form.querySelector('.wpeg-field__error[data-for="' + name + '"]');
			if (wrap) wrap.classList.toggle('has-error', !!text);
			if (slot) slot.textContent = text || '';
			if (input && input.setAttribute) {
				if (text) {
					input.setAttribute('aria-invalid', 'true');
					if (slot) { slot.id = slot.id || input.id + '-err'; input.setAttribute('aria-describedby', slot.id); }
				} else {
					input.removeAttribute('aria-invalid');
				}
			}
		}

		function validate(name) {
			var input = field(name);
			if (!input || !input.type) return '';
			var v = input.type === 'checkbox' ? input.checked : String(input.value || '').trim();
			var bad = false;
			var msg = '';
			if (name === 'name') bad = v.length < 3;
			else if (name === 'email') bad = !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v);
			else if (name === 'organization') bad = input.required && v.length < 2;
			else if (name === 'phone') {
				var digits = v.replace(/\D/g, '');
				bad = v ? (!/^[0-9+()\s.\-]+$/.test(v) || digits.length < 6 || digits.length > 15) : input.required;
			}
			else if (input.required) bad = !v;
			if (bad) msg = input.getAttribute('data-error') || MESSAGES[name] || MESSAGES.required;
			setError(name, msg);
			return msg;
		}

		fieldNames().forEach(function (name) {
			var input = field(name);
			if (!input || !input.addEventListener) return;
			if (input.type === 'checkbox' || input.tagName === 'SELECT') {
				input.addEventListener('change', function () { validate(name); });
				return;
			}
			// Errors show when the user leaves the field and disappear as soon as it is fixed.
			input.addEventListener('blur', function () { if (input.value.trim()) validate(name); });
			input.addEventListener('input', function () {
				var wrap = input.closest('.wpeg-field');
				if (wrap && wrap.classList.contains('has-error')) validate(name);
			});
		});

		function setBusy(state) {
			busy = state;
			button.disabled = state;
			button.classList.toggle('is-loading', state);
			label.textContent = state ? __('Sending', 'kapiyo') : idleLabel;
		}

		function payloadFromForm() {
			var payload = {};
			Array.prototype.forEach.call(form.elements, function (el) {
				if (!el.name) return;
				if (el.type === 'checkbox') payload[el.name] = el.checked;
				else if (el.type === 'radio') { if (el.checked) payload[el.name] = el.value; }
				else payload[el.name] = typeof el.value === 'string' ? el.value.trim() : el.value;
			});
			payload.website = field('website') ? field('website').value : '';
			payload.event_id = root.getAttribute('data-event');
			payload.elapsed = Date.now() - startedAt;
			if (tsBox) payload.turnstile = tsToken;
			return payload;
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (busy) return;
			formError.textContent = '';

			var first = null;
			fieldNames().forEach(function (name) {
				if (validate(name) && !first) first = field(name);
			});
			if (first) { if (first.focus) first.focus(); return; }
			if (tsBox && !tsToken) {
				setError('turnstile', __('The security check is still running. Wait a few seconds and try again.', 'kapiyo'));
				return;
			}

			var payload = payloadFromForm();

			setBusy(true);
			fetch(root.getAttribute('data-endpoint'), {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'omit',
				body: JSON.stringify(payload)
			})
				.then(function (res) {
					return res.json().catch(function () { return {}; }).then(function (data) { return { ok: res.ok, data: data }; });
				})
				.then(function (r) {
					if (r.ok && r.data && r.data.status) {
						busy = false;
						button.classList.remove('is-loading');
						/*
						 * Add-ons can show their own result panel:
						 * root.addEventListener('wpeg:registered', function (e) { e.detail.panel = el; });
						 */
						var detail = { data: r.data, payload: payload, root: root, panel: null };
						var ev;
						try { ev = new CustomEvent('wpeg:registered', { detail: detail }); } catch (x) { ev = document.createEvent('CustomEvent'); ev.initCustomEvent('wpeg:registered', false, false, detail); }
						root.dispatchEvent(ev);
						if (detail.panel) {
							done = detail.panel;
						} else {
							defaultPanel.querySelector('.wpeg-done__email').textContent = payload.email || '';
							done = defaultPanel;
						}
						showDone();
						return;
					}
					setBusy(false);
					var fields = r.data && r.data.data && r.data.data.fields;
					if (fields) {
						Object.keys(fields).forEach(function (k) { setError(k, fields[k]); });
						var f = field(Object.keys(fields)[0]);
						if (f && f.focus) f.focus();
						if (fields.turnstile) tsReset();
					} else {
						formError.textContent = (r.data && r.data.message) || __('Your registration could not be saved. Please try again.', 'kapiyo');
						tsReset(); // Turnstile tokens are single use.
					}
				})
				.catch(function () {
					setBusy(false);
					formError.textContent = __('Could not reach the server. Check your internet connection and try again.', 'kapiyo');
					tsReset();
				});
		});

		var stub = root.querySelector('.wpeg-stub');
		var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		var TEAR_MS = 900; // Matches the wpeg-tear-off duration in the CSS.
		var timers = [];

		function later(fn, ms) { timers.push(setTimeout(fn, ms)); }

		/* Final layout: the form part is gone, the stub stays in the middle, the message shows below. */
		function settle() {
			root.classList.remove('is-tearing');
			root.classList.add('is-torn');
			form.hidden = true;
			done.hidden = false;
		}

		function showDone() {
			button.disabled = true;
			label.textContent = __('Registered', 'kapiyo');

			// Keep the stub width so it does not jump after the tear.
			root.style.setProperty('--wpeg-stub-w', Math.round(stub.getBoundingClientRect().width) + 'px');

			if (reduceMotion || !stub.animate) {
				settle();
				root.classList.add('is-done');
				done.focus();
				return;
			}

			// 1) The form part tears along the perforation and drops.
			root.classList.add('is-tearing');

			// 2) The stub slides to the middle (FLIP) and the message appears below it.
			later(function () {
				var a = stub.getBoundingClientRect();
				settle();
				// The page got shorter; bring the ticket into view so it does not sit in empty space.
				var rt = root.getBoundingClientRect().top;
				if (rt < 0) window.scrollBy(0, rt - 16);
				var b = stub.getBoundingClientRect();
				stub.animate(
					[
						{ transform: 'translate(' + (a.left - b.left) + 'px,' + (a.top - b.top) + 'px)', height: a.height + 'px' },
						{ transform: 'none', height: b.height + 'px' }
					],
					{ duration: 560, easing: 'cubic-bezier(.2,.8,.2,1)' }
				);
				done.animate(
					[{ opacity: 0, transform: 'translateY(12px)' }, { opacity: 1, transform: 'none' }],
					{ duration: 420, delay: 380, easing: 'ease-out', fill: 'backwards' }
				);

				// 3) The "Registered" stamp lands on the stub.
				later(function () {
					root.classList.add('is-done');
					done.focus({ preventScroll: true });
				}, 520);
			}, TEAR_MS);
		}

		function again() {
			timers.forEach(clearTimeout);
			timers = [];
			form.reset();
			fieldNames().forEach(function (n) { setError(n, ''); });
			button.disabled = false;
			label.textContent = idleLabel;
			Array.prototype.forEach.call(panels, function (p) { p.hidden = true; });
			done = defaultPanel;
			try { root.dispatchEvent(new CustomEvent('wpeg:reset')); } catch (x) { /* old browser */ }
			form.hidden = false;
			root.classList.remove('is-done', 'is-torn', 'is-tearing', 'is-pass');
			root.style.removeProperty('--wpeg-stub-w');
			if (!reduceMotion) {
				root.classList.add('is-again');
				later(function () { root.classList.remove('is-again'); }, 500);
			}
			startedAt = Date.now();
			tsReset();
			if (field('name')) field('name').focus({ preventScroll: true });
		}
		Array.prototype.forEach.call(root.querySelectorAll('[data-wpeg-again]'), function (b) { b.addEventListener('click', again); });
	}

	function boot() {
		Array.prototype.forEach.call(document.querySelectorAll('[data-wpeg-register]'), init);
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
	else boot();
})();
