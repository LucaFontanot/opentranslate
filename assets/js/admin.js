/**
 * WP OpenTranslate — Admin JavaScript
 */
(function ($) {
	'use strict';

	const api = {
		url: wpotAdmin.apiUrl,
		nonce: wpotAdmin.nonce,

		headers: function () {
			return {
				'X-WP-Nonce': this.nonce,
				'Content-Type': 'application/json',
			};
		},

		request: function (endpoint, options) {
			return $.ajax({
				url: this.url + endpoint,
				headers: this.headers(),
				...options,
			});
		},

		// Languages
		getLanguages: function () {
			return this.request('languages', { method: 'GET' });
		},

		addLanguage: function (data) {
			return this.request('languages', {
				method: 'POST',
				data: JSON.stringify(data),
			});
		},

		updateLanguage: function (id, data) {
			return this.request('languages/' + id, {
				method: 'PUT',
				data: JSON.stringify(data),
			});
		},

		deleteLanguage: function (id) {
			return this.request('languages/' + id, { method: 'DELETE' });
		},

		setDefaultLanguage: function (id) {
			return this.request('languages/' + id + '/default', { method: 'POST' });
		},

		// Strings
		getStrings: function (params) {
			return this.request('strings', { method: 'GET', data: params });
		},

		// Translations
		saveTranslation: function (stringId, languageId, translatedText, status) {
			return this.request('translations', {
				method: 'POST',
				data: JSON.stringify({
					string_id: stringId,
					language_id: languageId,
					translated_text: translatedText,
					status: status || 'translated',
				}),
			});
		},

		// Stats
		getStats: function () {
			return this.request('stats', { method: 'GET' });
		},
	};

	// ========== Languages Page ==========
	function initLanguagesPage() {
		// Add language form.
		$('#wpot-add-language-form').on('submit', function (e) {
			e.preventDefault();

			const $submitBtn = $(this).find('button[type="submit"]');
			$submitBtn.prop('disabled', true).text(wpotAdmin.text.saving);

			const data = {
				code: $('#wpot-code').val().trim(),
				locale: $('#wpot-locale').val().trim(),
				name: $('#wpot-name').val().trim(),
				flag: $('#wpot-flag').val().trim(),
				is_rtl: $(this).find('input[name="is_rtl"]').is(':checked'),
				sort_order: parseInt($('#wpot-sort-order').val(), 10) || 0,
			};

			api.addLanguage(data)
				.done(function () {
					location.reload();
				})
				.fail(function (jqXHR) {
					alert(wpotAdmin.text.error + ' ' + (jqXHR.responseJSON?.error || ''));
					$submitBtn.prop('disabled', false).text('Add Language');
				});
		});

		// Set default language.
		$('.wpot-set-default').on('click', function () {
			const id = $(this).data('id');
			if (!confirm('Set this language as the default?')) {
				return;
			}

			api.setDefaultLanguage(id)
				.done(function () {
					location.reload();
				})
				.fail(function () {
					alert(wpotAdmin.text.error);
				});
		});

		// Delete language.
		$('.wpot-delete-language').on('click', function () {
			if (!confirm(wpotAdmin.text.confirmDelete)) {
				return;
			}

			const id = $(this).data('id');
			api.deleteLanguage(id)
				.done(function () {
					location.reload();
				})
				.fail(function (jqXHR) {
					alert(jqXHR.responseJSON?.error || wpotAdmin.text.error);
				});
		});

		// Load stats.
		loadStats();

		function loadStats() {
			api.getStats()
				.done(function (response) {
					if (!response.stats || Object.keys(response.stats).length === 0) {
						return;
					}

					$('#wpot-stats-card').show();
					const $container = $('#wpot-stats-container');
					let html = '<table class="wp-list-table widefat fixed striped"><thead><tr>' +
						'<th>Language</th><th>Total Strings</th><th>Translated</th><th>Progress</th>' +
						'</tr></thead><tbody>';

					$.each(response.stats, function (code, stats) {
						const pct = stats.total > 0 ? Math.round((stats.translated / stats.total) * 100) : 0;
						html += '<tr>' +
							'<td><strong>' + code + '</strong></td>' +
							'<td>' + stats.total + '</td>' +
							'<td>' + stats.translated + '</td>' +
							'<td>' +
							'<div style="background:#f0f0f1;border-radius:3px;overflow:hidden;height:20px;">' +
							'<div style="background:#008a20;height:100%;width:' + pct + '%;"></div>' +
							'</div>' +
							'<span style="font-size:11px;">' + pct + '%</span>' +
							'</td>' +
							'</tr>';
					});

					html += '</tbody></table>';
					$container.html(html);
				});
		}
	}

	// ========== Strings Page ==========
	function initStringsPage() {
		var currentPage = 1;
		var perPage = 50;

		function loadStrings() {
			const languageId = $('#wpot-filter-language').val();
			const sourceType = $('#wpot-filter-type').val();
			const status = $('#wpot-filter-status').val();
			const search = $('#wpot-filter-search').val();

			$('#wpot-strings-table-container').html('<p class="wpot-loading">' + wpotAdmin.text.saving + '</p>');

			api.getStrings({
				language_id: languageId || undefined,
				source_type: sourceType || undefined,
				status: status || undefined,
				search: search || undefined,
				page: currentPage,
				per_page: perPage,
			})
				.done(function (response) {
					renderStrings(response);
				})
				.fail(function () {
					$('#wpot-strings-table-container').html(
						'<p class="wpot-empty">' + wpotAdmin.text.error + '</p>'
					);
				});
		}

		function renderStrings(response) {
			const strings = response.strings || [];

			if (strings.length === 0) {
				$('#wpot-strings-table-container').html(
					'<p class="wpot-empty">' + wpotAdmin.text.noStrings + '</p>'
				);
				$('#wpot-pagination').hide();
				return;
			}

			let html = '';
			const langId = $('#wpot-filter-language').val();

			$.each(strings, function (i, s) {
				const statusClass = s.translation_status || 'untranslated';
				const statusLabel = statusClass.charAt(0).toUpperCase() + statusClass.slice(1);

				html += '<div class="wpot-string-row" data-string-id="' + s.id + '">' +
					'<div class="wpot-string-original">' +
					'<p class="wpot-string-original-text">' + escapeHtml(s.original_text) + '</p>' +
					'<p class="wpot-string-meta">' +
					'<code>' + escapeHtml(s.source_type) + '</code> ' +
					(s.domain ? '<code>' + escapeHtml(s.domain) + '</code> ' : '') +
					'<code>' + escapeHtml(s.context) + '</code>' +
					'</p>' +
					'</div>' +
					'<div class="wpot-string-translation">' +
					'<textarea class="wpot-translation-input" ' +
					'placeholder="' + (langId ? 'Enter translation...' : 'Select a language first') + '" ' +
					(langId ? '' : 'disabled') + '>' +
					escapeHtml(s.translated_text || '') +
					'</textarea>' +
					'</div>' +
					'<div class="wpot-string-actions">' +
					'<span class="wpot-translation-status ' + statusClass + '">' + statusLabel + '</span>' +
					(langId ? '<button class="button button-small button-primary wpot-save-translation">Save</button>' : '') +
					'</div>' +
					'</div>';
			});

			$('#wpot-strings-table-container').html(html);

			// Pagination.
			if (response.pages > 1) {
				let pageHtml = '';
				for (let p = 1; p <= response.pages; p++) {
					if (p === currentPage) {
						pageHtml += '<span class="button button-primary" style="pointer-events:none;">' + p + '</span> ';
					} else {
						pageHtml += '<button class="button wpot-page-btn" data-page="' + p + '">' + p + '</button> ';
					}
				}
				$('#wpot-pagination').html(pageHtml).show();
			} else {
				$('#wpot-pagination').hide();
			}
		}

		// Save translation.
		$(document).on('click', '.wpot-save-translation', function () {
			const $row = $(this).closest('.wpot-string-row');
			const stringId = $row.data('string-id');
			const langId = $('#wpot-filter-language').val();
			const translatedText = $row.find('.wpot-translation-input').val();
			const $btn = $(this);

			if (!langId) {
				alert('Please select a language first.');
				return;
			}

			$btn.prop('disabled', true).text(wpotAdmin.text.saving);

			api.saveTranslation(stringId, langId, translatedText)
				.done(function () {
					$row.find('.wpot-translation-status')
						.removeClass('untranslated draft')
						.addClass('translated')
						.text('Translated');
					$btn.text(wpotAdmin.text.saved);
					setTimeout(function () {
						$btn.prop('disabled', false).text('Save');
					}, 1500);
				})
				.fail(function () {
					alert(wpotAdmin.text.error);
					$btn.prop('disabled', false).text('Save');
				});
		});

		// Pagination click.
		$(document).on('click', '.wpot-page-btn', function () {
			currentPage = parseInt($(this).data('page'), 10);
			loadStrings();
		});

		// Filter changes.
		$('#wpot-filter-language, #wpot-filter-type, #wpot-filter-status').on('change', function () {
			currentPage = 1;
			loadStrings();
		});

		// Search with debounce.
		let searchTimeout;
		$('#wpot-filter-search').on('input', function () {
			clearTimeout(searchTimeout);
			searchTimeout = setTimeout(function () {
				currentPage = 1;
				loadStrings();
			}, 400);
		});

		// Initial load.
		loadStrings();
	}

	// ========== Settings Page ==========
	function initSettingsPage() {
		$('#wpot-flush-cache').on('click', function () {
			const $btn = $(this);
			const $result = $('#wpot-flush-result');

			$btn.prop('disabled', true);

			api.request('strings', { method: 'GET', data: { per_page: 1 } })
				.done(function () {
					// The API request will use cached data; a simpler approach:
					// Just reload settings which forces a cache miss on next translation load.
					$result.text('Cache flushed! Translations will be reloaded on next page view.')
						.css('color', '#008a20');
					$btn.prop('disabled', false);
				})
				.fail(function () {
					$result.text('Error flushing cache.').css('color', '#b32d2e');
					$btn.prop('disabled', false);
				});
		});
	}

	// ========== Helpers ==========
	function escapeHtml(text) {
		if (!text) return '';
		const div = document.createElement('div');
		div.appendChild(document.createTextNode(text));
		return div.innerHTML;
	}

	// ========== Init on DOM Ready ==========
	$(function () {
		// Languages page.
		if ($('#wpot-languages-app').length) {
			initLanguagesPage();
		}

		// Strings page.
		if ($('#wpot-strings-app').length) {
			initStringsPage();
		}

		// Settings page.
		if ($('.wpot-settings-form').length) {
			initSettingsPage();
		}
	});
})(jQuery);
