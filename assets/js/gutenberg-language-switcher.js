/**
 * WP OpenTranslate — Gutenberg Language Switcher
 *
 * 2 network requests:
 *   1. GET  /wpot/v1/post-content/{id}/all    — page load
 *   2. POST /wpot/v1/post-content/{id}/bulk   — after save
 *
 * Tab switches are cache-only, zero network.
 * Save is LOCKED on non-default tabs — user must switch back to the
 * default language before saving.  This guarantees WordPress always
 * saves the correct post_content.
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

	var serverData = window.wpotEditorData || {};
	var apiUrl = serverData.apiUrl || '';
	var nonce = serverData.nonce || '';
	var postId = serverData.postId || 0;
	var languages = serverData.languages || [];
	var defaultLangCode = serverData.defaultLangCode || '';

	// Resolve the true default language ID.  serverData.defaultLangId may
	// be 0 if no default is configured server-side.  Fall back to the
	// first language marked isDefault, or the first language.
	var defaultLangId = serverData.defaultLangId || 0;
	if (!defaultLangId) {
		for (var i = 0; i < languages.length; i++) {
			if (languages[i].isDefault) { defaultLangId = languages[i].id; break; }
		}
	}
	if (!defaultLangId && languages.length > 0) {
		defaultLangId = languages[0].id;
		defaultLangCode = languages[0].code;
	}

	var LOCK_NAME = 'wpot-non-default-lang';

	var currentLangId = defaultLangId;
	var switching = false;
	var contentCache = {};
	var preloadDone = false;
	var lastSavingState = false;

	contentCache[defaultLangId] = {
		title: serverData.defaultTitle || '',
		content: serverData.defaultContent || '',
		excerpt: serverData.defaultExcerpt || ''
	};

	// ---- Save backstop: never let non-default content reach post_content ----
	//
	// The save lock above only disables the Update/Publish BUTTON.  WordPress
	// 7.0+ does not check lockPostSaving inside the savePost action, so Ctrl+S,
	// Preview and other programmatic saves still fire while a non-default tab
	// is active — and would write the translated content into post_content,
	// corrupting the default language.  This filter swaps the edited post back
	// to the cached default-language state right before the REST save; the
	// non-default edits are already captured in contentCache and get bulk-saved
	// as translations on the save falling edge below.
	wp.hooks.addFilter('editor.preSavePost', 'wpot/restore-default-content', function (post, options) {
		if (Number(currentLangId) !== Number(defaultLangId)) {
			var def = contentCache[defaultLangId];
			if (def) {
				post.content = def.content;
				post.title = def.title;
				post.excerpt = def.excerpt;
			}
		}
		return post;
	});

	function cacheCurrentState() {
		try {
			contentCache[currentLangId] = {
				title: wp.data.select('core/editor').getEditedPostAttribute('title') || '',
				content: wp.data.select('core/editor').getEditedPostAttribute('content') || '',
				excerpt: wp.data.select('core/editor').getEditedPostAttribute('excerpt') || ''
			};
		} catch (e) {}
	}

	function getCached(langId) {
		return contentCache[langId] || contentCache[defaultLangId];
	}

	function parseBlocks(s) {
		if (!s || !s.trim()) return [];
		try { var b = wp.blocks.parse(s); if (b && b.length) return b; } catch (e) {}
		try { var h = wp.blocks.rawHandler({ HTML: s }); if (h && h.length) return h; } catch (e2) {}
		return [wp.blocks.createBlock('core/paragraph', { content: s })];
	}

	function loadEditorFrom(langId) {
		var t = getCached(langId);
		try {
			var blocks = parseBlocks(t.content);
			if (blocks && blocks.length) {
				wp.data.dispatch('core/block-editor').resetBlocks(blocks);
			}
			wp.data.dispatch('core/editor').editPost({
				title: t.title || '',
				excerpt: t.excerpt || ''
			});
		} catch (e) {}
	}

	/**
	 * Lock or unlock saving based on the active tab.
	 * On non-default tabs: save is locked → button disabled.
	 * On default tab: save is unlocked → button enabled.
	 */
	function updateSaveLock(langId) {
		if (Number(langId) !== Number(defaultLangId)) {
			wp.data.dispatch('core/editor').lockPostSaving(LOCK_NAME);
		} else {
			wp.data.dispatch('core/editor').unlockPostSaving(LOCK_NAME);
		}
	}

	function switchToLanguage(langId, setActive, setBusy) {
		if (langId === currentLangId || switching) return;
		switching = true;
		if (setBusy) setBusy(true);

		cacheCurrentState();
		updateSaveLock(langId);
		loadEditorFrom(langId);

		currentLangId = langId;
		if (setActive) setActive(langId);
		switching = false;
		if (setBusy) setBusy(false);
	}

	// ---- REQUEST 1 of 2: GET all ----

	function preloadAll() {
		return wp.apiFetch({
			url: apiUrl + 'post-content/' + postId + '/all',
			headers: { 'X-WP-Nonce': nonce }
		})
		.then(function (resp) {
			if (resp.default) {
				contentCache[defaultLangId] = {
					title: resp.default.title || contentCache[defaultLangId].title,
					content: resp.default.content || contentCache[defaultLangId].content,
					excerpt: resp.default.excerpt || contentCache[defaultLangId].excerpt
				};
			}
			(resp.translations || []).forEach(function (t) {
				var hasT = !!(t.title || t.content || t.excerpt);
				contentCache[t.language_id] = {
					title: hasT ? (t.title || '') : (t.default_title || ''),
					content: hasT ? (t.content || '') : (t.default_content || ''),
					excerpt: hasT ? (t.excerpt || '') : (t.default_excerpt || '')
				};
			});
			languages.forEach(function (lang) {
				if (!contentCache[lang.id]) {
					contentCache[lang.id] = {
						title: contentCache[defaultLangId].title,
						content: contentCache[defaultLangId].content,
						excerpt: contentCache[defaultLangId].excerpt
					};
				}
			});
			preloadDone = true;
		})
		.catch(function () {
			languages.forEach(function (lang) {
				if (lang.id !== defaultLangId && !contentCache[lang.id]) {
					contentCache[lang.id] = {
						title: contentCache[defaultLangId].title,
						content: contentCache[defaultLangId].content,
						excerpt: contentCache[defaultLangId].excerpt
					};
				}
			});
			preloadDone = true;
		});
	}

	// ---- REQUEST 2 of 2: bulk POST on save ----
	//
	// When the user saves (only possible from default tab), we cache the
	// default state and then bulk-save ALL non-default cached translations.
	wp.data.subscribe(function () {
		var editor = wp.data.select('core/editor');
		if (!editor) return;

		var saving = editor.isSavingPost();
		var auto = editor.isAutosavingPost();

		// Rising edge: save started.
		if (saving && !auto && !lastSavingState) {
			lastSavingState = true;
			// Cache the default-language state (user just saved it).
			cacheCurrentState();
		}

		// Falling edge: save finished.
		if (!saving && lastSavingState) {
			lastSavingState = false;

			// Bulk-save all non-default translations.
			var bulk = [];
			languages.forEach(function (lang) {
				if (lang.id === defaultLangId) return;
				var c = contentCache[lang.id];
				if (!c) return;
				if (!c.title && !c.content && !c.excerpt) return;
				bulk.push({
					language_id: lang.id,
					title: c.title || '',
					content: c.content || '',
					excerpt: c.excerpt || ''
				});
			});

			if (bulk.length > 0) {
				wp.apiFetch({
					url: apiUrl + 'post-content/' + postId + '/bulk',
					method: 'POST',
					headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
					body: JSON.stringify({ translations: bulk })
				}).catch(function () {});
			}
		}
	});

	// ---- React Component ----

	var LanguageSwitcher = function () {
		var _s = useState(currentLangId);
		var activeLangId = _s[0];
		var setActiveLangId = _s[1];

		var _s2 = useState(false);
		var busy = _s2[0];
		var setBusy = _s2[1];

		var _s3 = useState(true);
		var loading = _s3[0];
		var setLoading = _s3[1];

		var tabsRef = useRef(null);

		useEffect(function () {
			// Ensure we start on a valid language — default, or first in list.
			var startId = defaultLangId;
			var found = false;
			for (var i = 0; i < languages.length; i++) {
				if (languages[i].id === startId) { found = true; break; }
			}
			if (!found && languages.length > 0) {
				startId = languages[0].id;
			}
			currentLangId = startId;
			setActiveLangId(startId);
			// Ensure save is unlocked on the default tab at page load.
			updateSaveLock(startId);
			preloadAll().then(function () { setLoading(false); });
		}, []);

		useEffect(function () {
			var timer = setInterval(function () {
				var tabs = document.querySelector('.wpot-editor-tabs-bar');
				if (!tabs) return;
				var area =
					document.querySelector('.edit-post-visual-editor') ||
					document.querySelector('.block-editor-editor-skeleton__content') ||
					document.querySelector('.editor-styles-wrapper');
				if (area && tabs.parentNode !== area.parentNode) {
					area.parentNode.insertBefore(tabs, area);
					clearInterval(timer);
				}
			}, 100);
			return function () { clearInterval(timer); };
		}, []);

		var handleTabClick = useCallback(function (langId) {
			if (langId === activeLangId || busy || loading) return;
			switchToLanguage(langId, setActiveLangId, setBusy);
		}, [activeLangId, busy, loading]);

		var name = '';
		languages.forEach(function (l) { if (l.id === activeLangId) name = l.name; });

		return el(
			Fragment,
			null,
			el('div', { className: 'wpot-editor-tabs-bar', ref: tabsRef },
				languages.map(function (lang) {
					var isActive = Number(lang.id) === Number(activeLangId);
					return el('button', {
						key: 'tab-' + lang.id,
						type: 'button',
						className: 'wpot-editor-tab' + (isActive ? ' wpot-tab-active' : ''),
						disabled: busy || loading,
						onClick: function () { handleTabClick(lang.id); },
						title: lang.isDefault ? 'Original (' + lang.code + ')' : lang.name,
					}, lang.name + (lang.isDefault ? ' (' + lang.code + ')' : ''),
						loading ? el(Spinner, { style: { marginLeft: '4px', width: '14px', height: '14px' } }) : null
					);
				})
			),
			el(PluginPostStatusInfo, null,
				el('div', { className: 'wpot-editor-status' },
					el('span', { className: 'dashicons dashicons-translation', style: { verticalAlign: 'middle' } }),
					el('span', { style: { marginLeft: '6px', fontWeight: 600 } },
						loading ? 'Loading...' : 'Editing: ' + name
					),
					Number(activeLangId) !== Number(defaultLangId) && !loading
						? el('div', { style: { marginTop: '8px', padding: '8px', background: '#fff3cd', borderRadius: '4px', fontSize: '12px' } },
							'⚠ Save locked — switch to ' + defaultLangCode + ' to save.'
						)
						: null
				)
			)
		);
	};

	if (languages.length >= 2 && postId) {
		registerPlugin('wpot-language-switcher', { render: LanguageSwitcher });
	}
})(window.wp);
