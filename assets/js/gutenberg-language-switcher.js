/**
 * WP OpenTranslate — Gutenberg Language Switcher
 *
 * Language tabs at the top of the block editor.
 * Click a tab → visual editor content swaps to that language's translation.
 * Untranslated languages fall back to default content as a starting point.
 */
(function (wp) {
	'use strict';

	var el = wp.element.createElement;
	var registerPlugin = wp.plugins.registerPlugin;
	var PluginPostStatusInfo = wp.editPost.PluginPostStatusInfo;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useCallback = wp.element.useCallback;
	var useRef = wp.element.useRef;
	var Spinner = wp.components.Spinner;
	var Button = wp.components.Button;

	var data = window.wpotEditorData || {};
	var apiUrl = data.apiUrl || '';
	var nonce = data.nonce || '';
	var postId = data.postId || 0;
	var languages = data.languages || [];
	var defaultLangId = data.defaultLangId || 0;
	var defaultLangCode = data.defaultLangCode || '';

	// ---- State (module-level for the content swap to work across renders) ----
	var currentLangId = defaultLangId;
	var switching = false;
	var contentCache = {}; // langId → {title, content, excerpt, slug}
	var lastSavingState = false; // rising-edge detection for wp.data.subscribe
	var translationSaveInProgress = false; // prevent concurrent POST requests

	// Snapshot the original default content at page load, before any tab
	// switches modify the editor state. This is the source of truth for
	// what WordPress should persist as post_content.
	//
	// NOTE: This snapshot may be empty if the editor store is not yet
	// initialized when the script loads (observed in WP 7.0+).  Do NOT
	// rely on it as the primary source — ensureDefaultContent() fetches
	// from the REST API when the snapshot is empty.
	var originalPost = {
		title: wp.data.select('core/editor').getEditedPostAttribute('title') || '',
		content: wp.data.select('core/editor').getEditedPostAttribute('content') || '',
		excerpt: wp.data.select('core/editor').getEditedPostAttribute('excerpt') || '',
		slug: wp.data.select('core/editor').getEditedPostSlug() || ''
	};

	// Seed the default-language cache from the server-provided snapshot
	// (wpotEditorData.defaultContent etc.).  This is synchronous — no REST
	// round-trip — and guarantees contentCache[defaultLangId] is populated
	// before any save can fire.  Falls back to editor state if server data
	// is somehow empty.
	var serverDefault = {
		title: data.defaultTitle || '',
		content: data.defaultContent || '',
		excerpt: data.defaultExcerpt || '',
		slug: data.defaultSlug || ''
	};
	if (serverDefault.content || serverDefault.title) {
		contentCache[defaultLangId] = serverDefault;
	} else if (originalPost.content || originalPost.title) {
		contentCache[defaultLangId] = originalPost;
	}

	/**
	 * Ensure default-language content is in the cache, fetching from the
	 * REST API if necessary.  Returns a Promise that always resolves to a
	 * valid content entry (or the originalPost snapshot as last resort).
	 */
	function ensureDefaultContent() {
		var cached = contentCache[defaultLangId];
		if (cached && cached.content) {
			return Promise.resolve(cached);
		}

		// If the snapshot captured at page load is still valid, use it.
		if (originalPost.content) {
			contentCache[defaultLangId] = originalPost;
			return Promise.resolve(originalPost);
		}

		// Snapshot was empty — fetch from the REST API.
		var url = apiUrl + 'post-content/' + postId + '?language_id=' + defaultLangId;
		return wp.apiFetch({ url: url, headers: { 'X-WP-Nonce': nonce } })
			.then(function (resp) {
				var entry = {
					title: resp.title || '',
					content: resp.content || '',
					excerpt: resp.excerpt || '',
					slug: resp.slug || ''
				};
				// If the API response is also empty, try reading the live
				// editor state one more time (it may be ready by now).
				if (!entry.content) {
					entry.content = wp.data.select('core/editor').getEditedPostAttribute('content') || '';
					entry.title = wp.data.select('core/editor').getEditedPostAttribute('title') || '';
				}
				contentCache[defaultLangId] = entry;
				return entry;
			})
			.catch(function () {
				// Last resort — try live editor state, then the snapshot.
				var fallback = {
					title: wp.data.select('core/editor').getEditedPostAttribute('title') || originalPost.title || '',
					content: wp.data.select('core/editor').getEditedPostAttribute('content') || originalPost.content || '',
					excerpt: wp.data.select('core/editor').getEditedPostAttribute('excerpt') || originalPost.excerpt || '',
					slug: wp.data.select('core/editor').getEditedPostSlug() || originalPost.slug || ''
				};
				contentCache[defaultLangId] = fallback;
				return fallback;
			});
	}

	/**
	 * Fetch translated content via REST.
	 * Falls back to default content when no translation exists.
	 */
	function fetchTranslation(langId) {
		if (langId === defaultLangId) {
			return ensureDefaultContent();
		}

		if (contentCache[langId]) {
			return Promise.resolve(contentCache[langId]);
		}

		var url = apiUrl + 'post-content/' + postId + '?language_id=' + langId;
		return wp.apiFetch({ url: url, headers: { 'X-WP-Nonce': nonce } })
			.then(function (resp) {
				// If no translation exists for this language, fall back to default content.
				var entry = {
					title: resp.title || '',
					content: resp.content || '',
					excerpt: resp.excerpt || '',
					slug: resp.slug || ''
				};

				// Fallback to default content for untranslated fields.
				if (!entry.title || !entry.content) {
					return ensureDefaultContent().then(function (defEntry) {
						if (!entry.title) entry.title = defEntry.title;
						if (!entry.content) entry.content = defEntry.content;
						if (!entry.excerpt) entry.excerpt = defEntry.excerpt;
						if (!entry.slug) entry.slug = defEntry.slug;
						contentCache[langId] = entry;
						return entry;
					});
				}

				contentCache[langId] = entry;
				return entry;
			})
			.catch(function () {
				// On error, use default content as fallback.
				return ensureDefaultContent().then(function (defEntry) {
					contentCache[langId] = defEntry;
					return defEntry;
				});
			});
	}

	/**
	 * Save current editor content as translation for `langId`.
	 *
	 * NOTE: Slug is NOT saved here. Translated slugs are managed via the
	 * "Translated Slugs" metabox in the post sidebar, which stores them in
	 * wp_wpot_slugs without touching the WordPress post_name.
	 */
	function saveTranslation(langId) {
		if (langId === defaultLangId) {
			// Still snapshot the editor into cache so in-memory content
			// survives tab switches (e.g. user edits English, switches
			// to Italian, switches back — English edits are preserved).
			contentCache[defaultLangId] = {
				title: wp.data.select('core/editor').getEditedPostAttribute('title') || '',
				content: wp.data.select('core/editor').getEditedPostAttribute('content') || '',
				excerpt: wp.data.select('core/editor').getEditedPostAttribute('excerpt') || '',
				slug: wp.data.select('core/editor').getEditedPostSlug() || ''
			};
			return Promise.resolve(true);
		}
		if (translationSaveInProgress) return Promise.resolve(false);

		translationSaveInProgress = true;

		var title = wp.data.select('core/editor').getEditedPostAttribute('title');
		var content = wp.data.select('core/editor').getEditedPostAttribute('content');
		var excerpt = wp.data.select('core/editor').getEditedPostAttribute('excerpt');

		// Update cache immediately so user doesn't lose unsaved work.
		contentCache[langId] = {
			title: title || '',
			content: content || '',
			excerpt: excerpt || '',
			slug: contentCache[langId] ? contentCache[langId].slug : ''
		};

		return wp.apiFetch({
			url: apiUrl + 'post-content/' + postId + '?language_id=' + langId,
			method: 'POST',
			headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
			body: JSON.stringify({
				title: title,
				content: content,
				excerpt: excerpt
			}),
		}).then(function () {
			translationSaveInProgress = false;
			return true;
		}).catch(function () {
			translationSaveInProgress = false;
			// Silently fail — cache still holds the value.
		});
	}

	/**
	 * Parse content string into Gutenberg blocks.
	 */
	function parseBlocks(contentStr) {
		if (!contentStr || contentStr.trim() === '') return [];

		try {
			var blocks = wp.blocks.parse(contentStr);
			if (blocks && blocks.length > 0) return blocks;
		} catch (e) { /* fall through */ }

		// Fallback: treat as plain HTML.
		try {
			var htmlBlocks = wp.blocks.rawHandler({ HTML: contentStr });
			if (htmlBlocks && htmlBlocks.length > 0) return htmlBlocks;
		} catch (e2) { /* fall through */ }

		// Ultimate fallback: single paragraph.
		return [ wp.blocks.createBlock('core/paragraph', { content: contentStr }) ];
	}

	/**
	 * Swap the editor to show target language content.
	 */
	function switchToLanguage(langId, setActive, setBusy) {
		if (langId === currentLangId || switching) return;

		switching = true;
		if (setBusy) setBusy(true);

		// Save current content.
		saveTranslation(currentLangId)
			.then(function () { return fetchTranslation(langId); })
			.then(function (trans) {
				var blocks = parseBlocks(trans.content);

				// Reset editor with translated blocks.
				wp.data.dispatch('core/block-editor').resetBlocks(blocks);

				// Update title.
				wp.data.dispatch('core/editor').editPost({ title: trans.title || '' });

				// Update excerpt.
				if (trans.excerpt !== undefined) {
					wp.data.dispatch('core/editor').editPost({ excerpt: trans.excerpt || '' });
				}

				// NOTE: Slug is NOT swapped via editPost({slug}) — that would
				// corrupt the WordPress post_name on save. Translated slugs live
				// in wp_wpot_slugs and are managed via the metabox.

				currentLangId = langId;
				if (setActive) setActive(langId);
				switching = false;
				if (setBusy) setBusy(false);
			})
			.catch(function () {
				switching = false;
				if (setBusy) setBusy(false);
			});
	}

	// ---- React Component: Tabs + Status ----
	var LanguageSwitcher = function () {
		var _s = useState(currentLangId);
		var activeLangId = _s[0];
		var setActiveLangId = _s[1];

		var _s2 = useState(false);
		var busy = _s2[0];
		var setBusy = _s2[1];

		var tabsRef = useRef(null);

		// Sync module-level currentLangId with React state.
		useEffect(function () {
			setActiveLangId(currentLangId);
			// Prime the default content cache so the apiFetch middleware
			// always has valid default content when saving from a non-default tab.
			ensureDefaultContent();
		}, []);

		// Inject tab bar between editor header and content.
		useEffect(function () {
			var timer = setInterval(function () {
				var tabs = document.querySelector('.wpot-editor-tabs-bar');
				if (!tabs) return;

				// Place tabs right before the visual editor area, NOT inside the toolbar.
				// This avoids breaking the save/publish buttons.
				var editorArea =
					document.querySelector('.edit-post-visual-editor') ||
					document.querySelector('.block-editor-editor-skeleton__content') ||
					document.querySelector('.editor-styles-wrapper');

				if (editorArea && tabs.parentNode !== editorArea.parentNode) {
					editorArea.parentNode.insertBefore(tabs, editorArea);
					clearInterval(timer);
				}
			}, 100);

			return function () { clearInterval(timer); };
		}, []);

		// Handler.
		var handleTabClick = useCallback(function (langId) {
			if (langId === activeLangId || busy) return;
			switchToLanguage(langId, setActiveLangId, setBusy);
		}, [activeLangId, busy]);

		// Find current language name.
		var currentLangName = '';
		languages.forEach(function (l) {
			if (l.id === activeLangId) currentLangName = l.name;
		});

		return el(
			Fragment,
			null,
			// ---- TAB BAR (injected into editor header) ----
			el(
				'div',
				{ className: 'wpot-editor-tabs-bar', ref: tabsRef },
				languages.map(function (lang) {
					var isActive = lang.id === activeLangId;
					return el(
						'button',
						{
							key: 'tab-' + lang.id,
							type: 'button',
							className: 'wpot-editor-tab' + (isActive ? ' wpot-tab-active' : ''),
							disabled: busy,
							onClick: function () { handleTabClick(lang.id); },
							title: lang.isDefault ? 'Original content (' + lang.code + ')' : 'Switch to ' + lang.name + ' translation',
						},
						lang.name + (lang.isDefault ? ' (' + lang.code + ')' : ''),
						busy && isActive ? el(Spinner, { style: { marginLeft: '4px', width: '14px', height: '14px' } }) : null
					);
				})
			),

			// ---- STATUS INDICATOR (sidebar) ----
			el(
				PluginPostStatusInfo,
				null,
				el(
					'div',
					{ className: 'wpot-editor-status' },
					el('span', { className: 'dashicons dashicons-translation', style: { verticalAlign: 'middle' } }),
					el('span', { style: { marginLeft: '6px', fontWeight: 600 } }, 'Editing: ' + currentLangName),
					currentLangId !== defaultLangId
						? el(
							Button,
							{
								isSmall: true,
								variant: 'secondary',
								style: { marginLeft: '10px' },
								disabled: busy,
								onClick: function () {
									switchToLanguage(defaultLangId, setActiveLangId, setBusy);
								},
							},
							'← Back to ' + defaultLangCode
						)
						: null
				)
			)
		);
	};

	// Register.
	if (languages.length >= 2 && postId) {
		registerPlugin('wpot-language-switcher', { render: LanguageSwitcher });
	}

	// ---- Intercept save: flush translation ONCE per save cycle ----
	//
	// wp.data.subscribe fires on every Redux store change, so during save
	// isSavingPost() is true for dozens/hundreds of ticks. We use rising-edge
	// detection to fire saveTranslation exactly once per save cycle.
	//
	// Rising edge: isSaving transitions false→true (and it's not an autosave).
	// Falling edge: isSaving transitions true→false → reset the detector.
	wp.data.subscribe(function () {
		var editorStore = wp.data.select('core/editor');
		if (!editorStore) return;

		var isSaving = editorStore.isSavingPost();
		var isAutosaving = editorStore.isAutosavingPost();

		// Rising edge: save just started.
		if (isSaving && !isAutosaving && !lastSavingState && currentLangId !== defaultLangId) {
			lastSavingState = true;
			saveTranslation(currentLangId);
		}

		// Falling edge: save completed.
		if (!isSaving && lastSavingState) {
			lastSavingState = false;
		}
	});

	// ---- apiFetch middleware: protect post_content from corruption ----
	//
	// When the user is editing a non-default language and clicks Save/Publish,
	// WordPress would serialize the translated content as post_content,
	// overwriting the original. This middleware swaps the content back to
	// the original default language before the PUT request hits the server.
	//
	// After the save completes, WordPress may refresh the editor from the
	// saved post data (which is in the default language).  We restore the
	// translated content from the in-memory cache so the user does not
	// suddenly see the original content after saving.
	wp.apiFetch.use(function (options, next) {
		// Short-circuit: no-op when editing in default language.
		if (currentLangId === defaultLangId) {
			return next(options);
		}

		// Only intercept PUT requests to the posts endpoint for this post.
		if (!options.path || options.method !== 'PUT' || !options.data) {
			return next(options);
		}

		var isPostSave = options.path.indexOf('/wp/v2/posts/' + postId) !== -1 ||
			options.path.indexOf('/wp/v2/pages/' + postId) !== -1;
		if (!isPostSave) {
			return next(options);
		}

		// ---- Step 1: Snapshot current (translated) editor state ----
		// This runs BEFORE the content swap so we capture what the user
		// actually sees in the editor.
		try {
			var currentTitle = wp.data.select('core/editor').getEditedPostAttribute('title') || '';
			var currentContent = wp.data.select('core/editor').getEditedPostAttribute('content') || '';
			var currentExcerpt = wp.data.select('core/editor').getEditedPostAttribute('excerpt') || '';

			contentCache[currentLangId] = {
				title: currentTitle,
				content: currentContent,
				excerpt: currentExcerpt,
				slug: contentCache[currentLangId] ? contentCache[currentLangId].slug : ''
			};
		} catch (e) { /* ignore */ }

		// ---- Step 2: Swap request body back to default language ----
		try {
			var data = JSON.parse(options.data);
			var defEntry = contentCache[defaultLangId] || originalPost;

			// Ultimate fallback: use the server-localized default content
			// from wp_localize_script.  Without this, if both the cache
			// and the snapshot are empty (e.g. editor store not ready at
			// script load time), translated content would be written back
			// as post_content — corrupting the original.
			if (!defEntry || (!defEntry.title && !defEntry.content)) {
				var serverData = window.wpotEditorData || {};
				if (serverData.defaultContent || serverData.defaultTitle) {
					defEntry = {
						title: serverData.defaultTitle || '',
						content: serverData.defaultContent || '',
						excerpt: serverData.defaultExcerpt || '',
						slug: serverData.defaultSlug || ''
					};
					// Populate the cache so future saves don't hit this path.
					contentCache[defaultLangId] = defEntry;
				}
			}

			// Only override if we have a valid default entry.
			if (defEntry && (defEntry.title || defEntry.content)) {
				data.title = defEntry.title || data.title;
				data.content = defEntry.content || data.content;
				if (defEntry.excerpt !== undefined) {
					data.excerpt = defEntry.excerpt;
				}
				data.slug = defEntry.slug || data.slug;
				options.data = JSON.stringify(data);
			}
		} catch (e) {
			// If parsing fails, let the request through unchanged.
		}

		// ---- Step 3: After save completes, restore translated content ----
		return next(options).then(function (response) {
			// If the user is still on a non-default language tab after the
			// save completes, restore the translated content.  WordPress
			// may have refreshed the editor from the saved (original)
			// data, so we put the translated version back.
			if (currentLangId !== defaultLangId && contentCache[currentLangId]) {
				var translated = contentCache[currentLangId];
				try {
					var blocks = wp.blocks.parse(translated.content || '');
					if (blocks && blocks.length > 0) {
						wp.data.dispatch('core/block-editor').resetBlocks(blocks);
					}
					wp.data.dispatch('core/editor').editPost({
						title: translated.title || '',
						excerpt: translated.excerpt || ''
					});
				} catch (e) { /* ignore restore errors */ }
			}
			return response;
		}).catch(function (error) {
			// If save fails, still try to restore translated content
			// (in case the editor was partially refreshed).
			if (currentLangId !== defaultLangId && contentCache[currentLangId]) {
				var translated = contentCache[currentLangId];
				try {
					var blocks = wp.blocks.parse(translated.content || '');
					if (blocks && blocks.length > 0) {
						wp.data.dispatch('core/block-editor').resetBlocks(blocks);
					}
					wp.data.dispatch('core/editor').editPost({
						title: translated.title || '',
						excerpt: translated.excerpt || ''
					});
				} catch (e) { /* ignore restore errors */ }
			}
			throw error;
		});
	});
})(window.wp);
