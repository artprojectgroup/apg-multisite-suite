<?php
/**
 * Activity log of the network: what every module did on other sites, what failed and how to
 * retry it.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * One network table with one row per operation that touches another site: stock moved, members
 * added or removed, clones and their failures. Failed rows keep what is needed to retry them.
 */
final class APG_Multisite_Log {

	/**
	 * Days the rows are kept by default.
	 */
	const DEFAULT_DAYS = 90;

	/**
	 * Daily clean-up event.
	 */
	const CRON_HOOK = 'apg_multisite_limpia_registro';

	/**
	 * Retry handlers, "module:action" => callable receiving the row and returning true on success
	 * or a WP_Error.
	 *
	 * @var callable[]
	 */
	private static $retry = array();

	/**
	 * Returns the table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'apg_multisite_log';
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
				created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				module varchar(20) NOT NULL DEFAULT '',
				action varchar(40) NOT NULL DEFAULT '',
				status varchar(10) NOT NULL DEFAULT 'ok',
				blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				target_blog bigint(20) unsigned NOT NULL DEFAULT 0,
				target_id bigint(20) unsigned NOT NULL DEFAULT 0,
				quantity decimal(20,4) DEFAULT NULL,
				reference varchar(100) NOT NULL DEFAULT '',
				job varchar(20) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				detail longtext,
				PRIMARY KEY  (id),
				KEY module_status (module,status),
				KEY job (job),
				KEY created (created)
			) {$charset};"
		);
	}

	/**
	 * Registers the hooks.
	 */
	public static function boot() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'purge' ) );
		if ( is_main_site() && ! wp_next_scheduled( self::CRON_HOOK ) && ! wp_installing() ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Adds a row.
	 *
	 * @param string $module Module slug.
	 * @param string $action What was done.
	 * @param array  $data   blog_id, object_id, target_blog, target_id, quantity, reference, job,
	 *                       status (ok|failed|pending|retried) and detail (array: message, and
	 *                       whatever the retry handler needs).
	 * @return int Row ID, 0 when it could not be written.
	 */
	public static function add( $module, $action, array $data = array() ) {
		global $wpdb;

		$row = array(
			'created'     => current_time( 'mysql', true ),
			'module'      => substr( sanitize_key( $module ), 0, 20 ),
			'action'      => substr( sanitize_key( $action ), 0, 40 ),
			'status'      => isset( $data['status'] ) && in_array( $data['status'], array( 'ok', 'failed', 'pending', 'retried' ), true ) ? $data['status'] : 'ok',
			'blog_id'     => isset( $data['blog_id'] ) ? (int) $data['blog_id'] : get_current_blog_id(),
			'object_id'   => isset( $data['object_id'] ) ? (int) $data['object_id'] : 0,
			'target_blog' => isset( $data['target_blog'] ) ? (int) $data['target_blog'] : 0,
			'target_id'   => isset( $data['target_id'] ) ? (int) $data['target_id'] : 0,
			'quantity'    => isset( $data['quantity'] ) ? (float) $data['quantity'] : null,
			'reference'   => isset( $data['reference'] ) ? substr( (string) $data['reference'], 0, 100 ) : '',
			'job'         => isset( $data['job'] ) ? substr( (string) $data['job'], 0, 20 ) : '',
			'user_id'     => get_current_user_id(),
			'detail'      => isset( $data['detail'] ) ? wp_json_encode( $data['detail'] ) : '',
		);

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$ok = $wpdb->insert( self::table(), $row );
		$wpdb->suppress_errors( $suppress );

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Changes the status of a row.
	 *
	 * @param int    $id     Row ID.
	 * @param string $status ok|failed|pending|retried.
	 * @param array  $detail Detail to store instead of the current one, or null to keep it.
	 * @return bool Whether the row was updated.
	 */
	public static function set_status( $id, $status, $detail = null ) {
		global $wpdb;

		$data = array( 'status' => $status );
		if ( null !== $detail ) {
			$data['detail'] = wp_json_encode( $detail );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return false !== $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Returns a row with its detail decoded.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );

		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Rows matching some filters, newest first.
	 *
	 * @param array $filters module, status, job, blog_id.
	 * @param int   $limit   Rows.
	 * @param int   $offset  Offset.
	 * @return array Rows with the detail decoded.
	 */
	public static function query( array $filters = array(), $limit = 50, $offset = 0 ) {
		global $wpdb;

		list( $where, $values ) = self::where( $filters );
		$table                  = self::table();
		$values[]               = max( 1, (int) $limit );
		$values[]               = max( 0, (int) $offset );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table; the WHERE is built from placeholders, its values are in $values.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A );

		return array_map( array( __CLASS__, 'decode' ), $rows );
	}

	/**
	 * Number of rows matching some filters.
	 *
	 * @param array $filters module, status, job, blog_id.
	 * @return int
	 */
	public static function count( array $filters = array() ) {
		global $wpdb;

		list( $where, $values ) = self::where( $filters );
		$table                  = self::table();
		$sql                    = "SELECT COUNT(*) FROM {$table} WHERE {$where}";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Custom table; the WHERE is built from placeholders.
		return (int) $wpdb->get_var( $values ? $wpdb->prepare( $sql, $values ) : $sql );
	}

	/**
	 * Failed rows that can be retried. The rest (a value the cloner could not replace, for
	 * example) only tell what happened: they are not counted as something waiting.
	 *
	 * @return int
	 */
	public static function count_retryable() {
		$count = 0;
		foreach ( self::query( array( 'status' => 'failed' ), 1000 ) as $row ) {
			$count += self::can_retry( $row ) ? 1 : 0;
		}

		return $count;
	}

	/**
	 * WHERE clause of some filters.
	 *
	 * @param array $filters Filters.
	 * @return array SQL with placeholders, and its values.
	 */
	private static function where( array $filters ) {
		$where  = array( '1=1' );
		$values = array();

		foreach ( array( 'module', 'status', 'job', 'action' ) as $key ) {
			if ( ! empty( $filters[ $key ] ) ) {
				$where[]  = "{$key} = %s";
				$values[] = (string) $filters[ $key ];
			}
		}
		if ( ! empty( $filters['blog_id'] ) ) {
			$where[]  = '( blog_id = %d OR target_blog = %d )';
			$values[] = (int) $filters['blog_id'];
			$values[] = (int) $filters['blog_id'];
		}

		return array( implode( ' AND ', $where ), $values );
	}

	/**
	 * Decodes the detail of a row.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function decode( array $row ) {
		$detail        = json_decode( (string) $row['detail'], true );
		$row['detail'] = is_array( $detail ) ? $detail : array();

		return $row;
	}

	/**
	 * Registers how to retry the failed rows of an action.
	 *
	 * @param string   $module  Module slug.
	 * @param string   $action  Action.
	 * @param callable $handler Receives the row; returns true or a WP_Error.
	 */
	public static function register_retry( $module, $action, $handler ) {
		self::$retry[ $module . ':' . $action ] = $handler;
	}

	/**
	 * Whether a row can be retried.
	 *
	 * @param array $row Row.
	 * @return bool
	 */
	public static function can_retry( array $row ) {
		return 'failed' === $row['status'] && isset( self::$retry[ $row['module'] . ':' . $row['action'] ] );
	}

	/**
	 * Retries a failed row. A success marks it as retried; a new failure keeps it failed with
	 * the new message.
	 *
	 * @param int $id Row ID.
	 * @return true|WP_Error
	 */
	public static function retry( $id ) {
		global $wpdb;

		/*
		 * The row is locked for the whole retry and the operation and the new status are saved in
		 * one transaction: two administrators retrying at once, or a retry that dies halfway,
		 * never apply the same operation twice.
		 */
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, inside a transaction.
		$wpdb->query( 'START TRANSACTION' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d FOR UPDATE", (int) $id ), ARRAY_A );
		$row = $row ? self::decode( $row ) : null;
		if ( ! $row || ! self::can_retry( $row ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'retry', __( 'This operation cannot be retried.', 'apg-multisite-suite' ) );
		}

		$result = call_user_func( self::$retry[ $row['module'] . ':' . $row['action'] ], $row );
		// The operation only stays applied if its row says so: otherwise it could be retried again.
		// The message of the failure goes, or the row would still say it failed.
		$done            = $row['detail'];
		$done['message'] = __( 'It worked when retried.', 'apg-multisite-suite' );
		if ( true === $result && self::set_status( $id, 'retried', $done ) && false !== $wpdb->query( 'COMMIT' ) ) {
			return true;
		}
		$wpdb->query( 'ROLLBACK' );
		if ( true === $result ) {
			$result = new WP_Error( 'retry', __( 'The operation could not be recorded, so it was not applied.', 'apg-multisite-suite' ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$detail            = $row['detail'];
		$detail['message'] = is_wp_error( $result ) ? $result->get_error_message() : __( 'It failed again.', 'apg-multisite-suite' );
		// A change overtaken by later ones is closed, not left to be retried.
		self::set_status( $id, is_wp_error( $result ) && 'superseded' === $result->get_error_code() ? 'retried' : 'failed', $detail );

		return is_wp_error( $result ) ? $result : new WP_Error( 'retry', $detail['message'] );
	}

	/**
	 * Movements left pending by a request that died before applying them become failed ones,
	 * which can be retried. A pending row is only changed in the transaction of its movement, so
	 * one still pending after a quarter of an hour was never applied.
	 */
	public static function expire_pending() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed' WHERE status = 'pending' AND module = 'products' AND action = 'stock' AND created < %s", gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * Deletes the whole log, from the Activity tab, except the stock movements still to deliver.
	 *
	 * @return int Rows deleted.
	 */
	public static function clear() {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, name from the network prefix.
		return (int) $wpdb->query( "DELETE FROM {$table} WHERE NOT ( module = 'products' AND action = 'stock' AND status IN ( 'pending', 'failed' ) )" );
	}

	/**
	 * Deletes the rows older than the retention period. Daily.
	 */
	public static function purge() {
		global $wpdb;

		self::expire_pending();

		/**
		 * Days the activity log keeps its rows.
		 *
		 * @since 0.1.0
		 *
		 * @param int $days Days. 90 by default.
		 */
		$days  = max( 1, (int) apply_filters( 'apg_multisite_log_days', self::DEFAULT_DAYS ) );
		$table = self::table();

		// A stock movement still to deliver stays until it is delivered or retried: it is the only
		// record of a store that is behind.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, name from the network prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s AND NOT ( module = 'products' AND action = 'stock' AND status IN ( 'pending', 'failed' ) )", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}
}
