<?php
/**
 * Media item lists.
 *
 * @package APG_Multisite_Suite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queries media items across sites.
 */
class APG_Multisite_Media_Item_List {

	/**
	 * Returns the next batch of original items of the source site that have no copy on the target
	 * site, together with the total number of such items.
	 *
	 * The old query decided "already synced" with a LIKE over the serialised replication info,
	 * which also matched when the target ID appeared as a copy's attachment ID, so some items were
	 * never replicated. The replication info is now unserialised and checked by key.
	 *
	 * @param int $source_site    Source site ID.
	 * @param int $target_site    Target site ID.
	 * @param int $max_batch_size Maximum number of items to return.
	 * @return array {
	 *     @type APG_Multisite_Media_Item[] $items Items of the batch.
	 *     @type int                           $count Unsynced items left, ignored ones excluded.
	 * }
	 */
	public static function get_unsynced_by_site( $source_site, $target_site, $max_batch_size = 999 ) {
		global $wpdb;

		$source_site = (int) $source_site;
		$target_site = (int) $target_site;
		$items       = array();

		$switched = get_current_blog_id() !== $source_site;
		if ( $switched ) {
			switch_to_blog( $source_site );
		}

		// Originals (no apg_multisite_media_original_file) not flagged as ignored, with their replication info.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off batch scan over three meta keys; WP_Query cannot return the joined meta value and results change on every batch.
		$rows = $wpdb->get_results(
			"SELECT p.ID, MAX(mt1.meta_value) AS replication_info
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} mt ON ( p.ID = mt.post_id AND mt.meta_key = 'apg_multisite_media_original_file' )
				LEFT JOIN {$wpdb->postmeta} mt1 ON ( p.ID = mt1.post_id AND mt1.meta_key = 'apg_multisite_media_replication_info' )
				LEFT JOIN {$wpdb->postmeta} mt2 ON ( p.ID = mt2.post_id AND mt2.meta_key = 'apg_multisite_media_ignored' AND mt2.meta_value = '1' )
				WHERE p.post_type = 'attachment'
					AND mt.post_id IS NULL
					AND mt2.post_id IS NULL
				GROUP BY p.ID
				ORDER BY p.ID ASC"
		);

		$unsynced_ids = array();
		$mapped       = array();
		foreach ( (array) $rows as $row ) {
			$copies = maybe_unserialize( $row->replication_info );
			if ( ! is_array( $copies ) || ! isset( $copies[ $target_site ] ) ) {
				$unsynced_ids[] = (int) $row->ID;
			} else {
				$mapped[ (int) $copies[ $target_site ] ] = (int) $row->ID;
			}
		}

		// A copy deleted by hand (or before the plugin noticed deletions) is still in the map:
		// the original is not replicated there unless the copy really exists.
		if ( $mapped ) {
			$target_posts = $wpdb->get_blog_prefix( $target_site ) . 'posts';
			$existing     = array();
			foreach ( array_chunk( array_keys( $mapped ), 500 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table built from the network prefix; one %d per ID.
				$existing = array_merge( $existing, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM `{$target_posts}` WHERE post_type = 'attachment' AND ID IN ( {$placeholders} )", $chunk ) ) ) );
			}
			foreach ( array_diff( array_keys( $mapped ), $existing ) as $missing ) {
				$unsynced_ids[] = $mapped[ $missing ];
			}
			sort( $unsynced_ids );
		}
		$count_unsynced = count( $unsynced_ids );

		foreach ( $unsynced_ids as $item_id ) {
			$media_item = new APG_Multisite_Media_Item( $item_id );

			if ( $media_item->exists() && ! $media_item->is_ignored() ) {
				$items[] = $media_item;
			} else {
				// An item ignored right now is no longer "unsynced" in that sense.
				--$count_unsynced;
			}

			if ( $max_batch_size <= count( $items ) ) {
				break;
			}
		}

		if ( $switched ) {
			restore_current_blog();
		}

		return array(
			'items' => $items,
			'count' => max( 0, $count_unsynced ),
		);
	}

	/**
	 * Counts the original media items of the current site, whatever it is at the time of calling.
	 *
	 * @return int
	 */
	public static function cur_site_media_count() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate over a meta join, recalculated on every replication batch on purpose.
		$count = $wpdb->get_var(
			"SELECT COUNT(p.ID)
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} mt ON ( p.ID = mt.post_id AND mt.meta_key = 'apg_multisite_media_original_file' )
				WHERE mt.post_id IS NULL
					AND p.post_type = 'attachment'"
		);

		return (int) $count;
	}
}
