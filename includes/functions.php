<?php
/**
 * Public template functions.
 *
 * @package OpenTranslate
 */

use OpenTranslate\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Code of the language being served, for example "it".
 *
 * @return string
 */
function opentranslate_current_language() {
	return Plugin::languages()->current();
}

/**
 * Active languages with the URL of the current page in each of them.
 *
 * @return array[] Keyed by code: code, name, locale, flag, url, current, translated.
 */
function opentranslate_get_languages() {
	return Plugin::get( 'switcher' )->items();
}

/**
 * Prints the language switcher.
 *
 * @param array $args See the [opentranslate_switcher] shortcode.
 */
function opentranslate_switcher( $args = array() ) {
	echo Plugin::get( 'switcher' )->render( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render().
}

/**
 * Permalink of a post in a language.
 *
 * @param int|WP_Post $post Post.
 * @param string      $lang Language code.
 * @return string
 */
function opentranslate_get_permalink( $post, $lang ) {
	return Plugin::languages()->in(
		$lang,
		static function () use ( $post ) {
			return (string) get_permalink( $post );
		}
	);
}
