/**
 * The test search of the Nexar settings (D-1661): the shared button announces `taxmod:action`; the page is opened again with the
 * typed part number, so nothing of the settings form around it is sent.
 */
(function () {
	'use strict';

	document.addEventListener('taxmod:action', function (event) {
		if (event.detail.action !== 'taxapinexar-test') {
			return;
		}

		var field = document.getElementById('taxapinexar_test');
		var url = new URL(window.location.href);

		url.searchParams.set('taxapinexar_test', field ? field.value : '');
		window.location.href = url.toString();
	});
}());
