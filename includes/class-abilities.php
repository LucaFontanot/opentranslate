<?php
/**
 * Tools for AI assistants and automations, through the Abilities API of WordPress 6.9.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Abilities. Older versions of WordPress never fire these hooks, so nothing happens there.
 *
 * The descriptions are read by assistants, not by people: they are in English on purpose.
 */
class Abilities {

	const CATEGORY = 'liberonda-translate';

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
	}

	/**
	 * Registers the category.
	 */
	public function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Translations', 'liberonda-translate' ),
				'description' => __( 'Read and write the languages of a page.', 'liberonda-translate' ),
			)
		);
	}

	/**
	 * Registers the abilities.
	 */
	public function register() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$text      = array( 'type' => 'string' );
		$object    = array(
			'id'          => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'ID of the post, page, product, term or other object. It is the same in every language.',
			),
			'object_type' => array(
				'type'        => 'string',
				'pattern'     => '^[a-z0-9_-]{1,20}$',
				'default'     => 'post',
				'description' => '"post" for posts, pages, products and any post type; "term" for categories, tags and any taxonomy. Content of other plugins, such as forms, has a type of its own: liberonda-translate/find-content returns it.',
			),
		);
		$language  = array(
			'type'        => 'string',
			'description' => 'Language code from liberonda-translate/list-languages, for example "it".',
		);
		$abilities = array(
			'list-languages'     => array(
				'label'       => __( 'List languages', 'liberonda-translate' ),
				'description' => 'Lists the languages of this site. One of them is the default: originals are written in it, and every other language is a translation of the original. Call this first.',
				'properties'  => array(),
				'required'    => array(),
				'readonly'    => true,
			),
			'find-content'       => array(
				'label'       => __( 'Find content', 'liberonda-translate' ),
				'description' => 'Finds posts, pages, products, terms or content of other plugins with the state of each translation: missing, pending (new or changed text to translate), draft or done. Give "todo" to list only what still needs work in one language. 30 results for each page.',
				'properties'  => array(
					'name'   => array(
						'type'        => 'string',
						'default'     => 'page',
						'description' => 'Post type or taxonomy, for example page, post, product, category, or a type of another plugin. A wrong name is answered with the list of the right ones.',
					),
					'search' => array(
						'type'        => 'string',
						'description' => 'Part of the original title.',
					),
					'todo'   => array( 'description' => 'Language code. Only what is not translated and published in it.' ) + $language,
					'page'   => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
				'required'    => array(),
				'readonly'    => true,
			),
			'get-content'        => array(
				'label'       => __( 'Read content in a language', 'liberonda-translate' ),
				'description' => 'Reads one object in one language. In the default language it returns the original texts. In another it returns the translation, or null if there is none, and the list of sentences with source and target, where an empty target is not translated yet. Keep source_hash and send it back when saving.',
				'properties'  => $object + array( 'language' => $language ),
				'required'    => array( 'id', 'language' ),
				'readonly'    => true,
			),
			'save-content'       => array(
				'label'       => __( 'Write content in a language', 'liberonda-translate' ),
				'description' => 'Changes one object in one language only. To change a page in all languages: save the original in the default language, then call this once for each other language with the sentences that liberonda-translate/get-content returns as not translated. For translations prefer "sentences": blocks, links and layout are kept. Send "content" only to give a language a different page. Keep inline HTML tags of the source in the target. A new translation is a draft until status is "publish". Left out fields do not change. Content of other plugins takes only "sentences" and "source_hash", has no draft, and its original is changed in its plugin.',
				'properties'  => $object + array(
					'language'    => $language,
					'title'       => $text,
					'content'     => array( 'description' => 'Whole content with its block markup. Not together with sentences.' ) + $text,
					'excerpt'     => $text,
					'slug'        => array( 'description' => 'Last part of the address, translated.' ) + $text,
					'sentences'   => array(
						'type'        => 'array',
						'description' => 'Translations only.',
						'items'       => array(
							'type'                 => 'object',
							'properties'           => array(
								'key'    => array( 'description' => 'Key from liberonda-translate/get-content.' ) + $text,
								'source' => array( 'description' => 'Text of the original, when the key is not known.' ) + $text,
								'target' => array( 'description' => 'Translation.' ) + $text,
							),
							'required'             => array( 'target' ),
							'additionalProperties' => false,
						),
					),
					'meta'        => array(
						'type'                 => 'object',
						'description'          => 'Translations only. Translatable custom fields, such as the description for search engines.',
						'additionalProperties' => $text,
					),
					'status'      => array(
						'type'        => 'string',
						'enum'        => array( 'publish', 'draft' ),
						'description' => 'Translations only. The original keeps its own status.',
					),
					'source_hash' => array( 'description' => 'From liberonda-translate/get-content. Nothing is saved if the original changed since.' ) + $text,
				),
				'required'    => array( 'id', 'language' ),
				'readonly'    => false,
				'idempotent'  => true,
			),
			'machine-translate'  => array(
				'label'       => __( 'Translate automatically', 'liberonda-translate' ),
				'description' => 'Translates what is missing in one language with the service chosen by the site owner, which can cost money. Existing translations are never replaced. If you can translate, use liberonda-translate/save-content instead.',
				'properties'  => $object + array( 'language' => $language ),
				'required'    => array( 'id', 'language' ),
				'readonly'    => false,
				'idempotent'  => true,
				'open_world'  => true,
				'permission'  => 'can_spend',
			),
			'delete-translation' => array(
				'label'       => __( 'Delete a translation', 'liberonda-translate' ),
				'description' => 'Deletes one translation and its history for good. The original stays. To hide a translation, save it with status "draft" instead.',
				'properties'  => $object + array( 'language' => $language ),
				'required'    => array( 'id', 'language' ),
				'readonly'    => false,
				'destructive' => true,
			),
		);
		foreach ( $abilities as $name => $ability ) {
			$method = str_replace( '-', '_', $name );
			$schema = array(
				'type'                 => 'object',
				'properties'           => $ability['properties'],
				'required'             => $ability['required'],
				'additionalProperties' => false,
			);
			if ( ! $ability['required'] ) {
				unset( $schema['required'] );
				$schema['default'] = array();
			}
			wp_register_ability(
				'liberonda-translate/' . $name,
				array(
					'label'               => $ability['label'],
					'description'         => $ability['description'],
					'category'            => self::CATEGORY,
					'input_schema'        => $schema,
					'output_schema'       => array( 'type' => 'object' ),
					'permission_callback' => array( $this, $ability['permission'] ?? ( isset( $ability['properties']['id'] ) ? 'can_use' : 'can_list' ) ),
					'execute_callback'    => array( $this, $method ),
					'meta'                => array(
						'show_in_rest' => true,
						// Offered to assistants by the MCP Adapter plugin, to users who are signed in.
						'mcp'          => array( 'public' => true ),
						'annotations'  => array(
							'readonly'    => $ability['readonly'],
							'destructive' => ! empty( $ability['destructive'] ),
							'idempotent'  => $ability['readonly'] || ! empty( $ability['idempotent'] ),
							'open_world'  => ! empty( $ability['open_world'] ),
						),
					),
				)
			);
		}
	}

	/**
	 * People who work on content.
	 *
	 * @return bool
	 */
	public function can_list() {
		return current_user_can( 'liberonda_translate_translate' ) || current_user_can( 'edit_posts' );
	}

	/**
	 * Permission on the object.
	 *
	 * @param mixed $input Input.
	 * @return bool
	 */
	public function can_use( $input = null ) {
		return is_array( $input ) && ! empty( $input['id'] ) && Plugin::can_translate( self::type( $input ), (int) $input['id'] );
	}

	/**
	 * Permission to use a service that can cost money.
	 *
	 * @param mixed $input Input.
	 * @return bool
	 */
	public function can_spend( $input = null ) {
		return current_user_can( 'liberonda_translate_translate' ) && $this->can_use( $input );
	}

	/**
	 * Object type of an input.
	 *
	 * @param array $input Input.
	 * @return string
	 */
	private static function type( array $input ) {
		return is_string( $input['object_type'] ?? null ) ? $input['object_type'] : 'post';
	}

	/**
	 * Languages.
	 *
	 * @return array
	 */
	public function list_languages() {
		return array( 'languages' => array_values( API::get_languages() ) );
	}

	/**
	 * Content with the state of its translations.
	 *
	 * @param mixed $input Input.
	 * @return array|\WP_Error
	 */
	public function find_content( $input = null ) {
		$input   = (array) $input;
		$name    = $input['name'] ?? 'page';
		$todo    = $input['todo'] ?? '';
		$is_term = in_array( $name, Plugin::taxonomies(), true );
		if ( ! $is_term && ! in_array( $name, Plugin::post_types(), true ) ) {
			$sources = Plugin::get( 'sources' );
			if ( $sources->is_source( $name ) && ( '' === $todo || Plugin::languages()->get( $todo ) ) ) {
				return $this->find_items( $name, $todo, (string) ( $input['search'] ?? '' ), max( 1, (int) ( $input['page'] ?? 1 ) ) );
			}
			if ( ! $sources->is_source( $name ) ) {
				return new \WP_Error( 'liberonda_translate_invalid', 'This cannot be translated: ' . $name . '. Use one of: ' . implode( ', ', array_merge( Plugin::post_types(), Plugin::taxonomies(), array_keys( $sources->all() ) ) ) );
			}
		}
		if ( '' !== $todo && ! isset( Plugin::languages()->secondary()[ $todo ] ) ) {
			return new \WP_Error( 'liberonda_translate_language', __( 'This is not one of the languages to translate into.', 'liberonda-translate' ) );
		}
		$type  = $is_term ? 'term' : 'post';
		$admin = new Admin();
		$found = $admin->{ $is_term ? 'find_terms' : 'find_posts' }( $name, $todo, (string) ( $input['search'] ?? '' ), max( 1, (int) ( $input['page'] ?? 1 ) ) );
		$admin->prime( $type, wp_list_pluck( $found['items'], 'id' ) );
		$items = array();
		foreach ( $found['items'] as $item ) {
			if ( Plugin::can_translate( $type, (int) $item->id ) ) {
				$items[] = array(
					'id'           => (int) $item->id,
					'object_type'  => $type,
					'title'        => $item->title,
					'status'       => $item->status,
					'translations' => (object) API::get_status( $item->id, $type ),
				);
			}
		}
		return array(
			'items' => $items,
			'total' => $found['total'],
			'pages' => (int) ceil( $found['total'] / 30 ),
		);
	}

	/**
	 * Content of another plugin with the state of its translations.
	 *
	 * @param string $key    Source.
	 * @param string $todo   Language code or empty.
	 * @param string $search Search.
	 * @param int    $page   Page.
	 * @return array|\WP_Error
	 */
	private function find_items( $key, $todo, $search, $page ) {
		$found = Plugin::get( 'sources' )->find( $key, $todo, $search, $page );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$items = array();
		foreach ( $found['items'] as $item ) {
			$items[] = array(
				'id'           => $item['id'],
				'object_type'  => $key,
				'title'        => $item['title'],
				'language'     => $item['language'],
				'translations' => (object) API::item_status( $item ),
			);
		}
		$answer = array(
			'items'   => $items,
			'total'   => $found['total'],
			'pages'   => (int) ceil( $found['total'] / Sources::PER_PAGE ),
			'partial' => $found['partial'],
		);
		if ( $found['partial'] ) {
			$answer['note'] = 'Only the first ' . Sources::LIMIT . ' items were checked, so more can be left to do. Use search, or leave out todo and go through all pages.';
		}
		return $answer;
	}

	/**
	 * One object in one language.
	 *
	 * @param array $input Input.
	 * @return array|\WP_Error
	 */
	public function get_content( $input ) {
		$type     = self::type( $input );
		$id       = (int) $input['id'];
		$lang     = $input['language'];
		$original = API::get_original( $id, $type );
		if ( ! $original ) {
			return new \WP_Error( 'liberonda_translate_missing', __( 'The original could not be found.', 'liberonda-translate' ) );
		}
		if ( ( $original['language'] ?? API::get_default_language() ) === $lang ) {
			foreach ( array_intersect( array( 'meta', 'texts' ), array_keys( $original ) ) as $field ) {
				$original[ $field ] = (object) $original[ $field ];
			}
			return array(
				'language'     => $lang,
				'url'          => API::get_url( $id, $lang, $type ),
				'source_hash'  => $original['source_hash'],
				'original'     => $original,
				'translations' => (object) API::get_status( $id, $type ),
			);
		}
		$sentences = API::get_sentences( $id, $lang, $type );
		if ( is_wp_error( $sentences ) ) {
			return $sentences;
		}
		return array(
			'language'    => $lang,
			'source_hash' => $original['source_hash'],
			'translation' => self::plain( API::get_translation( $id, $lang, $type ) ),
			'sentences'   => $sentences,
		);
	}

	/**
	 * Writes one object in one language.
	 *
	 * @param array $input Input.
	 * @return array|\WP_Error
	 */
	public function save_content( $input ) {
		$type   = self::type( $input );
		$id     = (int) $input['id'];
		$lang   = $input['language'];
		$fields = array_diff_key( $input, array_flip( array( 'id', 'object_type', 'language' ) ) );
		if ( ! array_diff_key( $fields, array( 'source_hash' => 1 ) ) ) {
			return new \WP_Error( 'liberonda_translate_invalid', 'Nothing to save: send at least one field.' );
		}
		if ( Plugin::get( 'sources' )->is_source( $type ) ) {
			if ( Plugin::get( 'sources' )->language( $type, $id ) === $lang ) {
				return new \WP_Error( 'liberonda_translate_unsupported', 'This is the language of the original. Change it in the plugin it belongs to.' );
			}
		} elseif ( API::get_default_language() === $lang ) {
			return $this->save_original( $type, $id, $fields );
		}
		$saved = API::save_translation( $id, $lang, $fields + array( 'machine' => true ), $type );
		return is_wp_error( $saved ) ? $saved : self::plain( $saved );
	}

	/**
	 * Writes the original, as the functions of WordPress do.
	 *
	 * @param string $type   Object type.
	 * @param int    $id     Object ID.
	 * @param array  $fields Fields.
	 * @return array|\WP_Error
	 */
	private function save_original( $type, $id, array $fields ) {
		// Translators can work on a page without being allowed to change its original.
		if ( ! current_user_can( 'post' === $type ? 'edit_post' : 'edit_term', $id ) ) {
			return new \WP_Error( 'liberonda_translate_forbidden', 'You are not allowed to change the original.' );
		}
		$wrong = array_intersect( array_keys( $fields ), array( 'sentences', 'meta', 'status' ) );
		if ( $wrong || ( 'term' === $type && isset( $fields['excerpt'] ) ) ) {
			return new \WP_Error( 'liberonda_translate_invalid', 'Not available in the default language: ' . implode( ', ', $wrong ? $wrong : array( 'excerpt' ) ) );
		}
		$original = API::get_original( $id, $type );
		if ( ! empty( $fields['source_hash'] ) && $original['source_hash'] !== $fields['source_hash'] ) {
			return new \WP_Error( 'liberonda_translate_conflict', __( 'The original has changed since it was read. Read it again. Nothing was saved.', 'liberonda-translate' ) );
		}
		if ( isset( $fields['content'] ) && Linked::has_builder( $type, $id ) ) {
			return new \WP_Error( 'liberonda_translate_builder', 'This page is made with a page builder. Change its original there.' );
		}
		$names = 'post' === $type
			? array(
				'title'   => 'post_title',
				'content' => 'post_content',
				'excerpt' => 'post_excerpt',
				'slug'    => 'post_name',
			)
			: array(
				'title'   => 'name',
				'content' => 'description',
				'slug'    => 'slug',
			);
		$data  = array();
		foreach ( $names as $field => $name ) {
			if ( isset( $fields[ $field ] ) ) {
				$data[ $name ] = wp_slash( $fields[ $field ] );
			}
		}
		$saved = 'post' === $type ? wp_update_post( array( 'ID' => $id ) + $data, true ) : wp_update_term( $id, get_term( $id )->taxonomy, $data );
		return is_wp_error( $saved ) ? $saved : $this->get_content(
			array(
				'id'          => $id,
				'object_type' => $type,
				'language'    => API::get_default_language(),
			)
		);
	}

	/**
	 * Machine translation.
	 *
	 * @param array $input Input.
	 * @return array|\WP_Error
	 */
	public function machine_translate( $input ) {
		$done = API::machine_translate( (int) $input['id'], $input['language'], self::type( $input ) );
		return is_wp_error( $done ) ? $done : self::plain( $done );
	}

	/**
	 * Deletes a translation.
	 *
	 * @param array $input Input.
	 * @return array|\WP_Error
	 */
	public function delete_translation( $input ) {
		$done = API::delete_translation( (int) $input['id'], $input['language'], self::type( $input ) );
		return is_wp_error( $done ) ? $done : array( 'deleted' => true );
	}

	/**
	 * A translation whose lists by key stay an object in JSON, even when they are empty.
	 *
	 * @param array|null $translation Translation.
	 * @return array|null
	 */
	private static function plain( $translation ) {
		foreach ( array_intersect( array( 'meta', 'texts' ), array_keys( (array) $translation ) ) as $field ) {
			$translation[ $field ] = (object) $translation[ $field ];
		}
		return $translation;
	}
}
