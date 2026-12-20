(function () {
	'use strict';

	// "Test connection" on ChatNeo > Settings: sends the ERPNext values
	// currently in the form (saved or not) to an admin-only AJAX check.
	document.addEventListener('DOMContentLoaded', function () {
		var button = document.getElementById('wcw-test-connection');
		var result = document.getElementById('wcw-test-connection-result');
		if (!button || !result || typeof wcwSettingsAdmin === 'undefined') {
			return;
		}

		function show(message, ok) {
			result.textContent = message;
			result.className = 'wcw-test-result ' + (ok === true ? 'is-ok' : ok === false ? 'is-error' : '');
		}

		button.addEventListener('click', function () {
			var body = new URLSearchParams();
			body.append('action', 'wcw_test_crm_connection');
			body.append('nonce', wcwSettingsAdmin.nonce);
			body.append('base_url', document.getElementById('wcw_crm_base_url').value);
			body.append('api_key', document.getElementById('wcw_crm_api_key').value);
			body.append('api_secret', document.getElementById('wcw_crm_api_secret').value);

			button.disabled = true;
			show(wcwSettingsAdmin.testing);

			fetch(wcwSettingsAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
				.then(function (response) { return response.json(); })
				.then(function (json) {
					var message = json && json.data && json.data.message ? json.data.message : wcwSettingsAdmin.failed;
					show(message, !!(json && json.success));
				})
				.catch(function () { show(wcwSettingsAdmin.failed, false); })
				.then(function () { button.disabled = false; });
		});
	});
})();
