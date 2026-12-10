<?php
/**
 * Tools of the Media module: checking and repairing the links between originals and copies, and
 * giving a site its own copy of the shared files.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Batch tools of the Troubleshoot section of the Media module.
 */
final class APG_Multisite_Media_Tools {

	/**
	 * AJAX action, and nonce action, of the check and repair.
	 */
	const AUDIT_ACTION = 'apg_multisite_media_audit';

	/**
	 * AJAX action, and nonce action, of giving a site its own files.
	 */
	const DETACH_ACTION = 'apg_multisite_media_detach';

	/**
	 * Attachments per batch.
	 */
	const BATCH = 50;

	/**
	 * Media module.
	 *
	 * @var APG_Multisite_Media_Module
	 */
	private $module;

	/**
	 * Constructor.
	 *
	 * @param APG_Multisite_Media_Module $module Media module.
	 */
	public function __construct( APG_Multisite_Media_Module $module ) {
		$this->module = $module;
	}

	/**
	 * Registers the AJAX handlers.
	 */
	public function register() {
		add_action( 'wp_ajax_' . self::AUDIT_ACTION, array( $this, 'audit' ) );
		add_action( 'wp_ajax_' . self::DETACH_ACTION, array( $this, 'detach' ) );
	}

	/**
	 * Outputs the check of the links, a subsection of Troubleshoot.
	 */
	public function render_audit() {
		?>
		<h2><?php esc_html_e( 'Check and repair the links', 'apg-multisite-suite' ); ?></h2>
		<p><?php esc_html_e( 'Goes through the media library of a site, or of every site, and checks that every copy knows its original and every original knows its copies, and that the files are on disk. It finds copies whose original was deleted, copies deleted without the plugin knowing, and links that point to the wrong item.', 'apg-multisite-suite' ); ?></p>
		<p><?php esc_html_e( 'Without “Repair what can be repaired”, it only counts the problems and lists them in the Activity tab. With it, it repairs what can be repaired: a copy whose original is gone becomes the original of the other copies, and links to items that no longer exist are removed. Missing files cannot be repaired: they are listed so you can upload them again. Media items and files are never deleted.', 'apg-multisite-suite' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="apg_multisite_audit_site"><?php esc_html_e( 'Site', 'apg-multisite-suite' ); ?></label></th>
				<td><?php APG_Multisite_Settings::render_site_select( 'apg_multisite_audit_site', array(), __( 'Every site', 'apg-multisite-suite' ) ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="apg_multisite_audit_repair"><?php esc_html_e( 'Repair what can be repaired', 'apg-multisite-suite' ); ?></label></th>
				<td><input type="checkbox" id="apg_multisite_audit_repair" /></td>
			</tr>
		</table>
		<p class="submit">
			<?php
			APG_Multisite_Settings::render_process_button(
				__( 'Check the links', 'apg-multisite-suite' ),
				self::AUDIT_ACTION,
				__( 'Checking the links of the media', 'apg-multisite-suite' ),
				array( 'apg_multisite_audit_site', 'apg_multisite_audit_repair' )
			);
			?>
		</p>
		<?php
	}

	/**
	 * Outputs the copy of the files of a site to its own folder, a subsection of Troubleshoot.
	 */
	public function render_detach() {
		?>
		<h2><?php esc_html_e( 'Give a site its own copy of the files', 'apg-multisite-suite' ); ?></h2>
		<p>
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: folder. */
					__( 'Copies every file the site uses from the shared folder of the network to its own folder (%s), with all its image sizes, and unlinks its media items from the other sites: from then on they are independent. The copies of the other sites keep working with the shared files, which are not moved nor deleted.', 'apg-multisite-suite' ),
					'<code>uploads/sites/ID</code>'
				),
				array( 'code' => array() )
			);
			?>
		</p>
		<p><?php esc_html_e( 'Use it to take a site out of the media sharing, or on every site before deactivating the plugin for good, so no site depends on it to find its images. Remove the site from the media relationships first, or what it uploads afterwards will be shared again.', 'apg-multisite-suite' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="apg_multisite_detach_site"><?php esc_html_e( 'Site', 'apg-multisite-suite' ); ?></label></th>
				<td><?php APG_Multisite_Settings::render_site_select( 'apg_multisite_detach_site', array_values( array_diff( APG_Multisite_Network::instance()->get_site_ids(), array( get_main_site_id() ) ) ) ); ?></td>
			</tr>
		</table>
		<p class="submit">
			<?php
			APG_Multisite_Settings::render_process_button(
				__( 'Copy the files to the site', 'apg-multisite-suite' ),
				self::DETACH_ACTION,
				__( 'Copying the files to the site', 'apg-multisite-suite' ),
				array( 'apg_multisite_detach_site' ),
				__( 'The media items of the site are going to stop being linked with the other sites, and its files are going to be copied to its own folder. Go on?', 'apg-multisite-suite' )
			);
			?>
		</p>
		<?php
	}

	/**
	 * Sites to check, the state of a batch, and the counts kept between batches.
	 *
	 * @param string $action Action, for the transient of the counts.
	 * @param int    $site   Chosen site, 0 for all.
	 * @return array sites, index, last attachment ID, counts.
	 */
	private function read_state( $action, $site ) {
		$sites = $site ? array( $site ) : APG_Multisite_Network::instance()->get_site_ids();
		$state = isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_ajax_request().
		$key   = $action . '_' . get_current_user_id();

		if ( '' === $state ) {
			$counts = array();
			$index  = 0;
			$last   = 0;
		} else {
			list( $index, $last ) = array_map( 'absint', explode( ':', $state . ':0' ) );
			$counts               = get_site_transient( $key );
			$counts               = is_array( $counts ) ? $counts : array();
		}

		return array( $sites, $index, $last, $counts, $key );
	}

	/**
	 * Attachment IDs of the current site after one, in order.
	 *
	 * @param int $after Last ID done.
	 * @return int[]
	 */
	private function next_ids( $after ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A batch walk by ID.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID ASC LIMIT %d", (int) $after, self::BATCH ) ) );
	}

	/**
	 * Check and repair. AJAX, in batches.
	 */
	public function audit() {
		APG_Multisite_Settings::check_ajax_request( self::AUDIT_ACTION, 'manage_network_options', false );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by check_ajax_request().
		$site   = isset( $_POST['apg_multisite_audit_site'] ) ? absint( wp_unslash( $_POST['apg_multisite_audit_site'] ) ) : 0;
		$repair = isset( $_POST['apg_multisite_audit_repair'] ) && 'yes' === $_POST['apg_multisite_audit_repair'];
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		list( $sites, $index, $last, $counts, $key ) = $this->read_state( self::AUDIT_ACTION, $site );

		$network = APG_Multisite_Network::instance();
		if ( isset( $sites[ $index ] ) && $network->site_exists( (int) $sites[ $index ] ) ) {
			$blog_id = (int) $sites[ $index ];
			switch_to_blog( $blog_id );
			$ids = $this->next_ids( $last );
			foreach ( $ids as $id ) {
				foreach ( $this->check( $blog_id, $id, $repair ) as $problem => $fixed ) {
					$bucket                        = $fixed ? 'fixed' : 'found';
					$counts[ $problem ][ $bucket ] = ( isset( $counts[ $problem ][ $bucket ] ) ? $counts[ $problem ][ $bucket ] : 0 ) + 1;
				}
				$last = $id;
			}
			restore_current_blog();
			if ( count( $ids ) < self::BATCH ) {
				++$index;
				$last = 0;
			}
		} else {
			++$index;
			$last = 0;
		}

		set_site_transient( $key, $counts, HOUR_IN_SECONDS );
		$remaining = max( 0, count( $sites ) - $index );

		wp_send_json_success(
			array(
				'total'     => count( $sites ),
				'remaining' => $remaining,
				'state'     => $index . ':' . $last,
				'message'   => 0 === $remaining ? $this->audit_message( $counts ) : '',
			)
		);
	}

	/**
	 * Checks one attachment of the current site and repairs it when asked.
	 *
	 * @param int  $blog_id Site ID.
	 * @param int  $id      Attachment ID.
	 * @param bool $repair  Whether to repair.
	 * @return array Problem => whether it was repaired.
	 */
	private function check( $blog_id, $id, $repair ) {
		$network  = APG_Multisite_Network::instance();
		$problems = array();

		// A file (or a size of it) that is not on disk, while another site of its group has it:
		// it was renamed there. Repaired with the name it has now.
		$path    = (string) get_post_meta( $id, '_wp_attached_file', true );
		$renamed = $this->module->heal_from_group( $blog_id, $id, $repair );
		if ( null !== $renamed ) {
			$problems['renamed_file'] = $renamed && $repair;
			$this->log( 'renamed_file', $blog_id, $id, 0, 0, $problems['renamed_file'], array( 'path' => $path ) );
		} else {
			$file = get_attached_file( $id );
			if ( $file && ! file_exists( $file ) ) {
				$problems['missing_file'] = false;
				$this->log( 'missing_file', $blog_id, $id, 0, 0, false, array( 'path' => $path ) );
			}
		}

		$original = get_post_meta( $id, 'apg_multisite_media_original_file', true );
		if ( is_array( $original ) && $original ) {
			$orig_blog = (int) key( $original );
			$orig_id   = (int) current( $original );
			$exists    = false;
			$map       = array();
			if ( $network->site_exists( $orig_blog ) ) {
				switch_to_blog( $orig_blog );
				$exists = 'attachment' === get_post_type( $orig_id );
				$map    = $exists ? self::copies_of( $orig_id ) : array();
				restore_current_blog();
			}

			if ( ! $exists ) {
				$problems['orphan_copy'] = $repair && $this->adopt_orphan( $blog_id, $id, $original );
				$this->log( 'orphan_copy', $blog_id, $id, $orig_blog, $orig_id, $problems['orphan_copy'] );
			} elseif ( ! isset( $map[ $blog_id ] ) || (int) $map[ $blog_id ] !== $id ) {
				$other = isset( $map[ $blog_id ] ) ? (int) $map[ $blog_id ] : 0;
				if ( $other && 'attachment' === get_post_type( $other ) ) {
					// Two copies of one original on the same site: only reported, both are in use.
					$problems['duplicate_copy'] = false;
					$this->log( 'duplicate_copy', $blog_id, $id, $orig_blog, $orig_id, false, array( 'other' => $other ) );
				} else {
					$fixed = false;
					if ( $repair && APG_Multisite_Media_Module::lock_group( $orig_blog, $orig_id ) ) {
						switch_to_blog( $orig_blog );
						$map             = self::copies_of( $orig_id );
						$map[ $blog_id ] = $id;
						$fixed           = (bool) update_post_meta( $orig_id, 'apg_multisite_media_replication_info', $map );
						restore_current_blog();
						APG_Multisite_Media_Module::unlock_group( $orig_blog, $orig_id );
					}
					$problems['unknown_copy'] = $fixed;
					$this->log( 'unknown_copy', $blog_id, $id, $orig_blog, $orig_id, $fixed );
				}
			}
		}

		$map = get_post_meta( $id, 'apg_multisite_media_replication_info', true );
		if ( is_array( $map ) && $map ) {
			$read    = $map;
			$changed = false;
			foreach ( $map as $copy_blog => $copy_id ) {
				$copy_exists = false;
				$points_back = false;
				if ( $network->site_exists( (int) $copy_blog ) ) {
					switch_to_blog( (int) $copy_blog );
					$copy_exists = 'attachment' === get_post_type( (int) $copy_id );
					$back        = $copy_exists ? get_post_meta( (int) $copy_id, 'apg_multisite_media_original_file', true ) : array();
					$points_back = is_array( $back ) && (int) key( $back ) === $blog_id && (int) current( $back ) === $id;
					if ( $copy_exists && ! $points_back && $repair && empty( $back ) ) {
						update_post_meta( (int) $copy_id, 'apg_multisite_media_original_file', array( $blog_id => $id ) );
					}
					restore_current_blog();
				}
				if ( ! $copy_exists ) {
					$problems['missing_copy'] = $repair;
					$this->log( 'missing_copy', $blog_id, $id, (int) $copy_blog, (int) $copy_id, $repair );
					if ( $repair ) {
						unset( $map[ $copy_blog ] );
						$changed = true;
					}
				} elseif ( ! $points_back ) {
					// The copy says nothing (repaired above) or names another original (only reported).
					$problems['wrong_link'] = $repair && empty( $back );
					$this->log( 'wrong_link', $blog_id, $id, (int) $copy_blog, (int) $copy_id, $problems['wrong_link'] );
				}
			}
			if ( $changed && APG_Multisite_Media_Module::lock_group( $blog_id, $id ) ) {
				// Only the copies found missing leave the list as it is now, not as it was read.
				// Only the entries that still name the very copy found missing: one replaced meanwhile stays.
				$now = self::copies_of( $id );
				foreach ( array_diff_key( $read, $map ) as $gone_blog => $gone_id ) {
					if ( isset( $now[ $gone_blog ] ) && (int) $now[ $gone_blog ] === (int) $gone_id ) {
						unset( $now[ $gone_blog ] );
					}
				}
				$now ? update_post_meta( $id, 'apg_multisite_media_replication_info', $now ) : delete_post_meta( $id, 'apg_multisite_media_replication_info' );
				APG_Multisite_Media_Module::unlock_group( $blog_id, $id );
			}
		}

		return $problems;
	}

	/**
	 * Copies of an original of the current site, read fresh: an empty value is no copy at all,
	 * never an entry for site 0.
	 *
	 * @param int $id Original.
	 * @return array Site ID => copy ID.
	 */
	private static function copies_of( $id ) {
		wp_cache_delete( (int) $id, 'post_meta' );
		$copies = get_post_meta( (int) $id, 'apg_multisite_media_replication_info', true );

		return is_array( $copies ) ? $copies : array();
	}

	/**
	 * A copy whose original is gone: the first one found becomes the original of the copies of
	 * the same original on the other sites.
	 *
	 * @param int   $blog_id  Site of the copy.
	 * @param int   $id       Copy.
	 * @param array $original Its stored original, site => ID.
	 * @return bool
	 */
	private function adopt_orphan( $blog_id, $id, array $original ) {
		// Under the lock of the lost original: two checks never adopt the same copies twice.
		if ( ! APG_Multisite_Media_Module::lock_group( (int) key( $original ), (int) current( $original ) ) ) {
			return false;
		}
		wp_cache_delete( $id, 'post_meta' );
		if ( get_post_meta( $id, 'apg_multisite_media_original_file', true ) !== $original ) {
			APG_Multisite_Media_Module::unlock_group( (int) key( $original ), (int) current( $original ) );
			return true;
		}
		$siblings = array();
		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			if ( (int) $site_id === $blog_id ) {
				continue;
			}
			switch_to_blog( (int) $site_id );
			$found = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'any',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The link only lives in post meta; a repair tool.
					'meta_key'       => 'apg_multisite_media_original_file',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
					'meta_value'     => maybe_serialize( $original ),
				)
			);
			if ( $found ) {
				$siblings[ (int) $site_id ] = (int) $found[0];
				update_post_meta( (int) $found[0], 'apg_multisite_media_original_file', array( $blog_id => $id ) );
			}
			restore_current_blog();
		}

		delete_post_meta( $id, 'apg_multisite_media_original_file' );
		if ( '' === (string) get_post_meta( $id, APG_Multisite_Media_Module::STORAGE_META, true ) ) {
			update_post_meta( $id, APG_Multisite_Media_Module::STORAGE_META, 'shared' );
		}
		if ( $siblings ) {
			update_post_meta( $id, 'apg_multisite_media_replication_info', $siblings );
		}
		APG_Multisite_Media_Module::unlock_group( (int) key( $original ), (int) current( $original ) );

		return true;
	}

	/**
	 * Logs a problem found by the check.
	 *
	 * @param string $problem     Problem.
	 * @param int    $blog_id     Site.
	 * @param int    $id          Attachment.
	 * @param int    $target_blog Other site.
	 * @param int    $target_id   Other attachment.
	 * @param bool   $fixed       Whether it was repaired.
	 * @param array  $detail      More detail.
	 */
	private function log( $problem, $blog_id, $id, $target_blog, $target_id, $fixed, array $detail = array() ) {
		$detail['message'] = $this->problem_label( $problem ) . ( $fixed ? ' ' . __( 'Repaired.', 'apg-multisite-suite' ) : '' );
		APG_Multisite_Log::add(
			'media',
			'audit',
			array(
				'status'      => $fixed ? 'ok' : 'failed',
				'blog_id'     => $blog_id,
				'object_id'   => $id,
				'target_blog' => $target_blog,
				'target_id'   => $target_id,
				'reference'   => $problem,
				'detail'      => $detail,
			)
		);
	}

	/**
	 * Text of a problem.
	 *
	 * @param string $problem Problem.
	 * @return string
	 */
	private function problem_label( $problem ) {
		$labels = array(
			'missing_file'   => __( 'The file is not on disk.', 'apg-multisite-suite' ),
			'renamed_file'   => __( 'The file, or a size of it, was renamed on another site of its group and this one still had the old name.', 'apg-multisite-suite' ),
			'orphan_copy'    => __( 'Copy whose original no longer exists.', 'apg-multisite-suite' ),
			'unknown_copy'   => __( 'Copy that its original did not know.', 'apg-multisite-suite' ),
			'duplicate_copy' => __( 'Two copies of the same original on one site.', 'apg-multisite-suite' ),
			'missing_copy'   => __( 'The original points to a copy that no longer exists.', 'apg-multisite-suite' ),
			'wrong_link'     => __( 'The copy does not point to its original.', 'apg-multisite-suite' ),
		);
		return isset( $labels[ $problem ] ) ? $labels[ $problem ] : $problem;
	}

	/**
	 * Final message of the check.
	 *
	 * @param array $counts Problem => found and fixed counts.
	 * @return string
	 */
	private function audit_message( array $counts ) {
		if ( empty( $counts ) ) {
			return __( 'Everything is right: every copy knows its original, every original knows its copies and every file is on disk.', 'apg-multisite-suite' );
		}

		$parts = array();
		foreach ( $counts as $problem => $count ) {
			$found = isset( $count['found'] ) ? (int) $count['found'] : 0;
			$fixed = isset( $count['fixed'] ) ? (int) $count['fixed'] : 0;
			/* translators: 1: problem, 2: times found, 3: times repaired. */
			$parts[] = sprintf( __( '%1$s %2$d, repaired %3$d.', 'apg-multisite-suite' ), $this->problem_label( $problem ), $found + $fixed, $fixed );
		}

		return implode( ' ', $parts ) . ' ' . __( 'The detail is in the Activity tab.', 'apg-multisite-suite' );
	}

	/**
	 * Gives a site its own copy of the shared files. AJAX, in batches.
	 */
	public function detach() {
		// A way out: it works without a license, so a network leaves the plugin without losing an image.
		APG_Multisite_Settings::check_ajax_request( self::DETACH_ACTION, 'manage_network_options', false );

		$site = isset( $_POST['apg_multisite_detach_site'] ) ? absint( wp_unslash( $_POST['apg_multisite_detach_site'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_ajax_request().
		if ( ! $site || is_main_site( $site ) || ! APG_Multisite_Network::instance()->site_exists( $site ) ) {
			wp_send_json_error(
				array(
					'code'    => 'site',
					'message' => __( 'Select a valid site. The main site always uses the shared folder: it is its own.', 'apg-multisite-suite' ),
				),
				400
			);
		}

		list( , , $last, $counts, $key ) = $this->read_state( self::DETACH_ACTION, $site );
		$folders                         = $this->module->get_folders( $site );

		switch_to_blog( $site );
		$ids = $this->next_ids( $last );
		foreach ( $ids as $id ) {
			$result = $this->detach_item( $id, $folders );
			if ( null !== $result ) {
				$bucket            = true === $result ? 'done' : 'failed';
				$counts[ $bucket ] = ( isset( $counts[ $bucket ] ) ? $counts[ $bucket ] : 0 ) + 1;
				if ( true !== $result ) {
					APG_Multisite_Log::add(
						'media',
						'detach',
						array(
							'status'    => 'failed',
							'blog_id'   => $site,
							'object_id' => $id,
							'detail'    => array( 'message' => $result ),
						)
					);
				}
			}
			$last = $id;
		}
		restore_current_blog();

		set_site_transient( $key, $counts, HOUR_IN_SECONDS );
		$done = count( $ids ) < self::BATCH;

		wp_send_json_success(
			array(
				'total'     => 2,
				'remaining' => $done ? 0 : 1,
				'state'     => '0:' . $last,
				'message'   => $done ? sprintf(
					/* translators: 1: media items made independent, 2: media items that failed. */
					__( 'Media items with their own files now: %1$d. Failed (listed in the Activity tab): %2$d.', 'apg-multisite-suite' ),
					isset( $counts['done'] ) ? (int) $counts['done'] : 0,
					isset( $counts['failed'] ) ? (int) $counts['failed'] : 0
				) : '',
			)
		);
	}

	/**
	 * Copies the files of one attachment of the current site to its own folder and unlinks it.
	 *
	 * @param int   $id      Attachment ID.
	 * @param array $folders shared and own folders of the site.
	 * @return true|string|null True when done, the error when it failed, null when it already
	 *                          had its own files.
	 */
	private function detach_item( $id, array $folders ) {
		$relative = (string) get_post_meta( $id, '_wp_attached_file', true );
		$storage  = (string) get_post_meta( $id, APG_Multisite_Media_Module::STORAGE_META, true );

		if ( '' === $relative || false !== strpos( $relative, '..' ) || 0 === strpos( $relative, '/' ) ) {
			return null;
		}
		$in_shared = file_exists( $folders['shared'] . '/' . $relative );
		$in_own    = file_exists( $folders['own'] . '/' . $relative );
		// Its own already, but still in a group (a detach cut off halfway): only the group is fixed.
		$linked = get_post_meta( $id, 'apg_multisite_media_original_file', true ) || get_post_meta( $id, 'apg_multisite_media_replication_info', true );
		if ( 'own' === $storage && $linked && $in_own ) {
			return $this->leave_group( $id );
		}
		if ( 'own' === $storage || ( '' === $storage && $in_own ) || ! $in_shared ) {
			return $in_shared || $in_own ? null : __( 'The file is not on disk.', 'apg-multisite-suite' );
		}

		$files = array( $relative );
		$dir   = dirname( $relative );
		$meta  = wp_get_attachment_metadata( $id );
		foreach ( array_merge( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array(), (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true ) ) as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = ( '.' === $dir ? '' : $dir . '/' ) . wp_basename( (string) $size['file'] );
			}
		}
		if ( ! empty( $meta['original_image'] ) ) {
			$files[] = ( '.' === $dir ? '' : $dir . '/' ) . wp_basename( (string) $meta['original_image'] );
		}

		/*
		 * Every file of the attachment is checked before anything changes: it has to be in the
		 * shared folder (not through a link out of it), and the site folder must either not have
		 * it or have the very same file (a detach that was cut off halfway). A different file with
		 * the same name stops the detach: adopting it would show another image.
		 */
		$shared = realpath( $folders['shared'] );
		$own    = wp_mkdir_p( $folders['own'] ) ? realpath( $folders['own'] ) : false;
		$copies = array();
		foreach ( array_unique( $files ) as $file ) {
			$from = $folders['shared'] . '/' . $file;
			$to   = $folders['own'] . '/' . $file;
			$real = realpath( $from );
			if ( false === $real || is_link( $from ) || false === $shared || 0 !== strpos( $real, $shared . DIRECTORY_SEPARATOR ) ) {
				// Without the shared file there is nothing to compare a local one with.
				/* translators: %s: file path inside the uploads. */
				return sprintf( __( 'A file of the attachment is not in the shared folder: %s.', 'apg-multisite-suite' ), $file );
			}
			if ( file_exists( $to ) || is_link( $to ) ) {
				if ( is_link( $to ) || ! is_file( $to ) || filesize( $to ) !== filesize( $real ) || md5_file( $to ) !== md5_file( $real ) ) {
					/* translators: %s: file path inside the uploads. */
					return sprintf( __( 'The folder of the site already has a different file with the same name: %s. Rename or remove it and try again.', 'apg-multisite-suite' ), $file );
				}
				continue;
			}
			$dir = wp_mkdir_p( dirname( $to ) ) ? realpath( dirname( $to ) ) : false;
			if ( false === $own || false === $dir || ( $dir !== $own && 0 !== strpos( $dir, $own . DIRECTORY_SEPARATOR ) ) ) {
				return __( 'The file could not be copied (no permission or no space).', 'apg-multisite-suite' );
			}
			$copies[ $real ] = $dir . DIRECTORY_SEPARATOR . wp_basename( $to );
		}

		// Each file is written with a name nobody can guess and then renamed: a copy cut off
		// halfway never looks like a complete file.
		foreach ( $copies as $from => $to ) {
			$temporary = $to . '.apg-' . strtolower( wp_generate_password( 12, false ) ) . '.tmp';
			if ( ! copy( $from, $temporary ) || ! rename( $temporary, $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Inside the uploads.
				wp_delete_file( $temporary );
				return __( 'The file could not be copied (no permission or no space).', 'apg-multisite-suite' );
			}
		}

		return $this->leave_group( $id );
	}

	/**
	 * Takes an attachment out of its group and makes it the site's own, all under the lock of
	 * the group: no replication can add it back to its original halfway.
	 *
	 * @param int $id Attachment of the current site.
	 * @return true|string True, or the error.
	 */
	private function leave_group( $id ) {
		$site     = get_current_blog_id();
		$original = get_post_meta( $id, 'apg_multisite_media_original_file', true );
		$root     = is_array( $original ) && $original ? array( (int) key( $original ), (int) current( $original ) ) : array( $site, (int) $id );
		$busy     = __( 'Another request is changing this media item. Try again in a moment.', 'apg-multisite-suite' );
		if ( ! APG_Multisite_Media_Module::lock_group( $root[0], $root[1] ) ) {
			return $busy;
		}
		// The group may have changed its original while this request waited.
		wp_cache_delete( $id, 'post_meta' );
		if ( get_post_meta( $id, 'apg_multisite_media_original_file', true ) !== $original ) {
			APG_Multisite_Media_Module::unlock_group( $root[0], $root[1] );
			return $busy;
		}

		// Out of its group first: a copy leaves the map of its original; an original hands its
		// copies on. Only then is the attachment the site's own.
		$done = true;
		if ( is_array( $original ) && $original ) {
			$done = $this->module->forget_deleted_copy( $id ) && delete_post_meta( $id, 'apg_multisite_media_original_file' );
		} elseif ( get_post_meta( $id, 'apg_multisite_media_replication_info', true ) ) {
			$done = $this->module->promote_successor( $id ) && delete_post_meta( $id, 'apg_multisite_media_replication_info' );
		}
		if ( $done ) {
			update_post_meta( $id, APG_Multisite_Media_Module::STORAGE_META, 'own' );
		}

		// Checked, not assumed: out of every group, the site's own, and its old original no
		// longer counts it among its copies.
		wp_cache_delete( $id, 'post_meta' );
		$done = $done && 'own' === get_post_meta( $id, APG_Multisite_Media_Module::STORAGE_META, true ) && ! get_post_meta( $id, 'apg_multisite_media_original_file', true ) && ! get_post_meta( $id, 'apg_multisite_media_replication_info', true );
		if ( $done && $root[0] !== $site && APG_Multisite_Network::instance()->site_exists( $root[0] ) ) {
			switch_to_blog( $root[0] );
			wp_cache_delete( $root[1], 'post_meta' );
			$map = get_post_meta( $root[1], 'apg_multisite_media_replication_info', true );
			restore_current_blog();
			$done = ! ( is_array( $map ) && isset( $map[ $site ] ) && (int) $map[ $site ] === (int) $id );
		}
		APG_Multisite_Media_Module::unlock_group( $root[0], $root[1] );

		return $done ? true : __( 'The media item could not be updated. Try again in a moment.', 'apg-multisite-suite' );
	}
}
