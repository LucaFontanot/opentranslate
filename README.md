# OpenTranslate

A free multilingual plugin for WordPress. A page is one post: the default language is the post itself, and every other language is a complete stored version of it. Versions are written in the native editor or sentence by sentence. The user documentation is in [readme.txt](readme.txt) and the reasons behind the design are in [docs/DESIGN.md](docs/DESIGN.md).

Requires WordPress 6.5 and PHP 7.4. There is no build step for the JavaScript and CSS, and no Composer package is needed at run time.

## Quick start

You need Docker with Compose.

```bash
bin/test-env.sh
```

This starts WordPress at <http://localhost:8130>, installs it on the first run and activates the plugin from your working copy. The test login is at the top of `docker-compose.test.yml`. The site is disposable:

```bash
docker compose -f docker-compose.test.yml down -v   # delete it
```

Useful variables: `OT_PORT` (port), `WP_TAG` (tag of the `wordpress` image, for example `6.5`) and `COMPOSE_PROJECT_NAME`, to run several sites side by side.

## Checks

```bash
# Tests. They create and delete content, and refuse to run outside a local environment.
docker compose -f docker-compose.test.yml exec -T cli wp eval-file wp-content/plugins/opentranslate/tests/run.php
# One case, a file of tests/cases
docker compose -f docker-compose.test.yml exec -T cli wp eval-file wp-content/plugins/opentranslate/tests/run.php editing

# Coding standards
composer install && composer lint

# Package: dist/opentranslate.zip
bin/build.sh
```

The cases for other plugins are skipped until that plugin is active on the test site. Elementor needs more memory than WP-CLI has by default: use `php -d memory_limit=1G /usr/local/bin/wp` in place of `wp`.

## Releases

1. Write the new version in the header of `opentranslate.php`, in `OPENTRANSLATE_VERSION` and in `Stable tag`, and add its entry to the changelog in `readme.txt`.
2. Merge into `master`, then push the tag:

```bash
git tag v1.2.3 && git push origin v1.2.3
```

`.github/workflows/release.yml` runs every check, publishes a GitHub release with `opentranslate.zip` and the changelog entry, and sends that same package to WordPress.org. Sites then receive the update from WordPress.org: its [rules](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) do not allow a listed plugin to update itself from another server.

The last step is off until the plugin is approved there. To turn it on, create the environment `wordpress-org` in the settings of the repository, limit it to tags `v*`, add the secrets `SVN_USERNAME` and `SVN_PASSWORD` to it, and set the repository variable `WORDPRESS_ORG_DEPLOY` to `true`.

## API for plugins and themes

`OpenTranslate\API` is the class other code should use. Its methods are static and stay compatible between versions; everything else in the namespace can change. It is ready from the action `opentranslate_loaded`, so check that it exists and call it from `init` on:

```php
use OpenTranslate\API;

if ( class_exists( API::class ) ) {
	$lang = API::get_current_language();                 // "it"

	// Run code in another language, or use switch_language() and restore_language().
	$title = API::in_language( 'de', fn() => get_the_title( $id ) );

	// Read and write a translation. The original is never touched.
	$page   = API::get_translation( $id, 'it' );         // null if there is none
	$result = API::save_translation( $id, 'it', array(
		'title'     => 'Chi siamo',
		'sentences' => array(
			array( 'source' => 'Our story', 'target' => 'La nostra storia' ),
		),
		'status'    => 'publish',
	) );
	if ( is_wp_error( $result ) ) {
		error_log( $result->get_error_message() );
	}
}
```

| Method | Does |
|---|---|
| `get_current_language()`, `get_default_language()`, `get_languages()` | Languages of the request and of the site |
| `switch_language( $lang )`, `restore_language()`, `in_language( $lang, $callback )` | Change the current language |
| `get_original( $id, $type )` | Texts in the default language |
| `get_translation( $id, $lang, $type )` | One translation, published or not |
| `get_sentences( $id, $lang, $type )` | Original and translation, sentence by sentence |
| `get_status( $id, $type )` | State of every language: `missing`, `pending`, `draft` or `done` |
| `get_url( $id, $lang, $type )` | Address in a language |
| `can_translate( $id, $type )` | Whether the current user may translate |
| `save_translation( $id, $lang, $fields, $type )` | Creates or changes a translation |
| `delete_translation( $id, $lang, $type )` | Deletes a translation |
| `machine_translate( $id, $lang, $type )` | Fills what is missing with the configured service |
| `as_system( $callback )` | Skips the check of the current user, for scheduled tasks |

`$type` is `post` (the default, for every post type) or `term`. The original is the post itself: change it with `wp_update_post()`, which always writes the default language, whatever the current one is. Linked translations follow it at once, and new sentences wait to be translated. Methods that write check the current user. Methods that read do not, like `get_post()`. All fields are described in [class-api.php](includes/class-api.php).

## REST API

| Request | Effect |
|---|---|
| `GET /wp/v2/pages/5?lang=it` | Reads the translation. For headless sites |
| `POST /wp/v2/pages/5?lang=it` | Writes title, content, excerpt, slug, translatable meta and status of the translation. A new one is a draft until `status` is `publish` |
| `GET`, `POST`, `DELETE /opentranslate/v1/post/5/it` | Sentence by sentence. `term` in place of `post` for categories and tags |

Fields that languages share, such as the author, the date and the categories, belong to the original in both cases. With `?lang=`, requests that would change the original by mistake are refused: creating or deleting content, terms, WooCommerce products and batches.

## AI assistants (MCP)

On WordPress 6.9 and later the plugin registers these [abilities](https://developer.wordpress.org/apis/abilities-api/): `opentranslate/list-languages`, `find-content`, `get-content`, `save-content`, `machine-translate` and `delete-translation`. With the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin active, an assistant connected to the site finds them on its own. It works with the permissions of the user it signs in with, so a user with the role Translator can translate and cannot change originals.

One call changes one language. To change a page everywhere, the assistant saves the original and then each translation. Sentences written this way are marked as not reviewed by a person. Servers that are not based on abilities only see the original, unless they use the REST requests above.

To withhold a tool, filter its arguments:

```php
add_filter( 'wp_register_ability_args', function ( $args, $name ) {
	if ( 'opentranslate/delete-translation' === $name ) {
		$args['meta']['mcp']['public'] = false;
	}
	return $args;
}, 10, 2 );
```

## Template functions

| Function | Returns |
|---|---|
| `opentranslate_current_language()` | Code of the language being served, for example `it` |
| `opentranslate_get_languages()` | Languages shown to visitors, by code, with `name`, `locale`, `tag`, `flag`, `rtl`, `url`, `current` and `translated` |
| `opentranslate_switcher( $args )` | Prints the switcher. Same options as the shortcode |
| `opentranslate_get_permalink( $post, $lang )` | Permalink of a post in a language |

Call them after `plugins_loaded`.

## Hooks

Actions:

| Hook | Arguments |
|---|---|
| `opentranslate_loaded` | none. Every module is ready |
| `opentranslate_version_saved` | `$type` (`post` or `term`), `$id`, `$lang` |
| `opentranslate_version_deleted` | `$type`, `$id`, `$lang` (empty: all languages) |
| `opentranslate_languages_saved` | `$languages` |

Filters:

| Hook | Changes |
|---|---|
| `opentranslate_post_types`, `opentranslate_taxonomies` | What can be translated |
| `opentranslate_meta_keys` | Custom fields that hold text. `*` matches any characters |
| `opentranslate_source` | Texts of an original that translations are made from |
| `opentranslate_text_attributes` | Block attributes and builder settings that hold text |
| `opentranslate_served_version` | Version given to visitors (`$version, $type, $id, $lang`) |
| `opentranslate_switcher_items` | Languages in the switcher |
| `opentranslate_alternates` | URLs used for `hreflang`, by language code |
| `opentranslate_string_sources`, `opentranslate_scan` | Sources of site texts, and the texts found in one |
| `opentranslate_providers` | Machine translation services |

A machine translation service of your own needs a label and a callback. The callback returns one translation for each text, in the same order, or a `WP_Error`:

```php
add_filter( 'opentranslate_providers', function ( $list ) {
	$list['mine'] = array(
		'label'    => 'My service',
		'fields'   => array( 'key' ),
		'callback' => function ( $texts, $source_locale, $target_locale ) {
			return my_translate( $texts, $source_locale, $target_locale );
		},
	);
	return $list;
} );
```

Credentials can be set in `wp-config.php` in place of the settings screen: `OPENTRANSLATE_DEEPL_KEY`, `OPENTRANSLATE_GOOGLE_KEY`, `OPENTRANSLATE_LIBRE_URL`, `OPENTRANSLATE_LIBRE_KEY`, `OPENTRANSLATE_OPENAI_URL`, `OPENTRANSLATE_OPENAI_KEY` and `OPENTRANSLATE_OPENAI_MODEL`.

## WP-CLI

`wp opentranslate languages | add-language | translate | scan | import`. Run `wp help opentranslate` for the options.

## Contributing

Keep changes small, add a test in `tests/cases` for each behaviour you change, and run the tests and `composer lint` before you open a pull request. Conventions and the map of the code are in [AGENTS.md](AGENTS.md).

License: GPL-2.0-or-later.
