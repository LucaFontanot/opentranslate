<?php
/**
 * REST endpoints used by the admin screens.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Rest_Api.
 */
class Rest_Api {

	const NS = 'liberonda-translate/v1';

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Registers routes.
	 */
	public function register() {
		$object = '/(?P<type>post|term)/(?P<id>\d+)/(?P<lang>[a-z0-9-]+)';
		$source = '/(?P<type>(?!(?:post|term)/)[a-z0-9_-]{1,20})/(?P<id>\d+)';
		$other  = $source . '/(?P<lang>[a-z0-9-]+)';
		$can    = array( $this, 'can_translate' );
		$admin  = static function () {
			return current_user_can( 'manage_options' );
		};
		$texts  = static function () {
			return current_user_can( 'liberonda_translate_translate' );
		};
		$routes = array(
			array( 'GET', '/(?P<type>post|term)/(?P<id>\d+)', 'tabs', array( $this, 'can_open' ) ),
			array( 'GET', $object, 'view', $can ),
			array( 'POST', $object, 'save', $can ),
			array( 'DELETE', $object, 'delete', $can ),
			array( 'POST', $object . '/status', 'status', $can ),
			array( 'POST', $object . '/machine', 'machine', array( $this, 'can_spend' ) ),
			array( 'GET', $object . '/history', 'history', $can ),
			array( 'POST', $object . '/restore', 'restore', $can ),
			// Content of other plugins. They keep the texts, so there is nothing else to do here.
			array( 'GET', $source, 'tabs', array( $this, 'can_open' ) ),
			array( 'GET', $other, 'view', $can ),
			array( 'POST', $other, 'save', $can ),
			array( 'POST', $other . '/machine', 'machine', array( $this, 'can_spend' ) ),
			array( 'GET', '/strings', 'strings', $texts ),
			array( 'POST', '/strings', 'save_strings', $texts ),
			array( 'POST', '/strings/machine', 'machine_strings', $texts ),
			array( 'POST', '/strings/scan', 'scan', $admin ),
			array( 'POST', '/languages', 'save_languages', $admin ),
			array( 'POST', '/settings', 'save_settings', $admin ),
			array( 'POST', '/import', 'import', $admin ),
		);
		foreach ( $routes as $route ) {
			register_rest_route(
				self::NS,
				$route[1],
				array(
					'methods'             => $route[0],
					'callback'            => array( $this, $route[2] ),
					'permission_callback' => $route[3],
				)
			);
		}
	}

	/**
	 * Permission on the specific object.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function can_translate( $request ) {
		return self::is_plain( $request ) && Plugin::can_translate( $request['type'], (int) $request['id'] ) && isset( self::targets( $request['type'], (int) $request['id'] )[ $request['lang'] ] );
	}

	/**
	 * Keeps "refused" an object in JSON: paths can be numbers.
	 *
	 * @param array|\WP_Error $view Result of a source.
	 * @return array|\WP_Error
	 */
	private static function for_json( $view ) {
		if ( is_array( $view ) && isset( $view['refused'] ) ) {
			$view['refused'] = (object) $view['refused'];
		}
		return $view;
	}

	/**
	 * Languages an object can be translated into.
	 *
	 * @param string $type Object type, or key of a source.
	 * @param int    $id   Object ID.
	 * @return array[] Keyed by code.
	 */
	private static function targets( $type, $id ) {
		return Plugin::get( 'sources' )->is_source( $type ) ? Plugin::get( 'sources' )->targets( $type, $id ) : Plugin::languages()->secondary();
	}

	/**
	 * Permission to see the languages of an object.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function can_open( $request ) {
		return self::is_plain( $request ) && Plugin::can_translate( $request['type'], (int) $request['id'] );
	}

	/**
	 * Permission to use a service that can cost money.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function can_spend( $request ) {
		return current_user_can( 'liberonda_translate_translate' ) && $this->can_translate( $request );
	}

	/**
	 * Whether the object is the one in the address. Values in the query or the body would win over it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function is_plain( $request ) {
		foreach ( $request->get_url_params() as $key => $value ) {
			if ( ! is_scalar( $request[ $key ] ) || (string) $request[ $key ] !== (string) $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Languages of an object with their state.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array[]
	 */
	public function tabs( $r ) {
		return ( new Admin() )->tabs( $r['type'], (int) $r['id'] );
	}

	/**
	 * Keeps the work of people who may not publish as a draft.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param array  $data Fields being saved.
	 * @return array
	 */
	private function limit_status( $type, $id, array $data ) {
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! API::is_system() && ! Plugin::can_publish( $type, $id ) ) {
			$data['status'] = 'draft';
		}
		return $data;
	}

	/**
	 * Segments view.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public function view( $r ) {
		$is_source = Plugin::get( 'sources' )->is_source( $r['type'] );
		return Plugin::get( $is_source ? 'sources' : 'linked' )->view( $r['type'], (int) $r['id'], $r['lang'] );
	}

	/**
	 * Saves the Segments view.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public function save( $r ) {
		$sources = Plugin::get( 'sources' );
		if ( $sources->is_source( $r['type'] ) ) {
			return self::for_json( $sources->save( $r['type'], (int) $r['id'], $r['lang'], (array) $r['rows'] ) );
		}
		return Plugin::get( 'linked' )->save( $r['type'], (int) $r['id'], $r['lang'], $this->limit_status( $r['type'], (int) $r['id'], (array) $r->get_json_params() ) );
	}

	/**
	 * Deletes a version.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public function delete( $r ) {
		Plugin::versions()->delete( $r['type'], (int) $r['id'], $r['lang'] );
		return array( 'deleted' => true );
	}

	/**
	 * Changes the status of a version.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public function status( $r ) {
		$saved = Plugin::versions()->save( $r['type'], (int) $r['id'], $r['lang'], $this->limit_status( $r['type'], (int) $r['id'], array( 'status' => (string) $r['status'] ) ) );
		return is_wp_error( $saved ) ? $saved : array(
			'status' => $saved->status,
			'mode'   => $saved->mode,
		);
	}

	/**
	 * Machine translation of the missing rows of an object.
	 *
	 * @param \WP_REST_Request $r Request. "save" stores the result with the configured status.
	 * @return array|\WP_Error
	 */
	public function machine( $r ) {
		return $this->machine_object( $r['type'], (int) $r['id'], $r['lang'], (bool) $r['save'] );
	}

	/**
	 * Translates what is missing in an object. Existing translations are never replaced.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $lang Language code.
	 * @param bool   $save Whether to store the result.
	 * @return array|\WP_Error
	 */
	public function machine_object( $type, $id, $lang, $save ) {
		if ( Plugin::get( 'sources' )->is_source( $type ) ) {
			return Plugin::get( 'sources' )->machine( $type, $id, $lang, $save );
		}
		$linked = Plugin::get( 'linked' );
		$view   = $linked->view( $type, $id, $lang );
		if ( is_wp_error( $view ) ) {
			return $view;
		}
		$texts = array();
		foreach ( $view['rows'] as $row ) {
			if ( '' === $row['target'] ) {
				$texts[ $row['key'] ] = $row['source'];
			}
		}
		$machine        = Plugin::get( 'machine' );
		$machine->error = null;
		$done           = $texts ? $machine->translate( $lang, $texts ) : array();
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		if ( ! $save ) {
			return array(
				'translations' => (object) $done,
				'warning'      => $machine->error ? $machine->error->get_error_message() : '',
			);
		}
		if ( 'publish' === $view['status'] && 'publish' !== Plugin::setting( 'machine_status' ) ) {
			// Visitors would see it before anyone has read it. The memory offers it in the Segments view.
			return $view + array(
				'held'    => count( $done ),
				'warning' => $done ? __( 'Pages that visitors already see were not changed. The automatic texts wait there as suggestions, sentence by sentence.', 'liberonda-translate' ) : ( $machine->error ? $machine->error->get_error_message() : '' ),
			);
		}
		$data = array( 'rows' => array() );
		foreach ( $done as $key => $text ) {
			$data['rows'][] = array(
				'key'     => $key,
				'target'  => $text,
				'machine' => true,
			);
		}
		if ( ! $view['exists'] ) {
			// Half a page is never published on its own.
			$data['status'] = $machine->error ? 'draft' : Plugin::setting( 'machine_status' );
		}
		if ( '' === $view['slug']['target'] && ! empty( $done['title'] ) && '' !== $view['slug']['source'] ) {
			$data['slug'] = sanitize_title( $done['title'] );
		}
		$saved = $linked->save( $type, $id, $lang, $this->limit_status( $type, $id, $data ) );
		return is_wp_error( $saved ) || ! $machine->error ? $saved : $saved + array( 'warning' => $machine->error->get_error_message() );
	}

	/**
	 * Earlier versions.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public function history( $r ) {
		return array_map(
			static function ( $item ) {
				return array(
					'id'      => $item['id'],
					'date'    => $item['date'],
					'author'  => $item['author'],
					'title'   => $item['data']['title'] ?? '',
					'preview' => wp_trim_words( wp_strip_all_tags( $item['data']['content'] ?? '' ), 30 ),
				);
			},
			Plugin::versions()->history( $r['type'], (int) $r['id'], $r['lang'] )
		);
	}

	/**
	 * Restores an earlier version.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public function restore( $r ) {
		foreach ( Plugin::versions()->history( $r['type'], (int) $r['id'], $r['lang'] ) as $item ) {
			if ( $item['id'] === (int) $r['version'] ) {
				unset( $item['data']['status'] );
				return Plugin::get( 'linked' )->restore( $r['type'], (int) $r['id'], $r['lang'], $this->limit_status( $r['type'], (int) $r['id'], $item['data'] ) );
			}
		}
		return new \WP_Error( 'liberonda_translate_missing', __( 'This version no longer exists.', 'liberonda-translate' ), array( 'status' => 404 ) );
	}

	/**
	 * Lists strings.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public function strings( $r ) {
		return Plugin::get( 'strings' )->query(
			array(
				'lang'    => (string) $r['lang'],
				'search'  => (string) $r['search'],
				'domain'  => (string) $r['domain'],
				'missing' => (bool) $r['missing'],
				'page'    => (int) $r['page'],
			)
		);
	}

	/**
	 * Saves string translations.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public function save_strings( $r ) {
		$saved    = array();
		$rejected = array();
		foreach ( (array) $r['items'] as $item ) {
			$id = (int) ( $item['id'] ?? 0 );
			if ( Plugin::get( 'strings' )->translate( $id, (string) $r['lang'], (string) ( $item['translation'] ?? '' ) ) ) {
				$saved[] = $id;
			} else {
				$rejected[] = $id;
			}
		}
		return array(
			'saved'    => $saved,
			'rejected' => $rejected,
		);
	}

	/**
	 * Suggests string translations.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public function machine_strings( $r ) {
		$texts = array_filter( array_map( 'strval', array_slice( (array) $r['texts'], 0, 100, true ) ) );
		$done  = Plugin::get( 'machine' )->translate( (string) $r['lang'], $texts );
		return is_wp_error( $done ) ? $done : array(
			'translations' => (object) $done,
			'warning'      => Plugin::get( 'machine' )->error ? Plugin::get( 'machine' )->error->get_error_message() : '',
		);
	}

	/**
	 * Scans a source.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public function scan( $r ) {
		$added = Plugin::get( 'strings' )->scan( (string) $r['source'] );
		return is_wp_error( $added ) ? $added : array( 'added' => $added );
	}

	/**
	 * Saves the language list.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public function save_languages( $r ) {
		$languages = Plugin::languages();
		$before    = $languages->default_code();
		$rows      = (array) $r['languages'];
		$known     = array_keys( $languages->all() );
		$versions  = $this->count_versions();
		if ( $versions && $before && Languages::sanitize_code( $rows[0]['code'] ?? '' ) !== $before ) {
			return new \WP_Error( 'liberonda_translate_default', __( 'The default language cannot change while translations exist: your original pages are written in it.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		$saved = $languages->save( $rows );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$notes = array();
		if ( 'prefix' === Plugin::setting( 'url_mode' ) ) {
			foreach ( array_diff( array_keys( $languages->all() ), $known ) as $code ) {
				if ( $code !== $languages->default_code() && get_page_by_path( $code ) ) {
					/* translators: %s: language code. */
					$notes[] = sprintf( __( 'A page of the site already uses the address /%s/. It is hidden by the new language: change the address of that page.', 'liberonda-translate' ), $code );
				}
			}
		}
		// WordPress.org is contacted only when the person asked for it on the screen.
		if ( ! empty( $r['packs'] ) && current_user_can( 'install_languages' ) ) {
			foreach ( $languages->install_packs() as $name ) {
				/* translators: %s: language name. */
				$notes[] = sprintf( __( 'WordPress has no language pack for %s, or it could not be downloaded.', 'liberonda-translate' ), $name );
			}
		}
		return array(
			'languages' => array_values( $languages->all() ),
			'notes'     => $notes,
		);
	}

	/**
	 * Number of stored versions.
	 *
	 * @return int
	 */
	private function count_versions() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Install::table( 'versions' ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Saves settings.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public function save_settings( $r ) {
		$in       = (array) $r->get_json_params();
		$settings = wp_parse_args( (array) get_option( 'liberonda_translate_settings', array() ), Plugin::defaults() );
		$choices  = array(
			'url_mode'         => array( 'prefix', 'domain' ),
			'untranslated'     => array( 'original', 'default' ),
			'machine_status'   => array( 'draft', 'publish' ),
			'machine_provider' => array_merge( array( '' ), array_keys( Plugin::get( 'machine' )->providers() ) ),
		);
		foreach ( Plugin::defaults() as $key => $default ) {
			if ( ! array_key_exists( $key, $in ) ) {
				continue;
			}
			if ( isset( $choices[ $key ] ) ) {
				$settings[ $key ] = in_array( $in[ $key ], $choices[ $key ], true ) ? $in[ $key ] : $default;
			} elseif ( is_bool( $default ) ) {
				$settings[ $key ] = (bool) $in[ $key ];
			} elseif ( is_array( $default ) ) {
				$settings[ $key ] = array_values( array_filter( array_map( 'sanitize_key', (array) $in[ $key ] ) ) );
			} else {
				$settings[ $key ] = sanitize_textarea_field( (string) $in[ $key ] );
			}
		}
		update_option( 'liberonda_translate_settings', $settings );

		if ( isset( $in['credentials'] ) && is_array( $in['credentials'] ) ) {
			$all = (array) get_option( 'liberonda_translate_credentials', array() );
			foreach ( Plugin::get( 'machine' )->providers() as $name => $provider ) {
				foreach ( $provider['fields'] as $field ) {
					$value = $in['credentials'][ $name ][ $field ] ?? null;
					// A masked key means "unchanged".
					if ( is_string( $value ) && false === strpos( $value, '•' ) ) {
						$all[ $name ][ $field ] = 'url' === $field ? esc_url_raw( trim( $value ) ) : sanitize_text_field( $value );
					}
				}
			}
			update_option( 'liberonda_translate_credentials', $all, false );
		}
		return array( 'saved' => true );
	}

	/**
	 * Imports from another plugin, one step at a time.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public function import( $r ) {
		return Importer::run( sanitize_key( (string) $r['source'] ), (int) $r['offset'], (bool) $r['dry_run'] );
	}
}
