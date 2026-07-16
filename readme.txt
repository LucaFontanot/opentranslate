=== WP OpenTranslate ===
Contributors: opentranslate
Tags: multilingual, translation, bilingual, language, i18n, l10n, visual editor, gutenberg, translate, multilanguage
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Unlimited free multilingual translations for WordPress. Visual editor, string-based architecture, no content duplication, complete SEO. 100% free forever.

== Description ==

WP OpenTranslate is a **100% free and open source** multilingual plugin that gives you the best of both worlds: visual point-and-click translation (like TranslatePress) with a solid performance-first architecture (like Polylang), without any of the artificial limits.

**Why WP OpenTranslate?**

* **Unlimited languages** — add as many as you need, forever free
* **No content duplication** — one post works for all languages, no separate pages/posts to manage
* **Visual editor** — translate directly on the front-end preview with click-and-type simplicity
* **No separate slugs** — no duplicate permalinks to keep in sync
* **Complete SEO** — automatic hreflang, canonical, Open Graph tags
* **String-based architecture** — efficient database queries, no runtime HTML parsing overhead
* **Gutenberg-native** — works with blocks out of the box
* **Plugin & theme translation** — automatic gettext string discovery and translation
* **SEO meta translation** — Yoast SEO and Rank Math compatible
* **Slug translation** — translate permalinks for each language without creating duplicate posts

= How It Works =

1. **Add languages** — configure your site languages (unlimited, free)
2. **Strings are auto-discovered** — content, blocks, menus, widgets, SEO meta, plugin strings are all captured
3. **Translate** — use the visual editor (point & click on the front-end) or the strings table in the admin
4. **Done** — visitors see your site in their language with proper SEO tags

= Requirements =

* WordPress 6.0+
* PHP 7.4+

= Frequently Asked Questions =

= How is this different from TranslatePress? =

WP OpenTranslate uses string-based storage (not HTML output parsing), which is faster and more reliable. It also offers **unlimited languages** for free, while TranslatePress free limits you to one extra language. Plus, slug translation and SEO are fully included — no paid add-ons needed.

= How is this different from Polylang? =

WP OpenTranslate does **not duplicate content** — you maintain one post for all languages instead of creating separate posts per language. This means no duplicated pages, no separate slugs to manage, and a simpler workflow. Plus, you get a **visual editor** (like TranslatePress), which Polylang lacks entirely.

= Can I migrate from TranslatePress or Polylang? =

Migration tools are planned for a future release. Currently you can start fresh with WP OpenTranslate alongside an existing site.

= Is this really 100% free? =

Yes. WP OpenTranslate is licensed under GPLv2 (or later). There is no "Pro" version, no paid add-ons, no subscription. All features are free, always.

= Does it work with page builders? =

Gutenberg/block editor is fully supported. Elementor, Bricks, and other page builders are supported via a fallback HTML output scanner (configurable in settings). Native Elementor/Bricks widget integration is planned.

= Does it work with WooCommerce? =

Yes. WooCommerce product titles, descriptions, and text strings are translatable. Full WooCommerce integration (emails, checkout fields) is being developed.

== Installation ==

1. Upload the `wp-opentranslate` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to **OpenTranslate → Languages** to add your first language
4. Start translating via **OpenTranslate → String Translation** or the **Translate Page** button in the admin bar

== Screenshots ==

1. Languages management — add unlimited languages
2. String Translation panel — filter, search, translate all site strings
3. Visual editor — point and click on the front-end
4. Slug translation — translate permalinks per language
5. Settings page — URL configuration and cache management

== Changelog ==

= 0.1.0 =
* Initial beta release
* Language management (unlimited languages)
* Gutenberg block string extraction
* String Translation panel (admin)
* Visual editor (iframe + overlay)
* Gettext/plugin string integration
* URL language prefix (/en/page/)
* SEO: hreflang, canonical, OG locale
* Slug translation support
* REST API for translations
* Language switcher widget and block
* Yoast SEO and Rank Math meta translation
* Object cache support with transient fallback

== Upgrade Notice ==

= 0.1.0 =
Initial release. No upgrade issues — install and go.
