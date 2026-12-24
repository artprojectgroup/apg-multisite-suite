<?php
/**
 * What the plugin asks of the database that MySQL, MariaDB and SQLite do differently.
 *
 * The plugin uses GET_LOCK() so that two requests never run the same job at once. The SQLite
 * integration of WordPress (the database of WordPress Playground) does not have named locks: it
 * answers GET_LOCK(), RELEASE_LOCK() and IS_FREE_LOCK() with the literal text of the query, "1=1",
 * so every lock looked taken and no clone, test environment or package could start. There, a lock
 * is always granted: SQLite writes one request at a time, and Playground is a single user. Nor does
 * it know CREATE TABLE … LIKE, which the cloner and the test environments use to copy a table.
 *
 * @package APG Multisite Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the database is MySQL or MariaDB: false on the SQLite integration.
 *
 * @return bool
 */
function apg_multisite_base_mysql() {
	return ! ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE );
}

/**
 * Takes a named lock of the database.
 *
 * @param string $name Lock name, with its prefix.
 * @param int    $wait Seconds to wait for it.
 * @return bool Whether this request has it.
 */
function apg_multisite_bloquea( $name, $wait = 0 ) {
	global $wpdb;
	if ( ! apg_multisite_base_mysql() ) {
		return true;
	}
	return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, (int) $wait ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
}

/**
 * Releases a named lock of the database.
 *
 * @param string $name Lock name, with its prefix.
 */
function apg_multisite_desbloquea( $name ) {
	global $wpdb;
	if ( apg_multisite_base_mysql() ) {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
	}
}

/**
 * Whether nobody holds a named lock of the database.
 *
 * @param string $name Lock name, with its prefix.
 * @return bool
 */
function apg_multisite_bloqueo_libre( $name ) {
	global $wpdb;
	if ( ! apg_multisite_base_mysql() ) {
		return true;
	}
	return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
}

/**
 * Creates an empty table with the columns and indexes of another, as CREATE TABLE … LIKE.
 *
 * @param string $table  New table.
 * @param string $source Table whose structure is copied.
 * @return bool Whether it was created.
 */
function apg_multisite_crea_tabla_como( $table, $source ) {
	global $wpdb;
	if ( apg_multisite_base_mysql() ) {
		return false !== $wpdb->query( "CREATE TABLE `{$table}` LIKE `{$source}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Names of the network's own tables.
	}
	// SQLite: the structure SHOW CREATE TABLE gives, under the new name.
	$create = $wpdb->get_row( "SHOW CREATE TABLE `{$source}`", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Names of the network's own tables.
	if ( empty( $create[1] ) ) {
		return false;
	}
	$sql = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE `' . $table . '`', (string) $create[1], 1, $count );
	return 1 === $count && false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- The structure of a table of the network.
}
