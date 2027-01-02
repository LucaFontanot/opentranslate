<?php
/**
 * Splits content into translatable sentences and puts it back together.
 *
 * @package Liberonda\Translate
 */

namespace Liberonda\Translate;

defined( 'ABSPATH' ) || exit;

/**
 * Works on block markup, classic HTML and JSON. The markup itself is never changed: only
 * the text between structural tags, a few text attributes and known block attributes.
 */
class Segmenter {

	/**
	 * Tags kept inside a segment so that a sentence stays whole.
	 */
	const INLINE = 'a|abbr|b|bdi|bdo|br|cite|code|del|dfn|em|i|ins|kbd|mark|q|s|small|span|strike|strong|sub|sup|time|u|var|wbr';

	/**
	 * HTML attributes that hold text.
	 */
	const ATTRIBUTES = 'alt|title|placeholder|aria-label|data-label';

	/**
	 * Block attribute and page builder setting names that hold text.
	 *
	 * @return string[]
	 */
	private static function json_keys() {
		static $keys = null;
		if ( null === $keys ) {
			/**
			 * Filters the block attribute names whose string value is text.
			 *
			 * @param string[] $keys Names.
			 */
			$keys = (array) apply_filters(
				'liberonda_translate_text_attributes',
				array( 'label', 'placeholder', 'buttonText', 'text', 'title', 'heading', 'subheading', 'subtitle', 'description', 'caption', 'alt', 'content', 'moreText', 'noResultsText', 'prefix', 'suffix', 'summary', 'message', 'editor', 'title_text', 'description_text', 'button_text', 'tab_title', 'tab_content', 'alert_title', 'alert_description', 'testimonial_content', 'testimonial_name', 'testimonial_job', 'inner_text', 'before_text', 'highlighted_text', 'after_text', 'link_text', 'html', 'item_title', 'textContent' )
			);
			$keys = array_flip( $keys );
		}
		return $keys;
	}

	/**
	 * Hash that identifies a segment.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function hash( $text ) {
		return md5( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ) );
	}

	/**
	 * Lists the segments of some content, in order, without duplicates.
	 *
	 * @param string $content Content.
	 * @param bool   $json    Whether the content is JSON.
	 * @return string[] Keyed by hash.
	 */
	public static function extract( $content, $json = false ) {
		$found   = array();
		$collect = static function ( $text ) use ( &$found ) {
			$found += array( self::hash( $text ) => $text );
			return $text;
		};
		self::map( $content, $collect, $json );
		return $found;
	}

	/**
	 * Replaces segments with their translation.
	 *
	 * @param string $content Content.
	 * @param array  $map     Translations keyed by hash. Values are strings or arrays with "t".
	 * @param bool   $json    Whether the content is JSON.
	 * @return string
	 */
	public static function apply( $content, array $map, $json = false ) {
		return self::map(
			$content,
			static function ( $text ) use ( $map ) {
				$hit = $map[ self::hash( $text ) ] ?? '';
				$hit = is_array( $hit ) ? ( $hit['t'] ?? '' ) : $hit;
				return '' === (string) $hit ? $text : $hit;
			},
			$json
		);
	}

	/**
	 * Replaces segments inside decoded data, for example block attributes.
	 *
	 * @param array $data Data.
	 * @param array $map  Translations keyed by hash.
	 * @return array
	 */
	public static function apply_data( array $data, array $map ) {
		$new = json_decode( self::apply( (string) wp_json_encode( $data ), $map, true ), true );
		return is_array( $new ) ? $new : $data;
	}

	/**
	 * Pairs the segments of two texts that share the same structure.
	 *
	 * @param string $source Original.
	 * @param string $target Translation.
	 * @param bool   $json   Whether both are JSON.
	 * @return array[]|null List of (source, target), or null when the structure differs.
	 */
	public static function align( $source, $target, $json = false ) {
		$lists = array();
		$bones = array();
		foreach ( array( $source, $target ) as $i => $content ) {
			$lists[ $i ] = array();
			$bones[ $i ] = self::map(
				$content,
				static function ( $text ) use ( &$lists, $i ) {
					$lists[ $i ][] = $text;
					return "\1";
				},
				$json
			);
		}
		if ( count( $lists[0] ) !== count( $lists[1] ) || self::skeleton( $bones[0] ) !== self::skeleton( $bones[1] ) ) {
			return null;
		}
		$pairs = array();
		$seen  = array();
		foreach ( $lists[0] as $i => $text ) {
			$hash = self::hash( $text );
			// The same sentence translated in two ways cannot be described by one map.
			if ( isset( $seen[ $hash ] ) && $seen[ $hash ] !== $lists[1][ $i ] ) {
				return null;
			}
			$seen[ $hash ] = $lists[1][ $i ];
			$pairs[]       = array( $text, $lists[1][ $i ] );
		}
		return $pairs;
	}

	/**
	 * Translates the repetitions of a sentence that was translated only once, such as the
	 * second of two "Read more" buttons. Sentences that already had a translation are left
	 * alone: then the difference was made on purpose.
	 *
	 * @param string $source Original.
	 * @param string $target Translation.
	 * @param array  $map    Segment map before the change.
	 * @return string
	 */
	public static function complete( $source, $target, array $map ) {
		$lists = array( array(), array() );
		foreach ( array( $source, $target ) as $i => $content ) {
			self::map(
				$content,
				static function ( $text ) use ( &$lists, $i ) {
					$lists[ $i ][] = $text;
					return $text;
				}
			);
		}
		if ( count( $lists[0] ) !== count( $lists[1] ) ) {
			return $target;
		}
		$found = array();
		$left  = array();
		foreach ( $lists[0] as $i => $text ) {
			$hash = self::hash( $text );
			if ( isset( $map[ $hash ]['t'] ) ) {
				continue;
			}
			if ( self::hash( $lists[1][ $i ] ) === $hash ) {
				$left[ $i ] = $hash;
			} else {
				$found[ $hash ][ $lists[1][ $i ] ] = $lists[1][ $i ];
			}
		}
		$new = array();
		foreach ( $left as $i => $hash ) {
			if ( isset( $found[ $hash ] ) && 1 === count( $found[ $hash ] ) ) {
				$new[ $i ] = reset( $found[ $hash ] );
			}
		}
		if ( ! $new ) {
			return $target;
		}
		$i      = -1;
		$filled = self::map(
			$target,
			static function ( $text ) use ( &$i, $new ) {
				++$i;
				return $new[ $i ] ?? $text;
			}
		);
		return null === self::align( $source, $filled ) ? $target : $filled;
	}

	/**
	 * Pairs the segments of an edited translation whose structure differs from the original
	 * only because of the translations it was built from.
	 *
	 * @param string $source Original.
	 * @param string $target Translation.
	 * @param array  $map    Segment map before the change.
	 * @return array[]|null List of (source, target), or null when they cannot be told apart.
	 */
	public static function realign( $source, $target, array $map ) {
		$changes = $map ? self::align( self::apply( $source, $map ), $target ) : null;
		if ( null === $changes ) {
			return null;
		}
		$texts = self::extract( $source );
		$new   = array();
		foreach ( $texts as $hash => $text ) {
			$new[ $hash ] = $map[ $hash ]['t'] ?? $text;
		}
		foreach ( $changes as $change ) {
			list( $from, $to ) = $change;
			if ( $from === $to ) {
				continue;
			}
			$in = array_keys( $new, $from, true );
			if ( ! $in ) {
				$in = array_keys(
					array_filter(
						$new,
						static function ( $text ) use ( $from ) {
							return 1 === substr_count( $text, $from );
						}
					)
				);
			}
			if ( 1 !== count( $in ) ) {
				return null;
			}
			$new[ $in[0] ] = str_replace( $from, $to, $new[ $in[0] ] );
		}
		$pairs = array();
		$check = array();
		foreach ( $texts as $hash => $text ) {
			$pairs[]        = array( $text, $new[ $hash ] );
			$check[ $hash ] = array( 't' => $new[ $hash ] );
		}
		return self::hash( self::apply( $source, $check ) ) === self::hash( $target ) ? $pairs : null;
	}

	/**
	 * Structure without insignificant white space.
	 *
	 * @param string $bones Markup.
	 * @return string
	 */
	private static function skeleton( $bones ) {
		return (string) preg_replace( '/\s+/', '', $bones );
	}

	/**
	 * Runs a callback on every segment and returns the rebuilt content.
	 *
	 * @param string   $content  Content.
	 * @param callable $callback Receives a segment and returns its replacement.
	 * @param bool     $json     Whether the content is JSON.
	 * @return string
	 */
	public static function map( $content, callable $callback, $json = false ) {
		$content = (string) $content;
		if ( '' === trim( $content ) ) {
			return $content;
		}
		if ( $json ) {
			$data = json_decode( $content, true );
			if ( ! is_array( $data ) ) {
				return $content;
			}
			$new = self::map_data( $data, $callback );
			return $new === $data ? $content : wp_json_encode( $new );
		}

		// Structural pieces: comments, code that must not be touched, and block-level tags.
		$pattern = '~(<!--.*?-->|<(?:script|style|pre|textarea|svg)\b[^>]*>.*?</(?:script|style|pre|textarea|svg)\s*>|<(?!/?(?:' . self::INLINE . ')\b)/?[a-zA-Z](?:"[^"]*+"|\'[^\']*+\'|[^\'">]++)*+>|\n[ \t]*\r?\n)~is';
		$parts   = preg_split( $pattern, $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			// Very long texts can exceed the stack of the compiled expressions.
			$jit   = ini_set( 'pcre.jit', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restored below.
			$parts = preg_split( $pattern, $content, -1, PREG_SPLIT_DELIM_CAPTURE );
			ini_set( 'pcre.jit', (string) $jit ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			if ( false === $parts ) {
				return $content;
			}
		}
		$out = '';
		foreach ( $parts as $i => $part ) {
			if ( $i % 2 ) {
				$out .= self::map_tag( $part, $callback );
			} else {
				$out .= self::map_text( $part, $callback );
			}
		}
		return $out;
	}

	/**
	 * Handles a run of text and inline tags.
	 *
	 * @param string   $text     Text.
	 * @param callable $callback Callback.
	 * @return string
	 */
	private static function map_text( $text, callable $callback ) {
		if ( ! self::is_text( $text ) ) {
			return $text;
		}
		// Trimmed by hand: a regular expression would hit PCRE limits on very long texts.
		$core = trim( $text );
		$at   = strpos( $text, $core );
		$m    = array( '', substr( $text, 0, $at ), $core, substr( $text, $at + strlen( $core ) ) );
		// A single inline element around everything is structure, not sentence.
		if ( preg_match( '~^(<(' . self::INLINE . ')\b[^>]*>)((?:(?!</?\2\b).)*)(</\2>)$~is', $m[2], $wrap ) ) {
			return $m[1] . self::map_attributes( $wrap[1], $callback ) . self::map_text( $wrap[3], $callback ) . $wrap[4] . $m[3];
		}
		return $m[1] . $callback( $m[2] ) . $m[3];
	}

	/**
	 * Handles a structural piece.
	 *
	 * @param string   $tag      Tag or comment.
	 * @param callable $callback Callback.
	 * @return string
	 */
	private static function map_tag( $tag, callable $callback ) {
		if ( 0 === strpos( $tag, '<!--' ) ) {
			if ( ! preg_match( '~^(<!--\s+wp:[a-z][a-z0-9_/-]*\s+)(\{.*\})(\s+/?-->)$~s', $tag, $m ) ) {
				return $tag;
			}
			$data = json_decode( $m[2], true );
			if ( ! is_array( $data ) ) {
				return $tag;
			}
			$new = self::map_data( $data, $callback );
			return $new === $data ? $tag : $m[1] . serialize_block_attributes( $new ) . $m[3];
		}
		if ( preg_match( '~^<(?:script|style|pre|textarea|svg)\b~i', $tag ) ) {
			return $tag;
		}
		return self::map_attributes( $tag, $callback );
	}

	/**
	 * Handles the text attributes of a tag.
	 *
	 * @param string   $tag      Tag.
	 * @param callable $callback Callback.
	 * @return string
	 */
	private static function map_attributes( $tag, callable $callback ) {
		if ( false === strpos( $tag, '=' ) ) {
			return $tag;
		}
		return (string) preg_replace_callback(
			'~(\s(?:' . self::ATTRIBUTES . ')=)("|\')(.*?)\2~is',
			static function ( $m ) use ( $callback ) {
				if ( ! self::is_text( $m[3] ) ) {
					return $m[0];
				}
				$plain = html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' );
				$new   = $callback( $plain );
				return $new === $plain ? $m[0] : $m[1] . $m[2] . esc_attr( wp_strip_all_tags( $new ) ) . $m[2];
			},
			$tag
		);
	}

	/**
	 * Handles decoded JSON.
	 *
	 * @param array    $data     Data.
	 * @param callable $callback Callback.
	 * @return array
	 */
	private static function map_data( array $data, callable $callback ) {
		$keys = self::json_keys();
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) && isset( $value['$$type'], $value['value'] ) && is_string( $value['value'] ) && is_string( $key ) && isset( $keys[ $key ] ) ) {
				// Typed values of Elementor 4: "title": {"$$type":"escaped-html","value":"Text"}.
				if ( self::is_text( $value['value'] ) && ! self::is_token( $value['value'] ) ) {
					$data[ $key ]['value'] = self::map( $value['value'], $callback );
				}
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::map_data( $value, $callback );
			} elseif ( is_string( $value ) && is_string( $key ) && isset( $keys[ $key ] ) && self::is_text( $value ) && ! self::is_token( $value ) ) {
				$data[ $key ] = self::map( $value, $callback );
			}
		}
		return $data;
	}

	/**
	 * Whether a string contains words to translate.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function is_text( $text ) {
		$plain = trim( html_entity_decode( (string) preg_replace( array( '/<[^>]*>/', '/\[\/?[a-zA-Z][^\]]*\]/' ), ' ', $text ), ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $plain || ! preg_match( '/\p{L}/u', $plain ) ) {
			return false;
		}
		return ! preg_match( '~^(?:https?://\S+|mailto:\S+|[^\s@]+@[^\s@]+\.[a-z]+)$~i', $plain );
	}

	/**
	 * Whether an attribute value is a technical token such as "wide" or "var:preset|color".
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function is_token( $value ) {
		return (bool) preg_match( '/^(?:var[:(].*|#[0-9a-f]{3,8}|[a-z0-9]+(?:[-_][a-z0-9]+)+|\{\{.*\}\})$/', $value );
	}
}
