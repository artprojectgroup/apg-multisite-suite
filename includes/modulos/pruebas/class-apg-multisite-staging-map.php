<?php
/**
 * Object map of a staging: which object of production is which object of the staging, and how
 * each one was when the staging was made.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * One row per object of a staging. The ID of the row is the object's own identifier: it does not
 * change when the object is created again on the other side with another ID.
 *
 * - production_key and staging_key: the object on each side (an ID, or the name of an option).
 *   NULL on the side where it does not exist yet.
 * - base_hash and fields: the photo of the object in production when the staging was made (or
 *   last pushed or refreshed), one hash for the whole object and one per field; staging_hash
 *   and staging_fields, the photo of the staging at the same moment. Each side is compared with
 *   its own photo, so what the copy itself changed (its title, the marks of a test copy) is
 *   never taken for a change; field by field when both changed the same object.
 * - origin: base (it was in production when the staging was made), staging (created in the
 *   staging), production (created in production meanwhile).
 */
class APG_Multisite_Staging_Map {

	/**
	 * Where an object comes from.
	 */
	const ORIGINS = array( 'base', 'staging', 'production' );

	/**
	 * Rows written per query.
	 */
	const BATCH = 200;

	/**
	 * Table of the map.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		// From the staging of a single website too: the tables of production.
		return ( defined( 'APG_MULTISITE_PRODUCTION_PREFIX' ) ? APG_MULTISITE_PRODUCTION_PREFIX : $wpdb->base_prefix ) . 'apg_multisite_staging_objects';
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
				staging_id bigint(20) unsigned NOT NULL,
				object_type varchar(20) NOT NULL,
				subtype varchar(64) NOT NULL DEFAULT '',
				production_key varchar(191) DEFAULT NULL,
				staging_key varchar(191) DEFAULT NULL,
				origin varchar(10) NOT NULL DEFAULT 'base',
				base_hash char(32) NOT NULL DEFAULT '',
				fields longtext NOT NULL,
				staging_hash char(32) NOT NULL DEFAULT '',
				staging_fields longtext NULL,
				updated datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY production (staging_id,object_type,production_key),
				UNIQUE KEY staging (staging_id,object_type,staging_key)
			) {$charset};"
		);
	}

	/**
	 * Records the photos of many objects at once, replacing those already recorded for the same
	 * objects. Used when the staging is made, when it is pushed and when it is refreshed.
	 *
	 * @param int   $staging_id Staging.
	 * @param array $objects    List of arrays with object_type, subtype, production_key,
	 *                          staging_key, origin, photo (production) and staging_photo (the same
	 *                          as photo when missing); see APG_Multisite_Staging_Photo.
	 * @return int Rows written.
	 */
	public static function record( $staging_id, array $objects ) {
		global $wpdb;

		$table   = self::table();
		$now     = current_time( 'mysql', true );
		$written = 0;

		foreach ( array_chunk( $objects, self::BATCH ) as $chunk ) {
			$places = array();
			$values = array();
			foreach ( $chunk as $object ) {
				$photo    = isset( $object['photo'] ) && is_array( $object['photo'] ) ? $object['photo'] : array(
					'hash'   => '',
					'fields' => array(),
				);
				$origin   = isset( $object['origin'] ) && in_array( $object['origin'], self::ORIGINS, true ) ? $object['origin'] : 'base';
				$staging  = isset( $object['staging_photo'] ) && is_array( $object['staging_photo'] ) ? $object['staging_photo'] : $photo;
				$places[] = '(%d, %s, %s, ' . self::nullable( $object, 'production_key' ) . ', ' . self::nullable( $object, 'staging_key' ) . ', %s, %s, %s, %s, %s, %s)';
				$values[] = (int) $staging_id;
				$values[] = substr( sanitize_key( $object['object_type'] ), 0, 20 );
				$values[] = isset( $object['subtype'] ) ? substr( (string) $object['subtype'], 0, 64 ) : '';
				foreach ( array( 'production_key', 'staging_key' ) as $side ) {
					if ( isset( $object[ $side ] ) && '' !== (string) $object[ $side ] ) {
						$values[] = substr( (string) $object[ $side ], 0, 191 );
					}
				}
				$values[] = $origin;
				$values[] = (string) $photo['hash'];
				$values[] = wp_json_encode( (array) $photo['fields'] );
				$values[] = (string) $staging['hash'];
				$values[] = wp_json_encode( (array) $staging['fields'] );
				$values[] = $now;
			}

			// An object already mapped on either side gets its photo replaced, not a second row.
			$sql      = "INSERT INTO `{$table}` (staging_id, object_type, subtype, production_key, staging_key, origin, base_hash, fields, staging_hash, staging_fields, updated) VALUES " . implode( ', ', $places ) . ' ON DUPLICATE KEY UPDATE subtype = VALUES(subtype), production_key = VALUES(production_key), staging_key = VALUES(staging_key), base_hash = VALUES(base_hash), fields = VALUES(fields), staging_hash = VALUES(staging_hash), staging_fields = VALUES(staging_fields), updated = VALUES(updated)';
			$written += (int) $wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table; every value goes through prepare().
		}

		return $written;
	}

	/**
	 * Placeholder of a key that may be missing: NULL is written as such, never as a string, so
	 * the unique keys accept many objects that do not exist on one side.
	 *
	 * @param array  $item Object.
	 * @param string $side production_key or staging_key.
	 * @return string
	 */
	private static function nullable( array $item, $side ) {
		return isset( $item[ $side ] ) && '' !== (string) $item[ $side ] ? '%s' : 'NULL';
	}

	/**
	 * Returns the rows of a staging, by type, keyed by the key of one side.
	 *
	 * @param int    $staging_id  Staging.
	 * @param string $object_type Object type.
	 * @param string $key_side    production or staging: which key indexes the result.
	 * @param array  $keys        Only these keys of that side. Empty for every row of the type.
	 * @return object[] Key => row, with fields decoded into an array.
	 */
	public static function rows( $staging_id, $object_type, $key_side = 'production', array $keys = array() ) {
		global $wpdb;

		$column = 'staging' === $key_side ? 'staging_key' : 'production_key';
		$table  = self::table();
		$sql    = "SELECT * FROM `{$table}` WHERE staging_id = %d AND object_type = %s";
		$values = array( (int) $staging_id, (string) $object_type );
		if ( $keys ) {
			$sql   .= " AND {$column} IN (" . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ')';
			$values = array_merge( $values, array_map( 'strval', $keys ) );
		}

		$result = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $values ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table; every value goes through prepare().
			$fields      = json_decode( (string) $row->fields, true );
			$row->fields = is_array( $fields ) ? $fields : array();
			// The photo of the staging side; the production one for rows made before there was one.
			$staging             = json_decode( (string) $row->staging_fields, true );
			$row->staging_fields = is_array( $staging ) && '' !== (string) $row->staging_hash ? $staging : $row->fields;
			$row->staging_hash   = '' !== (string) $row->staging_hash ? (string) $row->staging_hash : (string) $row->base_hash;
			if ( null !== $row->$column ) {
				$result[ (string) $row->$column ] = $row;
			}
		}

		return $result;
	}

	/**
	 * The key an object has on the other side.
	 *
	 * @param int    $staging_id  Staging.
	 * @param string $object_type Object type.
	 * @param string $key         Key on the side given.
	 * @param string $from        production or staging: the side of the key given.
	 * @return string|null Key on the other side, or null when it does not exist there (yet).
	 */
	public static function counterpart( $staging_id, $object_type, $key, $from = 'staging' ) {
		global $wpdb;

		$table = self::table();
		if ( 'production' === $from ) {
			$sql = "SELECT staging_key FROM `{$table}` WHERE staging_id = %d AND object_type = %s AND production_key = %s";
		} else {
			$sql = "SELECT production_key FROM `{$table}` WHERE staging_id = %d AND object_type = %s AND staging_key = %s";
		}

		$found = $wpdb->get_var( $wpdb->prepare( $sql, (int) $staging_id, (string) $object_type, (string) $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table; the two queries are fixed.

		return null === $found ? null : (string) $found;
	}

	/**
	 * Number of mapped objects of a staging, by type.
	 *
	 * @param int $staging_id Staging.
	 * @return array Type => number.
	 */
	public static function count( $staging_id ) {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT object_type, COUNT(*) AS total FROM `{$table}` WHERE staging_id = %d GROUP BY object_type", (int) $staging_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ $row->object_type ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Forgets an object, on whichever side it was deleted.
	 *
	 * @param int $id Row (the object's own identifier).
	 */
	public static function remove( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	}

	/**
	 * Forgets every object of a staging.
	 *
	 * @param int $staging_id Staging.
	 */
	public static function forget( $staging_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'staging_id' => (int) $staging_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	}
}
