<?php
/**
 * Search and replace inside the values of the database.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Replaces texts inside the values of the database, serialized data included: every string of a
 * serialized value is rewritten with its new length, and a value that cannot be rebuilt safely
 * (an object of a class that is not loaded, a value too deep) is left as it was and said so.
 *
 * Used by the cloner of sites and by the import of packages.
 */
final class APG_Multisite_Replacer {

	/**
	 * Prefix of a search that only replaces a value equal to it, not a text containing it. See
	 * apply_pairs(). No text of a database holds it.
	 */
	const EXACT = "\x00=";

	/**
	 * Applies the replacements to a text: a whole value that is an old address (EXACT keys), a
	 * text that ends with it, or every occurrence of the other keys.
	 *
	 * @param string $text  Text.
	 * @param array  $pairs Search => replacement.
	 * @return string
	 */
	public static function apply_pairs( $text, array $pairs ) {
		$text = (string) $text;
		if ( isset( $pairs[ self::EXACT . $text ] ) ) {
			return (string) $pairs[ self::EXACT . $text ];
		}
		// The address as the last words of a text ("… at https://example.com/old"): nothing
		// follows it, so it is that address and not the start of a longer one.
		foreach ( self::exact_pairs( $pairs ) as $old => $replace ) {
			if ( strlen( $text ) > strlen( $old ) && substr( $text, -strlen( $old ) ) === $old ) {
				return strtr( substr( $text, 0, -strlen( $old ) ), $pairs ) . $replace;
			}
		}
		return strtr( $text, $pairs );
	}

	/**
	 * The EXACT keys of some replacements, without their mark: old address => new one. Worked out
	 * once for the replacements of a job, which are the same array for every value.
	 *
	 * @param array $pairs Search => replacement.
	 * @return array
	 */
	private static function exact_pairs( array $pairs ) {
		static $for   = null;
		static $exact = array();
		if ( $pairs !== $for ) {
			$for   = $pairs;
			$exact = array();
			foreach ( $pairs as $search => $replace ) {
				if ( 0 === strpos( (string) $search, self::EXACT ) && strlen( (string) $search ) > strlen( self::EXACT ) ) {
					$exact[ substr( (string) $search, strlen( self::EXACT ) ) ] = (string) $replace;
				}
			}
		}
		return $exact;
	}

	/**
	 * Replaces texts in a value, serialised data included: it is unserialised, changed and
	 * serialised again, so the string lengths stay right. The value is left as it was (and
	 * $complete set to false) when it cannot be rebuilt safely: objects of classes other than
	 * stdClass, data deeper than 64 levels or with more than 100,000 elements, and two keys that
	 * the replacement would merge into one.
	 *
	 * @param mixed    $value    Value.
	 * @param array    $pairs    Search => replacement.
	 * @param bool     $complete Set to false when something could not be replaced.
	 * @param int      $depth    Nesting level.
	 * @param int|null $budget   Elements left to visit in this value.
	 * @return mixed
	 */
	public static function replace_deep( $value, array $pairs, &$complete, $depth = 0, &$budget = null ) {
		if ( null === $budget ) {
			$budget = 100000;
		}

		// Serialised data can reference itself, or be huge: past these limits it is left as it was.
		if ( $depth > 64 || --$budget < 0 ) {
			$complete = false;
			return $value;
		}

		if ( is_string( $value ) ) {
			if ( is_serialized( $value, false ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- Database values; only stdClass objects are allowed.
				$data = @unserialize( $value, array( 'allowed_classes' => array( 'stdClass' ) ) );
				if ( false === $data && 'b:0;' !== $value ) {
					return $value;
				}
				if ( self::has_incomplete_object( $data ) ) {
					// Objects of other plugins: their strings are rewritten in the serialised text
					// itself, never by building the objects.
					$inner    = true;
					$position = 0;
					$rebuilt  = self::rewrite_serialized( $value, $position, $pairs, $inner, $depth + 1, $budget );
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- Only checked, with no class allowed: no object is built.
					if ( ! $inner || strlen( $value ) !== $position || false === @unserialize( $rebuilt, array( 'allowed_classes' => false ) ) ) {
						$complete = false;
						return $value;
					}
					return $rebuilt;
				}
				$inner    = true;
				$replaced = self::replace_deep( $data, $pairs, $inner, $depth + 1, $budget );
				if ( ! $inner ) {
					$complete = false;
					return $value;
				}
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Writes back what was read, in the same format.
				return serialize( $replaced );
			}
			return self::apply_pairs( $value, $pairs );
		}

		if ( is_array( $value ) || $value instanceof stdClass ) {
			// Keys and property names too: settings indexed by address (https://old.example/…)
			// move with the values. When a new key already exists, merging them would lose one of
			// the two values: the whole value is left as it was and reported as skipped.
			$result = array();
			foreach ( ( is_array( $value ) ? $value : get_object_vars( $value ) ) as $key => $item ) {
				$new_key = is_string( $key ) ? self::apply_pairs( $key, $pairs ) : $key;
				if ( array_key_exists( $new_key, $result ) ) {
					$complete = false;
					return $value;
				}
				$result[ $new_key ] = self::replace_deep( $item, $pairs, $complete, $depth + 1, $budget );
			}
			return is_array( $value ) ? $result : (object) $result;
		}

		return $value;
	}

	/**
	 * Rewrites the strings of a serialised value in its text, without unserialising it: used for
	 * data holding objects of other plugins, which must never be built here. Every string gets
	 * its new length; array keys and property names are replaced too, unless two would become
	 * one. Custom-serialised objects (C:) and enums are copied as they are; if they hold the text,
	 * the value is reported as not rebuilt.
	 *
	 * @param string   $data     Serialised text.
	 * @param int      $position Where the value starts; moved past it.
	 * @param array    $pairs    Search => replacement.
	 * @param bool     $complete Set to false when it cannot be rewritten safely.
	 * @param int      $depth    Nesting level.
	 * @param int|null $budget   Elements left to visit.
	 * @param bool     $is_key   Whether the value is an array key or a property name.
	 * @return string
	 */
	public static function rewrite_serialized( $data, &$position, array $pairs, &$complete, $depth, &$budget, $is_key = false ) {
		if ( $depth > 64 || --$budget < 0 || ! isset( $data[ $position ] ) ) {
			$complete = false;
			return '';
		}

		$type = $data[ $position ];
		switch ( $type ) {
			case 'N':
				if ( 'N;' !== substr( $data, $position, 2 ) ) {
					break;
				}
				$position += 2;
				return 'N;';

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $data, ';', $position );
				if ( false === $end || ':' !== ( isset( $data[ $position + 1 ] ) ? $data[ $position + 1 ] : '' ) ) {
					break;
				}
				$token    = substr( $data, $position, $end - $position + 1 );
				$position = $end + 1;
				return $token;

			case 's':
				if ( ! preg_match( '/\Gs:(\d+):"/', $data, $match, 0, $position ) ) {
					break;
				}
				$start = $position + strlen( $match[0] );
				$text  = substr( $data, $start, (int) $match[1] );
				if ( strlen( $text ) !== (int) $match[1] || '";' !== substr( $data, $start + (int) $match[1], 2 ) ) {
					break;
				}
				$position = $start + (int) $match[1] + 2;
				$inner    = true;
				$new      = $is_key ? self::apply_pairs( $text, $pairs ) : self::replace_deep( $text, $pairs, $inner, $depth + 1, $budget );
				if ( ! $inner ) {
					$complete = false;
				}
				return 's:' . strlen( $new ) . ':"' . $new . '";';

			case 'a':
			case 'O':
				$head = 'a' === $type ? '/\Ga:(\d+):\{/' : '/\GO:(\d+):"([^"]*)":(\d+):\{/';
				if ( ! preg_match( $head, $data, $match, 0, $position ) || ( 'O' === $type && strlen( $match[2] ) !== (int) $match[1] ) ) {
					break;
				}
				$count    = (int) ( 'a' === $type ? $match[1] : $match[3] );
				$position = $position + strlen( $match[0] );
				$out      = $match[0];
				$keys     = array();
				for ( $i = 0; $i < $count; $i++ ) {
					$key = self::rewrite_serialized( $data, $position, $pairs, $complete, $depth + 1, $budget, true );
					if ( ! $complete ) {
						return '';
					}
					// Two keys that would become one: one of their values would be lost.
					if ( isset( $keys[ $key ] ) ) {
						$complete = false;
						return '';
					}
					$keys[ $key ] = true;
					$out         .= $key . self::rewrite_serialized( $data, $position, $pairs, $complete, $depth + 1, $budget );
					if ( ! $complete ) {
						return '';
					}
				}
				if ( '}' !== ( isset( $data[ $position ] ) ? $data[ $position ] : '' ) ) {
					break;
				}
				++$position;
				return $out . '}';

			case 'C':
			case 'E':
				// Custom-serialised objects and enums: their content is theirs, copied as it is.
				$head = 'C' === $type ? '/\GC:(\d+):"([^"]*)":(\d+):\{/' : '/\GE:(\d+):"/';
				if ( ! preg_match( $head, $data, $match, 0, $position ) ) {
					break;
				}
				$length = (int) ( 'C' === $type ? $match[3] : $match[1] );
				$start  = $position + strlen( $match[0] );
				$close  = 'C' === $type ? '}' : '";';
				if ( substr( $data, $start + $length, strlen( $close ) ) !== $close ) {
					break;
				}
				$token    = substr( $data, $position, $start + $length + strlen( $close ) - $position );
				$position = $start + $length + strlen( $close );
				if ( self::apply_pairs( $token, $pairs ) !== $token ) {
					$complete = false;
				}
				return $token;
		}

		$complete = false;
		return '';
	}

	/**
	 * Whether unserialised data holds an object of a class that was not allowed.
	 *
	 * @param mixed $data  Data.
	 * @param int   $depth Nesting level.
	 * @return bool
	 */
	public static function has_incomplete_object( $data, $depth = 0 ) {
		if ( $data instanceof __PHP_Incomplete_Class || $depth > 64 ) {
			return true; // Past this depth the data references itself: treated as unsafe.
		}
		if ( is_array( $data ) || $data instanceof stdClass ) {
			foreach ( (array) $data as $item ) {
				if ( self::has_incomplete_object( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
