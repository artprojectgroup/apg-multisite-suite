<?php
/**
 * Machine translation: preparing a text for a provider and putting it back.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns a field into units a provider can translate without breaking anything:
 *
 * - What must not be translated (shortcodes, scripts, styles, SVG, code, HTML comments, the
 *   placeholders of the builders, terms of the glossary kept as they are) is replaced by
 *   placeholders <x-apg i="N"></x-apg>, which every provider keeps, and put back afterwards. A
 *   translation that lost or changed one is rejected.
 * - A text is split at its top-level blocks (paragraphs, headings, lists, tables…), never inside
 *   one, so every unit is valid HTML on its own and a paragraph that did not change is found in
 *   the memory instead of being sent again. The units of a post travel together in the same
 *   requests, so splitting costs no extra calls.
 * - The texts of the attributes a reader sees or hears (alt, title, aria-label, placeholder) are
 *   taken out of the tags and translated as units of their own, leaving a marker in their place:
 *   most providers never translate an attribute, and DeepL, Google or Microsoft would leave them
 *   in the original language.
 */
final class APG_Multisite_MT_Text {


	/**
	 * Elements whose end is a place to split a text.
	 */
	const BLOCKS = 'p|h[1-6]|ul|ol|dl|table|blockquote|figure|div|section|article|aside|header|footer|pre|form|details|hr';

	/**
	 * Elements without an end tag.
	 */
	const VOID = 'area|base|br|col|embed|hr|img|input|link|meta|param|source|track|wbr';

	/**
	 * Patterns of what is never sent to translate, in the order they are protected.
	 *
	 * @return string[]
	 */
	public static function protected_patterns() {
		$patterns = array(
			'comment'   => '/<!--.*?-->/s',
			'script'    => '#<script\b.*?</script>#is',
			'style'     => '#<style\b.*?</style>#is',
			'svg'       => '#<svg\b.*?</svg>#is',
			'code'      => '#<code\b.*?</code>#is',
			'math'      => '#<math\b.*?</math>#is',
			'brizy'     => '/\{\{.*?\}\}/s',
			'divi'      => '/\$variable\(.*?\)\$/s',
			'thrive'    => '/__CONFIG_(\w+)__.*?__CONFIG_\1__/s',
			'shortcode' => '/\[\/?[A-Za-z_][\w\-]*(?:\s[^\[\]]*)?\/?\]/',
		);

		/**
		 * Filters the patterns of what is never sent to be translated: each match is replaced by a
		 * placeholder and put back, as it was, in the translation.
		 *
		 * @since 1.3.0
		 *
		 * @param string[] $patterns Name => regular expression.
		 */
		return (array) apply_filters( 'apg_multisite_mt_protected_patterns', $patterns );
	}

	/**
	 * Replaces what must not be translated with placeholders.
	 *
	 * @param string $html     Text.
	 * @param array  $glossary Terms kept as they are or replaced: term => translation ('' keeps
	 *                         it). Only for providers without a glossary of their own.
	 * @return array text with placeholders, and map N => original (or the translation of a term).
	 */
	public static function protect( $html, array $glossary = array() ) {
		$map   = array();
		$count = 0;
		$hold  = function ( $original ) use ( &$map, &$count ) {
			$map[ $count ] = $original;
			return '<x-apg i="' . ( $count++ ) . '"></x-apg>';
		};

		foreach ( self::protected_patterns() as $pattern ) {
			$html = (string) preg_replace_callback(
				$pattern,
				function ( $found ) use ( $hold ) {
					return $hold( $found[0] );
				},
				$html
			);
		}

		if ( $glossary ) {
			// Only in the text between the tags, never in an attribute or a placeholder.
			$parts = preg_split( '/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
			foreach ( $parts as $index => $part ) {
				if ( '' === $part || '<' === $part[0] ) {
					continue;
				}
				foreach ( $glossary as $term => $translation ) {
					$term = (string) $term;
					if ( '' === $term ) {
						continue;
					}
					$part = (string) preg_replace_callback(
						'/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/u',
						function () use ( $hold, $term, $translation ) {
							return $hold( '' !== (string) $translation ? (string) $translation : $term );
						},
						$part
					);
				}
				$parts[ $index ] = $part;
			}
			$html = implode( '', $parts );
		}

		return array(
			'text' => $html,
			'map'  => $map,
		);
	}

	/**
	 * Puts the placeholders of a translation back. Fails when one of them was lost, repeated or
	 * changed: a translation that broke a shortcode or a script is not saved.
	 *
	 * @param string $html Translation.
	 * @param array  $map  N => original.
	 * @return string|WP_Error
	 */
	public static function restore( $html, array $map ) {
		$seen = array();
		$html = (string) preg_replace_callback(
			'#<x-apg\s+i\s*=\s*["\']?(\d+)["\']?\s*(?:/>|>\s*</x-apg\s*>)#i',
			function ( $found ) use ( $map, &$seen ) {
				$index = (int) $found[1];
				if ( ! array_key_exists( $index, $map ) ) {
					return $found[0];
				}
				$seen[ $index ] = isset( $seen[ $index ] ) ? $seen[ $index ] + 1 : 1;
				return $map[ $index ];
			},
			$html
		);

		foreach ( array_keys( $map ) as $index ) {
			if ( ! isset( $seen[ $index ] ) || 1 !== $seen[ $index ] ) {
				return new WP_Error( 'apg_multisite_mt_placeholders', __( 'The translation changed a shortcode, a script or another part that must stay as it is, so it was not saved.', 'apg-multisite-suite' ) );
			}
		}
		if ( false !== stripos( $html, '<x-apg' ) ) {
			return new WP_Error( 'apg_multisite_mt_placeholders', __( 'The translation changed a shortcode, a script or another part that must stay as it is, so it was not saved.', 'apg-multisite-suite' ) );
		}

		return $html;
	}

	/**
	 * Attributes whose text a reader sees or hears.
	 */
	const ATTRIBUTES = 'alt|title|aria-label|placeholder';

	/**
	 * Takes the translatable attributes out of the tags of a text, leaving a marker apgattr plus
	 * ten hexadecimal characters in their value. The marker depends only on the value, so the same
	 * paragraph gives the same unit wherever it is, and the memory finds it.
	 *
	 * @param string $html Text (with placeholders).
	 * @return array text with markers, and values: marker => value as it was (HTML-encoded).
	 */
	public static function hold_attributes( $html ) {
		$values = array();
		$html   = (string) preg_replace_callback(
			'#<(?!/|x-apg\b)[a-z][a-z0-9\-]*\b[^>]*>#i',
			function ( $tag ) use ( &$values ) {
				return (string) preg_replace_callback(
					'#(\s(?:' . self::ATTRIBUTES . ')\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')#i',
					function ( $attribute ) use ( &$values ) {
						$value = isset( $attribute[3] ) ? $attribute[3] : $attribute[2];
						if ( ! self::has_words( $value ) ) {
							return $attribute[0];
						}
						$marker            = 'apgattr' . substr( md5( $value ), 0, 10 );
						$values[ $marker ] = $value;
						return $attribute[1] . '"' . $marker . '"';
					},
					$tag[0]
				);
			},
			(string) $html
		);

		return array(
			'text'   => $html,
			'values' => $values,
		);
	}

	/**
	 * Puts the attributes back, translated or as they were.
	 *
	 * @param string $html   Text with markers.
	 * @param array  $values Marker => text to put (HTML-encoded).
	 * @return string
	 */
	public static function restore_attributes( $html, array $values ) {
		foreach ( $values as $marker => $value ) {
			$html = str_replace( '"' . $marker . '"', '"' . esc_attr( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . '"', (string) $html );
		}

		return (string) $html;
	}

	/**
	 * Markers of attributes in a text.
	 *
	 * @param string $html Text.
	 * @return string[] Sorted.
	 */
	public static function attribute_markers( $html ) {
		preg_match_all( '#apgattr[0-9a-f]{10}#', (string) $html, $found );
		$list = $found[0];
		sort( $list );

		return $list;
	}

	/**
	 * The tags of a text, so a translation can be compared with its original: name and
	 * attributes of each tag, in any order and however they are quoted or spaced, and the names
	 * of any shortcode. Placeholders are left out, as they are compared on their own. The count
	 * of «<» goes too, so a tag left open is not missed.
	 *
	 * @param string $html Unit.
	 * @return array
	 */
	public static function tag_signature( $html ) {
		$html = (string) $html;
		$list = array( 'lt:' . substr_count( preg_replace( '#</?x-apg\b[^>]*>#i', '', $html ), '<' ) );
		// Shortcodes travel as placeholders: one that appears in the text was written by the
		// provider, and it would run when the page is shown.
		preg_match_all( '#\[\s*/?\s*([A-Za-z_][\w\-]*)#', $html, $codes );
		foreach ( $codes[1] as $code ) {
			$list[] = 'sc:' . strtolower( $code );
		}
		preg_match_all( '#<(/?)([a-z][a-z0-9\-]*)\b([^>]*)>#i', $html, $tags, PREG_SET_ORDER );
		foreach ( $tags as $tag ) {
			$name = strtolower( $tag[2] );
			if ( 'x-apg' === $name ) {
				continue;
			}
			$attributes = array();
			preg_match_all( '#([^\s=/"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?#', rtrim( $tag[3], " \t\n\r/" ), $found, PREG_SET_ORDER );
			foreach ( $found as $attribute ) {
				$value = '';
				foreach ( array( 2, 3, 4 ) as $index ) {
					if ( isset( $attribute[ $index ] ) && '' !== $attribute[ $index ] ) {
						$value = $attribute[ $index ];
					}
				}
				$attributes[ strtolower( $attribute[1] ) ] = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
			ksort( $attributes );
			$list[] = $tag[1] . $name . ' ' . wp_json_encode( $attributes );
		}
		sort( $list );

		return $list;
	}

	/**
	 * Characters of a unit as providers count them: the text, without tags or placeholders.
	 *
	 * @param string $html Unit.
	 * @return int
	 */
	public static function billable( $html ) {
		$text = (string) preg_replace( '#<x-apg[^>]*>\s*</x-apg>#i', '', (string) $html );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return (int) mb_strlen( $text, 'UTF-8' );
	}

	/**
	 * Splits a text at its top-level blocks. Nothing is lost: joining the units gives the text
	 * back.
	 *
	 * @param string $html Text (with placeholders).
	 * @return string[]
	 */
	public static function split( $html ) {
		$html = (string) $html;
		if ( false === strpos( $html, '<' ) && false === strpos( $html, "\n" ) ) {
			return array( $html );
		}

		$tokens = preg_split( '/(<[^>]+>|\n\s*\n)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$pieces = array();
		$buffer = '';
		$depth  = 0;
		foreach ( $tokens as $token ) {
			$buffer .= $token;
			if ( preg_match( '#^<(/?)([a-z][a-z0-9\-]*)\b[^>]*?(/?)>$#i', $token, $tag ) ) {
				$name = strtolower( $tag[2] );
				if ( 'x-apg' === $name || preg_match( '/^(' . self::VOID . ')$/', $name ) || '/' === $tag[3] ) {
					if ( 0 === $depth && preg_match( '/^(br|hr)$/', $name ) ) {
						$pieces[] = $buffer;
						$buffer   = '';
					}
					continue;
				}
				if ( '/' === $tag[1] ) {
					$depth = max( 0, $depth - 1 );
					if ( 0 === $depth && preg_match( '/^(' . self::BLOCKS . ')$/', $name ) ) {
						$pieces[] = $buffer;
						$buffer   = '';
					}
				} else {
					++$depth;
				}
			} elseif ( 0 === $depth && '' === trim( $token ) && false !== strpos( $token, "\n" ) ) {
				$pieces[] = $buffer;
				$buffer   = '';
			}
		}
		if ( '' !== $buffer ) {
			$pieces[] = $buffer;
		}

		return $pieces;
	}

	/**
	 * Whether a unit has something to translate: words, not only tags, placeholders, numbers,
	 * URLs or spaces.
	 *
	 * @param string $html Unit.
	 * @return bool
	 */
	public static function has_words( $html ) {
		$text = (string) preg_replace( '#<x-apg[^>]*>\s*</x-apg>#i', ' ', (string) $html );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '#\b(?:https?://|www\.)\S+|\S+@\S+\.\S+#u', ' ', $text );

		return (bool) preg_match( '/\p{L}{2,}/u', $text );
	}
}
