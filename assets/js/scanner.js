/* Kapiyo – door check-in
 * Camera: the browser's built-in BarcodeDetector when available, otherwise html5-qrcode.
 * Handheld barcode scanners (which type like a keyboard) and typed codes also work. */
(function () {
	'use strict';

	var i18n = window.wp && window.wp.i18n;
	var __ = i18n ? i18n.__ : function (s) { return s; };
	var sprintf = i18n ? i18n.sprintf : function (s, a) { return String(s).replace('%s', a); };

	var root = document.querySelector('[data-wpeg-scanner]');
	if (!root) return;
	// Theme containers (transform, contain, ...) can trap a "position: fixed" element inside the
	// content column; for full screen the door screen is moved directly under <body>.
	if (root.parentNode !== document.body) document.body.appendChild(root);

	var $ = function (sel) { return root.querySelector(sel); };
	var ui = {
		reader: $('[data-reader]'),
		hint: $('[data-hint]'),
		checked: $('[data-checked]'),
		total: $('[data-total]'),
		progress: $('[data-progress]'),
		result: $('[data-result]'),
		rTitle: $('[data-r-title]'),
		rPhoto: $('[data-r-photo]'),
		rName: $('[data-r-name]'),
		rMeta: $('[data-r-meta]'),
		rMsg: $('[data-r-msg]'),
		next: $('[data-next]'),
		sheet: $('[data-sheet]'),
		sound: $('[data-sound]'),
		manual: $('[data-manual]')
	};
	var cfg = {
		event: root.getAttribute('data-event'),
		endpoint: root.getAttribute('data-endpoint'),
		stats: root.getAttribute('data-stats'),
		nonce: root.getAttribute('data-nonce'),
		lib: root.getAttribute('data-lib')
	};

	var HINT_READY = __('Hold the code on the badge inside the frame.', 'kapiyo');
	var busy = false;
	var last = { code: '', at: 0 };
	var closeTimer = null;
	var html5 = null;
	var soundOn = readPref();

	/* ---------------- Feedback: sound and vibration ---------------- */

	var audio = null;
	function ensureAudio() {
		if (audio) return audio;
		var Ctx = window.AudioContext || window.webkitAudioContext;
		if (Ctx) audio = new Ctx();
		return audio;
	}
	root.addEventListener('pointerdown', ensureAudio, { once: true });

	function tone(freq, start, dur) {
		var ctx = ensureAudio();
		if (!ctx) return;
		if (ctx.state === 'suspended') ctx.resume();
		var o = ctx.createOscillator();
		var g = ctx.createGain();
		o.type = 'sine';
		o.frequency.value = freq;
		var t = ctx.currentTime + start;
		g.gain.setValueAtTime(0.0001, t);
		g.gain.exponentialRampToValueAtTime(0.3, t + 0.01);
		g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
		o.connect(g).connect(ctx.destination);
		o.start(t);
		o.stop(t + dur + 0.02);
	}

	function feedback(state) {
		if (soundOn) {
			try {
				if (state === 'success') { tone(880, 0, 0.12); tone(1320, 0.1, 0.16); }
				else if (state === 'warning') { tone(660, 0, 0.14); tone(660, 0.2, 0.14); }
				else { tone(220, 0, 0.45); }
			} catch (e) { /* no audio: carry on silently */ }
		}
		if (navigator.vibrate) {
			navigator.vibrate(state === 'success' ? 60 : state === 'warning' ? [80, 80, 80] : [250, 100, 250]);
		}
	}

	function readPref() {
		try { return localStorage.getItem('wpeg_sound') !== '0'; } catch (e) { return true; }
	}
	function setSound(on) {
		soundOn = on;
		ui.sound.setAttribute('aria-pressed', on ? 'true' : 'false');
		ui.sound.setAttribute('aria-label', on ? __('Turn sound off', 'kapiyo') : __('Turn sound on', 'kapiyo'));
		try { localStorage.setItem('wpeg_sound', on ? '1' : '0'); } catch (e) { /* ignore */ }
	}
	setSound(soundOn);
	ui.sound.addEventListener('click', function () { setSound(!soundOn); });

	/* ---------------- Counter ---------------- */

	function setCounts(c) {
		if (!c) return;
		ui.checked.textContent = c.checked;
		ui.total.textContent = c.total;
		ui.progress.style.width = (c.total ? Math.min(100, c.checked / c.total * 100) : 0) + '%';
	}

	function pollStats() {
		if (document.hidden) return;
		fetch(cfg.stats, { headers: { 'X-WP-Nonce': cfg.nonce }, credentials: 'same-origin' })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (d) { if (d && d.counts && !busy) setCounts(d.counts); })
			.catch(function () { /* tries again next round */ });
	}
	setInterval(pollStats, 20000);

	/* ---------------- Code handling ---------------- */

	function handle(raw, force) {
		var code = String(raw || '').trim();
		if (!code || busy) return;
		var now = Date.now();
		// The camera sees the same badge repeatedly; the same code is not resent within 4 seconds.
		if (!force && code === last.code && now - last.at < 4000) return;
		last = { code: code, at: now };
		send(code);
	}

	function send(code) {
		busy = true;
		root.classList.add('is-busy');
		ui.hint.textContent = __('Checking…', 'kapiyo');

		fetch(cfg.endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify({ event_id: cfg.event, code: code })
		})
			.then(function (res) {
				return res.json().catch(function () { return {}; }).then(function (data) { return { res: res, data: data }; });
			})
			.then(function (r) {
				if (r.res.status === 401 || r.res.status === 403) {
					var expired = r.data && (r.data.code === 'rest_cookie_invalid_nonce' || r.data.code === 'rest_forbidden');
					show({
						status: 'error',
						title: expired ? __('Session expired', 'kapiyo') : __('Request refused', 'kapiyo'),
						message: expired ? __('Reload the page and log in again.', 'kapiyo') : (r.data.message || '')
					});
					return;
				}
				if (!r.res.ok) {
					show({ status: 'error', title: __('Could not check', 'kapiyo'), message: r.data.message || __('Server error.', 'kapiyo') });
					return;
				}
				show(r.data);
			})
			.catch(function () {
				show({ status: 'error', title: __('No connection', 'kapiyo'), message: __('Could not reach the server. Check the internet connection and scan the badge again.', 'kapiyo') });
				last = { code: '', at: 0 }; // let the same badge be retried right away
			});
	}

	function show(d) {
		var state = d.status === 'success' ? 'success' : d.status === 'warning' ? 'warning' : 'error';
		ui.result.setAttribute('data-state', state);
		ui.rTitle.textContent = d.title || '';
		// Add-ons may return a photo so staff can compare faces.
		if (ui.rPhoto) {
			var hasPhoto = typeof d.photo === 'string' && d.photo.indexOf('https://') === 0;
			ui.rPhoto.hidden = !hasPhoto;
			ui.result.classList.toggle('has-photo', hasPhoto);
			if (hasPhoto) {
				ui.rPhoto.onerror = function () { ui.rPhoto.hidden = true; ui.result.classList.remove('has-photo'); };
				ui.rPhoto.src = d.photo;
			} else {
				ui.rPhoto.removeAttribute('src');
			}
		}
		ui.rName.textContent = d.name || '';
		ui.rMeta.textContent = [d.job_title, d.organization].filter(Boolean).join(', ');
		ui.rMsg.textContent = d.message || '';
		ui.result.hidden = false;
		ui.result.classList.remove('is-timed');
		setCounts(d.counts);
		feedback(state);

		clearTimeout(closeTimer);
		if (state === 'success') {
			// A successful check-in closes by itself so the queue keeps moving.
			void ui.result.offsetWidth;
			// With a photo the result stays a little longer so staff can compare faces.
			var ms = ui.result.classList.contains('has-photo') ? 3000 : 1800;
			ui.result.style.setProperty('--wpeg-timer', ms + 'ms');
			ui.result.classList.add('is-timed');
			closeTimer = setTimeout(closeResult, ms);
		}
		ui.next.focus({ preventScroll: true });
	}

	function closeResult() {
		clearTimeout(closeTimer);
		ui.result.hidden = true;
		ui.result.classList.remove('is-timed');
		busy = false;
		root.classList.remove('is-busy');
		ui.hint.textContent = HINT_READY;
	}
	ui.next.addEventListener('click', closeResult);

	/* ---------------- Typed code ---------------- */

	var sheetInput = ui.sheet.querySelector('input');
	ui.manual.addEventListener('click', function () {
		ui.sheet.hidden = false;
		sheetInput.value = '';
		sheetInput.focus();
	});
	ui.sheet.querySelector('[data-sheet-close]').addEventListener('click', function () { ui.sheet.hidden = true; });
	ui.sheet.addEventListener('submit', function (e) {
		e.preventDefault();
		var v = sheetInput.value.trim().toUpperCase();
		if (!v) { sheetInput.focus(); return; }
		if (!/^EV-/.test(v) && /^[A-Z0-9]{12}$/.test(v)) v = 'EV-' + v; // add "EV-" if it was left out
		ui.sheet.hidden = true;
		if (busy) closeResult();
		handle(v, true);
	});

	/* ---------------- Handheld scanner (keyboard input) ---------------- */

	var buf = '';
	var lastKey = 0;
	document.addEventListener('keydown', function (e) {
		if (!ui.sheet.hidden) {
			if (e.key === 'Escape') ui.sheet.hidden = true;
			return;
		}
		var now = Date.now();
		if (now - lastKey > 120) buf = ''; // scanners send characters very quickly
		lastKey = now;

		if (e.key === 'Enter') {
			if (buf.length >= 4) {
				e.preventDefault();
				var code = buf;
				buf = '';
				if (busy) closeResult();
				handle(code, true);
			} else if (!ui.result.hidden) {
				e.preventDefault();
				closeResult();
			}
			buf = '';
			return;
		}
		if (e.key === 'Escape' && !ui.result.hidden) { closeResult(); return; }
		if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) buf += e.key;
	});

	/* ---------------- Camera ---------------- */

	var retryBtn = $('[data-retry]');
	var detail = $('[data-detail]');
	var started = false;
	var starting = false;
	var stream = null;
	var loopTimer = null;

	function errName(err) {
		if (!err) return 'Unknown';
		if (err.name) return err.name;
		// html5-qrcode returns some errors as plain text: "NotAllowedError: Permission denied"
		var m = /([A-Za-z]+Error)/.exec(String(err));
		return m ? m[1] : 'Unknown';
	}

	function cameraError(err) {
		var name = errName(err);
		var msg;
		if (name === 'Insecure' || !window.isSecureContext) {
			msg = __('The camera only works over HTTPS. Open the page with https://; meanwhile you can type codes or use a handheld scanner.', 'kapiyo');
		} else if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') {
			msg = __('Camera permission was not granted. Allow camera access for this site from the icon in the address bar and try again.', 'kapiyo');
		} else if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || name === 'OverconstrainedError') {
			msg = __('No usable camera was found on this device. You can type codes or use a handheld scanner.', 'kapiyo');
		} else if (name === 'NotReadableError' || name === 'TrackStartError' || name === 'AbortError') {
			msg = __('The camera may be in use by another app (Teams, Zoom, another tab). Close it and try again.', 'kapiyo');
		} else if (name === 'LibError') {
			msg = __('The QR scanning library could not be loaded. You can type codes or use a handheld scanner.', 'kapiyo');
		} else if (name === 'Timeout') {
			msg = __('The camera did not respond. Accept the browser camera permission prompt and try again.', 'kapiyo');
		} else {
			msg = __('The camera could not be started. Try again or type the code.', 'kapiyo');
		}
		ui.hint.textContent = msg;
		if (detail) detail.textContent = sprintf(__('Technical detail: %s', 'kapiyo'), name + (window.BarcodeDetector ? ' (BarcodeDetector)' : ' (html5-qrcode)'));
		if (retryBtn) retryBtn.hidden = name === 'Insecure' || !window.isSecureContext;
		root.classList.add('no-camera');
		starting = false;
	}

	function ready() {
		started = true;
		starting = false;
		root.classList.remove('no-camera');
		if (retryBtn) retryBtn.hidden = true;
		if (detail) detail.textContent = '';
		ui.hint.textContent = HINT_READY;
	}

	function stopAll() {
		clearTimeout(loopTimer);
		if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
		if (html5) { try { html5.stop().catch(function () {}); } catch (e) { /* ignore */ } html5 = null; }
		ui.reader.innerHTML = '';
	}

	function startNative() {
		var detector = new window.BarcodeDetector({ formats: ['qr_code'] });
		var video = document.createElement('video');
		video.setAttribute('playsinline', '');
		video.setAttribute('muted', '');
		video.muted = true;
		video.autoplay = true;
		ui.reader.appendChild(video);

		return navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 1280 } }, audio: false })
			.then(function (s) {
				stream = s;
				video.srcObject = s;
				return video.play();
			})
			.then(function () {
				ready();
				var loop = function () {
					if (!busy && !document.hidden && video.readyState >= 2) {
						detector.detect(video).then(function (codes) {
							if (codes && codes.length) handle(codes[0].rawValue);
						}).catch(function () {});
					}
					loopTimer = setTimeout(loop, 140);
				};
				loop();
			});
	}

	function loadLib() {
		return new Promise(function (resolve, reject) {
			if (window.Html5Qrcode) { resolve(); return; }
			if (!cfg.lib) { reject({ name: 'LibError' }); return; }
			var s = document.createElement('script');
			s.src = cfg.lib;
			s.async = true;
			s.setAttribute('data-no-optimize', '1');
			s.onload = function () { window.Html5Qrcode ? resolve() : reject({ name: 'LibError' }); };
			s.onerror = function () { reject({ name: 'LibError' }); };
			document.head.appendChild(s);
		});
	}

	function startLib() {
		return loadLib().then(function () {
			html5 = new window.Html5Qrcode(ui.reader.id, { verbose: false });
			return html5.start(
				{ facingMode: 'environment' },
				{
					fps: 12,
					qrbox: function (w, h) { var s = Math.floor(Math.min(w, h) * 0.72); return { width: s, height: s }; }
				},
				function (text) { handle(text); },
				function () {}
			);
		}).then(ready);
	}

	function startCamera() {
		if (starting) return;
		if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
			cameraError({ name: 'Insecure' });
			return;
		}
		starting = true;
		started = false;
		stopAll();
		ui.hint.textContent = __('Starting the camera…', 'kapiyo');
		if (retryBtn) retryBtn.hidden = true;

		// If the permission prompt is left open or something hangs, do not wait forever.
		var watchdog = setTimeout(function () { if (!started) cameraError({ name: 'Timeout' }); }, 12000);

		var useNative = 'BarcodeDetector' in window && window.BarcodeDetector.getSupportedFormats
			? window.BarcodeDetector.getSupportedFormats().then(function (f) { return f.indexOf('qr_code') > -1; }).catch(function () { return false; })
			: Promise.resolve(false);

		useNative
			.then(function (native) { return native ? startNative() : startLib(); })
			.then(function () { clearTimeout(watchdog); })
			.catch(function (err) { clearTimeout(watchdog); cameraError(err); });
	}

	if (retryBtn) retryBtn.addEventListener('click', startCamera);

	/* ---------------- Keep the screen on ---------------- */

	var wakeLock = null;
	function keepAwake() {
		if (!('wakeLock' in navigator) || document.hidden) return;
		navigator.wakeLock.request('screen').then(function (l) { wakeLock = l; }).catch(function () {});
	}
	document.addEventListener('visibilitychange', function () {
		if (!document.hidden) { keepAwake(); pollStats(); }
	});

	keepAwake();
	startCamera();
})();
