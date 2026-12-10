<?php
/**
 * Machine translation: queue of translations in the background.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Translations wait in a table of the network and are done in the background, by the cron of the
 * main site, under a lock so two runs never translate the same thing. A run works for a limited
 * time and schedules the next one while something is waiting.
 *
 * A failure worth retrying (too many requests, a service that does not answer, the monthly limit)
 * waits and tries again, each time a bit later; one that is not (a wrong key, no characters left
 * on the account) stops and is written in the Activity tab, where it can be retried.
 */
final class APG_Multisite_MT_Queue {

	/**
	 * Cron hook of a run.
	 */
	const CRON_HOOK = 'apg_multisite_mt_run';

	/**
	 * Database lock of a run, completed with the network by lock_name().
	 */
	const LOCK = 'apg_multisite_mt_run';

	/**
	 * Errors of the provider, not of the job: every job waiting for the same language would get
	 * them too, so they all wait together instead of each one spending an attempt.
	 */
	const PROVIDER_ERRORS = array( 'apg_multisite_mt_rate', 'apg_multisite_mt_unavailable' );

	/**
	 * Seconds a run works.
	 */
	const BUDGET = 25;

	/**
	 * Attempts of a job before it is given up.
	 */
	const MAX_ATTEMPTS = 6;

	/**
	 * Errors that are not retried by themselves.
	 */
	const FINAL_ERRORS = array( 'apg_multisite_mt_key', 'apg_multisite_mt_quota', 'apg_multisite_mt_none', 'apg_multisite_mt_refused', 'apg_multisite_mt_gone', 'forbidden' );

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'apg_multisite_mt_jobs';
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				object_type varchar(20) NOT NULL DEFAULT 'post',
				source_blog bigint(20) unsigned NOT NULL,
				source_id bigint(20) unsigned NOT NULL,
				target_blog bigint(20) unsigned NOT NULL,
				target_id bigint(20) unsigned NOT NULL DEFAULT 0,
				mode varchar(10) NOT NULL DEFAULT 'new',
				status varchar(10) NOT NULL DEFAULT 'pending',
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				run_after datetime NOT NULL,
				message text NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created datetime NOT NULL,
				updated datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY waiting (status,run_after),
				KEY object (object_type,source_blog,source_id,target_blog)
			) {$charset};"
		);
	}

	/**
	 * Registers the hooks.
	 */
	public static function register() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		APG_Multisite_Log::register_retry( 'content', 'machine_translation', array( __CLASS__, 'retry' ) );
	}

	/**
	 * Name of the lock of the runs: the locks of MySQL belong to the server, which other networks
	 * may share.
	 *
	 * @return string
	 */
	private static function lock_name() {
		global $wpdb;

		return self::LOCK . '_' . substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 12 );
	}

	/**
	 * Adds a translation to the queue, unless the same one is already waiting.
	 *
	 * @param string $object_type post|term|menu.
	 * @param int    $source_blog Site of the original.
	 * @param int    $source_id   Original.
	 * @param int    $target_blog Site of the translation.
	 * @param int    $target_id   Translation (0: created by the job).
	 * @param string $mode        new (just duplicated) or update (the original changed).
	 * @return int Job ID, 0 if it could not be added.
	 */
	public static function add( $object_type, $source_blog, $source_id, $target_blog, $target_id = 0, $mode = 'new' ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$row     = $wpdb->get_row( $wpdb->prepare( "SELECT id, mode FROM {$table} WHERE object_type = %s AND source_blog = %d AND source_id = %d AND target_blog = %d AND status = 'pending' LIMIT 1", $object_type, $source_blog, $source_id, $target_blog ), ARRAY_A );
		$waiting = $row ? (int) $row['id'] : 0;
		if ( $waiting ) {
			// Asked by hand to translate again (force) wins over an update that waits, which would
			// leave a translation edited by hand as it is.
			if ( 'force' === $mode && 'force' !== $row['mode'] ) {
				self::update(
					$waiting,
					array(
						'mode'    => 'force',
						'user_id' => get_current_user_id(),
					)
				);
			}
			self::schedule();
			return $waiting;
		}

		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$ok = $wpdb->insert(
			$table,
			array(
				'object_type' => substr( (string) $object_type, 0, 20 ),
				'source_blog' => (int) $source_blog,
				'source_id'   => (int) $source_id,
				'target_blog' => (int) $target_blog,
				'target_id'   => (int) $target_id,
				'mode'        => in_array( $mode, array( 'update', 'force' ), true ) ? $mode : 'new',
				'status'      => 'pending',
				'attempts'    => 0,
				'run_after'   => $now,
				'message'     => '',
				'user_id'     => get_current_user_id(),
				'created'     => $now,
				'updated'     => $now,
			),
			array( '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( ! $ok ) {
			return 0;
		}
		self::schedule();

		return (int) $wpdb->insert_id;
	}

	/**
	 * Schedules a run on the main site, if none is.
	 *
	 * @param int $delay Seconds.
	 */
	public static function schedule( $delay = 0 ) {
		$switched = ! is_main_site();
		if ( $switched ) {
			switch_to_blog( get_main_site_id() );
		}
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( ! $next || $next > time() + max( 0, (int) $delay ) + 5 ) {
			if ( $next ) {
				wp_unschedule_event( $next, self::CRON_HOOK );
			}
			wp_schedule_single_event( time() + max( 0, (int) $delay ), self::CRON_HOOK );
		}
		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * Starts a run now, in another request, instead of waiting for the next visit to the site.
	 */
	public static function kick() {
		self::schedule();
		$switched = ! is_main_site();
		if ( $switched ) {
			switch_to_blog( get_main_site_id() );
		}
		spawn_cron();
		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * A job.
	 *
	 * @param int $id Job ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );

		return $row ? $row : null;
	}

	/**
	 * Jobs waiting or failed of some objects, for the screens.
	 *
	 * @param string $object_type Type.
	 * @param int    $source_blog Site of the originals.
	 * @param int[]  $source_ids  Originals.
	 * @return array Source ID => target site => row.
	 */
	public static function open_jobs( $object_type, $source_blog, array $source_ids ) {
		global $wpdb;
		$source_ids = array_values( array_filter( array_map( 'intval', $source_ids ) ) );
		if ( ! $source_ids ) {
			return array();
		}
		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $source_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table; one placeholder per ID.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE object_type = %s AND source_blog = %d AND source_id IN ({$placeholders}) AND status IN ('pending','failed') ORDER BY id", array_merge( array( $object_type, (int) $source_blog ), $source_ids ) ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['source_id'] ][ (int) $row['target_blog'] ] = $row;
		}

		return $out;
	}

	/**
	 * Number of jobs waiting.
	 *
	 * @return int
	 */
	public static function count_waiting() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending'" );
	}

	/**
	 * Runs the jobs that are due, for a limited time, and schedules the next run while something
	 * is waiting.
	 *
	 * @param int $budget Seconds. Default BUDGET.
	 * @return int Jobs done.
	 */
	public static function run( $budget = 0 ) {
		global $wpdb;
		$budget = $budget > 0 ? (int) $budget : self::BUDGET;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- A lock, not data.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name() ) ) ) {
			return 0;
		}

		$start = time();
		$done  = 0;
		$table = self::table();
		while ( time() - $start < $budget ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
			$job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' AND run_after <= %s ORDER BY id LIMIT 1", current_time( 'mysql', true ) ), ARRAY_A );
			if ( ! $job ) {
				break;
			}
			self::execute( $job );
			++$done;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$next = $wpdb->get_var( "SELECT MIN(run_after) FROM {$table} WHERE status = 'pending'" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
		if ( $next ) {
			self::schedule( max( 0, strtotime( $next . ' UTC' ) - time() ) );
		} else {
			self::purge();
		}

		return $done;
	}

	/**
	 * Runs one job and records how it ended.
	 *
	 * @param array $job Row.
	 */
	public static function execute( array $job ) {
		/**
		 * Filters how a job of machine translation is done, by the type of object.
		 *
		 * @since 1.3.0
		 *
		 * @param callable|null $handler Receives the row; returns true, the ID of the translation
		 *                               or a WP_Error.
		 * @param string        $type    post|term|menu.
		 */
		$handlers = array(
			'post' => array( 'APG_Multisite_MT_Post', 'run' ),
			'menu' => array( 'APG_Multisite_MT_Menu', 'run' ),
		);
		$handler  = apply_filters( 'apg_multisite_mt_handler', isset( $handlers[ $job['object_type'] ] ) ? $handlers[ $job['object_type'] ] : null, $job['object_type'] );

		// The attempt counts before it starts: a job that kills the request (time, memory) is not
		// started again on every run forever, and gives up like any other.
		$attempts = (int) $job['attempts'] + 1;
		self::update(
			(int) $job['id'],
			array(
				'attempts'  => $attempts,
				'run_after' => gmdate( 'Y-m-d H:i:s', time() + 15 * MINUTE_IN_SECONDS ),
			)
		);

		// The job is done as the user who asked for it, with their permissions on both sites.
		$previous = get_current_user_id();
		$user     = get_userdata( (int) $job['user_id'] );
		if ( ! $user ) {
			$result = new WP_Error( 'apg_multisite_mt_gone', __( 'The user who asked for this translation no longer exists.', 'apg-multisite-suite' ) );
		} else {
			wp_set_current_user( $user->ID );
			$result = is_callable( $handler ) ? call_user_func( $handler, $job ) : new WP_Error( 'apg_multisite_mt_gone', __( 'This kind of content cannot be translated.', 'apg-multisite-suite' ) );
			wp_set_current_user( $previous );
		}

		if ( ! is_wp_error( $result ) ) {
			// An array tells why nothing had to be done (a translation edited by hand).
			self::update(
				(int) $job['id'],
				array(
					'status'    => 'done',
					'target_id' => is_int( $result ) ? $result : (int) $job['target_id'],
					'message'   => is_array( $result ) && isset( $result['message'] ) ? (string) $result['message'] : '',
				)
			);
			return;
		}

		$data     = $result->get_error_data();
		$provider = in_array( $result->get_error_code(), self::PROVIDER_ERRORS, true );
		// Each answer of «too many requests» spends an attempt too: some services give it for an
		// account without credit, which would otherwise be asked forever.
		$final = in_array( $result->get_error_code(), self::FINAL_ERRORS, true ) || $attempts >= self::MAX_ATTEMPTS;
		if ( $final ) {
			self::update(
				(int) $job['id'],
				array(
					'status'   => 'failed',
					'attempts' => $attempts,
					'message'  => $result->get_error_message(),
				)
			);
			self::log_failure( $job, $result->get_error_message() );
			return;
		}

		// Each attempt waits longer: 1, 5, 15, 60 minutes… or what the provider asked.
		$waits = array( 60, 300, 900, 3600, 3600 );
		// A provider that asks to slow down says how long; one that is down does not know, so its
		// wait grows with each attempt like any other error, and it is not asked every minute.
		$grown = $waits[ max( 0, min( $attempts - 1, count( $waits ) - 1 ) ) ];
		$wait  = $grown;
		if ( is_array( $data ) && isset( $data['wait'] ) ) {
			$wait = 'apg_multisite_mt_rate' === $result->get_error_code() ? (int) $data['wait'] : max( (int) $data['wait'], $grown );
		}
		$after = gmdate( 'Y-m-d H:i:s', time() + max( 30, $wait ) );
		self::update(
			(int) $job['id'],
			array(
				'attempts'  => $attempts,
				'run_after' => $after,
				'message'   => $result->get_error_message(),
			)
		);

		// The other jobs into the same language would get the same answer: they wait too. The
		// monthly limit is of every provider, so then every job waits.
		if ( $provider || 'apg_multisite_mt_cap' === $result->get_error_code() ) {
			global $wpdb;
			$table = self::table();
			$where = 'apg_multisite_mt_cap' === $result->get_error_code() ? '' : $wpdb->prepare( ' AND target_blog = %d', (int) $job['target_blog'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table; $where is prepared above.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET run_after = %s WHERE status = 'pending' AND run_after < %s{$where}", $after, $after ) );
		}
	}

	/**
	 * Updates a job.
	 *
	 * @param int   $id     Job ID.
	 * @param array $fields Fields.
	 */
	private static function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated'] = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Writes a failed translation in the Activity tab.
	 *
	 * @param array  $job     Row.
	 * @param string $message Why.
	 */
	private static function log_failure( array $job, $message ) {
		APG_Multisite_Log::add(
			'content',
			'machine_translation',
			array(
				'status'      => 'failed',
				'blog_id'     => (int) $job['source_blog'],
				'object_id'   => (int) $job['source_id'],
				'target_blog' => (int) $job['target_blog'],
				'target_id'   => (int) $job['target_id'],
				'detail'      => array(
					'message' => $message,
					'job'     => (int) $job['id'],
					'type'    => (string) $job['object_type'],
				),
			)
		);
	}

	/**
	 * Retries, from the Activity tab, a translation that failed: it goes back to the queue.
	 *
	 * @param array $row Row of the log.
	 * @return true|WP_Error
	 */
	public static function retry( array $row ) {
		$job = isset( $row['detail']['job'] ) ? self::get( (int) $row['detail']['job'] ) : null;
		// Only a translation that failed: one done or waiting again is not run once more.
		if ( ! $job || 'failed' !== $job['status'] ) {
			return new WP_Error( 'superseded', __( 'This translation is no longer in the queue.', 'apg-multisite-suite' ) );
		}
		self::update(
			(int) $job['id'],
			array(
				'status'    => 'pending',
				'attempts'  => 0,
				'run_after' => current_time( 'mysql', true ),
				'message'   => '',
			)
		);
		self::schedule();

		return true;
	}

	/**
	 * Deletes the jobs done or given up more than 30 days ago.
	 */
	public static function purge() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status IN ('done','failed') AND updated < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
	}
}
