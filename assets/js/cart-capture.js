/**
 * Wani for WooCommerce: checkout contact capture.
 *
 * Sends the phone / email / name to the store's own REST route as soon as the
 * customer types them, so an abandoned cart can be recovered even if they
 * never press "Place order". Works with the classic checkout and with the
 * Cart & Checkout blocks. Plain ES5, no dependencies.
 */
(function () {
	'use strict';

	var cfg = window.waniCapture || {};
	if (!cfg.endpoint) {
		return;
	}

	var DEBOUNCE = cfg.debounce || 900;
	var timer = null;
	var pending = null;
	var lastSent = '';

	var ARABIC_DIGITS = {
		'\u0660': '0', '\u0661': '1', '\u0662': '2', '\u0663': '3', '\u0664': '4',
		'\u0665': '5', '\u0666': '6', '\u0667': '7', '\u0668': '8', '\u0669': '9',
		'\u06F0': '0', '\u06F1': '1', '\u06F2': '2', '\u06F3': '3', '\u06F4': '4',
		'\u06F5': '5', '\u06F6': '6', '\u06F7': '7', '\u06F8': '8', '\u06F9': '9'
	};

	function asciiDigits(value) {
		return String(value || '').replace(/[\u0660-\u0669\u06F0-\u06F9]/g, function (ch) {
			return ARABIC_DIGITS[ch];
		});
	}

	function clean(data) {
		var phone = asciiDigits(data.phone).replace(/[^\d+]/g, '');
		var email = String(data.email || '').trim();
		return {
			phone: phone.replace(/\D/g, '').length >= 8 ? phone : '',
			email: /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) ? email : '',
			first_name: String(data.first_name || '').trim(),
			last_name: String(data.last_name || '').trim(),
			country: String(data.country || '').trim().toUpperCase()
		};
	}

	function signature(data) {
		return [data.phone, data.email, data.first_name, data.last_name, data.country].join('|');
	}

	function schedule(data) {
		if (!data.phone && !data.email) {
			return;
		}
		pending = data;
		window.clearTimeout(timer);
		timer = window.setTimeout(function () {
			flush(false);
		}, DEBOUNCE);
	}

	function flush(useBeacon) {
		if (!pending) {
			return;
		}
		var data = pending;
		pending = null;

		var sig = signature(data);
		if (sig === lastSent) {
			return;
		}
		lastSent = sig;

		var body = JSON.stringify(data);

		if (useBeacon && navigator.sendBeacon) {
			try {
				navigator.sendBeacon(cfg.endpoint, new Blob([body], { type: 'application/json' }));
				return;
			} catch (e) { /* fall through to fetch */ }
		}

		if (window.fetch) {
			window.fetch(cfg.endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: true,
				headers: { 'Content-Type': 'application/json' },
				body: body
			}).catch(function () { /* never break the checkout */ });
		}
	}

	// ---- Classic checkout --------------------------------------------------
	var CLASSIC_IDS = {
		billing_phone: 1,
		billing_email: 1,
		billing_first_name: 1,
		billing_last_name: 1,
		billing_country: 1
	};

	function field(id) {
		var el = document.getElementById(id);
		return el ? el.value : '';
	}

	function readClassic() {
		return clean({
			phone: field('billing_phone'),
			email: field('billing_email'),
			first_name: field('billing_first_name'),
			last_name: field('billing_last_name'),
			country: field('billing_country')
		});
	}

	function onClassicEvent(event) {
		var target = event.target;
		if (target && target.id && CLASSIC_IDS[target.id]) {
			schedule(readClassic());
		}
	}

	['input', 'change', 'focusout'].forEach(function (name) {
		document.addEventListener(name, onClassicEvent, true);
	});

	// Pre-filled values (logged-in customers, browser autofill).
	window.setTimeout(function () {
		if (document.getElementById('billing_phone') || document.getElementById('billing_email')) {
			schedule(readClassic());
		}
	}, 1500);

	// ---- Cart & Checkout blocks ---------------------------------------------
	function readBlocks() {
		var store;
		try {
			store = window.wp.data.select('wc/store/cart');
		} catch (e) {
			return null;
		}
		if (!store || typeof store.getCustomerData !== 'function') {
			return null;
		}
		var customer = store.getCustomerData() || {};
		var billing = customer.billingAddress || {};
		var shipping = customer.shippingAddress || {};
		return clean({
			phone: billing.phone || shipping.phone,
			email: billing.email,
			first_name: billing.first_name || shipping.first_name,
			last_name: billing.last_name || shipping.last_name,
			country: billing.country || shipping.country
		});
	}

	function bindBlocks(tries) {
		if (!window.wp || !window.wp.data || typeof window.wp.data.subscribe !== 'function') {
			return;
		}
		if (readBlocks() === null) {
			// The store registers a moment after the page loads: poll for ~20s.
			if (tries < 40) {
				window.setTimeout(function () { bindBlocks(tries + 1); }, 500);
			}
			return;
		}
		var lastSig = '';
		window.wp.data.subscribe(function () {
			var data = readBlocks();
			if (!data) {
				return;
			}
			var sig = signature(data);
			if (sig === lastSig) {
				return;
			}
			lastSig = sig;
			schedule(data);
		});
	}

	bindBlocks(0);

	// ---- Leaving the page ---------------------------------------------------
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') {
			flush(true);
		}
	});
	window.addEventListener('pagehide', function () {
		flush(true);
	});
})();
