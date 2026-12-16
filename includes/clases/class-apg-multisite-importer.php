<?php
/**
 * Import of an unpacked package.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Puts the sites of an unpacked package where they land: over this single installation, as new
 * sites of this network, or over existing sites of it.
 *
 * Everything that changes the data of the package is done on its unpacked tables, which belong to
 * nobody, and only at the end are they put in place, each site at once (one RENAME). Until then
 * the website goes on as it was. Before a site is replaced, the whole database is backed up, with
 * its emergency link.
 *
 * - Users are merged, never replaced: a user of the package whose e-mail is already here is that
 *   user (nothing of theirs changes; they only get their role on the imported site if they had
 *   none there), and the rest are added, with another login if theirs is taken. Their IDs change,
 *   and so do the authors, customers and owners of the content.
 * - What the source named after its table prefix (the roles option, the roles of the users) takes
 *   the prefix of the site it lands on.
 * - The addresses of the site and of its uploads become those of where it lands, serialized data
 *   included.
 * - The media of the package are its own: the copies, links and storage notes of the shared media
 *   of its source go. The translations between the sites imported together are linked again
 *   between where they land; those with sites that stay behind go.
 * - The files go to the uploads folder of the site; a file that was there with the same name is
 *   kept in the folder of the import.
 *
 * The state of the import lives next to the unpacking, in the folder of the package.
 */
final class APG_Multisite_Importer {

	/**
	 * Rows of a batch.
	 */
	const BATCH = 200;

	/**
	 * Columns that hold a user ID, by table (after the prefix of the site). Filterable.
	 */
	const USER_COLUMNS = array(
		'posts'                                        => array( 'post_author' ),
		'comments'                                     => array( 'user_id' ),
		'links'                                        => array( 'link_owner' ),
		'wc_orders'                                    => array( 'customer_id' ),
		'wc_customer_lookup'                           => array( 'user_id' ),
		'woocommerce_api_keys'                         => array( 'user_id' ),
		'woocommerce_payment_tokens'                   => array( 'user_id' ),
		'woocommerce_downloadable_product_permissions' => array( 'user_id' ),
		'wc_download_log'                              => array( 'user_id' ),
	);

	/**
	 * Post meta that hold a user ID. Filterable.
	 */
	const USER_META = array( '_customer_user', '_edit_last' );

	/**
	 * Post meta of the shared media of the source: they mean nothing here.
	 */
	const MEDIA_META = array( 'apg_multisite_media_original_file', 'apg_multisite_media_replication_info', '_apg_multisite_almacen' );

	/**
	 * Options that the import sets itself, after the replacement of the addresses.
	 */
	const KEPT_OPTIONS = array( 'siteurl', 'home' );

	/**
	 * Emergency key of the backup made in this request: given once, with the result of the step,
	 * and never written anywhere.
	 *
	 * @var string
	 */
	private static $key = '';

	/**
	 * File of the state of an import, in the folder of its unpacking.
	 *
	 * @param string $id ID of the unpacking.
	 * @return string
	 */
	private static function state_file( $id ) {
		return APG_Multisite_Package::folder( $id ) . '/importacion.php';
	}

	/**
	 * State of an import.
	 *
	 * @param string $id ID of the unpacking.
	 * @return array|null
	 */
	public static function state( $id ) {
		$state = '' !== APG_Multisite_Package::folder( $id ) ? APG_Multisite_Backup_Engine::read( self::state_file( $id ) ) : null;

		return is_array( $state ) ? $state : null;
	}

	/**
	 * Saves the state of an import.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private static function save( array $state ) {
		return APG_Multisite_Backup_Engine::write( self::state_file( $state['id'] ), $state );
	}

	/**
	 * Starts the import of an unpacked package.
	 *
	 * @param string  $id         ID of a finished unpacking.
	 * @param array[] $placements Where each site of the package lands: site (of the package), mode
	 *                            (new or replace), target (site of this network to replace; on a
	 *                            single installation, 1), and for a new site domain, path and title.
	 *                            On a single installation, one site, over it.
	 * @return true|WP_Error
	 */
	public static function start( $id, array $placements ) {
		global $wpdb;

		$unpacked = APG_Multisite_Package::state( $id );
		$manifest = APG_Multisite_Package::manifest( $id );
		if ( ! $unpacked || 'unpack' !== $unpacked['type'] || 'complete' !== $unpacked['status'] || ! $manifest ) {
			return new WP_Error( 'unpack', __( 'Unpack the package before importing it.', 'apg-multisite-suite' ) );
		}
		if ( self::state( $id ) ) {
			return new WP_Error( 'started', __( 'That package is already being imported.', 'apg-multisite-suite' ) );
		}

		$sites = array();
		foreach ( $manifest['sites'] as $site ) {
			$sites[ (int) $site['id'] ] = $site;
		}
		if ( ! $placements ) {
			return new WP_Error( 'placements', __( 'Choose where each site of the package goes.', 'apg-multisite-suite' ) );
		}
		if ( ! is_multisite() && ( count( $placements ) > 1 || 'replace' !== $placements[0]['mode'] ) ) {
			return new WP_Error( 'single', __( 'A single installation takes one site of the package, over itself.', 'apg-multisite-suite' ) );
		}
		// The free version imports one site at a time.
		$most = 1;
		if ( count( $placements ) > $most ) {
			return new WP_Error( 'placements', __( 'Choose one site of the package.', 'apg-multisite-suite' ) );
		}

		$work    = (string) $unpacked['prefix'];
		$planned = array();
		$targets = array();
		foreach ( $placements as $placement ) {
			$source = isset( $placement['site'] ) ? (int) $placement['site'] : 0;
			$mode   = isset( $placement['mode'] ) && 'new' === $placement['mode'] ? 'new' : 'replace';
			if ( ! isset( $sites[ $source ] ) || isset( $planned[ $source ] ) ) {
				return new WP_Error( 'site', __( 'Select a valid site.', 'apg-multisite-suite' ) );
			}
			$target = is_multisite() ? ( 'replace' === $mode ? (int) $placement['target'] : 0 ) : 1;
			if ( 'replace' === $mode && is_multisite() && ( ! $target || ! get_site( $target ) || is_main_site( $target ) || in_array( $target, $targets, true ) ) ) {
				return new WP_Error( 'target', __( 'Select a valid site to overwrite. The main site cannot be overwritten.', 'apg-multisite-suite' ) );
			}
			if ( 'new' === $mode ) {
				$checked = self::check_address( isset( $placement['domain'] ) ? (string) $placement['domain'] : '', isset( $placement['path'] ) ? (string) $placement['path'] : '' );
				if ( is_wp_error( $checked ) ) {
					return $checked;
				}
				$placement = array_merge( $placement, $checked );
			}
			$targets[]          = $target;
			$planned[ $source ] = array(
				'site'   => $source,
				'mode'   => $mode,
				'target' => $target,
				'domain' => isset( $placement['domain'] ) ? (string) $placement['domain'] : '',
				'path'   => isset( $placement['path'] ) ? (string) $placement['path'] : '',
				'title'  => isset( $placement['title'] ) && '' !== $placement['title'] ? (string) $placement['title'] : (string) $sites[ $source ]['title'],
				'work'   => APG_Multisite_Package::site_prefix( $work, $source ),
				'tables' => self::work_tables( APG_Multisite_Package::site_prefix( $work, $source ) ),
				'placed' => false,
			);
		}

		// The free version makes no backup first: the screen says so before the import starts.
		$first = 'create';
		$state = array(
			'id'         => $id,
			'created'    => time(),
			'status'     => 'running',
			'message'    => '',
			'work'       => $work,
			'step'       => $first,
			'placements' => $planned,
			'source'     => array(
				'prefix'    => (string) $manifest['source']['prefix'],
				'multisite' => ! empty( $manifest['source']['multisite'] ),
				'sites'     => array_map(
					function ( $site ) {
						return array(
							'prefix'     => (string) $site['prefix'],
							'home'       => (string) $site['home'],
							'siteurl'    => (string) $site['siteurl'],
							'uploads'    => (string) $site['uploads']['url'],
							'shared_url' => (string) $site['uploads']['shared_url'],
							'plugins'    => (array) $site['plugins'],
						);
					},
					$sites
				),
			),
			'backup'     => '',
			'cursor'     => array(
				'site'  => 0,
				'table' => 0,
				'last'  => null,
			),
			'users'      => array(
				'added'   => 0,
				'matched' => 0,
				'renamed' => 0,
			),
			'replaced'   => 0,
			'unsafe'     => array(),
			'files'      => array(
				'moved' => 0,
				'kept'  => 0,
			),
			'current'    => get_current_user_id(),
			'units'      => count( $planned ) * 6 + 4,
			'units_done' => 0,
		);
		if ( ! self::save( $state ) ) {
			return new WP_Error( 'folder', __( 'The folder of the packages cannot be created in wp-content. Give the web server permission to write there.', 'apg-multisite-suite' ) );
		}

		return true;
	}





	/**
	 * Checks the address of a new site of the network.
	 *
	 * @param string $domain Domain; '' for that of the network.
	 * @param string $path   Path.
	 * @return array|WP_Error domain and path, normalised.
	 */
	private static function check_address( $domain, $path ) {
		$network = get_network();
		$domain  = '' !== trim( $domain ) ? strtolower( trim( preg_replace( '#^[a-z]+://#i', '', $domain ), "/ \t" ) ) : $network->domain;
		$path    = '/' . trim( (string) $path, '/' ) . '/';
		$path    = '//' === $path ? '/' : $path;
		if ( ! preg_match( '/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9\-]{1,62}$/', $domain ) && 'localhost' !== $domain ) {
			return new WP_Error( 'domain', __( 'The domain of the new site is not valid. Write it without https://, like example.es or example.es/en.', 'apg-multisite-suite' ) );
		}
		if ( '/' !== $path && ! preg_match( '#^(/[a-z0-9][a-z0-9\-]*)+/$#', $path ) ) {
			return new WP_Error( 'slug', __( 'The address of the new site is not valid.', 'apg-multisite-suite' ) );
		}
		if ( domain_exists( $domain, $path, $network->id ) ) {
			return new WP_Error( 'exists', __( 'There is already a site at that address.', 'apg-multisite-suite' ) );
		}

		return array(
			'domain' => $domain,
			'path'   => $path,
		);
	}

	/**
	 * Unpacked tables of a site.
	 *
	 * @param string $prefix Prefix of the site in the unpacking.
	 * @return string[]
	 */
	private static function work_tables( $prefix ) {
		global $wpdb;

		$db = new APG_Multisite_Backup_Db();

		return array_map( 'strval', $db->col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . esc_sql( $wpdb->esc_like( $prefix ) ) . "%' ORDER BY TABLE_NAME" ) );
	}

	/**
	 * Result of a step.
	 *
	 * @param array  $state State.
	 * @param string $step  What was being done.
	 * @param string $error Error.
	 * @return array done, total, remaining, step, error, backup (ID of the backup of the database)
	 *               and key (its emergency key, only in the step that finished it).
	 */
	private static function result( array $state, $step = '', $error = '' ) {
		$done = 'complete' === $state['status'];

		return array(
			'done'      => $done,
			'total'     => max( 1, (int) $state['units'] ),
			'remaining' => $done ? 0 : max( 1, (int) $state['units'] - (int) $state['units_done'] ),
			'step'      => (string) $step,
			'error'     => (string) $error,
			'backup'    => (string) $state['backup'],
			'key'       => self::$key,
		);
	}

	/**
	 * Advances the import for some seconds.
	 *
	 * @param string $id      ID of the unpacking.
	 * @param int    $seconds Time to work.
	 * @return array done, total, remaining, step and error.
	 */
	public static function step( $id, $seconds = 10 ) {
		$state = self::state( $id );
		if ( ! $state ) {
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
		$engine = new APG_Multisite_Backup_Engine( APG_Multisite_Package::folder( $id ), new APG_Multisite_Backup_Db() );
		if ( ! $engine->lock() ) {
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
		$started = microtime( true );
		$error   = '';
		$step    = $state['step'];
		while ( '' === $error && 'running' === $state['status'] && microtime( true ) - $started < $seconds ) {
			$step = $state['step'];
			switch ( $state['step'] ) {
				case 'create':
					$error = self::step_create( $state );
					break;
				case 'users':
					$error = self::step_users( $state );
					break;
				case 'prepare':
					$error = self::step_prepare( $state );
					break;
				case 'replace':
					$error = self::step_replace( $state );
					break;
				case 'place':
					$error = self::step_place( $state );
					break;
				case 'links':
					$error = self::step_links( $state );
					break;
				case 'files':
					$error = self::step_files( $state, $started, $seconds );
					break;
				case 'finish':
					$error = self::step_finish( $state );
					break;
			}
			self::save( $state );
		}

		if ( '' !== $error ) {
			$state['status']  = 'failed';
			$state['message'] = $error;
			self::save( $state );
		}
		$engine->unlock();

		return self::result( $state, $step, (string) $state['message'] );
	}

	/**
	 * Moves to the next step.
	 *
	 * @param array  $state State.
	 * @param string $next  Next step.
	 */
	private static function next( array &$state, $next ) {
		$state['step']   = $next;
		$state['cursor'] = array(
			'site'  => 0,
			'table' => 0,
			'last'  => null,
		);
		++$state['units_done'];
	}

	/**
	 * Placements, in order.
	 *
	 * @param array $state State.
	 * @return array[]
	 */
	private static function placements( array $state ) {
		return array_values( $state['placements'] );
	}


	/**
	 * Creates the new sites of the network, and notes what every target is before it changes.
	 *
	 * @param array $state State.
	 * @return string Error.
	 */
	private static function step_create( array &$state ) {
		foreach ( $state['placements'] as $source => $placement ) {
			if ( 'new' === $placement['mode'] && ! $placement['target'] ) {
				$network = get_network();
				$owner   = (int) $state['current'];
				if ( ! $owner ) {
					$admin = get_user_by( 'login', (string) current( get_super_admins() ) );
					$owner = $admin ? (int) $admin->ID : 1;
				}
				// wpmu_create_blog() leaves wp_installing() on, and the rest of the request would not find
				// its transients (the download links to revoke after an import).
				$installing = wp_installing();
				// The plugins and theme chosen for new sites are not applied: the package brings its own.
				add_filter( 'apg_multisite_apply_new_site_defaults', '__return_false' );
				$created = wpmu_create_blog( $placement['domain'], $placement['path'], $placement['title'], $owner, array( 'public' => 0 ), $network->id );
				remove_filter( 'apg_multisite_apply_new_site_defaults', '__return_false' );
				wp_installing( $installing );
				if ( is_wp_error( $created ) ) {
					return $created->get_error_message();
				}
				$state['placements'][ $source ]['target'] = (int) $created;
				// Saved at once: a request that dies now must not create the site again.
				self::save( $state );
			}
		}

		foreach ( $state['placements'] as $source => $placement ) {
			$target = (int) $placement['target'];
			if ( is_multisite() ) {
				switch_to_blog( $target );
			}
			$uploads                                       = self::target_uploads( $target );
			$state['placements'][ $source ]['prefix']      = self::target_prefix( $target );
			$state['placements'][ $source ]['home']        = (string) get_option( 'home' );
			$state['placements'][ $source ]['siteurl']     = (string) get_option( 'siteurl' );
			$state['placements'][ $source ]['uploads_dir'] = $uploads['dir'];
			$state['placements'][ $source ]['uploads_url'] = $uploads['url'];
			$state['placements'][ $source ]['public_before'] = (string) get_option( 'blog_public', '1' );
			$state['placements'][ $source ]['admin_email']   = (string) get_option( 'admin_email' );
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
		self::next( $state, 'users' );

		return '';
	}

	/**
	 * Prefix of the tables of a site of this installation.
	 *
	 * @param int $site Site.
	 * @return string
	 */
	private static function target_prefix( $site ) {
		global $wpdb;

		return is_multisite() ? $wpdb->get_blog_prefix( (int) $site ) : $wpdb->prefix;
	}

	/**
	 * Uploads folder of a site of this installation, its own one (see the export).
	 *
	 * @param int $site Site.
	 * @return array dir and url, without trailing slash.
	 */
	private static function target_uploads( $site ) {
		if ( is_multisite() && class_exists( 'APG_Multisite_Media_Module' ) && APG_Multisite_Media_Module::is_sharing() ) {
			$folders = APG_Multisite::instance()->get_module( 'media' )->get_folders( (int) $site );
			return array(
				'dir' => $folders['own'],
				'url' => $folders['own_url'],
			);
		}
		$uploads = wp_upload_dir( null, false );

		return array(
			'dir' => untrailingslashit( (string) $uploads['basedir'] ),
			'url' => untrailingslashit( (string) $uploads['baseurl'] ),
		);
	}

	/*
	 * ---------------------------------------------------------------------------------------------
	 * Users.
	 * ---------------------------------------------------------------------------------------------
	 */

	/**
	 * Merges the next users of the package with those of this installation, and writes the map of
	 * their IDs in a work table.
	 *
	 * @param array $state State.
	 * @return string Error.
	 */
	private static function step_users( array &$state ) {
		global $wpdb;

		$global   = APG_Multisite_Package::global_prefix( $state['work'] );
		$users    = $global . 'users';
		$usermeta = $global . 'usermeta';
		$map      = $global . 'apg_mapa';
		$db       = new APG_Multisite_Backup_Db();

		if ( null === $state['cursor']['last'] ) {
			$db->query( 'CREATE TABLE IF NOT EXISTS ' . APG_Multisite_Backup_Engine::quote( $map ) . ' ( old_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, new_id BIGINT UNSIGNED NOT NULL )' );
			$state['cursor']['last'] = 0;
		}
		if ( ! APG_Multisite_Clone_Jobs::table_exists( $users ) ) {
			self::next( $state, 'prepare' );
			return '';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Unpacked tables of the plugin, names built from its work prefix.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$users}` WHERE ID > %d ORDER BY ID LIMIT %d", (int) $state['cursor']['last'], self::BATCH ), ARRAY_A );
		$live = array_flip( (array) $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->users}" ) );
		foreach ( $rows as $row ) {
			$old = (int) $row['ID'];
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT new_id FROM `{$map}` WHERE old_id = %d", $old ) ) ) {
				$state['cursor']['last'] = $old;
				continue;
			}
			$meta = (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM `{$usermeta}` WHERE user_id = %d ORDER BY umeta_id", $old ), ARRAY_A );

			$existing = '' !== (string) $row['user_email'] ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_email = %s LIMIT 1", $row['user_email'] ) ) : 0;
			if ( $existing ) {
				++$state['users']['matched'];
				$new = $existing;
				// Only their role on the imported sites, when they have none there.
				foreach ( self::site_meta( $state, $meta ) as $key => $value ) {
					if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s LIMIT 1", $new, $key ) ) ) {
						$wpdb->insert(
							$wpdb->usermeta,
							array(
								'user_id'    => $new,
								'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One row.
								'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One row.
							)
						);
					}
				}
			} else {
				$data = array_intersect_key( $row, $live );
				unset( $data['ID'] );
				$login = (string) $row['user_login'];
				$taken = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login = %s LIMIT 1", $login ) );
				if ( $taken ) {
					$n = 2;
					while ( $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login = %s LIMIT 1", $login . '-' . $n ) ) ) {
						++$n;
					}
					$data['user_login'] = $login . '-' . $n;
					++$state['users']['renamed'];
				}
				if ( isset( $data['user_nicename'] ) && $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_nicename = %s LIMIT 1", $data['user_nicename'] ) ) ) {
					$data['user_nicename'] = substr( (string) $data['user_nicename'], 0, 40 ) . '-' . strtolower( wp_generate_password( 4, false ) );
				}
				if ( ! $wpdb->insert( $wpdb->users, $data ) ) {
					return sprintf(
						/* translators: 1: user login, 2: database error. */
						__( 'The user %1$s could not be added: %2$s', 'apg-multisite-suite' ),
						$login,
						$wpdb->last_error
					);
				}
				$new = (int) $wpdb->insert_id;
				++$state['users']['added'];
				foreach ( self::new_user_meta( $state, $meta ) as $item ) {
					$wpdb->insert(
						$wpdb->usermeta,
						array(
							'user_id'    => $new,
							'meta_key'   => $item[0], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One row.
							'meta_value' => $item[1], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One row.
						)
					);
				}
				if ( is_multisite() ) {
					$first = current( $state['placements'] );
					$wpdb->insert(
						$wpdb->usermeta,
						array(
							'user_id'    => $new,
							'meta_key'   => 'primary_blog', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One row.
							'meta_value' => (string) (int) $first['target'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One row.
						)
					);
				}
			}
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$map}` ( old_id, new_id ) VALUES ( %d, %d )", $old, $new ) );
			$state['cursor']['last'] = $old;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( count( $rows ) < self::BATCH ) {
			wp_cache_flush();
			self::next( $state, 'prepare' );
		}

		return '';
	}

	/**
	 * Of the meta of a user of the package, those of the sites imported, under the prefix of the
	 * site each one lands on.
	 *
	 * @param array   $state State.
	 * @param array[] $meta  meta_key and meta_value of the user.
	 * @return array Meta key => value: only the role and the level.
	 */
	private static function site_meta( array $state, array $meta ) {
		$result = array();
		foreach ( $meta as $item ) {
			$key = self::rename_meta_key( $state, (string) $item['meta_key'] );
			if ( null !== $key && ( 'capabilities' === substr( $key, -12 ) || 'user_level' === substr( $key, -10 ) ) ) {
				$result[ $key ] = (string) $item['meta_value'];
			}
		}

		return $result;
	}

	/**
	 * The meta of a new user: the global ones as they are, those of the imported sites under the
	 * prefix of where they land, and none of the other sites of the source.
	 *
	 * @param array   $state State.
	 * @param array[] $meta  meta_key and meta_value of the user.
	 * @return array[] Key and value.
	 */
	private static function new_user_meta( array $state, array $meta ) {
		$result = array();
		foreach ( $meta as $item ) {
			$key = self::rename_meta_key( $state, (string) $item['meta_key'] );
			// Where the user was on the source network.
			if ( null === $key || in_array( $key, array( 'primary_blog', 'source_domain' ), true ) ) {
				continue;
			}
			$result[] = array( $key, (string) $item['meta_value'] );
		}

		return $result;
	}

	/**
	 * A meta key of a user, renamed for this installation.
	 *
	 * @param array  $state State.
	 * @param string $key   Meta key of the package.
	 * @return string|null Null when it belongs to a site of the source that is not imported.
	 */
	private static function rename_meta_key( array $state, $key ) {
		if ( in_array( $key, APG_Multisite_Package::private_user_meta(), true ) ) {
			return null;
		}
		$base = $state['source']['prefix'];
		if ( 0 !== strpos( $key, $base ) ) {
			/*
			 * A global key. A role or a level is never one: under another prefix (wp_2_capabilities
			 * in a package from a network with prefix src_) it would give its user a role on a site
			 * of this installation that is not being imported.
			 */
			return preg_match( '/(capabilities|user_level)$/', $key ) ? null : $key;
		}
		$other_site = (bool) preg_match( '/^' . preg_quote( $base, '/' ) . '[0-9]+_/', $key );
		foreach ( $state['placements'] as $source => $placement ) {
			$prefix = $state['source']['sites'][ $source ]['prefix'];
			if ( 0 !== strpos( $key, $prefix ) ) {
				continue;
			}
			// The main site has the prefix of every site: its own keys are those of no other site.
			if ( $prefix === $base && $other_site ) {
				continue;
			}
			return $placement['prefix'] . substr( $key, strlen( $prefix ) );
		}

		// A key of a site of the source that is not imported (wp_7_capabilities, or wp_capabilities
		// of a main site left out).
		return null;
	}

	/*
	 * ---------------------------------------------------------------------------------------------
	 * Data of the sites.
	 * ---------------------------------------------------------------------------------------------
	 */

	/**
	 * Prepares the unpacked tables of a site: the user IDs of the content, the options named after
	 * the prefix, and what pointed to the source network.
	 *
	 * @param array $state State.
	 * @return string Error.
	 */
	private static function step_prepare( array &$state ) {
		global $wpdb;

		$placements = self::placements( $state );
		if ( ! isset( $placements[ $state['cursor']['site'] ] ) ) {
			self::next( $state, 'replace' );
			return '';
		}
		$placement = $placements[ $state['cursor']['site'] ];
		$work      = $placement['work'];
		$map       = APG_Multisite_Package::global_prefix( $state['work'] ) . 'apg_mapa';
		$has_map   = APG_Multisite_Clone_Jobs::table_exists( $map );
		$source    = $state['source']['sites'][ $placement['site'] ];

		/*
		 * The user IDs are changed in place, so this cannot run twice on a site: a request that died
		 * half way leaves its mark, and the next one stops instead of changing the IDs again.
		 */
		if ( ! empty( $state['cursor']['preparing'] ) ) {
			return __( 'The import was interrupted while adapting a site and cannot go on from there without changing its users twice. Prepare the package again and import it.', 'apg-multisite-suite' );
		}
		$state['cursor']['preparing'] = true;
		if ( ! self::save( $state ) ) {
			return __( 'The state of the import could not be saved: the disk may be full.', 'apg-multisite-suite' );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Unpacked tables of the plugin, names built from its work prefix.
		if ( $has_map ) {
			/**
			 * Filters the columns that hold a user ID, by table (without the prefix of the site),
			 * remapped when a package is imported.
			 *
			 * @since 1.0.0
			 *
			 * @param array $columns Table => columns.
			 */
			$columns = (array) apply_filters( 'apg_multisite_import_user_columns', self::USER_COLUMNS );
			foreach ( $columns as $table => $fields ) {
				$name = $work . $table;
				if ( ! in_array( $name, $placement['tables'], true ) ) {
					continue;
				}
				foreach ( (array) $fields as $field ) {
					$field = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $field );
					// A user who is not in the package (deleted on the source) keeps no ID of another.
					if ( false === $wpdb->query( "UPDATE `{$name}` t LEFT JOIN `{$map}` m ON ( m.old_id = t.`{$field}` ) SET t.`{$field}` = COALESCE( m.new_id, 0 ) WHERE t.`{$field}` > 0" ) ) {
						return self::sql_error( $placement['prefix'] ?? '', $wpdb->last_error );
					}
				}
			}
			/**
			 * Filters the post meta that hold a user ID, remapped when a package is imported.
			 *
			 * @since 1.0.0
			 *
			 * @param string[] $keys Meta keys.
			 */
			$keys = (array) apply_filters( 'apg_multisite_import_user_meta', self::USER_META );
			if ( $keys && in_array( $work . 'postmeta', $placement['tables'], true ) ) {
				$in = implode( ',', array_map( fn( $key ) => $wpdb->prepare( '%s', $key ), $keys ) );
				if ( false === $wpdb->query( "UPDATE `{$work}postmeta` t INNER JOIN `{$map}` m ON ( m.old_id = CAST( t.meta_value AS UNSIGNED ) AND t.meta_value REGEXP '^[0-9]+$' ) SET t.meta_value = m.new_id WHERE t.meta_key IN ( {$in} )" ) ) {
					return self::sql_error( $placement['prefix'] ?? '', $wpdb->last_error );
				}
			}
		}

		if ( in_array( $work . 'options', $placement['tables'], true ) ) {
			// The roles are named after the prefix of the tables.
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE `{$work}options` SET option_name = %s WHERE option_name = %s", $placement['prefix'] . 'user_roles', $source['prefix'] . 'user_roles' ) ) ) {
				return self::sql_error( $placement['prefix'] ?? '', $wpdb->last_error );
			}
			if ( false === $wpdb->query( "DELETE FROM `{$work}options` WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" ) ) {
				return self::sql_error( $placement['prefix'] ?? '', $wpdb->last_error );
			}
		}

		// The media are this site's own now: nothing of the groups of the source. A whole network
		// keeps its groups: every site comes, with its IDs.
		if ( empty( $state['network'] ) && in_array( $work . 'postmeta', $placement['tables'], true ) ) {
			$in = implode( ',', array_map( fn( $key ) => $wpdb->prepare( '%s', $key ), self::MEDIA_META ) );
			if ( false === $wpdb->query( "DELETE FROM `{$work}postmeta` WHERE meta_key IN ( {$in} )" ) ) {
				return self::sql_error( $placement['prefix'] ?? '', $wpdb->last_error );
			}
			// With shared media on this network, they live in the own folder of the site.
			if ( is_multisite() && class_exists( 'APG_Multisite_Media_Module' ) && APG_Multisite_Media_Module::is_sharing() && in_array( $work . 'posts', $placement['tables'], true ) ) {
				if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO `{$work}postmeta` ( post_id, meta_key, meta_value ) SELECT ID, %s, 'own' FROM `{$work}posts` WHERE post_type = 'attachment'", APG_Multisite_Media_Module::STORAGE_META ) ) ) {
					return self::sql_error( $placement['prefix'] ?? '', $wpdb->last_error );
				}
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		$state['placements'][ $placement['site'] ]['pairs'] = self::pairs( $source, $state['placements'][ $placement['site'] ] );
		unset( $state['cursor']['preparing'] );
		++$state['cursor']['site'];
		++$state['units_done'];

		return '';
	}

	/**
	 * Message of a query that failed while importing.
	 *
	 * @param string $where Table or row.
	 * @param string $error Error of the database.
	 * @return string
	 */
	private static function sql_error( $where, $error ) {
		return sprintf(
			/* translators: 1: database table or row, 2: database error. */
			__( 'The import stopped because the database refused a change in %1$s: %2$s', 'apg-multisite-suite' ),
			'' !== (string) $where ? (string) $where : '?',
			'' !== (string) $error ? (string) $error : __( 'unknown error', 'apg-multisite-suite' )
		);
	}

	/**
	 * Replacements of the addresses of a site: those of the source by those of where it lands.
	 *
	 * @param array $source    Site of the source.
	 * @param array $placement Placement.
	 * @return array Search => replacement.
	 */
	private static function pairs( array $source, array $placement ) {
		$strip = function ( $url ) {
			return untrailingslashit( (string) preg_replace( '#^https?:#', '', (string) $url ) );
		};
		$pairs = array();
		foreach ( array( $source['shared_url'], $source['uploads'] ) as $url ) {
			// The shared folder of a whole network is that of the main site of this one.
			$target = $url === $source['shared_url'] && ! empty( $placement['shared_target'] ) ? $placement['shared_target'] : $placement['uploads_url'];
			if ( '' !== $url && '' !== $target ) {
				$pairs[ $strip( $url ) ] = $strip( $target );
			}
		}
		$pairs[ $strip( $source['home'] ) ] = $strip( $placement['home'] );
		if ( $strip( $source['siteurl'] ) !== $strip( $source['home'] ) ) {
			$pairs[ $strip( $source['siteurl'] ) ] = $strip( $placement['siteurl'] );
		}
		// With its scheme, the address takes that of where it lands (an https source on an http
		// server, or the other way round): the longer search wins.
		$scheme = (string) wp_parse_url( (string) $placement['home'], PHP_URL_SCHEME );
		if ( '' !== $scheme ) {
			foreach ( $pairs as $search => $replace ) {
				$pairs[ 'http:' . $search ]  = $scheme . ':' . $replace;
				$pairs[ 'https:' . $search ] = $scheme . ':' . $replace;
			}
		}
		$pairs = array_filter(
			$pairs,
			function ( $replace, $search ) {
				return '' !== $search && $replace !== $search;
			},
			ARRAY_FILTER_USE_BOTH
		);
		foreach ( $pairs as $search => $replace ) {
			$pairs[ str_replace( '/', '\/', $search ) ] = str_replace( '/', '\/', $replace );
			$pairs[ rawurlencode( $search ) ]           = rawurlencode( $replace );
		}

		return $pairs;
	}

	/**
	 * Replaces the addresses in the next batch of rows of the unpacked tables.
	 *
	 * @param array $state State.
	 * @return string Error.
	 */
	private static function step_replace( array &$state ) {
		global $wpdb;

		$placements = self::placements( $state );
		if ( ! isset( $placements[ $state['cursor']['site'] ] ) ) {
			self::next( $state, 'place' );
			return '';
		}
		$placement = $placements[ $state['cursor']['site'] ];
		$pairs     = isset( $placement['pairs'] ) ? (array) $placement['pairs'] : array();
		if ( ! $pairs || ! isset( $placement['tables'][ $state['cursor']['table'] ] ) ) {
			++$state['cursor']['site'];
			$state['cursor']['table'] = 0;
			$state['cursor']['last']  = null;
			++$state['units_done'];
			return '';
		}
		$table   = $placement['tables'][ $state['cursor']['table'] ];
		$columns = self::columns( $table );
		if ( ! $columns['text'] ) {
			return self::next_table( $state );
		}
		$options = 'options' === substr( $table, -7 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Unpacked tables of the plugin; values prepared right here.
		$where = array();
		$args  = array();
		foreach ( $columns['text'] as $column ) {
			foreach ( array_keys( $pairs ) as $search ) {
				$where[] = '`' . $column . '` LIKE %s';
				$args[]  = '%' . $wpdb->esc_like( (string) $search ) . '%';
			}
		}
		$key = $columns['key'];
		$sql = 'SELECT `' . implode( '`, `', array_unique( array_merge( array( $key ), $columns['text'], $options ? array( 'option_name' ) : array() ) ) ) . "` FROM `{$table}` WHERE ( " . implode( ' OR ', $where ) . ' )';
		if ( null !== $state['cursor']['last'] ) {
			$sql   .= " AND `{$key}` > %s";
			$args[] = (string) $state['cursor']['last'];
		}
		$sql .= " ORDER BY `{$key}` LIMIT " . self::BATCH;
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		// A read that failed is not the end of the table.
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return self::sql_error( $table, $wpdb->last_error );
		}

		foreach ( $rows as $row ) {
			if ( $options && in_array( $row['option_name'], self::KEPT_OPTIONS, true ) ) {
				$state['cursor']['last'] = $row[ $key ];
				continue;
			}
			$changes = array();
			foreach ( $columns['text'] as $column ) {
				if ( null === $row[ $column ] ) {
					continue;
				}
				$complete = true;
				$value    = APG_Multisite_Replacer::replace_deep( $row[ $column ], $pairs, $complete );
				if ( $complete && $value !== $row[ $column ] ) {
					$changes[ $column ] = $value;
				} elseif ( ! $complete && count( $state['unsafe'] ) < 100 ) {
					$state['unsafe'][] = $table . ' ' . $row[ $key ] . ' ' . $column;
				}
			}
			if ( $changes ) {
				// The row stays to do until it is written: a failed write stops the import.
				if ( false === $wpdb->update( $table, $changes, array( $key => $row[ $key ] ) ) ) {
					return self::sql_error( $table . ' ' . $row[ $key ], $wpdb->last_error );
				}
				++$state['replaced'];
			}
			$state['cursor']['last'] = $row[ $key ];
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		return count( $rows ) < self::BATCH ? self::next_table( $state ) : '';
	}

	/**
	 * Moves the replacement to the next table.
	 *
	 * @param array $state State.
	 * @return string No error.
	 */
	private static function next_table( array &$state ) {
		++$state['cursor']['table'];
		$state['cursor']['last'] = null;

		return '';
	}

	/**
	 * Text columns and key of an unpacked table. A table without a one-column primary key gets one
	 * of its own, which goes when it is put in place: it is a copy that belongs to nobody yet.
	 *
	 * @param string $table Table.
	 * @return array key and text.
	 */
	private static function columns( $table ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Unpacked table of the plugin.
		$fields  = (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		$primary = array();
		$text    = array();
		foreach ( $fields as $field ) {
			if ( 'PRI' === $field['Key'] ) {
				$primary[] = $field['Field'];
			}
			// The GUID is an identifier, not an address to follow: WordPress never changes it.
			if ( 'guid' !== $field['Field'] && preg_match( '/char|text|json/i', (string) $field['Type'] ) ) {
				$text[] = $field['Field'];
			}
		}
		if ( 1 !== count( $primary ) ) {
			if ( ! $primary ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `apg_fila` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY" );
			} else {
				$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `apg_fila` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE" );
			}
			$primary = array( 'apg_fila' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange

		return array(
			'key'  => $primary[0],
			'text' => array_values( array_diff( $text, $primary ) ),
		);
	}

	/**
	 * Puts the unpacked tables of the next site in place, all at once, and sets what identifies it.
	 *
	 * @param array $state State.
	 * @return string Error.
	 */
	private static function step_place( array &$state ) {
		global $wpdb;

		$placements = self::placements( $state );
		if ( ! isset( $placements[ $state['cursor']['site'] ] ) ) {
			self::next( $state, 'links' );
			return '';
		}
		$placement = $placements[ $state['cursor']['site'] ];
		$db        = new APG_Multisite_Backup_Db();

		if ( ! $placement['placed'] ) {
			$renames = array();
			$old     = array();
			foreach ( $placement['tables'] as $table ) {
				if ( ! APG_Multisite_Clone_Jobs::table_exists( $table ) ) {
					continue;
				}
				// The work column of a table without a key goes before it is anybody's.
				if ( in_array( 'apg_fila', (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ), true ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Unpacked table of the plugin.
					$db->query( "ALTER TABLE `{$table}` DROP COLUMN `apg_fila`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Work column of an unpacked table.
				}
				$target = $placement['prefix'] . substr( $table, strlen( $placement['work'] ) );
				if ( APG_Multisite_Clone_Jobs::table_exists( $target ) ) {
					$aside     = $wpdb->base_prefix . 'apgold_' . substr( $state['id'], -6 ) . '_' . substr( md5( $target ), 0, 8 );
					$renames[] = APG_Multisite_Backup_Engine::quote( $target ) . ' TO ' . APG_Multisite_Backup_Engine::quote( $aside );
					$old[]     = $aside;
				}
				$renames[] = APG_Multisite_Backup_Engine::quote( $table ) . ' TO ' . APG_Multisite_Backup_Engine::quote( $target );
			}
			// One statement: the site changes all at once, or not at all.
			if ( $renames && ! $db->query( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) {
				return __( 'The imported tables could not be put in place, and the site has been left as it was. Database error:', 'apg-multisite-suite' ) . ' ' . $db->error();
			}
			// The replaced tables are in the backup of the database.
			foreach ( $old as $aside ) {
				$db->query( 'DROP TABLE IF EXISTS ' . APG_Multisite_Backup_Engine::quote( $aside ) );
			}
			$state['placements'][ $placement['site'] ]['placed'] = true;
			self::save( $state );
			// What the replaced site was linked with is gone with its content.
			if ( is_multisite() && 'replace' === $placement['mode'] ) {
				APG_Multisite_Translations::forget_site( (int) $placement['target'], 'post' );
				APG_Multisite_Translations::forget_site( (int) $placement['target'], 'term' );
			}
		}

		// What identifies the site is that of where it landed, and this plugin stays active.
		$options = $placement['prefix'] . 'options';
		foreach ( array(
			'siteurl'     => $placement['siteurl'],
			'home'        => $placement['home'],
			'admin_email' => $placement['admin_email'],
		) as $name => $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Options table of the site, name built from its prefix.
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$options}` ( option_name, option_value, autoload ) VALUES ( %s, %s, 'on' ) ON DUPLICATE KEY UPDATE option_value = VALUES( option_value )", $name, $value ) );
		}
		if ( is_multisite() ) {
			clean_blog_cache( (int) $placement['target'] );
			switch_to_blog( (int) $placement['target'] );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		delete_option( 'rewrite_rules' );
		if ( 'new' === $placement['mode'] ) {
			update_option( 'blogname', $placement['title'] );
		}
		if ( ! is_multisite() ) {
			$active = (array) get_option( 'active_plugins', array() );
			if ( ! in_array( APG_MULTISITE_DIRECCION, $active, true ) ) {
				$active[] = APG_MULTISITE_DIRECCION;
				update_option( 'active_plugins', $active );
			}
		}
		// A site from another version of WordPress gets its database updated now, as upgrade.php
		// would do on the next visit to the administration.
		if ( (int) get_option( 'db_version' ) !== (int) $GLOBALS['wp_db_version'] ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			wp_upgrade();
		}
		// A new site of the network is hidden from search engines until someone decides; a replaced
		// one keeps what it had.
		update_option( 'blog_public', 'new' === $placement['mode'] ? '0' : $placement['public_before'] );
		if ( is_multisite() ) {
			restore_current_blog();
		}
		wp_cache_flush();

		++$state['cursor']['site'];
		++$state['units_done'];

		return '';
	}




	/**
	 * Links again, between the sites imported together, the translations they had between them on
	 * the source: the posts and terms keep their IDs, as their tables are put in place whole.
	 *
	 * @param array $state State.
	 * @return string Error.
	 */
	private static function step_links( array &$state ) {
		global $wpdb;

		$table = APG_Multisite_Package::global_prefix( $state['work'] ) . 'apg_multisite_translations';
		if ( count( $state['placements'] ) < 2 || ! APG_Multisite_Clone_Jobs::table_exists( $table ) ) {
			self::next( $state, 'files' );
			return '';
		}
		$sites = array();
		foreach ( $state['placements'] as $source => $placement ) {
			$sites[ (int) $source ] = (int) $placement['target'];
		}
		$in   = implode( ',', array_map( 'intval', array_keys( $sites ) ) );
		$last = (int) $state['cursor']['last'];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Unpacked table of the plugin, name built from its work prefix.
		$groups = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT group_id FROM `{$table}` WHERE blog_id IN ( {$in} ) AND group_id > %d ORDER BY group_id LIMIT %d", $last, self::BATCH ) ) );
		foreach ( $groups as $group ) {
			$members = (array) $wpdb->get_results( $wpdb->prepare( "SELECT blog_id, object_type, object_id, subtype FROM `{$table}` WHERE group_id = %d AND blog_id IN ( {$in} ) ORDER BY id", $group ), ARRAY_A );
			$first   = array_shift( $members );
			foreach ( $members as $member ) {
				if ( $member['object_type'] === $first['object_type'] ) {
					APG_Multisite_Translations::link( $sites[ (int) $first['blog_id'] ], (string) $first['object_type'], (int) $first['object_id'], $sites[ (int) $member['blog_id'] ], (int) $member['object_id'], (string) $member['subtype'] );
				}
			}
			$state['cursor']['last'] = $group;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( count( $groups ) < self::BATCH ) {
			self::next( $state, 'files' );
		}

		return '';
	}

	/**
	 * Moves the files of the package to the uploads folders, some at a time. A file of the same
	 * name already there goes to the folder of the import.
	 *
	 * @param array $state   State.
	 * @param float $started When the step started.
	 * @param int   $seconds Time of the step.
	 * @return string Error.
	 */
	private static function step_files( array &$state, $started, $seconds ) {
		$placements = self::placements( $state );
		if ( ! isset( $placements[ $state['cursor']['site'] ] ) ) {
			self::next( $state, 'finish' );
			return '';
		}
		$placement = $placements[ $state['cursor']['site'] ];
		$folder    = APG_Multisite_Package::folder( $state['id'] );
		$source    = $folder . '/files/' . (int) $placement['site'];
		$target    = untrailingslashit( (string) $placement['uploads_dir'] );
		if ( ! is_dir( $source ) || '' === $target ) {
			++$state['cursor']['site'];
			++$state['units_done'];
			return '';
		}

		$root     = wp_mkdir_p( $target ) ? realpath( $target ) : false;
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $iterator as $file ) {
			if ( $file->isDir() || $file->isLink() ) {
				continue;
			}
			$relative    = ltrim( substr( $file->getPathname(), strlen( $source ) ), '/' );
			$destination = $target . '/' . $relative;
			$directory   = dirname( $destination );
			$real        = wp_mkdir_p( $directory ) ? realpath( $directory ) : false;
			// Never through a folder of the target that is a link to somewhere else.
			if ( false === $root || false === $real || ( $real !== $root && 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) ) {
				return __( 'The files of the package could not be moved to the uploads folder. Give the web server permission to write there.', 'apg-multisite-suite' );
			}
			// Without a backup, in the folder of the package, which goes when the import ends.
			$aside = '';
			$kept  = file_exists( $destination ) ? ( '' !== $aside ? $aside . '/' . APG_Multisite_Backup_Engine::KEPT_FILES : $folder . '/anteriores' ) . '/' . (int) $placement['target'] . '/' . $relative : '';
			if ( '' !== $kept ) {
				wp_mkdir_p( dirname( $kept ) );
				rename( $destination, $kept ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Kept for the undo.
				++$state['files']['kept'];
			}
			if ( ! rename( $file->getPathname(), $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Moved, not copied: the unpacking is not needed any more.
				if ( ! copy( $file->getPathname(), $destination ) ) {
					return __( 'The files of the package could not be moved to the uploads folder. Give the web server permission to write there.', 'apg-multisite-suite' );
				}
				// Copied (another disk): the original goes, or the next request would take it again
				// and set aside, as the file that was there, the one just copied.
				wp_delete_file( $file->getPathname() );
			}
			++$state['files']['moved'];
			if ( microtime( true ) - $started >= $seconds ) {
				return '';
			}
		}

		++$state['cursor']['site'];
		++$state['units_done'];

		return '';
	}

	/**
	 * Ends the import: drops what is left of the unpacking and empties the caches.
	 *
	 * @param array $state State.
	 * @return string Error.
	 */
	private static function step_finish( array &$state ) {
		global $wpdb;

		$db = new APG_Multisite_Backup_Db();
		foreach ( $db->col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . esc_sql( $wpdb->esc_like( $state['work'] ) ) . "%'" ) as $table ) {
			$db->query( 'DROP TABLE IF EXISTS ' . APG_Multisite_Backup_Engine::quote( $table ) );
		}
		wp_cache_flush();
		$state['status']     = 'complete';
		$state['ended']      = time();
		$state['units_done'] = $state['units'];

		return '';
	}
}
