<?php
/**
 * Connection of the backups to the database of WordPress.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The connection of WordPress, as the engine of the backups uses it.
 */
final class APG_Multisite_Backup_Db {

	/**
	 * Runs a statement.
	 *
	 * @param string $sql Statement.
	 * @return bool
	 */
	public function query( $sql ) {
		global $wpdb;
		// The rows of a backup are written as they were read, binary data included: wpdb must
		// not check or strip them.
		$wpdb->check_current_query = false;
		$errors                    = $wpdb->suppress_errors( true );
		$ok                        = false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- Statements of a backup.
		$wpdb->suppress_errors( $errors );

		return $ok;
	}

	/**
	 * First column of the rows of a query.
	 *
	 * @param string $sql Query.
	 * @return array
	 */
	public function col( $sql ) {
		global $wpdb;
		return (array) $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Schema queries of the engine.
	}

	/**
	 * Last error.
	 *
	 * @return string
	 */
	public function error() {
		global $wpdb;
		return (string) $wpdb->last_error;
	}
}
