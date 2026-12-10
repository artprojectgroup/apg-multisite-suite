<?php
/**
 * Jobs of the site cloner: stored on the server, advanced by the browser while it is open and by
 * WP-Cron when it is not, one request at a time, and able to undo an overwrite.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Storage, locking, background running and backups of the clone and search and replace jobs.
 */
final class APG_Multisite_Clone_Jobs {

	/**
	 * Network option prefix of every job.
	 */
	const OPTION_PREFIX = 'apg_multisite_trabajo_';

	/**
	 * Network option with the summary of every job, newest first.
	 */
	const INDEX = 'apg_multisite_trabajos';

	/**
	 * Event that advances a job in the background.
	 */
	const CRON_HOOK = 'apg_multisite_avanza_trabajo';

	/**
	 * Hourly event that removes old backups and finished jobs, and schedules again the running
	 * jobs whose worker died.
	 */
	const PURGE_HOOK = 'apg_multisite_limpia_trabajos';

	/**
	 * Days the backup of an overwritten site is kept.
	 */
	const KEEP_DAYS = 7;

	/**
	 * Jobs listed in the index at most.
	 */
	const INDEX_LIMIT = 50;

	/**
	 * Folder, inside the uploads of the network, of the backups of overwritten files.
	 */
	const FILES_FOLDER = 'apg-multisite-copias';

	/**
	 * Returns a job.
	 *
	 * @param string $id Job ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id ) {
			return null;
		}

		wp_cache_delete( get_current_network_id() . ':' . self::OPTION_PREFIX . $id, 'site-options' );
		$job = get_site_option( self::OPTION_PREFIX . $id );

		return is_array( $job ) ? $job : null;
	}

	/**
	 * Saves a job and its summary.
	 *
	 * @param array $job Job.
	 * @return bool Whether the job is stored as given (read back).
	 */
	public static function save( array $job ) {
		$job['updated'] = time();
		update_site_option( self::OPTION_PREFIX . $job['id'], $job );
		wp_cache_delete( get_current_network_id() . ':' . self::OPTION_PREFIX . $job['id'], 'site-options' );
		$stored = get_site_option( self::OPTION_PREFIX . $job['id'] );
		$saved  = is_array( $stored ) && $stored == $job; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same array as stored.

		// The index is read and written under a lock: two jobs saved at once keep both entries.
		if ( ! self::get_lock( self::INDEX, 10 ) ) {
			// The job itself is saved; its line of the list waits for the next save, rather than
			// overwriting the list another request is writing.
			return $saved;
		}

		$index = self::index();
		unset( $index[ $job['id'] ] );
		$index = array(
			$job['id'] => array(
				'id'      => $job['id'],
				'type'    => $job['type'],
				'mode'    => isset( $job['mode'] ) ? $job['mode'] : '',
				'source'  => isset( $job['source'] ) ? (int) $job['source'] : 0,
				'target'  => isset( $job['target'] ) ? (int) $job['target'] : ( isset( $job['site'] ) ? (int) $job['site'] : 0 ),
				'status'  => $job['status'],
				'created' => isset( $job['created'] ) ? (int) $job['created'] : time(),
				'updated' => $job['updated'],
				'done'    => isset( $job['units'] ) && $job['units'] ? (int) round( 100 * ( 1 - $job['remaining'] / $job['units'] ) ) : 0,
				'backup'  => self::has_backup( $job ),
				'message' => isset( $job['message'] ) ? (string) $job['message'] : '',
			),
		) + $index;

		// Only finished jobs without a backup leave the list when it grows: one that can still be
		// resumed or undone is never hidden.
		$kept = 0;
		foreach ( $index as $key => $summary ) {
			if ( ++$kept > self::INDEX_LIMIT && ! $summary['backup'] && ! in_array( $summary['status'], array( 'running', 'paused' ), true ) ) {
				unset( $index[ $key ] );
			}
		}
		update_site_option( self::INDEX, $index );

		self::release_lock( self::INDEX );

		return $saved;
	}

	/**
	 * IDs of every stored job, read from the database: the cleanup does not depend on the index.
	 *
	 * @return string[]
	 */
	public static function stored_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The jobs are network options with a common prefix.
		$keys = (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ) );

		return array_map(
			function ( $key ) {
				return substr( $key, strlen( self::OPTION_PREFIX ) );
			},
			$keys
		);
	}

	/**
	 * Summaries of the jobs, newest first.
	 *
	 * @return array[]
	 */
	public static function index() {
		wp_cache_delete( get_current_network_id() . ':' . self::INDEX, 'site-options' );
		$index = get_site_option( self::INDEX, array() );
		if ( ! is_array( $index ) || ! $index ) {
			return array();
		}

		// A summary whose job is no longer stored (forgotten while the list was being written by
		// another request) would only answer "That job does not exist": it is left out, and the
		// next save() or purge() writes the list without it.
		return array_intersect_key( $index, array_flip( self::stored_ids() ) );
	}

	/**
	 * Job that is working on a site (running or paused), read from the stored jobs.
	 *
	 * @param int    $site_id Site.
	 * @param string $except  Job to leave out.
	 * @return string Job ID, or ''.
	 */
	public static function busy_on( $site_id, $except = '' ) {
		foreach ( self::stored_ids() as $id ) {
			if ( $id === $except ) {
				continue;
			}
			$job = self::get( $id );
			if ( $job && in_array( $job['status'], array( 'running', 'paused' ), true ) && (int) $job['target'] === (int) $site_id ) {
				return $id;
			}
		}
		return '';
	}

	/**
	 * Deletes a job and its summary. Its backups must be dropped first.
	 *
	 * @param string $id Job ID.
	 */
	public static function forget( $id ) {
		$job = self::get( $id );
		if ( $job && ! empty( $job['op'] ) ) {
			delete_site_option( 'apg_multisite_op_' . $job['op'] );
		}
		delete_site_option( self::OPTION_PREFIX . $id );

		if ( ! self::get_lock( self::INDEX, 10 ) ) {
			return;
		}
		$index = self::index();
		unset( $index[ $id ] );
		update_site_option( self::INDEX, $index );
		self::release_lock( self::INDEX );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	public static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking the schema.
	}

	/**
	 * Takes a named lock of the database. The database releases it if the request dies.
	 *
	 * @param string $name Lock name, without the prefix of the network.
	 * @param int    $wait Seconds to wait for it.
	 * @return bool Whether this request has it.
	 */
	public static function get_lock( $name, $wait = 0 ) {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $wpdb->base_prefix . $name, (int) $wait ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
	}

	/**
	 * Releases a named lock of the database.
	 *
	 * @param string $name Lock name, without the prefix of the network.
	 */
	public static function release_lock( $name ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $wpdb->base_prefix . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
	}

	/**
	 * Takes the lock of a job: only one request works on it at a time, a browser tab or a cron
	 * run. The database releases it if the request dies.
	 *
	 * @param string $id   Job ID.
	 * @param int    $wait Seconds to wait for it.
	 * @return bool Whether this request has it.
	 */
	public static function lock( $id, $wait = 0 ) {
		if ( ! self::get_lock( self::OPTION_PREFIX . $id, $wait ) ) {
			return false;
		}
		// And the lock of the site it changes, always in this order: an undo, a cancel or a retry
		// of another job never touches a site while a job works on it.
		$site = self::site_of( $id );
		if ( $site && ! self::get_lock( 'apg_multisite_destino_' . $site, $wait ) ) {
			self::release_lock( self::OPTION_PREFIX . $id );
			return false;
		}
		// Between the batches of another job on the same site its lock is free, but the site is
		// still its own: nothing else touches it until that job ends.
		if ( $site && '' !== self::busy_on( $site, $id ) ) {
			self::unlock( $id );
			return false;
		}

		return true;
	}

	/**
	 * Releases the lock of a job and of its site.
	 *
	 * @param string $id Job ID.
	 */
	public static function unlock( $id ) {
		$site = self::site_of( $id );
		if ( $site ) {
			self::release_lock( 'apg_multisite_destino_' . $site );
		}
		self::release_lock( self::OPTION_PREFIX . $id );
	}

	/**
	 * Site a job changes: the target of a clone, the site of a search and replace.
	 *
	 * @param string $id Job ID.
	 * @return int
	 */
	private static function site_of( $id ) {
		$job = self::get( $id );
		if ( ! $job ) {
			return 0;
		}

		return ! empty( $job['target'] ) ? (int) $job['target'] : ( ! empty( $job['site'] ) ? (int) $job['site'] : 0 );
	}

	/**
	 * Schedules the next background run of a job, on the main site.
	 *
	 * @param string $id Job ID.
	 */
	public static function schedule( $id ) {
		$switched = ! is_main_site();
		if ( $switched ) {
			switch_to_blog( get_main_site_id() );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time() + 10, self::CRON_HOOK, array( $id ) );
		}
		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * What a finished job leaves noted to know later whether undoing it is still safe: the sites
	 * of the network when it ended, if it changed any table of the network.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	public static function note_end( array $job ) {
		global $wpdb;

		$job['sites_at_end'] = null;
		$global              = array( $wpdb->blogs, $wpdb->site, $wpdb->sitemeta, $wpdb->blogmeta, $wpdb->users, $wpdb->usermeta, $wpdb->signups, $wpdb->registration_log );
		if ( is_multisite() && array_intersect( array_keys( (array) ( isset( $job['backups'] ) ? $job['backups'] : array() ) ), array_filter( $global ) ) ) {
			$job['sites_at_end'] = self::site_ids();
		}

		return $job;
	}

	/**
	 * Why a finished job can no longer be undone without harm, or '' when it can. Its backups are
	 * whole tables, put back as they were: with sites created or deleted since, the table of the
	 * sites would bring back the deleted ones and forget the new ones; with its site deleted, its
	 * tables would come back without a site.
	 *
	 * @param array $job Job.
	 * @return string
	 */
	public static function changed_since( array $job ) {
		if ( isset( $job['sites_at_end'] ) && is_array( $job['sites_at_end'] ) && self::site_ids() !== $job['sites_at_end'] ) {
			return 'sites';
		}
		if ( is_multisite() && ! empty( $job['target'] ) && 'done' === ( isset( $job['status'] ) ? $job['status'] : '' ) && ! get_site( (int) $job['target'] ) ) {
			return 'site';
		}

		return '';
	}

	/**
	 * IDs of the sites of the network, in order.
	 *
	 * @return int[]
	 */
	private static function site_ids() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read as it is now.
		return array_map( 'intval', $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs} ORDER BY blog_id" ) );
	}

	/**
	 * Whether a job left a backup that can be restored.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	public static function has_backup( array $job ) {
		return ! empty( $job['backups'] ) || ! empty( $job['config_backup'] ) || ! empty( $job['created_tables'] ) || ! empty( $job['backup_translations'] ) || '' !== self::files_backup_of( $job ) || ( 'over' === ( isset( $job['mode'] ) ? $job['mode'] : '' ) && ( ! empty( $job['media_maps'] ) || isset( $job['relationships_before'] ) ) );
	}

	/**
	 * Folder of the backup of the overwritten files of a job.
	 *
	 * @param string $id Job ID.
	 * @return string
	 */
	public static function files_folder( $id ) {
		// A single website (the copy of its staging) has no other site to switch to.
		$switched = is_multisite() && ! is_main_site();
		if ( $switched ) {
			switch_to_blog( get_main_site_id() );
		}
		$uploads = wp_upload_dir( null, false );
		if ( $switched ) {
			restore_current_blog();
		}

		return trailingslashit( $uploads['basedir'] ) . self::FILES_FOLDER . '/' . sanitize_key( $id );
	}

	/**
	 * Undoes an overwrite: the tables, the links of the translations and the files go back to
	 * what they were before the job, and the members it added leave the site. Only what is really put
	 * back is forgotten: if something fails, its backup stays in the job (and restore_failed is
	 * set), so it can be tried again.
	 *
	 * @param array $job Job.
	 * @return array The job, without the backups that were put back.
	 */
	public static function restore( array $job ) {
		global $wpdb;

		$failed = false;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names built by the job from the prefixes.
		foreach ( (array) ( isset( $job['backups'] ) ? $job['backups'] : array() ) as $target => $old ) {
			if ( ! self::table_exists( $old ) ) {
				// Noted as on its way back by a restore that died after the rename: it is back.
				if ( ! empty( $job['restoring'][ $target ] ) && self::table_exists( $target ) ) {
					unset( $job['backups'][ $target ], $job['restoring'][ $target ] );
					self::save( $job );
					continue;
				}
				$failed = true;
				continue;
			}
			// Noted before the rename, so a restore that dies right after it is recognised. Without
			// that note nothing is renamed.
			$job['restoring'][ $target ] = true;
			if ( ! self::save( $job ) ) {
				unset( $job['restoring'][ $target ] );
				$failed = true;
				continue;
			}
			$aside = $wpdb->base_prefix . 'apgtmp_' . $job['id'] . '_r';
			$wpdb->query( "DROP TABLE IF EXISTS `{$aside}`" );
			if ( self::table_exists( $target ) ) {
				// One RENAME of both: the target is never left without its table.
				$ok = false !== $wpdb->query( "RENAME TABLE `{$target}` TO `{$aside}`, `{$old}` TO `{$target}`" );
				if ( $ok ) {
					$wpdb->query( "DROP TABLE IF EXISTS `{$aside}`" );
				}
			} else {
				$ok = false !== $wpdb->query( "RENAME TABLE `{$old}` TO `{$target}`" );
			}
			unset( $job['restoring'][ $target ] );
			if ( $ok ) {
				unset( $job['backups'][ $target ] );
			} else {
				$failed = true;
			}
			// Saved at once: a request that dies now knows this table is already back.
			self::save( $job );
		}
		foreach ( (array) ( isset( $job['created_tables'] ) ? $job['created_tables'] : array() ) as $key => $table ) {
			if ( false !== $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ) ) {
				unset( $job['created_tables'][ $key ] );
			} else {
				$failed = true;
			}
		}
		if ( ! empty( $job['backup_translations'] ) && ! empty( $job['restoring_translations'] ) && ! self::table_exists( $job['backup_translations'] ) ) {
			// A restore that died after putting the links back and dropping their copy.
			$job['backup_translations'] = '';
			unset( $job['restoring_translations'] );
			self::save( $job );
		}
		if ( ! empty( $job['backup_translations'] ) ) {
			$table                         = APG_Multisite_Translations::table();
			$backup                        = $job['backup_translations'];
			$job['restoring_translations'] = true;
			$noted                         = self::save( $job );
			$wpdb->query( 'START TRANSACTION' );
			$ok = $noted && false !== $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE blog_id = %d", (int) $job['target'] ) )
				&& false !== $wpdb->query( "DELETE t FROM `{$table}` t INNER JOIN `{$backup}` b ON ( b.id = t.id )" )
				&& false !== $wpdb->query( "INSERT INTO `{$table}` SELECT * FROM `{$backup}`" );
			if ( $ok && false !== $wpdb->query( 'COMMIT' ) ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$backup}`" );
				$job['backup_translations'] = '';
				unset( $job['restoring_translations'] );
				self::save( $job );
				APG_Multisite_Translations::flush();
			} else {
				$wpdb->query( 'ROLLBACK' );
				unset( $job['restoring_translations'] );
				$failed = true;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		// What the job changed on other sites: the copies the originals learnt about, if they still
		// point to the copies of this job, and the relationships it gave the target.
		foreach ( isset( $job['media_maps'] ) ? (array) $job['media_maps'] : array() as $key => $map ) {
			list( $origin_blog, $origin_id, $copy_id, $before ) = $map;
			if ( ! APG_Multisite_Network::instance()->site_exists( (int) $origin_blog ) ) {
				unset( $job['media_maps'][ $key ] );
				continue;
			}
			if ( ! APG_Multisite_Media_Module::lock_group( (int) $origin_blog, (int) $origin_id ) ) {
				$failed = true;
				continue;
			}
			switch_to_blog( (int) $origin_blog );
			$info = get_post_meta( (int) $origin_id, 'apg_multisite_media_replication_info', true );
			$info = is_array( $info ) ? $info : array();
			// A copy 0: the job made the original forget the target (it got its own files).
			$still = 0 === (int) $copy_id ? ! isset( $info[ (int) $job['target'] ] ) : isset( $info[ (int) $job['target'] ] ) && (int) $info[ (int) $job['target'] ] === (int) $copy_id;
			if ( $still ) {
				if ( $before ) {
					$info[ (int) $job['target'] ] = (int) $before;
				} else {
					unset( $info[ (int) $job['target'] ] );
				}
				$info ? update_post_meta( (int) $origin_id, 'apg_multisite_media_replication_info', $info ) : delete_post_meta( (int) $origin_id, 'apg_multisite_media_replication_info' );
			}
			// Only forgotten once the original really says so.
			wp_cache_delete( (int) $origin_id, 'post_meta' );
			$now = get_post_meta( (int) $origin_id, 'apg_multisite_media_replication_info', true );
			$set = is_array( $now ) && isset( $now[ (int) $job['target'] ] ) ? (int) $now[ (int) $job['target'] ] : 0;
			restore_current_blog();
			APG_Multisite_Media_Module::unlock_group( (int) $origin_blog, (int) $origin_id );
			if ( $set === (int) $copy_id && (int) $before !== (int) $copy_id ) {
				$failed = true;
				continue;
			}
			unset( $job['media_maps'][ $key ] );
		}
		// The members the job added to the site leave it, as they were not there before. They
		// joined it without the synchronisation of the Users module, and they leave it the same
		// way: a synchronised removal would take them out of the source site and its relatives too.
		$users    = APG_Multisite::instance()->get_module( 'users' );
		$priority = $users ? has_action( 'remove_user_from_blog', array( $users, 'on_user_removed' ) ) : false;
		if ( false !== $priority ) {
			remove_action( 'remove_user_from_blog', array( $users, 'on_user_removed' ), $priority );
		}
		foreach ( isset( $job['added_members'] ) ? (array) $job['added_members'] : array() as $key => $user_id ) {
			if ( ! get_site( (int) $job['target'] ) || ! is_user_member_of_blog( (int) $user_id, (int) $job['target'] ) || true === remove_user_from_blog( (int) $user_id, (int) $job['target'] ) ) {
				unset( $job['added_members'][ $key ] );
			} else {
				$failed = true;
			}
		}
		if ( false !== $priority ) {
			add_action( 'remove_user_from_blog', array( $users, 'on_user_removed' ), $priority, 2 );
		}

		// The test copy mark and the visibility the site had before the job.
		if ( isset( $job['staging_before'] ) ) {
			$back = $job['staging_before'] || APG_Multisite_Site_Cloner_Module::set_staging( (int) $job['target'], false );
			if ( isset( $job['public_before'] ) && get_site( (int) $job['target'] ) ) {
				update_blog_status( (int) $job['target'], 'public', (int) $job['public_before'] );
				$back = $back && (int) get_site( (int) $job['target'] )->public === (int) $job['public_before'];
			}
			// Kept while it is not back, so undoing again finishes it.
			if ( $back ) {
				unset( $job['staging_before'], $job['public_before'] );
			} else {
				$failed = true;
			}
		}
		if ( isset( $job['relationships_before'] ) && is_array( $job['relationships_before'] ) ) {
			if ( self::restore_relationships( (int) $job['target'], $job['relationships_before'] ) ) {
				unset( $job['relationships_before'] );
			} else {
				$failed = true;
			}
		}

		// The wp-config.php a change of address of the main site rewrote.
		if ( ! empty( $job['config_backup'] ) && ! empty( $job['config'] ) ) {
			if ( file_exists( $job['config_backup'] ) && self::put_config_back( $job['config_backup'], $job['config'] ) ) {
				wp_delete_file( $job['config_backup'] );
				$job['config_backup'] = '';
			} elseif ( file_exists( $job['config_backup'] ) ) {
				$failed = true;
			} else {
				$job['config_backup'] = '';
			}
		}

		if ( '' !== self::files_backup_of( $job ) ) {
			if ( self::restore_files( $job ) ) {
				$job['files_backup'] = '';
			} else {
				$failed = true;
			}
		}

		wp_cache_flush();

		$job['restore_failed'] = $failed;

		return $job;
	}

	/**
	 * Gives a site back the relationships it had before a job: its own row of every module, and
	 * its place in the rows of the other sites.
	 *
	 * @param int   $site_id Site.
	 * @param array $before  Relationships before the job.
	 * @return bool Whether they were saved.
	 */
	private static function restore_relationships( $site_id, array $before ) {
		$maps = get_site_option( APG_Multisite_Network::OPTION, array() );
		$maps = is_array( $maps ) ? $maps : array();
		$key  = 'site_' . (int) $site_id;
		foreach ( $maps as $module => $map ) {
			$map  = is_array( $map ) ? $map : array();
			$past = isset( $before[ $module ] ) && is_array( $before[ $module ] ) ? $before[ $module ] : array();
			if ( isset( $past[ $key ] ) ) {
				$map[ $key ] = $past[ $key ];
			} else {
				unset( $map[ $key ] );
			}
			foreach ( $map as $row => $linked ) {
				if ( $row === $key ) {
					continue;
				}
				$had         = isset( $past[ $row ] ) && in_array( (int) $site_id, array_map( 'intval', (array) $past[ $row ] ), true );
				$map[ $row ] = array_values( array_diff( array_map( 'intval', (array) $linked ), array( (int) $site_id ) ) );
				if ( $had ) {
					$map[ $row ][] = (int) $site_id;
					// Unchanged since: exactly as it was, in its order.
					$now  = $map[ $row ];
					$then = array_map( 'intval', (array) $past[ $row ] );
					sort( $now );
					sort( $then );
					if ( $now === $then ) {
						$map[ $row ] = $past[ $row ];
					}
				}
				// A row the job added with nothing left in it goes too.
				if ( empty( $map[ $row ] ) && ! isset( $past[ $row ] ) ) {
					unset( $map[ $row ] );
				}
			}
			if ( empty( $map ) && ! isset( $before[ $module ] ) ) {
				unset( $maps[ $module ] );
			} else {
				$maps[ $module ] = $map;
			}
		}
		update_site_option( APG_Multisite_Network::OPTION, $maps );
		wp_cache_delete( get_current_network_id() . ':' . APG_Multisite_Network::OPTION, 'site-options' );
		$saved = get_site_option( APG_Multisite_Network::OPTION, array() );
		APG_Multisite_Network::instance()->initialize();

		return $saved == $maps; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same arrays, whatever their key order.
	}

	/**
	 * Puts the overwritten files back and removes the ones the job added.
	 *
	 * @param array $job Job.
	 * @return bool Whether every file is back (the backup folder is then removed).
	 */
	private static function restore_files( array $job ) {
		$folder = untrailingslashit( (string) self::files_backup_of( $job ) );
		$target = untrailingslashit( (string) $job['target_uploads']['basedir'] );
		$root   = realpath( $target );
		$ok     = false !== $root;

		// Every path is checked once links are resolved: nothing is deleted or written outside
		// the uploads of the target.
		$inside = function ( $path ) use ( $root ) {
			$real = realpath( dirname( $path ) );
			return false !== $real && ( $real === $root || 0 === strpos( $real, $root . DIRECTORY_SEPARATOR ) ) && ! is_link( $path );
		};

		$manifest = $folder . '/nuevos.txt';
		// A list that is there but cannot be read: the new files cannot be told apart.
		if ( file_exists( $manifest ) && ! is_readable( $manifest ) ) {
			$ok = false;
		}
		if ( $ok && is_readable( $manifest ) ) {
			foreach ( (array) file( $manifest, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $relative ) {
				$path = $target . '/' . ltrim( $relative, '/' );
				// A file with a saved original gets the original back below, never deleted.
				if ( false !== strpos( $relative, '..' ) || ! file_exists( $path ) || file_exists( $folder . '/archivos/' . ltrim( $relative, '/' ) ) ) {
					continue;
				}
				if ( ! $inside( $path ) ) {
					$ok = false;
					continue;
				}
				wp_delete_file( $path );
				if ( file_exists( $path ) ) {
					$ok = false;
				}
			}
		}

		$saved = $folder . '/archivos';
		if ( $ok && is_dir( $saved ) ) {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $saved, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() && ! $file->isLink() ) {
					$destination = $target . substr( $file->getPathname(), strlen( $saved ) );
					if ( ! wp_mkdir_p( dirname( $destination ) ) || ! $inside( $destination ) || ! rename( $file->getPathname(), $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Moving files back inside the uploads.
						$ok = false;
					}
				}
			}
		}

		if ( $ok ) {
			self::delete_folder( $folder );
		}

		return $ok;
	}

	/**
	 * Folder of the files a job replaced. Its name is fixed by the job, so it is found even when
	 * the request that made it died before saving the job.
	 *
	 * @param array $job Job.
	 * @return string '' when there is none.
	 */
	public static function files_backup_of( array $job ) {
		if ( ! empty( $job['files_backup'] ) ) {
			return (string) $job['files_backup'];
		}
		$folder = isset( $job['id'] ) ? self::files_folder( $job['id'] ) : '';

		return '' !== $folder && is_dir( $folder ) ? $folder : '';
	}

	/**
	 * Drops the backups of a job.
	 *
	 * @param array $job Job.
	 * @return array The job, without backups.
	 */
	public static function drop_backup( array $job ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Backup tables of the job.
		foreach ( (array) ( isset( $job['backups'] ) ? $job['backups'] : array() ) as $old ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$old}`" );
		}
		if ( ! empty( $job['backup_translations'] ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$job['backup_translations']}`" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		$folder = self::files_backup_of( $job );
		if ( '' !== $folder ) {
			self::delete_folder( untrailingslashit( $folder ) );
		}
		if ( ! empty( $job['config_backup'] ) && file_exists( $job['config_backup'] ) ) {
			wp_delete_file( $job['config_backup'] );
		}

		$job['config_backup']       = '';
		$job['backups']             = array();
		$job['created_tables']      = array();
		$job['backup_translations'] = '';
		$job['files_backup']        = '';

		return $job;
	}

	/**
	 * Puts wp-config.php back from the copy a change of address kept: among the backups, behind
	 * the line that stops it from running, or, made by an earlier version, as it was.
	 *
	 * @param string $copy Copy.
	 * @param string $file wp-config.php.
	 * @return bool
	 */
	private static function put_config_back( $copy, $file ) {
		$content = is_readable( $copy ) ? file_get_contents( $copy ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Copy among the backups.
		if ( false === $content ) {
			return false;
		}
		if ( 0 === strpos( $content, APG_Multisite_Backup_Engine::HEADER ) ) {
			$content = substr( $content, strlen( APG_Multisite_Backup_Engine::HEADER ) );
		}
		return false !== file_put_contents( $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- wp-config.php put back.
	}

	/**
	 * Removes a folder of backups with everything in it.
	 *
	 * @param string $folder Folder, inside the backups folder.
	 */
	private static function delete_folder( $folder ) {
		if ( '' === $folder || false === strpos( $folder, '/' . self::FILES_FOLDER . '/' ) || ! is_dir( $folder ) ) {
			return;
		}

		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $file ) {
			if ( $file->isDir() && ! $file->isLink() ) {
				rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Emptied backup folder.
			} else {
				wp_delete_file( $file->getPathname() );
			}
		}
		rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Emptied backup folder.
	}

	/**
	 * Drops the backups older than the days they are kept, forgets finished jobs older than a
	 * month, and schedules again the running jobs that lost their next run. Hourly.
	 */
	public static function purge() {
		/**
		 * Days the backup of an overwritten site is kept, to undo the clone.
		 *
		 * @since 0.1.0
		 *
		 * @param int $days Days. 7 by default.
		 */
		$days = max( 1, (int) apply_filters( 'apg_multisite_clone_backup_days', self::KEEP_DAYS ) );

		// Summaries left without their job: written again without them.
		if ( self::get_lock( self::INDEX, 10 ) ) {
			$clean  = self::index();
			$stored = get_site_option( self::INDEX, array() );
			if ( is_array( $stored ) && count( $stored ) !== count( $clean ) ) {
				update_site_option( self::INDEX, $clean );
			}
			self::release_lock( self::INDEX );
		}

		foreach ( self::stored_ids() as $id ) {
			// Never while another request works on the job (an undo, a retry): read again under its lock.
			if ( ! self::lock( $id ) ) {
				continue;
			}
			$job = self::get( $id );
			self::purge_one( $id, $job, $days );
			self::unlock( $id );
		}
	}

	/**
	 * Cleanup of one job, under its lock.
	 *
	 * @param string     $id   Job ID.
	 * @param array|null $job  Job.
	 * @param int        $days Days its backup is kept.
	 */
	private static function purge_one( $id, $job, $days ) {
		if ( ! $job ) {
			self::forget( $id );
			return;
		}
		if ( in_array( $job['status'], array( 'running', 'paused' ), true ) ) {
			// A running job whose worker died has no next run scheduled: schedule it again.
			if ( 'running' === $job['status'] ) {
				self::schedule( $id );
			}
			return;
		}
		$updated = isset( $job['updated'] ) ? (int) $job['updated'] : 0;
		if ( self::has_backup( $job ) && $updated < time() - $days * DAY_IN_SECONDS ) {
			self::save( self::drop_backup( $job ) );
		} elseif ( ! self::has_backup( $job ) && $updated < time() - MONTH_IN_SECONDS ) {
			self::forget( $id );
		}
	}
}
