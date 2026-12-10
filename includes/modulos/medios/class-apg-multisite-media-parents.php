<?php
/**
 * The post each copy of a media item is attached to.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Attaches every copy of a media item to the translation of the post its original is attached
 * to ("Uploaded to"), resolved through the translations of the plugin, never through the IDs:
 * two sites number their posts on their own, and an ID inherited from another site points, at
 * best by chance, to the right post.
 *
 * - The original decides. A copy follows it; an original is never changed from a copy.
 * - Parent translated on the site of the copy: the copy goes under that translation.
 * - Parent not translated there yet: the copy is attached to nothing (0) rather than to a post of
 *   another site. A copy attached to an existing post of its site that is the translation of no
 *   other post is left alone: it was attached by hand, or by a clone of the whole site, where the
 *   IDs are the same by construction.
 * - Parent translated later: linking the translation attaches the copies then.
 * - Nothing is written when the copy is already where it should be, so running it again changes
 *   nothing.
 *
 * The copies are found through the group of the media item (the original knows its copies). An
 * independent copy of the file, made with media sharing off, belongs to no group: it gets its
 * parent when it is made, and a translation linked later cannot find it.
 */
final class APG_Multisite_Media_Parents {


	/**
	 * Attaches a copy to the translation of the parent of its source.
	 *
	 * @param int  $source_blog Site of the source attachment (the original).
	 * @param int  $source_id   Source attachment.
	 * @param int  $target_blog Site of the copy.
	 * @param int  $copy_id     Copy.
	 * @param bool $dry         Only say what would be done.
	 * @return string What was done: same, attached, detached or kept (an attachment by hand).
	 */
	public static function sync_copy( $source_blog, $source_id, $target_blog, $copy_id, $dry = false ) {
		$source_blog = (int) $source_blog;
		$target_blog = (int) $target_blog;
		$copy_id     = (int) $copy_id;
		if ( ! $copy_id || $source_blog === $target_blog ) {
			return 'same';
		}

		switch_to_blog( $source_blog );
		$parent = (int) wp_get_post_parent_id( (int) $source_id );
		restore_current_blog();
		// An original attached to nothing says nothing about its copies.
		if ( ! $parent ) {
			return 'same';
		}
		$expected = (int) APG_Multisite_Translations::get_translation( $source_blog, 'post', $parent, $target_blog );

		switch_to_blog( $target_blog );
		// A link left by a post deleted without the plugin knowing is no translation.
		if ( $expected && ! get_post( $expected ) ) {
			$expected = 0;
		}
		$is_media = 'attachment' === get_post_type( $copy_id );
		$current  = (int) wp_get_post_parent_id( $copy_id );
		$exists   = $current && get_post( $current );
		restore_current_blog();
		if ( ! $is_media || $current === $expected ) {
			return 'same';
		}

		if ( ! $expected ) {
			// Kept: an existing post of its site that stands for no other post.
			if ( $exists && ! APG_Multisite_Translations::get_translations( $target_blog, 'post', $current ) ) {
				return 'kept';
			}
			if ( ! $dry ) {
				self::set_parent( $target_blog, $copy_id, 0 );
			}
			return 'detached';
		}

		if ( ! $dry ) {
			self::set_parent( $target_blog, $copy_id, $expected );
		}

		return 'attached';
	}

	/**
	 * Attaches every copy of a media item, found from any of its members.
	 *
	 * @param int  $blog          Site of the attachment.
	 * @param int  $attachment_id Attachment: the original or one of its copies.
	 * @param bool $dry           Only say what would be done.
	 * @return array What was done => how many copies.
	 */
	public static function sync_group( $blog, $attachment_id, $dry = false ) {
		$root   = self::original( (int) $blog, (int) $attachment_id );
		$result = array();

		switch_to_blog( $root[0] );
		$copies = get_post_meta( $root[1], 'apg_multisite_media_replication_info', true );
		restore_current_blog();
		foreach ( is_array( $copies ) ? $copies : array() as $site => $copy ) {
			if ( ! APG_Multisite_Network::instance()->site_exists( (int) $site ) ) {
				continue;
			}
			$done            = self::sync_copy( $root[0], $root[1], (int) $site, (int) $copy, $dry );
			$result[ $done ] = isset( $result[ $done ] ) ? $result[ $done ] + 1 : 1;
		}

		return $result;
	}

	/**
	 * The original of a media item.
	 *
	 * @param int $blog          Site of the attachment.
	 * @param int $attachment_id Attachment.
	 * @return int[] Site and ID; the attachment itself when it is no copy.
	 */
	private static function original( $blog, $attachment_id ) {
		switch_to_blog( $blog );
		$origin = get_post_meta( $attachment_id, 'apg_multisite_media_original_file', true );
		restore_current_blog();

		if ( is_array( $origin ) && $origin && (int) current( $origin ) ) {
			return array( (int) key( $origin ), (int) current( $origin ) );
		}

		return array( $blog, $attachment_id );
	}



	/**
	 * Writes the parent of a copy, without the hooks of an update: the texts of the copy, its
	 * group and its files do not change.
	 *
	 * @param int $blog    Site.
	 * @param int $copy_id Copy.
	 * @param int $parent_id Parent, 0 for none.
	 */
	private static function set_parent( $blog, $copy_id, $parent_id ) {
		global $wpdb;

		switch_to_blog( (int) $blog );
		$wpdb->update( $wpdb->posts, array( 'post_parent' => (int) $parent_id ), array( 'ID' => (int) $copy_id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One column of one attachment; its cache is cleaned below.
		clean_post_cache( (int) $copy_id );
		restore_current_blog();
	}
}
