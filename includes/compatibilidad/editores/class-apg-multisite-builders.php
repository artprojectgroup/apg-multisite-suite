<?php
/**
 * Page builders: their data, for machine translation and for duplicates.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every page builder keeps a page in its own place and format: a custom field with JSON, a
 * serialized array, base64, its own shortcodes in the content… Each one is described here once,
 * as data (see add()), and this class does the rest for all of them:
 *
 * - Machine translation: it reads the texts of the builder (the keys the builder uses for text,
 *   and any other string that reads like a sentence and is not a URL, a class, a colour or a
 *   setting), gives them to the translator and writes the translations back in place, in the
 *   same format, so the builder opens the page as it was, in the other language.
 * - Duplicates: it points the IDs the builder keeps (images, templates, global elements, terms)
 *   to their copies and translations on the target site, and leaves out the caches and the CSS
 *   the builder generates, which it builds again on the target site.
 *
 * Works on the site of the post without the builder loaded there (a translation runs in the
 * background, from the main site): nothing here needs the code of the builder.
 */
final class APG_Multisite_Builders {

	/**
	 * Keys that are never text, whatever their value.
	 */
	const NOT_TEXT = '/(?:^|_|-)(?:ids?|uid|uuid|key|hash|url|urls|link|href|src|srcset|color|colour|class|classes|css|style|styles|size|sizes|width|height|margin|padding|border|radius|shadow|font|typography|align|alignment|position|animation|transition|icon|icons|image|img|images|background|bg|gap|spacing|order|orderby|layout|template|type|tag|html_tag|unit|units|opacity|duration|delay|columns|query|source|slug|selector|target|rel|anchor|attr|attrs|attributes|code|script|svg|lottie|video|audio|file|map|lat|lng|zoom|number|count|step|min|max|date|time|format|lang|locale|currency|sku|email|phone|token|version|mode|view|skin|preset|direction|display|visibility|overflow|cursor|filter|blend|ratio|aspect|fit|effect|easing|speed|interval|autoplay|loop|mute|controls|lightbox|overlay|mask|z_index|zindex|breakpoint|device|responsive|hover|sticky|motion|parallax|entrance|exit|global|variant|weight|transform|decoration|case|indent|function|callback|event|action|method)$/i';

	/**
	 * Registered builders.
	 *
	 * @var array
	 */
	private static $builders = array();

	/**
	 * Registers a builder.
	 *
	 * @param array $builder {
	 *     Definition of the builder.
	 *
	 *     @type string   $id          Slug.
	 *     @type array    $metas       Custom fields with its data: key => format (array, json,
	 *                                 json_in (JSON with the tree as a JSON string in one key:
	 *                                 'json_in:tree_json_string'), base64 (base64 of serialize),
	 *                                 html).
	 *     @type string   $field       A column of the post with its data instead of a custom
	 *                                 field (post_content_filtered), in json.
	 *     @type string[] $text_keys   Keys whose value is always text (HTML allowed).
	 *     @type string   $skip        Regular expression of keys never translated, on top of
	 *                                 NOT_TEXT.
	 *     @type bool     $guess       Whether any other string that reads like a sentence is text.
	 *     @type string[] $media_keys  Keys whose value is an attachment ID (also "123:full",
	 *                                 "URL#123", "1,2,3" or a list).
	 *     @type string[] $post_keys   Keys whose value is the ID of a post (template, global
	 *                                 element, form): its translation, or the same ID. In
	 *                                 shortcodes, "tag.attribute" names the attribute of one tag.
	 *     @type string[] $term_keys   Keys whose value is the ID of a term.
	 *     @type bool     $media_pairs Whether {id, url} objects are images.
	 *     @type string[] $caches      Custom fields the builder generates: never copied.
	 *     @type callable $regenerate  Receives the post ID on its site, after it was written.
	 *     @type string   $shortcodes  Regular expression of the tags of its shortcodes in the
	 *                                 content, whose text attributes are translated.
	 *     @type string[] $encoded     Attribute => vc_base64|urljson|vc_link|link (urljson or
	 *                                 vc_link, as it comes)|base64.
	 *     @type string   $under       Only keys under a key with this name are texts (settings).
	 *     @type string   $text_match  Regular expression of more keys that are always text.
	 *     @type string   $media_match Regular expression of values that are an image wherever
	 *                                 they are ("123:full", "URL#123").
	 * }
	 */
	public static function add( array $builder ) {
		$builder = wp_parse_args(
			$builder,
			array(
				'id'          => '',
				'metas'       => array(),
				'field'       => '',
				'text_keys'   => array(),
				'skip'        => '',
				'guess'       => true,
				'media_keys'  => array(),
				'post_keys'   => array(),
				'term_keys'   => array(),
				'media_pairs' => true,
				'caches'      => array(),
				'regenerate'  => null,
				'shortcodes'  => '',
				'encoded'     => array(),
				'under'       => '',
				'text_match'  => '',
				'media_match' => '',
			)
		);
		if ( '' !== $builder['id'] ) {
			self::$builders[ $builder['id'] ] = $builder;
		}
	}

	/**
	 * Registered builders.
	 *
	 * @return array
	 */
	public static function all() {
		/**
		 * Filters the page builders whose data is translated and mapped. See
		 * APG_Multisite_Builders::add() for the format.
		 *
		 * @since 1.3.0
		 *
		 * @param array $builders Slug => definition.
		 */
		return (array) apply_filters( 'apg_multisite_builders', self::$builders );
	}

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'apg_multisite_mt_post_fields', array( __CLASS__, 'mt_fields' ), 10, 2 );
		add_action( 'apg_multisite_mt_post_apply', array( __CLASS__, 'mt_apply' ), 10, 2 );
		add_filter( 'apg_multisite_clone_data', array( __CLASS__, 'clone_data' ), 20, 5 );
		add_filter( 'apg_multisite_clone_content', array( __CLASS__, 'clone_content' ), 20, 4 );
		add_filter( 'apg_multisite_clone_content', array( __CLASS__, 'clone_block_refs' ), 20, 4 );
		add_filter( 'apg_multisite_clone_data', array( __CLASS__, 'clone_acf' ), 20, 5 );
	}

	/*
	 * ------------------------------------------------------------------------------------------
	 * Reading and writing the data of a builder.
	 * ------------------------------------------------------------------------------------------
	 */

	/**
	 * Decodes a stored value.
	 *
	 * @param mixed  $value  Value as WordPress gives it (unserialized).
	 * @param string $format Format.
	 * @return mixed|null Data, or null when it cannot be read.
	 */
	public static function decode( $value, $format ) {
		if ( 'array' === $format ) {
			return is_array( $value ) || is_object( $value ) ? $value : null;
		}
		if ( 'html' === $format ) {
			return is_string( $value ) ? $value : null;
		}
		if ( 'base64json' === $format ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The builder stores its data in base64.
			$data = is_string( $value ) ? json_decode( (string) base64_decode( $value, true ), true ) : null;
			return is_array( $data ) ? $data : null;
		}
		if ( 'brizy' === $format ) {
			// The storage of Brizy: brizy-post => editor_data, JSON in base64.
			if ( ! is_array( $value ) || empty( $value['brizy-post']['editor_data'] ) ) {
				return null;
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The builder stores its data in base64.
			$inner = json_decode( (string) base64_decode( (string) $value['brizy-post']['editor_data'], true ), true );
			return is_array( $inner ) ? array(
				'outer' => $value,
				'inner' => $inner,
			) : null;
		}
		if ( 'base64' === $format ) {
			if ( is_array( $value ) ) {
				return array( '__apg_plain' => $value );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The builder stores its data in base64.
			$raw = is_string( $value ) ? base64_decode( $value, true ) : false;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Data of the builder; no objects allowed.
			$data = false !== $raw && is_serialized( $raw ) ? unserialize( $raw, array( 'allowed_classes' => false ) ) : false;
			return is_array( $data ) ? $data : null;
		}
		if ( is_array( $value ) ) {
			return $value;
		}
		$data = is_string( $value ) ? json_decode( $value, true ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		if ( 0 === strpos( $format, 'json_in:' ) ) {
			$key   = substr( $format, 8 );
			$inner = isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? json_decode( $data[ $key ], true ) : null;
			return is_array( $inner ) ? array(
				'outer' => $data,
				'inner' => $inner,
			) : null;
		}

		return $data;
	}

	/**
	 * Encodes data back to its stored format.
	 *
	 * @param mixed  $data   Data.
	 * @param string $format Format.
	 * @return mixed Value to store (update_post_meta serializes arrays itself).
	 */
	public static function encode( $data, $format ) {
		if ( 'array' === $format || 'html' === $format ) {
			return $data;
		}
		if ( 'base64json' === $format ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The format of the builder.
			return base64_encode( (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}
		if ( 'brizy' === $format ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The format of the builder.
			$data['outer']['brizy-post']['editor_data'] = base64_encode( (string) wp_json_encode( $data['inner'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return $data['outer'];
		}
		if ( 'base64' === $format ) {
			// Stored as it came: a plain array, or base64 of the serialized array.
			if ( is_array( $data ) && array_key_exists( '__apg_plain', $data ) ) {
				return $data['__apg_plain'];
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode,WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The format of the builder.
			return base64_encode( serialize( $data ) );
		}
		if ( 0 === strpos( $format, 'json_in:' ) ) {
			$key                   = substr( $format, 8 );
			$data['outer'][ $key ] = wp_json_encode( $data['inner'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			return wp_json_encode( $data['outer'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		return wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Walks data (arrays and objects), calling a function on every scalar with its path; the
	 * function returns the new value, or null to leave it.
	 *
	 * @param mixed    $data     Data.
	 * @param callable $callback Receives value, key, path (list of keys), parent node.
	 * @param array    $path     Path so far.
	 * @return mixed
	 */
	public static function walk( $data, callable $callback, array $path = array() ) {
		if ( is_array( $data ) || is_object( $data ) ) {
			foreach ( $data as $key => $value ) {
				$new = self::walk( $value, $callback, array_merge( $path, array( $key ) ) );
				if ( is_object( $data ) ) {
					$data->$key = $new;
				} else {
					$data[ $key ] = $new;
				}
			}
			return $data;
		}
		$key = $path ? end( $path ) : '';
		$new = $callback( $data, (string) $key, $path );

		return null === $new ? $data : $new;
	}

	/**
	 * Value at a path.
	 *
	 * @param mixed $data Data.
	 * @param array $path Keys.
	 * @param mixed $value New value.
	 * @return mixed Data with the value set.
	 */
	public static function set( $data, array $path, $value ) {
		if ( ! $path ) {
			return $value;
		}
		$key = array_shift( $path );
		if ( is_object( $data ) && isset( $data->$key ) ) {
			$data->$key = self::set( $data->$key, $path, $value );
		} elseif ( is_array( $data ) && array_key_exists( $key, $data ) ) {
			$data[ $key ] = self::set( $data[ $key ], $path, $value );
		}

		return $data;
	}

	/**
	 * Whether a string reads like text for a person: words, not a URL, an e-mail, a colour, a CSS
	 * value, a class list, a number or a JSON blob.
	 *
	 * @param string $value Value.
	 * @param bool   $loose Whether one word is enough (a key known to be text).
	 * @return bool
	 */
	public static function reads_like_text( $value, $loose = false ) {
		$value = trim( (string) $value );
		if ( '' === $value || ! preg_match( '/\p{L}{2,}/u', wp_strip_all_tags( $value ) ) ) {
			return false;
		}
		if ( preg_match( '#^(?:https?:)?//|^mailto:|^tel:|^\#[0-9a-f]{3,8}$|^(?:rgb|hsl|var|calc)\(|^\{.*\}$|^\[.*\]$#i', $value ) ) {
			return false;
		}
		if ( filter_var( $value, FILTER_VALIDATE_EMAIL ) || filter_var( $value, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		if ( $loose || false !== strpos( $value, '<' ) ) {
			return true;
		}
		// One word is a setting (center, flex, h2) more often than a text.
		if ( ! preg_match( '/\p{L}+[\s\x{00A0}]+\p{L}+/u', $value ) ) {
			return false;
		}
		// A list of classes or keywords: lower case, with hyphens or underscores.
		return ! preg_match( '/^[a-z0-9_\-]+(?:\s+[a-z0-9_\-]+)+$/', $value ) || ! preg_match( '/[_\-]/', $value );
	}

	/**
	 * Whether a key of a builder holds text.
	 *
	 * @param array  $builder Definition.
	 * @param string $key     Key.
	 * @param string $value   Value.
	 * @param array  $path    Path.
	 * @return bool
	 */
	private static function is_text( array $builder, $key, $value, array $path ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return false;
		}
		$key = (string) $key;
		if ( '' !== $builder['under'] && ! in_array( $builder['under'], array_map( 'strval', $path ), true ) ) {
			return false;
		}
		if ( in_array( $key, (array) $builder['text_keys'], true ) || ( '' !== $builder['text_match'] && preg_match( $builder['text_match'], $key ) ) ) {
			return self::reads_like_text( $value, true );
		}
		if ( '' !== $builder['skip'] && preg_match( $builder['skip'], $key ) ) {
			return false;
		}
		foreach ( $path as $step ) {
			if ( is_string( $step ) && '' !== $builder['skip'] && preg_match( $builder['skip'], $step ) ) {
				return false;
			}
		}
		if ( ! $builder['guess'] || '_' === substr( $key, 0, 1 ) || preg_match( self::NOT_TEXT, $key ) ) {
			return false;
		}

		return self::reads_like_text( $value );
	}

	/**
	 * Builders whose data a post has.
	 *
	 * @param int $post_id Post on the current site.
	 * @return array Slug => definition.
	 */
	private static function of_post( $post_id ) {
		$found = array();
		foreach ( self::all() as $id => $builder ) {
			foreach ( array_keys( $builder['metas'] ) as $meta ) {
				if ( metadata_exists( 'post', $post_id, $meta ) ) {
					$found[ $id ] = $builder;
					continue 2;
				}
			}
			if ( '' !== $builder['field'] && '' !== (string) get_post_field( $builder['field'], $post_id ) ) {
				$found[ $id ] = $builder;
				continue;
			}
			if ( '' !== $builder['shortcodes'] && self::shortcode_tags( $builder, (string) get_post_field( 'post_content', $post_id ) ) ) {
				$found[ $id ] = $builder;
			}
		}

		return $found;
	}

	/*
	 * ------------------------------------------------------------------------------------------
	 * Machine translation.
	 * ------------------------------------------------------------------------------------------
	 */

	/**
	 * Adds the texts of the builders of a post.
	 *
	 * @param array   $fields Fields.
	 * @param WP_Post $post   Post.
	 * @return array
	 */
	public static function mt_fields( $fields, $post ) {
		foreach ( self::block_texts( (string) $post->post_content ) as $key => $text ) {
			$fields[ 'gb|' . $key ] = array(
				'text'   => $text,
				'format' => false !== strpos( $text, '<' ) ? 'html' : 'text',
			);
		}

		foreach ( self::of_post( $post->ID ) as $id => $builder ) {
			$sources = $builder['metas'];
			if ( '' !== $builder['field'] ) {
				$sources[ '@' . $builder['field'] ] = 'json';
			}
			foreach ( $sources as $meta => $format ) {
				$raw  = '@' === $meta[0] ? get_post_field( substr( $meta, 1 ), $post->ID ) : get_post_meta( $post->ID, $meta, true );
				$data = self::decode( $raw, $format );
				if ( null === $data ) {
					continue;
				}
				if ( 'html' === $format ) {
					$fields[ 'b|' . $id . '|' . $meta . '|' ] = array(
						'text'   => $data,
						'format' => 'html',
					);
					continue;
				}
				$tree = 0 === strpos( $format, 'json_in:' ) || 'brizy' === $format ? $data['inner'] : $data;
				self::walk(
					$tree,
					function ( $value, $key, $path ) use ( $builder, $id, $meta, &$fields ) {
						if ( self::is_text( $builder, $key, $value, $path ) ) {
							$fields[ 'b|' . $id . '|' . $meta . '|' . wp_json_encode( $path ) ] = array(
								'text'   => $value,
								'format' => false !== strpos( $value, '<' ) ? 'html' : 'text',
							);
						}
						return null;
					}
				);
			}

			if ( '' !== $builder['shortcodes'] ) {
				foreach ( self::shortcode_texts( $builder, $post->post_content ) as $key => $text ) {
					$fields[ 'sc|' . $id . '|' . $key ] = array(
						'text'   => $text,
						'format' => false !== strpos( $text, '<' ) ? 'html' : 'text',
					);
				}
			}
		}

		return $fields;
	}

	/**
	 * Writes back the translated texts of the builders of a post.
	 *
	 * @param int   $post_id    Post on the current site.
	 * @param array $translated Key => translation.
	 */
	public static function mt_apply( $post_id, $translated ) {
		$builders = self::all();
		$by_meta  = array();
		$codes    = array();
		$blocks   = array();
		foreach ( $translated as $key => $value ) {
			if ( 0 === strpos( $key, 'gb|' ) ) {
				$blocks[ substr( $key, 3 ) ] = $value;
			} elseif ( 0 === strpos( $key, 'b|' ) ) {
				list( , $id, $meta, $path ) = explode( '|', $key, 4 );
				$by_meta[ $id ][ $meta ][]  = array( '' === $path ? array() : (array) json_decode( $path, true ), $value );
			} elseif ( 0 === strpos( $key, 'sc|' ) ) {
				list( , $id, $code )   = explode( '|', $key, 3 );
				$codes[ $id ][ $code ] = $value;
			}
		}

		foreach ( $by_meta as $id => $metas ) {
			if ( ! isset( $builders[ $id ] ) ) {
				continue;
			}
			$builder = $builders[ $id ];
			foreach ( $metas as $meta => $changes ) {
				$format = '@' === $meta[0] ? 'json' : ( isset( $builder['metas'][ $meta ] ) ? $builder['metas'][ $meta ] : 'json' );
				$raw    = '@' === $meta[0] ? get_post_field( substr( $meta, 1 ), $post_id ) : get_post_meta( $post_id, $meta, true );
				$data   = self::decode( $raw, $format );
				if ( null === $data ) {
					continue;
				}
				foreach ( $changes as $change ) {
					list( $path, $value ) = $change;
					if ( 'html' === $format ) {
						$data = $value;
					} elseif ( 0 === strpos( $format, 'json_in:' ) || 'brizy' === $format ) {
						$data['inner'] = self::set( $data['inner'], $path, $value );
					} else {
						$data = self::set( $data, $path, $value );
					}
				}
				$stored = self::encode( $data, $format );
				if ( '@' === $meta[0] ) {
					wp_update_post(
						wp_slash(
							array(
								'ID'               => $post_id,
								substr( $meta, 1 ) => $stored,
							)
						)
					);
				} else {
					update_post_meta( $post_id, $meta, wp_slash( $stored ) );
				}
			}
		}

		foreach ( $codes as $id => $texts ) {
			if ( isset( $builders[ $id ] ) ) {
				$content = self::apply_shortcode_texts( $builders[ $id ], (string) get_post_field( 'post_content', $post_id ), $texts );
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $post_id,
							'post_content' => $content,
						)
					)
				);
			}
		}

		if ( $blocks ) {
			$content = self::apply_block_texts( (string) get_post_field( 'post_content', $post_id ), $blocks );
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => $content,
					)
				)
			);
		}

		foreach ( self::of_post( $post_id ) as $builder ) {
			if ( is_callable( $builder['regenerate'] ) ) {
				call_user_func( $builder['regenerate'], $post_id );
			}
		}
	}

	/*
	 * ------------------------------------------------------------------------------------------
	 * Attributes of blocks.
	 * ------------------------------------------------------------------------------------------
	 */

	/**
	 * Attributes with text of the blocks of WordPress that render on the server: their text is
	 * not in the HTML of the post, so it is only translated from here. Block => keys.
	 */
	const CORE_BLOCK_TEXTS = array(
		'core/navigation-link'              => array( 'label', 'title', 'description' ),
		'core/navigation-submenu'           => array( 'label', 'title', 'description' ),
		'core/home-link'                    => array( 'label' ),
		'core/search'                       => array( 'label', 'buttonText', 'placeholder' ),
		'core/read-more'                    => array( 'content' ),
		'core/post-excerpt'                 => array( 'moreText' ),
		'core/query-pagination-next'        => array( 'label' ),
		'core/query-pagination-previous'    => array( 'label' ),
		'core/comments-pagination-next'     => array( 'label' ),
		'core/comments-pagination-previous' => array( 'label' ),
		'core/post-navigation-link'         => array( 'label' ),
		'core/post-terms'                   => array( 'prefix', 'suffix' ),
		'core/social-link'                  => array( 'label' ),
		'core/post-author'                  => array( 'byline' ),
	);

	/**
	 * How the texts of the attributes of the blocks are told apart: the keys blocks use for
	 * text, and any other string that reads like a sentence. The blocks of WordPress keep their
	 * texts in their HTML, which is translated with the content, so only the attributes listed in
	 * CORE_BLOCK_TEXTS are read for them (the dynamic blocks, which have no HTML); an attribute
	 * whose text is also in the HTML of its block is left to the HTML too.
	 *
	 * @return array Definition, as add() takes it.
	 */
	private static function block_rules() {
		$rules = array(
			'id'         => 'blocks',
			'metas'      => array(),
			'field'      => '',
			'text_keys'  => array( 'title', 'subtitle', 'heading', 'subheading', 'text', 'content', 'description', 'caption', 'label', 'placeholder', 'buttonText', 'btnText', 'readMoreText', 'linkText', 'alt', 'altText', 'tooltip', 'message', 'successMessage', 'errorMessage', 'prefix', 'suffix', 'postfix', 'quote', 'question', 'answer', 'ariaLabel', 'emptyMessage', 'noResultsText', 'loadMoreText' ),
			'skip'       => '/^(className|anchor|uniqueI[dD]|block_?[iI]d|blockId|css|inlineCssStyles|style|metadata|lock|align|layout|backgroundColor|textColor|gradient|fontSize|fontFamily|htmlAttributes|tagName|icon|url|href|link|rel|linkTarget|mediaUrl|src|svg|html)$/',
			'guess'      => true,
			'under'      => '',
			'text_match' => '',
			'core'       => self::CORE_BLOCK_TEXTS,
		);

		/**
		 * Filters how the texts of the attributes of blocks are told apart.
		 *
		 * @since 1.3.0
		 * @since 2.2.0 core: the blocks of WordPress whose attributes are text, block => keys.
		 *
		 * @param array $rules text_keys (always text), skip (regular expression of keys never
		 *                     text), guess (whether other sentences count) and core.
		 */
		return (array) apply_filters( 'apg_multisite_mt_block_rules', $rules );
	}

	/**
	 * Texts in the attributes of the blocks of a content.
	 *
	 * @param string $content Content.
	 * @return array Code (path of the block and of the attribute, JSON) => text.
	 */
	private static function block_texts( $content ) {
		if ( false === strpos( $content, '<!-- wp:' ) || ! function_exists( 'parse_blocks' ) ) {
			return array();
		}
		$rules = self::block_rules();
		$texts = array();
		$visit = function ( array $blocks, array $trail ) use ( &$visit, &$texts, $rules ) {
			foreach ( $blocks as $index => $block ) {
				$path = array_merge( $trail, array( $index ) );
				$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
				// The blocks of WordPress: only the keys known to be text (CORE_BLOCK_TEXTS).
				$core = 0 === strpos( $name, 'core/' ) ? ( isset( $rules['core'][ $name ] ) ? (array) $rules['core'][ $name ] : null ) : false;
				if ( '' !== $name && null !== $core && ! empty( $block['attrs'] ) ) {
					$html = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
					self::walk(
						$block['attrs'],
						function ( $value, $key, $attr_path ) use ( $rules, $html, $path, &$texts, $name, $core ) {
							if ( false !== $core ) {
								if ( ! is_string( $value ) || 1 !== count( $attr_path ) || ! in_array( $key, $core, true ) || ! self::reads_like_text( $value, true ) ) {
									return null;
								}
							} else {
								// Divi 5: the texts are the values of innerContent, by device and state.
								$divi = 0 === strpos( $name, 'divi/' ) && in_array( 'innerContent', array_map( 'strval', $attr_path ), true );
								if ( ! is_string( $value ) || ( ! $divi && ! self::is_text( $rules, $key, $value, $attr_path ) ) || ( $divi && ! self::reads_like_text( $value, true ) ) ) {
									return null;
								}
							}
							// The same text in the HTML of the block (blocks that keep it twice): the
							// attribute is translated and that text of the HTML gets the same words, so
							// the block stays valid. Elsewhere in the HTML it is left to the HTML.
							$node = -1;
							if ( '' !== $html && false !== strpos( $html, esc_html( $value ) ) ) {
								$node = self::text_node_index( $html, $value );
								if ( $node < 0 ) {
									return null;
								}
							}
							$texts[ wp_json_encode( array( $path, $attr_path, $node ) ) ] = $value;
							return null;
						}
					);
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$visit( $block['innerBlocks'], array_merge( $path, array( 'innerBlocks' ) ) );
				}
			}
		};
		$visit( parse_blocks( $content ), array() );

		return $texts;
	}

	/**
	 * Writes translated attributes back in the blocks of a content.
	 *
	 * @param string $content Content (translated: its blocks and attributes are unchanged).
	 * @param array  $texts   Code => translation.
	 * @return string
	 */
	private static function apply_block_texts( $content, array $texts ) {
		$blocks = parse_blocks( $content );
		foreach ( $texts as $code => $translation ) {
			$where = json_decode( (string) $code, true );
			if ( ! is_array( $where ) || count( $where ) < 2 ) {
				continue;
			}
			$attr_path = array_merge( array( 'attrs' ), (array) $where[1] );
			// The spaces around the original stay: a prefix or a suffix (post-terms) needs them,
			// and the engine translates the text without them.
			$original = self::get( $blocks, array_merge( (array) $where[0], $attr_path ) );
			if ( is_string( $original ) && is_string( $translation ) && preg_match( '/^(\s*).*?(\s*)$/su', $original, $spaces ) ) {
				$translation = $spaces[1] . trim( $translation ) . $spaces[2];
			}
			$blocks = self::set( $blocks, array_merge( (array) $where[0], $attr_path ), $translation );
			if ( isset( $where[2] ) && (int) $where[2] >= 0 ) {
				$block = self::get( $blocks, (array) $where[0] );
				if ( is_array( $block ) ) {
					$blocks = self::set( $blocks, (array) $where[0], self::replace_text_node( $block, (int) $where[2], $translation ) );
				}
			}
		}

		return serialize_blocks( $blocks );
	}

	/**
	 * Value at a path.
	 *
	 * @param mixed $data Data.
	 * @param array $path Keys.
	 * @return mixed|null
	 */
	private static function get( $data, array $path ) {
		foreach ( $path as $key ) {
			if ( is_array( $data ) && array_key_exists( $key, $data ) ) {
				$data = $data[ $key ];
			} else {
				return null;
			}
		}

		return $data;
	}

	/**
	 * Position, among the texts between the tags of some HTML, of the one that is exactly a
	 * value; -1 when the value is not one of them.
	 *
	 * @param string $html  HTML.
	 * @param string $value Value.
	 * @return int
	 */
	private static function text_node_index( $html, $value ) {
		$index = 0;
		foreach ( preg_split( '/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE ) as $part ) {
			if ( '' === trim( $part ) || '<' === $part[0] ) {
				continue;
			}
			if ( trim( html_entity_decode( $part, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) === trim( $value ) ) {
				return $index;
			}
			++$index;
		}

		return -1;
	}

	/**
	 * Replaces the text between the tags at a position of the HTML of a block (counted across
	 * its pieces, as text_node_index() counts them), keeping its spaces.
	 *
	 * @param array  $block Block.
	 * @param int    $node  Position.
	 * @param string $text  New text.
	 * @return array
	 */
	private static function replace_text_node( array $block, $node, $text ) {
		$index = 0;
		$done  = false;
		foreach ( (array) $block['innerContent'] as $piece_index => $piece ) {
			if ( ! is_string( $piece ) || $done ) {
				continue;
			}
			$parts = preg_split( '/(<[^>]*>)/', $piece, -1, PREG_SPLIT_DELIM_CAPTURE );
			foreach ( $parts as $part_index => $part ) {
				if ( '' === trim( $part ) || '<' === $part[0] ) {
					continue;
				}
				if ( $index === $node ) {
					preg_match( '/^(\s*).*?(\s*)$/s', $part, $spaces );
					$parts[ $part_index ] = $spaces[1] . esc_html( $text ) . $spaces[2];
					$done                 = true;
					break;
				}
				++$index;
			}
			$block['innerContent'][ $piece_index ] = implode( '', $parts );
		}
		$block['innerHTML'] = implode( '', array_filter( (array) $block['innerContent'], 'is_string' ) );

		return $block;
	}

	/*
	 * ------------------------------------------------------------------------------------------
	 * Shortcodes of the builders that keep the page in the content.
	 * ------------------------------------------------------------------------------------------
	 */

	/**
	 * Opening tags of the shortcodes of a builder in a content, in order.
	 *
	 * @param array  $builder Definition.
	 * @param string $content Content.
	 * @return array Each one: offset, length, tag, attributes (name => value as written).
	 */
	private static function shortcode_tags( array $builder, $content ) {
		$tags = array();
		if ( ! preg_match_all( '/\[(?!\/)([a-zA-Z_][\w\-]*)(\s[^\]]*?)?(\/)?\]/', (string) $content, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return $tags;
		}
		foreach ( $matches as $match ) {
			if ( ! preg_match( $builder['shortcodes'], $match[1][0] ) ) {
				continue;
			}
			$attributes = array();
			if ( isset( $match[2][0] ) && preg_match_all( '/([\w\-]+)\s*=\s*"([^"]*)"/', $match[2][0], $pairs, PREG_SET_ORDER ) ) {
				foreach ( $pairs as $pair ) {
					$attributes[ $pair[1] ] = $pair[2];
				}
			}
			$tags[] = array(
				'offset'     => $match[0][1],
				'length'     => strlen( $match[0][0] ),
				'tag'        => $match[1][0],
				'raw'        => $match[0][0],
				'attributes' => $attributes,
			);
		}

		return $tags;
	}

	/**
	 * Decodes an attribute of a shortcode.
	 *
	 * @param string $value    Value as written.
	 * @param string $encoding Encoding.
	 * @return mixed
	 */
	private static function decode_attribute( $value, $encoding ) {
		switch ( $encoding ) {
			case 'vc_base64':
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The format of WPBakery.
				return 0 === strpos( $value, '#E-8_' ) ? rawurldecode( (string) base64_decode( substr( $value, 5 ) ) ) : $value;
			case 'base64':
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The format of the builder.
				return rawurldecode( (string) base64_decode( $value ) );
			case 'urljson':
				$data = json_decode( rawurldecode( $value ), true );
				return is_array( $data ) ? $data : null;
			case 'link':
				if ( 0 === strpos( $value, '%7B' ) ) {
					$data = self::decode_attribute( $value, 'urljson' );
					return is_array( $data ) ? array_merge( $data, array( '__apg_json' => true ) ) : null;
				}
				return self::decode_attribute( $value, 'vc_link' );
			case 'vc_link':
				$parts = array();
				foreach ( explode( '|', $value ) as $piece ) {
					$pair = explode( ':', $piece, 2 );
					if ( 2 === count( $pair ) ) {
						$parts[ $pair[0] ] = rawurldecode( $pair[1] );
					}
				}
				return $parts;
		}

		return str_replace( array( '``', '`{`', '`}`' ), array( '"', '[', ']' ), $value );
	}

	/**
	 * Encodes an attribute of a shortcode.
	 *
	 * @param mixed  $value    Value.
	 * @param string $encoding Encoding.
	 * @return string
	 */
	private static function encode_attribute( $value, $encoding ) {
		switch ( $encoding ) {
			case 'vc_base64':
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The format of WPBakery.
				return '#E-8_' . base64_encode( rawurlencode( (string) $value ) );
			case 'base64':
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The format of the builder.
				return base64_encode( rawurlencode( (string) $value ) );
			case 'urljson':
				return rawurlencode( (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE ) );
			case 'link':
				if ( is_array( $value ) && ! empty( $value['__apg_json'] ) ) {
					unset( $value['__apg_json'] );
					return self::encode_attribute( $value, 'urljson' );
				}
				return self::encode_attribute( $value, 'vc_link' );
			case 'vc_link':
				$pieces = array();
				foreach ( (array) $value as $key => $part ) {
					$pieces[] = $key . ':' . rawurlencode( (string) $part );
				}
				return implode( '|', $pieces );
		}

		return str_replace( array( '"', '[', ']' ), array( '``', '`{`', '`}`' ), (string) $value );
	}

	/**
	 * Texts of the attributes of the shortcodes of a builder.
	 *
	 * @param array  $builder Definition.
	 * @param string $content Content.
	 * @return array Code (index of the tag:attribute[:json path]) => text.
	 */
	private static function shortcode_texts( array $builder, $content ) {
		$texts = array();
		foreach ( self::shortcode_tags( $builder, $content ) as $index => $tag ) {
			foreach ( $tag['attributes'] as $name => $raw ) {
				$encoding = isset( $builder['encoded'][ $name ] ) ? $builder['encoded'][ $name ] : '';
				$value    = self::decode_attribute( $raw, $encoding );
				if ( is_array( $value ) ) {
					// A group of params (JSON) or a link: its own texts.
					self::walk(
						$value,
						function ( $item, $key, $path ) use ( $builder, $index, $name, &$texts, $encoding ) {
							$text_key = in_array( $encoding, array( 'vc_link', 'link' ), true ) ? 'title' === $key : self::is_text( $builder, $key, $item, $path );
							if ( $text_key && is_string( $item ) && self::reads_like_text( $item, true ) ) {
								$texts[ $index . ':' . $name . ':' . wp_json_encode( $path ) ] = $item;
							}
							return null;
						}
					);
				} elseif ( is_string( $value ) && self::is_text( $builder, $name, $value, array( $tag['tag'], $name ) ) ) {
					$texts[ $index . ':' . $name ] = $value;
				}
			}
		}

		return $texts;
	}

	/**
	 * Writes translated attributes back in the shortcodes of a content.
	 *
	 * @param array  $builder Definition.
	 * @param string $content Content (translated: the tags themselves are unchanged).
	 * @param array  $texts   Code => translation.
	 * @return string
	 */
	private static function apply_shortcode_texts( array $builder, $content, array $texts ) {
		$tags  = self::shortcode_tags( $builder, $content );
		$edits = array();
		foreach ( $texts as $code => $translation ) {
			$parts = explode( ':', (string) $code, 3 );
			$index = (int) $parts[0];
			$name  = isset( $parts[1] ) ? $parts[1] : '';
			if ( ! isset( $tags[ $index ]['attributes'][ $name ] ) ) {
				continue;
			}
			$edits[ $index ][ $name ][] = array( isset( $parts[2] ) ? (array) json_decode( $parts[2], true ) : null, $translation );
		}

		// From the end, so the offsets of the tags before stay right.
		krsort( $edits );
		foreach ( $edits as $index => $attributes ) {
			$tag = $tags[ $index ];
			$raw = $tag['raw'];
			foreach ( $attributes as $name => $changes ) {
				$encoding = isset( $builder['encoded'][ $name ] ) ? $builder['encoded'][ $name ] : '';
				$value    = self::decode_attribute( $tag['attributes'][ $name ], $encoding );
				foreach ( $changes as $change ) {
					$value = null === $change[0] ? $change[1] : self::set( $value, $change[0], $change[1] );
				}
				$raw = str_replace( $name . '="' . $tag['attributes'][ $name ] . '"', $name . '="' . self::encode_attribute( $value, $encoding ) . '"', $raw );
			}
			$content = substr_replace( $content, $raw, $tag['offset'], $tag['length'] );
		}

		return $content;
	}

	/*
	 * ------------------------------------------------------------------------------------------
	 * Duplicates: IDs and caches.
	 * ------------------------------------------------------------------------------------------
	 */

	/**
	 * Maps an ID of a kind to the target site.
	 *
	 * @param string $kind        media|post|term.
	 * @param int    $id          ID.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return int
	 */
	public static function map_id( $kind, $id, $source_blog, $target_blog ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return $id;
		}
		/**
		 * Maps an ID of a page builder before the plugin does: the stagings use it to point to
		 * the objects of the other side.
		 *
		 * @param int|null $mapped      ID on the target, or null to let the plugin map it.
		 * @param string   $kind        media|post|term.
		 * @param int      $id          ID.
		 * @param int      $source_blog Source site.
		 * @param int      $target_blog Target site.
		 */
		$mapped = apply_filters( 'apg_multisite_builders_map_id', null, $kind, $id, $source_blog, $target_blog );
		if ( null !== $mapped ) {
			return (int) $mapped;
		}
		if ( 'media' === $kind ) {
			$mapped = APG_Multisite_Media_Mapper::get_equivalent( (int) $source_blog, $id, (int) $target_blog );
			return $mapped ? (int) $mapped : $id;
		}
		$mapped = APG_Multisite_Translations::get_translation( (int) $source_blog, $kind, $id, (int) $target_blog );

		return $mapped ? (int) $mapped : $id;
	}

	/**
	 * Maps a value that holds IDs, in whatever way a builder writes them: a number, "123",
	 * "123:full", "image|123:full", "URL#123", "1,2,3" or a list.
	 *
	 * @param mixed  $value       Value.
	 * @param string $kind        media|post|term.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return mixed
	 */
	public static function map_value( $value, $kind, $source_blog, $target_blog ) {
		if ( is_int( $value ) ) {
			return self::map_id( $kind, $value, $source_blog, $target_blog );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::map_value( $item, $kind, $source_blog, $target_blog );
			}
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( preg_match( '/^\d+$/', $value ) ) {
			return (string) self::map_id( $kind, (int) $value, $source_blog, $target_blog );
		}
		if ( preg_match( '/^(\d+\s*,\s*)+\d+$/', $value ) ) {
			return implode(
				',',
				array_map(
					function ( $id ) use ( $kind, $source_blog, $target_blog ) {
						return self::map_id( $kind, (int) trim( $id ), $source_blog, $target_blog );
					},
					explode( ',', $value )
				)
			);
		}
		// "page,123" or "category,5,6" (the link pickers of Enfold): a post, or terms.
		if ( preg_match( '/^([a-z][\w\-]*),(\d+(?:,\d+)*)$/', $value, $pick ) && 'manually' !== $pick[1] ) {
			$is_term = (bool) preg_match( '/cat|tag|tax|_entries$/', $pick[1] ) || taxonomy_exists( $pick[1] );
			return $pick[1] . ',' . self::map_value( $pick[2], $is_term ? 'term' : 'post', $source_blog, $target_blog );
		}
		// Images written with their size (Cornerstone, with or without a prefix) or after an
		// address and a hash (BeTheme).
		return (string) preg_replace_callback(
			'/^((?:[a-z]+\|)?)(\d+)(:[\w\-]+)$|^(.*#)(\d+)$/i',
			function ( $m ) use ( $kind, $source_blog, $target_blog ) {
				if ( isset( $m[5] ) && '' !== $m[5] ) {
					return $m[4] . self::map_id( $kind, (int) $m[5], $source_blog, $target_blog );
				}
				return $m[1] . self::map_id( $kind, (int) $m[2], $source_blog, $target_blog ) . $m[3];
			},
			$value
		);
	}

	/**
	 * Maps the IDs in the data of a builder.
	 *
	 * @param array $builder     Definition.
	 * @param mixed $data        Data.
	 * @param int   $source_blog Source site.
	 * @param int   $target_blog Target site.
	 * @return mixed
	 */
	private static function map_data( array $builder, $data, $source_blog, $target_blog ) {
		// {id, url} objects: an image wherever it is.
		if ( $builder['media_pairs'] ) {
			$data = self::map_pairs( $data, $source_blog, $target_blog );
		}

		return self::walk(
			$data,
			function ( $value, $key ) use ( $builder, $source_blog, $target_blog ) {
				if ( '' !== $builder['media_match'] && is_string( $value ) && preg_match( $builder['media_match'], $value ) ) {
					return self::map_value( $value, 'media', $source_blog, $target_blog );
				}
				foreach ( array(
					'media' => $builder['media_keys'],
					'post'  => $builder['post_keys'],
					'term'  => $builder['term_keys'],
				) as $kind => $keys ) {
					if ( in_array( $key, (array) $keys, true ) ) {
						return self::map_value( $value, $kind, $source_blog, $target_blog );
					}
				}
				return null;
			}
		);
	}

	/**
	 * Maps every {id, url} object of some data to the copy of its image.
	 *
	 * @param mixed $data        Data.
	 * @param int   $source_blog Source site.
	 * @param int   $target_blog Target site.
	 * @return mixed
	 */
	private static function map_pairs( $data, $source_blog, $target_blog ) {
		if ( is_array( $data ) ) {
			if ( isset( $data['id'], $data['url'] ) && is_numeric( $data['id'] ) && (int) $data['id'] > 0 ) {
				$mapped = self::map_id( 'media', (int) $data['id'], $source_blog, $target_blog );
				if ( $mapped !== (int) $data['id'] ) {
					$data['id'] = is_string( $data['id'] ) ? (string) $mapped : $mapped;
				}
				return $data;
			}
			foreach ( $data as $key => $value ) {
				$data[ $key ] = self::map_pairs( $value, $source_blog, $target_blog );
			}
		} elseif ( is_object( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data->$key = self::map_pairs( $value, $source_blog, $target_blog );
			}
		}

		return $data;
	}

	/**
	 * Data of a clone: the IDs of the builders point to the target site, and their caches stay
	 * out.
	 *
	 * @param array $data        Post, meta and terms of the source post.
	 * @param int   $source_blog Source site.
	 * @param int   $post_id     Source post.
	 * @param int   $target_blog Target site.
	 * @param array $args        Clone arguments.
	 * @return array
	 */
	public static function clone_data( $data, $source_blog, $post_id, $target_blog, $args = array() ) {
		unset( $post_id, $args );
		if ( ! is_array( $data ) || empty( $data['meta'] ) || ! is_array( $data['meta'] ) ) {
			return $data;
		}

		foreach ( self::all() as $builder ) {
			foreach ( (array) $builder['caches'] as $cache ) {
				foreach ( array_keys( $data['meta'] ) as $key ) {
					if ( $key === $cache || ( '*' === substr( $cache, -1 ) && 0 === strpos( $key, substr( $cache, 0, -1 ) ) ) ) {
						unset( $data['meta'][ $key ] );
					}
				}
			}
			foreach ( $builder['metas'] as $meta => $format ) {
				if ( empty( $data['meta'][ $meta ] ) || 'html' === $format ) {
					continue;
				}
				foreach ( $data['meta'][ $meta ] as $index => $value ) {
					$decoded = self::decode( $value, $format );
					if ( null === $decoded ) {
						continue;
					}
					if ( 0 === strpos( $format, 'json_in:' ) || 'brizy' === $format ) {
						$decoded['inner'] = self::map_data( $builder, $decoded['inner'], (int) $source_blog, (int) $target_blog );
					} else {
						$decoded = self::map_data( $builder, $decoded, (int) $source_blog, (int) $target_blog );
					}
					$data['meta'][ $meta ][ $index ] = 'array' === $format && ! is_array( $decoded ) ? $value : self::encode( $decoded, $format );
				}
			}
			if ( '' !== $builder['field'] && ! empty( $data['post'][ $builder['field'] ] ) ) {
				$decoded = self::decode( $data['post'][ $builder['field'] ], 'json' );
				if ( null !== $decoded ) {
					$data['post'][ $builder['field'] ] = self::encode( self::map_data( $builder, $decoded, (int) $source_blog, (int) $target_blog ), 'json' );
				}
			}
		}

		return $data;
	}

	/**
	 * Content of a clone: the IDs in the attributes of the shortcodes of the builders point to
	 * the target site.
	 *
	 * @param string $content     Content.
	 * @param array  $source      Source post.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return string
	 */
	public static function clone_content( $content, $source, $source_blog, $target_blog ) {
		unset( $source );
		foreach ( self::all() as $builder ) {
			if ( '' === $builder['shortcodes'] || ! ( $builder['media_keys'] || $builder['post_keys'] || $builder['term_keys'] ) ) {
				continue;
			}
			$tags = self::shortcode_tags( $builder, $content );
			for ( $index = count( $tags ) - 1; $index >= 0; $index-- ) {
				$tag = $tags[ $index ];
				$raw = $tag['raw'];
				foreach ( $tag['attributes'] as $name => $value ) {
					foreach ( array(
						'media' => $builder['media_keys'],
						'post'  => $builder['post_keys'],
						'term'  => $builder['term_keys'],
					) as $kind => $keys ) {
						// "tag.attribute": that attribute of that shortcode only.
						if ( in_array( $name, (array) $keys, true ) || in_array( $tag['tag'] . '.' . $name, (array) $keys, true ) ) {
							$raw = str_replace( $name . '="' . $value . '"', $name . '="' . self::map_value( $value, $kind, (int) $source_blog, (int) $target_blog ) . '"', $raw );
						}
					}
				}
				if ( $raw !== $tag['raw'] ) {
					$content = substr_replace( $content, $raw, $tag['offset'], $tag['length'] );
				}
			}
		}

		return $content;
	}

	/*
	 * ------------------------------------------------------------------------------------------
	 * The references of the block editor and of Advanced Custom Fields.
	 * ------------------------------------------------------------------------------------------
	 */

	/**
	 * Synced patterns and navigation menus being cloned right now, "site:ID": a pattern inside
	 * itself is cloned once.
	 *
	 * @var array
	 */
	private static $cloning = array();

	/**
	 * Content of a clone: the synced patterns (wp:block) and the navigation menus
	 * (wp:navigation) it shows point to their translations on the target site, cloned there
	 * (linked, with the status of the original) when they have none yet; the links of a menu
	 * point to the translations of their pages and terms. Copied as they are, the IDs would
	 * show whatever pattern or menu has them on the target site. The template parts
	 * (wp:template-part) go by their slug, the same on every site.
	 *
	 * @param string $content     Content of the clone.
	 * @param array  $source      Source post, as an array.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site (the current one).
	 * @return string
	 */
	public static function clone_block_refs( $content, $source, $source_blog, $target_blog ) {
		unset( $source );
		if ( ! is_string( $content ) || false === strpos( $content, '<!-- wp:' ) ) {
			return $content;
		}
		$source_blog = (int) $source_blog;
		$target_blog = (int) $target_blog;

		$content = (string) preg_replace_callback(
			'/<!-- wp:(block|navigation|navigation-link|navigation-submenu) (\{.*?\}) (\/)?-->/s',
			function ( $found ) use ( $source_blog, $target_blog ) {
				$attributes = json_decode( $found[2], true );
				if ( ! is_array( $attributes ) ) {
					return $found[0];
				}
				if ( 'block' === $found[1] || 'navigation' === $found[1] ) {
					if ( empty( $attributes['ref'] ) || ! is_numeric( $attributes['ref'] ) ) {
						return $found[0];
					}
					$attributes['ref'] = self::clone_reference( (int) $attributes['ref'], 'block' === $found[1] ? 'wp_block' : 'wp_navigation', $source_blog, $target_blog );
				} else {
					if ( empty( $attributes['id'] ) || ! is_numeric( $attributes['id'] ) || ! isset( $attributes['kind'] ) || ! in_array( $attributes['kind'], array( 'post-type', 'taxonomy' ), true ) ) {
						return $found[0];
					}
					$kind        = 'taxonomy' === $attributes['kind'] ? 'term' : 'post';
					$translation = (int) APG_Multisite_Translations::get_translation( $source_blog, $kind, (int) $attributes['id'], $target_blog );
					if ( $translation ) {
						$attributes['id'] = $translation;
						$link             = 'term' === $kind ? get_term_link( $translation ) : get_permalink( $translation );
						if ( is_string( $link ) && '' !== $link ) {
							$attributes['url'] = $link;
						}
					} else {
						// Without a translation the link goes to the original, by its address:
						// with the ID, WordPress would look for that ID on this site.
						unset( $attributes['id'] );
					}
				}
				return '<!-- wp:' . $found[1] . ' ' . serialize_block_attributes( $attributes ) . ' ' . $found[3] . '-->';
			},
			$content
		);

		// The other IDs of the blocks (queries, page lists, WooCommerce); the links of the menus
		// are done above, with their addresses.
		return self::map_block_ids(
			$content,
			function ( $kind, $id ) use ( $source_blog, $target_blog ) {
				return self::clone_target_id( $kind, $id, $source_blog, $target_blog );
			},
			array( 'skip' => array( 'core/navigation-link', 'core/navigation-submenu' ) )
		);
	}

	/**
	 * The translation of a post or a term on the target site of a clone, or 0. A term without
	 * one is cloned there (linked), as the terms of the post are: a query or a product block
	 * keeps showing the same category.
	 *
	 * @param string $kind        post|term.
	 * @param int    $id          ID on the source site.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site (the current one).
	 * @return int
	 */
	private static function clone_target_id( $kind, $id, $source_blog, $target_blog ) {
		$mapped = (int) APG_Multisite_Translations::get_translation( $source_blog, $kind, (int) $id, $target_blog );
		if ( $mapped || 'term' !== $kind ) {
			return $mapped;
		}
		switch_to_blog( $source_blog );
		$term = get_term( (int) $id );
		restore_current_blog();
		if ( ! $term instanceof WP_Term || ! taxonomy_exists( $term->taxonomy ) ) {
			return 0;
		}
		$clone = APG_Multisite_Cloner::clone_term( $source_blog, (int) $id, $term->taxonomy, $target_blog );

		return is_wp_error( $clone ) ? 0 : (int) $clone;
	}

	/**
	 * Comments of the blocks that have attributes: namespace (with its slash), name, attributes
	 * and the slash of a void block. Serialized attributes never hold "-->".
	 */
	const BLOCK_COMMENT = '/<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+(\{.*?\})\s+(\/)?-->/s';

	/**
	 * IDs in the attributes of blocks: block => attribute (a path, with dots) => what it holds:
	 * post or term (an ID or a list of them), link (the ID of a link of a menu, a post or a term
	 * as its "kind" says), tax_query (taxonomy => term IDs, or include/exclude => taxonomy =>
	 * term IDs, as the Query block keeps them since WordPress 7.0) or objects:<key>:<kind> (a
	 * list of objects with the ID in that key).
	 */
	const BLOCK_IDS = array(
		'core/navigation-link'              => array( 'id' => 'link' ),
		'core/navigation-submenu'           => array( 'id' => 'link' ),
		'core/page-list'                    => array( 'parentPageID' => 'post' ),
		'core/query'                        => array(
			'query.exclude'  => 'post',
			'query.parents'  => 'post',
			'query.taxQuery' => 'tax_query',
		),
		'core/latest-posts'                 => array( 'categories' => 'objects:id:term' ),
		'woocommerce/single-product'        => array( 'productId' => 'post' ),
		'woocommerce/featured-product'      => array( 'productId' => 'post' ),
		'woocommerce/reviews-by-product'    => array( 'productId' => 'post' ),
		'woocommerce/handpicked-products'   => array( 'products' => 'post' ),
		'woocommerce/product-category'      => array( 'categories' => 'term' ),
		'woocommerce/product-best-sellers'  => array( 'categories' => 'term' ),
		'woocommerce/product-new'           => array( 'categories' => 'term' ),
		'woocommerce/product-on-sale'       => array( 'categories' => 'term' ),
		'woocommerce/product-top-rated'     => array( 'categories' => 'term' ),
		'woocommerce/product-tag'           => array( 'tags' => 'term' ),
		'woocommerce/products-by-attribute' => array( 'attributes' => 'objects:id:term' ),
		'woocommerce/featured-category'     => array( 'categoryId' => 'term' ),
		'woocommerce/reviews-by-category'   => array( 'categoryIds' => 'term' ),
		'woocommerce/product-collection'    => array(
			'query.exclude'                       => 'post',
			'query.parents'                       => 'post',
			'query.taxQuery'                      => 'tax_query',
			'query.woocommerceHandPickedProducts' => 'post',
			'query.woocommerceAttributes'         => 'objects:termId:term',
			'query.productReference'              => 'post',
		),
	);

	/**
	 * Keys that hold the ID of a post (or of an image) in any block, read when no rule of
	 * BLOCK_IDS covers them; only whole numbers, as the editor writes IDs.
	 */
	const BLOCK_POST_KEYS = array( 'id', 'ref', 'mediaId', 'imageId', 'attachmentId', 'postId', 'pageId', 'featuredImageId' );

	/**
	 * Keys that hold lists of IDs of posts (or images) in any block.
	 */
	const BLOCK_POST_LISTS = array( 'ids', 'mediaIds' );

	/**
	 * Keys that hold the ID of a term in any block.
	 */
	const BLOCK_TERM_KEYS = array( 'termId', 'categoryId', 'tagId' );

	/**
	 * Maps the IDs in the attributes of the blocks of a content, comment by comment: only the
	 * comments whose IDs change are written again, so the rest of the content keeps its bytes.
	 * Shared by the clones (translations) and the merges of the stagings.
	 *
	 * @param string   $content Content.
	 * @param callable $map     Receives kind (post|term) and ID; returns the ID on the target,
	 *                          or 0 when there is none: a list leaves it out, a single ID stays.
	 * @param array    $args    {
	 *     Optional. How to map.
	 *
	 *     @type bool     $generic Whether the keys any block uses (BLOCK_POST_KEYS…) are mapped
	 *                             too, besides the rules of BLOCK_IDS.
	 *     @type string[] $skip    Blocks left as they are.
	 *     @type callable $outside Receives each piece of the content between the comments and
	 *                             returns it mapped.
	 * }
	 * @return string
	 */
	public static function map_block_ids( $content, callable $map, array $args = array() ) {
		$args    = wp_parse_args(
			$args,
			array(
				'generic' => false,
				'skip'    => array(),
				'outside' => null,
			)
		);
		$outside = is_callable( $args['outside'] ) ? $args['outside'] : null;
		if ( ! is_string( $content ) || ! preg_match_all( self::BLOCK_COMMENT, $content, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return $outside ? (string) call_user_func( $outside, (string) $content ) : $content;
		}

		$out = '';
		$at  = 0;
		foreach ( $found as $match ) {
			$between = substr( $content, $at, $match[0][1] - $at );
			$out    .= $outside ? (string) call_user_func( $outside, $between ) : $between;
			$at      = $match[0][1] + strlen( $match[0][0] );

			$name       = ( '' !== $match[1][0] ? $match[1][0] : 'core/' ) . $match[2][0];
			$attributes = json_decode( $match[3][0], true );
			if ( ! is_array( $attributes ) || in_array( $name, (array) $args['skip'], true ) ) {
				$out .= $match[0][0];
				continue;
			}
			$mapped = self::map_block_attrs( $name, $attributes, $map, (bool) $args['generic'] );
			if ( $mapped === $attributes ) {
				$out .= $match[0][0];
				continue;
			}
			$void = isset( $match[4] ) && '/' === $match[4][0] ? '/' : '';
			$out .= '<!-- wp:' . $match[1][0] . $match[2][0] . ' ' . ( $mapped ? serialize_block_attributes( $mapped ) . ' ' : '' ) . $void . '-->';
		}
		$tail = substr( $content, $at );

		return $out . ( $outside ? (string) call_user_func( $outside, $tail ) : $tail );
	}

	/**
	 * Rules of the IDs in the attributes of blocks.
	 *
	 * @return array As BLOCK_IDS.
	 */
	private static function block_id_rules() {
		/**
		 * Filters where the blocks keep IDs of posts and terms, mapped when a post is cloned or
		 * translated and when a staging is merged.
		 *
		 * @since 2.2.0
		 *
		 * @param array $rules Block => attribute (path with dots) => post|term|link|tax_query|
		 *                     objects:<key>:<post|term>.
		 */
		return (array) apply_filters( 'apg_multisite_block_id_rules', self::BLOCK_IDS );
	}

	/**
	 * Maps the IDs in the attributes of a block.
	 *
	 * @param string   $name       Block, with its namespace.
	 * @param array    $attributes Attributes.
	 * @param callable $map        As in map_block_ids().
	 * @param bool     $generic    Whether the keys any block uses are mapped too.
	 * @return array
	 */
	public static function map_block_attrs( $name, array $attributes, callable $map, $generic = false ) {
		$rules = self::block_id_rules();
		$done  = array();
		foreach ( isset( $rules[ $name ] ) ? (array) $rules[ $name ] : array() as $where => $what ) {
			$path  = explode( '.', (string) $where );
			$value = self::get( $attributes, $path );
			if ( null === $value ) {
				continue;
			}
			$done[] = (string) $where;
			if ( 'link' === $what ) {
				$kind = isset( $attributes['kind'] ) ? $attributes['kind'] : '';
				if ( ! is_numeric( $value ) || ! in_array( $kind, array( 'post-type', 'taxonomy' ), true ) ) {
					continue;
				}
				$id = (int) call_user_func( $map, 'taxonomy' === $kind ? 'term' : 'post', (int) $value );
				if ( $id ) {
					$attributes = self::set( $attributes, $path, is_string( $value ) ? (string) $id : $id );
				} elseif ( 1 === count( $path ) ) {
					// With an ID of another site, WordPress would look for it on this one.
					unset( $attributes[ $path[0] ] );
				}
				continue;
			}
			$attributes = self::set( $attributes, $path, self::map_block_value( $value, (string) $what, $map ) );
		}

		if ( ! $generic ) {
			return $attributes;
		}

		return self::walk(
			$attributes,
			function ( $value, $key, $path ) use ( $map, $done ) {
				if ( ! is_int( $value ) || $value <= 0 ) {
					return null;
				}
				$where = implode( '.', $path );
				foreach ( $done as $rule ) {
					if ( $where === $rule || 0 === strpos( $where, $rule . '.' ) ) {
						return null;
					}
				}
				$parent = count( $path ) > 1 ? (string) $path[ count( $path ) - 2 ] : '';
				if ( in_array( $key, self::BLOCK_TERM_KEYS, true ) ) {
					$kind = 'term';
				} elseif ( in_array( $key, self::BLOCK_POST_KEYS, true ) || ( is_int( end( $path ) ) && in_array( $parent, self::BLOCK_POST_LISTS, true ) ) ) {
					$kind = 'post';
				} else {
					return null;
				}
				$id = (int) call_user_func( $map, $kind, $value );
				return $id ? $id : null;
			}
		);
	}

	/**
	 * Maps a value of an attribute of a block that holds IDs.
	 *
	 * @param mixed    $value Value.
	 * @param string   $what  post|term|tax_query|objects:<key>:<kind>.
	 * @param callable $map   As in map_block_ids().
	 * @return mixed
	 */
	private static function map_block_value( $value, $what, callable $map ) {
		if ( 'tax_query' === $what ) {
			if ( ! is_array( $value ) ) {
				return $value;
			}
			$nested = ! array_diff( array_keys( $value ), array( 'include', 'exclude' ) );
			foreach ( $value as $key => $terms ) {
				if ( ! is_array( $terms ) ) {
					continue;
				}
				if ( $nested ) {
					foreach ( $terms as $taxonomy => $ids ) {
						$value[ $key ][ $taxonomy ] = self::map_block_value( $ids, 'term', $map );
					}
				} else {
					$value[ $key ] = self::map_block_value( $terms, 'term', $map );
				}
			}
			return $value;
		}

		if ( 0 === strpos( $what, 'objects:' ) ) {
			$parts = explode( ':', $what );
			if ( 3 !== count( $parts ) || ! is_array( $value ) ) {
				return $value;
			}
			$list = array_keys( $value ) === range( 0, count( $value ) - 1 );
			foreach ( $value as $index => $item ) {
				if ( ! is_array( $item ) || ! isset( $item[ $parts[1] ] ) || ! is_numeric( $item[ $parts[1] ] ) ) {
					continue;
				}
				$id = (int) call_user_func( $map, $parts[2], (int) $item[ $parts[1] ] );
				if ( $id ) {
					$value[ $index ][ $parts[1] ] = is_string( $item[ $parts[1] ] ) ? (string) $id : $id;
				} else {
					unset( $value[ $index ] );
				}
			}
			return $list ? array_values( $value ) : $value;
		}

		if ( is_array( $value ) ) {
			$list = array_keys( $value ) === range( 0, count( $value ) - 1 );
			foreach ( $value as $index => $item ) {
				if ( ! is_numeric( $item ) ) {
					continue;
				}
				$id = (int) call_user_func( $map, $what, (int) $item );
				if ( $id ) {
					$value[ $index ] = is_string( $item ) ? (string) $id : $id;
				} else {
					// An ID of another site would point to something else on this one.
					unset( $value[ $index ] );
				}
			}
			return $list ? array_values( $value ) : $value;
		}

		if ( is_numeric( $value ) && (int) $value > 0 ) {
			$id = (int) call_user_func( $map, $what, (int) $value );
			if ( $id ) {
				return is_string( $value ) ? (string) $id : $id;
			}
		}
		// A comma-separated list ("1,2,3").
		if ( is_string( $value ) && preg_match( '/^\d+(\s*,\s*\d+)+$/', $value ) ) {
			return implode( ',', array_filter( array_map( 'strval', self::map_block_value( array_map( 'intval', explode( ',', $value ) ), $what, $map ) ) ) );
		}

		return $value;
	}

	/**
	 * The translation of a synced pattern or a navigation menu on the target site, cloned there
	 * when it has none yet.
	 *
	 * @param int    $id          Pattern or menu on the source site.
	 * @param string $type        wp_block|wp_navigation.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return int Pattern or menu on the target site; the same ID when it cannot be cloned.
	 */
	private static function clone_reference( $id, $type, $source_blog, $target_blog ) {
		$translation = (int) APG_Multisite_Translations::get_translation( $source_blog, 'post', $id, $target_blog );
		$key         = $source_blog . ':' . $id;
		if ( $translation || isset( self::$cloning[ $key ] ) ) {
			return $translation ? $translation : $id;
		}

		switch_to_blog( $source_blog );
		$exists = get_post_type( $id ) === $type;
		restore_current_blog();
		if ( ! $exists ) {
			return $id;
		}

		self::$cloning[ $key ] = true;
		$clone                 = APG_Multisite_Cloner::clone_post(
			$source_blog,
			$id,
			$target_blog,
			array(
				'link'   => true,
				'status' => 'same',
			)
		);
		unset( self::$cloning[ $key ] );

		return is_wp_error( $clone ) || ! $clone ? $id : (int) $clone;
	}

	/**
	 * Types of fields of Advanced Custom Fields whose value is an ID: media, post or term.
	 */
	const ACF_IDS = array(
		'image'        => 'media',
		'file'         => 'media',
		'gallery'      => 'media',
		'relationship' => 'post',
		'post_object'  => 'post',
		'page_link'    => 'post',
		'taxonomy'     => 'term',
	);

	/**
	 * Data of a clone: the images, files, galleries, relationships, posts and terms that the
	 * fields of Advanced Custom Fields keep point to their copies and translations on the
	 * target site, also inside repeaters, flexible contents and groups (each value keeps the key
	 * of its field next to it, "_name" => "field_…"). A post or a term without a translation
	 * there is left out: its ID would be another one on that site.
	 *
	 * @param array $data        Post, meta and terms of the source post.
	 * @param int   $source_blog Source site.
	 * @param int   $post_id     Source post.
	 * @param int   $target_blog Target site.
	 * @param array $args        Clone arguments.
	 * @return array
	 */
	public static function clone_acf( $data, $source_blog, $post_id, $target_blog, $args = array() ) {
		unset( $post_id );
		// A clone that keeps the IDs (a conversion from WPML or Polylang) keeps them here too.
		if ( ! is_array( $data ) || empty( $data['meta'] ) || ! is_array( $data['meta'] ) || ! empty( $args['keep_id'] ) ) {
			return $data;
		}

		$fields = array();
		foreach ( $data['meta'] as $key => $values ) {
			$field = isset( $data['meta'][ '_' . $key ][0] ) ? $data['meta'][ '_' . $key ][0] : '';
			if ( is_string( $field ) && 0 === strpos( $field, 'field_' ) ) {
				$fields[ $key ] = $field;
			}
		}
		if ( ! $fields ) {
			return $data;
		}

		$types = self::acf_types( array_values( array_unique( $fields ) ), (int) $source_blog );
		foreach ( $fields as $key => $field ) {
			if ( empty( $types[ $field ] ) || ! isset( self::ACF_IDS[ $types[ $field ] ] ) ) {
				continue;
			}
			foreach ( $data['meta'][ $key ] as $index => $value ) {
				$data['meta'][ $key ][ $index ] = self::map_acf( $value, self::ACF_IDS[ $types[ $field ] ], (int) $source_blog, (int) $target_blog );
			}
		}

		return $data;
	}

	/**
	 * Types of some fields of Advanced Custom Fields, read on the source site: from the fields
	 * saved in its database, or from Advanced Custom Fields itself for those registered in PHP or
	 * JSON.
	 *
	 * @param string[] $keys        Field keys.
	 * @param int      $source_blog Source site.
	 * @return array Key => type.
	 */
	private static function acf_types( array $keys, $source_blog ) {
		$types = array();
		switch_to_blog( $source_blog );
		foreach ( get_posts(
			array(
				'post_type'     => 'acf-field',
				'post_status'   => 'any',
				'post_name__in' => $keys,
				'numberposts'   => count( $keys ),
			)
		) as $field ) {
			$settings = maybe_unserialize( $field->post_content );
			if ( is_array( $settings ) && isset( $settings['type'] ) ) {
				$types[ $field->post_name ] = (string) $settings['type'];
			}
		}
		if ( function_exists( 'acf_get_field' ) ) {
			foreach ( array_diff( $keys, array_keys( $types ) ) as $key ) {
				$field = acf_get_field( $key );
				if ( is_array( $field ) && isset( $field['type'] ) ) {
					$types[ $key ] = (string) $field['type'];
				}
			}
		}
		restore_current_blog();

		return $types;
	}

	/**
	 * Maps the value of a field of Advanced Custom Fields: an ID or a list of them. What is not
	 * an ID (the address of a page link) stays.
	 *
	 * @param mixed  $value       Value.
	 * @param string $kind        media|post|term.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return mixed The value, '' when its ID has no equivalent.
	 */
	private static function map_acf( $value, $kind, $source_blog, $target_blog ) {
		if ( is_array( $value ) ) {
			$mapped = array();
			foreach ( $value as $item ) {
				$item = self::map_acf( $item, $kind, $source_blog, $target_blog );
				if ( '' !== $item ) {
					$mapped[] = $item;
				}
			}
			return $mapped;
		}
		if ( ! is_numeric( $value ) || (int) $value <= 0 ) {
			return $value;
		}
		$id = 'media' === $kind
			? APG_Multisite_Media_Mapper::get_equivalent( $source_blog, (int) $value, $target_blog )
			: APG_Multisite_Translations::get_translation( $source_blog, $kind, (int) $value, $target_blog );
		if ( ! $id ) {
			return '';
		}

		return is_int( $value ) ? (int) $id : (string) $id;
	}
}
