(function () {
	'use strict';
	var input = document.getElementById('pmalite-filter');
	var table = document.querySelector('.pmalite-table');
	if (!input || !table) { return; }

	var chips = document.querySelectorAll('.pmalite-chip');
	var group = 'all';

	function apply() {
		var needle = input.value.trim().toLowerCase();
		var rows = table.querySelectorAll('tbody tr[data-name]');
		for (var i = 0; i < rows.length; i++) {
			var r = rows[i];
			var g = r.getAttribute('data-group');
			var okGroup = group === 'all' || (group === 'linked' ? g !== 'other' : g === group);
			var okText = needle === '' || r.getAttribute('data-name').indexOf(needle) !== -1;
			r.style.display = okGroup && okText ? '' : 'none';
		}
	}

	input.addEventListener('input', apply);
	for (var c = 0; c < chips.length; c++) {
		chips[c].addEventListener('click', function () {
			for (var k = 0; k < chips.length; k++) { chips[k].classList.remove('is-active'); }
			this.classList.add('is-active');
			group = this.getAttribute('data-group');
			apply();
		});
	}
})();
