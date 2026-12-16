<?php
/**
 * WP-CLI commands of APG Multisite Suite.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Clones, jobs, activity log, configuration and checks of APG Multisite Suite.
 *
 * ## EXAMPLES
 *
 *     # Check what the plugin needs.
 *     $ wp apg-multisite check
 *
 *     # Clone site 2 into a new site at /es/.
 *     $ wp apg-multisite clone --source=2 --slug=es --title="Spanish"
 *
 *     # Undo a clone.
 *     $ wp apg-multisite jobs undo 8eg79u13i0sk
 *
 *     # Make a staging of site 2.
 *     $ wp apg-multisite staging create 2
 */
final class APG_Multisite_CLI {

	/**
	 * Checks what the plugin needs to work.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp apg-multisite check
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function check( $args, $assoc_args ) {
		$rows = array();
		foreach ( APG_Multisite_Health::checks() as $check ) {
			$rows[] = array(
				'check'  => $check['label'],
				'status' => $check['status'],
				'detail' => $check['description'],
			);
		}
		WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'check', 'status', 'detail' ) );
	}

	/**
	 * Clones a site into a new one, and waits until it ends.
	 *
	 * ## OPTIONS
	 *
	 * --source=<id>
	 * : Site to clone.
	 *
	 * [--slug=<slug>]
	 * : Address of a new site inside the network.
	 *
	 * [--domain=<domain>]
	 * : Own domain of a new site.
	 *
	 * [--title=<title>]
	 * : Title of a new site.
	 *
	 * [--locale=<locale>]
	 * : Language of the target site.
	 *
	 * [--content=<content>]
	 * : all or none.
	 * ---
	 * default: all
	 * ---
	 *
	 * [--users]
	 * : Copy the members of the source site.
	 *
	 * [--files]
	 * : When the Media module shares the files, give the target its own copy of them. Without shared files, they are always copied.
	 *
	 * [--staging]
	 * : Make the target a test environment.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function clone( $args, $assoc_args ) {
		$target = 0;
		$link   = false;

		$cloner = $this->cloner();
		$job    = $cloner->start_job(
			array(
				'source'  => (int) $assoc_args['source'],
				'mode'    => $target ? 'over' : 'new',
				'address' => isset( $assoc_args['domain'] ) ? 'domain' : 'network',
				'slug'    => isset( $assoc_args['slug'] ) ? (string) $assoc_args['slug'] : '',
				'domain'  => isset( $assoc_args['domain'] ) ? (string) $assoc_args['domain'] : '',
				'target'  => $target,
				'title'   => isset( $assoc_args['title'] ) ? (string) $assoc_args['title'] : '',
				'locale'  => isset( $assoc_args['locale'] ) ? (string) $assoc_args['locale'] : '',
				'content' => 'none' === $assoc_args['content'] ? 'none' : 'all',
				'types'   => array(),
				'pairs'   => '',
				'flags'   => array(
					'users'         => isset( $assoc_args['users'] ),
					// As the form: without shared media the clone always gets its own copy of the files.
					'files'         => ! APG_Multisite_Media_Module::is_sharing() || isset( $assoc_args['files'] ),
					'relationships' => true,
					'link'          => $link,
					'staging'       => isset( $assoc_args['staging'] ),
				),
			)
		);
		if ( is_wp_error( $job ) ) {
			WP_CLI::error( $job->get_error_message() );
		}

		$this->run_job( $job['id'] );
	}

	/**
	 * Lists the jobs of the cloner, or runs, undoes or cancels one.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list, run, undo or cancel.
	 * ---
	 * default: list
	 * ---
	 *
	 * [<id>]
	 * : Job ID.
	 *
	 * [--yes]
	 * : Undo without asking.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function jobs( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? $args[0] : 'list';
		$id     = isset( $args[1] ) ? sanitize_key( $args[1] ) : '';

		if ( 'list' === $action ) {
			WP_CLI\Utils\format_items( 'table', array_values( APG_Multisite_Clone_Jobs::index() ), array( 'id', 'type', 'mode', 'source', 'target', 'status', 'done', 'backup' ) );
			return;
		}

		$job = APG_Multisite_Clone_Jobs::get( $id );
		if ( ! $job ) {
			WP_CLI::error( 'That job does not exist.' );
		}

		switch ( $action ) {
			case 'run':
				$this->run_job( $id );
				return;
			case 'undo':
			case 'cancel':
				if ( 'cancel' === $action && ! in_array( $job['status'], array( 'running', 'paused' ), true ) ) {
					WP_CLI::error( 'Only a running or paused job can be cancelled. Use undo instead.' );
				}
				if ( 'undo' === $action && ( ! APG_Multisite_Clone_Jobs::has_backup( $job ) || in_array( $job['status'], array( 'running', 'paused' ), true ) ) ) {
					WP_CLI::error( 'That job cannot be undone.' );
				}
				WP_CLI::confirm( 'undo' === $action ? 'The site is going to go back to how it was before the job. Go on?' : 'The job is going to stop, and an overwritten site goes back to how it was. Go on?', $assoc_args );
				if ( ! APG_Multisite_Clone_Jobs::lock( $id ) ) {
					WP_CLI::error( 'The job is working right now. Try again in a few seconds.' );
				}
				// Read again under the lock: it may have advanced while the question was answered.
				$job     = APG_Multisite_Clone_Jobs::get( $id );
				if ( 'undo' === $action && '' !== APG_Multisite_Clone_Jobs::changed_since( $job ) ) {
					APG_Multisite_Clone_Jobs::unlock( $id );
					WP_CLI::error( 'Not undone: sites have been created or deleted since this job ended (or its site was deleted), and undoing it would bring back or lose sites. Use a backup instead.' );
				}
				$job = APG_Multisite_Clone_Jobs::has_backup( $job ) ? APG_Multisite_Clone_Jobs::restore( $job ) : $job;
				if ( 'cancel' === $action || empty( $job['restore_failed'] ) ) {
					$job['status'] = 'undo' === $action ? 'restored' : 'cancelled';
				}
				APG_Multisite_Clone_Jobs::save( $job );
				APG_Multisite_Clone_Jobs::unlock( $id );
				if ( ! empty( $job['restore_failed'] ) ) {
					WP_CLI::error( 'Part of the site could not be put back; what is missing is kept to try again.' );
				}
				WP_CLI::success( 'undo' === $action ? 'The site is as it was before the job.' : 'The job has been cancelled.' );
				return;
		}

		WP_CLI::error( 'Unknown action: use list, run, undo or cancel.' );
	}

	/**
	 * Groups of sites: list, create, add or remove sites, delete.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list, create, add, remove or delete.
	 * ---
	 * default: list
	 * ---
	 *
	 * [<group>]
	 * : Name of the new group (create) or slug of the group (add, remove, delete).
	 *
	 * [--sites=<ids>]
	 * : Site IDs separated by commas.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp apg-multisite groups create "Shops" --sites=2,5,7
	 *     $ wp apg-multisite groups add shops --sites=9
	 *     $ wp apg-multisite groups list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function groups( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? $args[0] : 'list';
		$group  = isset( $args[1] ) ? (string) $args[1] : '';
		$sites  = isset( $assoc_args['sites'] ) ? wp_parse_id_list( $assoc_args['sites'] ) : array();

		switch ( $action ) {
			case 'list':
				$rows = array();
				foreach ( APG_Multisite_Site_Groups::all() as $slug => $data ) {
					$rows[] = array(
						'slug'  => $slug,
						'name'  => $data['name'],
						'sites' => implode( ',', $data['sites'] ),
					);
				}
				WP_CLI\Utils\format_items( 'table', $rows, array( 'slug', 'name', 'sites' ) );
				return;
			case 'create':
				$slug = APG_Multisite_Site_Groups::create( $group, $sites );
				if ( is_wp_error( $slug ) ) {
					WP_CLI::error( $slug );
				}
				WP_CLI::success( 'Group created: ' . $slug );
				return;
			case 'add':
			case 'remove':
				if ( ! $sites ) {
					WP_CLI::error( 'Say which sites with --sites.' );
				}
				if ( ! APG_Multisite_Site_Groups::change_sites( $group, $sites, 'add' === $action ) ) {
					WP_CLI::error( 'That group does not exist.' );
				}
				WP_CLI::success( 'Sites of the group: ' . implode( ',', APG_Multisite_Site_Groups::sites( $group ) ) );
				return;
			case 'delete':
				if ( ! APG_Multisite_Site_Groups::delete( $group ) ) {
					WP_CLI::error( 'That group does not exist.' );
				}
				WP_CLI::success( 'Group deleted. Its sites have not been touched.' );
				return;
		}

		WP_CLI::error( 'Unknown action: use list, create, add, remove or delete.' );
	}

	/**
	 * Plugins of the network: the sites where each one is active.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : usage.
	 *
	 * <plugin>...
	 * : Plugin files, as akismet/akismet.php.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp apg-multisite plugins usage akismet/akismet.php
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function plugins( $args, $assoc_args ) {
		$action  = isset( $args[0] ) ? $args[0] : '';
		$plugins = array_slice( $args, 1 );
		if ( ! $plugins ) {
			WP_CLI::error( 'Say which plugin.' );
		}

		if ( 'usage' === $action ) {
			$rows = array();
			foreach ( $plugins as $file ) {
				$rows[] = array(
					'plugin' => $file,
					'sites'  => implode( ',', APG_Multisite_Plugin_Usage::sites_with_plugin( $file ) ),
				);
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'plugin', 'sites' ) );
			return;
		}


		WP_CLI::error( 'Unknown action.' );
	}


	/**
	 * Test environments: create, make again from production and delete.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list, create, status, link, reset or delete.
	 * ---
	 * default: list
	 * ---
	 *
	 * [<id>]
	 * : Staging ID (create: the production site).
	 *
	 * [--anonymize]
	 * : Create: anonymize the copy with APG Backup Suite.
	 *
	 * [--yes]
	 * : Reset or delete without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     # Make a staging of site 2.
	 *     $ wp apg-multisite staging create 2
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function staging( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? $args[0] : 'list';
		$id     = isset( $args[1] ) ? $args[1] : '';
		// As the screen: the work is done as an administrator of the network.
		$this->as_admin();

		$progress = static function ( $job ) {
			if ( empty( $job['busy'] ) ) {
				WP_CLI::log( sprintf( '%s %d/%d %s', isset( $job['step'] ) ? $job['step'] : '', isset( $job['done'] ) ? (int) $job['done'] : 0, isset( $job['total'] ) ? (int) $job['total'] : 0, isset( $job['message'] ) ? $job['message'] : '' ) );
			}
		};
		$end      = static function ( $job ) {
			if ( ! empty( $job['error'] ) ) {
				WP_CLI::error( $job['error'] );
			}
			WP_CLI::success( isset( $job['message'] ) ? $job['message'] : 'Done.' );
		};

		if ( 'list' === $action ) {
			$rows = array();
			foreach ( APG_Multisite_Staging_Store::query() as $staging ) {
				$rows[] = array(
					'id'         => $staging->id,
					'parent'     => $staging->parent_id,
					'kind'       => $staging->kind,
					'production' => $staging->production_blog,
					'staging'    => $staging->staging_blog,
					'address'    => $staging->address,
					'status'     => $staging->status,
					'created'    => $staging->created,
				);
			}
			$columns = array( 'id', 'parent', 'kind', 'production', 'staging', 'address', 'status', 'created' );
			WP_CLI\Utils\format_items( 'table', $rows, $columns );
			return;
		}

		if ( 'create' === $action ) {
			$created = APG_Multisite_Staging_Creator::create(
				array(
					'kind'            => ! is_multisite() ? 'single' : ( 'network' === $id ? 'network' : 'site' ),
					'production_blog' => (int) $id,
					'host'            => isset( $assoc_args['host'] ) ? (string) $assoc_args['host'] : '',
					'anonymize'       => ! empty( $assoc_args['anonymize'] ),
				)
			);
			if ( is_wp_error( $created ) ) {
				WP_CLI::error( $created->get_error_message() );
			}
			WP_CLI::log( sprintf( 'Staging %d.', $created ) );
			$end( APG_Multisite_Staging_Runner::run_all( $created, $progress ) );
			return;
		}

		$staging = APG_Multisite_Staging_Store::get( (int) $id );
		if ( ! $staging ) {
			WP_CLI::error( 'That staging does not exist.' );
		}

		switch ( $action ) {
			case 'status':
				$job = isset( $staging->data['job'] ) ? (array) $staging->data['job'] : array();
				WP_CLI::log( sprintf( 'Status: %s. Last job: %s (%s)%s', $staging->status, isset( $job['task'] ) ? $job['task'] : '-', isset( $job['step'] ) ? $job['step'] : '-', ! empty( $job['error'] ) ? ' — ' . $job['error'] : '' ) );
				if ( APG_Multisite_Staging_Runner::running( $staging ) ) {
					$end( APG_Multisite_Staging_Runner::run_all( $staging->id, $progress ) );
				}
				return;

			case 'link':
				$link = APG_Multisite_Staging_Guard::create_link( $staging->id, 7 );
				if ( '' === $link ) {
					WP_CLI::error( 'The link could not be made.' );
				}
				WP_CLI::log( $link );
				return;

			case 'reset':
			case 'delete':
				$question = 'delete' === $action ? 'The staging is going to be deleted with everything done in it. Go on?' : 'The staging is going to be made again from production; what was done in it is lost. Go on?';
				WP_CLI::confirm( $question, $assoc_args );
				$job = APG_Multisite_Staging_Runner::start( $staging->id, $action );
				if ( is_wp_error( $job ) ) {
					WP_CLI::error( $job->get_error_message() );
				}
				$end( APG_Multisite_Staging_Runner::run_all( $staging->id, $progress ) );
				return;
		}

		$actions = 'list, create, status, link, reset or delete';
		WP_CLI::error( 'Unknown action: use ' . $actions . '.' );
	}


	/**
	 * Runs the batches of a backup or of its restore until it ends, with its progress: a batch
	 * that finds another one working waits and goes on.
	 *
	 * @param callable $step   Runs one batch: receives the backup ID and the seconds it may take.
	 * @param string   $id     Backup ID.
	 * @param string   $prefix Text before the error, when one stops it.
	 * @return array Result of the last batch.
	 */
	private function run_steps( $step, $id, $prefix ) {
		do {
			$result = call_user_func( $step, $id, 30 );
			if ( '' !== $result['error'] && 'busy' !== $result['error'] ) {
				WP_CLI::error( ( empty( $result['changed'] ) ? $prefix : 'The database of the backup is already in place, but the restore could not finish. Run it again to complete it: ' ) . $result['error'] );
			}
			if ( 'busy' === $result['error'] ) {
				sleep( 2 );
			}
			WP_CLI::log( sprintf( '%d/%d', $result['total'] - $result['remaining'], $result['total'] ) );
		} while ( ! $result['done'] );

		return $result;
	}


	/**
	 * Makes, reads and unpacks packages: exports of a site, to be imported elsewhere.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : export, info, unpack, import, list or delete.
	 *
	 * [<arg>]
	 * : The package file (info, unpack) or the ID of its unpacking (import, delete).
	 *
	 * [--site=<id>]
	 * : Site of the package to import. Its only site by default.
	 *
	 * [--mode=<mode>]
	 * : new (a new site of the network) or replace (an existing site; on a single installation,
	 * itself).
	 * ---
	 * default: replace
	 * ---
	 *
	 * [--target=<id>]
	 * : Site of the network to replace.
	 *
	 * [--domain=<domain>]
	 * : Domain of the new site. That of the network by default.
	 *
	 * [--site-path=<path>]
	 * : Path of the new site, on a network of folders. (--path is taken by WP-CLI itself.)
	 *
	 * [--title=<title>]
	 * : Title of the new site. That of the package by default.
	 *
	 * [--sites=<ids>]
	 * : Site of the network to export.
	 *
	 * [--[no-]files]
	 * : With --no-files, the database only, without the uploads.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--after=<after>]
	 * : What happens to the exported site once the package is finished: keep, archive or delete.
	 * ---
	 * default: keep
	 * ---
	 *
	 * [--yes]
	 * : Answer yes to the confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     # Export site 3 of the network.
	 *     $ wp apg-multisite package export --sites=3
	 *
	 *     # Show what a package carries.
	 *     $ wp apg-multisite package info /path/to/package.tar
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function package( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? $args[0] : 'list';
		$arg    = isset( $args[1] ) ? (string) $args[1] : '';

		switch ( $action ) {
			case 'export':
				$sites = isset( $assoc_args['sites'] ) ? array_filter( array_map( 'intval', explode( ',', (string) $assoc_args['sites'] ) ) ) : array();
				if ( isset( $assoc_args['after'] ) && 'delete' === $assoc_args['after'] ) {
					WP_CLI::confirm( 'The exported sites are going to be deleted from the network once the package is finished. Go on?', $assoc_args );
				}
				$id = APG_Multisite_Package::start_export(
					$sites,
					array(
						'files' => WP_CLI\Utils\get_flag_value( $assoc_args, 'files', true ),
						'after' => isset( $assoc_args['after'] ) ? (string) $assoc_args['after'] : 'keep',
					)
				);
				if ( is_wp_error( $id ) ) {
					WP_CLI::error( $id->get_error_message() );
				}
				$this->run_steps( array( 'APG_Multisite_Package', 'export_step' ), $id, '' );
				$state = APG_Multisite_Package::state( $id );
				WP_CLI::success( sprintf( 'Package %1$s: %2$s (%3$s, %4$d files).', $id, APG_Multisite_Package::file( $id ), size_format( (int) $state['bytes'] ), (int) $state['files']['total'] ) );
				return;

			case 'info':
				// A backup of another plugin is read by unpacking it: there is no manifest to show.
				if ( is_file( $arg ) && ! APG_Multisite_Package::is_package( $arg ) ) {
					$error = 'That file is not a package of APG Multisite Suite.';
					WP_CLI::error( $error );
				}
				$inspected = APG_Multisite_Package::inspect( $arg );
				if ( is_wp_error( $inspected ) ) {
					WP_CLI::error( $inspected->get_error_message() );
				}
				$manifest = $inspected['manifest'];
				WP_CLI::log( sprintf( 'Format %1$d, made by %2$s %3$s on %4$s from %5$s (%6$s).', $manifest['version'], $manifest['generator']['name'], $manifest['generator']['version'], $manifest['created'], $manifest['source']['url'], $manifest['source']['multisite'] ? 'network' : 'single installation' ) );
				$rows = array();
				foreach ( $manifest['sites'] as $site ) {
					$rows[] = array(
						'id'     => $site['id'],
						'main'   => $site['main'] ? 'yes' : '',
						'home'   => $site['home'],
						'title'  => $site['title'],
						'locale' => $site['locale'],
						'files'  => isset( $manifest['files']['sites'][ $site['id'] ] ) ? $manifest['files']['sites'][ $site['id'] ] : 0,
					);
				}
				WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'main', 'home', 'title', 'locale', 'files' ) );
				WP_CLI::log( sprintf( '%1$d tables, %2$d rows, %3$d users, %4$d files (%5$s).', count( $manifest['tables'] ), array_sum( wp_list_pluck( $manifest['tables'], 'rows' ) ), $manifest['users'], $manifest['files']['total'], size_format( (int) $manifest['files']['bytes'] ) ) );
				return;

			case 'unpack':
				$id = APG_Multisite_Package::start_unpack( $arg );
				if ( is_wp_error( $id ) ) {
					WP_CLI::error( $id->get_error_message() );
				}
				$this->run_steps( array( 'APG_Multisite_Package', 'unpack_step' ), $id, '' );
				$state = APG_Multisite_Package::state( $id );
				foreach ( $state['skipped'] as $skipped ) {
					WP_CLI::warning( sprintf( 'Left out (%1$s): site %2$d, %3$s', $skipped['reason'], $skipped['site'], $skipped['path'] ) );
				}
				WP_CLI::success( sprintf( 'Unpacked %1$s: %2$d rows under %3$s, %4$d files.', $id, (int) $state['rows'], $state['prefix'], (int) $state['files'] ) );
				return;

			case 'import':
				$manifest = APG_Multisite_Package::manifest( $arg );
				if ( ! $manifest ) {
					WP_CLI::error( 'Unpack the package first.' );
				}
				$site = isset( $assoc_args['site'] ) ? (int) $assoc_args['site'] : (int) $manifest['sites'][0]['id'];
				if ( ! isset( $assoc_args['site'] ) && count( $manifest['sites'] ) > 1 ) {
					WP_CLI::error( 'The package carries several sites: choose one with --site.' );
				}
				if ( 'replace' === $assoc_args['mode'] ) {
					$question = 'The site that receives the package is going to be replaced by it and loses what it has for good: no backup is made. Go on?';
					WP_CLI::confirm( $question, $assoc_args );
				}
				$started = APG_Multisite_Importer::start(
					$arg,
					array(
						array(
							'site'   => $site,
							'mode'   => $assoc_args['mode'],
							'target' => isset( $assoc_args['target'] ) ? (int) $assoc_args['target'] : 0,
							'domain' => isset( $assoc_args['domain'] ) ? (string) $assoc_args['domain'] : '',
							'path'   => isset( $assoc_args['site-path'] ) ? (string) $assoc_args['site-path'] : '',
							'title'  => isset( $assoc_args['title'] ) ? (string) $assoc_args['title'] : '',
						),
					)
				);
				if ( is_wp_error( $started ) ) {
					WP_CLI::error( $started->get_error_message() );
				}
				$key = '';
				do {
					$result = APG_Multisite_Importer::step( $arg, 30 );
					if ( '' !== $result['error'] && 'busy' !== $result['error'] ) {
						WP_CLI::error( $result['error'] );
					}
					$key = '' !== $result['key'] ? $result['key'] : $key;
					WP_CLI::log( sprintf( '%d/%d %s', $result['total'] - $result['remaining'], $result['total'], $result['step'] ) );
				} while ( ! $result['done'] );
				$state = APG_Multisite_Importer::state( $arg );
				foreach ( $state['unsafe'] as $unsafe ) {
					WP_CLI::warning( 'Address not replaced (value that cannot be rebuilt safely): ' . $unsafe );
				}
				WP_CLI::success( sprintf( 'Imported: %1$d users added, %2$d already here, %3$d logins renamed; %4$d rows with new addresses; %5$d files moved, %6$d kept aside.', $state['users']['added'], $state['users']['matched'], $state['users']['renamed'], $state['replaced'], $state['files']['moved'], $state['files']['kept'] ) );
				APG_Multisite_Package::delete( $arg );
				return;


			case 'list':
				$rows = array();
				foreach ( APG_Multisite_Package::all() as $state ) {
					$rows[] = array(
						'id'      => $state['id'],
						'type'    => $state['type'],
						'date'    => wp_date( 'Y-m-d H:i', (int) $state['created'] ),
						'status'  => $state['status'],
						'detail'  => 'export' === $state['type'] ? $state['name'] : $state['prefix'],
						'message' => $state['message'],
					);
				}
				WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'type', 'date', 'status', 'detail', 'message' ) );
				return;

			case 'delete':
				WP_CLI::confirm( 'This package and what was unpacked from it are going to be deleted. Go on?', $assoc_args );
				if ( ! APG_Multisite_Package::delete( $arg ) ) {
					WP_CLI::error( 'The package could not be deleted.' );
				}
				WP_CLI::success( 'The package has been deleted.' );
				return;
		}

		$actions = 'export, info, unpack, import, list or delete';
		WP_CLI::error( 'Unknown action: use ' . $actions . '.' );
	}

	/**
	 * Lists the activity log, or retries what failed.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list or retry.
	 * ---
	 * default: list
	 * ---
	 *
	 * [<id>]
	 * : Row to retry; without it, every failed row is retried.
	 *
	 * [--module=<module>]
	 * : Only this module.
	 *
	 * [--status=<status>]
	 * : ok, failed, retried or pending.
	 *
	 * [--limit=<number>]
	 * : Rows.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function log( $args, $assoc_args ) {
		$filters = array(
			'module' => isset( $assoc_args['module'] ) ? sanitize_key( $assoc_args['module'] ) : '',
			'status' => isset( $assoc_args['status'] ) ? sanitize_key( $assoc_args['status'] ) : '',
		);

		if ( isset( $args[0] ) && 'retry' === $args[0] ) {
			$rows = isset( $args[1] ) ? array( APG_Multisite_Log::get( (int) $args[1] ) ) : APG_Multisite_Log::query( array_merge( $filters, array( 'status' => 'failed' ) ), 1000 );
			$done = 0;
			$left = 0;
			foreach ( array_filter( $rows ) as $row ) {
				if ( APG_Multisite_Log::can_retry( $row ) ) {
					true === APG_Multisite_Log::retry( (int) $row['id'] ) ? ++$done : ++$left;
				}
			}
			WP_CLI::success( sprintf( 'Retried: %d done, %d failed again.', $done, $left ) );
			return;
		}

		$rows = array();
		foreach ( APG_Multisite_Log::query( $filters, (int) $assoc_args['limit'] ) as $row ) {
			$row['detail'] = isset( $row['detail']['message'] ) ? $row['detail']['message'] : '';
			$rows[]        = $row;
		}
		WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'id', 'created', 'module', 'action', 'status', 'blog_id', 'object_id', 'target_blog', 'target_id', 'quantity', 'reference', 'detail' ) );
	}

	/**
	 * Exports or imports the configuration of the plugin.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : export or import.
	 *
	 * [<file>]
	 * : File to import, or to export into (the screen when empty).
	 *
	 * [--structure]
	 * : Import the relationships and languages too.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function config( $args, $assoc_args ) {
		if ( 'export' === $args[0] ) {
			$json = wp_json_encode( APG_Multisite_Config::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( isset( $args[1] ) ) {
				file_put_contents( $args[1], $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A file named by the operator.
				WP_CLI::success( 'Configuration exported.' );
			} else {
				WP_CLI::line( $json );
			}
			return;
		}

		if ( 'import' !== $args[0] || empty( $args[1] ) || ! is_readable( $args[1] ) ) {
			WP_CLI::error( 'Use: wp apg-multisite config import <file> [--structure]' );
		}
		$data   = json_decode( (string) file_get_contents( $args[1] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file named by the operator.
		$result = is_array( $data ) ? APG_Multisite_Config::import( $data, isset( $assoc_args['structure'] ) ) : new WP_Error( 'config', 'The file is not JSON.' );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( 'Configuration imported.' );
	}

	/**
	 * Runs a job until it ends, with a progress bar.
	 *
	 * @param string $id Job ID.
	 */
	private function run_job( $id ) {
		$cloner   = $this->cloner();
		$job      = APG_Multisite_Clone_Jobs::get( $id );
		$progress = WP_CLI\Utils\make_progress_bar( 'Job ' . $id, max( 1, (int) $job['units'] ) );
		$done     = 0;

		while ( $job && 'running' === $job['status'] ) {
			$job = $cloner->advance( $id );
			$now = (int) $job['units'] - (int) $job['remaining'];
			if ( $now > $done ) {
				$progress->tick( $now - $done );
				$done = $now;
			}
		}
		$progress->finish();
		wp_clear_scheduled_hook( APG_Multisite_Clone_Jobs::CRON_HOOK, array( $id ) );

		if ( 'done' !== $job['status'] ) {
			WP_CLI::error( isset( $job['message'] ) ? (string) $job['message'] : 'The job did not end.' );
		}
		WP_CLI::success( (string) $job['message'] );
	}

	/**
	 * Translations between the sites of a language group: their status, duplicating some content to translate it, and linking existing content.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status, duplicate, link, translate (machine translation) or queue (of machine translation: list or run).
	 *
	 * [<id>...]
	 * : duplicate and translate: IDs of the content of --site. queue: list (default) or run.
	 *
	 * [--site=<id>]
	 * : Site of the content (status, duplicate, link).
	 *
	 * [--target=<id>]
	 * : Site of the language to translate into (duplicate, link).
	 *
	 * [--types=<types>]
	 * : status: content types, separated by commas. Every type of the Content module by default.
	 *
	 * [--post=<id>]
	 * : link: content of --site.
	 *
	 * [--target-post=<id>]
	 * : link: content of --target that is its translation.
	 *
	 * [--format=<format>]
	 * : status and queue: table, csv, json or yaml.
	 *
	 * [--update]
	 * : translate: translate again the translations that already exist, also if they were edited by hand.
	 *
	 * [--now]
	 * : translate: translate right away instead of leaving it to the queue in the background.
	 *
	 * ## EXAMPLES
	 *
	 *     # How much of site 1 is translated into each language.
	 *     $ wp apg-multisite translations status --site=1
	 *
	 *     # Duplicate two posts of site 1 to translate them into the language of site 3.
	 *     $ wp apg-multisite translations duplicate 12 15 --site=1 --target=3
	 *
	 *     # Link post 12 of site 1 with post 40 of site 2, its translation.
	 *     $ wp apg-multisite translations link --site=1 --post=12 --target=2 --target-post=40
	 *
	 *     # Duplicate post 12 of site 1 into site 2 and translate it by machine, right away.
	 *     $ wp apg-multisite translations translate 12 --site=1 --target=2 --now
	 *
	 *     # Run the queue of machine translation now.
	 *     $ wp apg-multisite translations queue run
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function translations( $args, $assoc_args ) {
		if ( ! APG_Multisite::is_module_enabled( 'content' ) ) {
			WP_CLI::error( 'The Content module is off.' );
		}

		$action = isset( $args[0] ) ? $args[0] : '';
		$types  = isset( $assoc_args['types'] ) ? array_filter( array_map( 'sanitize_key', explode( ',', (string) $assoc_args['types'] ) ) ) : APG_Multisite_Content_Module::get_post_types();

		switch ( $action ) {
			case 'status':
				$site = $this->site_arg( $assoc_args, 'site' );
				switch_to_blog( $site );
				$rows = array();
				foreach ( APG_Multisite_Content_Admin::instance()->get_other_language_sites() as $language ) {
					$counts = APG_Multisite_Translation_Status::counts( $language, $types );
					$rows[] = array(
						'site'       => $language,
						'language'   => APG_Multisite_Languages::get( $language )['name'],
						'missing'    => $counts['missing'],
						'draft'      => $counts['draft'],
						'outdated'   => $counts['outdated'],
						'up_to_date' => $counts['done'],
					);
				}
				restore_current_blog();
				if ( ! $rows ) {
					WP_CLI::error( 'That site has no other languages.' );
				}
				WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'site', 'language', 'missing', 'draft', 'outdated', 'up_to_date' ) );
				return;


			case 'duplicate':
				$site   = $this->site_arg( $assoc_args, 'site' );
				$target = $this->site_arg( $assoc_args, 'target' );
				$ids    = array_filter( array_map( 'absint', array_slice( $args, 1 ) ) );
				if ( ! $ids ) {
					WP_CLI::error( 'Give the IDs of the content to duplicate.' );
				}
				$this->as_admin();
				switch_to_blog( $site );
				$admin = APG_Multisite_Content_Admin::instance();
				if ( ! in_array( $target, $admin->get_other_language_sites(), true ) ) {
					restore_current_blog();
					WP_CLI::error( 'The target site is not a language of that site.' );
				}
				$failed = 0;
				foreach ( $ids as $id ) {
					$post = get_post( $id );
					if ( ! $post || ! in_array( $post->post_type, APG_Multisite_Content_Module::get_post_types(), true ) ) {
						WP_CLI::warning( sprintf( '%d: it is not content the Content module translates.', $id ) );
						++$failed;
						continue;
					}
					if ( ! APG_Multisite_Translate_Site::needs_copy( $site, $id, $target ) ) {
						WP_CLI::log( sprintf( '%d: already translated (%d).', $id, (int) APG_Multisite_Translations::get_translation( $site, 'post', $id, $target ) ) );
						continue;
					}
					$new = $admin->translate_post( $id, $target );
					if ( is_wp_error( $new ) ) {
						WP_CLI::warning( sprintf( '%d: %s', $id, $new->get_error_message() ) );
						++$failed;
						continue;
					}
					WP_CLI::log( sprintf( '%d -> %d', $id, (int) $new ) );
				}
				restore_current_blog();
				if ( $failed ) {
					WP_CLI::error( sprintf( '%d could not be duplicated.', $failed ) );
				}
				WP_CLI::success( 'Done.' );
				return;

			case 'link':
				$site        = $this->site_arg( $assoc_args, 'site' );
				$target      = $this->site_arg( $assoc_args, 'target' );
				$post_id     = isset( $assoc_args['post'] ) ? absint( $assoc_args['post'] ) : 0;
				$target_post = isset( $assoc_args['target-post'] ) ? absint( $assoc_args['target-post'] ) : 0;
				if ( ! in_array( $target, APG_Multisite_Content_Module::get_language_sites( $site ), true ) || $target === $site ) {
					WP_CLI::error( 'The target site is not a language of that site.' );
				}
				switch_to_blog( $site );
				$type = $post_id ? (string) get_post_type( $post_id ) : '';
				restore_current_blog();
				switch_to_blog( $target );
				$target_type = $target_post ? (string) get_post_type( $target_post ) : '';
				restore_current_blog();
				if ( '' === $type || $type !== $target_type ) {
					WP_CLI::error( 'Give two existing pieces of content of the same type with --post and --target-post.' );
				}
				APG_Multisite_Translations::link( $site, 'post', $post_id, $target, $target_post, $type );
				APG_Multisite_Translations::mark_synced( $target, 'post', $target_post, $site, $post_id );
				foreach ( array(
					$site   => $post_id,
					$target => $target_post,
				) as $blog => $id ) {
					switch_to_blog( $blog );
					APG_Multisite_Cloner::schedule_url_refresh( 'post', $id );
					restore_current_blog();
				}
				WP_CLI::success( 'Linked.' );
				return;

			case 'translate':
				if ( ! APG_Multisite_MT::is_enabled() ) {
					WP_CLI::error( 'Machine translation is off, or no provider is set up.' );
				}
				$site   = $this->site_arg( $assoc_args, 'site' );
				$target = $this->site_arg( $assoc_args, 'target' );
				$ids    = array_filter( array_map( 'absint', array_slice( $args, 1 ) ) );
				if ( ! $ids ) {
					WP_CLI::error( 'Give the IDs of the content to translate.' );
				}
				// As duplicate: only into a language of that site, never into any site of the network.
				switch_to_blog( $site );
				$languages = APG_Multisite_Content_Admin::instance()->get_other_language_sites();
				restore_current_blog();
				if ( ! in_array( $target, $languages, true ) ) {
					WP_CLI::error( 'The target site is not a language of that site.' );
				}
				if ( ! APG_Multisite_MT::for_site( $target ) ) {
					WP_CLI::error( 'No provider is set up to translate into the target site.' );
				}
				$this->as_admin();
				$update = WP_CLI\Utils\get_flag_value( $assoc_args, 'update', false );
				$jobs   = array();
				foreach ( $ids as $id ) {
					$existing = (int) APG_Multisite_Translations::get_translation( $site, 'post', $id, $target );
					if ( $existing && ! $update ) {
						WP_CLI::log( sprintf( '%d: already translated (%d); use --update to translate it again.', $id, $existing ) );
						continue;
					}
					$jobs[ $id ] = APG_Multisite_MT_Queue::add( 'post', $site, $id, $target, $existing, $existing ? 'force' : 'new' );
				}
				if ( ! WP_CLI\Utils\get_flag_value( $assoc_args, 'now', false ) ) {
					WP_CLI::success( sprintf( '%d in the queue.', count( array_filter( $jobs ) ) ) );
					return;
				}
				$failed = 0;
				foreach ( $jobs as $id => $job_id ) {
					$job = APG_Multisite_MT_Queue::get( (int) $job_id );
					if ( $job && 'pending' === $job['status'] ) {
						APG_Multisite_MT_Queue::execute( $job );
						$job = APG_Multisite_MT_Queue::get( (int) $job_id );
					}
					if ( $job && 'done' === $job['status'] ) {
						WP_CLI::log( sprintf( '%d -> %d %s', $id, (int) $job['target_id'], $job['message'] ) );
					} else {
						++$failed;
						WP_CLI::warning( sprintf( '%d: %s', $id, $job ? $job['message'] : 'not queued' ) );
					}
				}
				if ( $failed ) {
					WP_CLI::error( sprintf( '%d could not be translated now; those worth retrying stay in the queue.', $failed ) );
				}
				WP_CLI::success( 'Done.' );
				return;

			case 'queue':
				$sub = isset( $args[1] ) ? $args[1] : 'list';
				if ( 'run' === $sub ) {
					$done = APG_Multisite_MT_Queue::run( 300 );
					WP_CLI::success( sprintf( '%d jobs run; %d waiting.', $done, APG_Multisite_MT_Queue::count_waiting() ) );
					return;
				}
				global $wpdb;
				$table = APG_Multisite_MT_Queue::table();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
				$rows = $wpdb->get_results( "SELECT id, object_type, source_blog, source_id, target_blog, target_id, mode, status, attempts, run_after, message FROM {$table} WHERE status IN ('pending','failed') ORDER BY id", ARRAY_A );
				WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', (array) $rows, array( 'id', 'object_type', 'source_blog', 'source_id', 'target_blog', 'target_id', 'mode', 'status', 'attempts', 'run_after', 'message' ) );
				return;
		}

		$actions = 'status, duplicate, link, translate or queue';
		WP_CLI::error( 'Unknown action: use ' . $actions . '.' );
	}



	/**
	 * A site given in a named argument, which must exist.
	 *
	 * @param array  $assoc_args Named arguments.
	 * @param string $key        Argument.
	 * @return int
	 */
	private function site_arg( array $assoc_args, $key ) {
		$site = isset( $assoc_args[ $key ] ) ? absint( $assoc_args[ $key ] ) : 0;
		if ( ! $site || ! APG_Multisite_Network::instance()->site_exists( $site ) ) {
			WP_CLI::error( sprintf( 'Give an existing site with --%s.', $key ) );
		}
		return $site;
	}

	/**
	 * Without --user, runs as the first network administrator: what the plugin does checks the
	 * permissions of whoever does it, and WP-CLI has nobody.
	 */
	private function as_admin() {
		if ( get_current_user_id() ) {
			return;
		}
		foreach ( get_super_admins() as $login ) {
			$user = is_string( $login ) && '' !== $login ? get_user_by( 'login', $login ) : false;
			if ( $user ) {
				wp_set_current_user( $user->ID );
				return;
			}
		}
		// A single website has no network administrators: its first administrator.
		if ( ! is_multisite() ) {
			$admins = get_users(
				array(
					'role'    => 'administrator',
					'number'  => 1,
					'orderby' => 'ID',
					'fields'  => 'ID',
				)
			);
			if ( $admins ) {
				wp_set_current_user( (int) $admins[0] );
				return;
			}
		}
		WP_CLI::error( 'There is no network administrator to run it as: use --user.' );
	}

	/**
	 * A message of the settings screen as plain text: its line breaks as line breaks.
	 *
	 * @param mixed $html Message.
	 * @return string
	 */
	private static function text( $html ) {
		$text = preg_replace( '#<br\s*/?>|</p>|</li>#i', "\n", (string) $html );
		return trim( preg_replace( "/[ \t]+/", ' ', wp_strip_all_tags( (string) $text ) ) );
	}


	/**
	 * Runs, batch after batch, a process of the settings screen: the same code the browser calls,
	 * as the first network administrator, until nothing remains.
	 *
	 * @param callable $handler AJAX handler.
	 * @param string   $nonce   Nonce action of the handler.
	 * @param array    $fields  Fields the browser would send.
	 * @return array The last answer.
	 */
	private function drive_ajax( $handler, $nonce, array $fields ) {
		$this->as_admin();

		// wp_send_json() ends with wp_die(): here it only stops the handler.
		add_filter( 'wp_doing_ajax', '__return_true' );
		$stop = function () {
			return function () {
				throw new RuntimeException( 'apg_multisite_cli_stop' );
			};
		};
		add_filter( 'wp_die_ajax_handler', $stop );

		$state    = '';
		$progress = null;
		$done     = 0;
		$answer   = array();
		do {
			$_POST    = array_merge(
				$fields,
				array(
					'nonce'      => wp_create_nonce( $nonce ),
					'state'      => $state,
					'batch_size' => 10,
				)
			);
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The request this command builds itself, with its nonce.

			ob_start();
			try {
				call_user_func( $handler );
			} catch ( RuntimeException $e ) {
				if ( 'apg_multisite_cli_stop' !== $e->getMessage() ) {
					ob_end_clean();
					throw $e;
				}
			}
			$output = ob_get_clean();
			$json   = json_decode( (string) $output, true );

			if ( ! is_array( $json ) ) {
				WP_CLI::error( 'Unexpected answer: ' . wp_strip_all_tags( (string) $output ) );
			}
			if ( empty( $json['success'] ) ) {
				WP_CLI::error( isset( $json['data']['message'] ) ? wp_strip_all_tags( (string) $json['data']['message'] ) : 'The process has failed.' );
			}

			$answer = (array) $json['data'];
			if ( ! empty( $answer['busy'] ) ) {
				sleep( 2 );
				continue;
			}
			if ( null === $progress && ! empty( $answer['total'] ) ) {
				$progress = WP_CLI\Utils\make_progress_bar( 'Working', (int) $answer['total'] );
			}
			if ( $progress && isset( $answer['total'], $answer['remaining'] ) ) {
				$now = max( 0, (int) $answer['total'] - (int) $answer['remaining'] );
				if ( $now > $done ) {
					$progress->tick( $now - $done );
					$done = $now;
				}
			}
			$state = isset( $answer['state'] ) ? (string) $answer['state'] : '';
		} while ( ! empty( $answer['busy'] ) || ( isset( $answer['remaining'] ) && (int) $answer['remaining'] > 0 ) );

		if ( $progress ) {
			$progress->finish();
		}
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $stop );
		$_POST    = array();
		$_REQUEST = array();

		$answer['message'] = isset( $answer['message'] ) ? $answer['message'] : '';

		return $answer;
	}

	/**
	 * Site cloner module.
	 *
	 * @return APG_Multisite_Site_Cloner_Module
	 */
	private function cloner() {
		if ( ! APG_Multisite::is_module_enabled( 'cloner' ) ) {
			WP_CLI::error( 'The Site cloning module is off.' );
		}
		return APG_Multisite::instance()->get_module( 'cloner' );
	}
}
