<?php
/**
 * WP-CLI commands.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Manages languages and translations.
 */
class Cli {

	/**
	 * Lists languages.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function languages( $args, $assoc ) {
		$rows = array();
		foreach ( Plugin::languages()->all() as $language ) {
			$rows[] = array( 'live' => $language['live'] ? 'yes' : 'no' ) + $language;
		}
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'code', 'locale', 'name', 'live' ) );
	}

	/**
	 * Adds a language.
	 *
	 * ## OPTIONS
	 *
	 * <locale>
	 * : WordPress locale, for example it_IT.
	 *
	 * [--code=<code>]
	 * : Code used in URLs.
	 *
	 * [--hidden]
	 * : Do not show the language to visitors yet.
	 *
	 * @subcommand add-language
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function add_language( $args, $assoc ) {
		if ( ! preg_match( '/^[a-z]{2,3}(_[A-Za-z0-9]+)*$/', $args[0] ) ) {
			\WP_CLI::error( "{$args[0]} is not a WordPress locale. Use a value such as it_IT." );
		}
		$row = Languages::from_locale( $args[0] );
		if ( isset( $assoc['code'] ) ) {
			$row['code'] = Languages::sanitize_code( $assoc['code'] );
		}
		$row['live'] = empty( $assoc['hidden'] );
		$result      = Plugin::languages()->save( array_merge( array_values( Plugin::languages()->all() ), array( $row ) ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result );
		}
		\WP_CLI::success( "Added {$row['code']}." );
		if ( 'en_US' !== $args[0] && ! in_array( $args[0], get_available_languages(), true ) ) {
			\WP_CLI::log( "For the texts of WordPress itself run: wp language core install {$args[0]}" );
		}
	}

	/**
	 * Machine translates what is missing.
	 *
	 * ## OPTIONS
	 *
	 * <lang>
	 * : Target language code.
	 *
	 * [--post_type=<types>]
	 * : Comma separated post types. Default: all translatable types.
	 *
	 * [--ids=<ids>]
	 * : Only these posts.
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function translate( $args, $assoc ) {
		$lang = $args[0];
		if ( ! isset( Plugin::languages()->secondary()[ $lang ] ) ) {
			\WP_CLI::error( "$lang is not one of the languages to translate into: " . implode( ', ', array_keys( Plugin::languages()->secondary() ) ) );
		}
		$types = isset( $assoc['post_type'] ) ? array_filter( explode( ',', $assoc['post_type'] ) ) : Plugin::post_types();
		$wrong = array_diff( $types, Plugin::post_types() );
		if ( $wrong || ! $types ) {
			\WP_CLI::error( 'Not a translatable post type: ' . implode( ', ', $wrong ) );
		}
		$ids     = isset( $assoc['ids'] ) ? wp_parse_id_list( $assoc['ids'] ) : get_posts(
			array(
				'post_type'   => $types,
				'post_status' => 'publish',
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		);
		$machine = Plugin::get( 'machine' );
		$done    = 0;
		$failed  = 0;
		$in_row  = 0;
		foreach ( $ids as $id ) {
			$machine->error = null;
			$result         = Plugin::get( 'rest' )->machine_object( 'post', $id, $lang, true );
			$error          = is_wp_error( $result ) ? $result : $machine->error;
			if ( ! $error ) {
				++$done;
				$in_row = 0;
				\WP_CLI::log( "Post $id: " . get_post_field( 'post_title', $id, 'raw' ) . ( empty( $result['held'] ) ? '' : ' (already online: kept as suggestions to review)' ) );
				continue;
			}
			++$failed;
			$in_row += in_array( $error->get_error_code(), array( 'liberonda_translate_missing', 'liberonda_translate_by_hand' ), true ) ? 0 : 1;
			\WP_CLI::warning( "Post $id: " . ( is_wp_error( $result ) ? '' : 'only a part was translated. ' ) . $error->get_error_message() );
			if ( 'liberonda_translate_provider' === $error->get_error_code() || $in_row >= 3 ) {
				\WP_CLI::error( "Stopped after $done posts. Run the command again to continue: finished work is kept." );
			}
		}
		if ( $failed ) {
			\WP_CLI::error( "$done translated, $failed failed." );
		}
		\WP_CLI::success( "$done translated." );
	}

	/**
	 * Scans theme, plugins and site options for strings.
	 *
	 * ## OPTIONS
	 *
	 * [<source>...]
	 * : Sources to scan. Without any, they are listed.
	 *
	 * @param array $args Arguments.
	 */
	public function scan( $args ) {
		$strings = Plugin::get( 'strings' );
		if ( ! $args ) {
			foreach ( $strings->sources() as $key => $label ) {
				\WP_CLI::log( "$key\t$label" );
			}
			return;
		}
		foreach ( $args as $source ) {
			$added = $strings->scan( $source );
			if ( is_wp_error( $added ) ) {
				\WP_CLI::error( "$source: " . $added->get_error_message() );
			}
			\WP_CLI::log( "$source: $added new strings" );
		}
	}

	/**
	 * Imports translations from another plugin.
	 *
	 * ## OPTIONS
	 *
	 * [<source>]
	 * : polylang, wpml or translatepress. Without it, available sources are listed.
	 *
	 * [--dry-run]
	 * : Count without writing.
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function import( $args, $assoc ) {
		if ( ! $args ) {
			$found = array_keys( Importer::available() );
			\WP_CLI::log( $found ? implode( "\n", $found ) : 'No data of another translation plugin was found.' );
			return;
		}
		$offset = 0;
		$total  = array();
		do {
			$step = Importer::run( $args[0], $offset, ! empty( $assoc['dry-run'] ) );
			if ( is_wp_error( $step ) ) {
				\WP_CLI::error( $step );
			}
			foreach ( $step['counts'] as $key => $count ) {
				$total[ $key ] = ( $total[ $key ] ?? 0 ) + $count;
			}
			foreach ( $step['notes'] as $note ) {
				\WP_CLI::warning( $note );
			}
			$offset = $step['next'];
		} while ( ! $step['done'] );
		$losses = array_flip( array( 'no_original', 'seo_without_version', 'strings_refused', 'strings_unplaced', 'media_skipped', 'type_not_translatable', 'errors' ) );
		if ( array_filter( array_intersect_key( $total, $losses ) ) ) {
			\WP_CLI::warning( 'Not everything was imported: ' . wp_json_encode( $total ) );
			return;
		}
		\WP_CLI::success( wp_json_encode( $total ) );
	}
}
