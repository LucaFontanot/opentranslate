/**
 * WP OpenTranslate — Language Switcher JavaScript
 *
 * Simple frontend script for the language switcher widget/block/shortcode.
 */
(function () {
	'use strict';

	/**
	 * Initialize language switcher behavior.
	 */
	function init() {
		// Dropdown-style switchers.
		document.querySelectorAll('.wpot-language-switcher select').forEach(function (select) {
			select.addEventListener('change', function () {
				const url = this.value;
				if (url) {
					window.location.href = url;
				}
			});
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
