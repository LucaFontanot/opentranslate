<?php
/**
 * Site languages and the current language.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Languages are kept in one autoloaded option: reading them costs no query.
 * The first language in the list is the default one.
 */
class Languages {

	const OPTION = 'liberonda_translate_languages';

	/**
	 * Parsed languages by code.
	 *
	 * @var array[]|null
	 */
	private $all = null;

	/**
	 * Current language code.
	 *
	 * @var string
	 */
	private $current = '';

	/**
	 * Registers hooks.
	 */
	public function hooks() {
		$reset = function () {
			$this->all = null;
		};
		add_action( 'update_option_' . self::OPTION, $reset );
		add_action( 'add_option_' . self::OPTION, $reset );
		add_action( 'switch_blog', $reset );
	}

	/**
	 * All languages.
	 *
	 * @return array[] Keyed by code: code, locale, name, flag, rtl, live, domain.
	 */
	public function all() {
		if ( null === $this->all ) {
			$this->all = array();
			foreach ( (array) get_option( self::OPTION, array() ) as $row ) {
				if ( is_array( $row ) && ! empty( $row['code'] ) ) {
					$this->all[ $row['code'] ] = wp_parse_args(
						$row,
						array(
							'locale' => $row['code'],
							'name'   => $row['code'],
							'flag'   => '',
							'rtl'    => false,
							'live'   => true,
							'domain' => '',
						)
					);
				}
			}
		}
		return $this->all;
	}

	/**
	 * Languages visitors can see: published ones that have an address.
	 *
	 * @return array[]
	 */
	public function live() {
		$default = $this->default_code();
		return array_filter(
			$this->all(),
			static function ( $language ) use ( $default ) {
				return $language['code'] === $default || ( $language['live'] && Plugin::get( 'urls' )->has_address( $language['code'] ) );
			}
		);
	}

	/**
	 * Whether the current user may see a language. Hidden ones are for people who work on them.
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public function is_visible( $code ) {
		return $code === $this->default_code() || ! empty( $this->get( $code )['live'] ) || ( did_action( 'init' ) && ( current_user_can( 'liberonda_translate_translate' ) || current_user_can( 'edit_posts' ) ) );
	}

	/**
	 * Languages other than the default.
	 *
	 * @return array[]
	 */
	public function secondary() {
		return array_slice( $this->all(), 1, null, true );
	}

	/**
	 * One language.
	 *
	 * @param string $code Code.
	 * @return array|null
	 */
	public function get( $code ) {
		return $this->all()[ $code ] ?? null;
	}

	/**
	 * Default language code.
	 *
	 * @return string
	 */
	public function default_code() {
		return (string) key( $this->all() );
	}

	/**
	 * Current language code.
	 *
	 * @return string
	 */
	public function current() {
		return '' !== $this->current && isset( $this->all()[ $this->current ] ) ? $this->current : $this->default_code();
	}

	/**
	 * Whether the current language is the default one.
	 *
	 * @return bool
	 */
	public function is_default() {
		return $this->current() === $this->default_code();
	}

	/**
	 * Sets the current language.
	 *
	 * @param string $code Code.
	 */
	public function set( $code ) {
		if ( $this->get( $code ) ) {
			$this->current = $code;
		}
	}

	/**
	 * Runs a callback in another language.
	 *
	 * @param string   $code     Code.
	 * @param callable $callback Callback.
	 * @return mixed Callback result.
	 */
	public function in( $code, callable $callback ) {
		$previous = $this->current;
		$this->set( $code );
		try {
			return $callback();
		} finally {
			$this->current = $previous;
		}
	}

	/**
	 * Saves the language list.
	 *
	 * @param array[] $rows Languages, default first.
	 * @return true|\WP_Error
	 */
	public function save( array $rows ) {
		$clean = array();
		foreach ( $rows as $row ) {
			$code = self::sanitize_code( $row['code'] ?? '' );
			if ( ! $code || isset( $clean[ $code ] ) ) {
				return new \WP_Error( 'liberonda_translate_code', __( 'Every language needs a unique code made of letters, numbers and hyphens.', 'liberonda-translate' ), array( 'status' => 400 ) );
			}
			$locale = preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $row['locale'] ?? '' ) );
			$domain = strtolower( preg_replace( '/[^A-Za-z0-9.:-]/', '', (string) ( $row['domain'] ?? '' ) ) );
			$name   = sanitize_text_field( $row['name'] ?? '' );

			$clean[ $code ] = array(
				'code'   => $code,
				'locale' => $locale ? $locale : $code,
				'name'   => $name ? $name : $code,
				'flag'   => sanitize_key( $row['flag'] ?? '' ),
				'rtl'    => ! empty( $row['rtl'] ),
				'live'   => ! isset( $row['live'] ) || (bool) $row['live'],
				'domain' => $domain,
			);
		}
		if ( ! $clean ) {
			return new \WP_Error( 'liberonda_translate_empty', __( 'At least one language is required.', 'liberonda-translate' ), array( 'status' => 400 ) );
		}
		$first                   = key( $clean );
		$clean[ $first ]['live'] = true;
		$clean                   = array_values( $clean );
		update_option( self::OPTION, $clean );
		$this->all = null;
		/**
		 * Fires after the language list changes.
		 *
		 * @param array[] $clean Languages.
		 */
		do_action( 'liberonda_translate_languages_saved', $clean );
		return true;
	}

	/**
	 * Downloads the translation of WordPress for each language that does not have it yet.
	 *
	 * @return string[] Names of the languages without one.
	 */
	public function install_packs() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		$installed = get_available_languages();
		$missing   = array();
		foreach ( $this->all() as $language ) {
			if ( 'en_US' !== $language['locale'] && ! in_array( $language['locale'], $installed, true ) && ! wp_download_language_pack( $language['locale'] ) ) {
				$missing[] = $language['name'];
			}
		}
		return $missing;
	}

	/**
	 * Normalises a language code for use in URLs.
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	public static function sanitize_code( $code ) {
		return substr( trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( (string) $code ) ), '-' ), 0, 20 );
	}

	/**
	 * Builds a language from a WordPress locale.
	 *
	 * @param string $locale Locale.
	 * @return array
	 */
	public static function from_locale( $locale ) {
		foreach ( self::presets() as $preset ) {
			if ( $preset['locale'] === $locale ) {
				return $preset;
			}
		}
		$code = self::sanitize_code( strtok( $locale, '_' ) );
		return array(
			'code'   => $code,
			'locale' => $locale,
			'name'   => $locale,
			'flag'   => '',
			'rtl'    => false,
			'live'   => true,
			'domain' => '',
		);
	}

	/**
	 * Common languages offered when adding one. Any other locale can be typed by hand.
	 *
	 * @return array[]
	 */
	public static function presets() {
		$rows = 'en en_US English us|it it_IT Italiano it|es es_ES Español es|fr fr_FR Français fr|de de_DE Deutsch de|pt pt_PT Português pt|pt-br pt_BR Português_do_Brasil br|nl nl_NL Nederlands nl|pl pl_PL Polski pl|ro ro_RO Română ro|cs cs_CZ Čeština cz|sk sk_SK Slovenčina sk|sl sl_SI Slovenščina si|hr hr Hrvatski hr|sr sr_RS Српски rs|bg bg_BG Български bg|hu hu_HU Magyar hu|el el Ελληνικά gr|tr tr_TR Türkçe tr|ru ru_RU Русский ru|uk uk Українська ua|sv sv_SE Svenska se|da da_DK Dansk dk|nb nb_NO Norsk_bokmål no|fi fi Suomi fi|et et Eesti ee|lv lv Latviešu lv|lt lt_LT Lietuvių lt|ca ca Català es-ct|eu eu Euskara es-pv|gl gl_ES Galego es-ga|sq sq Shqip al|ar ar العربية sa rtl|he he_IL עברית il rtl|fa fa_IR فارسی ir rtl|ur ur اردو pk rtl|hi hi_IN हिन्दी in|bn bn_BD বাংলা bd|zh zh_CN 简体中文 cn|zh-tw zh_TW 繁體中文 tw|ja ja 日本語 jp|ko ko_KR 한국어 kr|vi vi Tiếng_Việt vn|th th ไทย th|id id_ID Bahasa_Indonesia id|ms ms_MY Bahasa_Melayu my|en-gb en_GB English_(UK) gb|es-mx es_MX Español_de_México mx|fr-ca fr_CA Français_du_Canada ca|de-at de_AT Deutsch_(Österreich) at|af af Afrikaans za|is is_IS Íslenska is|mk mk_MK Македонски mk|ka ka_GE ქართული ge|hy hy Հայերեն am|az az Azərbaycan az|sw sw Kiswahili ke|cy cy Cymraeg gb-wls|ga ga Gaeilge ie|mt mt_MT Malti mt|bs bs_BA Bosanski ba';
		$list = array();
		foreach ( explode( '|', $rows ) as $row ) {
			$part   = explode( ' ', $row );
			$list[] = array(
				'code'   => $part[0],
				'locale' => $part[1],
				'name'   => str_replace( '_', ' ', $part[2] ),
				'flag'   => $part[3],
				'rtl'    => isset( $part[4] ),
				'live'   => true,
				'domain' => '',
			);
		}
		return $list;
	}

	/**
	 * Language tag for hreflang and similar uses. The region is added only when two
	 * languages of the site share the same base language, or when it is not the
	 * language's own preset region.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public function tag( $code ) {
		$language = $this->get( $code );
		if ( ! $language ) {
			return $code;
		}
		$parts  = explode( '_', $language['locale'] );
		$shared = 0;
		foreach ( $this->all() as $other ) {
			if ( strtok( $other['locale'], '_' ) === $parts[0] ) {
				++$shared;
			}
		}
		$has_region = isset( $parts[1] ) && preg_match( '/^[A-Z]{2}$/', $parts[1] );
		if ( 'zh' === $parts[0] ) {
			return in_array( $parts[1] ?? '', array( 'TW', 'HK' ), true ) ? 'zh-Hant' : 'zh-Hans';
		}
		return $shared > 1 && $has_region ? $parts[0] . '-' . $parts[1] : $parts[0];
	}
}
