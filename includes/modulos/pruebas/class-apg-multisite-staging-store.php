<?php
/**
 * Test environments (stagings): their table and records.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps one row per test environment: what it is a copy of, where it lives, in which state it is
 * and when it was created, pushed to production or refreshed from it.
 *
 * Three kinds:
 * - site: a site of the network copied into another, hidden site of the same network;
 * - network: every site of the network at once, pushed together. It is a row of its own that
 *   groups one site row per site (parent_id);
 * - single: a website that is not a network, copied into tables with their own prefix of the
 *   same database and served from a subfolder or a subdomain.
 *
 * The tables are global (base prefix): a staging always relates two sites, or two prefixes.
 */
class APG_Multisite_Staging_Store {

	/**
	 * Kinds of staging.
	 */
	const KINDS = array( 'site', 'network', 'single' );

	/**
	 * States. A staging is usable only when ready; every other state is a job in progress or one
	 * that failed and waits for someone to resume or delete it.
	 */
	const STATES = array( 'creating', 'ready', 'pushing', 'refreshing', 'deleting', 'failed' );

	/**
	 * Network option with the production sites that have a staging. The journal of production
	 * reads it before writing anything, so a network without stagings pays nothing for it.
	 */
	const SOURCES_OPTION = 'apg_multisite_staging_sources';

	/**
	 * Table of the stagings.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		// From the staging of a single website too: the tables of production.
		return ( defined( 'APG_MULTISITE_PRODUCTION_PREFIX' ) ? APG_MULTISITE_PRODUCTION_PREFIX : $wpdb->base_prefix ) . 'apg_multisite_stagings';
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
				parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
				kind varchar(10) NOT NULL DEFAULT 'site',
				production_blog bigint(20) unsigned NOT NULL DEFAULT 0,
				staging_blog bigint(20) unsigned NOT NULL DEFAULT 0,
				table_prefix varchar(64) NOT NULL DEFAULT '',
				address varchar(255) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'creating',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created datetime NOT NULL,
				updated datetime NOT NULL,
				pushed datetime DEFAULT NULL,
				refreshed datetime DEFAULT NULL,
				data longtext NOT NULL,
				PRIMARY KEY  (id),
				KEY parent (parent_id),
				KEY production (production_blog),
				KEY staging (staging_blog)
			) {$charset};"
		);
	}

	/**
	 * Adds a staging.
	 *
	 * @param array $fields kind, parent_id, production_blog, staging_blog, table_prefix, address,
	 *                      status, user_id and data (array).
	 * @return int|false ID of the new staging.
	 */
	public static function add( array $fields ) {
		global $wpdb;

		$kind = isset( $fields['kind'] ) && in_array( $fields['kind'], self::KINDS, true ) ? $fields['kind'] : 'site';
		$now  = current_time( 'mysql', true );
		$row  = array(
			'parent_id'       => isset( $fields['parent_id'] ) ? (int) $fields['parent_id'] : 0,
			'kind'            => $kind,
			'production_blog' => isset( $fields['production_blog'] ) ? (int) $fields['production_blog'] : 0,
			'staging_blog'    => isset( $fields['staging_blog'] ) ? (int) $fields['staging_blog'] : 0,
			'table_prefix'    => isset( $fields['table_prefix'] ) ? self::clean_prefix( $fields['table_prefix'] ) : '',
			'address'         => isset( $fields['address'] ) ? substr( (string) $fields['address'], 0, 255 ) : '',
			'status'          => isset( $fields['status'] ) && in_array( $fields['status'], self::STATES, true ) ? $fields['status'] : 'creating',
			'user_id'         => isset( $fields['user_id'] ) ? (int) $fields['user_id'] : get_current_user_id(),
			'created'         => $now,
			'updated'         => $now,
			'data'            => wp_json_encode( isset( $fields['data'] ) && is_array( $fields['data'] ) ? $fields['data'] : array() ),
		);

		if ( ! $wpdb->insert( self::table(), $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
			return false;
		}

		$id = (int) $wpdb->insert_id;
		self::refresh_sources();

		return $id;
	}

	/**
	 * Returns a staging.
	 *
	 * @param int $id Staging ID.
	 * @return object|null Row, with data decoded into an array.
	 */
	public static function get( $id ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table, read live: jobs change it between requests.

		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Returns the stagings, newest first.
	 *
	 * @param array $args {
	 *     Optional filters.
	 *
	 *     @type string $kind            Kind.
	 *     @type int    $parent_id       Parent staging (the sites of a network staging).
	 *     @type int    $production_blog Production site.
	 *     @type int    $staging_blog    Staging site.
	 * }
	 * @return object[]
	 */
	public static function query( array $args = array() ) {
		global $wpdb;

		$where  = array( '1=1' );
		$values = array();
		foreach ( array( 'parent_id', 'production_blog', 'staging_blog' ) as $column ) {
			if ( isset( $args[ $column ] ) ) {
				$where[]  = "{$column} = %d";
				$values[] = (int) $args[ $column ];
			}
		}
		if ( isset( $args['kind'] ) ) {
			$where[]  = 'kind = %s';
			$values[] = (string) $args['kind'];
		}

		$table = self::table();
		$sql   = "SELECT * FROM `{$table}` WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC';
		$rows  = $values ? $wpdb->get_results( $wpdb->prepare( $sql, $values ) ) : $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table; the conditions are fixed and their values prepared.

		return array_map( array( __CLASS__, 'decode' ), (array) $rows );
	}

	/**
	 * Changes fields of a staging. The data field is merged with what it holds.
	 *
	 * @param int   $id     Staging ID.
	 * @param array $fields Fields to change.
	 * @return bool
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;

		$row = array();
		foreach ( array( 'parent_id', 'production_blog', 'staging_blog', 'user_id' ) as $column ) {
			if ( isset( $fields[ $column ] ) ) {
				$row[ $column ] = (int) $fields[ $column ];
			}
		}
		if ( isset( $fields['status'] ) && in_array( $fields['status'], self::STATES, true ) ) {
			$row['status'] = $fields['status'];
		}
		if ( isset( $fields['table_prefix'] ) ) {
			$row['table_prefix'] = self::clean_prefix( $fields['table_prefix'] );
		}
		if ( isset( $fields['address'] ) ) {
			$row['address'] = substr( (string) $fields['address'], 0, 255 );
		}
		foreach ( array( 'pushed', 'refreshed' ) as $column ) {
			if ( array_key_exists( $column, $fields ) ) {
				$row[ $column ] = $fields[ $column ];
			}
		}
		if ( isset( $fields['data'] ) && is_array( $fields['data'] ) ) {
			$current     = self::get( $id );
			$row['data'] = wp_json_encode( array_merge( $current ? $current->data : array(), $fields['data'] ) );
		}
		$row['updated'] = current_time( 'mysql', true );

		$done = false !== $wpdb->update( self::table(), $row, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		if ( $done && ( isset( $row['production_blog'] ) || isset( $row['status'] ) ) ) {
			self::refresh_sources();
		}

		return $done;
	}

	/**
	 * Forgets a staging, its sites when it groups a network, and their object maps. It does not
	 * touch the tables or the site of the staging: deleting those is a job of its own.
	 *
	 * @param int $id Staging ID.
	 */
	public static function delete( $id ) {
		global $wpdb;

		$ids = array( (int) $id );
		foreach ( self::query( array( 'parent_id' => (int) $id ) ) as $child ) {
			$ids[] = (int) $child->id;
		}

		foreach ( $ids as $staging_id ) {
			APG_Multisite_Staging_Map::forget( $staging_id );
			$wpdb->delete( self::table(), array( 'id' => $staging_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		}

		self::refresh_sources();
	}

	/**
	 * Forgets the stagings of a deleted site, whether it was the production site or the copy.
	 *
	 * @param int $blog_id Deleted site.
	 */
	public static function forget_site( $blog_id ) {
		if ( ! APG_Multisite_Upgrades::table_exists( self::table() ) ) {
			return;
		}

		foreach ( array( 'production_blog', 'staging_blog' ) as $column ) {
			foreach ( self::query( array( $column => (int) $blog_id ) ) as $staging ) {
				self::delete( (int) $staging->id );
			}
		}
	}

	/**
	 * The staging a site is, when it is one.
	 *
	 * @param int $blog_id Site, the current one by default.
	 * @return object|null
	 */
	public static function for_staging_site( $blog_id = 0 ) {
		$rows = self::query( array( 'staging_blog' => $blog_id ? (int) $blog_id : get_current_blog_id() ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Production sites that have a staging, from the network option kept for the journal.
	 *
	 * @return int[]
	 */
	public static function sources() {
		return array_map( 'intval', (array) get_site_option( self::SOURCES_OPTION, array() ) );
	}

	/**
	 * Writes the production sites that have a staging in the network option. A single website
	 * is site 1 (and the only one).
	 */
	public static function refresh_sources() {
		global $wpdb;

		$table   = self::table();
		$sources = $wpdb->get_col( "SELECT DISTINCT production_blog FROM `{$table}` WHERE kind <> 'network'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$sources = array_values( array_filter( array_map( 'intval', (array) $sources ) ) );

		if ( $sources ) {
			update_site_option( self::SOURCES_OPTION, $sources );
		} else {
			delete_site_option( self::SOURCES_OPTION );
		}
	}

	/**
	 * Decodes the data field of a row.
	 *
	 * @param object $row Row.
	 * @return object
	 */
	private static function decode( $row ) {
		$data      = json_decode( (string) $row->data, true );
		$row->data = is_array( $data ) ? $data : array();
		foreach ( array( 'id', 'parent_id', 'production_blog', 'staging_blog', 'user_id' ) as $column ) {
			$row->$column = (int) $row->$column;
		}

		return $row;
	}

	/**
	 * A table prefix made only of the characters MySQL accepts unquoted, ending in an underscore.
	 *
	 * @param string $prefix Prefix.
	 * @return string
	 */
	public static function clean_prefix( $prefix ) {
		$prefix = strtolower( preg_replace( '/[^A-Za-z0-9_]/', '', (string) $prefix ) );
		if ( '' === $prefix ) {
			return '';
		}

		return substr( rtrim( $prefix, '_' ), 0, 63 ) . '_';
	}
}
