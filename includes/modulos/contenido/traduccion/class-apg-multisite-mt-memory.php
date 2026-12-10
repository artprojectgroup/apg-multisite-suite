<?php
/**
 * Machine translation: translation memory.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every unit translated, by its hash: the same paragraph is never paid twice, and when an
 * original changes only the units that changed are sent. The hash includes the languages and the
 * settings that change a translation (glossary, formality, context), so changing them translates
 * again instead of reusing what is no longer right.
 */
final class APG_Multisite_MT_Memory {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'apg_multisite_mt_memory';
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
				hash char(40) NOT NULL,
				source varchar(20) NOT NULL DEFAULT '',
				target varchar(20) NOT NULL DEFAULT '',
				translation longtext NOT NULL,
				provider varchar(40) NOT NULL DEFAULT '',
				created datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY hash (hash)
			) {$charset};"
		);
	}

	/**
	 * Hash of a unit.
	 *
	 * @param string $text        Unit, with its placeholders.
	 * @param string $source      Source locale.
	 * @param string $target      Target locale.
	 * @param string $fingerprint Settings that change the translation.
	 * @return string
	 */
	public static function hash( $text, $source, $target, $fingerprint ) {
		return sha1( $source . '|' . $target . '|' . $fingerprint . '|' . $text );
	}

	/**
	 * Translations of some hashes.
	 *
	 * @param string[] $hashes Hashes.
	 * @return array Hash => translation.
	 */
	public static function get_many( array $hashes ) {
		global $wpdb;
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) );
		if ( ! $hashes ) {
			return array();
		}

		$found = array();
		$table = self::table();
		foreach ( array_chunk( $hashes, 200 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table; one placeholder per hash.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT hash, translation FROM {$table} WHERE hash IN ({$placeholders})", $chunk ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$found[ $row['hash'] ] = (string) $row['translation'];
			}
		}

		return $found;
	}

	/**
	 * Saves some translations.
	 *
	 * @param array  $rows     Hash => translation.
	 * @param string $source   Source locale.
	 * @param string $target   Target locale.
	 * @param string $provider Provider.
	 */
	public static function put_many( array $rows, $source, $target, $provider ) {
		global $wpdb;
		$table = self::table();
		$now   = current_time( 'mysql', true );
		foreach ( $rows as $hash => $translation ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (hash, source, target, translation, provider, created) VALUES (%s, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE translation = VALUES(translation), provider = VALUES(provider), created = VALUES(created)", (string) $hash, substr( (string) $source, 0, 20 ), substr( (string) $target, 0, 20 ), (string) $translation, substr( (string) $provider, 0, 40 ), $now ) );
		}
	}

	/**
	 * Number of units kept.
	 *
	 * @return int
	 */
	public static function count() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Empties the memory.
	 */
	public static function clear() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}
}
