<?php
/**
 * Creation and deletion of stagings.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Steps of the tasks create and delete (see APG_Multisite_Staging_Runner).
 *
 * Creating:
 * - a site of the network: a hidden site of the network made by the site cloner, marked as a
 *   test copy, with the users and roles of production;
 * - the whole network: one staging per site, grouped under one that pushes them together;
 * - a single website: its tables copied under another prefix, its plugins and themes copied,
 *   and the loader that serves it at a subfolder or a subdomain.
 *
 * Then, on every kind, the marks of the staging (its address as fingerprint, where production
 * is), the anonymization when asked for and APG Backup Suite is there, and the photo of every
 * object of production with its own identifier in the map.
 */
class APG_Multisite_Staging_Creator {

	/**
	 * Creates a staging and starts the job that makes it.
	 *
	 * @param array $args {
	 *     What to copy.
	 *
	 *     @type string $kind            site|network|single.
	 *     @type int    $production_blog Site of the network (kind site).
	 *     @type string $host            Subdomain of a single website ('' for the subfolder).
	 *     @type bool   $anonymize       Anonymize the copy with APG Backup Suite.
	 * }
	 * @return int|WP_Error ID of the staging.
	 */
	public static function create( array $args ) {
		// The free version makes the staging of one site of a network.
		$kind = is_multisite() ? 'site' : '';
		if ( '' === $kind || is_multisite() === ( 'single' === $kind ) ) {
			return new WP_Error( 'kind', __( 'That kind of test environment does not exist on this installation.', 'apg-multisite-suite' ) );
		}

		// A test environment of another APG plugin on the same website.
		$neighbour = APG_Multisite_Staging_Neighbours::can_create( $kind, isset( $args['production_blog'] ) ? (int) $args['production_blog'] : 0 );
		if ( is_wp_error( $neighbour ) ) {
			return $neighbour;
		}

		$data = array(
			'anonymize' => ! empty( $args['anonymize'] ),
			'host'      => isset( $args['host'] ) ? strtolower( preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) $args['host'] ) ) : '',
		);

		$production = 0;
		if ( 'site' === $kind ) {
			$production = isset( $args['production_blog'] ) ? (int) $args['production_blog'] : 0;
			$error      = self::check_site( $production );
			if ( is_wp_error( $error ) ) {
				return $error;
			}
		}

		$table_prefix = '';

		$id = APG_Multisite_Staging_Store::add(
			array(
				'kind'            => $kind,
				'production_blog' => $production,
				'table_prefix'    => $table_prefix,
				'status'          => 'creating',
				'data'            => $data,
			)
		);
		if ( ! $id ) {
			return new WP_Error( 'store', __( 'The test environment could not be saved.', 'apg-multisite-suite' ) );
		}


		$job = APG_Multisite_Staging_Runner::start( $id, 'create' );
		if ( is_wp_error( $job ) ) {
			APG_Multisite_Staging_Store::delete( $id );
			return $job;
		}
		APG_Multisite_Log::add(
			'staging',
			'create_start',
			array(
				'blog_id'   => $production,
				'reference' => $kind,
			)
		);

		return $id;
	}

	/**
	 * Whether a site of the network can get a staging.
	 *
	 * @param int $blog_id Site.
	 * @return true|WP_Error
	 */
	private static function check_site( $blog_id ) {
		$site = $blog_id ? get_site( $blog_id ) : null;
		if ( ! $site || (int) $site->deleted || (int) $site->archived || (int) $site->spam ) {
			return new WP_Error( 'site', __( 'Select a valid site.', 'apg-multisite-suite' ) );
		}
		if ( APG_Multisite_Staging_Guard::owns( $blog_id ) || APG_Multisite_Site_Cloner_Module::is_staging( $blog_id ) ) {
			return new WP_Error( 'site', __( 'A test environment cannot have one of its own.', 'apg-multisite-suite' ) );
		}
		foreach ( APG_Multisite_Staging_Store::query( array( 'production_blog' => $blog_id ) ) as $staging ) {
			if ( 'site' === $staging->kind ) {
				return new WP_Error( 'exists', __( 'That site already has a test environment. Delete it first, or refresh it from production.', 'apg-multisite-suite' ) );
			}
		}

		return true;
	}

	/**
	 * Prepares a job of the task.
	 *
	 * @param object $staging Staging.
	 * @param array  $job     Job.
	 * @return array|WP_Error
	 */
	public static function prepare( $staging, array $job ) {
		if ( 'reset' === $job['task'] ) {
			$job['step']  = 'reset';
			$job['total'] = 'network' === $staging->kind ? 0 : self::estimate( $staging );
			return $job;
		}
		if ( 'delete' === $job['task'] ) {
			$job['step']  = 'delete';
			$job['total'] = 'network' === $staging->kind ? count( APG_Multisite_Staging_Store::query( array( 'parent_id' => $staging->id ) ) ) + 1 : 1;
			return $job;
		}

		$job['total'] = 'network' === $staging->kind ? 0 : self::estimate( $staging );

		$job['step'] = 'clone';
		return $job;
	}

	/**
	 * Units of work of a creation, for the progress bar: tables twice, objects once.
	 *
	 * @param object $staging Staging.
	 * @return int
	 */
	private static function estimate( $staging ) {
		global $wpdb;

		$prefix = 'single' === $staging->kind ? $wpdb->prefix : $wpdb->get_blog_prefix( $staging->production_blog );
		$tables = count( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Count of tables.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables of the site, by prefix.
		$objects = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$prefix}posts` WHERE post_type <> 'revision'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$prefix}terms`" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$prefix}options`" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $tables * 2 * 50 + (int) ceil( $objects / 4 ) + ( 'single' === $staging->kind ? 100 : 0 ) + 10;
	}

	/**
	 * Runs the next step of the task.
	 *
	 * @param object $staging Staging.
	 * @param array  $job     Job.
	 * @return array
	 */
	public static function step( $staging, array $job ) {
		try {
			switch ( $job['step'] ) {
				case 'clone':
					return self::step_clone( $staging, $job );
				case 'mark':
					return self::step_mark( $staging, $job );
				case 'photos':
					return self::step_photos( $staging, $job );
				case 'delete':
					return self::step_delete( $staging, $job );
				case 'reset':
					return self::step_reset( $staging, $job );
			}
		} catch ( Throwable $error ) {
			$job['error'] = $error->getMessage();
			return $job;
		}
		$job['step'] = 'done';
		return $job;
	}

	/**
	 * Ends a task: the status of the staging, the log and the message.
	 *
	 * @param object $staging Staging.
	 * @param array  $job     Job.
	 * @return array
	 */
	public static function finish( $staging, array $job ) {
		$failed = '' !== (string) $job['error'];

		if ( 'reset' === $job['task'] ) {
			$job['task'] = 'create';
		}
		if ( 'delete' === $job['task'] ) {
			if ( ! $failed ) {
				APG_Multisite_Staging_Store::delete( $staging->id );
				APG_Multisite_Staging_Guard::reset();
				$job['message'] = __( 'The test environment has been deleted.', 'apg-multisite-suite' );
			}
			APG_Multisite_Log::add(
				'staging',
				'delete',
				array(
					'blog_id'   => $staging->production_blog,
					'reference' => $staging->kind,
					'status'    => $failed ? 'failed' : 'ok',
					'detail'    => array( 'message' => $failed ? $job['error'] : $job['message'] ),
				)
			);
			return $job;
		}

		$status = $failed ? 'failed' : 'ready';
		APG_Multisite_Staging_Store::update( $staging->id, array( 'status' => $status ) );
		if ( ! $failed ) {
			$staging        = APG_Multisite_Staging_Store::get( $staging->id );
			$job['message'] = sprintf(
				/* translators: %s: address of the staging. */
				__( 'The test environment is ready: %s', 'apg-multisite-suite' ),
				'network' === $staging->kind ? __( 'one test environment per site of the network', 'apg-multisite-suite' ) : $staging->address
			);
			$job['redirect'] = '';
		}
		APG_Multisite_Log::add(
			'staging',
			'create',
			array(
				'blog_id'     => $staging->production_blog,
				'target_blog' => $staging->staging_blog,
				'reference'   => $staging->kind,
				'status'      => $failed ? 'failed' : 'ok',
				'detail'      => array( 'message' => $failed ? $job['error'] : $job['message'] ),
			)
		);

		return $job;
	}


	/**
	 * Site of the network: the site cloner makes the copy, in its own job, advanced from here.
	 *
	 * @param object $staging Staging.
	 * @param array  $job     Job.
	 * @return array
	 */
	private static function step_clone( $staging, array $job ) {
		$cloner = APG_Multisite::instance()->get_module( 'cloner' );
		if ( ! $cloner ) {
			$job['error'] = __( 'The site cloner is not available.', 'apg-multisite-suite' );
			return $job;
		}

		if ( empty( $job['clone'] ) ) {
			$clone = $cloner->start_job( self::clone_form( $staging ) );
			if ( is_wp_error( $clone ) ) {
				$job['error'] = $clone->get_error_message();
				return $job;
			}
			$job['clone'] = $clone['id'];
			APG_Multisite_Staging_Store::update( $staging->id, array( 'staging_blog' => (int) $clone['target'] ) );
			$job['pairs']   = self::reverse_pairs( (array) $clone['pairs'] );
			$job['message'] = __( 'Copying the site', 'apg-multisite-suite' );
			return $job;
		}

		$clone = $cloner->advance( (string) $job['clone'] );
		if ( isset( $clone['units'], $clone['remaining'] ) ) {
			$job['done'] = (int) round( ( max( 0, (int) $clone['units'] - (int) $clone['remaining'] ) ) / max( 1, (int) $clone['units'] ) * ( $job['total'] * 0.6 ) );
		}
		if ( 'failed' === $clone['status'] ) {
			$job['error'] = (string) $clone['message'];
		} elseif ( 'done' === $clone['status'] ) {
			$job['step'] = 'mark';
		}

		return $job;
	}

	/**
	 * Values of the form of the site cloner for the staging of a site.
	 *
	 * @param object $staging Staging.
	 * @return array
	 */
	private static function clone_form( $staging ) {
		$site = get_site( $staging->production_blog );
		$slug = 'staging-' . ( is_main_site( $staging->production_blog ) ? 'main' : sanitize_title( trim( (string) ( is_subdomain_install() ? strtok( $site->domain, '.' ) : $site->path ), '/' ) ) );
		$slug = substr( $slug, 0, 50 );
		$base = $slug;
		$n    = 1;
		while ( self::slug_taken( $slug ) ) {
			$slug = $base . '-' . ( ++$n );
		}

		return array(
			'source'      => $staging->production_blog,
			'mode'        => 'new',
			'slug'        => $slug,
			'address'     => 'network',
			'domain'      => '',
			'target'      => 0,
			'title'       => APG_Multisite_Staging_Guard::mark_for_site( $staging->production_blog ) . ' ' . get_blog_option( $staging->production_blog, 'blogname' ),
			'locale'      => '',
			'content'     => 'all',
			'types'       => array(),
			'from'        => '',
			'to'          => '',
			'tables'      => array(),
			'pairs'       => '',
			'flags'       => array(
				'users'         => true,
				'relationships' => false,
				'link'          => false,
				'staging'       => true,
				'files'         => true,
			),
			'full_backup' => false,
			'op'          => self::clone_op( $staging ),
		);
	}

	/**
	 * Name of the operation the clone of a staging is asked under: asking again (a request that
	 * died after starting it) gets the same job instead of a second copy.
	 *
	 * @param object $staging Staging.
	 * @return string
	 */
	private static function clone_op( $staging ) {
		return 'staging' . (int) $staging->id;
	}

	/**
	 * Whether a slug is used by a site of the network.
	 *
	 * @param string $slug Slug.
	 * @return bool
	 */
	private static function slug_taken( $slug ) {
		$network = get_network();
		if ( is_subdomain_install() ) {
			return (bool) get_site_by_path( $slug . '.' . preg_replace( '|^www\.|', '', $network->domain ), $network->path );
		}
		return (bool) domain_exists( $network->domain, $network->path . $slug . '/', $network->id );
	}

	/**
	 * Pairs of the staging turned into pairs that bring the staging back to production.
	 *
	 * @param array $pairs Production text => staging text.
	 * @return array Staging text => production text.
	 */
	private static function reverse_pairs( array $pairs ) {
		$back = array();
		foreach ( $pairs as $from => $to ) {
			$from = (string) $from;
			$to   = (string) $to;
			if ( $from !== $to && '' !== $to && 0 !== strpos( $from, APG_Multisite_Replacer::EXACT ) ) {
				$back[ $to ] = $from;
			}
		}
		return $back;
	}


	/**
	 * Every kind: the marks of the staging, where production is, and the anonymization.
	 *
	 * @param object $staging Staging.
	 * @param array  $job     Job.
	 * @return array
	 */
	private static function step_mark( $staging, array $job ) {
		global $wpdb;

		$staging = APG_Multisite_Staging_Store::get( $staging->id );
			$home   = untrailingslashit( get_home_url( $staging->staging_blog ) );
			$prefix = $wpdb->get_blog_prefix( $staging->staging_blog );
			update_blog_option( $staging->staging_blog, 'apg_multisite_staging_home', $home );
			$admin  = APG_Multisite_Settings::get_page_url( 'staging' );
			$public = get_home_url( $staging->production_blog );

		APG_Multisite_Staging_Store::update(
			$staging->id,
			array(
				'address' => $home,
				'data'    => array(
					'production_home'  => $public,
					'production_admin' => $admin,
					'pairs'            => isset( $job['pairs'] ) ? (array) $job['pairs'] : array(),
					'staging_prefix'   => $prefix,
				),
			)
		);

		if ( ! empty( $staging->data['anonymize'] ) && class_exists( 'APG_Backup_Anonimizar' ) ) {
			// Only the tables of the staging; on a network, never the users, which are shared. Posts
			// for the note of the customer, wc_orders_meta for the address indexes of HPOS and the
			// item meta for coupon_data: an older APG Backup Suite just skips what it does not know.
			$only = array();
			foreach ( array( 'comments', 'posts', 'postmeta', 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'woocommerce_order_itemmeta', 'wc_customer_lookup' ) as $table ) {
				$only[] = $prefix . $table;
			}
			if ( 'single' === $staging->kind ) {
				$only[] = $prefix . 'users';
				$only[] = $prefix . 'usermeta';
			}
			try {
				APG_Backup_Anonimizar::run( 'single' === $staging->kind ? $prefix : $wpdb->base_prefix, array( array( $prefix, $prefix ) ), $only );
			} catch ( Throwable $error ) {
				$job['error'] = $error->getMessage();
				return $job;
			}
			// The transactions of the payments, which APG Backup Suite keeps: with them a refund
			// tried in the staging would be a real one.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.SlowDBQuery -- Tables of the staging, by its prefix.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'wc_orders' ) ) ) ) {
				$wpdb->query( "UPDATE `{$prefix}wc_orders` SET transaction_id = '' WHERE transaction_id <> ''" );
			}
			$wpdb->query( "UPDATE `{$prefix}postmeta` SET meta_value = '' WHERE meta_key = '_transaction_id' AND meta_value <> ''" );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.SlowDBQuery
		}

		$job['step']  = 'photos';
		$job['type']  = 0;
		$job['after'] = '';
		APG_Multisite_Staging_Guard::reset();
		$job['message'] = __( 'Taking the photo of every object', 'apg-multisite-suite' );

		return $job;
	}

	/**
	 * Every kind: the photo of one batch of objects of production, each with its own identifier.
	 * Production and the staging have the same IDs right after the copy.
	 *
	 * @param object $staging Staging.
	 * @param array  $job     Job.
	 * @return array
	 */
	private static function step_photos( $staging, array $job ) {
		$types = APG_Multisite_Staging_Objects::TYPES;
		if ( ! isset( $types[ $job['type'] ] ) ) {
			// Tables of plugins: their checksum on each side, compared whole later.
			$staging = APG_Multisite_Staging_Store::get( $staging->id );
			$prod    = self::production_prefix( $staging );
			$others  = APG_Multisite_Staging_Objects::other_tables( $prod );
			$data    = array(
				'tables'    => array(
					'production' => APG_Multisite_Staging_Objects::checksums( $prod, $others ),
					'staging'    => APG_Multisite_Staging_Objects::checksums( (string) $staging->data['staging_prefix'], $others ),
				),
				// The active plugins and the theme, and on a single website its code.
				'code_base' => array(),
			);
			foreach ( array( 'active_plugins', 'stylesheet', 'template' ) as $option ) {
				$data['code_base'][ $option ] = APG_Multisite_Staging_Objects::raw_option( $prod, $option );
			}
			APG_Multisite_Staging_Store::update( $staging->id, array( 'data' => $data ) );
			$job['step'] = 'done';
			$job['done'] = $job['total'];
			return $job;
		}

		$type   = $types[ $job['type'] ];
		$prefix = self::production_prefix( $staging );
		$keys   = APG_Multisite_Staging_Objects::keys( $type, $prefix, $job['after'] );
		$after  = isset( $keys['__after'] ) ? $keys['__after'] : null;
		unset( $keys['__after'] );

		if ( $keys ) {
			self::record_base( APG_Multisite_Staging_Store::get( $staging->id ), $type, $keys );
			$job['after'] = null !== $after ? $after : end( $keys );
			$job['done']  = min( (int) $job['total'] - 1, (int) $job['done'] + (int) ceil( count( $keys ) / 4 ) );
		}
		// A short batch is the end of the table (options are read until a batch is full).
		if ( count( $keys ) < APG_Multisite_Staging_Objects::BATCH ) {
			++$job['type'];
			$job['after'] = '';
		}

		return $job;
	}

	/**
	 * Records the photos of some objects, on both sides, as the base of the staging. Right after
	 * the copy both sides have the same keys.
	 *
	 * @param object $staging Staging.
	 * @param string $type    Object type.
	 * @param array  $keys    Keys.
	 */
	public static function record_base( $staging, $type, array $keys ) {
		$production = self::production_prefix( $staging );
		$photos     = APG_Multisite_Staging_Objects::photos( new APG_Multisite_Staging_Photo(), $type, $keys, $production );
		$copies     = APG_Multisite_Staging_Objects::photos( new APG_Multisite_Staging_Photo( array( 'pairs' => isset( $staging->data['pairs'] ) ? (array) $staging->data['pairs'] : array() ) ), $type, $keys, self::staging_prefix( $staging ) );
		$subtypes   = APG_Multisite_Staging_Objects::subtypes( $type, $keys, $production );
		$objects    = array();
		foreach ( $photos as $key => $photo ) {
			$objects[] = array(
				'object_type'    => $type,
				'subtype'        => isset( $subtypes[ (string) $key ] ) ? $subtypes[ (string) $key ] : '',
				'production_key' => (string) $key,
				'staging_key'    => (string) $key,
				'origin'         => 'base',
				'photo'          => $photo,
				'staging_photo'  => isset( $copies[ $key ] ) ? $copies[ $key ] : $photo,
			);
		}
		APG_Multisite_Staging_Map::record( $staging->id, $objects );
	}

	/**
	 * Table prefix of production of a staging.
	 *
	 * @param object $staging Staging.
	 * @return string
	 */
	public static function production_prefix( $staging ) {
		global $wpdb;
		return $wpdb->get_blog_prefix( $staging->production_blog );
	}

	/**
	 * Table prefix of the staging.
	 *
	 * @param object $staging Staging.
	 * @return string
	 */
	public static function staging_prefix( $staging ) {
		global $wpdb;
		return $wpdb->get_blog_prefix( $staging->staging_blog );
	}

	/**
	 * Reset: the copy is deleted and made again from production as it is now, with the same
	 * settings; what was done in it and not pushed is lost.
	 *
	 * @param object $staging Staging.
	 * @param array  $job     Job.
	 * @return array
	 */
	private static function step_reset( $staging, array $job ) {
		$children = 'network' === $staging->kind ? APG_Multisite_Staging_Store::query( array( 'parent_id' => $staging->id ) ) : array( $staging );
		foreach ( $children as $child ) {
			$error = self::delete_copy( $child );
			if ( is_wp_error( $error ) ) {
				$job['error'] = $error->get_error_message();
				return $job;
			}
			APG_Multisite_Staging_Map::forget( $child->id );
			APG_Multisite_Staging_Store::update(
				$child->id,
				array(
					'staging_blog' => 0,
					'status'       => 'creating',
					'pushed'       => null,
					'refreshed'    => null,
					'data'         => array(
						'pairs'           => array(),
						'tables'          => array(),
						'undo'            => array(),
						'compared'        => 0,
						'links'           => array(),
						'code_signatures' => array(),
					),
				)
			);
		}
		APG_Multisite_Staging_Guard::reset();

		// From here on it is a creation like the first one.
		$job         = self::prepare( APG_Multisite_Staging_Store::get( $staging->id ), array_merge( $job, array( 'task' => 'create' ) ) );
		$job['task'] = 'reset';

		return $job;
	}

	/**
	 * Deletes the copy: the site of the network or the tables and files of a single website.
	 * The record goes at the end (see finish()).
	 *
	 * @param object $staging Staging.
	 * @param array  $job     Job.
	 * @return array
	 */
	private static function step_delete( $staging, array $job ) {
		if ( 'network' === $staging->kind ) {
			foreach ( APG_Multisite_Staging_Store::query( array( 'parent_id' => $staging->id ) ) as $child ) {
				self::delete_copy( $child );
				APG_Multisite_Staging_Store::delete( $child->id );
				++$job['done'];
				return $job;
			}
		} else {
			$error = self::delete_copy( $staging );
			if ( is_wp_error( $error ) ) {
				$job['error'] = $error->get_error_message();
				return $job;
			}
		}
		$job['step'] = 'done';
		$job['done'] = $job['total'];

		return $job;
	}

	/**
	 * Deletes the copy of one staging.
	 *
	 * @param object $staging Staging.
	 * @return true|WP_Error
	 */
	private static function delete_copy( $staging ) {
		// Without its copy the clone is over: a reset that asked for it again would get the old
		// job back, with the site just deleted, instead of a new copy.
		delete_site_option( 'apg_multisite_op_' . self::clone_op( $staging ) );
		if ( $staging->staging_blog > 1 && get_site( $staging->staging_blog ) && ! is_main_site( $staging->staging_blog ) ) {
			self::delete_shared_uploads( (int) $staging->staging_blog );
			APG_Multisite_Site_Cloner_Module::set_staging( $staging->staging_blog, false );
			// The record lets go of the site first: deleting a site forgets the stagings it is
			// part of (forget_site()), and a reset needs its record to make the copy again.
			APG_Multisite_Staging_Store::update( (int) $staging->id, array( 'staging_blog' => 0 ) );
			if ( ! function_exists( 'wpmu_delete_blog' ) ) {
				require_once ABSPATH . 'wp-admin/includes/ms.php';
			}
			wpmu_delete_blog( $staging->staging_blog, true );
			self::remove_empty_folder( (int) $staging->staging_blog );
		}
		return true;
	}

	/**
	 * WordPress empties the uploads folder of a deleted site but keeps the folder itself: the one
	 * of the copy goes too when nothing is left in it.
	 *
	 * @param int $blog_id Deleted copy.
	 * @return void
	 */
	private static function remove_empty_folder( $blog_id ) {
		if ( ! is_main_site() ) {
			return;
		}
		$folder = untrailingslashit( wp_get_upload_dir()['basedir'] ) . '/sites/' . (int) $blog_id;
		if ( is_dir( $folder ) && array( '.', '..' ) === array_values( (array) scandir( $folder ) ) ) {
			rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Already empty; WP_Filesystem is not loaded in every request that ends a job.
		}
	}

	/**
	 * The media uploaded in the copy of a site go to the folder the network shares when the media
	 * module shares the uploads, not to the folder of the copy that deleting the site removes.
	 * Their files are deleted with the copy, unless another site uses them (a push took them to
	 * production, or they were shared): only attachments no other site has with the same file.
	 *
	 * @param int $blog_id Site of the copy.
	 */
	private static function delete_shared_uploads( $blog_id ) {
		global $wpdb;

		$prefix = $wpdb->get_blog_prefix( $blog_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.SlowDBQuery -- Tables of the sites, by prefix; values prepared.
		$files = (array) $wpdb->get_results( "SELECT f.post_id, f.meta_value FROM `{$prefix}postmeta` f INNER JOIN `{$prefix}postmeta` s ON s.post_id = f.post_id AND s.meta_key = '_apg_multisite_almacen' AND s.meta_value = 'shared' WHERE f.meta_key = '_wp_attached_file'", OBJECT_K );
		$files = array_filter( wp_list_pluck( $files, 'meta_value' ), 'strlen' );
		if ( ! $files ) {
			return;
		}
		foreach ( get_sites(
			array(
				'fields'       => 'ids',
				'number'       => 0,
				'site__not_in' => array( $blog_id ),
			)
		) as $other ) {
			$table = $wpdb->get_blog_prefix( (int) $other ) . 'postmeta';
			$used  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM `{$table}` WHERE meta_key = '_wp_attached_file' AND meta_value IN (" . implode( ', ', array_fill( 0, count( $files ), '%s' ) ) . ')', array_values( $files ) ) );
			$files = array_diff( $files, $used );
			if ( ! $files ) {
				return;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.SlowDBQuery

		// As WordPress deletes them: the file, its sizes and its original, from where it is.
		switch_to_blog( $blog_id );
		foreach ( array_keys( $files ) as $attachment_id ) {
			wp_delete_attachment( (int) $attachment_id, true );
		}
		restore_current_blog();
	}
}
