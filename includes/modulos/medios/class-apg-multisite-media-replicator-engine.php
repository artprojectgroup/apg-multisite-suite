<?php
/**
 * Replicator engine.
 *
 * @package APG_Multisite_Suite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the replication and the shared deletion of media items.
 */
final class APG_Multisite_Media_Replicator_Engine {

	/**
	 * Network map.
	 *
	 * @var APG_Multisite_Network
	 */
	private $network;

	/**
	 * Item being replicated right now.
	 *
	 * @var APG_Multisite_Media_Item|null
	 */
	private $item_in_process = null;

	/**
	 * Item enqueued for replication, not started yet.
	 *
	 * @var APG_Multisite_Media_Item|null
	 */
	private $item_in_queue = null;

	/**
	 * Whether a shared deletion is running. Stops the deletions it triggers from cascading.
	 *
	 * @var bool
	 */
	private $deleting = false;

	/**
	 * Whether replication is paused: other parts of the plugin are creating attachments that
	 * must not be taken for new uploads.
	 *
	 * @var int
	 */
	private $paused = 0;

	/**
	 * Returns the singleton.
	 *
	 * @return APG_Multisite_Media_Replicator_Engine
	 */
	public static function instance() {
		static $inst = null;
		if ( null === $inst ) {
			$inst = new self();
		}
		return $inst;
	}

	/**
	 * Private constructor: use instance().
	 */
	private function __construct() {
		$this->network = APG_Multisite_Network::instance();
	}

	/**
	 * Returns the item being replicated, or false when the engine is idle.
	 *
	 * A running shared deletion also counts as busy, so the attachments it removes do not start
	 * anything new.
	 *
	 * @return APG_Multisite_Media_Item|bool
	 */
	public function what_is_replicating() {
		if ( null !== $this->item_in_process ) {
			return $this->item_in_process;
		}
		return $this->deleting || $this->paused > 0;
	}

	/**
	 * Pauses replication while attachments are created by someone else. Calls nest.
	 */
	public function pause() {
		++$this->paused;
	}

	/**
	 * Resumes replication after pause().
	 */
	public function resume() {
		$this->paused = max( 0, $this->paused - 1 );
	}

	/**
	 * Enqueues an item for replication without starting it. Only one item can wait at a time:
	 * enqueueing replaces the previous one. Ignored items are not enqueued.
	 *
	 * @param APG_Multisite_Media_Item $media_item Item to replicate.
	 */
	public function enqueue_for_replication( APG_Multisite_Media_Item $media_item ) {
		$this->item_in_queue = null;

		if ( $media_item->is_ignored() ) {
			return;
		}

		$this->item_in_queue = $media_item;
	}

	/**
	 * Replicates the enqueued original item to every site linked with its own, creating the copies
	 * that do not exist yet. Hooked to shutdown as a fallback, called directly by bulk replication.
	 *
	 * @param array|null $metadata Metadata of the item, when it is not saved yet.
	 * @return bool True when the item was processed without errors.
	 */
	public function replicate_item( $metadata = null ) {
		if ( false !== $this->what_is_replicating() || null === $this->item_in_queue ) {
			return false;
		}

		$this->item_in_process = $this->item_in_queue;
		$this->item_in_queue   = null;

		$result = $this->replicate( $this->item_in_process, is_array( $metadata ) ? $metadata : null );

		$this->item_in_process = null;

		return $result;
	}

	/**
	 * Replicates the enqueued item as soon as its metadata is complete. Filter callback of
	 * wp_generate_attachment_metadata: the metadata is returned untouched.
	 *
	 * @param array $metadata      Generated attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public function replicate_with_metadata( $metadata, $attachment_id ) {
		if ( null !== $this->item_in_queue && (int) $attachment_id === $this->item_in_queue->get_id() ) {
			$this->replicate_item( $metadata );
		}

		return $metadata;
	}

	/**
	 * Creates the missing copies of an original item.
	 *
	 * @param APG_Multisite_Media_Item $item     Original item, on the current site.
	 * @param array|null               $metadata Metadata to copy; read from the item when null.
	 * @return bool
	 */
	private function replicate( APG_Multisite_Media_Item $item, $metadata = null ) {
		if ( ! $item->exists() || ! $item->is_original() ) {
			return false;
		}

		$current_site_id = get_current_blog_id();
		$attachment      = $item->get_post();
		$path            = get_attached_file( $attachment->ID );

		if ( ! $path ) {
			return false;
		}

		// The texts are per site, but every copy starts with those of the original.
		$copy_args = array(
			'post_mime_type' => $attachment->post_mime_type,
			'post_title'     => wp_slash( $attachment->post_title ),
			'post_excerpt'   => wp_slash( $attachment->post_excerpt ),
			'post_content'   => wp_slash( $attachment->post_content ),
			'post_status'    => $attachment->post_status,
			'post_parent'    => 0,
			'guid'           => str_replace( get_site_url(), '<<REPLACE_SITE_URL>>', $attachment->guid ),
		);
		$alt       = (string) get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true );
		$metadata  = null !== $metadata ? $metadata : wp_get_attachment_metadata( $attachment->ID );
		$origin    = array( $current_site_id => (int) $attachment->ID );

		/*
		 * Two requests replicating the same original (an upload and the bulk tool) would each
		 * write back their own copy list and lose the other's: the map is read and written under
		 * a database lock of this attachment.
		 */
		if ( ! APG_Multisite_Media_Module::lock_group( $current_site_id, $attachment->ID ) ) {
			// Another request is changing this group: the bulk replication picks it up later.
			return false;
		}

		$replication_info = get_post_meta( $attachment->ID, 'apg_multisite_media_replication_info', true );
		if ( ! is_array( $replication_info ) ) {
			$replication_info = array();
		}

		// A copy deleted on its site without the plugin knowing is not a copy any more.
		foreach ( $replication_info as $site_id => $copy_id ) {
			if ( ! $this->network->site_exists( (int) $site_id ) ) {
				continue;
			}
			switch_to_blog( (int) $site_id );
			$exists = 'attachment' === get_post_type( (int) $copy_id );
			restore_current_blog();
			if ( ! $exists ) {
				unset( $replication_info[ $site_id ] );
			}
		}

		$sites_to_sync = array_diff(
			$this->network->get_linked( 'media', $current_site_id ),
			array_map( 'intval', array_keys( $replication_info ) ),
			array( $current_site_id )
		);

		$success = true;

		foreach ( $sites_to_sync as $site_id ) {
			if ( ! $this->site_is_available( $site_id ) ) {
				continue;
			}

			switch_to_blog( $site_id );

			// Double-check on the target site that no copy exists already.
			$existing = get_posts(
				array(
					'post_type'              => 'attachment',
					'post_status'            => 'inherit',
					'posts_per_page'         => 1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The origin reference is only stored as post meta; this runs once per target site and item.
					'meta_key'               => 'apg_multisite_media_original_file',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
					'meta_value'             => maybe_serialize( $origin ),
				)
			);

			if ( empty( $existing ) ) {
				$replicated_id = $this->create_attachment( $copy_args, $path, $metadata, $site_id );
				if ( is_wp_error( $replicated_id ) || ! $replicated_id ) {
					$success = false;
					restore_current_blog();
					continue;
				}
				update_post_meta( $replicated_id, 'apg_multisite_media_original_file', $origin );
				if ( '' !== $alt ) {
					update_post_meta( $replicated_id, '_wp_attachment_image_alt', wp_slash( $alt ) );
				}
			} else {
				// Re-link a copy that lost its reference (should never happen).
				$replicated_id = (int) $existing[0];
			}

			$replication_info[ $site_id ] = $replicated_id;
			restore_current_blog();
		}

		update_post_meta( $attachment->ID, 'apg_multisite_media_replication_info', $replication_info );
		APG_Multisite_Media_Module::unlock_group( $current_site_id, $attachment->ID );

		// Every copy is attached to the translation of the post the original is attached to.
		APG_Multisite_Media_Parents::sync_group( $current_site_id, (int) $attachment->ID );

		return $success;
	}

	/**
	 * Creates the copy on the current (target) site, with a GUID on the target site's domain.
	 *
	 * The source metadata is reused because both attachments point to the same files: regenerating
	 * it rewrote every thumbnail of the shared file once per target site and slowed bulk
	 * replication down. It is only generated when the source has none.
	 *
	 * @param array      $args     Attachment post data.
	 * @param string     $path     Absolute path of the shared file.
	 * @param array|bool $metadata Source attachment metadata.
	 * @param int        $site_id  Target site ID.
	 * @return int|WP_Error Attachment ID or error.
	 */
	private function create_attachment( $args, $path, $metadata, $site_id ) {
		$args['guid'] = str_replace( '<<REPLACE_SITE_URL>>', get_site_url( $site_id ), $args['guid'] );

		/*
		 * FileBird files every new attachment in the folder of the request (fbv), the folder of
		 * the original on its site: on this site that ID is another folder or none, and the copy
		 * ends up invisible in its tree. Without it, FileBird leaves the copy alone.
		 */
		// phpcs:disable WordPress.Security.NonceVerification -- Only hidden from FileBird while the copy is created, then put back untouched.
		$request = array();
		foreach ( array( '_REQUEST', '_GET', '_POST' ) as $source ) {
			if ( isset( $GLOBALS[ $source ]['fbv'] ) ) {
				$request[ $source ] = $GLOBALS[ $source ]['fbv'];
				unset( $GLOBALS[ $source ]['fbv'] );
			}
		}

		$attachment_id = wp_insert_attachment( $args, $path, 0, true );

		foreach ( $request as $source => $value ) {
			$GLOBALS[ $source ]['fbv'] = $value;
		}
		// phpcs:enable WordPress.Security.NonceVerification

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		// Any folder another plugin gave the new copy belongs to the original's site, never to this one.
		global $wpdb;
		$folders = $wpdb->prefix . 'fbv_attachment_folder';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence of FileBird's table, once per copy.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $folders ) ) ) === $folders ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- FileBird has no API to unfile an attachment from every folder.
			$wpdb->delete( $folders, array( 'attachment_id' => (int) $attachment_id ), array( '%d' ) );
		}

		if ( is_array( $metadata ) && ! empty( $metadata ) ) {
			if ( isset( $metadata['file'] ) ) {
				$metadata['file'] = _wp_relative_upload_path( $path );
			}
		} else {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$metadata = wp_generate_attachment_metadata( $attachment_id, $path );
		}

		wp_update_attachment_metadata( $attachment_id, $metadata );

		return $attachment_id;
	}


	/**
	 * Whether a site still exists and is not flagged as deleted.
	 *
	 * @param int $blog_id Site ID.
	 * @return bool
	 */
	private function site_is_available( $blog_id ) {
		$site = get_site( $blog_id );
		return $site && ! (int) $site->deleted;
	}
}
