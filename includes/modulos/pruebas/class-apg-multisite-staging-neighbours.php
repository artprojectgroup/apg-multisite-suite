<?php
/**
 * The test environments of other APG plugins on the same website (APG Backup Suite has its own
 * copy of this module, with its own names). Both answer the common filter
 * `apg_entornos_de_pruebas` with their stagings, so neither makes a staging of a site the other
 * already copies, and neither writes in production while the other is doing it. The agreement is
 * in wp-content/plugins/INSTRUCCIONES-ENTORNO-DE-PRUEBAS-APG.md and its filter name and fields
 * never change.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Agreement with the test environments of other APG plugins.
 */
class APG_Multisite_Staging_Neighbours {

	/**
	 * Name of this plugin in the list.
	 */
	const PLUGIN = 'apg-multisite-suite';

	/**
	 * Tasks that write in production or rebuild a copy.
	 */
	const WRITING = array( 'create', 'push', 'refresh', 'reset', 'delete', 'restore' );

	/**
	 * Hooks.
	 */
	public static function register() {
		add_filter( 'apg_entornos_de_pruebas', array( __CLASS__, 'mine' ) );
	}

	/**
	 * The stagings of this plugin, for the list of every APG plugin.
	 *
	 * Fields of each entry, the same for every plugin: plugin (slug), kind (site, network, single
	 * or backup for a task that is not a staging), production (ID of the site; 0 for the whole
	 * network or a single website), staging (ID of the site of the copy, or its table prefix),
	 * address (URL of the copy), task (the task running now, '' when none) and since (timestamp
	 * of its start).
	 *
	 * @param array $entries Entries of the other plugins.
	 * @return array
	 */
	public static function mine( $entries ) {
		$entries = is_array( $entries ) ? $entries : array();
		if ( ! APG_Multisite_Upgrades::table_exists( APG_Multisite_Staging_Store::table() ) ) {
			return $entries;
		}
		foreach ( APG_Multisite_Staging_Store::query() as $staging ) {
			$job       = isset( $staging->data['job'] ) ? (array) $staging->data['job'] : array();
			$entries[] = array(
				'plugin'     => self::PLUGIN,
				'kind'       => (string) $staging->kind,
				'production' => 'site' === $staging->kind ? (int) $staging->production_blog : 0,
				'staging'    => 'single' === $staging->kind ? (string) $staging->table_prefix : (int) $staging->staging_blog,
				'address'    => (string) $staging->address,
				'task'       => APG_Multisite_Staging_Runner::running( $staging ) ? (string) $job['task'] : '',
				'since'      => isset( $job['started'] ) ? (int) $job['started'] : 0,
			);
		}

		return $entries;
	}

	/**
	 * The entries of the other plugins that touch a site of production.
	 *
	 * @param string $kind       site, network or single.
	 * @param int    $production Site (kind site).
	 * @return array
	 */
	public static function others( $kind, $production = 0 ) {
		$found = array();
		foreach ( (array) apply_filters( 'apg_entornos_de_pruebas', array() ) as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['plugin'] ) || self::PLUGIN === $entry['plugin'] ) {
				continue;
			}
			// A copy of the whole network or of a single website touches every site.
			$whole = 'site' !== $kind || ( isset( $entry['kind'] ) && 'site' !== $entry['kind'] );
			if ( $whole || (int) ( isset( $entry['production'] ) ? $entry['production'] : 0 ) === (int) $production ) {
				$found[] = $entry;
			}
		}

		return $found;
	}

	/**
	 * Whether a staging can be made of a site: no other APG plugin copies it already, and on a
	 * single website wp-config.php has no line of another one.
	 *
	 * @param string $kind       site, network or single.
	 * @param int    $production Site (kind site).
	 * @return true|WP_Error
	 */
	public static function can_create( $kind, $production = 0 ) {
		foreach ( self::others( $kind, $production ) as $entry ) {
			if ( isset( $entry['kind'] ) && 'backup' === $entry['kind'] ) {
				continue;
			}
			return new WP_Error(
				'neighbour',
				/* translators: %s: plugin. */
				sprintf( __( '%s already has a test environment of this website. Delete it there first: two copies of the same website would step on each other.', 'apg-multisite-suite' ), self::name( $entry['plugin'] ) )
			);
		}

		return true;
	}

	/**
	 * Whether a task that writes can start now: no other APG plugin is writing in the same
	 * production (a push, a restore of a backup) in the last 15 minutes.
	 *
	 * @param object $staging Staging.
	 * @param string $task    Task.
	 * @return true|WP_Error
	 */
	public static function can_write( $staging, $task ) {
		if ( ! in_array( $task, self::WRITING, true ) ) {
			return true;
		}
		$production = 'site' === $staging->kind ? (int) $staging->production_blog : 0;
		foreach ( self::others( (string) $staging->kind, $production ) as $entry ) {
			$busy = ! empty( $entry['task'] ) && in_array( $entry['task'], self::WRITING, true ) && ( empty( $entry['since'] ) || (int) $entry['since'] > time() - 15 * MINUTE_IN_SECONDS );
			if ( $busy ) {
				return new WP_Error(
					'neighbour',
					/* translators: %s: plugin. */
					sprintf( __( '%s is changing this website right now. Wait until it ends.', 'apg-multisite-suite' ), self::name( $entry['plugin'] ) )
				);
			}
		}

		return true;
	}

	/**
	 * Name of a plugin from its slug.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	private static function name( $slug ) {
		return 'apg-backup-suite' === $slug ? 'APG Backup Suite' : (string) $slug;
	}
}
