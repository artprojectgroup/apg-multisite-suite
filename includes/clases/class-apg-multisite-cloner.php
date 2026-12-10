<?php
/**
 * Content cloning between sites.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Copies posts and terms from one site to another: post data, meta, terms (created on the target
 * when missing), featured image, galleries and inline images. A clone can be linked with its
 * source (a translation, or the same product in another store) or be an independent copy.
 */
final class APG_Multisite_Cloner {

	/**
	 * Custom fields that could not be written on the clones made since it was last emptied: a
	 * caller that must know whether a copy is whole empties it before cloning and reads it after.
	 *
	 * @var string[]
	 */
	public static $failed_meta = array();

	/**
	 * Post meta never copied: editing locks, revision helpers and the plugin's own references.
	 */
	const SKIP_META = array(
		'_edit_lock',
		'_edit_last',
		'_wp_old_slug',
		'_wp_old_date',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_desired_post_slug',
		'_encloseme',
		'_pingme',
	);

	/**
	 * Taxonomies never copied: they belong to other multilingual plugins or to the site itself.
	 */
	const SKIP_TAXONOMIES = array( 'language', 'post_translations', 'term_language', 'term_translations', 'translation_priority' );

	/**
	 * Clones a post.
	 *
	 * @param int   $source_blog Site of the post.
	 * @param int   $post_id     Post ID.
	 * @param int   $target_blog Site where the clone is created.
	 * @param array $args {
	 *     Optional. Clone arguments.
	 *
	 *     @type bool     $link   Whether to link the clone with its source. Default true.
	 *     @type string   $status draft|same. Default draft.
	 *     @type int|null $parent Parent of the clone on the target site. Default null: the
	 *                            linked equivalent of the source parent, if any.
	 *     @type int      $into   Existing post of the target site to overwrite instead of
	 *                            creating one: its translation. It keeps its address, status,
	 *                            author, date and parent; the rest becomes that of the source,
	 *                            and what it had is kept in its revisions. Default 0.
	 *     @type bool     $keep_id Whether the clone takes the ID of the source post when that ID
	 *                            is free on the target site, so the references to it in other
	 *                            content keep working. Default false.
	 * }
	 * @return int|WP_Error ID of the clone.
	 */
	public static function clone_post( $source_blog, $post_id, $target_blog, $args = array() ) {
		$source_blog = (int) $source_blog;
		$post_id     = (int) $post_id;
		$target_blog = (int) $target_blog;
		$args        = wp_parse_args(
			$args,
			array(
				'link'    => true,
				'status'  => 'draft',
				'parent'  => null,
				'into'    => 0,
				'keep_id' => false,
			)
		);

		if ( $source_blog === $target_blog || ! get_site( $target_blog ) ) {
			return new WP_Error( 'apg_multisite_invalid_site', __( 'The target site is not valid.', 'apg-multisite-suite' ) );
		}

		$data = self::read_post( $source_blog, $post_id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		/**
		 * Filters what is read from the source post before it is cloned.
		 *
		 * @since 0.1.0
		 *
		 * @param array $data        Post, meta and terms of the source post.
		 * @param int   $source_blog Source site.
		 * @param int   $post_id     Source post.
		 * @param int   $target_blog Target site.
		 * @param array $args        Clone arguments.
		 */
		$data = apply_filters( 'apg_multisite_clone_data', $data, $source_blog, $post_id, $target_blog, $args );

		switch_to_blog( $target_blog );
		$new_id = self::write_post( $data, $source_blog, $post_id, $target_blog, $args );
		restore_current_blog();

		return $new_id;
	}

	/**
	 * Reads everything a clone needs from the source site.
	 *
	 * @param int $source_blog Site of the post.
	 * @param int $post_id     Post ID.
	 * @return array|WP_Error
	 */
	private static function read_post( $source_blog, $post_id ) {
		switch_to_blog( $source_blog );

		$post = get_post( $post_id, ARRAY_A );

		if ( ! $post || in_array( $post['post_type'], array( 'attachment', 'revision', 'nav_menu_item' ), true ) || 'auto-draft' === $post['post_status'] ) {
			restore_current_blog();
			return new WP_Error( 'apg_multisite_invalid_post', __( 'The content to clone does not exist.', 'apg-multisite-suite' ) );
		}

		$meta = array();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			if ( in_array( $key, self::SKIP_META, true ) || 0 === strpos( $key, '_apg_multisite_' ) ) {
				continue;
			}
			$meta[ $key ] = array_map( 'maybe_unserialize', (array) $values );
		}

		$terms = array();
		foreach ( get_object_taxonomies( $post['post_type'] ) as $taxonomy ) {
			if ( in_array( $taxonomy, self::SKIP_TAXONOMIES, true ) ) {
				continue;
			}
			$object_terms = wp_get_object_terms( $post_id, $taxonomy );
			if ( is_wp_error( $object_terms ) || empty( $object_terms ) ) {
				continue;
			}
			$terms[ $taxonomy ] = array();
			foreach ( $object_terms as $term ) {
				$terms[ $taxonomy ][] = self::read_term( $term );
			}
		}

		restore_current_blog();

		return array(
			'post'     => $post,
			'meta'     => $meta,
			'terms'    => $terms,
			// Only a type registered in this request can be told not to be visited: an unknown one
			// is treated as content (a draft), never published by mistake.
			'viewable' => ! post_type_exists( $post['post_type'] ) || is_post_type_viewable( $post['post_type'] ),
		);
	}

	/**
	 * Reads a term with its meta and its ancestors, on the current site.
	 *
	 * @param WP_Term $term Term.
	 * @return array
	 */
	private static function read_term( WP_Term $term ) {
		$meta = array();
		foreach ( (array) get_term_meta( $term->term_id ) as $key => $values ) {
			$meta[ $key ] = array_map( 'maybe_unserialize', (array) $values );
		}

		$parent = null;
		if ( $term->parent ) {
			$parent_term = get_term( $term->parent, $term->taxonomy );
			if ( $parent_term instanceof WP_Term ) {
				$parent = self::read_term( $parent_term );
			}
		}

		return array(
			'term_id'     => (int) $term->term_id,
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
			'meta'        => $meta,
			'parent'      => $parent,
		);
	}

	/**
	 * Creates the clone on the current (target) site.
	 *
	 * @param array $data        Source data.
	 * @param int   $source_blog Source site.
	 * @param int   $post_id     Source post.
	 * @param int   $target_blog Target site.
	 * @param array $args        Clone arguments.
	 * @return int|WP_Error
	 */
	private static function write_post( array $data, $source_blog, $post_id, $target_blog, array $args ) {
		$source = $data['post'];

		$parent = 0;
		if ( null !== $args['parent'] ) {
			$parent = (int) $args['parent'];
		} elseif ( ! empty( $source['post_parent'] ) ) {
			$parent = APG_Multisite_Translations::get_translation( $source_blog, 'post', (int) $source['post_parent'], $target_blog );
		}

		$author = (int) $source['post_author'];
		if ( ! $author || ! is_user_member_of_blog( $author, $target_blog ) ) {
			$author = get_current_user_id();
		}

		/*
		 * Content nobody visits by itself (Avada layout sections, forms, reusable blocks…) keeps
		 * the status of the original: a draft section is a section the site cannot use, and the
		 * draft would only make sense to someone who knows where to publish it.
		 */
		$hidden = isset( $data['viewable'] ) && ! $data['viewable'];
		$status = 'same' === $args['status'] || $hidden ? $source['post_status'] : 'draft';
		if ( 'inherit' === $status || 'trash' === $status ) {
			$status = 'draft';
		}

		/*
		 * The copy is written by the current user on the target site, so it gets only what that
		 * user may do there: a contributor on the target cannot publish through a duplicate, and
		 * cannot sign someone else's content. Requests without a user (cron, WP-CLI) keep it all.
		 */
		if ( get_current_user_id() && get_current_blog_id() === (int) $target_blog ) {
			$type_object = get_post_type_object( $source['post_type'] );
			$caps        = $type_object ? $type_object->cap : null;
			if ( in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! current_user_can( $caps ? $caps->publish_posts : 'publish_posts' ) ) {
				$status = 'pending';
			}
			if ( get_current_user_id() !== $author && ! current_user_can( $caps ? $caps->edit_others_posts : 'edit_others_posts' ) ) {
				$author = get_current_user_id();
			}
		}

		// Over an existing translation: only what is translated content changes.
		if ( ! empty( $args['into'] ) ) {
			return self::overwrite_post( $data, $source_blog, $post_id, $target_blog, $args );
		}

		$postarr = array(
			'post_type'             => $source['post_type'],
			'post_title'            => $source['post_title'],
			'post_content'          => self::map_content( $source, $source_blog, $target_blog ),
			'post_excerpt'          => $source['post_excerpt'],
			// The data some builders keep there (SeedProd), with its IDs already mapped.
			'post_content_filtered' => isset( $source['post_content_filtered'] ) ? $source['post_content_filtered'] : '',
			'post_name'             => $source['post_name'],
			'post_status'           => $status,
			'post_author'           => $author,
			'post_parent'           => $parent,
			'menu_order'            => (int) $source['menu_order'],
			'comment_status'        => $source['comment_status'],
			'ping_status'           => $source['ping_status'],
			'post_password'         => $source['post_password'],
		);

		if ( ! empty( $args['keep_id'] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the ID is free, read at the moment of writing.
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", (int) $post_id ) ) ) {
				$postarr['import_id'] = (int) $post_id;
			}
		}

		if ( ( 'same' === $args['status'] || $hidden ) && in_array( $status, array( 'publish', 'future', 'private' ), true ) ) {
			$postarr['post_date']     = $source['post_date'];
			$postarr['post_date_gmt'] = $source['post_date_gmt'];
		}

		/**
		 * Fires on the target site right before a clone is created, so what the clone needs on
		 * that site (WooCommerce attributes, for example) can be prepared.
		 *
		 * @since 0.1.0
		 *
		 * @param array $data        Source data.
		 * @param int   $source_blog Source site.
		 * @param int   $target_blog Target site (the current one).
		 * @param array $args        Clone arguments.
		 */
		do_action( 'apg_multisite_before_clone_write', $data, $source_blog, $target_blog, $args );

		$new_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}

		self::write_terms( $data['terms'], $new_id, $source_blog, $target_blog, ! empty( $args['link'] ) );

		foreach ( $data['meta'] as $key => $values ) {
			foreach ( $values as $value ) {
				$value = self::map_meta( $value, $key, $source_blog, $target_blog );

				/**
				 * Filters a post meta value of a clone. Return null to leave the meta out.
				 *
				 * @since 0.1.0
				 *
				 * @param mixed  $value       Meta value, attachment references already mapped.
				 * @param string $key         Meta key.
				 * @param int    $source_blog Source site.
				 * @param int    $target_blog Target site (the current one).
				 * @param int    $new_id      Clone ID.
				 */
				$value = apply_filters( 'apg_multisite_clone_meta', $value, $key, $source_blog, $target_blog, $new_id );

				if ( null !== $value && ! add_post_meta( $new_id, $key, wp_slash( $value ) ) ) {
					self::$failed_meta[] = $key;
				}
			}
		}

		if ( ! empty( $args['link'] ) ) {
			APG_Multisite_Translations::link( $source_blog, 'post', $post_id, $target_blog, $new_id, $source['post_type'] );
			APG_Multisite_Translations::mark_synced( $target_blog, 'post', $new_id, $source_blog, $post_id );
			self::schedule_url_refresh( 'post', $new_id );
		}

		/**
		 * Fires on the target site after a post has been cloned.
		 *
		 * @since 0.1.0
		 *
		 * @param int   $new_id      Clone ID.
		 * @param array $data        Source data.
		 * @param int   $source_blog Source site.
		 * @param int   $post_id     Source post.
		 * @param int   $target_blog Target site (the current one).
		 * @param array $args        Clone arguments.
		 */
		do_action( 'apg_multisite_post_cloned', $new_id, $data, $source_blog, $post_id, $target_blog, $args );

		return (int) $new_id;
	}

	/**
	 * Writes a source post over its existing translation on the current (target) site: title,
	 * content, excerpt, custom fields (page builder layouts included) and terms. The address, the
	 * status, the author, the date and the parent of the translation stay; wp_update_post() keeps
	 * what it had in its revisions. Fields set as "never copy" keep the value of the translation.
	 *
	 * @param array $data        Source data.
	 * @param int   $source_blog Source site.
	 * @param int   $post_id     Source post.
	 * @param int   $target_blog Target site.
	 * @param array $args        Clone arguments, with 'into'.
	 * @return int|WP_Error
	 */
	private static function overwrite_post( array $data, $source_blog, $post_id, $target_blog, array $args ) {
		$source = $data['post'];
		$into   = (int) $args['into'];
		$target = get_post( $into );

		if ( ! $target || $target->post_type !== $source['post_type'] || in_array( $source['post_type'], array( 'product', 'product_variation' ), true ) ) {
			return new WP_Error( 'apg_multisite_invalid_post', __( 'The translation to update does not exist, or it is a product: products are kept in sync by the WooCommerce module.', 'apg-multisite-suite' ) );
		}
		if ( get_current_user_id() && ! current_user_can( 'edit_post', $into ) ) {
			return new WP_Error( 'apg_multisite_forbidden', __( 'Sorry, you are not allowed to edit that translation.', 'apg-multisite-suite' ) );
		}

		/** This action is documented in includes/clases/class-apg-multisite-cloner.php */
		do_action( 'apg_multisite_before_clone_write', $data, $source_blog, $target_blog, $args );

		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'                    => $into,
					'post_title'            => $source['post_title'],
					'post_content'          => self::map_content( $source, $source_blog, $target_blog ),
					'post_excerpt'          => $source['post_excerpt'],
					'post_content_filtered' => isset( $source['post_content_filtered'] ) ? $source['post_content_filtered'] : '',
				)
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		self::write_terms( $data['terms'], $into, $source_blog, $target_blog, ! empty( $args['link'] ) );
		// A taxonomy the original no longer uses (it removed every tag) is emptied too.
		foreach ( get_object_taxonomies( $source['post_type'] ) as $taxonomy ) {
			if ( ! isset( $data['terms'][ $taxonomy ] ) && ! in_array( $taxonomy, self::SKIP_TAXONOMIES, true ) && self::is_linkable_taxonomy( $taxonomy ) ) {
				wp_set_object_terms( $into, array(), $taxonomy );
			}
		}

		foreach ( $data['meta'] as $key => $values ) {
			$mapped = array();
			foreach ( $values as $value ) {
				$value = self::map_meta( $value, $key, $source_blog, $target_blog );
				/** This filter is documented in includes/clases/class-apg-multisite-cloner.php */
				$value = apply_filters( 'apg_multisite_clone_meta', $value, $key, $source_blog, $target_blog, $into );
				if ( null !== $value ) {
					$mapped[] = $value;
				}
			}
			// A field left out ("never copy", or a filter) keeps the value of the translation.
			if ( ! $mapped ) {
				continue;
			}
			delete_post_meta( $into, $key );
			foreach ( $mapped as $value ) {
				if ( ! add_post_meta( $into, $key, wp_slash( $value ) ) ) {
					self::$failed_meta[] = $key;
				}
			}
		}

		// The fields the original no longer has go from the translation too (a builder it stopped
		// using, a featured image it removed), except the plugin's own, the ones never copied and
		// those WordPress keeps for itself.
		foreach ( array_keys( (array) get_post_meta( $into ) ) as $key ) {
			if ( isset( $data['meta'][ $key ] ) || in_array( $key, self::SKIP_META, true ) || 0 === strpos( $key, '_apg_multisite_' ) ) {
				continue;
			}
			/** This filter is documented in includes/clases/class-apg-multisite-cloner.php */
			if ( null === apply_filters( 'apg_multisite_clone_meta', get_post_meta( $into, $key, true ), $key, $source_blog, $target_blog, $into ) ) {
				continue;
			}
			delete_post_meta( $into, $key );
		}

		if ( ! empty( $args['link'] ) ) {
			APG_Multisite_Translations::mark_synced( $target_blog, 'post', $into, $source_blog, $post_id );
		}

		return $into;
	}

	/**
	 * Gives a post of the current (target) site the terms of its source, taxonomy by taxonomy.
	 *
	 * @param array $terms       Taxonomy => source terms, as read by read_term().
	 * @param int   $object_id   Post of the target site.
	 * @param int   $source_blog Source site.
	 * @param int   $target_blog Target site.
	 * @param bool  $link        Whether to link the terms.
	 */
	private static function write_terms( array $terms, $object_id, $source_blog, $target_blog, $link ) {
		foreach ( $terms as $taxonomy => $source_terms ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$term_ids = array();
			foreach ( $source_terms as $term ) {
				$term_id = self::write_term( $term, $source_blog, $target_blog, $link );
				if ( $term_id ) {
					$term_ids[] = $term_id;
				}
			}
			wp_set_object_terms( $object_id, $term_ids, $taxonomy );
		}
	}

	/**
	 * Returns the term of the current (target) site that stands for a source term: its linked
	 * equivalent, a term with the same slug, or a new one.
	 *
	 * @param array $term        Source term, as read by read_term().
	 * @param int   $source_blog Source site.
	 * @param int   $target_blog Target site.
	 * @param bool  $link        Whether to link the terms.
	 * @return int Term ID, 0 on failure.
	 */
	private static function write_term( array $term, $source_blog, $target_blog, $link ) {
		$taxonomy = $term['taxonomy'];
		$link     = $link && self::is_linkable_taxonomy( $taxonomy );

		$linked = APG_Multisite_Translations::get_translation( $source_blog, 'term', $term['term_id'], $target_blog );
		if ( $linked && term_exists( $linked, $taxonomy ) ) {
			return $linked;
		}

		$existing = get_term_by( 'slug', $term['slug'], $taxonomy );
		if ( $existing instanceof WP_Term ) {
			// A term with the same slug is used, but only linked when it is in no group yet:
			// duplicating a post never rearranges the translations of terms someone else linked.
			// The user must be able to edit that term; requests without a user (cron, WP-CLI) can.
			if ( $link && ! $linked && ( ! get_current_user_id() || current_user_can( 'edit_term', $existing->term_id ) ) ) {
				APG_Multisite_Translations::link( $source_blog, 'term', $term['term_id'], $target_blog, $existing->term_id, $taxonomy, true );
			}
			return (int) $existing->term_id;
		}

		$parent = 0;
		if ( ! empty( $term['parent'] ) && is_taxonomy_hierarchical( $taxonomy ) ) {
			$parent = self::write_term( $term['parent'], $source_blog, $target_blog, $link );
		}

		$inserted = wp_insert_term(
			wp_slash( $term['name'] ),
			$taxonomy,
			array(
				'slug'        => $term['slug'],
				'description' => wp_slash( $term['description'] ),
				'parent'      => $parent,
			)
		);

		if ( is_wp_error( $inserted ) ) {
			$existing_id = $inserted->get_error_data( 'term_exists' );
			return $existing_id ? (int) $existing_id : 0;
		}

		$new_term_id = (int) $inserted['term_id'];

		foreach ( $term['meta'] as $key => $values ) {
			foreach ( $values as $value ) {
				// Category thumbnails (WooCommerce stores the attachment ID in thumbnail_id).
				if ( 'thumbnail_id' === $key && is_numeric( $value ) ) {
					$value = APG_Multisite_Media_Mapper::get_equivalent( $source_blog, (int) $value, $target_blog );
				}
				add_term_meta( $new_term_id, $key, wp_slash( $value ) );
			}
		}

		if ( $link ) {
			APG_Multisite_Translations::link( $source_blog, 'term', $term['term_id'], $target_blog, $new_term_id, $taxonomy );
			self::schedule_url_refresh( 'term', $new_term_id );
		}

		return $new_term_id;
	}

	/**
	 * Whether the terms of a taxonomy are linked between sites. Internal taxonomies, such as the
	 * product type or the product visibility of WooCommerce, share their slugs on every site and
	 * have nothing to translate.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function is_linkable_taxonomy( $taxonomy ) {
		$object = get_taxonomy( $taxonomy );
		return $object && $object->public && $object->show_ui;
	}

	/**
	 * Clones a term, with its ancestors, and links it with its source.
	 *
	 * @param int    $source_blog Site of the term.
	 * @param int    $term_id     Term ID.
	 * @param string $taxonomy    Taxonomy.
	 * @param int    $target_blog Target site.
	 * @return int|WP_Error Term ID on the target site.
	 */
	public static function clone_term( $source_blog, $term_id, $taxonomy, $target_blog ) {
		switch_to_blog( (int) $source_blog );
		$term = get_term( (int) $term_id, $taxonomy );
		$data = $term instanceof WP_Term ? self::read_term( $term ) : null;
		restore_current_blog();

		if ( ! $data ) {
			return new WP_Error( 'apg_multisite_invalid_term', __( 'The term to clone does not exist.', 'apg-multisite-suite' ) );
		}

		switch_to_blog( (int) $target_blog );
		$new_id = self::write_term( $data, (int) $source_blog, (int) $target_blog, true );
		restore_current_blog();

		return $new_id ? $new_id : new WP_Error( 'apg_multisite_term_failed', __( 'The term could not be created.', 'apg-multisite-suite' ) );
	}

	/**
	 * Maps the attachment references of a post meta value.
	 *
	 * @param mixed  $value       Meta value.
	 * @param string $key         Meta key.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return mixed
	 */
	private static function map_meta( $value, $key, $source_blog, $target_blog ) {
		if ( '_thumbnail_id' === $key && is_numeric( $value ) ) {
			return (string) APG_Multisite_Media_Mapper::get_equivalent( $source_blog, (int) $value, $target_blog );
		}

		if ( '_product_image_gallery' === $key && is_string( $value ) && '' !== $value ) {
			$ids = array();
			foreach ( array_filter( array_map( 'absint', explode( ',', $value ) ) ) as $attachment_id ) {
				$mapped = APG_Multisite_Media_Mapper::get_equivalent( $source_blog, $attachment_id, $target_blog );
				if ( $mapped ) {
					$ids[] = $mapped;
				}
			}
			return implode( ',', $ids );
		}

		return $value;
	}

	/**
	 * Maps the attachment IDs referenced in post content: the wp-image-{ID} class, the media
	 * blocks and the Avada image elements. The URLs are left alone: they point to files that
	 * exist and keep working.
	 *
	 * @param string $content     Post content.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return string
	 */
	public static function map_content_media( $content, $source_blog, $target_blog ) {
		return self::map_media( $content, $source_blog, $target_blog );
	}

	/**
	 * Content of a clone for the target site: its images point to their copies there, and the
	 * references a theme or a plugin keeps in it (an Avada layout lists its sections and the
	 * pages it applies to) point to their translations.
	 *
	 * @param array $source      Source post, as an array.
	 * @param int   $source_blog Source site.
	 * @param int   $target_blog Target site.
	 * @return string
	 */
	private static function map_content( array $source, $source_blog, $target_blog ) {
		$content = self::map_media( (string) $source['post_content'], $source_blog, $target_blog );

		/**
		 * Filters the content of a clone, on the target site, so the IDs that a theme or a plugin
		 * keeps in it can point to their translations.
		 *
		 * @since 0.1.0
		 *
		 * @param string $content     Content, with the images already mapped.
		 * @param array  $source      Source post, as an array.
		 * @param int    $source_blog Source site.
		 * @param int    $target_blog Target site.
		 */
		return (string) apply_filters( 'apg_multisite_clone_content', $content, $source, $source_blog, $target_blog );
	}

	/**
	 * Points the images of a content to their copies on the target site.
	 *
	 * @param string $content     Content.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return string
	 */
	private static function map_media( $content, $source_blog, $target_blog ) {
		if ( '' === $content ) {
			return $content;
		}

		$pairs = array();
		$map   = function ( $id ) use ( $source_blog, $target_blog, &$pairs ) {
			$mapped = APG_Multisite_Media_Mapper::get_equivalent( $source_blog, (int) $id, $target_blog );
			if ( $mapped ) {
				$pairs[ (int) $id ] = (int) $mapped;
			}
			return $mapped ? $mapped : (int) $id;
		};

		$content = preg_replace_callback(
			'/\bwp-image-(\d+)\b/',
			function ( $m ) use ( $map ) {
				return 'wp-image-' . $map( $m[1] );
			},
			$content
		);

		// Block comments of media blocks: "id", "mediaId" and the "ids" list of galleries.
		$content = preg_replace_callback(
			'/<!-- wp:(?:image|cover|file|video|audio|media-text|gallery)\s+\{.*?\}\s*\/?-->/s',
			function ( $m ) use ( $map ) {
				$block = preg_replace_callback(
					'/"(id|mediaId)":(\d+)/',
					function ( $a ) use ( $map ) {
						return '"' . $a[1] . '":' . $map( $a[2] );
					},
					$m[0]
				);
				return preg_replace_callback(
					'/"ids":\[([\d,]*)\]/',
					function ( $a ) use ( $map ) {
						$ids = '' === $a[1] ? array() : array_map( $map, explode( ',', $a[1] ) );
						return '"ids":[' . implode( ',', $ids ) . ']';
					},
					$block
				);
			},
			$content
		);

		// Avada: [fusion_imageframe image_id="123|full"] and every attribute ending like it
		// (background_image_id, before_image_id, lightbox_image_id…), and the lists of the
		// galleries, image_ids="1,2,3".
		$content = preg_replace_callback(
			'/\b([a-z_]*image_id|attachment_id)="(\d+)/',
			function ( $m ) use ( $map ) {
				return $m[1] . '="' . $map( $m[2] );
			},
			$content
		);
		$content = preg_replace_callback(
			'/\b([a-z_]*image_ids)="([\d,\s]+)"/',
			function ( $m ) use ( $map ) {
				return $m[1] . '="' . implode( ',', array_map( $map, array_filter( array_map( 'trim', explode( ',', $m[2] ) ) ) ) ) . '"';
			},
			$content
		);

		return self::map_content_urls( $content, $pairs, $source_blog, $target_blog );
	}

	/**
	 * Points the addresses of the mapped images (the file and every size of it, also in srcset)
	 * to their copy on the target site. With shared media both are the same file and nothing
	 * changes; an independent copy no longer depends on the source site.
	 *
	 * @param string $content     Content.
	 * @param int[]  $pairs       Source attachment => target attachment.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return string
	 */
	private static function map_content_urls( $content, array $pairs, $source_blog, $target_blog ) {
		$read = function ( $blog, $id ) {
			switch_to_blog( (int) $blog );
			$url  = (string) wp_get_attachment_url( $id );
			$meta = wp_get_attachment_metadata( $id );
			restore_current_blog();
			// Every file of the attachment by its size name, from its real metadata.
			$files = array( 'full' => $url );
			$dir   = '' !== $url ? substr( $url, 0, strrpos( $url, '/' ) + 1 ) : '';
			foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $name => $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[ (string) $name ] = $dir . wp_basename( (string) $size['file'] );
				}
			}
			if ( ! empty( $meta['original_image'] ) ) {
				$files['original_image'] = $dir . wp_basename( (string) $meta['original_image'] );
			}
			return $files;
		};

		$replace = array();
		foreach ( $pairs as $source_id => $target_id ) {
			$from = $read( $source_blog, $source_id );
			$to   = $read( $target_blog, $target_id );
			if ( '' === $from['full'] || '' === $to['full'] || $from['full'] === $to['full'] ) {
				continue;
			}
			// A size the copy does not have shows its main image instead.
			foreach ( $from as $name => $url ) {
				$replace[ $url ] = isset( $to[ $name ] ) ? $to[ $name ] : $to['full'];
			}
		}
		if ( ! $replace ) {
			return $content;
		}

		// Whole addresses only, the longest first, so one never cuts another.
		uksort(
			$replace,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		return strtr( $content, $replace );
	}

	/**
	 * Schedules, on the current site, the refresh of the stored URL of a linked object. The URL
	 * must be computed on the object's own site: in a switched context WordPress keeps the
	 * permalink structure of the site the request started on.
	 *
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 */
	public static function schedule_url_refresh( $object_type, $object_id ) {
		$pending = get_option( 'apg_multisite_pending_urls', array() );
		$pending = is_array( $pending ) ? $pending : array();

		$item = array( $object_type, (int) $object_id );
		if ( in_array( $item, $pending, true ) ) {
			return;
		}
		$pending[] = $item;
		update_option( 'apg_multisite_pending_urls', array_slice( $pending, -500 ), false );
	}
}
