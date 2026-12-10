<?php
/**
 * Compatibility of the shared media library with WPOptimizing.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * WPOptimizing analyses and cleans the uploads folder site by site, and every site of the network
 * reads the same shared folder. Left alone, each site judges the files by its own media library:
 *
 * - a sub-site walked uploads/sites/, the private folders of every site, and listed them as
 *   «Other files» with «Delete all» (the license key of one shop among them);
 * - a file only one site registers looked orphaned to the others;
 * - the report of the other sites kept listing what one site had just deleted;
 * - an attachment unused on one site was deleted with its copies, used or not on their sites.
 *
 * Everything here goes through the hooks WPOptimizing offers to add-ons, so it does nothing when
 * WPOptimizing is not there.
 */
class APG_Multisite_Media_WPOptimizing {

	/**
	 * Media module.
	 *
	 * @var APG_Multisite_Media_Module
	 */
	private $module;

	/**
	 * Shared uploads folder, normalised and without trailing slash.
	 *
	 * @var string|null
	 */
	private $shared = null;

	/**
	 * Files registered by each site in each folder: site ID => folder => set of paths.
	 *
	 * @var array
	 */
	private $registered = array();

	/**
	 * Constructor.
	 *
	 * @param APG_Multisite_Media_Module $module Media module.
	 */
	public function __construct( APG_Multisite_Media_Module $module ) {
		$this->module = $module;
	}

	/**
	 * Registers the hooks. Also without a license: like the protection of shared files, it only
	 * keeps from breaking what already exists.
	 */
	public function register() {
		add_filter( 'wpoptimizing_media_ignore_dirs', array( $this, 'ignore_dirs' ) );
		add_filter( 'wpoptimizing_can_delete_path', array( $this, 'can_delete_path' ), 10, 4 );
		add_action( 'wpoptimizing_after_delete_paths', array( $this, 'prune_other_reports' ) );
		add_filter( 'wpoptimizing_can_delete_item', array( $this, 'can_delete_item' ), 10, 3 );
	}

	/**
	 * On a sub-site the analysis walks the shared folder, and uploads/sites/ in it holds the own
	 * folders of every site: none of it is the media of the site being analysed. WPOptimizing
	 * already leaves it out on the main site.
	 *
	 * @param string[] $dirs Top-level folders to skip.
	 * @return string[]
	 */
	public function ignore_dirs( $dirs ) {
		$dirs = (array) $dirs;
		if ( ! is_main_site() ) {
			$dirs[] = 'sites';
			$dirs[] = 'blogs.dir';
		}

		return array_values( array_unique( $dirs ) );
	}

	/**
	 * A file of the shared folder may only go when no site of the network registers it: the
	 * report of one site only knew its own media library, and it may be days old.
	 *
	 * @param bool   $allowed Whether it may be deleted.
	 * @param string $rel     Path relative to wp-content.
	 * @param string $type    Kind of path, as the scanner classified it.
	 * @param string $abs     Absolute, normalised path.
	 * @return bool
	 */
	public function can_delete_path( $allowed, $rel, $type, $abs ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature of the filter.
		if ( ! $allowed ) {
			return $allowed;
		}
		$file = $this->shared_relative( (string) $abs );
		if ( null === $file ) {
			return $allowed; // Not in the shared folder: not ours to judge.
		}
		$top = strtolower( (string) strtok( $file, '/' ) );
		// Its own folder, which a sub-site cleans while it does not share media: its own media
		// library already judged it, the other sites still have to.
		$own = ! is_main_site() && 0 === strpos( $file . '/', 'sites/' . get_current_blog_id() . '/' );
		if ( ( 'sites' === $top || 'blogs.dir' === $top ) && ! $own ) {
			// The own folders of the other sites: never from the cleanup of another one.
			return is_main_site() ? $allowed : false;
		}
		if ( is_dir( $abs ) ) {
			// A whole folder of the shared library is the main site's call, as on any network; a
			// folder of its own, the sub-site's, while no other site uses a file in it.
			return is_main_site() || ( $own && ! $this->used_under( $file ) ) ? $allowed : false;
		}
		if ( function_exists( 'wpoptimizing_load_engine' ) ) {
			wpoptimizing_load_engine();
		}
		$sites = APG_Multisite_Network::instance()->get_site_ids();
		$size  = false;
		foreach ( $sites as $site_id ) {
			$state = $this->is_registered( $site_id, $file );
			if ( true === $state ) {
				return false;
			}
			$size = $size || 'size' === $state;
		}
		// A -WxH size that no site lists in its metadata (the «Unregistered sizes» of the
		// WPOptimizing media audit) used to count as registered because its original is, so it
		// could never be deleted from any site (artprojectgroup.es, 04/12/2026). It is kept now
		// only while the content of some site still names it.
		if ( $size ) {
			foreach ( $sites as $site_id ) {
				if ( $this->named_in_content( $site_id, $file ) ) {
					return false;
				}
			}
		}

		return $allowed;
	}

	/**
	 * The files deleted by one site are gone for all of them: they leave the media report of the
	 * other sites too, or those kept offering to delete files that no longer exist.
	 *
	 * @param string[] $paths Entries in "type::path" format, path relative to wp-content.
	 */
	public function prune_other_reports( $paths ) {
		$files = array();
		foreach ( (array) $paths as $entry ) {
			$parts = explode( '::', (string) $entry, 2 );
			if ( 2 !== count( $parts ) || 'media' !== $parts[0] ) {
				continue;
			}
			$file = $this->shared_relative( wp_normalize_path( trailingslashit( WP_CONTENT_DIR ) . ltrim( $parts[1], '/' ) ) );
			if ( null !== $file && '' !== $file ) {
				$files[] = $file;
			}
		}
		if ( ! $files || ! function_exists( 'wpoptimizing_blog_data_dir' ) ) {
			return;
		}
		if ( function_exists( 'wpoptimizing_load_engine' ) ) {
			wpoptimizing_load_engine();
		}
		if ( ! class_exists( 'WPOPT_Media_Analyzer' ) ) {
			return;
		}

		$current = get_current_blog_id();
		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			if ( $site_id === $current ) {
				continue; // WPOptimizing prunes the report of its own site.
			}
			switch_to_blog( $site_id );
			$this->prune_report( $site_id, $files );
			restore_current_blog();
		}
	}

	/**
	 * Vetoes deleting an attachment whose copy is in use on another site: deleting it also
	 * deletes the copies, and WPOptimizing only checked the use on the site that asked.
	 *
	 * @param bool   $allowed Whether it may be deleted.
	 * @param string $type    Kind of item.
	 * @param string $value   Attachment ID, for an attachment.
	 * @return bool
	 */
	public function can_delete_item( $allowed, $type, $value ) {
		if ( ! $allowed || 'attachment' !== $type ) {
			return $allowed;
		}
		$current = get_current_blog_id();
		$group   = $this->module->get_group( $current, (int) $value );
		unset( $group[ $current ] );
		if ( ! $group ) {
			return $allowed;
		}
		if ( function_exists( 'wpoptimizing_load_engine' ) ) {
			wpoptimizing_load_engine();
		}
		if ( ! class_exists( 'WPOPT_Media_Analyzer' ) ) {
			return false; // The use on the other sites cannot be checked.
		}
		foreach ( $group as $site_id => $copy_id ) {
			switch_to_blog( (int) $site_id );
			$file = (string) get_post_meta( (int) $copy_id, '_wp_attached_file', true );
			$used = ( new WPOPT_Media_Analyzer() )->referenced_now( array( (int) $copy_id => $file ) );
			restore_current_blog();
			if ( null === $used || isset( $used[ (int) $copy_id ] ) ) {
				return false; // In use there, or the check could not finish.
			}
		}

		return $allowed;
	}

	/**
	 * Whether a site other than the current one uses a file inside a folder of the shared library.
	 *
	 * @param string $folder Folder relative to the shared one.
	 * @return bool
	 */
	private function used_under( $folder ) {
		global $wpdb;

		$like    = $wpdb->esc_like( trim( $folder, '/' ) . '/' ) . '%';
		$current = get_current_blog_id();
		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			if ( $site_id === $current ) {
				continue;
			}
			switch_to_blog( $site_id );
			$used = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s LIMIT 1", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core table of the site; fresh on purpose.
			restore_current_blog();
			if ( $used ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Path of a file relative to the shared folder.
	 *
	 * @param string $abs Absolute path.
	 * @return string|null Null when it is not inside the shared folder.
	 */
	private function shared_relative( $abs ) {
		if ( null === $this->shared ) {
			$folders      = $this->module->get_folders( get_main_site_id() );
			$this->shared = untrailingslashit( wp_normalize_path( (string) $folders['shared'] ) );
		}
		$abs = wp_normalize_path( $abs );
		if ( '' === $this->shared || 0 !== strpos( $abs, $this->shared . '/' ) ) {
			return null;
		}

		return substr( $abs, strlen( $this->shared ) + 1 );
	}

	/**
	 * Whether a site registers a file of the shared folder: as the file of an attachment, one of
	 * its sizes, its original before scaling or editing, or a retina or next-gen copy of any of
	 * them.
	 *
	 * A -WxH size of a registered original that the metadata does not list is not registered:
	 * it answers 'size', and the caller decides by the content.
	 *
	 * @param int    $site_id Site.
	 * @param string $file    Path relative to the shared folder.
	 * @return bool|string True, false or 'size'.
	 */
	private function is_registered( $site_id, $file ) {
		$dir = dirname( $file );
		$dir = '.' === $dir ? '' : $dir;
		if ( ! isset( $this->registered[ $site_id ][ $dir ] ) ) {
			$this->registered[ $site_id ][ $dir ] = $this->registered_in( $site_id, $dir );
		}
		$set = $this->registered[ $site_id ][ $dir ];
		foreach ( self::copy_sources( $file ) as $source ) {
			if ( isset( $set[ $source ] ) ) {
				return true;
			}
		}
		if ( class_exists( 'WPOPT_Media_Analyzer' ) && WPOPT_Media_Analyzer::is_registered_derivative( $file, $set ) ) {
			return 'size';
		}

		return false;
	}

	/**
	 * The file and what it is a retina or next-gen copy of, without taking off a -WxH size.
	 *
	 * @param string $file Path.
	 * @return string[]
	 */
	private static function copy_sources( $file ) {
		$forms = array( $file );
		$name  = (string) $file;
		for ( $i = 0; $i < 4; $i++ ) {
			$next = preg_replace( array( '/^(.+\.(?:jpe?g|png|gif|bmp|tiff?))\.(?:webp|avif)$/i', '/@[0-9]+(?:[._][0-9]+)?x(\.[a-z0-9]+)$/i' ), '$1', $name );
			if ( ! is_string( $next ) || $next === $name ) {
				break;
			}
			$forms[] = $next;
			$name    = $next;
		}

		return $forms;
	}

	/**
	 * Whether the content of a site names a file of the shared folder: posts, their meta or the
	 * options (widgets, theme settings).
	 *
	 * WPOptimizing's own options and the transients are left out: the media audit keeps the very
	 * list of files it offers to delete in wpoptimizing_media_audit, so every file of that list
	 * read as "named" and was always kept (artprojectgroup.es, 04/12/2026).
	 *
	 * @param int    $site_id Site.
	 * @param string $file    Path relative to the shared folder.
	 * @return bool
	 */
	private function named_in_content( $site_id, $file ) {
		global $wpdb;

		$like = '%' . $wpdb->esc_like( $file ) . '%';
		switch_to_blog( (int) $site_id );
		$found = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_content LIKE %s LIMIT 1", $like ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core table of the site; fresh on purpose.
			|| (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key NOT IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) AND meta_value LIKE %s LIMIT 1", $like ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core table of the site; fresh on purpose.
			|| (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_value LIKE %s LIMIT 1", $wpdb->esc_like( 'wpoptimizing_' ) . '%', $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%', $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core table of the site; fresh on purpose.
		restore_current_blog();

		return $found;
	}

	/**
	 * Files a site registers in one folder of the shared library.
	 *
	 * Only the attachments of that folder are read, once per folder and request: a cleanup
	 * deletes hundreds of files of a few folders in one go.
	 *
	 * @param int    $site_id Site.
	 * @param string $dir     Folder relative to the shared one, '' for its root.
	 * @return array<string,true>
	 */
	private function registered_in( $site_id, $dir ) {
		global $wpdb;

		switch_to_blog( (int) $site_id );
		$table = $wpdb->postmeta;
		$own   = $this->own_storage_ids();
		if ( '' === $dir ) {
			$ids = $wpdb->get_col( "SELECT post_id FROM {$table} WHERE meta_key = '_wp_attached_file' AND meta_value NOT LIKE '%/%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table of the site; fresh on purpose.
		} else {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s", $wpdb->esc_like( $dir . '/' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table of the site; fresh on purpose.
		}
		$ids   = array_diff( array_map( 'intval', (array) $ids ), $own );
		$files = array();
		$metas = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$holders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$table} WHERE post_id IN ( {$holders} ) AND meta_key IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' )", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Core table of the site; placeholders built above.
			foreach ( (array) $rows as $row ) {
				$id = (int) $row->post_id;
				if ( '_wp_attached_file' === $row->meta_key ) {
					$files[] = (string) $row->meta_value;
					continue;
				}
				$value = maybe_unserialize( $row->meta_value );
				if ( ! is_array( $value ) ) {
					continue;
				}
				if ( '_wp_attachment_backup_sizes' === $row->meta_key ) {
					$metas[ $id ]['backup_sizes'] = $value;
				} else {
					$metas[ $id ] = array_merge( $value, isset( $metas[ $id ] ) ? $metas[ $id ] : array() );
				}
			}
		}
		restore_current_blog();

		if ( class_exists( 'WPOPT_Media_Analyzer' ) ) {
			return WPOPT_Media_Analyzer::build_registered_set( $files, array_values( $metas ) );
		}
		// Without the analyser there is no deletion either; still, the plain set.
		$set = array();
		foreach ( $files as $file ) {
			$set[ ltrim( wp_normalize_path( $file ), '/' ) ] = true;
		}

		return $set;
	}

	/**
	 * Attachments of the current site whose files are in its own folder (uploads/sites/X), not
	 * in the shared one: their paths name a different file.
	 *
	 * @return int[]
	 */
	private function own_storage_ids() {
		global $wpdb;

		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'own'", APG_Multisite_Media_Module::STORAGE_META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own meta; fresh on purpose.
	}

	/**
	 * Removes deleted files from the media report of the current (switched) site: the transient
	 * and the copy on disk WPOptimizing keeps so the report survives a cache flush.
	 *
	 * @param int      $site_id Site.
	 * @param string[] $files   Paths relative to the shared folder.
	 */
	private function prune_report( $site_id, array $files ) {
		$path   = trailingslashit( wpoptimizing_blog_data_dir( $site_id ) ) . 'wp-media-report.json';
		$report = get_transient( 'wpoptimizing_media_report' );
		if ( ! is_array( $report ) && is_readable( $path ) ) {
			$report = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of WPOptimizing.
		}
		if ( ! is_array( $report ) ) {
			return;
		}
		$pruned = WPOPT_Media_Analyzer::prune_files_from_report( $report, $files );
		if ( $pruned === $report ) {
			return;
		}
		set_transient( 'wpoptimizing_media_report', $pruned, DAY_IN_SECONDS );
		if ( file_exists( $path ) ) {
			$temp = $path . '.' . wp_generate_password( 6, false ) . '.tmp';
			if ( false !== file_put_contents( $temp, wp_json_encode( $pruned ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Same file WPOptimizing writes.
				rename( $temp, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic swap, as WPOptimizing does.
			}
		}
		if ( function_exists( 'wpoptimizing_store_media_stats' ) ) {
			wpoptimizing_store_media_stats( $pruned );
		}
	}
}
