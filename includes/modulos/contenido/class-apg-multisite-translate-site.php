<?php
/**
 * Copy to translate: the content of one site, in its language, copied to another site in
 * another language, linked as translations, so only the texts are left to translate.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Copies, in batches, every post of the chosen types that has no translation on the target site
 * yet, with everything it carries (images, galleries, terms, custom fields, page builder
 * layouts), linked with its original. Then it puts every page under its parent, copies the
 * terms nobody uses yet and, if asked, the menus pointing to the translations. Running it again
 * only copies what is missing.
 */
final class APG_Multisite_Translate_Site {

	/**
	 * AJAX action, and nonce action, of the copy.
	 */
	const ACTION = 'apg_multisite_traducir_sitio';

	/**
	 * Posts or terms per batch.
	 */
	const BATCH = 10;

	/**
	 * Post meta that a copy made by this tool gets as soon as it exists, with the site and post
	 * it comes from: a copy cut off halfway is found instead of making another one, and only
	 * the copies of this tool get their parent fixed.
	 */
	const MARK = '_apg_multisite_traducido';

	/**
	 * Post meta of a copy whose copy finished: linked, with its terms.
	 */
	const DONE = '_apg_multisite_traducido_ok';

	/**
	 * Prefix of the network options with the copies that could be neither marked nor removed, one
	 * per target site, source site and post, so the next attempt still finds them.
	 */
	const STRAYS = 'apg_multisite_traducir_pendiente_';

	/**
	 * Prefix of the network options with the progress of each copy.
	 */
	const JOB_PREFIX = 'apg_multisite_traducir_trabajo_';

	/**
	 * Registers the AJAX handler.
	 */
	public static function register() {
		add_filter( 'apg_multisite_clone_meta', array( __CLASS__, 'skip_mark' ), 10, 2 );
	}

	/**
	 * The marks of this tool are never copied to a duplicate.
	 *
	 * @param mixed  $value Value of the field, null to leave it out.
	 * @param string $key   Field name.
	 * @return mixed
	 */
	public static function skip_mark( $value, $key ) {
		return in_array( $key, array( self::MARK, self::DONE ), true ) ? null : $value;
	}


	/**
	 * Name of the lock of the copies to a target site: one copy at a time per site.
	 *
	 * @param int $target Target site.
	 * @return string
	 */
	private static function lock_name( $target ) {
		global $wpdb;

		return $wpdb->base_prefix . 'apg_multisite_traducir_' . (int) $target;
	}


	/**
	 * Copies one post, or finishes the copy a request cut off halfway left.
	 *
	 * @param int    $source  Source site.
	 * @param int    $post_id Post of the source site.
	 * @param int    $target  Target site.
	 * @param string $status  Status of the copy: draft or same.
	 * @return bool|WP_Error True when it was copied now, false when there was nothing to do.
	 */
	private static function copy_one( $source, $post_id, $target, $status ) {
		$mark = $source . ':' . $post_id;
		switch_to_blog( $source );
		$type     = (string) get_post_type( $post_id );
		$can_read = current_user_can( 'read_post', $post_id );
		restore_current_blog();

		$linked = (int) APG_Multisite_Translations::get_translation( $source, 'post', $post_id, $target );
		$made   = self::marked_copy( $target, $mark, $type );
		$stray  = self::stray( $target, $mark );
		if ( ! $made && $stray ) {
			// A copy that could be neither marked nor removed last time: it is this tool's.
			$made = $stray;
		}
		switch_to_blog( $target );
		$finished = $made && get_post_meta( $made, self::DONE, true );
		$object   = get_post_type_object( $type );
		$can_make = $object && current_user_can( $object->cap->create_posts );
		restore_current_blog();

		// A finished copy is left as it is, and so is a translation that is not a copy of this
		// tool (linked by hand).
		if ( ( $finished && $linked === $made ) || ( $linked && $linked !== $made ) ) {
			return false;
		}
		if ( ! $can_read || ! $can_make ) {
			return new WP_Error( 'forbidden', __( 'You cannot read this content on the source site or create it on the target site.', 'apg-multisite-suite' ) );
		}
		if ( $finished ) {
			// A finished copy whose link was removed by hand is independent content now: it keeps
			// what it is, without the marks, and the original gets a new translation.
			switch_to_blog( $target );
			$can_edit = current_user_can( 'edit_post', $made );
			if ( $can_edit ) {
				delete_post_meta( $made, self::MARK );
				delete_post_meta( $made, self::DONE );
				wp_cache_delete( $made, 'post_meta' );
			}
			$unmarked = $can_edit && '' === (string) get_post_meta( $made, self::MARK, true );
			restore_current_blog();
			if ( ! $unmarked ) {
				return new WP_Error( 'forbidden', __( 'An earlier copy of this content on the target site could not be set apart as independent content.', 'apg-multisite-suite' ) );
			}
			$made = 0;
		}

		if ( $made ) {
			// A copy of this tool that was not finished (cut off, or left incomplete): removed
			// whole, with its variations, and made again from the original.
			$removed = self::remove_copy( $target, $made );
			if ( is_wp_error( $removed ) ) {
				return $removed;
			}
			self::stray( $target, $mark, 0 );
		}

		APG_Multisite_Cloner::$failed_meta = array();
		$first                             = 0;
		$marker                            = function ( $id, $post ) use ( $mark, $target, $type, &$first ) {
			if ( ! $first && get_current_blog_id() === (int) $target && $post instanceof WP_Post && $post->post_type === $type ) {
				$first = (int) $id;
				update_post_meta( $id, self::MARK, $mark );
			}
		};
		add_action( 'wp_insert_post', $marker, 0, 2 );
		$new = APG_Multisite_Cloner::clone_post(
			$source,
			$post_id,
			$target,
			array(
				'link'   => true,
				'status' => $status,
			)
		);
		remove_action( 'wp_insert_post', $marker, 0 );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$made = (int) $new;

		// The mark is what finds the copy again if anything below fails.
		switch_to_blog( $target );
		if ( (string) get_post_meta( $made, self::MARK, true ) !== $mark ) {
			update_post_meta( $made, self::MARK, $mark );
		}
		$marked = (string) get_post_meta( $made, self::MARK, true ) === $mark;
		restore_current_blog();
		if ( ! $marked ) {
			// Without its mark it could never be found again: it goes now or, if it cannot, it is
			// noted so the next attempt finds it.
			$removed = self::remove_copy( $target, $made );
			if ( is_wp_error( $removed ) ) {
				if ( self::stray( $target, $mark, $made ) !== (int) $made ) {
					return new WP_Error( 'mark', __( 'The copy could be neither marked, removed nor noted to be found again. Delete it by hand on the target site.', 'apg-multisite-suite' ) );
				}
				return $removed;
			}
			return new WP_Error( 'mark', __( 'The copy could not be marked as made by this tool, so it has been removed; it is made again next time.', 'apg-multisite-suite' ) );
		}

		// Done only when it is whole: linked with its original, with the terms of the original,
		// every custom field and, for a variable product, every variation linked under it.
		if ( (int) APG_Multisite_Translations::get_translation( $source, 'post', $post_id, $target ) !== $made ) {
			APG_Multisite_Translations::link( $source, 'post', $post_id, $target, $made, $type );
		}
		if ( (int) APG_Multisite_Translations::get_translation( $source, 'post', $post_id, $target ) !== $made ) {
			return new WP_Error( 'link', __( 'The copy could not be linked with its original; it is made again next time.', 'apg-multisite-suite' ) );
		}
		if ( ! self::terms_arrived( $source, $post_id, $target, $made, true ) ) {
			return new WP_Error( 'terms', __( 'Some category or tag of the original could not be given to the copy; it is made again next time.', 'apg-multisite-suite' ) );
		}
		if ( APG_Multisite_Cloner::$failed_meta ) {
			return new WP_Error( 'meta', __( 'Some custom field of the original could not be written on the copy; it is made again next time.', 'apg-multisite-suite' ) );
		}
		if ( ! self::variations_arrived( $source, $post_id, $target, $made ) ) {
			return new WP_Error( 'variations', __( 'Some variation of the product could not be copied; it is made again next time.', 'apg-multisite-suite' ) );
		}
		switch_to_blog( $target );
		update_post_meta( $made, self::DONE, 1 );
		$done = (bool) get_post_meta( $made, self::DONE, true );
		restore_current_blog();

		return $done ? true : new WP_Error( 'done', __( 'The copy could not be marked as finished; it is made again next time.', 'apg-multisite-suite' ) );
	}

	/**
	 * Duplicates a post to translate it on another site, from the editor: the same copy, under
	 * the same lock and with the same recovery as the bulk tool, so the two never make the same
	 * translation twice.
	 *
	 * @param int    $source  Source site.
	 * @param int    $post_id Post of the source site.
	 * @param int    $target  Target site.
	 * @param string $status  Status of the copy: draft or same.
	 * @return int|WP_Error ID of the translation.
	 */
	public static function duplicate( $source, $post_id, $target, $status ) {
		global $wpdb;
		$lock = self::lock_name( $target );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ) ) {
			return new WP_Error( 'busy', __( 'Content is being copied to that site right now. Try again in a moment.', 'apg-multisite-suite' ) );
		}
		$result = self::copy_one( (int) $source, (int) $post_id, (int) $target, $status );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( false === $result ) {
			return new WP_Error( 'exists', __( 'This content is already translated on that site.', 'apg-multisite-suite' ) );
		}

		return (int) APG_Multisite_Translations::get_translation( (int) $source, 'post', (int) $post_id, (int) $target );
	}

	/**
	 * Whether a post still needs its translation on a site: it has none, or it has a copy of this
	 * tool that was not finished (the duplication from the editor makes it again).
	 *
	 * @param int $source  Source site.
	 * @param int $post_id Post of the source site.
	 * @param int $target  Target site.
	 * @return bool
	 */
	public static function needs_copy( $source, $post_id, $target ) {
		$linked = (int) APG_Multisite_Translations::get_translation( (int) $source, 'post', (int) $post_id, (int) $target );
		if ( ! $linked || self::stray( $target, (int) $source . ':' . (int) $post_id ) === $linked ) {
			return true;
		}
		switch_to_blog( (int) $target );
		$unfinished = (string) get_post_meta( $linked, self::MARK, true ) === (int) $source . ':' . (int) $post_id && ! get_post_meta( $linked, self::DONE, true );
		restore_current_blog();

		return $unfinished;
	}

	/**
	 * Reads, notes or forgets a copy that could be neither marked nor removed.
	 *
	 * @param int      $target Target site.
	 * @param string   $mark   Source site and post.
	 * @param int|null $copy   Copy to note, 0 to forget it, null to read it.
	 * @return int The copy noted (0 when there is none or it no longer exists).
	 */
	private static function stray( $target, $mark, $copy = null ) {
		// One network option per copy: two copies to different sites never overwrite each other.
		$name = self::STRAYS . md5( (int) $target . ':' . $mark );
		if ( null !== $copy ) {
			if ( $copy ) {
				update_site_option( $name, (int) $copy );
			} else {
				delete_site_option( $name );
			}
			wp_cache_delete( get_current_network_id() . ':' . $name, 'site-options' );
			return (int) get_site_option( $name, 0 );
		}
		$noted = (int) get_site_option( $name, 0 );
		if ( ! $noted ) {
			return 0;
		}
		switch_to_blog( (int) $target );
		$exists = (bool) get_post( $noted );
		restore_current_blog();

		return $exists ? $noted : 0;
	}

	/**
	 * Removes an unfinished copy of this tool, with its variations, and checks it is gone.
	 *
	 * @param int $target Target site.
	 * @param int $copy   Copy.
	 * @return true|WP_Error
	 */
	private static function remove_copy( $target, $copy ) {
		switch_to_blog( (int) $target );
		if ( ! current_user_can( 'delete_post', $copy ) ) {
			restore_current_blog();
			return new WP_Error( 'forbidden', __( 'An unfinished copy of this content is on the target site and you cannot delete it to make it again.', 'apg-multisite-suite' ) );
		}
		$children = get_children(
			array(
				'post_parent' => $copy,
				'post_type'   => 'product_variation',
				'post_status' => 'any',
				'fields'      => 'ids',
			)
		);
		restore_current_blog();

		foreach ( array_merge( array_map( 'intval', (array) $children ), array( (int) $copy ) ) as $id ) {
			APG_Multisite_Translations::unlink( (int) $target, 'post', $id );
			switch_to_blog( (int) $target );
			wp_delete_post( $id, true );
			$left = (bool) get_post( $id );
			restore_current_blog();
			if ( $left ) {
				return new WP_Error( 'delete', __( 'An unfinished copy of this content could not be deleted from the target site, so it has not been made again. Delete it by hand and run the copy again.', 'apg-multisite-suite' ) );
			}
		}

		return true;
	}

	/**
	 * Whether every variation of a variable product has its linked copy under the copy.
	 *
	 * @param int $source  Source site.
	 * @param int $post_id Post of the source site.
	 * @param int $target  Target site.
	 * @param int $copy_id Copy on the target site.
	 * @return bool
	 */
	private static function variations_arrived( $source, $post_id, $target, $copy_id ) {
		switch_to_blog( $source );
		$variations = 'product' === get_post_type( $post_id ) ? get_posts(
			array(
				'post_type'      => 'product_variation',
				'post_parent'    => $post_id,
				'post_status'    => array( 'publish', 'private' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		) : array();
		restore_current_blog();

		foreach ( $variations as $variation ) {
			$there = (int) APG_Multisite_Translations::get_translation( $source, 'post', (int) $variation, $target );
			switch_to_blog( $target );
			$ok = $there && (int) wp_get_post_parent_id( $there ) === (int) $copy_id;
			restore_current_blog();
			if ( ! $ok ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a copy has the translation of every term of its original, giving it the missing
	 * ones first when asked.
	 *
	 * @param int  $source  Source site.
	 * @param int  $post_id Post of the source site.
	 * @param int  $target  Target site.
	 * @param int  $copy_id Copy on the target site.
	 * @param bool $repair  Whether the missing terms are copied and given first.
	 * @return bool
	 */
	private static function terms_arrived( $source, $post_id, $target, $copy_id, $repair = false ) {
		switch_to_blog( $source );
		$taxonomies = array_values(
			array_filter(
				get_object_taxonomies( (string) get_post_type( $post_id ) ),
				function ( $taxonomy ) use ( $target ) {
					/** This filter is documented in includes/modulos/contenido/class-apg-multisite-content-admin.php */
					return APG_Multisite_Cloner::is_linkable_taxonomy( $taxonomy ) && apply_filters( 'apg_multisite_site_accepts_taxonomy', true, $taxonomy, (int) $target );
				}
			)
		);
		$terms      = $taxonomies ? wp_get_object_terms( $post_id, $taxonomies ) : array();
		restore_current_blog();
		if ( is_wp_error( $terms ) ) {
			return false;
		}

		$missing = array();
		switch_to_blog( $target );
		$assigned = array_map( 'intval', (array) wp_get_object_terms( $copy_id, $taxonomies, array( 'fields' => 'ids' ) ) );
		restore_current_blog();
		foreach ( $terms as $term ) {
			$there = (int) APG_Multisite_Translations::get_translation( $source, 'term', $term->term_id, $target );
			if ( ! $there ) {
				// Not linked (the user may not edit terms there): the copy gets the term of the
				// target site with the same slug, as the cloner gives it.
				switch_to_blog( $target );
				$same  = get_term_by( 'slug', $term->slug, $term->taxonomy );
				$there = $same instanceof WP_Term ? (int) $same->term_id : 0;
				restore_current_blog();
			}
			if ( ! $there || ! in_array( $there, $assigned, true ) ) {
				$missing[] = $term;
			}
		}
		if ( ! $missing || ! $repair ) {
			return ! $missing;
		}

		foreach ( $missing as $term ) {
			$there = APG_Multisite_Cloner::clone_term( $source, $term->term_id, $term->taxonomy, $target );
			if ( ! is_wp_error( $there ) && $there ) {
				switch_to_blog( $target );
				wp_set_object_terms( $copy_id, array( (int) $there ), $term->taxonomy, true );
				restore_current_blog();
			}
		}

		return self::terms_arrived( $source, $post_id, $target, $copy_id, false );
	}

	/**
	 * The copy this tool made of a post, also one cut off halfway.
	 *
	 * @param int    $target Target site.
	 * @param string $mark   Source site and post.
	 * @param string $type   Content type.
	 * @return int 0 when there is none.
	 */
	private static function marked_copy( $target, $mark, $type ) {
		switch_to_blog( (int) $target );
		$found = get_posts(
			array(
				'post_type'        => $type,
				'post_status'      => 'any',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Only while copying.
				'meta_key'         => self::MARK,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
				'meta_value'       => $mark,
			)
		);
		restore_current_blog();

		return $found ? (int) $found[0] : 0;
	}

}
