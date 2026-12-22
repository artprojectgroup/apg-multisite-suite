<?php
/**
 * Files of the backups and packages, and restoration of a backup of the database.
 *
 * This is the part of the backups that also runs without WordPress: in the Pro version, the
 * emergency link loads a copy of this file when the website is too broken to open its
 * administration. So it uses no function of WordPress, only PHP and the connection it is given.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the files of a backup and puts its tables back.
 *
 * Nothing is replaced until every table of the backup has been rebuilt beside the live ones, under
 * a work name: until then the website keeps working with what it has, and a restore cut off
 * halfway changes nothing. The last step swaps them all in one RENAME, which the database does
 * at once, and then drops what was left over (the old tables and those created after the backup),
 * puts the foreign keys back and writes wp-config.php and .htaccess as they were.
 */
final class APG_Multisite_Backup_Engine {

	/**
	 * First line of every data file: whoever asks for it through the web gets nothing.
	 */
	const HEADER = "<?php exit; ?>\n";

	/**
	 * Prefix, after the prefix of the tables, of the tables being rebuilt.
	 */
	const REBUILT = 'apgr_';

	/**
	 * Prefix, after the prefix of the tables, of the tables replaced in the swap.
	 */
	const REPLACED = 'apgo_';

	/**
	 * Work tables of the plugin, never part of a backup: the copies of the jobs, the tables of a
	 * restore and the unpacked packages.
	 */
	const WORK = array( 'apgtmp_', 'apgold_', 'apgbak_', 'apgr_', 'apgo_', 'apgimp', 'apgdel_', 'apgmsanon' );

	/**
	 * Folder of a backup where an import of a package keeps the uploads it replaces.
	 */
	const KEPT_FILES = 'ficheros-anteriores';

	/**
	 * List, in the folder of a backup, of the uploads an import of a package added or replaced.
	 */
	const IMPORTED_FILES = 'ficheros-importados.php';

	/**
	 * Folder of the backup.
	 *
	 * @var string
	 */
	private $folder;

	/**
	 * Connection: an object with query( $sql ) returning a bool, col( $sql ) returning the first
	 * column of the rows and error() returning the last error.
	 *
	 * @var object
	 */
	private $db;

	/**
	 * Lock of the backup, held while a step works on it.
	 *
	 * @var resource|null
	 */
	private $lock = null;

	/**
	 * Engine of one backup.
	 *
	 * @param string $folder Folder of the backup.
	 * @param object $db     Connection (see $db).
	 */
	public function __construct( $folder, $db ) {
		$this->folder = rtrim( $folder, '/\\' );
		$this->db     = $db;
	}

	/**
	 * Reads a data file: its header, then its value, compressed or not.
	 *
	 * @param string $file       File.
	 * @param bool   $compressed Whether the value is compressed.
	 * @return mixed|null Null when it cannot be read.
	 */
	public static function read( $file, $compressed = false ) {
		$raw = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file of the backup, also read without WordPress.
		if ( false === $raw || 0 !== strncmp( $raw, self::HEADER, strlen( self::HEADER ) ) ) {
			return null;
		}
		$raw = substr( $raw, strlen( self::HEADER ) );
		if ( $compressed ) {
			$raw = gzuncompress( $raw );
			if ( false === $raw ) {
				return null;
			}
		}
		// Only arrays and scalars: a backup never holds objects.
		$value = unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Data written by the plugin itself, without objects.

		return false === $value && 'b:0;' !== $raw ? null : $value;
	}

	/**
	 * Writes a data file whole or not at all: a temporary file first, renamed over the old one.
	 *
	 * @param string $file       File.
	 * @param mixed  $value      Value.
	 * @param bool   $compressed Whether to compress it.
	 * @return bool
	 */
	public static function write( $file, $value, $compressed = false ) {
		$raw = serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Binary safe, unlike JSON, for the rows of the database.
		if ( $compressed ) {
			$raw = gzcompress( $raw, 6 );
		}
		$temporary = $file . '.' . getmypid() . '.tmp';
		if ( false === file_put_contents( $temporary, self::HEADER . $raw ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A local file of the backup, also written without WordPress.
			return false;
		}

		return rename( $temporary, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replaces the file in one operation.
	}

	/**
	 * Manifest of the backup.
	 *
	 * @return array|null
	 */
	public function manifest() {
		$manifest = self::read( $this->folder . '/manifiesto.php' );
		return is_array( $manifest ) ? $manifest : null;
	}

	/**
	 * Quotes a table or column name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function quote( $name ) {
		return '`' . str_replace( '`', '', (string) $name ) . '`';
	}

	/**
	 * Escapes a text for a LIKE pattern of the database.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	/**
	 * Tables of this installation in the database: the base tables whose name starts with its
	 * prefix, without the work tables of the plugin and without those of another WordPress that
	 * shares the database with a longer prefix (wp_shop_ next to wp_: it has its own posts and
	 * options tables).
	 *
	 * @param object $db     Connection.
	 * @param string $prefix Prefix of the tables.
	 * @return string[]
	 */
	public static function tables( $db, $prefix ) {
		$all = (array) $db->col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE '" . self::like( $prefix ) . "%'" );
		$all = array_map( 'strval', $all );

		$others = array();
		foreach ( $all as $table ) {
			if ( 'options' !== substr( $table, -7 ) ) {
				continue;
			}
			$candidate = substr( $table, 0, -7 );
			$rest      = substr( $candidate, strlen( $prefix ) );
			// The prefix itself and the prefixes of the sites of a network (wp_2_) are this one.
			if ( '' === $rest || preg_match( '/^[0-9]+_$/', $rest ) ) {
				continue;
			}
			if ( in_array( $candidate . 'posts', $all, true ) ) {
				$others[] = $candidate;
			}
		}

		$own = array();
		foreach ( $all as $table ) {
			$skip = false;
			foreach ( self::WORK as $work ) {
				if ( 0 === strpos( $table, $prefix . $work ) ) {
					$skip = true;
				}
			}
			foreach ( $others as $other ) {
				if ( 0 === strpos( $table, $other ) ) {
					$skip = true;
				}
			}
			if ( ! $skip ) {
				$own[] = $table;
			}
		}
		sort( $own );

		return $own;
	}

	/**
	 * Takes the lock of the backup: one step at a time works on it, from the administration or
	 * from the emergency link. The system releases it if the request dies.
	 *
	 * @return bool
	 */
	public function lock() {
		$handle = fopen( $this->folder . '/bloqueo.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A lock file, also used without WordPress.
		if ( ! $handle || ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			if ( $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
			}
			return false;
		}
		$this->lock = $handle;

		return true;
	}

	/**
	 * Releases the lock.
	 */
	public function unlock() {
		if ( $this->lock ) {
			flock( $this->lock, LOCK_UN );
			fclose( $this->lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See lock().
			$this->lock = null;
		}
	}



	/**
	 * Name of the work table of a table of the backup.
	 *
	 * @param array $manifest Manifest.
	 * @param int   $index    Position of the table.
	 * @param bool  $replaced The table replaced in the swap instead of the one being rebuilt.
	 * @return string
	 */
	private static function work_name( array $manifest, $index, $replaced = false ) {
		// The end of the ID of the backup: two backups never share their work tables.
		return $manifest['prefix'] . ( $replaced ? self::REPLACED : self::REBUILT ) . substr( (string) $manifest['id'], -6 ) . '_' . (int) $index;
	}





	/**
	 * CREATE TABLE of a table under its work name, without its foreign keys: their names are
	 * unique in the database and the live table still has them. They come back after the swap.
	 *
	 * @param string $create CREATE TABLE of the table.
	 * @param string $name   Work name.
	 * @return string
	 */
	public static function create_statement( $create, $name ) {
		$create = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE ' . self::quote( $name ), (string) $create, 1 );

		// One definition per line, as the database writes them: the lines of the foreign keys go,
		// and the definition left last loses its comma.
		$lines = array_values(
			array_filter(
				explode( "\n", $create ),
				function ( $line ) {
					return ! preg_match( '/^\s*CONSTRAINT `[^`]+` FOREIGN KEY /', $line );
				}
			)
		);
		$count = count( $lines );
		for ( $i = 1; $i < $count; $i++ ) {
			if ( 0 === strpos( ltrim( $lines[ $i ] ), ')' ) ) {
				$lines[ $i - 1 ] = rtrim( $lines[ $i - 1 ], ', ' );
				break;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Foreign keys of a CREATE TABLE.
	 *
	 * @param string $create CREATE TABLE.
	 * @return string[] Clauses "CONSTRAINT `name` FOREIGN KEY …".
	 */
	public static function foreign_keys( $create ) {
		preg_match_all( '/CONSTRAINT `[^`]+` FOREIGN KEY [^\n]*/', (string) $create, $found );
		return array_map(
			function ( $clause ) {
				return rtrim( trim( $clause ), ',' );
			},
			$found[0]
		);
	}







	/**
	 * Drops the work tables of a restore that will not go on (the backup is being deleted).
	 */
	public function abandon() {
		$manifest = $this->manifest();
		if ( ! $manifest ) {
			return;
		}
		foreach ( array_keys( array_values( $manifest['order'] ) ) as $index ) {
			$this->db->query( 'DROP TABLE IF EXISTS ' . self::quote( self::work_name( $manifest, $index ) ) );
		}
	}
}
