# Liberonda Translate 2.0 design

## Goal

A free, complete and dependable multilingual plugin for WordPress. No paid tier, no
language limit, no remote account required.

## One set of data, two ways of working

A page has one WordPress post. The default language is the post itself. Every other
language has a complete **version** (title, content, excerpt, slug, selected meta).
Visitors are always served a stored, complete version, so nothing is translated while a
page renders.

Translators choose how to work on that version, page by page:

| View | What it is | Best for |
|---|---|---|
| **Page** | The normal WordPress editor, opened in the chosen language | Layout or message that differs between languages |
| **Segments** | Original and translation side by side, sentence by sentence | Fast, faithful translation |

A version is either:

- **linked**: its structure is generated from the original plus a map of translated
  segments. Changing the original updates the structure and flags only new sentences.
- **free**: edited independently. Changing the original only marks it as outdated.

Saving from the Page view keeps the version linked when its structure still matches the
original. Otherwise it becomes free. Translated segments feed a translation memory that is
reused across the whole site.

## Approaches considered

1. *Linked posts* (Polylang, WPML): one post per language. Rejected: duplicates stock,
   prices, meta and relationships, and needs constant synchronisation.
2. *Output string replacement* (TranslatePress, Weglot): rejected as the storage model.
   Work happens on each page view, and languages cannot have a different layout.
3. *Complete versions with an optional segment map* (chosen): fast to serve, free layout
   when wanted, sentence-level work when wanted.

## Request lifecycle

1. The language is read from the URL before WordPress loads translations.
2. `home_url()` carries the language. While WordPress parses a request, the prefix is removed
   from the address and `home_url()` is left without it, so every rewrite rule keeps working.
   The plugin adds no language rewrite rules.
3. Translated slugs are mapped to the original ones around request parsing.
4. Posts, terms and selected meta are swapped for their published version.

## Editing in a language

`post.php?post=1&action=edit&liberonda_translate_lang=it` opens the native editor. A request header (REST) or
a hidden field (classic editor) carries the language. Reads return the version. Writes are
diverted to it at `wp_insert_post_data`, after WordPress has sanitised them, and the original
post is left untouched. No blocks are swapped inside a running editor.

## Speed

- A page in the default language costs almost nothing: the original is served as it is.
- A page in another language loads the versions of each list with one query, so the number of queries stays the same on a small and on a large site.
- Visitors never load the segment map, which is as large as the content.
- The state of versions (`status`, `pending`) is in one index together with object and language. Progress and lists of what is left to do are answered from it, without reading texts.
- The finished site texts of each language are one stored option, rebuilt when a text changes.
- Search in a language has to look inside texts, as the search of WordPress does. It grows with the size of the site.

## Rules

- No database writes caused by anonymous visits.
- No cookies and no `Accept-Language` variation, so page caches work.
- An untranslated page shows the original, with a canonical link to it, and is left out of
  `hreflang`.
- Reading or writing a version requires permission on that specific post.
- Uninstalling removes data only when the site owner has opted in.
