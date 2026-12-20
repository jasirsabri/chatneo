(function () {
	'use strict';

	// Submissions page: select-all, enabling Apply only when rows and an
	// action are chosen, and a confirmation before a bulk delete.
	document.addEventListener('DOMContentLoaded', function () {
		var form = document.getElementById('wcw-submissions-form');
		if (!form) {
			return;
		}

		var selectAll = document.getElementById('wcw-select-all');
		var actionSelect = document.getElementById('wcw-bulk-action');
		var applyBtn = document.getElementById('wcw-bulk-apply');
		var strings = typeof wcwSubmissionsAdmin !== 'undefined' ? wcwSubmissionsAdmin : {};

		function rowBoxes() {
			return form.querySelectorAll('.wcw-row-checkbox');
		}

		function updateApply() {
			var anyChecked = Array.prototype.some.call(rowBoxes(), function (cb) {
				return cb.checked;
			});
			if (applyBtn) {
				applyBtn.disabled = !anyChecked || !actionSelect || actionSelect.value === '';
			}
		}

		if (selectAll) {
			selectAll.addEventListener('change', function () {
				rowBoxes().forEach(function (cb) {
					cb.checked = selectAll.checked;
				});
				updateApply();
			});
		}

		form.addEventListener('change', function (e) {
			if (e.target && e.target.classList.contains('wcw-row-checkbox') && !e.target.checked && selectAll) {
				selectAll.checked = false;
			}
			updateApply();
		});

		form.addEventListener('submit', function (e) {
			if (actionSelect && actionSelect.value === 'delete' && strings.confirmDelete && !window.confirm(strings.confirmDelete)) {
				e.preventDefault();
			}
		});

		updateApply();
	});
})();
