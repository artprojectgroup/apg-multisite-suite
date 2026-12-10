<?php
/**
 * Backups of the database before the delicate processes.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes, lists, restores and deletes the backups of the database, wp-config.php and .htaccess.
 *
 * A backup is a folder inside wp-content/apg-multisite-seguridad/: its manifest, one data file per
 * batch of rows of every table and the two files, each one starting with a line of PHP that ends
 * the request, so the web never serves them, whatever the server. Nothing about the backups is
 * kept in the database: a restore puts the database back as it was, and the backups made after
 * it must still be there.
 *
 * In the Pro version every backup also gets an emergency link, sent by e-mail, that restores it
 * without WordPress when the website does not even open its administration.
 */
final class APG_Multisite_Backup {

	/**
	 * Folder of the backups, inside wp-content.
	 */
	const FOLDER = 'apg-multisite-seguridad';

	/**
	 * Days a backup is kept.
	 */
	const KEEP_DAYS = 7;

	/**
	 * Daily event that deletes the old backups.
	 */
	const PURGE_HOOK = 'apg_multisite_limpia_copias';

	/**
	 * AJAX actions, and nonce actions.
	 */
	const CREATE_ACTION  = 'apg_multisite_copia_crear';
	const RESTORE_ACTION = 'apg_multisite_copia_restaurar';
	const DELETE_ACTION  = 'apg_multisite_copia_borrar';
	const LINK_ACTION    = 'apg_multisite_copia_enlace';

	/**
	 * ID of the list of backups: its classes, and the name of its bulk action nonce ("bulk-"
	 * and this).
	 */
	const LIST_ID = 'apg-multisite-backups-list';

	/**
	 * Hidden field of the form of the list, to know its bulk actions on admin_init.
	 */
	const LIST_FIELD = 'apg_multisite_list';

	/**
	 * Prefix of the hidden fields that name the backup of a row of the list.
	 */
	const FIELD = 'apg_multisite_copia_';

	/**
	 * Rows read in a batch at first; fewer when the rows are big.
	 */
	const BATCH = 1000;

	/**
	 * Bytes of one INSERT at most (the server accepts 4 MB by default in its oldest versions).
	 */
	const STATEMENT_BYTES = 1048576;

	/**
	 * Registers the hooks. On single installations too: the conversion into a network makes a
	 * backup first.
	 */
	public static function boot() {
		// The daily cleanup also runs in the free version: it deletes the backups a Pro version
		// left, and the packages use the same event.
		add_action( self::PURGE_HOOK, array( __CLASS__, 'purge' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Schedules the daily cleanup.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	/**
	 * Capability that manages the backups: they hold the whole database.
	 *
	 * @return string
	 */
	public static function capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Folder of the backups.
	 *
	 * @return string
	 */
	public static function root() {
		return untrailingslashit( WP_CONTENT_DIR ) . '/' . self::FOLDER;
	}

	/**
	 * Folder of a backup, '' when the ID is not one.
	 *
	 * @param string $id Backup ID.
	 * @return string
	 */
	public static function folder( $id ) {
		return self::valid_id( $id ) ? self::root() . '/' . $id : '';
	}

	/**
	 * Whether a text has the form of a backup ID: date, time and twelve random characters.
	 *
	 * @param string $id Text.
	 * @return bool
	 */
	public static function valid_id( $id ) {
		return is_string( $id ) && (bool) preg_match( '/^[0-9]{8}-[0-9]{6}-[a-z0-9]{12}$/', $id );
	}

	/**
	 * Connection to the database for the engine.
	 *
	 * @return APG_Multisite_Backup_Db
	 */
	private static function db() {
		return new APG_Multisite_Backup_Db();
	}

	/**
	 * Creates the folder of the backups with its protections and the emergency restore.
	 *
	 * @return bool
	 */
	public static function prepare_root() {
		$root = self::root();
		if ( ! wp_mkdir_p( $root ) ) {
			return false;
		}

		// Apache and LiteSpeed: nothing is served from here.
		$htaccess = "# APG Multisite Suite\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
		$files = array(
			'.htaccess'  => $htaccess,
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<location path=\".\">\n\t\t<system.webServer>\n\t\t\t<security>\n\t\t\t\t<requestFiltering>\n\t\t\t\t\t<hiddenSegments>\n\t\t\t\t\t\t<add segment=\"motor.php\" />\n\t\t\t\t\t</hiddenSegments>\n\t\t\t\t</requestFiltering>\n\t\t\t</security>\n\t\t</system.webServer>\n\t</location>\n</configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $root . '/' . $name;
			// The .htaccess the plugin wrote is brought up to date (from the free version to the Pro
			// one, it must let the emergency restore through); one written by hand is left alone.
			$ours = '.htaccess' === $name && file_exists( $path ) && 0 === strpos( (string) file_get_contents( $path ), '# APG Multisite Suite' ) && file_get_contents( $path ) !== $content; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of a folder of the plugin.
			if ( ( $ours || ! file_exists( $path ) ) && false === file_put_contents( $path, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Protection files of a folder of the plugin.
				return false;
			}
		}


		return true;
	}


	/**
	 * Days a backup is kept.
	 *
	 * @return int
	 */
	private static function keep_days() {
		/**
		 * Days a backup of the database is kept.
		 *
		 * @since 0.1.0
		 *
		 * @param int $days Days. 7 by default.
		 */
		return max( 1, (int) apply_filters( 'apg_multisite_backup_days', self::KEEP_DAYS ) );
	}



	/**
	 * Structure of a table, as a backup or a package keeps it: its CREATE TABLE, its columns (the
	 * binary ones apart), the unique key its rows are read by and the rows of a batch.
	 *
	 * @param string $table Table.
	 * @param int    $n     Position of the table, which names its data files.
	 * @return array|null Null when the table cannot be read.
	 */
	public static function describe_table( $table, $n ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Structure of the tables of the installation, names from the database itself.
		$quoted = APG_Multisite_Backup_Engine::quote( $table );
		$create = $wpdb->get_row( "SHOW CREATE TABLE {$quoted}", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Reads the structure, changes nothing.
		$fields = (array) $wpdb->get_results( "SHOW COLUMNS FROM {$quoted}", ARRAY_A );
		$keys   = (array) $wpdb->get_results( "SHOW KEYS FROM {$quoted} WHERE Non_unique = 0", ARRAY_A );
		$length = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT AVG_ROW_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $create || ! $fields ) {
			return null;
		}

		$columns = array();
		$hex     = array();
		$types   = array();
		foreach ( $fields as $field ) {
			// Generated columns are computed by the database: they cannot be written. Not those
			// with a computed default (DEFAULT_GENERATED, a CURRENT_TIMESTAMP): they hold data.
			if ( preg_match( '/\b(VIRTUAL|STORED) GENERATED\b/i', (string) $field['Extra'] ) ) {
				continue;
			}
			$columns[]                = $field['Field'];
			$types[ $field['Field'] ] = strtolower( (string) $field['Type'] );
			if ( preg_match( '/^(tinyblob|blob|mediumblob|longblob|binary|varbinary|bit|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection)/i', (string) $field['Type'] ) ) {
				$hex[] = $field['Field'];
			}
		}

		/*
		 * The rows are read from the last one read, by a unique key (the primary one, or a
		 * unique one with no empty column), whatever its columns: a page number would skip or
		 * repeat rows while the website keeps writing. Only a table without any unique key is
		 * read in pages, and there a repeated row cannot break the restore.
		 */
		$indexes  = array();
		$nullable = wp_list_pluck( $fields, 'Null', 'Field' );
		foreach ( $keys as $part ) {
			$indexes[ $part['Key_name'] ][ (int) $part['Seq_in_index'] ] = $part['Column_name'];
		}
		$order = array();
		foreach ( $indexes as $name => $parts ) {
			ksort( $parts );
			$parts = array_values( $parts );
			$ok    = ! array_diff( $parts, $columns );
			foreach ( $parts as $part ) {
				$ok = $ok && isset( $nullable[ $part ] ) && 'NO' === $nullable[ $part ];
			}
			if ( $ok && ( 'PRIMARY' === $name || ! $order ) ) {
				$order = $parts;
			}
		}

		return array(
			'n'       => $n,
			'create'  => (string) $create[1],
			'fks'     => APG_Multisite_Backup_Engine::foreign_keys( (string) $create[1] ),
			'columns' => $columns,
			'hex'     => $hex,
			'order'   => $order,
			// Rows of a batch: about 4 MB of them, between 20 and BATCH.
			'batch'   => max( 20, min( self::BATCH, (int) floor( 4 * MB_IN_BYTES / max( 1, $length ) ) ) ),
			'chunks'  => 0,
			'rows'    => 0,
		);
	}




	/**
	 * Reads the next rows of a table, from the last one read by its unique key, or by pages when
	 * it has none.
	 *
	 * @param array $table  Table of the manifest (see describe_table()); its optional where is a
	 *                      condition, already prepared, the rows must meet.
	 * @param array $cursor Where the reading is: last (values of the key of the last row read) or
	 *                      offset.
	 * @param int   $limit  Rows.
	 * @return array[]|WP_Error Rows, column => value.
	 */
	public static function select_rows( array $table, array $cursor, $limit ) {
		global $wpdb;

		$limit   = max( 1, (int) $limit );
		$columns = implode( ',', array_map( array( 'APG_Multisite_Backup_Engine', 'quote' ), $table['columns'] ) );
		$from    = APG_Multisite_Backup_Engine::quote( self::table_name( $table ) );
		// A package reads only some rows of a table (the users of the sites it carries).
		$filter = ! empty( $table['where'] ) ? (string) $table['where'] : '';
		$order  = (array) $table['order'];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Rows of a table of the installation, names from the database itself, values escaped by value_of().
		if ( $order ) {
			$keys  = implode( ',', array_map( array( 'APG_Multisite_Backup_Engine', 'quote' ), $order ) );
			$where = '';
			if ( is_array( $cursor['last'] ) && count( $cursor['last'] ) === count( $order ) ) {
				$last = array();
				foreach ( array_values( $order ) as $position => $column ) {
					$last[] = self::value_of( $cursor['last'][ $position ], in_array( $column, $table['hex'], true ) );
				}
				$where = " WHERE ({$keys}) > (" . implode( ',', $last ) . ')';
			}
			if ( '' !== $filter ) {
				$where = ( '' === $where ? ' WHERE ' : $where . ' AND ' ) . '(' . $filter . ')';
			}
			$rows = $wpdb->get_results( "SELECT {$columns} FROM {$from}{$where} ORDER BY {$keys} LIMIT {$limit}", ARRAY_A );
		} else {
			$offset = isset( $cursor['offset'] ) ? (int) $cursor['offset'] : 0;
			$where  = '' !== $filter ? ' WHERE (' . $filter . ')' : '';
			$rows   = $wpdb->get_results( "SELECT {$columns} FROM {$from}{$where} LIMIT {$limit} OFFSET {$offset}", ARRAY_A );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'read', $wpdb->last_error );
		}

		return (array) $rows;
	}

	/**
	 * A value of a row, written for SQL.
	 *
	 * @param string|null $value Value, as the database gave it.
	 * @param bool        $hex   Whether it is binary data.
	 * @return string
	 */
	private static function value_of( $value, $hex ) {
		global $wpdb;
		if ( null === $value ) {
			return 'NULL';
		}
		if ( $hex ) {
			return '' === $value ? "''" : '0x' . bin2hex( $value );
		}
		return "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $value ) ) . "'";
	}

	/**
	 * Name of a table of the manifest.
	 *
	 * @param array $table Table of the manifest.
	 * @return string
	 */
	private static function table_name( array $table ) {
		return (string) preg_replace( '/^CREATE TABLE `([^`]+)`.*$/s', '$1', $table['create'] );
	}


	/**
	 * Every backup, newest first.
	 *
	 * @return array[] Manifests, without the structure of the tables.
	 */
	public static function all() {
		$backups = array();
		foreach ( (array) glob( self::root() . '/*', GLOB_ONLYDIR ) as $folder ) {
			$id = basename( (string) $folder );
			if ( ! self::valid_id( $id ) ) {
				continue;
			}
			$manifest = APG_Multisite_Backup_Engine::read( $folder . '/manifiesto.php' );
			if ( ! is_array( $manifest ) ) {
				continue;
			}
			unset( $manifest['tables'] );
			$manifest['tables_count'] = count( $manifest['order'] );
			unset( $manifest['order'] );
			$backups[ $id ] = $manifest;
		}
		uasort(
			$backups,
			function ( $a, $b ) {
				return (int) $b['created'] - (int) $a['created'];
			}
		);

		return $backups;
	}

	/**
	 * Deletes a backup, and the tables a restore of it left halfway.
	 *
	 * @param string $id Backup ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		$folder = self::folder( $id );
		if ( '' === $folder || ! is_dir( $folder ) ) {
			return false;
		}
		$engine = new APG_Multisite_Backup_Engine( $folder, self::db() );
		if ( ! $engine->lock() ) {
			return false;
		}
		$engine->abandon();
		$engine->unlock();

		/*
		 * With what is inside its folders: the uploads an import of a package replaced are kept in
		 * one of them, and a backup that only lost its loose files was never deleted, nor purged.
		 * A link is removed as a link, never followed.
		 */
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Emptied folder of a backup.
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}

		return @rmdir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Emptied folder of a backup.
	}

	/**
	 * Deletes the backups older than the days they are kept, and those left unfinished. Daily.
	 */
	public static function purge() {
		$days = self::keep_days();
		foreach ( self::all() as $id => $backup ) {
			$age = time() - (int) $backup['created'];
			if ( ( 'complete' === $backup['status'] && $age > $days * DAY_IN_SECONDS ) || ( 'complete' !== $backup['status'] && $age > DAY_IN_SECONDS ) ) {
				self::delete( $id );
			}
		}
	}






















}
