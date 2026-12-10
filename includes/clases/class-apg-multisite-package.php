<?php
/**
 * Packages: the export of one or more sites, and their unpacking before an import.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes and unpacks the packages of the plugin.
 *
 * A package is always a network of one or more sites: a single installation is a network of one,
 * its main site. So the same package moves a site from a single installation to another, into a
 * network, out of a network, or several sites from one network to another; what changes is where
 * each site lands, and the importer decides it from the manifest.
 *
 * The package is a tar archive, built across as many requests as it takes:
 *
 * - apg-package.txt, first, says what the archive is.
 * - database/{table}-{chunk}.dat, the rows of every table: a list of rows, each one the list of its
 *   values in the order of the columns of the manifest, serialized and compressed. Rows are data,
 *   never SQL: the importer writes them with its own statements, so a package from somewhere else
 *   cannot run anything in the database that receives it.
 * - files/{site}/{path}, the uploads of every site, relative to its uploads folder wherever they
 *   live on the source (with the shared media of the plugin, an attachment of a site can live in
 *   the folder of another one).
 * - apg-package.json, last, the manifest: the source, its sites, the structure of every table with
 *   the checksum of each chunk, and the counts of rows and files.
 *
 * Unpacking loads the tables under a work prefix of their own ({prefix}apgimp{xxxx}_): every site
 * under s{site}_ and the global tables under g_. wp_2_posts becomes wp_apgimpab12_s2_posts, the
 * posts of a main site or of a single installation (wp_posts) wp_apgimpab12_s1_posts, and wp_users
 * wp_apgimpab12_g_users. Every site looks the same, wherever it comes from, and the import moves
 * each one to where it lands.
 */
final class APG_Multisite_Package {

	/**
	 * Name of the format, in the manifest.
	 */
	const FORMAT = 'apg-multisite-package';

	/**
	 * Version of the format. A package can be imported by any version of the plugin with the same
	 * version of the format or a newer one.
	 */
	const VERSION = 1;

	/**
	 * Folder of the packages, inside wp-content.
	 */
	const FOLDER = 'apg-multisite-paquetes';

	/**
	 * Entries of the package with a fixed name.
	 */
	const MARKER   = 'apg-package.txt';
	const MANIFEST = 'apg-package.json';

	/**
	 * Prefix, after the prefix of the tables, of the unpacked tables.
	 */
	const WORK_PREFIX = 'apgimp';

	/**
	 * Days a package is kept on the server.
	 */
	const KEEP_DAYS = 7;

	/**
	 * Biggest data chunk accepted when unpacking, and biggest manifest.
	 */
	const MAX_CHUNK    = 67108864;
	const MAX_MANIFEST = 52428800;

	/**
	 * Names, without the prefix, of the global tables of WordPress and of the plugin: a table of a
	 * site never ends like them.
	 */
	const GLOBAL_SUFFIXES = array( 'users', 'usermeta', 'blogs', 'blogmeta', 'blog_versions', 'registration_log', 'signups', 'site', 'sitemeta', 'sitecategories', 'apg_multisite_translations', 'apg_multisite_log' );

	/**
	 * Files of the uploads that are never unpacked: code the web server would run.
	 */
	const BLOCKED_EXTENSIONS = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'cgi', 'pl', 'py', 'sh', 'asp', 'aspx', 'jsp', 'shtml' );
	const BLOCKED_NAMES      = array( '.htaccess', '.user.ini', 'php.ini', 'web.config' );

	/**
	 * Registers the hooks.
	 */
	public static function boot() {
		add_action( APG_Multisite_Backup::PURGE_HOOK, array( __CLASS__, 'purge' ) );
	}




	/**
	 * Capability that makes and imports packages.
	 *
	 * @return string
	 */
	public static function capability() {
		return APG_Multisite_Backup::capability();
	}

	/**
	 * Whether this installation can export several sites, or the whole network, in one package.
	 * One site is always exported (a single installation has only one): several, only with the
	 * Pro version and its license.
	 *
	 * @return bool
	 */
	public static function can_export_many() {
		$can = false;
		return $can;
	}

	/**
	 * Folder of the packages.
	 *
	 * @return string
	 */
	public static function root() {
		return untrailingslashit( WP_CONTENT_DIR ) . '/' . self::FOLDER;
	}

	/**
	 * Name of a package on disk: its name with a secret, so its address cannot be guessed where
	 * the server ignores the .htaccess of the folder (nginx), not even from a download link, which
	 * shows the ID of the folder and the name of the package but never the secret.
	 *
	 * @param array $state State of the package.
	 * @return string
	 */
	private static function stored_name( array $state ) {
		$name = (string) $state['name'];

		return empty( $state['secret'] ) ? $name : preg_replace( '/\.tar$/', '', $name ) . '-' . $state['secret'] . '.tar';
	}

	/**
	 * Biggest size a compressed block of a package or of a backup may expand to in memory: what
	 * this request can still hold, with room for working on it, and never more than 256 MB.
	 *
	 * @return int Bytes.
	 */
	public static function max_expanded() {
		$cap   = 256 * MB_IN_BYTES;
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit > 0 ) {
			$cap = (int) min( $cap, max( 8 * MB_IN_BYTES, ( $limit - memory_get_usage() ) / 3 ) );
		}

		return $cap;
	}

	/**
	 * Expands compressed data a little at a time, and gives up as soon as it grows beyond a size:
	 * the length gzuncompress() and gzinflate() take is a hint for their buffer, not a limit.
	 *
	 * @param string $data     Compressed data.
	 * @param int    $encoding ZLIB_ENCODING_DEFLATE (gzcompress) or ZLIB_ENCODING_RAW (gzdeflate).
	 * @param int    $max      Biggest size accepted, in bytes.
	 * @return string|false False when it is damaged or bigger.
	 */
	public static function inflate( $data, $encoding, $max ) {
		$context = function_exists( 'inflate_init' ) ? @inflate_init( $encoding ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failure is returned.
		if ( ! $context ) {
			return false;
		}
		$out    = '';
		$length = strlen( (string) $data );
		// 16 KB in: at most some 16 MB out at a time, the most deflate can expand them.
		for ( $offset = 0; $offset < $length; $offset += 16384 ) {
			$last  = $offset + 16384 >= $length;
			$piece = @inflate_add( $context, substr( $data, $offset, 16384 ), $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failure is returned.
			if ( false === $piece ) {
				return false;
			}
			$out .= $piece;
			if ( strlen( $out ) > $max ) {
				return false;
			}
		}

		return ZLIB_STREAM_END === inflate_get_status( $context ) ? $out : false;
	}

	/**
	 * Name a package is downloaded with: without its secret.
	 *
	 * @param string $file Package on disk.
	 * @return string
	 */
	public static function download_name( $file ) {
		return (string) preg_replace( '/-[a-z0-9]{20}\.tar$/', '.tar', basename( (string) $file ) );
	}

	/**
	 * Folder of a package or of an unpacking, '' when the ID is not one.
	 *
	 * @param string $id ID.
	 * @return string
	 */
	public static function folder( $id ) {
		return APG_Multisite_Backup::valid_id( $id ) ? self::root() . '/' . $id : '';
	}

	/**
	 * Creates the folder of the packages, closed to the web.
	 *
	 * @return bool
	 */
	private static function prepare_root() {
		$root = self::root();
		if ( ! wp_mkdir_p( $root ) ) {
			return false;
		}
		$files = array(
			'.htaccess'  => "# APG Multisite Suite\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $root . '/' . $name ) && false === file_put_contents( $root . '/' . $name, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Protection files of a folder of the plugin.
				return false;
			}
		}

		return true;
	}

	/**
	 * Creates the folder of the packages, closed to the web, if it is not there.
	 *
	 * @return bool
	 */
	public static function root_ready() {
		return self::prepare_root();
	}

	/**
	 * Creates the folder of a new package or unpacking.
	 *
	 * @return string|WP_Error ID.
	 */
	public static function new_folder() {
		if ( ! self::prepare_root() ) {
			return self::folder_error();
		}
		$id = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 12, false ) );
		if ( ! wp_mkdir_p( self::folder( $id ) ) ) {
			return self::folder_error();
		}
		file_put_contents( self::folder( $id ) . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Protection file.

		return $id;
	}

	/**
	 * Error of a folder of the packages that cannot be written.
	 *
	 * @return WP_Error
	 */
	private static function folder_error() {
		return new WP_Error( 'folder', __( 'The folder of the packages cannot be created in wp-content. Give the web server permission to write there.', 'apg-multisite-suite' ) );
	}

	/**
	 * State of a package or of an unpacking.
	 *
	 * @param string $id ID.
	 * @return array|null
	 */
	public static function state( $id ) {
		$folder = self::folder( $id );
		$state  = '' !== $folder ? APG_Multisite_Backup_Engine::read( $folder . '/estado.php' ) : null;

		return is_array( $state ) ? $state : null;
	}

	/**
	 * Saves the state of a package or of an unpacking.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	public static function save( array $state ) {
		return APG_Multisite_Backup_Engine::write( self::folder( $state['id'] ) . '/estado.php', $state );
	}

	/**
	 * Lock of a package or of an unpacking: one step at a time works on it.
	 *
	 * @param string $id ID.
	 * @return APG_Multisite_Backup_Engine|null The engine that holds the lock, null when it is busy.
	 */
	public static function lock( $id ) {
		$engine = new APG_Multisite_Backup_Engine( self::folder( $id ), new APG_Multisite_Backup_Db() );

		return $engine->lock() ? $engine : null;
	}

	/**
	 * Result of a step.
	 *
	 * @param array  $state State.
	 * @param string $step  What was being done.
	 * @param string $error Error.
	 * @return array done, total, remaining, step and error.
	 */
	public static function result( array $state, $step = '', $error = '' ) {
		$total = max( 1, (int) $state['units'] );
		$done  = 'complete' === $state['status'];

		return array(
			'done'      => $done,
			'total'     => $total,
			'remaining' => $done ? 0 : max( 1, $total - (int) $state['units_done'] ),
			'step'      => (string) $step,
			'error'     => (string) $error,
		);
	}

	/*
	 * ---------------------------------------------------------------------------------------------
	 * Export.
	 * ---------------------------------------------------------------------------------------------
	 */

	/**
	 * Starts a package: its folder, its state and the plan of what it carries. The tables and the
	 * files are written afterwards, step by step (see export_step()).
	 *
	 * @param int[] $sites Sites of the network to carry; empty, every site. Ignored on a single
	 *                     installation.
	 * @param array $args  files (bool, default true): whether it carries the uploads.
	 * @return string|WP_Error ID.
	 */
	public static function start_export( array $sites = array(), array $args = array() ) {
		$args  = wp_parse_args(
			$args,
			array(
				'files' => true,
				'after' => 'keep',
			)
		);
		$after = is_multisite() && in_array( $args['after'], array( 'archive', 'delete' ), true ) ? $args['after'] : 'keep';

		$all_sites = is_multisite() ? array_map(
			'intval',
			get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		) : array( 1 );
		$main      = is_multisite() ? (int) get_main_site_id() : 1;
		$sites     = array_values( array_unique( array_filter( array_map( 'intval', $sites ) ) ) );
		// One site of a network, or a single installation: several sites need the Pro version.
		if ( is_multisite() && 1 !== count( $sites ) && ! self::can_export_many() ) {
			$message = __( 'Choose one site of the network to export.', 'apg-multisite-suite' );
			return new WP_Error( 'sites', $message );
		}
		if ( ! is_multisite() || ! $sites ) {
			$sites = $all_sites;
		}
		if ( array_diff( $sites, $all_sites ) ) {
			return new WP_Error( 'site', __( 'Select a valid site.', 'apg-multisite-suite' ) );
		}
		sort( $sites );
		$whole = ! array_diff( $all_sites, $sites );

		// The sites can leave the network once they are in the package; never its main site.
		if ( 'keep' !== $after ) {
			if ( in_array( $main, $sites, true ) ) {
				return new WP_Error( 'main', __( 'The main site cannot be archived or deleted: choose the sites to export without it.', 'apg-multisite-suite' ) );
			}
			// WP-CLI runs as whoever runs the server: no user to ask.
			if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! current_user_can( 'delete' === $after ? 'delete_sites' : 'manage_sites' ) ) {
				return new WP_Error( 'forbidden', __( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ) );
			}
		}

		$tables = self::export_tables( $sites, $whole );
		if ( is_wp_error( $tables ) ) {
			return $tables;
		}

		$id = self::new_folder();
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$host  = (string) wp_parse_url( is_multisite() ? network_home_url() : home_url(), PHP_URL_HOST );
		$name  = sanitize_file_name( 'apg-multisite-' . $host . '-' . gmdate( 'Ymd-His' ) ) . '.tar';
		$order = array();
		$list  = array();
		$n     = 0;
		foreach ( $tables as $table => $site ) {
			$described = APG_Multisite_Backup::describe_table( $table, $n );
			if ( ! $described ) {
				continue;
			}
			$described['site']  = $site;
			$described['where'] = self::row_filter( $table, $sites, $whole );
			$described['sums']  = array();
			$list[ $table ]     = $described;
			$order[]            = $table;
			++$n;
		}

		$state = array(
			'id'         => $id,
			'type'       => 'export',
			'created'    => time(),
			'status'     => 'running',
			'message'    => '',
			'name'       => $name,
			'secret'     => strtolower( wp_generate_password( 20, false ) ),
			'bytes'      => 0,
			'phase'      => 'start',
			'sites'      => $sites,
			'whole'      => $whole,
			'with_files' => (bool) $args['files'],
			'after'      => $after,
			'left'       => array(),
			'order'      => $order,
			'tables'     => $list,
			'cursor'     => array(
				'index'  => 0,
				'last'   => null,
				'offset' => 0,
				'rows'   => 0,
			),
			'sources'    => $args['files'] ? self::file_sources( $sites, $main ) : array(),
			'source'     => 0,
			'position'   => 0,
			'attachment' => 0,
			'files'      => array(
				'total' => 0,
				'bytes' => 0,
				'sites' => array(),
			),
			'skipped'    => array(),
			'units'      => count( $order ) + count( $sites ) * 2 + 2,
			'units_done' => 0,
			'manifest'   => self::describe_source( $sites, $whole, $main ),
		);
		if ( ! self::save( $state ) ) {
			self::delete( $id );
			return self::folder_error();
		}

		return $id;
	}

	/**
	 * Tables a package carries, with the site each one belongs to (0: the global tables).
	 *
	 * @param int[] $sites Sites.
	 * @param bool  $whole Whether they are every site of the installation.
	 * @return array|WP_Error Table => site.
	 */
	private static function export_tables( array $sites, $whole ) {
		global $wpdb;

		$db = new APG_Multisite_Backup_Db();
		if ( ! is_multisite() ) {
			$result = array();
			foreach ( APG_Multisite_Backup_Engine::tables( $db, $wpdb->prefix ) as $table ) {
				$result[ $table ] = in_array( $table, array( $wpdb->users, $wpdb->usermeta ), true ) ? 0 : 1;
			}
			return $result;
		}

		$base   = $wpdb->base_prefix;
		$main   = (int) get_main_site_id();
		$global = self::global_tables();
		$all    = APG_Multisite_Backup_Engine::tables( $db, $base );
		$result = array();
		foreach ( $all as $table ) {
			if ( in_array( $table, $global, true ) ) {
				$suffix = substr( $table, strlen( $base ) );
				// A part of the network goes with its users and what links its sites; the rest of
				// the global tables only with the whole network.
				if ( $whole || in_array( $table, array( $wpdb->users, $wpdb->usermeta, APG_Multisite_Translations::table() ), true ) || 'blogmeta' === $suffix ) {
					$result[ $table ] = 0;
				}
				continue;
			}
			if ( preg_match( '/^' . preg_quote( $base, '/' ) . '([0-9]+)_/', $table, $match ) ) {
				// The tables of a deleted site belong to no site.
				if ( in_array( (int) $match[1], $sites, true ) ) {
					$result[ $table ] = (int) $match[1];
				}
				continue;
			}
			if ( in_array( $main, $sites, true ) ) {
				$result[ $table ] = $main;
			}
		}

		if ( ! array_filter( $result ) ) {
			return new WP_Error( 'tables', __( 'The tables of that site cannot be read.', 'apg-multisite-suite' ) );
		}

		return $result;
	}

	/**
	 * Global tables of the network: shared by every site, never part of one.
	 *
	 * @return string[]
	 */
	private static function global_tables() {
		global $wpdb;

		$global = array_merge( array( APG_Multisite_Translations::table(), APG_Multisite_Log::table() ), array_values( $wpdb->tables( 'global' ) ) );
		foreach ( array( 'blogmeta', 'blogs', 'blog_versions', 'registration_log', 'signups', 'site', 'sitemeta', 'sitecategories', 'users', 'usermeta' ) as $table ) {
			$global[] = $wpdb->base_prefix . $table;
		}

		/** This filter is documented in includes/modulos/clonador/class-apg-multisite-site-cloner-module.php */
		return array_values( array_unique( (array) apply_filters( 'apg_multisite_cloner_global_tables', $global ) ) );
	}

	/**
	 * Condition the rows of a global table meet to go with some sites of a network: the users who
	 * belong to them, and what links them. Nothing filtered when they are the whole installation.
	 *
	 * @param string $table Table.
	 * @param int[]  $sites Sites.
	 * @param bool   $whole Whether they are every site.
	 * @return string SQL, already prepared; '' for every row.
	 */
	private static function row_filter( $table, array $sites, $whole ) {
		global $wpdb;

		// Sessions and credentials never travel: they open a door in whoever imports them.
		$private = implode( ',', array_map( array( $wpdb, 'prepare' ), array_fill( 0, count( self::private_user_meta() ), '%s' ), self::private_user_meta() ) );
		if ( $whole || ! is_multisite() ) {
			return $wpdb->usermeta === $table && '' !== $private ? "`meta_key` NOT IN ( {$private} )" : '';
		}

		$ids  = implode( ',', array_map( 'intval', $sites ) );
		$keys = array();
		foreach ( $sites as $site ) {
			$keys[] = $wpdb->prepare( '%s', $wpdb->get_blog_prefix( $site ) . 'capabilities' );
		}
		$members = "SELECT apg_m.user_id FROM {$wpdb->usermeta} apg_m WHERE apg_m.meta_key IN (" . implode( ',', $keys ) . ')';

		if ( $wpdb->users === $table ) {
			return "`ID` IN ( {$members} )";
		}
		if ( $wpdb->usermeta === $table ) {
			/*
			 * Of the meta of those users, the global ones and those of the exported sites: their role
			 * or their settings on a site left out are not the package's to carry.
			 */
			$base   = $wpdb->base_prefix;
			$own    = array();
			$main   = false;
			foreach ( $sites as $site ) {
				if ( is_main_site( (int) $site ) ) {
					$main = true;
				} else {
					$own[] = (int) $site;
				}
			}
			$scoped = array();
			if ( $own ) {
				$scoped[] = $wpdb->prepare( '`meta_key` REGEXP %s', '^' . preg_quote( $base, '' ) . '(' . implode( '|', $own ) . ')_' );
			}
			if ( $main ) {
				// The keys of the main site carry the bare prefix.
				$scoped[] = $wpdb->prepare( '`meta_key` NOT REGEXP %s', '^' . preg_quote( $base, '' ) . '[0-9]+_' );
			}
			$scoped[] = $wpdb->prepare( '`meta_key` NOT LIKE %s', $wpdb->esc_like( $base ) . '%' );

			return "`user_id` IN ( {$members} ) AND ( " . implode( ' OR ', $scoped ) . ' )' . ( '' !== $private ? " AND `meta_key` NOT IN ( {$private} )" : '' );
		}
		if ( APG_Multisite_Translations::table() === $table || $wpdb->base_prefix . 'blogmeta' === $table ) {
			return "`blog_id` IN ( {$ids} )";
		}

		return '';
	}

	/**
	 * User meta that never goes into a package nor comes out of one: sessions and credentials.
	 *
	 * @return string[] Meta keys.
	 */
	public static function private_user_meta() {
		/**
		 * Filters the user meta that exporting and importing sites leave out, because they are
		 * sessions or credentials (application passwords, second factor keys…).
		 *
		 * @since 1.1.0
		 *
		 * @param string[] $keys Meta keys.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'apg_multisite_package_private_user_meta', array( 'session_tokens', '_application_passwords', '_two_factor_totp_key', '_two_factor_backup_codes' ) ) ) ) );
	}

	/**
	 * Folders whose files a package carries: the uploads of every site, where they are.
	 *
	 * @param int[] $sites Sites.
	 * @param int   $main  Main site.
	 * @return array[] site, base (folder) and skip (folders inside it that are not of the site).
	 */
	private static function file_sources( array $sites, $main ) {
		$sources = array();
		foreach ( $sites as $site ) {
			$uploads = self::site_uploads( $site );
			if ( '' === $uploads['dir'] || ! is_dir( $uploads['dir'] ) ) {
				continue;
			}
			// The backups of the clones (also under their name before 0.3.0) are not content.
			$skip = array( APG_Multisite_Clone_Jobs::FILES_FOLDER, 'apg-linked-copias' );
			// The uploads of the main site hold the folders of the other sites.
			if ( is_multisite() && $site === $main ) {
				$skip[] = 'sites';
			}
			/**
			 * Filters the folders of the uploads of a site that a package leaves out.
			 *
			 * @since 1.0.0
			 *
			 * @param string[] $skip Folders, relative to the uploads folder of the site.
			 * @param int      $site Site.
			 */
			$skip      = (array) apply_filters( 'apg_multisite_package_skipped_folders', $skip, $site );
			$skip      = array_map(
				function ( $folder ) use ( $uploads ) {
					return $uploads['dir'] . '/' . trim( (string) $folder, '/' );
				},
				array_filter( $skip )
			);
			$sources[] = array(
				'site' => $site,
				'base' => $uploads['dir'],
				'skip' => $skip,
			);
		}

		return $sources;
	}

	/**
	 * Uploads folder of a site, its own one: with the shared media of the plugin a site uploads to
	 * the folder of the main site, but its own is still where its own files are.
	 *
	 * @param int $site Site.
	 * @return array dir and url, without trailing slash; shared_url too when the media is shared.
	 */
	private static function site_uploads( $site ) {
		if ( is_multisite() && APG_Multisite_Media_Module::is_sharing() ) {
			$folders = APG_Multisite::instance()->get_module( 'media' )->get_folders( (int) $site );
			return array(
				'dir'        => $folders['own'],
				'url'        => $folders['own_url'],
				'shared_url' => $folders['shared_url'],
			);
		}

		if ( is_multisite() ) {
			switch_to_blog( (int) $site );
		}
		$uploads = wp_upload_dir( null, false );
		if ( is_multisite() ) {
			restore_current_blog();
		}

		return array(
			'dir'        => untrailingslashit( (string) $uploads['basedir'] ),
			'url'        => untrailingslashit( (string) $uploads['baseurl'] ),
			'shared_url' => '',
		);
	}

	/**
	 * What the manifest says about the source: its environment, the network and every site.
	 *
	 * @param int[] $sites Sites.
	 * @param bool  $whole Whether they are every site.
	 * @param int   $main  Main site.
	 * @return array
	 */
	private static function describe_source( array $sites, $whole, $main ) {
		global $wpdb, $wp_version;

		$described = array();
		foreach ( $sites as $site ) {
			if ( is_multisite() ) {
				switch_to_blog( $site );
				$details = get_site( $site );
			}
			$theme       = wp_get_theme();
			$uploads     = self::site_uploads( $site );
			$described[] = array(
				'id'       => (int) $site,
				'main'     => $site === $main,
				'domain'   => is_multisite() ? (string) $details->domain : (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'path'     => is_multisite() ? (string) $details->path : trailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ),
				'home'     => (string) get_option( 'home' ),
				'siteurl'  => (string) get_option( 'siteurl' ),
				'title'    => (string) get_option( 'blogname' ),
				'locale'   => (string) get_locale(),
				'prefix'   => $wpdb->get_blog_prefix( $site ),
				'public'   => (int) get_option( 'blog_public', 1 ),
				'uploads'  => array(
					'url'        => $uploads['url'],
					'shared_url' => $uploads['shared_url'],
				),
				'theme'    => array(
					'stylesheet' => (string) get_stylesheet(),
					'template'   => (string) get_template(),
					'name'       => (string) $theme->get( 'Name' ),
				),
				'plugins'  => array_values( (array) get_option( 'active_plugins', array() ) ),
				'staging'  => is_multisite() && class_exists( 'APG_Multisite_Site_Cloner_Module' ) && APG_Multisite_Site_Cloner_Module::is_staging( $site ),
				'archived' => is_multisite() && ! empty( $details->archived ) && '0' !== (string) $details->archived,
			);
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}

		$network = null;
		if ( is_multisite() ) {
			$current = get_network();
			$network = array(
				'domain'       => (string) $current->domain,
				'path'         => (string) $current->path,
				'subdomain'    => is_subdomain_install(),
				'plugins'      => array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ),
				'super_admins' => array_values( array_filter( (array) get_super_admins(), 'is_string' ) ),
				'shared_media' => APG_Multisite_Media_Module::is_sharing(),
			);
		}

		return array(
			'format'      => self::FORMAT,
			'version'     => self::VERSION,
			'generator'   => array(
				'name'    => 'APG Multisite Suite',
				'version' => APG_MULTISITE_VERSION,
			),
			'environment' => array(
				'wordpress' => (string) $wp_version,
				'php'       => PHP_VERSION,
				'database'  => (string) $wpdb->db_server_info(),
				'charset'   => (string) $wpdb->charset,
				'collate'   => (string) $wpdb->collate,
			),
			'source'      => array(
				'url'       => is_multisite() ? get_home_url( $main, '/' ) : home_url( '/' ),
				'multisite' => is_multisite(),
				'prefix'    => $wpdb->base_prefix,
				'main_site' => $main,
				'whole'     => $whole,
				'network'   => $network,
			),
			'sites'       => $described,
		);
	}

	/**
	 * Writes the package for some seconds: the tables, then the files, then the manifest.
	 *
	 * @param string $id      ID.
	 * @param int    $seconds Time to work.
	 * @return array done, total, remaining, step and error.
	 */
	public static function export_step( $id, $seconds = 10 ) {
		$state = self::state( $id );
		if ( ! $state || 'export' !== $state['type'] ) {
			return array(
				'done'      => false,
				'total'     => 1,
				'remaining' => 1,
				'step'      => '',
				'error'     => 'id',
			);
		}
		if ( 'running' !== $state['status'] ) {
			return self::result( $state, '', 'complete' === $state['status'] ? '' : (string) $state['message'] );
		}
		$engine = self::lock( $id );
		if ( ! $engine ) {
			return self::result( $state, '', 'busy' );
		}
		// Read again under the lock: another request may have moved it on while this one waited, and
		// working from the copy read before would repeat a step that cannot be repeated.
		$state = self::state( $id );
		if ( ! $state || 'running' !== $state['status'] ) {
			$engine->unlock();
			if ( ! $state ) {
				return array(
					'done'      => false,
					'total'     => 1,
					'remaining' => 1,
					'step'      => '',
					'error'     => 'id',
					'backup'    => '',
					'key'       => '',
				);
			}
			return self::result( $state, '', 'complete' === $state['status'] ? '' : (string) $state['message'] );
		}

		@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Long step; some hosts forbid raising the limit, and then the step goes on with theirs.
		$path   = self::folder( $id ) . '/' . self::stored_name( $state ) . '.part';
		$handle = fopen( $path, file_exists( $path ) ? 'r+b' : 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The package being written.
		if ( ! $handle ) {
			$engine->unlock();
			return self::result( $state, '', self::folder_error()->get_error_message() );
		}
		// What a request that died left after the last state saved goes: it is written again.
		ftruncate( $handle, (int) $state['bytes'] );
		fseek( $handle, 0, SEEK_END );

		$started = microtime( true );
		$saved   = $started;
		$step    = '';
		$error   = '';
		while ( '' === $error && 'done' !== $state['phase'] && microtime( true ) - $started < $seconds ) {
			switch ( $state['phase'] ) {
				case 'start':
					$marker = "APG Multisite Suite package\nformat: " . self::VERSION . "\nhttps://artprojectgroup.es/tienda/apg-multisite-suite\n";
					if ( ! APG_Multisite_Tar::add_string( $handle, self::MARKER, $marker ) ) {
						$error = self::write_error();
						break;
					}
					$state['phase'] = 'tables';
					break;

				case 'tables':
					$step  = isset( $state['order'][ $state['cursor']['index'] ] ) ? $state['order'][ $state['cursor']['index'] ] : '';
					$error = self::export_rows( $state, $handle );
					break;

				case 'files':
					$step  = 'files';
					$error = self::export_files( $state, $handle, $started, $seconds );
					break;

				case 'media':
					$step  = 'files';
					$error = self::export_media( $state, $handle );
					break;

				case 'manifest':
					$step  = 'manifest';
					$error = self::export_manifest( $state, $handle );
					break;
			}
			$state['bytes'] = ftell( $handle );
			if ( microtime( true ) - $saved > 2 ) {
				fflush( $handle );
				self::save( $state );
				$saved = microtime( true );
			}
		}
		fflush( $handle );
		$state['bytes'] = ftell( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.

		if ( '' !== $error ) {
			$state['status']  = 'failed';
			$state['message'] = $error;
		} elseif ( 'done' === $state['phase'] ) {
			if ( rename( $path, self::folder( $id ) . '/' . self::stored_name( $state ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The finished package.
				$state['status']     = 'complete';
				$state['ended']      = time();
				$state['units_done'] = $state['units'];
				$left                = self::after_export( $state );
				if ( is_wp_error( $left ) ) {
					$state['message'] = $left->get_error_message();
				}
			} else {
				$state['status']  = 'failed';
				$state['message'] = self::write_error();
			}
		}
		self::save( $state );
		$engine->unlock();

		return self::result( $state, $step, (string) $state['message'] );
	}

	/**
	 * Takes the exported sites out of the network, when asked: archived (they can come back) or
	 * deleted. Only once the package is finished and its manifest can be read back whole.
	 *
	 * @param array $state State.
	 * @return true|WP_Error
	 */
	private static function after_export( array &$state ) {
		if ( empty( $state['after'] ) || 'keep' === $state['after'] ) {
			return true;
		}
		$path    = self::folder( $state['id'] ) . '/' . self::stored_name( $state );
		$checked = self::inspect( $path );
		if ( is_wp_error( $checked ) || (int) filesize( $path ) !== (int) $state['bytes'] ) {
			return new WP_Error( 'check', __( 'The package could not be checked, so the sites have been left in the network.', 'apg-multisite-suite' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		foreach ( $state['sites'] as $site ) {
			$site = (int) $site;
			if ( is_main_site( $site ) || ! get_site( $site ) ) {
				continue;
			}
			if ( 'delete' === $state['after'] ) {
				wpmu_delete_blog( $site, true );
			} else {
				update_blog_status( $site, 'archived', '1' );
			}
			$state['left'][] = $site;
		}

		return true;
	}

	/**
	 * Error of a package that cannot be written.
	 *
	 * @return string
	 */
	private static function write_error() {
		return __( 'The package could not be written: the disk may be full.', 'apg-multisite-suite' );
	}

	/**
	 * Writes the next batch of rows of the current table.
	 *
	 * @param array    $state  State.
	 * @param resource $handle Package.
	 * @return string Error, '' when there is none.
	 */
	private static function export_rows( array &$state, $handle ) {
		$index = (int) $state['cursor']['index'];
		if ( ! isset( $state['order'][ $index ] ) ) {
			$state['phase'] = $state['sources'] ? 'files' : 'manifest';
			return '';
		}

		$name  = $state['order'][ $index ];
		$table = &$state['tables'][ $name ];
		$limit = ! empty( $state['cursor']['rows'] ) ? (int) $state['cursor']['rows'] : (int) $table['batch'];
		$rows  = APG_Multisite_Backup::select_rows( $table, $state['cursor'], $limit );
		if ( is_wp_error( $rows ) ) {
			unset( $table );
			return $name . ': ' . $rows->get_error_message();
		}

		if ( ! $rows ) {
			unset( $table );
			$state['cursor'] = array(
				'index'  => $index + 1,
				'last'   => null,
				'offset' => 0,
				'rows'   => 0,
			);
			++$state['units_done'];
			return '';
		}

		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array_values( $row );
		}
		$raw  = serialize( $list ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Binary safe, unlike JSON, for the rows of the database.
		$data = gzcompress( $raw, 6 );
		if ( false === $data || ! APG_Multisite_Tar::add_string( $handle, 'database/' . (int) $table['n'] . '-' . (int) $table['chunks'] . '.dat', $data ) ) {
			unset( $table );
			return self::write_error();
		}
		$table['sums'][] = hash( 'sha256', $data );
		++$table['chunks'];
		$table['rows'] += count( $list );

		$order = (array) $table['order'];
		if ( $order ) {
			$last                    = end( $rows );
			$state['cursor']['last'] = array();
			foreach ( $order as $column ) {
				$state['cursor']['last'][] = $last[ $column ];
			}
		} else {
			$state['cursor']['offset'] = (int) $state['cursor']['offset'] + count( $list );
		}
		// Chunks of about 4 MB: fewer rows next time if these were big, more if small.
		$state['cursor']['rows'] = max( 5, min( APG_Multisite_Backup::BATCH, (int) floor( $limit * 4 * MB_IN_BYTES / max( 1, strlen( $raw ) ) ) ) );
		unset( $table );

		return '';
	}

	/**
	 * Writes the next files of the uploads, folder by folder.
	 *
	 * @param array    $state   State.
	 * @param resource $handle  Package.
	 * @param float    $started When the step started.
	 * @param int      $seconds Time of the step.
	 * @return string Error, '' when there is none.
	 */
	private static function export_files( array &$state, $handle, $started, $seconds ) {
		if ( ! isset( $state['sources'][ $state['source'] ] ) ) {
			$state['phase']  = APG_Multisite_Media_Module::is_sharing() && is_multisite() ? 'media' : 'manifest';
			$state['source'] = 0;
			return '';
		}

		$source = $state['sources'][ $state['source'] ];
		$base   = $source['base'];

		/*
		 * The list of the files is taken once, at the start of each folder, and gone through by its
		 * position in bytes: a folder that changes between batches cannot make it skip a file that is
		 * there, and no batch walks again the files of those before it.
		 */
		$list = self::folder( $state['id'] ) . '/ficheros-' . (int) $state['source'] . '.txt';
		if ( ! file_exists( $list ) ) {
			$error = self::list_files( $source, $list );
			if ( '' !== $error ) {
				return $error;
			}
			$state['position'] = 0;
		}
		$in = fopen( $list, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- List of the files of the package, in its folder.
		if ( ! $in ) {
			return self::write_error();
		}
		fseek( $in, (int) $state['position'] );
		while ( false !== ( $line = fgets( $in ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- One line at a time.
			$state['position'] = ftell( $in );
			$relative          = rawurldecode( rtrim( $line, "\n" ) );
			if ( '' === $relative ) {
				continue;
			}
			$path = $base . '/' . $relative;
			if ( ! is_file( $path ) || is_link( $path ) ) {
				// Gone since the list was taken.
				self::note_skipped( $state, $source['site'], $relative, 'gone' );
				continue;
			}
			if ( ! is_readable( $path ) ) {
				self::note_skipped( $state, $source['site'], $relative, 'unreadable' );
				continue;
			}
			if ( ! APG_Multisite_Tar::add_file( $handle, 'files/' . (int) $source['site'] . '/' . $relative, $path ) ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
				return self::write_error();
			}
			self::count_file( $state, $source['site'], (int) filesize( $path ) );
			if ( microtime( true ) - $started >= $seconds ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
				return '';
			}
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		wp_delete_file( $list );

		++$state['source'];
		$state['position'] = 0;
		++$state['units_done'];

		return '';
	}

	/**
	 * Writes the list of the files of a folder of a package, one per line, relative to it and
	 * encoded so a name with a line break stays one line. Links and the folders that are not of
	 * the site are left out.
	 *
	 * @param array  $source Folder: base and skip.
	 * @param string $list   File of the list.
	 * @return string Error, '' when there is none.
	 */
	private static function list_files( array $source, $list ) {
		$base = $source['base'];
		$out  = fopen( $list . '.part', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- List of the files of the package, in its folder.
		if ( ! $out ) {
			return self::write_error();
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
				function ( $file ) use ( $source ) {
					// The folders left out are not even walked into.
					return ! in_array( $file->getPathname(), $source['skip'], true ) && ! $file->isLink();
				}
			)
		);
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$relative = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $base ) ) ), '/' );
			if ( false === fwrite( $out, rawurlencode( $relative ) . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- See above.
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
				return self::write_error();
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.

		return rename( $list . '.part', $list ) ? '' : self::write_error(); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The list, complete.
	}

	/**
	 * With the shared media of the plugin, writes the files of the attachments of every site that
	 * live in the folder of another one, as if they were in its own.
	 *
	 * @param array    $state  State.
	 * @param resource $handle Package.
	 * @return string Error, '' when there is none.
	 */
	private static function export_media( array &$state, $handle ) {
		global $wpdb;

		$sites = array_values( $state['sites'] );
		if ( ! isset( $sites[ $state['source'] ] ) ) {
			$state['phase'] = 'manifest';
			return '';
		}
		$site    = (int) $sites[ $state['source'] ];
		$uploads = self::site_uploads( $site );
		$own     = $uploads['dir'];

		switch_to_blog( $site );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Attachments of the site, a batch at a time.
		$ids   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID LIMIT 100", (int) $state['attachment'] ) ) );
		$error = '';
		foreach ( $ids as $attachment ) {
			$state['attachment'] = $attachment;
			$file                = get_attached_file( $attachment );
			$relative            = (string) get_post_meta( $attachment, '_wp_attached_file', true );
			if ( ! $file || '' === $relative || '' === $own || 0 === strpos( $file, $own . '/' ) || false !== strpos( $relative, '..' ) ) {
				continue;
			}
			$folder = dirname( $file );
			$target = '.' === dirname( $relative ) ? '' : dirname( $relative );
			$names  = array( basename( $file ) );
			$meta   = wp_get_attachment_metadata( $attachment );
			if ( is_array( $meta ) ) {
				foreach ( isset( $meta['sizes'] ) ? (array) $meta['sizes'] : array() as $size ) {
					if ( ! empty( $size['file'] ) ) {
						$names[] = basename( (string) $size['file'] );
					}
				}
				if ( ! empty( $meta['original_image'] ) ) {
					$names[] = basename( (string) $meta['original_image'] );
				}
			}
			foreach ( array_unique( $names ) as $name ) {
				$path  = $folder . '/' . $name;
				$entry = ( '' !== $target ? $target . '/' : '' ) . $name;
				if ( ! is_file( $path ) || is_link( $path ) ) {
					continue;
				}
				if ( ! is_readable( $path ) ) {
					self::note_skipped( $state, $site, $entry, 'unreadable' );
					continue;
				}
				if ( ! APG_Multisite_Tar::add_file( $handle, 'files/' . $site . '/' . $entry, $path ) ) {
					$error = self::write_error();
					break 2;
				}
				self::count_file( $state, $site, (int) filesize( $path ) );
			}
		}
		restore_current_blog();

		if ( '' === $error && count( $ids ) < 100 ) {
			++$state['source'];
			$state['attachment'] = 0;
			++$state['units_done'];
		}

		return $error;
	}

	/**
	 * Counts a file written in the package.
	 *
	 * @param array $state State.
	 * @param int   $site  Site.
	 * @param int   $size  Size.
	 */
	private static function count_file( array &$state, $site, $size ) {
		++$state['files']['total'];
		$state['files']['bytes']         += $size;
		$state['files']['sites'][ $site ] = isset( $state['files']['sites'][ $site ] ) ? $state['files']['sites'][ $site ] + 1 : 1;
	}

	/**
	 * Notes a file left out, the first ones of them.
	 *
	 * @param array  $state    State.
	 * @param int    $site     Site.
	 * @param string $relative Path inside the uploads.
	 * @param string $reason   Why.
	 */
	public static function note_skipped( array &$state, $site, $relative, $reason ) {
		$state['skipped_count'] = isset( $state['skipped_count'] ) ? $state['skipped_count'] + 1 : 1;
		if ( count( $state['skipped'] ) < 100 ) {
			$state['skipped'][] = array(
				'site'   => (int) $site,
				'path'   => (string) $relative,
				'reason' => (string) $reason,
			);
		}
	}

	/**
	 * Writes the manifest and closes the package.
	 *
	 * @param array    $state  State.
	 * @param resource $handle Package.
	 * @return string Error, '' when there is none.
	 */
	private static function export_manifest( array &$state, $handle ) {
		$manifest            = $state['manifest'];
		$manifest['created'] = gmdate( 'c', (int) $state['created'] );
		$manifest['tables']  = array();
		$users               = 0;
		foreach ( $state['order'] as $name ) {
			$table                = $state['tables'][ $name ];
			$manifest['tables'][] = array(
				'name'    => $name,
				'site'    => (int) $table['site'],
				'n'       => (int) $table['n'],
				'create'  => (string) $table['create'],
				'fks'     => array_values( (array) $table['fks'] ),
				'columns' => array_values( (array) $table['columns'] ),
				'binary'  => array_values( (array) $table['hex'] ),
				'chunks'  => (int) $table['chunks'],
				'rows'    => (int) $table['rows'],
				'sums'    => array_values( (array) $table['sums'] ),
			);
			if ( 0 === (int) $table['site'] && 'users' === substr( $name, -5 ) && 'usermeta' !== substr( $name, -8 ) ) {
				$users += (int) $table['rows'];
			}
		}
		$manifest['users'] = $users;
		$manifest['files'] = array(
			'total'   => (int) $state['files']['total'],
			'bytes'   => (int) $state['files']['bytes'],
			'sites'   => (object) $state['files']['sites'],
			'skipped' => isset( $state['skipped_count'] ) ? (int) $state['skipped_count'] : 0,
		);

		$json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! $json || ! APG_Multisite_Tar::add_string( $handle, self::MANIFEST, $json ) || ! APG_Multisite_Tar::close( $handle ) ) {
			return self::write_error();
		}
		$state['phase'] = 'done';
		++$state['units_done'];

		return '';
	}

	/**
	 * Path of a finished package.
	 *
	 * @param string $id ID.
	 * @return string '' when it is not finished.
	 */
	public static function file( $id ) {
		$state = self::state( $id );

		return $state && 'export' === $state['type'] && 'complete' === $state['status'] ? self::folder( $id ) . '/' . self::stored_name( $state ) : '';
	}

	/*
	 * ---------------------------------------------------------------------------------------------
	 * Unpacking.
	 * ---------------------------------------------------------------------------------------------
	 */

	/**
	 * Whether a file is a package of this plugin: a tar archive whose first entry is its mark.
	 *
	 * @param string $path File.
	 * @return bool
	 */
	public static function is_package( $path ) {
		$handle = is_file( $path ) && is_readable( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The file being looked at.
		if ( ! $handle ) {
			return false;
		}
		$first = APG_Multisite_Tar::entry( $handle, 0 );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.

		return is_array( $first ) && self::MARKER === $first['name'];
	}

	/**
	 * Reads the manifest of a package and checks it.
	 *
	 * @param string $path Package.
	 * @return array|WP_Error manifest and offset (where its entry is).
	 */
	public static function inspect( $path ) {
		$handle = is_file( $path ) && is_readable( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The package being read.
		if ( ! $handle ) {
			return new WP_Error( 'file', __( 'The package cannot be read.', 'apg-multisite-suite' ) );
		}
		$invalid = new WP_Error( 'format', __( 'That file is not a package of APG Multisite Suite.', 'apg-multisite-suite' ) );

		$first = APG_Multisite_Tar::entry( $handle, 0 );
		if ( ! is_array( $first ) || self::MARKER !== $first['name'] ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
			return is_wp_error( $first ) ? $first : $invalid;
		}

		// The manifest is the last entry: the headers are read one after the other, without the
		// content between them.
		$offset = $first['next'];
		$found  = null;
		while ( true ) {
			$entry = APG_Multisite_Tar::entry( $handle, $offset );
			if ( is_wp_error( $entry ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
				return $entry;
			}
			if ( null === $entry ) {
				break;
			}
			if ( self::MANIFEST === $entry['name'] ) {
				$found = $entry;
			}
			$offset = $entry['next'];
		}
		if ( ! $found || $found['size'] > self::MAX_MANIFEST ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
			return new WP_Error( 'incomplete', __( 'The package is incomplete: it has no manifest. Export it again.', 'apg-multisite-suite' ) );
		}
		$json = APG_Multisite_Tar::read( $handle, $found );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.

		$manifest = is_string( $json ) ? json_decode( $json, true ) : null;
		$checked  = is_array( $manifest ) ? self::check_manifest( $manifest ) : $invalid;
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		return array(
			'manifest' => $manifest,
			'offset'   => $found['data'] - APG_Multisite_Tar::BLOCK,
		);
	}

	/**
	 * Checks that a manifest describes what a package of this format can hold, and nothing else:
	 * the package can come from anywhere.
	 *
	 * @param array $manifest Manifest.
	 * @return true|WP_Error
	 */
	private static function check_manifest( array $manifest ) {
		$invalid = new WP_Error( 'format', __( 'That file is not a package of APG Multisite Suite.', 'apg-multisite-suite' ) );
		if ( ! isset( $manifest['format'], $manifest['version'], $manifest['source'], $manifest['sites'], $manifest['tables'] ) || self::FORMAT !== $manifest['format'] ) {
			return $invalid;
		}
		if ( (int) $manifest['version'] > self::VERSION ) {
			return new WP_Error( 'version', __( 'The package was made by a newer version of APG Multisite Suite. Update the plugin to import it.', 'apg-multisite-suite' ) );
		}

		$prefix = isset( $manifest['source']['prefix'] ) ? (string) $manifest['source']['prefix'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $prefix ) || ! is_array( $manifest['sites'] ) || ! $manifest['sites'] || ! is_array( $manifest['tables'] ) ) {
			return $invalid;
		}
		$sites = array( 0 );
		foreach ( $manifest['sites'] as $site ) {
			if ( ! is_array( $site ) || empty( $site['id'] ) || ! isset( $site['prefix'] ) || 0 !== strpos( (string) $site['prefix'], $prefix ) ) {
				return $invalid;
			}
			$sites[] = (int) $site['id'];
		}
		$numbers = array();
		foreach ( $manifest['tables'] as $table ) {
			if ( ! is_array( $table ) || ! isset( $table['name'], $table['site'], $table['n'], $table['create'], $table['columns'], $table['chunks'], $table['sums'] ) ) {
				return $invalid;
			}
			$name = (string) $table['name'];
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $name ) || 0 !== strpos( $name, $prefix ) || ! in_array( (int) $table['site'], $sites, true ) || isset( $numbers[ (int) $table['n'] ] ) ) {
				return $invalid;
			}
			$numbers[ (int) $table['n'] ] = true;
			if ( ! self::safe_create( (string) $table['create'] ) || ! is_array( $table['columns'] ) || ! $table['columns'] || count( (array) $table['sums'] ) !== (int) $table['chunks'] ) {
				return $invalid;
			}
			foreach ( array_merge( $table['columns'], isset( $table['binary'] ) ? (array) $table['binary'] : array() ) as $column ) {
				if ( ! is_string( $column ) || ! preg_match( '/^[^`\x00]{1,64}$/', $column ) ) {
					return $invalid;
				}
			}
			foreach ( isset( $table['fks'] ) ? (array) $table['fks'] : array() as $clause ) {
				if ( ! is_string( $clause ) || ! preg_match( '/^CONSTRAINT `[^`]+` FOREIGN KEY \(`[^;]+$/', $clause ) ) {
					return $invalid;
				}
			}
		}

		return true;
	}

	/**
	 * Whether a CREATE TABLE of a package creates a table and only that: no SELECT, no files of
	 * the server, no other engine reaching outside the database, no second statement.
	 *
	 * @param string $create CREATE TABLE.
	 * @return bool
	 */
	public static function safe_create( $create ) {
		if ( ! preg_match( '/^CREATE TABLE `[A-Za-z0-9_]+` \(/', $create ) ) {
			return false;
		}
		// What is checked is the statement without its names and texts, which can hold anything.
		$bare = preg_replace( '/`[^`]*`/', '``', $create );
		$bare = preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/s", "''", (string) $bare );
		if ( null === $bare || false !== strpos( $bare, ';' ) || false !== strpos( $bare, '#' ) || false !== strpos( $bare, '--' ) ) {
			return false;
		}

		return ! preg_match( '/\b(SELECT|UNION|DIRECTORY|CONNECTION|FEDERATED|CONNECT|MERGE|LOAD_FILE|OUTFILE)\b/i', $bare );
	}

	/**
	 * Starts the unpacking of a package: checks it and plans where every table goes. A backup of
	 * another plugin goes to its own reader.
	 *
	 * @param string|string[] $path Package, on this server; or the files of a backup of another
	 *                              plugin.
	 * @return string|WP_Error ID of the unpacking.
	 */
	public static function start_unpack( $path ) {
		global $wpdb;

		$paths = (array) $path;
		$path  = (string) reset( $paths );
		if ( count( $paths ) > 1 || ! self::is_package( $path ) ) {
			return new WP_Error( 'package', __( 'That file is not a package of APG Multisite Suite.', 'apg-multisite-suite' ) );
		}
		$inspected = self::inspect( $path );
		if ( is_wp_error( $inspected ) ) {
			return $inspected;
		}
		$manifest = $inspected['manifest'];

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.
		$size = (int) filesize( $path );
		if ( false !== $free && $free < $size * 2 + 50 * MB_IN_BYTES ) {
			return new WP_Error(
				'space',
				sprintf(
					/* translators: 1: space needed, 2: free space. */
					__( 'There is not enough free space on the server to unpack the package: it needs about %1$s and there are %2$s free.', 'apg-multisite-suite' ),
					size_format( $size * 2 + 50 * MB_IN_BYTES ),
					size_format( $free )
				)
			);
		}

		$work     = $wpdb->base_prefix . self::WORK_PREFIX . strtolower( wp_generate_password( 4, false ) ) . '_';
		$source   = (string) $manifest['source']['prefix'];
		$prefixes = array();
		foreach ( $manifest['sites'] as $site ) {
			$prefixes[ (int) $site['id'] ] = (string) $site['prefix'];
		}
		$tables = array();
		$units  = 1;
		foreach ( $manifest['tables'] as $table ) {
			$name = (string) $table['name'];
			$site = (int) $table['site'];
			// Every site under a prefix of its own, whatever it had (the main site of a network and
			// a single installation have that of the global tables), and the global tables apart.
			if ( $site ) {
				$suffix = substr( $name, strlen( $prefixes[ $site ] ) );
				// A site table named as a global one (users…) or as one of another site (2_posts…)
				// would take its place when the site goes under the prefix of the global tables.
				if ( 0 !== strpos( $name, $prefixes[ $site ] ) || in_array( strtolower( $suffix ), self::GLOBAL_SUFFIXES, true ) || preg_match( '/^[0-9]+_/', $suffix ) ) {
					return new WP_Error( 'format', __( 'That file is not a package of APG Multisite Suite.', 'apg-multisite-suite' ) );
				}
				$target = self::site_prefix( $work, $site ) . $suffix;
			} else {
				$target = self::global_prefix( $work ) . substr( $name, strlen( $source ) );
			}
			if ( strlen( $target ) > 64 ) {
				return new WP_Error(
					'name',
					sprintf(
						/* translators: %s: table name. */
						__( 'The table %s has too long a name to be unpacked on this server.', 'apg-multisite-suite' ),
						$table['name']
					)
				);
			}
			$tables[ (int) $table['n'] ] = array(
				'name'    => $name,
				'site'    => $site,
				'target'  => $target,
				'create'  => (string) $table['create'],
				'columns' => array_values( $table['columns'] ),
				'binary'  => isset( $table['binary'] ) ? array_values( (array) $table['binary'] ) : array(),
				'sums'    => array_values( (array) $table['sums'] ),
				'chunks'  => (int) $table['chunks'],
				'rows'    => (int) $table['rows'],
			);
			$units                      += 1 + (int) $table['chunks'];
		}

		$id = self::new_folder();
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( ! APG_Multisite_Backup_Engine::write( self::folder( $id ) . '/manifiesto.php', $manifest ) ) {
			self::delete( $id );
			return self::folder_error();
		}

		$state = array(
			'id'         => $id,
			'type'       => 'unpack',
			'created'    => time(),
			'status'     => 'running',
			'message'    => '',
			'path'       => $path,
			'size'       => $size,
			'sites'      => array_map( 'intval', wp_list_pluck( $manifest['sites'], 'id' ) ),
			'prefix'     => $work,
			'phase'      => 'create',
			'tables'     => $tables,
			'created_n'  => 0,
			'offset'     => 0,
			'chunk'      => null,
			'starts'     => array(),
			'rows'       => 0,
			'files'      => 0,
			'skipped'    => array(),
			'units'      => $units + (int) ( isset( $manifest['files']['total'] ) ? ceil( (int) $manifest['files']['total'] / 200 ) : 0 ),
			'units_done' => 0,
		);
		if ( ! self::save( $state ) ) {
			self::delete( $id );
			return self::folder_error();
		}

		return $id;
	}

	/**
	 * Unpacks for some seconds: creates the work tables, then reads the package entry by entry,
	 * the rows into their tables and the files into the folder of the unpacking.
	 *
	 * @param string $id      ID.
	 * @param int    $seconds Time to work.
	 * @return array done, total, remaining, step and error.
	 */
	public static function unpack_step( $id, $seconds = 10 ) {
		global $wpdb;

		$state = self::state( $id );
		if ( ! $state || 'unpack' !== $state['type'] ) {
			return array(
				'done'      => false,
				'total'     => 1,
				'remaining' => 1,
				'step'      => '',
				'error'     => 'id',
			);
		}
		if ( 'running' !== $state['status'] ) {
			return self::result( $state, '', 'complete' === $state['status'] ? '' : (string) $state['message'] );
		}
		$engine = self::lock( $id );
		if ( ! $engine ) {
			return self::result( $state, '', 'busy' );
		}
		// Read again under the lock: another request may have moved it on while this one waited, and
		// working from the copy read before would repeat a step that cannot be repeated.
		$state = self::state( $id );
		if ( ! $state || 'running' !== $state['status'] ) {
			$engine->unlock();
			if ( ! $state ) {
				return array(
					'done'      => false,
					'total'     => 1,
					'remaining' => 1,
					'step'      => '',
					'error'     => 'id',
					'backup'    => '',
					'key'       => '',
				);
			}
			return self::result( $state, '', 'complete' === $state['status'] ? '' : (string) $state['message'] );
		}
		$handle = fopen( $state['path'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The package being read.
		if ( ! $handle ) {
			$engine->unlock();
			return self::result( $state, '', __( 'The package cannot be read.', 'apg-multisite-suite' ) );
		}

		@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Long step; some hosts forbid raising the limit, and then the step goes on with theirs.
		$db = new APG_Multisite_Backup_Db();
		$db->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		$db->query( 'SET SESSION foreign_key_checks = 0' );
		$db->query( 'SET SESSION unique_checks = 0' );

		// A request that died halfway through a chunk left part of its rows: the table is emptied
		// and read again from its first chunk.
		if ( null !== $state['chunk'] ) {
			$n = (int) $state['chunk'];
			$db->query( 'TRUNCATE TABLE ' . APG_Multisite_Backup_Engine::quote( $state['tables'][ $n ]['target'] ) );
			$state['offset'] = (int) $state['starts'][ $n ];
			$state['chunk']  = null;
		}

		$started = microtime( true );
		$saved   = $started;
		$step    = '';
		$error   = '';
		$packet  = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A setting of the server.
		$numbers = array_keys( $state['tables'] );
		while ( '' === $error && 'running' === $state['status'] && microtime( true ) - $started < $seconds ) {
			if ( 'create' === $state['phase'] ) {
				if ( ! isset( $numbers[ $state['created_n'] ] ) ) {
					$state['phase'] = 'entries';
					continue;
				}
				$table = $state['tables'][ $numbers[ $state['created_n'] ] ];
				$step  = $table['name'];
				$error = self::create_work_table( $db, $table );
				++$state['created_n'];
				++$state['units_done'];
				continue;
			}

			$entry = APG_Multisite_Tar::entry( $handle, (int) $state['offset'] );
			if ( is_wp_error( $entry ) ) {
				$error = $entry->get_error_message();
				break;
			}
			if ( null === $entry ) {
				$state['status']     = 'complete';
				$state['ended']      = time();
				$state['units_done'] = $state['units'];
				break;
			}

			if ( 'file' === $entry['type'] && preg_match( '#^database/([0-9]+)-([0-9]+)\.dat$#', $entry['name'], $match ) ) {
				$n = (int) $match[1];
				if ( ! isset( $state['tables'][ $n ] ) ) {
					$error = self::damaged();
					break;
				}
				$step = $state['tables'][ $n ]['name'];
				if ( ! isset( $state['starts'][ $n ] ) ) {
					$state['starts'][ $n ] = (int) $state['offset'];
				}
				$state['chunk'] = $n;
				self::save( $state );
				$count = self::load_chunk( $db, $handle, $entry, $state['tables'][ $n ], (int) $match[2], $packet );
				if ( is_wp_error( $count ) ) {
					$error = $step . ': ' . $count->get_error_message();
					break;
				}
				$state['chunk'] = null;
				$state['rows'] += $count;
				++$state['units_done'];
			} elseif ( 'file' === $entry['type'] && preg_match( '#^files/([0-9]+)/(.+)$#', $entry['name'], $match ) ) {
				if ( ! in_array( (int) $match[1], $state['sites'], true ) ) {
					$error = self::damaged();
					break;
				}
				$step  = 'files';
				$error = self::unpack_file( $state, $handle, $entry, (int) $match[1], $match[2] );
				if ( 0 === $state['files'] % 200 ) {
					++$state['units_done'];
				}
			}
			$state['offset'] = $entry['next'];

			if ( microtime( true ) - $saved > 2 ) {
				self::save( $state );
				$saved = microtime( true );
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.

		$db->query( 'SET SESSION foreign_key_checks = 1' );
		$db->query( 'SET SESSION unique_checks = 1' );
		$wpdb->set_sql_mode();

		if ( '' !== $error ) {
			$state['status']  = 'failed';
			$state['message'] = $error;
		}
		self::save( $state );
		$engine->unlock();

		return self::result( $state, $step, (string) $state['message'] );
	}

	/**
	 * Error of a package whose content does not match its manifest.
	 *
	 * @return string
	 */
	private static function damaged() {
		return __( 'The package is damaged: its content does not match its manifest. Export it again.', 'apg-multisite-suite' );
	}

	/**
	 * Creates a work table, empty, with the structure of the source but without its foreign keys.
	 * When this server does not know a collation of the source, the table takes those of the
	 * database.
	 *
	 * @param APG_Multisite_Backup_Db $db    Connection.
	 * @param array                   $table Table of the unpacking.
	 * @return string Error, '' when there is none.
	 */
	public static function create_work_table( $db, array $table ) {
		$name      = APG_Multisite_Backup_Engine::quote( $table['target'] );
		$statement = APG_Multisite_Backup_Engine::create_statement( $table['create'], $table['target'] );
		$db->query( 'DROP TABLE IF EXISTS ' . $name );
		if ( $db->query( $statement ) ) {
			return '';
		}
		$first = $db->error();
		// Collations of another server (utf8mb4_0900_ai_ci on MariaDB, for one).
		$plain = preg_replace( array( '/\s+COLLATE[= ]+[A-Za-z0-9_]+/i', '/\s+(DEFAULT\s+)?CHARSET=[A-Za-z0-9_]+/i', '/\s+CHARACTER SET [A-Za-z0-9_]+/i' ), '', $statement );
		if ( is_string( $plain ) && $plain !== $statement && $db->query( $plain ) ) {
			return '';
		}

		return $table['name'] . ': ' . $first;
	}

	/**
	 * Writes a data chunk into its work table, after checking it against its checksum.
	 *
	 * @param APG_Multisite_Backup_Db $db     Connection.
	 * @param resource                $handle Package.
	 * @param array                   $entry  Entry of the chunk.
	 * @param array                   $table  Table of the unpacking.
	 * @param int                     $chunk  Number of the chunk.
	 * @param int                     $packet Biggest statement the server accepts, 0 unknown.
	 * @return int|WP_Error Rows written.
	 */
	private static function load_chunk( $db, $handle, array $entry, array $table, $chunk, $packet ) {
		global $wpdb;

		if ( $entry['size'] > self::MAX_CHUNK || ! isset( $table['sums'][ $chunk ] ) ) {
			return new WP_Error( 'damaged', self::damaged() );
		}
		$data = APG_Multisite_Tar::read( $handle, $entry );
		if ( false === $data || ! hash_equals( (string) $table['sums'][ $chunk ], hash( 'sha256', $data ) ) ) {
			return new WP_Error( 'damaged', self::damaged() );
		}
		// The checksum comes in the package too: it proves the chunk whole, not harmless. A chunk that
		// expands beyond what this request can hold is damaged, not a reason to run out of memory.
		$raw  = self::inflate( $data, ZLIB_ENCODING_DEFLATE, self::max_expanded() );
		$rows = false !== $raw ? unserialize( $raw, array( 'allowed_classes' => false ) ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Rows of a package checked against its checksum, without objects.
		if ( ! is_array( $rows ) ) {
			return new WP_Error( 'damaged', self::damaged() );
		}

		$columns = count( $table['columns'] );
		$binary  = array();
		foreach ( $table['columns'] as $position => $column ) {
			$binary[ $position ] = in_array( $column, $table['binary'], true );
		}
		$insert     = 'INSERT INTO ' . APG_Multisite_Backup_Engine::quote( $table['target'] ) . ' (' . implode( ',', array_map( array( 'APG_Multisite_Backup_Engine', 'quote' ), $table['columns'] ) ) . ') VALUES ';
		$statements = array();
		$current    = '';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || count( $row ) !== $columns ) {
				return new WP_Error( 'damaged', self::damaged() );
			}
			$values = array();
			foreach ( array_values( $row ) as $position => $value ) {
				if ( null === $value ) {
					$values[] = 'NULL';
				} elseif ( ! is_scalar( $value ) ) {
					return new WP_Error( 'damaged', self::damaged() );
				} elseif ( $binary[ $position ] ) {
					$values[] = '' === (string) $value ? "''" : '0x' . bin2hex( (string) $value );
				} else {
					$values[] = "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( (string) $value ) ) . "'";
				}
			}
			$tuple = '(' . implode( ',', $values ) . ')';
			if ( $packet && strlen( $insert . $tuple ) + 1024 > $packet ) {
				return new WP_Error(
					'packet',
					sprintf(
						/* translators: 1: size of the row, 2: limit of the database server. */
						__( 'one row takes %1$s, more than the database server accepts in one statement (max_allowed_packet, %2$s). Ask your hosting to raise it.', 'apg-multisite-suite' ),
						size_format( strlen( $tuple ) ),
						size_format( $packet )
					)
				);
			}
			if ( '' !== $current && strlen( $current ) + strlen( $tuple ) > APG_Multisite_Backup::STATEMENT_BYTES ) {
				$statements[] = $current;
				$current      = '';
			}
			$current .= ( '' === $current ? '' : ',' ) . $tuple;
		}
		if ( '' !== $current ) {
			$statements[] = $current;
		}
		foreach ( $statements as $values ) {
			if ( ! $db->query( $insert . $values ) ) {
				return new WP_Error( 'insert', $db->error() );
			}
		}

		return count( $rows );
	}

	/**
	 * Writes a file of the package in the folder of the unpacking, unless it is code the web
	 * server would run or its path leaves its folder.
	 *
	 * @param array    $state    State.
	 * @param resource $handle   Package.
	 * @param array    $entry    Entry.
	 * @param int      $site     Site of the source.
	 * @param string   $relative Path inside its uploads.
	 * @return string Error, '' when there is none.
	 */
	public static function unpack_file( array &$state, $handle, array $entry, $site, $relative ) {
		$path = self::file_target( $state, $site, $relative );
		if ( '' === $path ) {
			return '';
		}
		if ( ! wp_mkdir_p( dirname( $path ) ) || ! APG_Multisite_Tar::extract( $handle, $entry, $path ) ) {
			return __( 'The files of the package could not be unpacked: the disk may be full.', 'apg-multisite-suite' );
		}
		++$state['files'];

		return '';
	}

	/**
	 * Where a file of a package goes in the folder of the unpacking, or '' when it is code the web
	 * server would run or its path leaves its folder (it is noted as left out).
	 *
	 * @param array  $state    State of the unpacking.
	 * @param int    $site     Site of the source.
	 * @param string $relative Path inside its uploads.
	 * @return string
	 */
	public static function file_target( array &$state, $site, $relative ) {
		$relative = str_replace( '\\', '/', (string) $relative );
		$parts    = explode( '/', $relative );
		$valid    = '' !== $relative && false === strpos( $relative, "\0" ) && '/' !== $relative[0] && ! preg_match( '#^[A-Za-z]:#', $relative );
		foreach ( $parts as $part ) {
			$valid = $valid && '' !== $part && '.' !== $part && '..' !== $part;
		}
		$name      = strtolower( (string) end( $parts ) );
		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! $valid ) {
			self::note_skipped( $state, $site, $relative, 'path' );
			return '';
		}
		if ( in_array( $extension, self::BLOCKED_EXTENSIONS, true ) || in_array( $name, self::BLOCKED_NAMES, true ) ) {
			self::note_skipped( $state, $site, $relative, 'code' );
			return '';
		}

		return self::folder( $state['id'] ) . '/files/' . (int) $site . '/' . $relative;
	}

	/**
	 * Prefix of the unpacked tables of a site of the package.
	 *
	 * @param string $work Work prefix of the unpacking.
	 * @param int    $site Site of the package.
	 * @return string
	 */
	public static function site_prefix( $work, $site ) {
		return $work . 's' . (int) $site . '_';
	}

	/**
	 * Prefix of the unpacked global tables of the package (users, user meta…).
	 *
	 * @param string $work Work prefix of the unpacking.
	 * @return string
	 */
	public static function global_prefix( $work ) {
		return $work . 'g_';
	}

	/**
	 * Manifest of an unpacking.
	 *
	 * @param string $id ID.
	 * @return array|null
	 */
	public static function manifest( $id ) {
		$manifest = '' !== self::folder( $id ) ? APG_Multisite_Backup_Engine::read( self::folder( $id ) . '/manifiesto.php' ) : null;

		return is_array( $manifest ) ? $manifest : null;
	}

	/*
	 * ---------------------------------------------------------------------------------------------
	 * Housekeeping.
	 * ---------------------------------------------------------------------------------------------
	 */

	/**
	 * Every package and unpacking, newest first.
	 *
	 * @return array[] States, without the tables.
	 */
	public static function all() {
		$all = array();
		foreach ( (array) glob( self::root() . '/*', GLOB_ONLYDIR ) as $folder ) {
			$state = self::state( basename( (string) $folder ) );
			if ( ! $state ) {
				continue;
			}
			unset( $state['tables'], $state['order'], $state['manifest'], $state['sources'] );
			$all[ $state['id'] ] = $state;
		}
		uasort(
			$all,
			function ( $a, $b ) {
				return (int) $b['created'] - (int) $a['created'];
			}
		);

		return $all;
	}

	/**
	 * Deletes a package or an unpacking: its folder and, for an unpacking, its work tables.
	 *
	 * @param string $id ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		$folder = self::folder( $id );
		if ( '' === $folder || ! is_dir( $folder ) ) {
			return false;
		}
		$engine = self::lock( $id );
		if ( ! $engine ) {
			return false;
		}
		$state = self::state( $id );
		if ( $state && 'unpack' === $state['type'] ) {
			self::drop_work_tables( (string) $state['prefix'] );
			// The package received for it (uploaded or downloaded) goes with it; a file of the
			// server read where it was stays.
			$received = isset( $state['paths'] ) ? (array) $state['paths'] : array( (string) $state['path'] );
			foreach ( $received as $file ) {
				if ( 0 === strpos( (string) $file, self::root() . '/' . APG_Multisite_Package_Admin::INCOMING . '/' ) ) {
					wp_delete_file( (string) $file );
				}
			}
		}
		$engine->unlock();

		return self::remove_folder( $folder );
	}

	/**
	 * Drops the work tables of an unpacking.
	 *
	 * @param string $prefix Work prefix.
	 */
	private static function drop_work_tables( $prefix ) {
		global $wpdb;

		if ( 0 !== strpos( $prefix, $wpdb->base_prefix . self::WORK_PREFIX ) ) {
			return;
		}
		$db = new APG_Multisite_Backup_Db();
		foreach ( $db->col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . esc_sql( $wpdb->esc_like( $prefix ) ) . "%'" ) as $table ) {
			$db->query( 'DROP TABLE IF EXISTS ' . APG_Multisite_Backup_Engine::quote( $table ) );
		}
	}

	/**
	 * Removes a folder of the packages with everything inside.
	 *
	 * @param string $folder Folder.
	 * @return bool
	 */
	private static function remove_folder( $folder ) {
		if ( 0 !== strpos( $folder, self::root() . '/' ) ) {
			return false;
		}
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $file ) {
			if ( $file->isDir() && ! $file->isLink() ) {
				@rmdir( $file->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Emptied folder of a package.
			} else {
				wp_delete_file( $file->getPathname() );
			}
		}

		return @rmdir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Emptied folder of a package.
	}

	/**
	 * Deletes the old packages, the unpackings left behind and the work tables nobody owns. Daily.
	 */
	public static function purge() {
		global $wpdb;

		$days   = max( 1, (int) apply_filters( 'apg_multisite_backup_days', self::KEEP_DAYS ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Documented in class-apg-multisite-backup.php.
		$owners = array();
		$paths  = array();
		foreach ( self::all() as $id => $state ) {
			$age   = time() - (int) $state['created'];
			$limit = 'export' === $state['type'] && 'complete' === $state['status'] ? $days * DAY_IN_SECONDS : DAY_IN_SECONDS;
			if ( $age > $limit ) {
				self::delete( $id );
			} elseif ( 'unpack' === $state['type'] ) {
				$owners[] = (string) $state['prefix'];
				$paths    = array_merge( $paths, isset( $state['paths'] ) ? (array) $state['paths'] : array( (string) $state['path'] ) );
			}
		}

		// Uploads and downloads that never became an unpacking.
		foreach ( (array) glob( self::root() . '/' . APG_Multisite_Package_Admin::INCOMING . '/*' ) as $file ) {
			if ( is_file( (string) $file ) && time() - (int) filemtime( (string) $file ) > DAY_IN_SECONDS && ! in_array( (string) $file, $paths, true ) ) {
				wp_delete_file( (string) $file );
			}
		}

		$db = new APG_Multisite_Backup_Db();
		foreach ( $db->col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . esc_sql( $wpdb->esc_like( $wpdb->base_prefix . self::WORK_PREFIX ) ) . "%'" ) as $table ) {
			if ( preg_match( '/^(' . preg_quote( $wpdb->base_prefix . self::WORK_PREFIX, '/' ) . '[a-z0-9]{4}_)/', $table, $match ) && ! in_array( $match[1], $owners, true ) ) {
				$db->query( 'DROP TABLE IF EXISTS ' . APG_Multisite_Backup_Engine::quote( $table ) );
			}
		}
	}
}
