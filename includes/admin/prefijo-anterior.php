<?php
/**
 * Moves the data saved with the previous prefix of the plugin (apg_linked_) to the current one
 * (apg_multisite_), once, before anything of the plugin reads it.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the data of the network is already under the current prefix. When it is not, it is
 * moved now; if another request is moving it, the plugin waits for it (returns false) so nothing
 * is saved under the new names while the old ones are still being moved.
 *
 * @return bool
 */
function apg_multisite_prefijo_al_dia() {
	if ( ! is_multisite() || false !== get_site_option( 'apg_multisite_schema' ) || false === get_site_option( 'apg_linked_schema' ) ) {
		return true;
	}

	global $wpdb;

	$lock = $wpdb->base_prefix . 'apg_multisite_prefijo';
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One request moves the data; the others wait for it.
		return false;
	}

	wp_cache_delete( $wpdb->siteid . ':apg_multisite_schema', 'site-options' );
	wp_cache_delete( $wpdb->siteid . ':notoptions', 'site-options' );
	if ( false === get_site_option( 'apg_multisite_schema' ) ) {
		apg_multisite_renombra_prefijo();
	}

	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Releasing the lock taken above.

	return true;
}

/**
 * Renames, in every table of the network, the keys that start with or contain apg_linked_:
 * network and site options (transients and widgets included), post, term, comment and user meta,
 * the scheduled tasks, the widgets placed in sidebars and the two tables of the plugin. The values
 * of the plugin's own options that name its hooks, keys or widgets are rewritten too.
 */
function apg_multisite_renombra_prefijo() {
	global $wpdb;

	$antes = 'apg_linked_';
	$ahora = 'apg_multisite_';
	$like  = '%' . $wpdb->esc_like( $antes ) . '%';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-off rename of the plugin's own keys and tables; every cache is flushed at the end.

	// Tables of the plugin.
	foreach ( array( 'translations', 'log' ) as $name ) {
		$from = $wpdb->base_prefix . $antes . $name;
		$to   = $wpdb->base_prefix . $ahora . $name;
		if ( $from !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $from ) ) ) ) {
			continue;
		}
		if ( $to === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $to ) ) ) ) {
			if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$to}`" ) ) {
				continue; // Both have data: the new one stays, the old one is left untouched.
			}
			$wpdb->query( "DROP TABLE `{$to}`" );
		}
		$wpdb->query( "RENAME TABLE `{$from}` TO `{$to}`" );
	}

	// Network options and the meta tables shared by the whole network.
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->sitemeta} SET meta_key = REPLACE( meta_key, %s, %s ) WHERE meta_key LIKE %s", $antes, $ahora, $like ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->usermeta} SET meta_key = REPLACE( meta_key, %s, %s ) WHERE meta_key LIKE %s", $antes, $ahora, $like ) );

	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", '%' . $wpdb->esc_like( $ahora ) . '%' ) ) as $row ) {
		$value = apg_multisite_renombra_valor( $row->meta_value, $antes, $ahora );
		if ( null !== $value ) {
			$wpdb->update( $wpdb->sitemeta, array( 'meta_value' => $value ), array( 'meta_id' => $row->meta_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Written by its primary key.
		}
	}

	$sites = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
	foreach ( $sites as $site_id ) {
		$prefix = $wpdb->get_blog_prefix( (int) $site_id );
		if ( $prefix . 'options' !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'options' ) ) ) ) {
			continue;
		}

		foreach ( array( 'postmeta', 'termmeta', 'commentmeta' ) as $table ) {
			$wpdb->query( $wpdb->prepare( "UPDATE `{$prefix}{$table}` SET meta_key = REPLACE( meta_key, %s, %s ) WHERE meta_key LIKE %s", $antes, $ahora, $like ) );
		}

		// Option names are unique: a name already taken keeps its value and the old row goes.
		$wpdb->query( $wpdb->prepare( "UPDATE IGNORE `{$prefix}options` SET option_name = REPLACE( option_name, %s, %s ) WHERE option_name LIKE %s", $antes, $ahora, $like ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$prefix}options` WHERE option_name LIKE %s", $like ) );

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_value FROM `{$prefix}options` WHERE option_name LIKE %s OR option_name IN ( 'cron', 'sidebars_widgets' )", '%' . $wpdb->esc_like( $ahora ) . '%' ) );
		foreach ( $rows as $row ) {
			$value = apg_multisite_renombra_valor( $row->option_value, $antes, $ahora );
			if ( null !== $value ) {
				$wpdb->update( $prefix . 'options', array( 'option_value' => $value ), array( 'option_id' => $row->option_id ) );
			}
		}
	}

	// phpcs:enable

	wp_cache_flush();
}

/**
 * A stored value with the previous prefix replaced in its texts and in its keys, or null when it
 * does not have it. Serialized values are rewritten whole, so their lengths stay right; a value
 * with an object inside is left as it is.
 *
 * @param string $value Stored value.
 * @param string $antes Previous prefix.
 * @param string $ahora Current prefix.
 * @return string|null
 */
function apg_multisite_renombra_valor( $value, $antes, $ahora ) {
	$value = (string) $value;
	if ( false === strpos( $value, $antes ) ) {
		return null;
	}

	if ( ! is_serialized( $value ) ) {
		return str_replace( $antes, $ahora, $value );
	}

	if ( preg_match( '/(^|[;{}])[OC]:\d+:"/', $value ) ) {
		return null;
	}

	$data = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- A broken value is left as it is.
	if ( false === $data && 'b:0;' !== $value ) {
		return null;
	}

	$walk = function ( $item ) use ( &$walk, $antes, $ahora ) {
		if ( is_string( $item ) ) {
			return str_replace( $antes, $ahora, $item );
		}
		if ( ! is_array( $item ) ) {
			return $item;
		}
		$out = array();
		foreach ( $item as $key => $child ) {
			$out[ is_string( $key ) ? str_replace( $antes, $ahora, $key ) : $key ] = $walk( $child );
		}
		return $out;
	};

	return serialize( $walk( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Written back in the same format it was read.
}
