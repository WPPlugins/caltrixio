/**
 * Caltrixio for WooCommerce: the settings page follows a historical data sync while it
 * runs. Settings come from window.caltrixioAdmin (printed before this script).
 */
(function () {
	var c = window.caltrixioAdmin;
	var box = document.getElementById('caltrixio-sync');
	// The spinner is active only while a sync runs.
	if (!c || !box || !box.querySelector('.spinner.is-active')) {
		return;
	}
	var stalled = document.querySelector('.caltrixio-sync__stalled');
	var timer = setInterval(function () {
		fetch(c.url + '?action=' + encodeURIComponent(c.action) + '&_ajax_nonce=' + encodeURIComponent(c.nonce), { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				if (!r || !r.success) { return; }
				var d = r.data, text = box.querySelector('.caltrixio-sync__text'), when = box.querySelector('.caltrixio-sync__when');
				if (text.textContent !== d.text && when) { when.textContent = c.now; }
				text.textContent = d.text;
				stalled.hidden = !d.stalled;
				if (!d.running) {
					box.querySelector('.spinner').classList.remove('is-active');
					clearInterval(timer);
				}
			})
			.catch(function () {});
	}, 4000);
})();
