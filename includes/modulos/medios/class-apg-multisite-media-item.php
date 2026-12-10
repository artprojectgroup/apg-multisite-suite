<?php
/**
 * Media item.
 *
 * @package APG_Multisite_Suite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides information about a media item on a specific site.
 */
class APG_Multisite_Media_Item {

	/**
	 * Attachment post.
	 *
	 * @var WP_Post|null
	 */
	private $post = null;

	/**
	 * All post meta of the attachment, as returned by get_post_meta( $id ).
	 *
	 * @var array
	 */
	private $meta = array();

	/**
	 * Site the item belongs to.
	 *
	 * @var int
	 */
	private $blog_id;

	/**
	 * Loads the post and its meta data from the current site.
	 *
	 * @param int|WP_Post $attachment Attachment ID or post.
	 */
	public function __construct( $attachment ) {
		if ( $attachment instanceof WP_Post ) {
			$this->post = $attachment;
		} elseif ( is_numeric( $attachment ) ) {
			$post       = get_post( (int) $attachment );
			$this->post = $post instanceof WP_Post ? $post : null;
		}

		if ( $this->post && 'attachment' !== $this->post->post_type ) {
			$this->post = null;
		}

		$this->meta    = $this->post ? get_post_meta( $this->post->ID ) : array();
		$this->blog_id = get_current_blog_id();
	}

	/**
	 * Whether the item points to an existing attachment.
	 *
	 * @return bool
	 */
	public function exists() {
		return null !== $this->post;
	}

	/**
	 * Whether the attachment is an original (true) or a replicated copy (false).
	 * An attachment is original when it holds no reference to an original file.
	 *
	 * @return bool
	 */
	public function is_original() {
		return empty( $this->meta['apg_multisite_media_original_file'] );
	}

	/**
	 * Returns the attachment ID.
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->post ? (int) $this->post->ID : 0;
	}

	/**
	 * Returns the attachment post.
	 *
	 * @return WP_Post|null
	 */
	public function get_post() {
		return $this->post;
	}

	/**
	 * Returns the site the item belongs to.
	 *
	 * @return int
	 */
	public function get_blog_id() {
		return $this->blog_id;
	}

	/**
	 * Returns the copies of this item on other sites (site ID => attachment ID).
	 *
	 * @return array|false False when called for a copy.
	 */
	public function get_copies() {
		if ( ! $this->is_original() ) {
			return false;
		}

		$copies = isset( $this->meta['apg_multisite_media_replication_info'][0] ) ? maybe_unserialize( $this->meta['apg_multisite_media_replication_info'][0] ) : array();

		return is_array( $copies ) ? $copies : array();
	}

	/**
	 * Whether the item has a copy on the given site. Reads the stored value, not the cached one.
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	public function has_copy_on( $site_id ) {
		if ( ! $this->post ) {
			return false;
		}

		$copies = $this->get_stored_copies();

		return isset( $copies[ (int) $site_id ] );
	}

	/**
	 * Reads the replication info straight from the item's site.
	 *
	 * @return array
	 */
	private function get_stored_copies() {
		$switched = get_current_blog_id() !== $this->blog_id;
		if ( $switched ) {
			switch_to_blog( $this->blog_id );
		}

		$copies = get_post_meta( $this->post->ID, 'apg_multisite_media_replication_info', true );

		if ( $switched ) {
			restore_current_blog();
		}

		return is_array( $copies ) ? $copies : array();
	}

	/**
	 * Marks the item as ignored. Ignored items no longer count as "unsynced".
	 */
	public function mark_ignored() {
		if ( ! $this->post ) {
			return;
		}

		$this->meta['apg_multisite_media_ignored'] = array( '1' );
		update_post_meta( $this->post->ID, 'apg_multisite_media_ignored', '1' );
	}

	/**
	 * Whether the item is ignored (typically because of a third party filter).
	 *
	 * @return bool
	 */
	public function is_ignored() {
		$ignored_meta = isset( $this->meta['apg_multisite_media_ignored'] ) ? $this->meta['apg_multisite_media_ignored'] : '';
		if ( is_array( $ignored_meta ) ) {
			$ignored_meta = reset( $ignored_meta );
		}

		if ( '1' === (string) $ignored_meta ) {
			return true;
		}

		/**
		 * Filters whether a media item must be left out of replication.
		 *
		 * @since 0.1.0
		 *
		 * @param bool                        $ignored Whether the item is ignored. Default false.
		 * @param APG_Multisite_Media_Item $item    The media item.
		 */
		$ignored = (bool) apply_filters( 'apg_multisite_media_item_is_ignored', false, $this );

		// Remember the decision: it keeps the item out of the "unsynced" count from now on.
		if ( $ignored ) {
			$this->mark_ignored();
		}

		return $ignored;
	}
}
