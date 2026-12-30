=== OpenTranslate ===
Contributors: lucafont
Tags: multilingual, translation, translate, language switcher, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Translate your site in the normal WordPress editor or sentence by sentence, with translated addresses and optional machine translation.

== Description ==

OpenTranslate makes a WordPress site available in more than one language. It is free software: there is no paid version, no limit on the number of languages and no account to create.

A page stays one WordPress post. The language you write in is the post itself, and each other language is stored next to it as a complete version with its own title, text, excerpt and address. Visitors receive the stored version, so nothing is translated while a page loads.

= Two ways to translate =

You choose for each page and each language, and you can move between the two. A third screen shows every sentence with all its languages at once.

* **Page view.** The normal WordPress editor, block or classic, opened in the language you pick. You can change the layout as well as the text.
* **Sentence by sentence.** The original on one side, the translation on the other. The layout follows the original. When the original changes, sentences that did not change keep their translation and only the new ones are left to do. A changed title or excerpt is marked, so that you can check its translation.

A page saved in the Page view keeps following the original as long as its structure still matches. If you leave with unsaved changes, they are offered the next time you open it. If you change the layout, that translation becomes independent, and you are told when the original changes.

Sentences you translate are remembered and offered again when the same sentence appears elsewhere on the site.

= What it covers =

* Posts, pages, public custom post types, synced patterns, categories, tags and other public taxonomies.
* Translated addresses for posts, pages and terms, with the language as a folder (`example.com/it/`) or on its own domain or subdomain.
* Site title, menus, widgets, block templates, and the texts of your theme and plugins.
* The SEO titles and descriptions that Yoast SEO, Rank Math and SEOPress keep for each page.
* `hreflang` links, and a canonical link to the original for pages that are not translated yet. The sitemap of each language lists translated content only.
* Search in the language being read.
* WooCommerce products, attributes, checkout texts, orders and customer emails.
* Pages built with Elementor, sentence by sentence.
* A language switcher as a block, a shortcode, a menu item or a PHP function.
* Drafts, and a history with the last 10 changes of each translation.
* A Translator role, for people who translate published content but do not edit the originals.
* Optional machine translation with a service you choose. See "External services" below.
* Import from Polylang, WPML, TranslatePress and the earlier WP OpenTranslate plugin.
* Content of other plugins, such as forms, when those plugins offer it to OpenTranslate. It appears next to your pages and is translated sentence by sentence.
* WP-CLI commands under `wp opentranslate`, and a PHP class for other plugins.
* AI assistants: on WordPress 6.9 and later, an assistant connected through the MCP Adapter plugin can read and write every language, within the permissions of its user.

OpenTranslate sets no cookies for visitors and never redirects them because of their browser language. If you turn on the optional notice that offers visitors their own language, the browser remembers with local storage that it was closed.

= Good to know =

* Language folders and translated addresses need pretty permalinks (any structure other than "Plain").
* The default language cannot be changed once translations exist, because the original pages are written in it.
* The Elementor editor works on the original only. Translations of Elementor pages are made sentence by sentence.
* Comments are not translated.
* Texts that a theme or plugin prints with JavaScript cannot be translated in Site texts.
* Site texts with a number have one plural form, which is not enough for languages such as Russian or Polish.
* The texts of WordPress itself come from its language packs.
* On pages that visitors already see, automatic translations wait as suggestions, unless you choose to publish them at once.

== Installation ==

1. Install and activate the plugin.
2. Check that Settings > Permalinks is not set to "Plain".
3. Open Translations > Languages, add your languages and save. Turn off "Visible to visitors" for a language that is not ready.
4. Open Translations and choose a page to translate it sentence by sentence, or open the page in the editor and use the language tabs at the top.
5. Open Translations > Site texts and choose "Look for new texts" to translate menus, widgets, theme and plugin texts.
6. Show the language switcher: add the "Language switcher" block, the shortcode `[opentranslate_switcher]`, or a custom menu link whose address is `#opentranslate`.

If you come from another multilingual plugin, make a backup first, then use Translations > Settings > Import. "Check" counts what would be imported without writing anything.

If you come from WP OpenTranslate, make a backup and activate OpenTranslate. It turns the earlier plugin off, imports its translations and settings, checks them and removes it. A copy of its data stays in the database. Do not delete the earlier plugin before that, because it deletes its translations with it. On a multisite network, use the import in the settings of each site.

== Frequently Asked Questions ==

= What do visitors see when a page is not translated? =

The original text, at the address of their language, with a canonical link to the original page. In the settings you can send them to the original page instead.

= What happens when I change the original? =

Translations that follow the original take the new layout and mark only what is new or changed. Until they are translated, those sentences appear in the original language. Independent translations stay as they are and are marked as outdated.

= Which options does the switcher shortcode have? =

`[opentranslate_switcher style="dropdown" flags="1" names="code" hide_current="1" hide_untranslated="1"]`

`style` is `list` or `dropdown`, `names` is `full`, `code` or `none`, and the others are `0` or `1`.

= Does it work with page caches? =

The language depends only on the address, not on cookies or on the browser language, so each address always has one language.

= Can I translate my own custom fields? =

Yes. Add the names of the fields in Translations > Settings, under "Extra custom fields". Then translate them sentence by sentence, or in the boxes of the plugin they belong to. The Custom Fields box of WordPress is hidden while you edit a translation, because it can only show the original.

= Are my translations deleted when I remove the plugin? =

Not unless you ask for it. Turn on "Delete all translations when the plugin is deleted" in the settings before you delete the plugin. The keys of translation services are always deleted.

= Does importing change the data of my old plugin? =

No. The importers copy data and never change or delete it. Do not keep both plugins active after the import.

== Screenshots ==

1. The normal WordPress editor, with one tab for each language.
2. Sentence by sentence: the original on one side, the translation on the other.
3. All the languages of a page on one screen.
4. What is translated and what is left to do.
5. The translated page, with the language switcher in the menu.

== External services ==

The plugin works without any translation service. It can contact the services below. WordPress adds its version and the address of your site to the technical headers of every request it sends, and each service sees the IP address of your server.

= WordPress.org language packs =

When an administrator saves the language list, or when the translations of WP OpenTranslate are taken over, WordPress downloads the official translation of WordPress for each listed language that is not installed yet. The request goes to api.wordpress.org with your WordPress version, and the files come from downloads.wordpress.org. No content of your site is sent.

[Privacy policy](https://wordpress.org/about/privacy/)

= Machine translation services =

These are all optional. Nothing is sent until an administrator chooses a service in Translations > Settings **and** someone asks for an automatic translation, in the Translations screens, with the command `wp opentranslate translate`, or through a plugin or an AI assistant that you connected to the site.

What is sent: the texts that are still missing in the chosen page, term, list of site texts or content of another plugin (title, sentences, excerpt and translatable custom fields such as SEO descriptions; for another plugin, the texts it asks to translate), the source and target language, and your key for the service. Sentences that were already translated on your site are not sent again. No data about your visitors is collected or sent, but the texts themselves are sent as they are, including any personal data written in them.

**DeepL**, sent to api.deepl.com, or api-free.deepl.com with a free key. [Terms](https://www.deepl.com/en/pro-license), [privacy policy](https://www.deepl.com/en/privacy).

**Google Cloud Translation**, sent to translation.googleapis.com. [Terms](https://cloud.google.com/terms), [privacy notice](https://cloud.google.com/terms/cloud-privacy-notice), [how Google uses the texts](https://docs.cloud.google.com/translate/data-usage).

**LibreTranslate**, sent to the server whose address you enter. It is free software that you can [run yourself](https://github.com/LibreTranslate/LibreTranslate). On a server run by someone else, the terms and the privacy policy of that operator apply. For the service at libretranslate.com, see its [site](https://libretranslate.com/) and [privacy policy](https://portal.libretranslate.com/privacy.html).

**OpenAI-compatible service**, sent to the address you enter, together with the model name, the names of the languages, fixed instructions and the notes for the translator you wrote in the settings. This can be a model on your own computer or server, such as Ollama, or a remote service, whose own terms and privacy policy apply. For OpenAI: [services agreement](https://openai.com/policies/services-agreement/), [privacy policy](https://openai.com/policies/privacy-policy/).

**WordPress AI**, available on WordPress 7.0 and later. The same data as for an OpenAI-compatible service is handed to the AI service connected in Settings > Connectors, and WordPress sends it there. OpenTranslate does not see the key. The terms of the connected service apply:

* Anthropic: [terms](https://www.anthropic.com/legal/commercial-terms), [privacy policy](https://www.anthropic.com/legal/privacy)
* Google Gemini API: [terms](https://ai.google.dev/gemini-api/terms), [privacy policy](https://policies.google.com/privacy)
* OpenAI: [services agreement](https://openai.com/policies/services-agreement/), [privacy policy](https://openai.com/policies/privacy-policy/)

== Credits ==

The flags come from [flag-icons](https://github.com/lipis/flag-icons), MIT license.

== Changelog ==

= 2.2.0 =
* Other plugins can now offer their own content, such as forms, for translation. It appears in Translations next to your pages, with search and the state of each language, and is translated sentence by sentence, with automatic translation and the sentences you have already translated.
* If the other plugin refuses a sentence, the reason is shown next to it and your text stays there.
* This content can be written in any language of the site, not only in the default one.
* Automatic translation keeps placeholders such as {field:email}, and translates the words of links written as [words](address) without touching the address.
* Security: an automatic translation, of pages too, is used only if it leaves the shortcodes exactly as they are, attributes included. You are told when a sentence has to be translated by hand for this reason, and such a page stays a draft. If you change an attribute by hand, the editor points it out.
* The sentences you have already translated stay with their language if you change the default language before you translate any page.
* For developers: new PHP methods to register content, to translate texts and to use the translation memory. See the documentation on GitHub.

= 2.1.0 =
* Sites with WP OpenTranslate move to OpenTranslate on their own: activate the plugin, and it imports the translations and settings, checks them and removes the earlier plugin. Make a backup first.
* The language switcher of WP OpenTranslate keeps working, as a shortcode, a block or a widget.

= 2.0.0 =
* First release of OpenTranslate, a complete rewrite of WP OpenTranslate. Translations made with the earlier plugin can be imported in Translations > Settings.
