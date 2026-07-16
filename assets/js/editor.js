/**
 * WP OpenTranslate — Visual Editor JavaScript
 *
 * Runs inside the iframe when ?wpot_editor=1 is present.
 * Overlays clickable elements for each translatable string.
 */
(function () {
	'use strict';

	if (!window.wpotEditor) {
		return;
	}

	const apiUrl = wpotEditor.apiUrl;
	const nonce = wpotEditor.nonce;
	const currentLangId = wpotEditor.currentLanguageId;
	const defaultLangId = wpotEditor.defaultLanguageId;
	const editorLangId = wpotEditor.editorLanguageId || currentLangId;

	// Editor state.
	let activeStringId = null;

	/**
	 * Create and inject the editor sidebar.
	 */
	function createSidebar() {
		const sidebar = document.createElement('div');
		sidebar.id = 'wpot-editor-sidebar';
		sidebar.innerHTML = `
			<div id="wpot-editor-header">
				<h3>Translate</h3>
				<div id="wpot-editor-lang-selector"></div>
				<button id="wpot-editor-close">&times;</button>
			</div>
			<div id="wpot-editor-body">
				<div id="wpot-editor-original-label">Original:</div>
				<div id="wpot-editor-original"></div>
				<div id="wpot-editor-translation-area">
					<label for="wpot-editor-input">Translation:</label>
					<textarea id="wpot-editor-input" placeholder="Enter translation..."></textarea>
					<div id="wpot-editor-actions">
						<button id="wpot-editor-save" class="button button-primary">Save</button>
						<button id="wpot-editor-mark-draft" class="button">Save as Draft</button>
					</div>
					<div id="wpot-editor-feedback"></div>
				</div>
			</div>
			<div id="wpot-editor-footer">
				<small>String ID: <span id="wpot-editor-string-id">&mdash;</span></small>
			</div>
		`;
		sidebar.style.cssText = `
			position: fixed;
			top: 32px;
			right: 0;
			width: 360px;
			height: calc(100vh - 32px);
			background: #fff;
			border-left: 1px solid #ddd;
			box-shadow: -2px 0 10px rgba(0,0,0,0.1);
			z-index: 99999;
			display: flex;
			flex-direction: column;
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
			font-size: 14px;
		`;

		document.body.appendChild(sidebar);

		// Style inner elements.
		const style = document.createElement('style');
		style.textContent = `
			#wpot-editor-header {
				padding: 12px 16px;
				border-bottom: 1px solid #eee;
				display: flex;
				justify-content: space-between;
				align-items: center;
				background: #f8f9fa;
				flex-wrap: wrap;
				gap: 8px;
			}
			#wpot-editor-header h3 { margin: 0; font-size: 16px; }
			#wpot-editor-lang-selector { flex: 1; margin: 0 8px; }
			#wpot-editor-lang-selector select {
				width: 100%;
				padding: 4px 6px;
				font-size: 13px;
				border-radius: 3px;
				border: 1px solid #ccc;
			}
			#wpot-editor-close {
				background: none;
				border: none;
				font-size: 24px;
				cursor: pointer;
				color: #666;
				padding: 0;
				line-height: 1;
			}
			#wpot-editor-body {
				flex: 1;
				overflow-y: auto;
				padding: 16px;
			}
			#wpot-editor-original-label {
				font-size: 12px;
				color: #888;
				font-weight: 600;
				text-transform: uppercase;
				margin-bottom: 4px;
			}
			#wpot-editor-original {
				background: #f8f9fa;
				padding: 12px;
				border-radius: 4px;
				margin-bottom: 16px;
				border: 1px solid #e2e4e7;
				font-size: 14px;
				line-height: 1.5;
				word-break: break-word;
			}
			#wpot-editor-translation-area {
				margin-top: 16px;
			}
			#wpot-editor-translation-area label {
				font-size: 12px;
				color: #888;
				font-weight: 600;
				text-transform: uppercase;
				display: block;
				margin-bottom: 4px;
			}
			#wpot-editor-input {
				width: 100%;
				min-height: 100px;
				padding: 10px;
				border: 1px solid #ddd;
				border-radius: 4px;
				font-size: 14px;
				resize: vertical;
				font-family: inherit;
			}
			#wpot-editor-actions {
				margin-top: 12px;
				display: flex;
				gap: 8px;
			}
			#wpot-editor-actions .button {
				padding: 6px 16px;
				border-radius: 3px;
				border: 1px solid #ddd;
				background: #f0f0f1;
				cursor: pointer;
				font-size: 13px;
			}
			#wpot-editor-actions .button-primary {
				background: #2271b1;
				color: #fff;
				border-color: #2271b1;
			}
			#wpot-editor-feedback {
				margin-top: 12px;
				font-size: 13px;
			}
			#wpot-editor-footer {
				padding: 8px 16px;
				background: #f8f9fa;
				border-top: 1px solid #eee;
				font-size: 12px;
				color: #888;
			}

			/* Highlighted string */
			.wpot-editable {
				outline: 2px dashed rgba(34, 113, 177, 0.3);
				outline-offset: 2px;
				cursor: pointer;
				transition: outline-color 0.15s;
			}
			.wpot-editable:hover {
				outline-color: rgba(34, 113, 177, 0.7);
			}
			.wpot-editable.wpot-active {
				outline: 2px solid #2271b1;
				background: rgba(34, 113, 177, 0.05);
			}

			/* Translated indicator */
			.wpot-translated-indicator {
				display: inline-block;
				width: 8px;
				height: 8px;
				border-radius: 50%;
				margin-left: 4px;
				vertical-align: middle;
			}
			.wpot-translated-indicator.done { background: #008a20; }
			.wpot-translated-indicator.draft { background: #997404; }
			.wpot-translated-indicator.empty { background: #ccc; }
		`;
		document.head.appendChild(style);

		// Build language selector.
		buildLanguageSelector();

		// Event handlers.
		document.getElementById('wpot-editor-close').addEventListener('click', function () {
			window.location.href = window.location.href.replace('?wpot_editor=1', '').replace('&wpot_editor=1', '');
		});

		document.getElementById('wpot-editor-save').addEventListener('click', function () {
			saveTranslation('translated');
		});

		document.getElementById('wpot-editor-mark-draft').addEventListener('click', function () {
			saveTranslation('draft');
		});
	}

	/**
	 * Build language selector dropdown.
	 */
	function buildLanguageSelector() {
		const container = document.getElementById('wpot-editor-lang-selector');
		if (!container) return;

		const languages = wpotEditor.languages || [];
		if (languages.length < 2) {
			container.style.display = 'none';
			return;
		}

		const select = document.createElement('select');
		select.id = 'wpot-editor-lang-switch';

		languages.forEach(function (lang) {
			const option = document.createElement('option');
			option.value = lang.id;
			option.textContent = lang.name + (lang.isDefault ? ' (default)' : '');
			if (lang.id === editorLangId) {
				option.selected = true;
			}
			select.appendChild(option);
		});

		select.addEventListener('change', function () {
			const newLangId = parseInt(this.value, 10);
			const url = new URL(window.location.href);
			url.searchParams.set('wpot_editor_lang', newLangId);
			window.location.href = url.toString();
		});

		container.appendChild(select);

		// Show current language indicator.
		const currentLabel = document.createElement('span');
		currentLabel.style.cssText = 'font-size:11px;color:#666;margin-left:4px;';
		currentLabel.textContent = 'Click elements to translate into this language.';
		container.appendChild(currentLabel);
	}

	/**
	 * Save the current translation.
	 */
	function saveTranslation(status) {
		if (!activeStringId) return;

		const translatedText = document.getElementById('wpot-editor-input').value;
		const feedbackEl = document.getElementById('wpot-editor-feedback');

		feedbackEl.textContent = 'Saving...';
		feedbackEl.style.color = '#666';

		fetch(apiUrl + 'translations', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce,
			},
			body: JSON.stringify({
				string_id: activeStringId,
				language_id: editorLangId,
				translated_text: translatedText,
				status: status,
			}),
		})
			.then(function (resp) {
				if (!resp.ok) throw new Error('Network error');
				return resp.json();
			})
			.then(function (data) {
				if (data.success) {
					feedbackEl.textContent = 'Saved!';
					feedbackEl.style.color = '#008a20';
					// Update the indicator on the highlighted element.
					updateActiveIndicator(status);
					// Update displayed text in the page.
					updateActiveElementText(translatedText, status);
					setTimeout(function () {
						feedbackEl.textContent = '';
					}, 2000);
				} else {
					throw new Error(data.error || 'Unknown error');
				}
			})
			.catch(function (err) {
				feedbackEl.textContent = 'Error: ' + err.message;
				feedbackEl.style.color = '#b32d2e';
			});
	}

	/**
	 * Update the displayed text of the active element after saving.
	 */
	function updateActiveElementText(newText, status) {
		const active = document.querySelector('.wpot-active');
		if (!active) return;

		// Replace the visible text (keep the indicator dot).
		active.childNodes.forEach(function (node) {
			if (node.nodeType === Node.TEXT_NODE) {
				node.textContent = newText;
			}
		});
		// If there was no text node, prepend.
		if (active.childNodes.length === 1 && active.querySelector('.wpot-translated-indicator')) {
			active.insertBefore(document.createTextNode(newText), active.firstChild);
		}

		active.setAttribute('data-wpot-translated', status);
		active.setAttribute('data-wpot-translated-text', newText);
	}

	/**
	 * Update the translation status indicator on the active element.
	 */
	function updateActiveIndicator(status) {
		const active = document.querySelector('.wpot-active');
		if (!active) return;

		const indicator = active.querySelector('.wpot-translated-indicator');
		if (indicator) {
			indicator.className = 'wpot-translated-indicator ' + (status === 'translated' ? 'done' : 'draft');
		}
	}

	/**
	 * Open the editor for a specific string.
	 */
	function openEditor(stringId, originalText, translatedText, translationStatus) {
		activeStringId = stringId;

		document.getElementById('wpot-editor-original').textContent = originalText;
		document.getElementById('wpot-editor-input').value = translatedText || '';
		document.getElementById('wpot-editor-string-id').textContent = stringId;
		document.getElementById('wpot-editor-feedback').textContent = '';

		// Highlight the active element.
		document.querySelectorAll('.wpot-active').forEach(function (el) {
			el.classList.remove('wpot-active');
		});

		const target = document.querySelector('[data-wpot-id="' + stringId + '"]');
		if (target) {
			target.classList.add('wpot-active');
			target.scrollIntoView({ behavior: 'smooth', block: 'center' });
		}

		// Focus the input.
		document.getElementById('wpot-editor-input').focus();
	}

	/**
	 * Make all data-wpot-id elements clickable.
	 */
	function makeEditable() {
		const elements = document.querySelectorAll('[data-wpot-id]');

		elements.forEach(function (el) {
			el.classList.add('wpot-editable');

			const stringId = el.getAttribute('data-wpot-id');
			const hasTranslation = el.getAttribute('data-wpot-translated');
			let indicatorClass = 'empty';
			if (hasTranslation === 'translated') indicatorClass = 'done';
			else if (hasTranslation === 'draft') indicatorClass = 'draft';

			// Add indicator dot if not already present.
			if (!el.querySelector('.wpot-translated-indicator')) {
				const indicator = document.createElement('span');
				indicator.className = 'wpot-translated-indicator ' + indicatorClass;
				indicator.title = hasTranslation ? (hasTranslation === 'translated' ? 'Translated' : 'Draft') : 'Not translated';
				el.appendChild(indicator);
			}

			el.addEventListener('click', function (e) {
				e.preventDefault();
				e.stopPropagation();

				// Read original text from data attribute (set by server).
				const originalText = el.getAttribute('data-wpot-original') || '';
				const translatedText = el.getAttribute('data-wpot-translated-text') || '';

				openEditor(stringId, originalText, translatedText, hasTranslation || 'untranslated');
			});
		});
	}

	/**
	 * Initialize the visual editor.
	 */
	function init() {
		createSidebar();
		makeEditable();

		// Auto-open first untranslated string for the current editor language.
		const first = document.querySelector('[data-wpot-id]:not([data-wpot-translated])');
		if (first) {
			first.click();
		} else {
			// All translated — open the first one anyway.
			const any = document.querySelector('[data-wpot-id]');
			if (any) {
				any.click();
			}
		}
	}

	// Start the editor when DOM is ready.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
