/**
 * Captures the email a guest types at checkout so an abandoned checkout can be linked to
 * a person. Works with the classic checkout (#billing_email) and the Checkout block (#email).
 */
(function () {
	var EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
	var sent = '';

	function capture(event) {
		var el = event.target;
		if (!el || (el.id !== 'billing_email' && el.id !== 'email')) return;
		var value = (el.value || '').trim().toLowerCase();
		if (!EMAIL.test(value) || value === sent || !window.caltrixio) return;
		sent = value;
		window.caltrixio.identify({ email: value });
	}

	// Delegated listeners: the Checkout block renders fields after page load.
	document.addEventListener('change', capture, true);
	document.addEventListener('blur', capture, true);
})();
