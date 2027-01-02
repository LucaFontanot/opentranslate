<p align="center">
  <img src=".wordpress-org/banner-1544x500.png" alt="Liberonda Translate: one page, every language">
</p>

<p align="center">
  <a href="https://github.com/LucaFontanot/opentranslate/releases/latest"><img src="https://img.shields.io/github/v/release/LucaFontanot/opentranslate?label=release&color=0c4137" alt="Latest release"></a>
  <a href="https://github.com/LucaFontanot/opentranslate/actions/workflows/ci.yml"><img src="https://github.com/LucaFontanot/opentranslate/actions/workflows/ci.yml/badge.svg?branch=master" alt="Checks"></a>
  <img src="https://img.shields.io/badge/WordPress-6.5%2B-0c4137" alt="WordPress 6.5 or later">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-0c4137" alt="PHP 7.4 or later">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-0c4137" alt="License: GPL 2.0 or later"></a>
</p>

**Liberonda Translate makes your WordPress site multilingual, for free.** Translate pages in the editor you already use, or sentence by sentence with the original at your side. Addresses, menus, SEO and your WooCommerce shop are translated too.

There is no paid version, no limit on languages or pages, and no account to create.

**[Download the latest version](https://github.com/LucaFontanot/opentranslate/releases/latest/download/liberonda-translate.zip)** · [Get started](#get-started) · [Questions](#questions) · [For developers](#for-developers)

## One page, not five copies

Your page stays a single page. The language you write in is the page itself, and the other languages are stored next to it, each with its own title, text, excerpt and address. You do not have to keep a separate copy of the site for every language.

When you change the original, the translations that follow it take the new layout. Sentences you did not touch keep their translation, and only the new ones are left to do.

## Two ways to translate

Choose for each page and each language, and change your mind whenever you like.

### In the WordPress editor

Every language is a tab. Open one and edit the page as usual, layout included.

![The WordPress editor with a tab for each language: English, Italian, German, Spanish and French](.wordpress-org/screenshot-1.png)

### Sentence by sentence

The original is on one side and the translation on the other. The layout follows the original by itself. Sentences you have already translated are offered again when they appear elsewhere on the site.

![The original sentences of a page next to their Spanish translation, with one sentence left to do](.wordpress-org/screenshot-2.png)

You can also work on all the languages of a page on one screen:

![Each sentence of a page with its Italian, German, Spanish and French translations](.wordpress-org/screenshot-3.png)

## See what is left to do

The overview shows how far each language is, and which pages are missing or have changed since they were translated.

![The list of pages with the state of each language and a progress bar for each](.wordpress-org/screenshot-4.png)

## What your visitors get

A site that reads as if it was written in their language: translated addresses such as `example.com/it/chi-siamo/`, menus, search results and a language switcher.

![A translated page in Italian, with the language switcher in the menu](.wordpress-org/screenshot-5.png)

Translations are stored on your site, so nothing is translated while a page loads. Liberonda Translate sets no cookies for visitors and never redirects them because of their browser language.

## What it covers

| Part of the site | What is translated or included |
|---|---|
| **Content** | Posts, pages, custom post types, categories, tags and other public taxonomies, synced patterns, custom fields |
| **The rest of the site** | Site title, menus, widgets, block templates, and the texts of your theme and plugins |
| **Addresses** | Translated slugs, with the language as a folder (`example.com/it/`) or on its own domain or subdomain |
| **SEO** | `hreflang` and canonical links, sitemaps, and the titles and descriptions of Yoast SEO, Rank Math and SEOPress |
| **WooCommerce** | Products, attributes, checkout texts, orders, and emails in the language of the customer |
| **Elementor** | Pages translated sentence by sentence |
| **Language switcher** | A block, a shortcode, a menu item or a PHP function |
| **Working together** | Drafts, the last 10 changes of each translation, and a Translator role that cannot edit the originals |

### Automatic translation, if you want it

Get a first draft from the service you prefer: **DeepL**, **Google Cloud Translation**, **LibreTranslate**, any **OpenAI-compatible service**, including a model on your own computer, or the AI service connected to WordPress 7.0. Some of these services charge for their use.

Nothing is sent until you choose a service and ask for a translation. On pages that visitors already see, automatic translations wait for your review, unless you choose to publish them at once. What each service receives is described in [External services](readme.txt).

### AI assistants

On WordPress 6.9 and later, an assistant connected through the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin can read and write every language, within the permissions of its user.

## Get started

You need WordPress 6.5 and PHP 7.4 or later.

1. Download [`liberonda-translate.zip`](https://github.com/LucaFontanot/opentranslate/releases/latest/download/liberonda-translate.zip). In WordPress, go to **Plugins > Add New > Upload Plugin**, choose the file and activate it.
2. Check that **Settings > Permalinks** is not set to "Plain".
3. Open **Translations > Languages** and add your languages. Turn off "Visible to visitors" for a language that is not ready.
4. Open a page in the editor and use the language tabs, or choose it in **Translations** to work sentence by sentence.
5. In **Translations > Site texts**, choose "Look for new texts" to translate menus, widgets and the texts of your theme and plugins.
6. Show the language switcher: add the "Language switcher" block, the shortcode `[liberonda_translate_switcher]`, or a menu link whose address is `#liberonda-translate`.

A version installed from GitHub does not update itself: to update, upload the new zip in the same way and confirm that it replaces the old one.

### Coming from another plugin?

**From WP Liberonda Translate**, the earlier version of this plugin, there is nothing to do by hand. Make a backup, then install and activate Liberonda Translate: it turns the old plugin off, imports languages, translations and settings, checks that nothing is missing and removes the old plugin. A copy of the old data stays in the database. Do not delete the old plugin yourself before that: it would delete your translations with it.

**From Polylang, WPML or TranslatePress**, make a backup, turn the other plugin off, then open **Translations > Settings > Import**. "Check" counts what would be imported without writing anything. The data of the old plugin is copied, never changed or deleted.

## Questions

<details>
<summary><strong>What do visitors see when a page is not translated?</strong></summary>

The original text, at the address of their language, with a canonical link to the original page. In the settings you can send them to the original page instead.
</details>

<details>
<summary><strong>Will it slow down my site?</strong></summary>

Visitors get translations that are already stored, and the number of database queries does not grow with the number of pages you have. The automatic tests of the project check this. Search in a translated language is the exception: it reads the texts, so it takes longer on very large sites.
</details>

<details>
<summary><strong>Does it work with page caches?</strong></summary>

The language depends only on the address, not on cookies or on the browser, so each address always has one language.
</details>

<details>
<summary><strong>What happens to my translations if I remove the plugin?</strong></summary>

They stay in the database, unless you turn on "Delete all translations when the plugin is deleted" in the settings. The original pages are normal WordPress pages and are not affected.
</details>

<details>
<summary><strong>What can it not do?</strong></summary>

- The default language cannot be changed once translations exist.
- The Elementor editor works on the original only. Translations are made sentence by sentence.
- Comments, and texts that a theme or plugin prints with JavaScript, are not translated.
- Site texts with a number have one plural form, which is not enough for languages such as Russian or Polish.
</details>

More answers are in the [user documentation](readme.txt).

## For developers

- [API for plugins, themes and assistants](docs/API.md): PHP class, REST, MCP abilities, hooks, template functions and WP-CLI
- [Working on the plugin](docs/DEVELOPMENT.md): test site, checks and releases
- [Design](docs/DESIGN.md): how it works and why

Found a problem or missing something? [Open an issue](https://github.com/LucaFontanot/opentranslate/issues). Pull requests are welcome.

## License

[GPL-2.0-or-later](LICENSE). The flags come from [flag-icons](https://github.com/lipis/flag-icons), MIT license.
