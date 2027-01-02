# Liberonda Translate for developers

How other plugins, themes, headless sites and assistants read and write translations. What the plugin does for people who use it is in the [README](../README.md).

## PHP class

`Liberonda\Translate\API` is the class other code should use. Its methods are static and stay compatible between versions; everything else in the namespace can change. It is ready from the action `liberonda_translate_loaded`, so check that it exists and call it from `init` on:

```php
use Liberonda\Translate\API;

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
| `register_source( $key, $args )` | Makes the objects of a plugin translatable. See below |
| `translate_texts( $lang, $texts, $from = '' )` | Translates any texts with the memory and the configured service. Same keys in the answer; what could not be translated is missing. The error `liberonda_translate_busy` means that nothing was sent or paid: try again shortly |
| `find_translations( $lang, $texts, $from = '' )` | Looks in the memory only. Same keys, for the texts it knows: `text`, and `machine` (not reviewed by a person) |
| `remember( $lang, $pairs, $from = '', $machine = false )` | Teaches the memory a list of `source` and `target`. `false` if nothing was stored |

The last three work between any two languages of the site. `$from` is the language of the texts, and the default language when it is empty. Pairs of different languages never mix. `translate_texts()` and `find_translations()` only return translations with the same tags, attributes and placeholders as the text. Automatic ones also have the same registered shortcodes, attributes included. `translate_texts()` and `remember()` need the capability `liberonda_translate_translate`.

`$type` is `post` (the default, for every post type), `term`, or the key of a source. The original is the post itself: change it with `wp_update_post()`, which always writes the default language, whatever the current one is. Linked translations follow it at once, and new sentences wait to be translated. Methods that write check the current user. Methods that read do not, like `get_post()`. All fields are described in [class-api.php](../includes/class-api.php).

## Content of your plugin

A plugin that keeps texts outside of posts and terms, such as forms or tables, can register them as a source. They then appear in **Translations** with their state, search and pages, and open sentence by sentence, with machine translation and the memory. The texts stay in your plugin: Liberonda Translate asks for them and hands the translations over.

```php
add_action( 'liberonda_translate_register_sources', function () {
	Liberonda\Translate\API::register_source( 'my-tables', array(
		'label'    => __( 'Tables', 'my-plugin' ),
		'singular' => __( 'Table', 'my-plugin' ),
		'items'    => 'my_items',    // ( array $query ): array{ items, total }
		'texts'    => 'my_texts',    // ( int $id ): array of path => { text, label, html }
		'language' => 'my_language', // ( int $id ): string
		'get'      => 'my_get',      // ( int $id, string $lang ): array of path => { text, pending }
		'save'     => 'my_save',     // ( int $id, string $lang, array $texts, array $sources ): true|WP_Error
		'can'      => 'my_can',      // ( int $id ): bool
	) );
} );
```

The action fires once, when somebody needs the sources: in the admin screens, in REST requests and in the tools for assistants, always after `init`. Visits never fire it. The key has 1 to 20 characters among `a-z`, `0-9`, `_` and `-`, and is not `post`, `term` or the name of a post type or taxonomy. Languages are codes of the site, such as `it`, not locales.

| Callback | Notes |
|---|---|
| `items` | `$query` has `search`, `page`, `per_page` (up to 100) and `ids`, which asks for these objects only when it is not empty. An item has `id`, `title`, `edit_url`, `language` (code of its original) and `status`, by language code: `missing` (nothing is translated), `pending` (something is left, or its original changed), `draft` (complete, but not visible yet) or `done`. Without `language`, the callback `language` is called for each item. Return only what the current user may see, and do not query for each item |
| `texts` | Originals in order. The path is yours, and identifies the text. `label` tells people where the text stands |
| `language` | Any language of the site. If it is another one, the texts can only be translated by hand |
| `get` | `pending` is true when the original changed after the translation. Return the old translation all the same |
| `save` | Both arrays are by path. `$sources` has the originals that were translated, exactly as `texts` returned them: compare them with yours, and return a `WP_Error` if one is different by now. An empty text removes a translation. Paths that are not there stay as they are. An error means that nothing was saved. To refuse single texts, put `paths` in its data (path => reason): each reason is shown next to its text, what the person typed stays there, and `save` is called again with the others |
| `can` | Asked on every request, for the current user. Only `true` counts. `liberonda_translate_translate` is not enough to change your objects, and is not required either, except for machine translation. `as_system()` skips it, but not the checks in your `save` |

Set `'live' => false` if visitors do not see at once what `save` stores, because it waits in a draft. Without it, automatic translations are not saved on their own: they wait as suggestions, unless the settings say to publish them.

Texts are not trusted in either direction. Plain texts lose their tags, HTML ones go through `wp_kses_post()`, whoever wrote them. In a plain text, everything that looks like a tag is lost, also in originals: "Write to <info@example.com> now" becomes "Write to  now". A translation of which nothing is left is refused, and the stored one stays. So is a translated HTML text that loads something its original does not load, such as another image. New links are not refused, because nothing is loaded until somebody follows them: compare them in `save` if they matter to you. If you run shortcodes or your own tags on the texts, refuse in `save` those that the original does not have. Escape them on output as always. A callback that throws or answers with nonsense is an error of that object: the rest of the screen works, and the reason goes to the debug log.

The overview shows only what `can` allows, and counts only that. It looks at the first 500 items of a source; people find the others with the search.

With a source, these methods differ:

| Method | With the key of a source |
|---|---|
| `get_original()` | `title`, `language`, `texts` (by path) and `source_hash` |
| `get_translation()` | `id`, `type`, `lang`, `texts` (by path, only the translated ones), `pending` (number of texts left) and `source_hash`. `null` when nothing is translated |
| `get_status()` | Every language but the one of the object, with `state` only |
| `get_sentences()` | `key` is the path. Also `label` and `html` |
| `save_translation()` | Takes `sentences`, `machine` and `source_hash`. Each sentence needs its `source`, exactly as `get_sentences()` gives it, unless `source_hash` is there. A text whose original changed is not saved, and comes back in `rejected`; one that is refused comes back in `refused` (path => reason). If all are refused, the answer is the error `liberonda_translate_refused`, with `paths` in its data |
| `machine_translate()` | The same as `get_translation()`, with `warning` |
| `get_url()`, `delete_translation()` | An empty text, and the error `liberonda_translate_unsupported` |

## REST API

| Request | Effect |
|---|---|
| `GET /wp/v2/pages/5?lang=it` | Reads the translation. For headless sites |
| `POST /wp/v2/pages/5?lang=it` | Writes title, content, excerpt, slug, translatable meta and status of the translation. A new one is a draft until `status` is `publish` |
| `GET`, `POST`, `DELETE /liberonda-translate/v1/post/5/it` | Sentence by sentence. `term` in place of `post` for categories and tags. `GET` and `POST` also work with the key of a source |

Markup is filtered when a translation is saved, by what the person who writes it may publish: without `unfiltered_html`, and always inside `as_system()`, it goes through `wp_kses_post()`, also in custom fields and in the JSON they hold.

Fields that languages share, such as the author, the date and the categories, belong to the original in both cases. With `?lang=`, requests that would change the original by mistake are refused: creating or deleting content, terms, WooCommerce products and batches.

## AI assistants (MCP)

On WordPress 6.9 and later the plugin registers these [abilities](https://developer.wordpress.org/apis/abilities-api/): `liberonda-translate/list-languages`, `find-content`, `get-content`, `save-content`, `machine-translate` and `delete-translation`. With the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin active, an assistant connected to the site finds them on its own. It works with the permissions of the user it signs in with, so a user with the role Translator can translate and cannot change originals. The tools also reach the sources of other plugins: `find-content` takes their key as `name`, the others as `object_type`.

One call changes one language. To change a page everywhere, the assistant saves the original and then each translation. Sentences written this way are marked as not reviewed by a person. Servers that are not based on abilities only see the original, unless they use the REST requests above.

To withhold a tool, filter its arguments:

```php
add_filter( 'wp_register_ability_args', function ( $args, $name ) {
	if ( 'liberonda-translate/delete-translation' === $name ) {
		$args['meta']['mcp']['public'] = false;
	}
	return $args;
}, 10, 2 );
```

## Template functions

| Function | Returns |
|---|---|
| `liberonda_translate_current_language()` | Code of the language being served, for example `it` |
| `liberonda_translate_get_languages()` | Languages shown to visitors, by code, with `name`, `locale`, `tag`, `flag`, `rtl`, `url`, `current` and `translated` |
| `liberonda_translate_switcher( $args )` | Prints the switcher. Same options as the shortcode |
| `liberonda_translate_get_permalink( $post, $lang )` | Permalink of a post in a language |

Call them after `plugins_loaded`.

## Hooks

Actions:

| Hook | Arguments |
|---|---|
| `liberonda_translate_loaded` | none. Every module is ready |
| `liberonda_translate_register_sources` | none. Call `API::register_source()` here |
| `liberonda_translate_version_saved` | `$type` (`post` or `term`), `$id`, `$lang` |
| `liberonda_translate_version_deleted` | `$type`, `$id`, `$lang` (empty: all languages) |
| `liberonda_translate_languages_saved` | `$languages` |

Filters:

| Hook | Changes |
|---|---|
| `liberonda_translate_post_types`, `liberonda_translate_taxonomies` | What can be translated |
| `liberonda_translate_meta_keys` | Custom fields that hold text. `*` matches any characters |
| `liberonda_translate_source` | Texts of an original that translations are made from |
| `liberonda_translate_text_attributes` | Block attributes and builder settings that hold text |
| `liberonda_translate_served_version` | Version given to visitors (`$version, $type, $id, $lang`) |
| `liberonda_translate_switcher_items` | Languages in the switcher |
| `liberonda_translate_alternates` | URLs used for `hreflang`, by language code |
| `liberonda_translate_string_sources`, `liberonda_translate_scan` | Sources of site texts, and the texts found in one |
| `liberonda_translate_providers` | Machine translation services |

A machine translation service of your own needs a label and a callback. The callback returns one translation for each text, in the same order, or a `WP_Error`:

```php
add_filter( 'liberonda_translate_providers', function ( $list ) {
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

Credentials can be set in `wp-config.php` in place of the settings screen: `LIBERONDA_TRANSLATE_DEEPL_KEY`, `LIBERONDA_TRANSLATE_GOOGLE_KEY`, `LIBERONDA_TRANSLATE_LIBRE_URL`, `LIBERONDA_TRANSLATE_LIBRE_KEY`, `LIBERONDA_TRANSLATE_OPENAI_URL`, `LIBERONDA_TRANSLATE_OPENAI_KEY` and `LIBERONDA_TRANSLATE_OPENAI_MODEL`.

## WP-CLI

`wp liberonda-translate languages | add-language | translate | scan | import`. Run `wp help liberonda-translate` for the options.
