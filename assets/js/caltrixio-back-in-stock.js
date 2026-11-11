/**
 * Caltrixio for WooCommerce: the "Notify me when it's back" form on sold-out product
 * pages. Submits the form and, on variable products, follows the selected variation.
 * Settings come from window.caltrixioBackInStock (printed before this script).
 *
 * The nonce is fetched when the shopper submits, not printed in the page: a page cache
 * can serve the product page long after a printed nonce has expired.
 */
(function () {
	var c = window.caltrixioBackInStock;
	if (!c) {
		return;
	}

	function post(params) {
		return fetch(c.url, { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: new URLSearchParams(params) })
			.then(function (r) { return r.json(); });
	}

	function freshNonce() {
		return post({ action: c.nonceAction }).then(function (r) {
			if (!r || !r.success || !r.data || !r.data.nonce) {
				throw new Error('nonce');
			}
			return r.data.nonce;
		});
	}

	document.querySelectorAll('form.caltrixio-bis').forEach(function (form) {
		var variation = '';
		var status = form.querySelector('.caltrixio-bis__status');
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			form.querySelector('button').disabled = true;
			freshNonce()
				.then(function (nonce) {
					return post({
						action: c.action, _ajax_nonce: nonce, product_id: form.dataset.product, variation_id: variation,
						email: form.email.value, optin: form.optin.checked ? '1' : ''
					});
				})
				.then(function (r) { status.textContent = r && r.success ? c.done : c.error; if (r && r.success) { form.querySelector('.caltrixio-bis__row').hidden = true; form.querySelector('.caltrixio-bis__optin').hidden = true; } })
				.catch(function () { status.textContent = c.error; })
				.finally(function () { form.querySelector('button').disabled = false; });
		});
		// Variable products: show the form only for a sold-out variation.
		if (window.jQuery) {
			var $cart = window.jQuery('form.variations_form');
			$cart.on('found_variation', function (_, v) { variation = String(v.variation_id); form.hidden = !!v.is_in_stock; });
			$cart.on('reset_data', function () { variation = ''; if ($cart.length) form.hidden = true; });
		}
	});
})();
