<?php
/**
 * Installation, version changes and migration from Multisite Shared Media.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sets the plugin up on activation, detects up- and downgrades and imports the data of the
 * Multisite Shared Media plugin this one replaces.
 */
class APG_Multisite_Upgrades {

	/**
	 * Main file of the plugin this one replaces.
	 */
	const LEGACY_PLUGIN = 'multisite-shared-media/multisite-shared-media.php';

	/**
	 * Post meta keys of the legacy plugin and the keys they are copied to.
	 */
	const LEGACY_META = array(
		'msm_original_file'    => 'apg_multisite_media_original_file',
		'msm_replication_info' => 'apg_multisite_media_replication_info',
		'msm_ignored'          => 'apg_multisite_media_ignored',
	);

	/**
	 * Schema version: the number of the last step of migrate(). Every change of the tables or of
	 * the stored data gets a new step, run once and in order on every network.
	 */
	const SCHEMA = 7;

	/**
	 * Network option with the last migration step applied.
	 */
	const SCHEMA_OPTION = 'apg_multisite_schema';

	/**
	 * Runs the migration steps this network has not applied yet, in order. Each one is saved as
	 * soon as it is done, so an interrupted upgrade goes on from the step that failed.
	 */
	public static function migrate() {
		global $wpdb;

		$current = (int) get_site_option( self::SCHEMA_OPTION, 0 );

		for ( $step = $current + 1; $step <= self::SCHEMA; $step++ ) {
			switch ( $step ) {
				case 1:
					APG_Multisite_Translations::install();
					$done = self::table_exists( APG_Multisite_Translations::table() );
					break;
				case 2:
					APG_Multisite_Log::install();
					$done = self::table_exists( APG_Multisite_Log::table() );
					break;
				case 3:
					// Status of the translations: what each one was translated from, and when.
					APG_Multisite_Translations::install();
					$table = APG_Multisite_Translations::table();
					$done  = (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'synced' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checking the schema of the plugin's own table.
					break;
				case 4:
					// Earlier formats of the catch-up: a single journal option, and product tasks
					// without the changed field. The tasks are built again from the journal.
					delete_site_option( 'apg_multisite_corte_diario' );
					delete_site_option( 'apg_multisite_corte_bloqueo' );
					$tasks = get_site_option( 'apg_multisite_corte_tareas' );
					if ( is_array( $tasks ) && isset( $tasks['tareas'] ) ) {
						foreach ( (array) $tasks['tareas'] as $task ) {
							if ( isset( $task['tipo'] ) && 'product' === $task['tipo'] && ! isset( $task['campo'] ) ) {
								delete_site_option( 'apg_multisite_corte_tareas' );
								break;
							}
						}
					}
					$done = true;
					break;
				case 5:
					// Machine translation: its memory and its queue.
					APG_Multisite_MT_Memory::install();
					APG_Multisite_MT_Queue::install();
					$done = self::table_exists( APG_Multisite_MT_Memory::table() ) && self::table_exists( APG_Multisite_MT_Queue::table() );
					break;
				case 6:
					// Staging: the environments, the map of their objects and the journal of production.
					APG_Multisite_Staging_Store::install();
					APG_Multisite_Staging_Map::install();
					$done = self::table_exists( APG_Multisite_Staging_Store::table() ) && self::table_exists( APG_Multisite_Staging_Map::table() );
					break;
				case 7:
					// Staging: the changes found by each comparison, and the photo of each side.
					APG_Multisite_Staging_Map::install();
					$done = self::table_exists( APG_Multisite_Staging_Map::table() );
					break;
				default:
					$done = true;
			}

			// A step is only recorded once it is verified; otherwise it runs again next time.
			if ( ! $done ) {
				return;
			}
			update_site_option( self::SCHEMA_OPTION, $step );
		}
	}

	/**
	 * Whether a table exists, checked live.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	public static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking the schema.
	}

	/**
	 * Runs on network activation. Creates the tables, and on the first install imports the legacy
	 * data when there is any, or links every site with every other one.
	 */
	public static function install() {
		self::migrate();

		if ( '' !== (string) get_site_option( 'apg_multisite_db_version', '' ) ) {
			return;
		}

		$network = APG_Multisite_Network::instance();
		foreach ( array( 'users', 'content' ) as $module ) {
			$network->link_all( $module );
		}

		if ( self::has_legacy_data() ) {
			self::migrate_legacy();
		} else {
			$network->link_all( 'media' );
		}

		update_site_option( 'apg_multisite_db_version', APG_MULTISITE_VERSION );
	}

	/**
	 * Compares the stored version with the files and reacts to any difference. Runs in the admin.
	 */
	public function __construct() {
		$file_version = APG_MULTISITE_VERSION;
		$db_version   = (string) get_site_option( 'apg_multisite_db_version', '' );

		if ( '' === $db_version ) {
			// Activated without the activation hook (for example, files copied in place).
			self::install();
			$db_version = $file_version;
		} elseif ( self::SCHEMA !== (int) get_site_option( self::SCHEMA_OPTION, 0 ) ) {
			self::migrate();
		}

		if ( version_compare( $db_version, $file_version, '<' ) ) {
			$this->process_upgrade( $file_version );
		} elseif ( version_compare( $db_version, $file_version, '>' ) ) {
			$this->process_downgrade( $db_version, $file_version );
		}

		foreach ( array( 'apg_multisite_updated_msg', 'apg_multisite_migrated_msg' ) as $transient ) {
			if ( get_site_transient( $transient ) ) {
				add_action( 'network_admin_notices', array( $this, 'display_success_notices' ) );
				break;
			}
		}
		if ( get_site_transient( 'apg_multisite_downgrade_msg' ) ) {
			add_action( 'network_admin_notices', array( $this, 'display_downgrade_warning' ) );
		}
	}

	/**
	 * Whether the legacy plugin left settings or relationships on this network.
	 *
	 * @return bool
	 */
	private static function has_legacy_data() {
		return false !== get_site_option( 'msm_sharing_settings' ) || false !== get_site_option( 'msm_relationships' );
	}

	/**
	 * Imports the legacy settings, relationships and post meta, then deactivates the legacy
	 * plugin: both running together would replicate every upload twice.
	 *
	 * The legacy meta is copied, not renamed, so the old plugin can be reactivated if needed.
	 */
	private static function migrate_legacy() {
		global $wpdb;

		$legacy  = get_site_option( 'msm_sharing_settings', array() );
		$legacy  = is_array( $legacy ) ? $legacy : array();
		$options = APG_Multisite::get_options();

		$options['modules']['media'] = ( isset( $legacy['msm_do_share_media'] ) && 'yes' === $legacy['msm_do_share_media'] ) ? 'yes' : 'no';
		$options['media']            = array(
			'delete' => ( isset( $legacy['msm_do_delete_shared_media'] ) && 'yes' === $legacy['msm_do_delete_shared_media'] ) ? 'yes' : 'no',
		);
		APG_Multisite::update_options( $options );

		$relationships = get_site_option( 'msm_relationships', array() );
		APG_Multisite_Network::instance()->save_map( 'media', is_array( $relationships ) ? $relationships : array() );

		$copied = 0;
		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			switch_to_blog( $site_id );

			foreach ( self::LEGACY_META as $old_key => $new_key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off bulk copy of meta rows; the meta cache is flushed right after.
				$copied += (int) $wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value )
							SELECT old.post_id, %s, old.meta_value
							FROM {$wpdb->postmeta} old
							LEFT JOIN {$wpdb->postmeta} existing ON ( existing.post_id = old.post_id AND existing.meta_key = %s )
							WHERE old.meta_key = %s AND existing.meta_id IS NULL",
						$new_key,
						$new_key,
						$old_key
					)
				);
			}

			restore_current_blog();
		}

		if ( wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		} else {
			wp_cache_flush();
		}

		APG_Multisite_Network::instance()->initialize();

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active_for_network( self::LEGACY_PLUGIN ) || is_plugin_active( self::LEGACY_PLUGIN ) ) {
			deactivate_plugins( self::LEGACY_PLUGIN, true, true );
		}

		update_site_option( 'apg_multisite_migrated_from_legacy', time() );
		set_site_transient(
			'apg_multisite_migrated_msg',
			sprintf(
				/* translators: %d: number of media references imported. */
				_n(
					'APG Multisite Suite has imported the settings, the site relationships and %d media reference from Multisite Shared Media, which has been deactivated. Its data has been kept, so you can delete it whenever you want.',
					'APG Multisite Suite has imported the settings, the site relationships and %d media references from Multisite Shared Media, which has been deactivated. Its data has been kept, so you can delete it whenever you want.',
					$copied,
					'apg-multisite-suite'
				),
				$copied
			),
			DAY_IN_SECONDS
		);
	}

	/**
	 * Runs the upgrade routines. None yet: 0.1.0 is the first version.
	 *
	 * @param string $to Files version.
	 */
	private function process_upgrade( $to ) {
		set_site_transient(
			'apg_multisite_updated_msg',
			sprintf(
				/* translators: %s: Updated plugin version number. */
				__( 'Thank you for updating APG Multisite Suite to version %s.', 'apg-multisite-suite' ),
				$to
			),
			HOUR_IN_SECONDS
		);

		update_site_option( 'apg_multisite_db_version', $to );
	}

	/**
	 * Warns about a downgrade. There are no downgrade routines.
	 *
	 * @param string $from Stored version.
	 * @param string $to   Files version.
	 */
	private function process_downgrade( $from, $to ) {
		set_site_transient(
			'apg_multisite_downgrade_msg',
			sprintf(
				/* translators: 1: Previous plugin version number, 2: Current plugin version number. */
				__( 'APG Multisite Suite has gone back from version %1$s to %2$s. There is no downgrade routine, so take a full backup of files and database before going on, and contact Art Project Group if the downgrade was not intentional.', 'apg-multisite-suite' ),
				$from,
				$to
			),
			30
		);

		update_site_option( 'apg_multisite_db_version', $to );
	}

	/**
	 * Shows the update and migration notices once, to a network administrator.
	 */
	public function display_success_notices() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		foreach ( array( 'apg_multisite_updated_msg', 'apg_multisite_migrated_msg' ) as $transient ) {
			$msg = get_site_transient( $transient );
			if ( $msg ) {
				delete_site_transient( $transient );
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
			}
		}
	}

	/**
	 * Shows the downgrade warning to network administrators while it lasts.
	 */
	public function display_downgrade_warning() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		$msg = get_site_transient( 'apg_multisite_downgrade_msg' );
		if ( $msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}
}
