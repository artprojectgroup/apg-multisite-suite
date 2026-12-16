<?php
/**
 * Machine translation: translating a post.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A job of the queue for a post: the translation gets the content of its original (a duplicate
 * when it does not exist yet, an update when the original changed), and then its texts are
 * translated in place, on its own site, where every ID already points to that site.
 *
 * The texts are those of WordPress (title, excerpt, content), the SEO fields of Yoast SEO and
 * Rank Math, the custom fields chosen to be translated, those of WooCommerce, and the ones each
 * page builder adds through the apg_multisite_mt_post_fields filter. The slug follows the
 * translated title. The terms and the media of the post that came with it are translated too.
 *
 * What was written is remembered by its hash: a translation edited by hand afterwards is never
 * overwritten by an update of its original, only marked as needing one.
 */
final class APG_Multisite_MT_Post {

	/**
	 * Meta of a translation made by machine: provider, date and hash of what was written.
	 */
	const META = '_apg_multisite_mt';

	/**
	 * SEO fields that are texts.
	 */
	const SEO_META = array(
		'_yoast_wpseo_title',
		'_yoast_wpseo_metadesc',
		'_yoast_wpseo_focuskw',
		'_yoast_wpseo_opengraph-title',
		'_yoast_wpseo_opengraph-description',
		'_yoast_wpseo_twitter-title',
		'_yoast_wpseo_twitter-description',
		'_yoast_wpseo_bctitle',
		'rank_math_title',
		'rank_math_description',
		'rank_math_focus_keyword',
		'rank_math_facebook_title',
		'rank_math_facebook_description',
		'rank_math_twitter_title',
		'rank_math_twitter_description',
		'rank_math_breadcrumb_title',
		'_seopress_titles_title',
		'_seopress_titles_desc',
		'_aioseo_title',
		'_aioseo_description',
		'_aioseo_og_title',
		'_aioseo_og_description',
		'_aioseo_twitter_title',
		'_aioseo_twitter_description',
	);

	/**
	 * AIOSEO shows its own table, not these metas: meta => column of {prefix}aioseo_posts.
	 */
	const AIOSEO_COLUMNS = array(
		'_aioseo_title'               => 'title',
		'_aioseo_description'         => 'description',
		'_aioseo_og_title'            => 'og_title',
		'_aioseo_og_description'      => 'og_description',
		'_aioseo_twitter_title'       => 'twitter_title',
		'_aioseo_twitter_description' => 'twitter_description',
	);

	/**
	 * Whether this request is writing a translation: its saves must not start other jobs.
	 *
	 * @var bool
	 */
	private static $writing = false;

	/**
	 * Whether the last translate_in_place() wrote the translated texts.
	 *
	 * @var bool
	 */
	private static $applied = false;

	/**
	 * Whether a translation is being written now.
	 *
	 * @return bool
	 */
	public static function is_writing() {
		return self::$writing;
	}

	/**
	 * Runs a job.
	 *
	 * @param array $job Row of the queue.
	 * @return int|array|WP_Error ID of the translation; an array with a message when nothing had
	 *                            to be done; or why it failed.
	 */
	public static function run( array $job ) {
		$source_blog = (int) $job['source_blog'];
		$source_id   = (int) $job['source_id'];
		$target_blog = (int) $job['target_blog'];

		if ( ! get_site( $source_blog ) || ! get_site( $target_blog ) ) {
			return new WP_Error( 'apg_multisite_mt_gone', __( 'The site of the original or of the translation no longer exists.', 'apg-multisite-suite' ) );
		}
		switch_to_blog( $source_blog );
		$source = get_post( $source_id );
		restore_current_blog();
		if ( ! $source || 'trash' === $source->post_status ) {
			return new WP_Error( 'apg_multisite_mt_gone', __( 'The original is no longer there.', 'apg-multisite-suite' ) );
		}
		if ( ! APG_Multisite_MT::for_site( $target_blog ) ) {
			return new WP_Error( 'apg_multisite_mt_none', __( 'No provider is set up to translate into this language.', 'apg-multisite-suite' ) );
		}

		$target_id = (int) APG_Multisite_Translations::get_translation( $source_blog, 'post', $source_id, $target_blog );
		$options   = APG_Multisite::instance()->get_module( 'content' )->get_options();

		self::$writing = true;
		if ( ! $target_id ) {
			// Only what this version duplicates: in the free one, simple products and not the rest.
			if ( class_exists( 'APG_Multisite_Products_Module' ) && ! APG_Multisite_Products_Module::can_duplicate( $source_blog, $source_id ) ) {
				self::$writing = false;
				return new WP_Error( 'apg_multisite_mt_product', __( 'This type of product cannot be duplicated as a translation.', 'apg-multisite-suite' ) );
			}
			$target_id = APG_Multisite_Translate_Site::duplicate( $source_blog, $source_id, $target_blog, $options['status'] );
			if ( is_wp_error( $target_id ) ) {
				self::$writing = false;
				return $target_id;
			}
		} elseif ( in_array( $job['mode'], array( 'update', 'force' ), true ) ) {
			// Asked by hand (force) it is translated again whatever it has; by itself, never over
			// a translation someone edited.
			if ( 'update' === $job['mode'] && self::edited_by_hand( $target_blog, $target_id ) ) {
				self::$writing = false;
				return array( 'message' => __( 'The translation was edited by hand: it was not overwritten, and it shows that its original changed.', 'apg-multisite-suite' ) );
			}
			// Asked by hand, it is written over only by whoever may edit it there. The automatic
			// update follows the setting of the network, as the rest of the synchronisation.
			if ( 'force' === $job['mode'] ) {
				switch_to_blog( $target_blog );
				$allowed = current_user_can( 'edit_post', (int) $target_id );
				restore_current_blog();
				if ( ! $allowed ) {
					self::$writing = false;
					return new WP_Error( 'forbidden', __( 'Sorry, you are not allowed to edit that translation.', 'apg-multisite-suite' ) );
				}
			}
			// The original is written over the translation and then translated: if the provider
			// fails, the translation goes back to what it was, so it never shows the text of the
			// original nor counts as edited by hand.
			$before  = self::snapshot( $target_blog, (int) $target_id );
			$updated = APG_Multisite_Cloner::clone_post( $source_blog, $source_id, $target_blog, array( 'into' => $target_id ) );
			if ( is_wp_error( $updated ) ) {
				self::restore( $target_blog, (int) $target_id, $before );
				self::$writing = false;
				return $updated;
			}
		} else {
			// A translation that appeared after the job was queued (or the unfinished copy it was
			// queued for): written over only by whoever may edit it there.
			switch_to_blog( $target_blog );
			$allowed = current_user_can( 'edit_post', (int) $target_id );
			restore_current_blog();
			if ( ! $allowed ) {
				self::$writing = false;
				return new WP_Error( 'forbidden', __( 'Sorry, you are not allowed to edit that translation.', 'apg-multisite-suite' ) );
			}
			// The retry of a job whose texts were already translated and written (the terms or
			// the media failed after): its texts are in the target language now, and sending them
			// again would translate a translation and pay for it. Only the rest is done.
			if ( ! self::edited_by_hand( $target_blog, (int) $target_id ) ) {
				self::$writing = false;
				switch_to_blog( $target_blog );
				$post          = get_post( (int) $target_id );
				self::$writing = true;
				$related       = $post ? self::translate_related( $post, $source_blog ) : true;
				self::$writing = false;
				restore_current_blog();
				return is_wp_error( $related ) ? $related : (int) $target_id;
			}
		}
		self::$writing = false;

		self::$applied = false;
		$result        = self::translate_in_place( $source_blog, $source_id, $target_blog, (int) $target_id );
		// Only when the texts were not written: an error with the terms or the media comes after.
		if ( is_wp_error( $result ) && isset( $before ) && ! self::$applied ) {
			self::$writing = true;
			self::restore( $target_blog, (int) $target_id, $before );
			self::$writing = false;
		}

		return is_wp_error( $result ) ? $result : (int) $target_id;
	}

	/**
	 * The options of an attribute of the product itself, as WooCommerce reads them.
	 *
	 * @param string $value Value of the attribute: options separated by «|».
	 * @return string[]
	 */
	private static function options( $value ) {
		return array_values( array_filter( array_map( 'trim', explode( '|', $value ) ), 'strlen' ) );
	}

	/**
	 * Writes the translated names and options of the attributes of a product of its own, and
	 * takes its variations and its default choice along: they keep the attribute by its name
	 * and the option by its text, so a translation that left them behind would leave every
	 * variation without the option it sells.
	 *
	 * @param int   $product_id Product, on the current site.
	 * @param array $names      Attribute key => translated name.
	 * @param array $options    Attribute key => (index => translated option).
	 */
	private static function apply_attributes( $product_id, array $names, array $options ) {
		$attributes = get_post_meta( $product_id, '_product_attributes', true );
		if ( ! is_array( $attributes ) ) {
			return;
		}
		$variations = get_children(
			array(
				'post_parent' => $product_id,
				'post_type'   => 'product_variation',
				'post_status' => 'any',
				'fields'      => 'ids',
			)
		);
		$defaults   = get_post_meta( $product_id, '_default_attributes', true );
		$defaults   = is_array( $defaults ) ? $defaults : array();
		$result     = array();

		foreach ( $attributes as $key => $attribute ) {
			if ( ! empty( $attribute['is_taxonomy'] ) || ( ! isset( $names[ $key ] ) && ! isset( $options[ $key ] ) ) ) {
				$result[ $key ] = $attribute;
				continue;
			}

			// Each option keeps its translation only when it is still one option and no other
			// option took the same: otherwise two variations would be told apart by nothing.
			$old = self::options( (string) $attribute['value'] );
			$new = array();
			$map = array();
			foreach ( $old as $index => $option ) {
				$text = isset( $options[ $key ][ $index ] ) ? trim( str_replace( '|', '', (string) $options[ $key ][ $index ] ) ) : '';
				if ( '' === $text || in_array( $text, $new, true ) ) {
					$text = $option;
				}
				$new[]          = $text;
				$map[ $option ] = $text;
			}

			// The key is the name WooCommerce sanitizes: it changes with the name, unless another
			// attribute already has it.
			$name    = isset( $names[ $key ] ) && '' !== trim( (string) $names[ $key ] ) ? trim( (string) $names[ $key ] ) : (string) $attribute['name'];
			$new_key = sanitize_title( $name );
			if ( '' === $new_key || ( $new_key !== $key && ( isset( $attributes[ $new_key ] ) || isset( $result[ $new_key ] ) ) ) ) {
				$name    = (string) $attribute['name'];
				$new_key = $key;
			}

			$attribute['name']  = $name;
			$attribute['value'] = implode( ' ' . WC_DELIMITER . ' ', $new );
			$result[ $new_key ] = $attribute;

			foreach ( $variations as $variation ) {
				$meta = 'attribute_' . $key;
				if ( ! metadata_exists( 'post', $variation, $meta ) ) {
					continue;
				}
				$chosen = (string) get_post_meta( $variation, $meta, true );
				$value  = self::translated_option( $chosen, $map );
				if ( $new_key !== $key ) {
					delete_post_meta( $variation, $meta );
				}
				update_post_meta( $variation, 'attribute_' . $new_key, wp_slash( $value ) );
			}
			if ( isset( $defaults[ $key ] ) ) {
				$value = self::translated_option( (string) $defaults[ $key ], $map );
				unset( $defaults[ $key ] );
				$defaults[ $new_key ] = $value;
			}
		}

		update_post_meta( $product_id, '_product_attributes', $result );
		update_post_meta( $product_id, '_default_attributes', $defaults );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}
	}

	/**
	 * The translation of the option a variation uses. «Any» (empty) stays any; WooCommerce has
	 * also kept options sanitized, so they are matched both ways.
	 *
	 * @param string $chosen Option of the variation.
	 * @param array  $map    Option => translation.
	 * @return string
	 */
	private static function translated_option( $chosen, array $map ) {
		if ( '' === $chosen ) {
			return '';
		}
		if ( isset( $map[ $chosen ] ) ) {
			return $map[ $chosen ];
		}
		foreach ( $map as $option => $text ) {
			if ( sanitize_title( $option ) === $chosen ) {
				return $text;
			}
		}

		return $chosen;
	}

	/**
	 * What a translation has before the original is written over it: its texts, its fields, its
	 * terms and the date it was last brought up to date.
	 *
	 * @param int $blog_id Site.
	 * @param int $post_id Translation.
	 * @return array
	 */
	private static function snapshot( $blog_id, $post_id ) {
		global $wpdb;

		switch_to_blog( (int) $blog_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The raw rows, so they go back byte for byte.
		$post = $wpdb->get_row( $wpdb->prepare( "SELECT post_title, post_content, post_excerpt, post_content_filtered FROM {$wpdb->posts} WHERE ID = %d", $post_id ), ARRAY_A );
		$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $post_id ), ARRAY_A );
		// phpcs:enable
		$terms = array();
		$type  = get_post_type( $post_id );
		foreach ( $type ? get_object_taxonomies( $type ) : array() as $taxonomy ) {
			$ids                = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
			$terms[ $taxonomy ] = is_wp_error( $ids ) ? null : array_map( 'intval', $ids );
		}
		restore_current_blog();

		$group = APG_Multisite_Translations::get_translations( $blog_id, 'post', $post_id );
		$link  = isset( $group[ (int) $blog_id ] ) ? $group[ (int) $blog_id ] : null;

		return array(
			'post'  => $post,
			'meta'  => $meta,
			'terms' => $terms,
			'link'  => $link ? array(
				'id'        => (int) $link->id,
				'origin_id' => $link->origin_id,
				'synced'    => $link->synced,
			) : null,
		);
	}

	/**
	 * Puts back what a translation had before an update that failed.
	 *
	 * @param int   $blog_id  Site.
	 * @param int   $post_id  Translation.
	 * @param array $snapshot What self::snapshot() kept.
	 */
	private static function restore( $blog_id, $post_id, array $snapshot ) {
		global $wpdb;

		if ( empty( $snapshot['post'] ) ) {
			return;
		}
		switch_to_blog( (int) $blog_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Rows written back as they were, without the hooks of an edit.
		$wpdb->update( $wpdb->posts, $snapshot['post'], array( 'ID' => $post_id ) );
		$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $post_id ) );
		foreach ( $snapshot['meta'] as $row ) {
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $post_id,
					'meta_key'   => $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A row put back.
					'meta_value' => $row['meta_value'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A row put back.
				)
			);
		}
		// phpcs:enable
		foreach ( $snapshot['terms'] as $taxonomy => $ids ) {
			if ( null !== $ids ) {
				wp_set_object_terms( $post_id, $ids, $taxonomy );
			}
		}
		wp_cache_delete( $post_id, 'post_meta' );
		clean_post_cache( $post_id );
		restore_current_blog();

		if ( $snapshot['link'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->update(
				APG_Multisite_Translations::table(),
				array(
					'origin_id' => $snapshot['link']['origin_id'],
					'synced'    => $snapshot['link']['synced'],
				),
				array( 'id' => $snapshot['link']['id'] )
			);
			APG_Multisite_Translations::flush();
		}
	}

	/**
	 * Translates a post that has the content of its original.
	 *
	 * @param int $source_blog Site of the original.
	 * @param int $source_id   Original.
	 * @param int $target_blog Site of the translation.
	 * @param int $target_id   Translation.
	 * @return true|WP_Error
	 */
	public static function translate_in_place( $source_blog, $source_id, $target_blog, $target_id ) {
		switch_to_blog( $target_blog );
		$post = get_post( $target_id );
		if ( ! $post ) {
			restore_current_blog();
			return new WP_Error( 'apg_multisite_mt_gone', __( 'The translation is no longer there.', 'apg-multisite-suite' ) );
		}
		$fields = self::fields( $post );
		restore_current_blog();

		$texts   = array();
		$formats = array();
		foreach ( $fields as $key => $field ) {
			$texts[ $key ]   = $field['text'];
			$formats[ $key ] = $field['format'];
		}
		$translated = APG_Multisite_MT_Engine::translate( $texts, $formats, $source_blog, $target_blog );
		if ( is_wp_error( $translated ) ) {
			return $translated;
		}

		switch_to_blog( $target_blog );
		self::$writing = true;
		self::apply( $post, $translated, $source_blog, $source_id );
		self::$applied = true;
		$related       = self::translate_related( $post, $source_blog );
		self::$writing = false;
		restore_current_blog();

		APG_Multisite_Translations::mark_synced( $target_blog, 'post', $target_id, $source_blog, $source_id );

		/**
		 * Fires after a post is translated by machine.
		 *
		 * @since 1.3.0
		 *
		 * @param int $target_blog Site of the translation.
		 * @param int $target_id   Translation.
		 * @param int $source_blog Site of the original.
		 * @param int $source_id   Original.
		 */
		do_action( 'apg_multisite_mt_post_translated', $target_blog, $target_id, $source_blog, $source_id );

		return is_wp_error( $related ) ? $related : true;
	}

	/**
	 * Texts of a post of the current site to translate.
	 *
	 * @param WP_Post $post Post.
	 * @return array Key => text, format (html|text).
	 */
	public static function fields( WP_Post $post ) {
		$fields = array(
			'post_title'   => array(
				'text'   => $post->post_title,
				'format' => 'text',
			),
			'post_excerpt' => array(
				'text'   => $post->post_excerpt,
				'format' => 'html',
			),
			'post_content' => array(
				'text'   => $post->post_content,
				'format' => 'html',
			),
		);

		foreach ( self::meta_keys( $post ) as $key ) {
			$value = get_post_meta( $post->ID, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$fields[ 'meta:' . $key ] = array(
					'text'   => $value,
					'format' => wp_strip_all_tags( $value ) === $value ? 'text' : 'html',
				);
			}
		}

		// WooCommerce: the values of the attributes of the product itself, not of a taxonomy.
		if ( 'product' === $post->post_type ) {
			$attributes = get_post_meta( $post->ID, '_product_attributes', true );
			foreach ( is_array( $attributes ) ? $attributes : array() as $slug => $attribute ) {
				if ( empty( $attribute['is_taxonomy'] ) ) {
					$fields[ 'attribute_name:' . $slug ]  = array(
						'text'   => (string) $attribute['name'],
						'format' => 'text',
					);
					// Option by option: the variations keep the option they use, and it has to be
					// told which translation is which.
					foreach ( self::options( (string) $attribute['value'] ) as $index => $option ) {
						$fields[ 'attribute_option:' . $slug . ':' . $index ] = array(
							'text'   => $option,
							'format' => 'text',
						);
					}
				}
			}
			foreach ( get_children(
				array(
					'post_parent' => $post->ID,
					'post_type'   => 'product_variation',
					'fields'      => 'ids',
				)
			) as $variation ) {
				$fields[ 'variation:' . (int) $variation ] = array(
					'text'   => (string) get_post_meta( (int) $variation, '_variation_description', true ),
					'format' => 'html',
				);
			}
		}

		/**
		 * Filters the texts of a post to translate. A page builder adds the texts of its own data
		 * here, with keys of its own, and writes them back in apg_multisite_mt_post_apply; it
		 * removes post_content when its content is built from that data.
		 *
		 * @since 1.3.0
		 *
		 * @param array   $fields Key => array( text, format html|text ).
		 * @param WP_Post $post   Post, on the current site.
		 */
		$fields = (array) apply_filters( 'apg_multisite_mt_post_fields', $fields, $post );

		return array_filter(
			$fields,
			function ( $field ) {
				return is_array( $field ) && isset( $field['text'] ) && '' !== trim( (string) $field['text'] );
			}
		);
	}

	/**
	 * Custom fields of a post that are translated: the SEO fields and those chosen in Content ->
	 * Custom fields.
	 *
	 * @param WP_Post $post Post.
	 * @return string[]
	 */
	private static function meta_keys( WP_Post $post ) {
		$options = APG_Multisite::instance()->get_module( 'content' )->get_options();
		$names   = array_merge( self::SEO_META, isset( $options['meta_translate'] ) ? (array) $options['meta_translate'] : array() );
		$keys    = array();
		foreach ( array_keys( (array) get_post_meta( $post->ID ) ) as $key ) {
			if ( APG_Multisite_Content_Module::matches_field( $key, $names ) ) {
				$keys[] = $key;
			}
		}

		/**
		 * Filters the custom fields of a post whose text is translated.
		 *
		 * @since 1.3.0
		 *
		 * @param string[] $keys Meta keys.
		 * @param WP_Post  $post Post.
		 */
		return (array) apply_filters( 'apg_multisite_mt_post_meta_keys', $keys, $post );
	}

	/**
	 * Writes the translated texts in the post of the current site.
	 *
	 * @param WP_Post $post        Post.
	 * @param array   $translated  Key => translation.
	 * @param int     $source_blog Site of the original.
	 * @param int     $source_id   Original.
	 */
	private static function apply( WP_Post $post, array $translated, $source_blog, $source_id ) {
		$update = array( 'ID' => $post->ID );
		foreach ( array( 'post_title', 'post_excerpt', 'post_content' ) as $key ) {
			if ( isset( $translated[ $key ] ) ) {
				$update[ $key ] = $translated[ $key ];
			}
		}

		// The slug follows the translated title while it is still the one of the original. Not in
		// the types nobody visits, nor in templates, template parts, menus and patterns: the
		// theme and the blocks find them by their slug.
		switch_to_blog( $source_blog );
		$source_slug = (string) get_post_field( 'post_name', $source_id );
		restore_current_blog();
		if ( isset( $translated['post_title'] ) && self::slug_follows_title( $post->post_type ) && ( '' === $post->post_name || $post->post_name === $source_slug || 0 === strpos( $post->post_name, $source_slug . '-' ) ) ) {
			$slug = sanitize_title( $translated['post_title'] );
			if ( '' !== $slug ) {
				$update['post_name'] = wp_unique_post_slug( $slug, $post->ID, 'publish' === $post->post_status ? 'publish' : 'draft', $post->post_type, $post->post_parent );
			}
		}
		wp_update_post( wp_slash( $update ) );

		$names   = array();
		$options = array();
		foreach ( $translated as $key => $value ) {
			if ( 0 === strpos( $key, 'meta:' ) ) {
				update_post_meta( $post->ID, substr( $key, 5 ), wp_slash( $value ) );
			} elseif ( 0 === strpos( $key, 'variation:' ) ) {
				update_post_meta( (int) substr( $key, 10 ), '_variation_description', wp_slash( $value ) );
			} elseif ( 0 === strpos( $key, 'attribute_name:' ) ) {
				$names[ substr( $key, 15 ) ] = $value;
			} elseif ( 0 === strpos( $key, 'attribute_option:' ) ) {
				$parts                                      = explode( ':', $key );
				$index                                      = (int) array_pop( $parts );
				$options[ implode( ':', array_slice( $parts, 1 ) ) ][ $index ] = $value;
			}
		}
		if ( $names || $options ) {
			self::apply_attributes( $post->ID, $names, $options );
		}
		self::apply_aioseo( $post->ID, $translated );

		/**
		 * Fires to write back the translated texts a page builder added in
		 * apg_multisite_mt_post_fields.
		 *
		 * @since 1.3.0
		 *
		 * @param int   $post_id    Post, on the current site.
		 * @param array $translated Key => translation.
		 */
		do_action( 'apg_multisite_mt_post_apply', $post->ID, $translated );

		clean_post_cache( $post->ID );
		update_post_meta(
			$post->ID,
			self::META,
			array(
				'provider' => APG_Multisite_MT::for_site( get_current_blog_id() ) ? APG_Multisite_MT::for_site( get_current_blog_id() )->id() : '',
				'date'     => current_time( 'mysql', true ),
				'hash'     => self::hash( $post->ID ),
			)
		);
	}

	/**
	 * Writes the translated AIOSEO texts in its table, which is what AIOSEO prints: it only moves
	 * the metas to the table with WPML.
	 *
	 * @param int   $post_id    Post, on the current site.
	 * @param array $translated Key => translation.
	 */
	private static function apply_aioseo( $post_id, array $translated ) {
		global $wpdb;

		$data = array();
		foreach ( self::AIOSEO_COLUMNS as $meta => $column ) {
			if ( isset( $translated[ 'meta:' . $meta ] ) ) {
				$data[ $column ] = (string) $translated[ 'meta:' . $meta ];
			}
		}
		$table = $wpdb->prefix . 'aioseo_posts';
		if ( ! $data || $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- AIOSEO's own table.
			return;
		}
		$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name.
		$data    = array_intersect_key( $data, array_flip( $columns ) );
		if ( ! $data ) {
			return;
		}
		$data['updated'] = current_time( 'mysql', true );
		$data            = array_intersect_key( $data, array_flip( $columns ) );
		$exists          = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name.
		if ( $exists ) {
			$wpdb->update( $table, $data, array( 'id' => $exists ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- AIOSEO's own table.
		} else {
			$data['post_id'] = (int) $post_id;
			if ( in_array( 'created', $columns, true ) ) {
				$data['created'] = $data['updated'] ?? current_time( 'mysql', true );
			}
			$wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- AIOSEO's own table.
		}
		wp_cache_delete( 'aioseo_post_' . (int) $post_id, 'aioseo' );
	}

	/**
	 * Types whose slug is how the theme or the blocks find them: it never follows the title.
	 */
	const FIXED_SLUG_TYPES = array( 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_block' );

	/**
	 * Whether the slug of a translation of a type follows its translated title.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	private static function slug_follows_title( $post_type ) {
		return ! in_array( $post_type, self::FIXED_SLUG_TYPES, true ) && post_type_exists( $post_type ) && is_post_type_viewable( $post_type );
	}

	/**
	 * Hash of what a translation shows: its title, excerpt, content and the data of its builders.
	 *
	 * @param int $post_id Post of the current site.
	 * @return string
	 */
	public static function hash( $post_id ) {
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}
		$texts = array();
		foreach ( self::fields( $post ) as $key => $field ) {
			if ( 0 !== strpos( $key, 'attribute_option:' ) ) {
				$texts[ $key ] = (string) $field['text'];
			}
		}
		// The options of an attribute count as its whole value, as before 2.0.6: the hashes kept
		// by earlier versions still match, so no translation turns into one edited by hand.
		if ( 'product' === $post->post_type ) {
			$attributes = get_post_meta( $post->ID, '_product_attributes', true );
			foreach ( is_array( $attributes ) ? $attributes : array() as $slug => $attribute ) {
				if ( empty( $attribute['is_taxonomy'] ) && '' !== trim( (string) $attribute['value'] ) ) {
					$texts[ 'attribute_value:' . $slug ] = (string) $attribute['value'];
				}
			}
		}
		ksort( $texts );

		return md5( (string) wp_json_encode( $texts ) );
	}

	/**
	 * Whether a translation was edited by hand after it was translated by machine. One that was
	 * never translated by machine counts as edited by hand: an update never overwrites it.
	 *
	 * @param int $blog_id Site.
	 * @param int $post_id Translation.
	 * @return bool
	 */
	public static function edited_by_hand( $blog_id, $post_id ) {
		switch_to_blog( (int) $blog_id );
		$stored = get_post_meta( (int) $post_id, self::META, true );
		$edited = ! is_array( $stored ) || empty( $stored['hash'] ) || self::hash( (int) $post_id ) !== $stored['hash'];
		restore_current_blog();

		return $edited;
	}

	/**
	 * Translates the terms and the media that came with a translation, those still with the
	 * texts of their original: the terms the duplicate created and the copies of the images
	 * it shows. Terms and media already translated, or edited by hand, are left alone.
	 *
	 * @param WP_Post $post        Translation, on the current site.
	 * @param int     $source_blog Site of the original.
	 * @return true|WP_Error
	 */
	private static function translate_related( WP_Post $post, $source_blog ) {
		$target_blog = get_current_blog_id();

		// Terms.
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			if ( ! APG_Multisite_Cloner::is_linkable_taxonomy( $taxonomy ) ) {
				continue;
			}
			foreach ( (array) wp_get_object_terms( $post->ID, $taxonomy ) as $term ) {
				if ( $term instanceof WP_Term && ! get_term_meta( $term->term_id, self::META, true ) ) {
					$terms[] = $term;
				}
			}
		}
		foreach ( $terms as $term ) {
			// Only what whoever translates may edit on this site; the rest stays as it is.
			if ( ! current_user_can( 'edit_term', $term->term_id ) ) {
				continue;
			}
			$original = APG_Multisite_Translations::get_translation( $target_blog, 'term', $term->term_id, $source_blog );
			if ( ! $original ) {
				continue;
			}
			switch_to_blog( $source_blog );
			$source_term = get_term( (int) $original );
			restore_current_blog();
			// Only a term that still has the name of its original: one renamed by hand stays.
			if ( ! $source_term instanceof WP_Term || $source_term->name !== $term->name ) {
				continue;
			}
			// The engine only reads network settings: it works from this site.
			$done = APG_Multisite_MT_Engine::translate(
				array(
					'name'        => $term->name,
					'description' => $term->description,
				),
				array(
					'name'        => 'text',
					'description' => 'html',
				),
				$source_blog,
				$target_blog
			);
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$args = array(
				'name'        => $done['name'],
				'description' => $done['description'],
			);
			// The terms of the global attributes of WooCommerce (pa_*) keep their slug: the
			// variations and their default attributes point to the terms by it.
			if ( $term->slug === $source_term->slug && 0 !== strpos( $term->taxonomy, 'pa_' ) ) {
				$args['slug'] = sanitize_title( $done['name'] );
			}
			$result = wp_update_term( $term->term_id, $term->taxonomy, wp_slash( $args ) );
			if ( is_wp_error( $result ) && isset( $args['slug'] ) ) {
				unset( $args['slug'] );
				wp_update_term( $term->term_id, $term->taxonomy, wp_slash( $args ) );
			}
			update_term_meta( $term->term_id, self::META, array( 'date' => current_time( 'mysql', true ) ) );
		}

		// Media: the featured image, the gallery of a product and the images of the content.
		$ids = array( (int) get_post_thumbnail_id( $post->ID ) );
		$ids = array_merge( $ids, array_map( 'intval', explode( ',', (string) get_post_meta( $post->ID, '_product_image_gallery', true ) ) ) );
		if ( preg_match_all( '/wp-image-(\d+)/', $post->post_content, $found ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $found[1] ) );
		}
		foreach ( array_unique( array_filter( $ids ) ) as $attachment_id ) {
			if ( 'attachment' !== get_post_type( $attachment_id ) || get_post_meta( $attachment_id, self::META, true ) || ! current_user_can( 'edit_post', $attachment_id ) ) {
				continue;
			}
			$attachment = get_post( $attachment_id );
			$done       = APG_Multisite_MT_Engine::translate(
				array(
					'title'       => $attachment->post_title,
					'caption'     => $attachment->post_excerpt,
					'description' => $attachment->post_content,
					'alt'         => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
				),
				array(
					'title'       => 'text',
					'caption'     => 'html',
					'description' => 'html',
					'alt'         => 'text',
				),
				$source_blog,
				$target_blog
			);
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $attachment_id,
						'post_title'   => $done['title'],
						'post_excerpt' => $done['caption'],
						'post_content' => $done['description'],
					)
				)
			);
			if ( '' !== $done['alt'] ) {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $done['alt'] ) );
			}
			update_post_meta( $attachment_id, self::META, array( 'date' => current_time( 'mysql', true ) ) );
		}

		self::queue_references( $post, $source_blog );

		return true;
	}

	/**
	 * Queues the translation of the synced patterns and navigation menus a translation shows,
	 * cloned with it by reference (APG_Multisite_Builders::clone_block_refs()): they are
	 * translated with the content that uses them, even when their type is not one the network
	 * translates. Those already translated by machine are left to their own updates.
	 *
	 * @param WP_Post $post        Translation, on the current site.
	 * @param int     $source_blog Site of the original.
	 */
	private static function queue_references( WP_Post $post, $source_blog ) {
		if ( ! preg_match_all( '/<!--\s+wp:(?:block|navigation)\s+\{[^}]*?"ref":(\d+)/', (string) $post->post_content, $found ) ) {
			return;
		}
		$target_blog = get_current_blog_id();
		foreach ( array_unique( array_map( 'intval', $found[1] ) ) as $ref ) {
			if ( $ref === (int) $post->ID || ! in_array( get_post_type( $ref ), array( 'wp_block', 'wp_navigation' ), true ) || get_post_meta( $ref, self::META, true ) ) {
				continue;
			}
			$original = (int) APG_Multisite_Translations::get_translation( $target_blog, 'post', $ref, (int) $source_blog );
			if ( $original ) {
				APG_Multisite_MT_Queue::add( 'post', (int) $source_blog, $original, $target_blog, $ref );
			}
		}
	}
}
