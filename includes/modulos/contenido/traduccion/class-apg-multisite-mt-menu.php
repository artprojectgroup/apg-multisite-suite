<?php
/**
 * Machine translation: the labels of the menus.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The menus copied to the site of another language point to the translations of their content,
 * and an item without a label of its own shows the title of its translation. Only the labels of
 * their own (a custom link, a title changed by hand), their titles and their descriptions are
 * translated here, once.
 */
final class APG_Multisite_MT_Menu {

	/**
	 * Runs a job of the queue: every menu item of the target site still with the texts of the
	 * source language.
	 *
	 * @param array $job Row of the queue.
	 * @return true|WP_Error
	 */
	public static function run( array $job ) {
		$source_blog = (int) $job['source_blog'];
		$target_blog = (int) $job['target_blog'];
		if ( ! get_site( $target_blog ) ) {
			return new WP_Error( 'apg_multisite_mt_gone', __( 'The site of the translation no longer exists.', 'apg-multisite-suite' ) );
		}

		// Only the menus that came from the original site (the copy writes them with the same
		// slug): a menu made by hand on the translation is left as it was written.
		switch_to_blog( $source_blog );
		$slugs = wp_list_pluck( wp_get_nav_menus(), 'slug' );
		restore_current_blog();
		if ( ! $slugs ) {
			return true;
		}

		switch_to_blog( $target_blog );
		$items   = get_posts(
			array(
				'post_type'      => 'nav_menu_item',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Once per copy of the menus.
				'tax_query'      => array(
					array(
						'taxonomy' => 'nav_menu',
						'field'    => 'slug',
						'terms'    => $slugs,
					),
				),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Once per copy of the menus.
				'meta_query'     => array(
					array(
						'key'     => APG_Multisite_MT_Post::META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		$fields  = array();
		$formats = array();
		foreach ( $items as $item ) {
			foreach ( array(
				'title'       => $item->post_title,
				// WordPress keeps the title attribute of an item in its excerpt.
				'attr'        => $item->post_excerpt,
				'description' => $item->post_content,
			) as $part => $text ) {
				if ( '' !== trim( (string) $text ) ) {
					$fields[ $item->ID . ':' . $part ]  = $text;
					$formats[ $item->ID . ':' . $part ] = 'text';
				}
			}
		}
		restore_current_blog();

		if ( ! $fields ) {
			return true;
		}
		$done = APG_Multisite_MT_Engine::translate( $fields, $formats, $source_blog, $target_blog );
		if ( is_wp_error( $done ) ) {
			return $done;
		}

		switch_to_blog( $target_blog );
		$by_item = array();
		foreach ( $done as $key => $text ) {
			list( $id, $part )             = explode( ':', $key, 2 );
			$by_item[ (int) $id ][ $part ] = $text;
		}
		foreach ( $by_item as $id => $parts ) {
			$update = array( 'ID' => $id );
			if ( isset( $parts['title'] ) ) {
				$update['post_title'] = $parts['title'];
			}
			if ( isset( $parts['description'] ) ) {
				$update['post_content'] = $parts['description'];
			}
			if ( isset( $parts['attr'] ) ) {
				$update['post_excerpt'] = $parts['attr'];
			}
			wp_update_post( wp_slash( $update ) );
			update_post_meta( $id, APG_Multisite_MT_Post::META, array( 'date' => current_time( 'mysql', true ) ) );
		}
		restore_current_blog();

		return true;
	}
}
