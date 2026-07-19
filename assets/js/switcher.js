/**
 * WP OpenTranslate — Language Switcher JavaScript
 *
 * Frontend script for the language switcher widget/block/shortcode.
 * Handles dropdown (<select>) navigation and guards against duplicate
 * bindings and late-loaded DOM elements (e.g. via AJAX or page builders).
 */
(function () {
	'use strict';

	var SELECTOR = '.wpot-language-switcher select';
	var BOUND_ATTR = 'data-wpot-bound';

	/**
	 * Attach change handler to a single select element.
	 */
	function bind(select) {
		// Guard: already bound.
		if (select.getAttribute(BOUND_ATTR) === '1') {
			return;
		}
		select.setAttribute(BOUND_ATTR, '1');

		select.addEventListener('change', function () {
			var url = this.value;
			// Guard: don't navigate to the current page (no-op select).
			if (url && url !== window.location.href) {
				window.location.href = url;
			}
		});
	}

	/**
	 * Scan the DOM for unbound selects and attach handlers.
	 */
	function scan() {
		document.querySelectorAll(SELECTOR).forEach(function (select) {
			bind(select);
		});
	}

	// ---- Phase 1: DOM ready ----
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', scan);
	} else {
		scan();
	}

	// ---- Phase 2: MutationObserver for late-loaded elements ----
	// Catches switchers injected after initial page load (AJAX, page builders,
	// infinite scroll, etc.). Debounced via requestAnimationFrame.
	if (typeof MutationObserver !== 'undefined') {
		var raf = null;
		var observer = new MutationObserver(function () {
			if (!raf) {
				raf = requestAnimationFrame(function () {
					raf = null;
					scan();
				});
			}
		});
		observer.observe(document.documentElement, {
			childList: true,
			subtree: true,
		});
	}
})();
