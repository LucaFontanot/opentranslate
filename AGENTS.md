# AGENTS.md — WP OpenTranslate

> **Self-update rule:** After every meaningful code change (new file, class refactor, API change, DB schema change, or ≥50 lines added/removed), re-read this file and update any section that is now stale. If nothing changed, append a dated one-line summary at the bottom: `<!-- last-verified: YYYY-MM-DD, reason: <why> -->`. Never let AGENTS.md drift from the codebase.

---

## 1. Project identity

- **Name:** WP OpenTranslate
- **Slug:** `wp-opentranslate`
- **Type:** WordPress plugin (multilingual)
- **License:** GPLv2+
- **PHP:** ≥7.4 | **WP:** ≥6.0
- **Constants prefix:** `WPOT_`
- **DB table prefix:** `wp_wpot_` (via `$wpdb->prefix`)
- **Text domain:** `wp-opentranslate`
- **REST namespace:** `wpot/v1`
- **PHP namespace:** `WPOpenTranslate`

---

## 2. Architectural decisions (non-negotiables)

### 2.1 Full per-language content versions, no content duplication
- **One post serves all languages.** The default-language version IS the WordPress
  post; every other language gets a full (title, content, excerpt) row in
  `wp_wpot_content`. Missing row = the default content is served.
- **The USER authors version A and version B** — the plugin never derives one
  from the other. No string extraction from content, no render-time content
  rewriting, no post-processing of saved pages. Editing A never touches B and
  vice versa.
- Translated slugs live in `wp_wpot_slugs` and are resolved at URL-routing time.

### 2.2 Content swap at query time, strings only for non-content
- `Content_Store` swaps post_content/post_title/post_excerpt on the `the_posts`
  filter (main query, frontend, non-default language) — BEFORE any rendering,
  so blocks, page builders and excerpts all see the correct version.
- `single_post_title` filter translates the document `<title>` (the queried
  object is snapshotted at parse time and is a different WP_Post instance than
  the one `the_posts` swaps).
- The string system (`wp_wpot_strings`/`wp_wpot_translations`) survives ONLY
  for: gettext (plugin/theme strings), menus, widgets, SEO meta, media alt,
  and auto-translate of those. `String_Store::translate_meta()` is the only
  remaining runtime string injection (SEO meta fields).

### 2.3 Custom tables, not post-meta or taxonomies
- 6 custom tables (see §3). No `meta_query` bottlenecks. Direct indexed lookups.
- Foreign keys at application level (WP dbDelta doesn't enforce them reliably across MySQL versions).

### 2.4 Unlimited languages, free forever
- No artificial limits. No "Pro" tier. No paid add-ons.
- Auto-translation integrations (LibreTranslate, Google, DeepL) are optional and user-configured.

### 2.5 URL mode: path prefix as default
- Format: `/{lang-code}/post-slug/` (e.g. `/it/pagina/`)
- Default language can hide prefix (configurable, `wpot_hide_default_prefix` option).
- Subdomain mode planned, not implemented.

---

## 3. Database schema

### `wp_wpot_languages`
| Column | Type | Notes |
|---|---|---|
| id | INT UNSIGNED PK | |
| code | VARCHAR(10) UNIQUE | e.g. `en`, `it` |
| locale | VARCHAR(15) UNIQUE | e.g. `en_US`, `it_IT` |
| name | VARCHAR(60) | Display name |
| flag | VARCHAR(10) | Emoji or custom |
| is_default | TINYINT(1) | Only one row = 1 |
| is_rtl | TINYINT(1) | |
| sort_order | INT | |
| status | ENUM('active','draft') | |

### `wp_wpot_strings`
| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED PK | |
| original_hash | CHAR(32) | `md5(original_text + context)` |
| original_text | LONGTEXT | Always in default language |
| context | VARCHAR(190) | e.g. `gettext:woocommerce`, `menu:5:item:12:title`, `post:123:seo:yoast_title`, `term:8:name` |
| source_type | ENUM | `content` (terms only), `gettext`, `menu`, `widget`, `seo_meta`, `image_alt`, `slug`, `option` |
| object_id | BIGINT NULL | Related post_id / term_id |
| domain | VARCHAR(60) NULL | Text domain for gettext strings |
| created_at | DATETIME | |
| **Unique:** | `(original_hash, context)` | |

**NO post content strings.** Post title/content/excerpt/slug are never stored
here — full versions live in `wp_wpot_content`.

### `wp_wpot_translations`
| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED PK | |
| string_id | BIGINT UNSIGNED FK | → wpot_strings.id |
| language_id | INT UNSIGNED FK | → wpot_languages.id |
| translated_text | LONGTEXT | |
| status | ENUM | `untranslated`, `draft`, `translated` |
| updated_at | DATETIME | |
| updated_by | BIGINT UNSIGNED | user_id |
| **Unique:** | `(string_id, language_id)` | |
| **Indexes:** | `(language_id, status)`, `(string_id, status)` | |

### `wp_wpot_content` (full per-language content versions)
| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED PK | |
| object_id | BIGINT UNSIGNED | Original post_id |
| language_id | INT UNSIGNED | Non-default languages only |
| title | TEXT | Full translated title |
| content | LONGTEXT | Full Gutenberg block markup (raw, like post_content) |
| excerpt | TEXT | Full translated excerpt |
| updated_at | DATETIME | |
| updated_by | BIGINT UNSIGNED | user_id |
| **Unique:** | `(object_id, language_id)` | |
| **Index:** | `(language_id)` | |

The default language IS the WordPress post — it is never stored here.
Missing row = default content served. Empty fields fall back per-field.

### `wp_wpot_slugs`
| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED PK | |
| object_id | BIGINT UNSIGNED | Original post_id |
| object_type | VARCHAR(20) | `post`, `page`, `term`, etc. |
| language_id | INT UNSIGNED | |
| translated_slug | VARCHAR(200) | |
| **Unique:** | `(object_id, object_type, language_id)` | |
| **Index:** | `(object_type, language_id)` | |

### `wp_wpot_media`
| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED PK | |
| attachment_id | BIGINT UNSIGNED | |
| language_id | INT UNSIGNED | |
| translated_alt | VARCHAR(255) | |
| translated_title | VARCHAR(255) | |
| alt_attachment_id | BIGINT UNSIGNED NULL | Alternative image per language |
| **Unique:** | `(attachment_id, language_id)` | |

---

## 4. File structure & autoload rules

```
wp-opentranslate/
├── wp-opentranslate.php              # Bootstrap: constants, autoloader, activation hooks
├── uninstall.php                     # Cleanup on plugin deletion
├── readme.txt                        # WordPress.org readme
├── composer.json
├── phpunit.xml
├── docker-compose.yml
├── .github/workflows/ci.yml          # GitHub Actions CI
├── includes/
│   ├── class-wpot-core.php           # Singleton, boots all modules
│   ├── class-wpot-db.php             # Schema creation/upgrade/drop (6 tables)
│   ├── class-wpot-languages.php      # Language CRUD + detection (URL, cookie, subdomain, Accept-Language)
│   ├── class-wpot-cache.php          # Object cache + transient wrapper
│   ├── class-wpot-rewrite.php        # URL prefix rules + slug resolution + subdomain mode
│   ├── class-wpot-content-store.php  # Full per-language content versions + the_posts swap
│   ├── class-wpot-string-store.php   # String/translation CRUD (gettext, menus, SEO meta)
│   ├── class-wpot-string-extractor.php # Non-content string discovery (terms, menus, SEO, media alt)
│   ├── class-wpot-gettext.php        # gettext hooks for plugin/theme strings
│   ├── class-wpot-seo.php            # hreflang, canonical, OG
│   ├── class-wpot-rest-api.php       # REST endpoints (strings, languages, slugs, stats)
│   ├── class-wpot-editor.php         # Gutenberg language tabs REST + classic metabox
│   ├── class-wpot-admin-menu.php     # Admin pages + settings
│   ├── class-wpot-metabox.php        # Slug translation metabox in post editor
│   ├── class-wpot-auto-translate.php # Auto-translation engine (strings only)
│   ├── class-wpot-providers.php      # LibreTranslate, Google, DeepL providers
│   ├── class-wpot-cli.php            # WP-CLI commands
│   ├── class-wpot-menus.php          # Per-language nav menus
│   ├── compat/
│   │   ├── class-wpot-compat-yoast.php       # Yoast SEO bridge
│   │   ├── class-wpot-compat-rankmath.php    # Rank Math bridge
│   │   ├── class-wpot-compat-woocommerce.php # Deep WooCommerce (emails, checkout, attributes, variations)
│   │   └── class-wpot-compat-elementor.php   # Elementor — loading stub (see limitations §9)
│   └── migration/
│       ├── class-wpot-migration-base.php
│       ├── class-wpot-migration-polylang.php      # imports full versions into wp_wpot_content
│       └── class-wpot-migration-translatepress.php # gettext strings only
├── public/
│   └── class-wpot-switcher.php       # Shortcode + widget + block
├── assets/
│   ├── css/admin.css
│   ├── css/switcher.css
│   ├── js/admin.js                   # Admin UI (languages, strings table, settings)
│   ├── js/gutenberg-language-switcher.js # Gutenberg per-language tabs (A/B versions)
│   ├── js/switcher.js                # Frontend switcher
│   └── js/block-switcher.js          # Gutenberg switcher block
├── tests/
│   ├── bootstrap.php
│   ├── test-db-schema.php
│   ├── test-languages.php
│   ├── test-string-store.php
│   └── test-rewrite.php
└── languages/
    └── wp-opentranslate.pot
```

### Autoloader contract
- **Base classes:** `WPOpenTranslate\ClassName` → `includes/class-wpot-class-name.php`
  - Underscores → hyphens, lowercase. Example: `String_Store` → `class-wpot-string-store.php`
- **Compat classes:** `WPOpenTranslate\Compat\Plugin` → loaded manually by `Core::load_compat()` via glob on `includes/compat/class-wpot-compat-*.php`. Autoloader does NOT handle compat sub-namespace.
- **Public files:** `public/class-wpot-switcher.php` is `require_once`'d by Core — contains both procedural code (shortcode/widget hooks) and a class.
- **No Composer autoload.** The plugin uses its own PSR-4-ish autoloader to avoid dependency on `vendor/` at runtime.

---

## 5. Module dependency graph

```
Core (singleton, boots everything)
 ├── DB              (called on activation + admin for schema upgrade)
 ├── Languages       (detects current language from URL/subdomain/cookie/header)
 ├── Cache           (wraps wp_cache_* + transients)
 ├── Rewrite         (depends on Languages for active codes — path prefix + subdomain modes)
 ├── String_Store    (depends on Cache, Languages — gettext/menu/SEO string engine)
 ├── String_Extractor (depends on String_Store — terms, menus, SEO, media alt only)
 ├── Content_Store   (depends on Languages — full per-language versions + the_posts swap)
 ├── Gettext         (depends on String_Store, Languages)
 ├── SEO             (depends on Languages, uses Rewrite for slug URLs)
 ├── REST_API        (depends on String_Store, Languages, Rewrite)
 ├── Editor          (depends on Content_Store, Languages, Rewrite — Gutenberg tabs REST + classic metabox)
 ├── Admin_Menu      (admin only — depends on Languages, String_Store, Cache)
 ├── Metabox         (admin only — depends on Languages, Rewrite)
 ├── Auto_Translate  (admin only — depends on String_Store, Languages — loads Providers)
 ├── CLI             (WP-CLI only — depends on all core modules)
 ├── Menus           (depends on Languages, String_Store)
 ├── Compat/*        (depends on String_Store via Core::get_module)
 └── Migration/*     (Polylang writes Content_Store; TranslatePress writes gettext strings)
```

---

## 6. Key data flows

### 6.1 Content versions (author → editor → frontend)
```
User creates page in default language → saved as the WordPress post (A).

User switches to language tab B in Gutenberg (gutenberg-language-switcher.js):
  → GET /wpot/v1/post-content/{id}/all
    → Content_Store::get_version() per language — stored version or empty
      (JS falls back to default_* fields)
  → user authors the FULL B version (title, content, excerpt)
  → save: editor.preSavePost backstop keeps post_content = A
  → POST /wpot/v1/post-content/{id}/bulk
    → Content_Store::save_version() — upserts the full B row into
      wp_wpot_content, verbatim. No extraction, no pairing, no post-processing.

Post deleted → delete_post hook → Content_Store::delete_versions().
```

### 6.2 Runtime serving (frontend request)
```
parse_request (priority 1)
  → Languages::detect_language() — sets current language from URL/cookie/header
  → switch_to_locale(current->locale)

the_posts filter (Content_Store::translate_posts) — main query only, not
  admin, not REST, not preview, non-default language only:
  → ONE batched SELECT of wp_wpot_content rows for the query's post IDs
  → swap post_content/post_title/post_excerpt (empty fields fall back to A)
  → all rendering downstream (blocks, builders, excerpts) sees the B version

single_post_title filter (Content_Store::filter_single_post_title)
  → document <title> uses the B title (queried object is a separate
    WP_Post instance snapshotted at parse time — see §2.2)

Strings (gettext / menus / SEO meta) still resolve via
String_Store::get_translation() at their own hook sites.
```

### 6.3 URL routing
```
Request: /it/prodotto/

Rewrite rules:
  → Rewrite::add_rewrite_rules() at init: adds language-prefix patterns to $wp_rewrite
  → Rewrite::maybe_flush_stale_rules() at admin_init: detects when rewrite_rules option is
    missing wpot patterns (e.g. because flush_rewrite_rules() ran at activation before init)
    and auto-flushes once/day. Critical for nginx where no .htaccess provides a fallback.
  → get_real_site_url(): corrects scheme (http→https) when is_ssl() detects TLS but siteurl
    option still says http — common behind nginx reverse proxies.

Languages::detect_language():
  → get_query_var('wpot_lang') → 'it'
  → get_by_code('it') → set as current language

Rewrite::filter_post_link():
  → if not default language: prefix /{code} + optionally swap slug via wpot_slugs

Homepage (static front page):
  → /{lang}/ matches the homepage rewrite rule which only sets wpot_lang.
    With a static front page (show_on_front=page), Rewrite::resolve_translated_slug()
    injects page_id=page_on_front so WP renders the front page (not the blog
    index) and it gets translated in the target language. Canonical redirect
    is suppressed so the /{lang}/ prefix is preserved.
```

### 6.4 Gutenberg tab switcher save protection
```
Non-default tab → lockPostSaving('wpot-non-default-lang') disables the save BUTTON only.
WP 7.0+ savePost action does NOT check the lock — Ctrl+S / Preview can still save.
Backstop: wp.hooks.addFilter('editor.preSavePost') in gutenberg-language-switcher.js
swaps post.content/title/excerpt back to contentCache[defaultLangId] before the
REST save — post_content must ALWAYS hold the default language. Non-default
edits are cached per tab and bulk-saved as full versions on the save falling
edge via POST /wpot/v1/post-content/{id}/bulk.
```

---

## 7. Coding conventions

- **PHP:** WordPress Coding Standards. Snake_case methods. Hook closures preferred for simple callbacks.
- **JS:** Vanilla JS + jQuery (WP admin convention). No build step, no npm.
- **CSS:** BEM-ish with `wpot-` prefix. No preprocessor.
- **Naming:** All plugin identifiers prefixed `wpot_` (options, transients, query vars, handle names).
- **Escaping:** `esc_html__()`/`esc_attr__()` for translate+escape. `wp_kses_post()` for admin HTML output. `esc_url()` for all URLs.
- **DB queries:** `$wpdb->prepare()` always. `// phpcs:ignore WordPress.DB.DirectDatabaseQuery` on custom table queries.
- **Capabilities:** All REST routes require `manage_options`. All admin pages require `manage_options`.

---

## 8. Options & transients reference

| Key | Type | Purpose |
|---|---|---|
| `wpot_db_version` | option | Schema version for upgrade checks |
| `wpot_url_mode` | option | URL type: `prefix` or `subdomain` |
| `wpot_hide_default_prefix` | option | `1` = no `/en/` on default lang (prefix mode) |
| `wpot_auto_detect` | option | `1` = redirect on first visit |
| `wpot_auto_translate_provider` | option | Active AI provider key |
| `wpot_menu_language_map` | option | Serialized menu-language assignments |
| `wpot_provider_*_api_url` | option | Provider API endpoint |
| `wpot_provider_*_api_key` | option | Provider API key |
| `wpot_activation_notice` | transient | Show admin notice after activation (30s TTL) |
| `wpot_rewrite_check` | option | Unix timestamp of last rewrite-rules staleness check (once/day auto-flush guard) |
| `wpot_translations_lang_{id}` | transient | Cached gettext/menu/SEO string translations map (1h TTL) |
| `wpot_string_map` | transient | hash→string_id lookup map (1h TTL) |
| `wpot_language` | cookie | User's selected language code |

Content versions are NOT transient-cached (big payloads): object-cache-only key
`content_post_{id}` (group `wpot`), invalidated in save_version/delete_versions.

---

## 9. Known limitations & future work

- **A and B intentionally diverge**: editing A does NOT propagate to B and vice
  versa. The user maintains both versions (by design, not a bug).
- **Search** matches the default (A) content only — the swap happens after the
  SQL query runs.
- **Meta-based builders** (Elementor `_elementor_data` etc.) are not covered by
  the the_posts swap — their content lives in post meta. Block-based builders
  (Greenshift, standard Gutenberg) work.
- **Subdomain mode** is implemented but needs DNS setup guidance.
- **Fuzzy matching** for similar strings not implemented (translation memory).
- **Migration scripts** exist for Polylang (imports full versions into
  wp_wpot_content) and TranslatePress (gettext strings only — its per-string
  dictionary cannot be converted to full versions) — WP-CLI only.
- **Menu-per-language** implemented (cloning + mapping). String-based menu item translation also available.
- **Deep WooCommerce** — emails, checkout fields, attributes, variations, product tabs, shipping methods, REST API compat all implemented.
- **WP-CLI commands** — full set: `wp wpot language|string|translate|slug|cache|migration|stats`.
- **Auto-translation** — LibreTranslate (free self-hosted), Google Cloud Translation, DeepL providers all implemented (strings only; content auto-translation is future work).
- **PHPUnit tests** — 4 test suites with 30+ tests (Languages, String_Store, DB Schema, Rewrite).
- **CI pipeline** — GitHub Actions with PHP lint, PHPCS, PHPUnit matrix (PHP 7.4-8.2, WP 6.4-6.7), E2E skeleton.
- **Plural forms** in ngettext only handle singular (not full plural rules).

---

## 10. Development setup

```bash
docker compose up -d                # Start WP + MariaDB
# Plugin is mounted at wp-content/plugins/wp-opentranslate/
# Access WP at http://localhost
# Plugin admin at /wp-admin/admin.php?page=wpot-languages
# Login: user "rfqsmart", password "admin" (resetted 2026-08-16)
# DB access: docker exec wp-opentranslate-db-1 sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" wordpress'
# WP-CLI (installed 2026-08-16, no wp-cli in image by default):
#   docker exec wp-opentranslate-wordpress-1 wp <cmd> --allow-root [--user=1]
```

PHP syntax check:
```bash
docker compose exec -T wordpress sh -c 'for f in $(find /var/www/html/wp-content/plugins/wp-opentranslate -name "*.php"); do php -l "$f"; done'
```

<!-- last-verified: 2026-06-22, reason: Fixed 4 editor bugs — translated slug URL resolution, editor mode language support + translation display, metabox slug placeholder reactivity, Gutenberg switcher fallback-to-default + slug handling. -->
<!-- last-verified: 2026-07-18, reason: Fixed 3 frontend bugs + 2 nginx production bugs — homepage handler, backfill, rewrite rule auto-flush, HTTPS scheme correction for reverse-proxy, switcher.js robustness, get_language_url() cross-language switcher marker on all non-current links. -->
<!-- last-verified: 2026-07-20, reason: Fixed 3 rewrite/slug bugs — (1) maybe_flush_stale_rules checked $key instead of $value for wpot_lang, (2) Languages CRUD didn't flush rewrite rules, (3) use_verbose_page_rules caused get_page_by_path() to reject translated slugs in /%postname%/ permalink mode — fixed via do_parse_request filter. Also added flush_rewrite_rules() to set_translated_slug(). -->
<!-- last-verified: 2026-08-16, reason: Architecture pivot to full per-language content versions — new wp_wpot_content table + Content_Store module (the_posts swap + single_post_title filter), removed ALL content string extraction (String_Extractor now terms/menus/SEO/media only), removed render-time content string replacement and the frontend visual editor (editor.js, Translate Page admin bar button), reworked Gutenberg tab REST endpoints to store full A/B versions (JS unchanged, preSavePost backstop kept), Polylang migration imports into wp_wpot_content, TranslatePress imports gettext only, migration discards pre-1.1.0 content strings (term:% preserved), WPOT_DB_VERSION 1.1.0 / WPOT_VERSION 0.2.0. Verified end-to-end on dev site (A/B save, EN/IT rendering, REST guard, gettext/menu/SEO string pipelines). -->
