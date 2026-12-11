/**
 * Wani for WooCommerce: pre-fill the connection code on WooCommerce > Wani.
 *
 * The Wani dashboard opens this page as  ...page=wani-for-woocommerce#code=wani_xxx
 * The code travels in the URL fragment, so it is never sent to the server or
 * written to any access log. We copy it into the form, remove it from the
 * address bar and leave the final click ("Connect") to the merchant.
 * Plain ES5, no dependencies.
 */
(function () {
	'use strict';

	var input = document.querySelector('input[name="wani_code"]');
	if (!input) {
		return; // Already connected: the form is not on the page.
	}

	var match = /[#&]code=([^&]+)/.exec(window.location.hash || '');
	if (!match) {
		return;
	}

	var code = '';
	try {
		code = decodeURIComponent(match[1]).replace(/^\s+|\s+$/g, '');
	} catch (e) {
		return;
	}

	// Same shape the plugin accepts on the server (class-wani-connection.php).
	if (!/^[A-Za-z0-9_.\-]{8,200}$/.test(code)) {
		return;
	}

	input.value = code;

	// Remove the code from the address bar and from the browser history entry.
	if (window.history && typeof window.history.replaceState === 'function') {
		window.history.replaceState(null, '', window.location.pathname + window.location.search);
	}

	var form = input.form;
	var button = form ? form.querySelector('button[type="submit"]') : null;
	if (button) {
		button.focus();
	}
	if (typeof input.scrollIntoView === 'function') {
		input.scrollIntoView({ block: 'center' });
	}
})();
