# AGENTS.md: Liberonda Translate

> **Self-update rule:** After every meaningful code change (new file, class refactor, API change, DB schema change, or 50 or more lines added or removed), re-read this file and update any section that is now stale. If nothing changed, replace the date in the comment at the bottom. Never let AGENTS.md drift from the codebase.

## 1. Identity

| | |
|---|---|
| Slug, text domain | `liberonda-translate` |
| Requires | WordPress 6.5, PHP 7.4 |
| PHP namespace | `Liberonda Translate` |
| Prefixes | `liberonda_translate_` (functions, options, hooks), `LIBERONDA_TRANSLATE_` (constants), `lbt-` (admin CSS classes), `liberonda_translate_` (editor request fields) |
| REST namespace | `liberonda-translate/v1` |
| Tables | `{prefix}liberonda_translate_*` |
| Capability | `liberonda_translate_translate` (administrator, editor, and the role `liberonda_translate_translator`) |

It replaces "WP Liberonda Translate" (`wpot_` prefix). Nothing of the old code is left. `includes/import/class-legacy.php` reads its tables.

Design and reasons: `docs/DESIGN.md`. User documentation: `readme.txt`, and `README.md` as the page of the repository. PHP class, REST, abilities, hooks and template functions: `docs/API.md`. Test site, checks and releases: `docs/DEVELOPMENT.md`.

## 2. Rules that must not be broken

- One post serves all languages. The default language **is** the post. Other languages are complete rows in `versions`.
- Visitors get stored versions. Never translate or call a service while a page renders.
- No database writes caused by anonymous visits. No cookies and no `Accept-Language` variation on the server: page caches must keep working.
- No rewrite rules and no flushes. The language lives in `home_url()`, and WordPress removes it when it parses the request.
- Editing a translation never changes the original post. Writes are diverted in `Editing`, meta addressed by row included, and content is never swapped inside a running editor.
- Permission is checked on the specific post or term: `Plugin::can_translate()` and `Plugin::can_publish()`. People who may not publish can only save drafts.
- Only `Versions` reads and writes the `versions`, `meta` and `history` tables. Known exceptions are SQL joins in `Router`, `Frontend::filter_search()`, `Seo::filter_sitemap()`, the overview in `Admin`, a count in `Rest_Api`, and the importers.
- Data is removed on uninstall only when `delete_data` is on. Keys of services are always removed.
- Answers of translation services are not trusted: `Machine::attributes()` refuses new or changed attributes, whoever asked for the translation.
- In REST routes, permission and work use the object in the address. `Rest_Api::is_plain()` refuses values in the query or body that differ from it.
- The number of queries never depends on what a visitor sends, nor on how many posts, links or terms a page shows. Load lists with `Versions::prime()`, `prime_slugs()` or `Admin::prime()` before a loop. `tests/cases/performance.php` holds the limits.
- Every query finds its rows with an index. New queries on `versions` that need only the state of a version must be answered by the key `state` alone; the database needs `USE INDEX (state)` to choose it.
- Nothing translated may enter a cache that languages share. Object caches are persistent on many sites: see the cache filters in `Compat\Woocommerce` and `Frontend::filter_calendar()`.
- `API` is public: do not rename or remove its methods, fields or error codes. Inside the plugin, use the modules.
- A REST request that names a language (`?lang=`) never changes the original.
- Texts of a source stay in the plugin that owns them; only the memory keeps a copy of the pairs. Every call to its callbacks goes through `Sources::call()`, which turns exceptions into errors, and what comes back is checked and filtered. Nothing in the code names a plugin that registers sources, and posts and terms never ask for them.
- The memory never mixes languages: rows from the default language have the plain hash of the sentence, rows from another one a hash with its code (`Memory::key()`). Always pass `$from` when the original can be in another language. A change of the default language refiles the rows; the option `liberonda_translate_memory_language` names the language that the plain hashes belong to and is compared at every use, and the memory answers nothing until the two agree (`Memory::is_filed()`).
- No runtime dependency, no JavaScript build step, no paid tier.

## 3. Map

```
liberonda-translate.php       constants, autoloader, activation, boot at plugins_loaded:1
uninstall.php           opt-in removal, per site on multisite
includes/
  class-plugin.php      boot order, module access, settings and defaults, permissions
  class-install.php     tables, role, first language, uninstall
  class-languages.php   language list (one option, default first), current language, presets
  class-urls.php        detects the language, filters home_url() and locale, prefix or domain mode
  class-router.php      translated slugs back to original ones, redirects, hidden languages
  class-links.php       permalinks with translated slugs, current page in another language
  class-versions.php    storage of versions, translated meta, history (10 copies), object cache
  class-linked.php      Segments view: read, save, compile from segments, refresh when the original changes
  class-segmenter.php   splits and rebuilds HTML, blocks and JSON; compares structures
  class-memory.php      translation memory, also between languages that are not the default one
  class-sources.php     content of other plugins: registry, callbacks, overview, Segments view
  class-editing.php     Page view: diverts reads and writes of the native editors, previews
  class-frontend.php    swaps posts, terms, meta, menus, links and search for visitors
  class-strings.php     site texts: gettext, menus, options, widgets, block templates; scan
  class-seo.php         hreflang, canonical, core sitemaps
  class-switcher.php    function, shortcode, block, menu item, language suggestion
  class-machine.php     machine translation services
  class-rest-api.php    routes of the admin screens
  class-api.php         public API for other plugins (static, stable)
  class-abilities.php   tools for AI assistants through the Abilities API (WordPress 6.9)
  class-admin.php       menu, screens, editor tabs, list columns
  class-importer.php    finds and runs importers
  class-migration.php   replaces WP Liberonda Translate after activation: import, check, removal
  class-compat.php      loads compat/ classes when their plugin is active (plugins_loaded:20)
  class-cli.php         wp liberonda-translate
  functions.php         template functions
  compat/               WooCommerce, Elementor, SEO plugins
  import/               class-base.php and one class for each source plugin
assets/                 plain JS and CSS, flags in svg/ (flag-icons, MIT)
languages/              liberonda-translate.pot
tests/                  run.php, cases/ (the MCP part of api.php needs the MCP Adapter plugin), samples/source.php (a plugin with a source)
bin/                    test-env.sh, build.sh, check-release.sh (tag, version and changelog agree)
.github/workflows/      ci.yml (checks), release.yml (tag v1.2.3: checks, GitHub release, WordPress.org)
.wordpress-org/         icon, banner and screenshots for the assets/ folder of the WordPress.org SVN
```

The autoloader maps `Liberonda\Translate\Sub\Some_Class` to `includes/sub/class-some-class.php`. A new module goes in the list in `Plugin::boot()`. Its constructor must not need other modules. Hooks go in `hooks()`.

## 4. Data

Tables, created in `Install::upgrade()`. Raise `LIBERONDA_TRANSLATE_DB_VERSION` when the schema changes.

| Table | One row for |
|---|---|
| `versions` | object and language: `status` (`draft`, `publish`), `mode` (`linked`, `free`), text, slug, `segments` (JSON), `source_hash`, `pending` |
| `meta` | translated custom field |
| `history` | earlier copy of a version |
| `memory` | translated sentence and language; `machine` marks automatic ones; `hash` tells the language of the original |
| `strings`, `string_translations` | site text, and its translation |

- `linked`: content is generated from the original plus the segment map. `pending` counts the sentences left to do and the fields whose original changed.
- `free`: independent content. `pending` is 1 when the original changed, and only the parameter `reviewed` of `Linked::save()` clears it. The segment map is kept for the day the page follows its original again.
- `Versions::get()` and `published()` have no `segments`, because pages do not need them. Code that translates uses `Versions::whole()`, which always reads the database. Addresses need only `Versions::slug()`, and the version passed to `liberonda_translate_served_version` then has no texts.
- Segment map (`segments`): sentence hash, or `title`, `excerpt`, `meta:{key}`, to `t` (translation, sentences only), `m` (written by a machine, not reviewed) and `s` (hash of the original text of a field when it was translated).

Options: `liberonda_translate_languages`, `liberonda_translate_settings` (defaults in `Plugin::defaults()`), `liberonda_translate_credentials` (not autoloaded; constants such as `LIBERONDA_TRANSLATE_DEEPL_KEY` win) and `liberonda_translate_db_version`. The finished site texts of a language are in `liberonda_translate_texts_{lang}` (not autoloaded). They are valid only with the mark in `liberonda_translate_texts`, and every saved text deletes them. Autosaves of the Page view are transients named `liberonda_translate_auto_{post}_{lang}_{user}`.

Object cache group: `liberonda-translate`. Call `Versions::clean()` after writing outside `Versions::save()`.

## 5. Flows

**Visit.** `Urls` finds the language at `plugins_loaded`. `Router` replaces translated slugs around request parsing. `Frontend` swaps posts on `the_posts`, terms on `get_term` and meta on `get_{type}_metadata`. Without a published version the original is served, with a canonical link to it. Code that reads a post by ID gets its translation through `get_the_excerpt` and `the_content`. `Links` recognises addresses of every language in `url_to_postid()`, and keeps the slugs of new originals away from translated ones.

**Page view.** `post.php?post=1&action=edit&liberonda_translate_lang=it`. The block editor sends the header `X-Liberonda-Translate: it:1:draft:HASH`, the classic editor hidden fields. The last two parts are optional: the first status, and the hash of the original that was on screen. When the original has changed since then, nothing is learned from the save. Reads of all meta at once are translated only in `GET` requests: during a save, plugins copy them into their own tables. `Editing::divert()` stores the text at `wp_insert_post_data` and gives the original back to WordPress. `Linked::adopt()` decides between `linked` and `free`.

**REST with a language in the address.** `POST /wp/v2/pages/1?lang=it`, or `/it/wp-json/`. `Editing::check_language()` sets the same context as the header, with `client` on: a new version is a draft, `status` is that of the version, and the answer has the translation. What cannot be done for one language is refused.

**API and abilities.** `API::save_translation()` checks everything first, then uses `Linked::save_page()` for a whole content, as the editors do, and `Linked::save()` for the rest. `Abilities` calls `API`, and writes the original with the functions of WordPress when the language is the default one.

**Segments view.** `GET` and `POST liberonda-translate/v1/{post|term}/{id}/{lang}` through `Linked::view()` and `Linked::save()`. Sentences that are no longer in the original come back in `rejected`. Fields are stored with the hash of the `source` that was on screen, so they show as changed when the original moved on. When the original is saved, `Linked::refresh()` rebuilds its linked versions.

**Content of other plugins.** `API::register_source()` in the action `liberonda_translate_register_sources`, which `Sources::all()` fires the first time it is asked after `init`. The overview (`kind=source:key`), the REST routes, `API` and `Abilities` call `Sources` in place of `Linked` when the type is a source. Its originals can be in any language, so targets are `Sources::targets()`, not `Languages::secondary()`. `Sources::save()` compares each original with the one that was on screen before it calls the plugin. The plugin can refuse single texts (`paths` in the data of its error): the others are saved by a second call, and `refused` carries the reasons to the screen. States are known to the plugin only: progress and the to do list look at up to 500 items. Which texts are not reviewed is read from the memory.

**Coming from WP Liberonda Translate.** `Migration::start()` runs on activation, only on a site with nothing translated yet. It turns the earlier plugin off and leaves its state in `liberonda_translate_migration`. A scheduled event or the list of plugins continues the import, twice: the second pass must write nothing. Only a person who may delete plugins triggers the removal, on a screen. `uninstall.php` of the earlier plugin is deleted before the rest, because it drops the tables with the translations. Links and repositories are never deleted.

**Reading originals.** Wrap the code in `Plugin::get( 'editing' )->raw( $callback )`. To run code in another language, use `Plugin::languages()->in( $lang, $callback )`.

## 6. Conventions

- WordPress Coding Standards with `phpcs.xml.dist`. A `phpcs:ignore` needs a reason.
- SQL always goes through `$wpdb->prepare()`, with `%i` for table names.
- Texts for users are plain and short, and use the text domain `liberonda-translate`.
- Text sent to a machine translation service must be described in "External services" in `readme.txt`. Update that section when a service or the data sent changes.
- The version is in the plugin header, in `LIBERONDA_TRANSLATE_VERSION` and in `Stable tag`. `bin/build.sh` stops when they differ. A release also needs a changelog entry in `readme.txt`.
- Updates reach sites through WordPress.org, which receives the package of the GitHub release. Never add an updater to the plugin: WordPress.org forbids it.

## 7. Development

```bash
bin/test-env.sh      # disposable site on port 8130 (LIBERONDA_TRANSLATE_PORT, WP_TAG, COMPOSE_PROJECT_NAME)
docker compose -f docker-compose.test.yml exec -T cli wp eval-file wp-content/plugins/liberonda-translate/tests/run.php
composer install && composer lint
bin/build.sh         # dist/liberonda-translate.zip

# Translation template, after texts change
docker compose -f docker-compose.test.yml exec -T cli wp i18n make-pot wp-content/plugins/liberonda-translate /tmp/liberonda-translate.pot --slug=liberonda-translate --domain=liberonda-translate --exclude=tests
docker compose -f docker-compose.test.yml exec -T cli cat /tmp/liberonda-translate.pot > languages/liberonda-translate.pot
```

`docker-compose.yml` is a different thing: the owner's own site, with real data in `wp/` and in a Docker volume. It serves port 80 and mounts this repository as `wp-content/plugins/wp-opentranslate`. Never run tests there, and do not edit the file, reset the site or delete its data unless asked. The main file of the plugin changed its name, so the plugin must be activated again on that site.

<!-- last-verified: 2026-12-30, reason: content of other plugins (Sources), memory between languages -->
