<?php
/**
 * Removes everything the plugin saved: its settings, license data, scheduled tasks, transients,
 * work tables and backups, on the network and on every site.
 *
 * The links between translations and between media items, the translated strings of a converted
 * site and the test environment of a single website are kept unless the network administrator
 * asked to remove all data (General tab): the copies stay in every media library and keep working,
 * and reinstalling the plugin picks every link up again. Content, users and uploads are never
 * deleted.
 *
 * Everything goes by the prefixes of the plugin (apg_multisite_, and apg_linked_ of its first
 * versions), so nothing of another plugin is touched and nothing of this one is forgotten.
 *
 * wp-content/apg-claves/ is NOT deleted, on purpose: it holds the encryption key shared by every
 * APG plugin (includes/admin/clave-compartida.php). Removing it when one of them is uninstalled
 * would leave the saved secrets of the others unreadable. Do not "fix" this.
 *
 * @package APG_Multisite_Suite
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$apg_multisite_ajustes = get_site_option( 'apg_multisite_settings', array() );
$apg_multisite_borrar  = is_array( $apg_multisite_ajustes ) && isset( $apg_multisite_ajustes['remove_data'] ) && 'yes' === $apg_multisite_ajustes['remove_data'];

// Options of a site kept for a reinstallation: the translated strings of a site converted from
// WPML or Polylang, the equivalences of its IDs and its translated slugs.
$apg_multisite_conservar = $apg_multisite_borrar ? array() : array( 'apg_multisite_cadenas', 'apg_multisite_cadenas_activas', 'apg_multisite_ids', 'apg_multisite_slugs' );

/*
 * Removes the options and transients of the plugin on the current site, by prefix, so their
 * caches are cleared too.
 */
$apg_multisite_borra_opciones = static function () use ( $wpdb, $apg_multisite_conservar ) {
	foreach ( array( 'apg_multisite_', 'apg_linked_', '_transient_apg_multisite_', '_transient_timeout_apg_multisite_', '_site_transient_apg_multisite_', '_site_transient_timeout_apg_multisite_' ) as $apg_multisite_prefijo ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing the plugin's own options by prefix.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $apg_multisite_prefijo ) . '%' ) ) as $apg_multisite_opcion ) {
			if ( ! in_array( $apg_multisite_opcion, $apg_multisite_conservar, true ) ) {
				delete_option( $apg_multisite_opcion );
			}
		}
	}
	foreach ( array( 'widget_apg_multisite_switcher', 'external_updates-apg-multisite-suite', 'apg_actualizador_limpio_apg-multisite-suite' ) as $apg_multisite_opcion ) {
		delete_option( $apg_multisite_opcion );
	}
};

/*
 * Removes every scheduled event of the plugin on the current site, also those with arguments
 * (one per job).
 */
$apg_multisite_limpia_cron = static function () {
	$apg_multisite_cron = _get_cron_array();
	if ( empty( $apg_multisite_cron ) ) {
		return;
	}
	$apg_multisite_cambia = false;
	foreach ( $apg_multisite_cron as $apg_multisite_hora => $apg_multisite_ganchos ) {
		foreach ( array_keys( (array) $apg_multisite_ganchos ) as $apg_multisite_gancho ) {
			if ( 0 === strpos( (string) $apg_multisite_gancho, 'apg_multisite_' ) ) {
				unset( $apg_multisite_cron[ $apg_multisite_hora ][ $apg_multisite_gancho ] );
				$apg_multisite_cambia = true;
			}
		}
		if ( empty( $apg_multisite_cron[ $apg_multisite_hora ] ) ) {
			unset( $apg_multisite_cron[ $apg_multisite_hora ] );
		}
	}
	if ( $apg_multisite_cambia ) {
		_set_cron_array( $apg_multisite_cron );
	}
};

/*
 * Removes the content of the plugin's own post, term and comment meta on the current site. The
 * marks of work in progress always go; the links between copies, only with "Remove all data".
 */
$apg_multisite_borra_metas = static function () use ( $apg_multisite_borrar ) {
	// Marks of a site translation cut off halfway and of the content a conversion sent to the trash.
	foreach ( array( '_apg_multisite_traducido', '_apg_multisite_traducido_ok', '_apg_multisite_papelera_conversion' ) as $apg_multisite_meta ) {
		delete_metadata( 'post', 0, $apg_multisite_meta, '', true );
	}
	delete_metadata( 'term', 0, '_apg_multisite_papelera_conversion', '', true );

	if ( ! $apg_multisite_borrar ) {
		return;
	}
	foreach ( array( 'apg_multisite_media_original_file', 'apg_multisite_media_replication_info', 'apg_multisite_media_ignored', '_apg_multisite_almacen', '_apg_multisite_converted', '_apg_multisite_converted_done', '_apg_multisite_sin_sincronizar', '_apg_multisite_mt', '_apg_multisite_espejo' ) as $apg_multisite_meta ) {
		delete_metadata( 'post', 0, $apg_multisite_meta, '', true );
	}
	delete_metadata( 'term', 0, '_apg_multisite_mt', '', true );
	// The key that links every copy of a synchronised comment with its original.
	delete_metadata( 'comment', 0, '_apg_multisite_comentario', '', true );
	delete_metadata( 'comment', 0, '_apg_multisite_copias', '', true );
};

/*
 * Drops a table of the plugin.
 *
 * @param string $apg_multisite_tabla Table.
 */
$apg_multisite_borra_tabla = static function ( $apg_multisite_tabla ) use ( $wpdb ) {
	if ( preg_match( '/^[A-Za-z0-9_]+$/', (string) $apg_multisite_tabla ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The plugin's own tables.
		$wpdb->query( "DROP TABLE IF EXISTS `{$apg_multisite_tabla}`" );
	}
};

/*
 * Drops every table that starts with a prefix of the plugin.
 *
 * @param string $apg_multisite_prefijo Prefix of the tables.
 */
$apg_multisite_borra_tablas = static function ( $apg_multisite_prefijo ) use ( $wpdb, $apg_multisite_borra_tabla ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing the plugin's own tables.
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $apg_multisite_prefijo ) . '%' ) ) as $apg_multisite_tabla ) {
		$apg_multisite_borra_tabla( $apg_multisite_tabla );
	}
};

/*
 * Removes a folder of the plugin with everything inside, without following links.
 *
 * @param string $apg_multisite_carpeta Folder.
 */
$apg_multisite_borra_carpeta = static function ( $apg_multisite_carpeta ) {
	if ( ! is_dir( $apg_multisite_carpeta ) || is_link( $apg_multisite_carpeta ) ) {
		return;
	}
	$apg_multisite_archivos = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $apg_multisite_carpeta, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $apg_multisite_archivos as $apg_multisite_archivo ) {
		if ( $apg_multisite_archivo->isDir() && ! $apg_multisite_archivo->isLink() ) {
			rmdir( $apg_multisite_archivo->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Folder of the plugin.
		} else {
			wp_delete_file( $apg_multisite_archivo->getPathname() );
		}
	}
	rmdir( $apg_multisite_carpeta ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Folder of the plugin.
};

// Deleted from the test environment of a single website, the plugin only goes from that copy: its
// tables are the current ones, and the folders, wp-config.php and .htaccess belong to production.
if ( defined( 'APG_MULTISITE_STAGING' ) && ! is_multisite() ) {
	$apg_multisite_borra_opciones();
	$apg_multisite_limpia_cron();
	return;
}

// The backups of the database go with the plugin: its emergency restore goes too.
$apg_multisite_borra_carpeta( untrailingslashit( WP_CONTENT_DIR ) . '/apg-multisite-seguridad' );
// And the packages: exports of the website, with its users.
$apg_multisite_borra_carpeta( untrailingslashit( WP_CONTENT_DIR ) . '/apg-multisite-paquetes' );

// Work tables of a clone, a restore, an import or a merge that never finished: copies, never the
// tables of a site. apgr_ and apgo_ are those of a restore, whole copies of data, users included.
foreach ( array( 'apgtmp_', 'apgold_', 'apgbak_', 'apgr_', 'apgo_', 'apgimp', 'apgdel_' ) as $apg_multisite_prefijo ) {
	$apg_multisite_borra_tablas( $wpdb->base_prefix . $apg_multisite_prefijo );
}

// The tables of the plugin that are work in progress or only mean something to it: the queue of
// machine translation, the activity log and the test environments, with the map of their objects,
// the journal of production and the changes (the copies themselves, sites or tables, stay).
foreach ( array( 'apg_multisite_mt_jobs', 'apg_multisite_log', 'apg_linked_log', 'apg_multisite_stagings', 'apg_multisite_staging_objects', 'apg_multisite_staging_journal', 'apg_multisite_staging_changes' ) as $apg_multisite_nombre ) {
	$apg_multisite_borra_tabla( $wpdb->base_prefix . $apg_multisite_nombre );
}

// The links between translations, and the memory of machine translation (what was paid for).
if ( $apg_multisite_borrar ) {
	foreach ( array( 'apg_multisite_translations', 'apg_linked_translations', 'apg_multisite_mt_memory' ) as $apg_multisite_nombre ) {
		$apg_multisite_borra_tabla( $wpdb->base_prefix . $apg_multisite_nombre );
	}
}

// When each user joined each site (kept to tell a later membership from an old removal).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Removing the plugin's own data by prefix.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'apg_multisite_miembro_desde_' ) . '%' ) );

// The staging of a single website is served by a line of wp-config.php and, in a folder, by rules
// of .htaccess. Without the plugin nothing would protect it: both go, and the copy is no longer
// served. Its tables and its folder in wp-content stay for a reinstallation, unless all data goes.
foreach ( array(
	'config'   => array( ABSPATH . 'wp-config.php', dirname( ABSPATH ) . '/wp-config.php' ),
	'htaccess' => array( ABSPATH . '.htaccess' ),
) as $apg_multisite_tipo => $apg_multisite_ficheros ) {
	foreach ( $apg_multisite_ficheros as $apg_multisite_fichero ) {
		if ( ! is_file( $apg_multisite_fichero ) || ! wp_is_writable( $apg_multisite_fichero ) ) {
			continue;
		}
		$apg_multisite_texto  = (string) file_get_contents( $apg_multisite_fichero ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$apg_multisite_limpio = 'config' === $apg_multisite_tipo
			? preg_replace( '/\R?[^\n]*\/\* APG Multisite Suite staging \*\/[^\n]*/', '', $apg_multisite_texto )
			: preg_replace( '/# BEGIN APG Multisite Suite staging.*?# END APG Multisite Suite staging\R{0,2}/s', '', $apg_multisite_texto );
		if ( is_string( $apg_multisite_limpio ) && $apg_multisite_limpio !== $apg_multisite_texto ) {
			file_put_contents( $apg_multisite_fichero, $apg_multisite_limpio ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The plugin's own lines.
		}
		break;
	}
}

if ( ! is_multisite() ) {
	if ( $apg_multisite_borrar ) {
		$apg_multisite_borra_tablas( 'apgstg_' );
		$apg_multisite_borra_carpeta( untrailingslashit( WP_CONTENT_DIR ) . '/apg-staging' );
	}
	$apg_multisite_borra_opciones();
	$apg_multisite_borra_metas();
	$apg_multisite_limpia_cron();
	return;
}

// The options and transients of the network, by prefix.
foreach ( array( 'apg_multisite_', 'apg_linked_', '_site_transient_apg_multisite_', '_site_transient_timeout_apg_multisite_' ) as $apg_multisite_prefijo ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing the plugin's own network options by prefix.
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $apg_multisite_prefijo ) . '%' ) ) as $apg_multisite_opcion ) {
		delete_site_option( $apg_multisite_opcion );
	}
}
delete_site_option( 'external_updates-apg-multisite-suite' );
delete_site_option( 'apg_actualizador_limpio_apg-multisite-suite' );

// The data of the sites in the site meta: last access and plugins each site may activate.
if ( is_site_meta_supported() ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing the plugin's own site meta by prefix.
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->blogmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( 'apg_multisite_' ) . '%', $wpdb->esc_like( 'apg_linked_' ) . '%' ) ) as $apg_multisite_meta ) {
		delete_metadata( 'blog', 0, $apg_multisite_meta, '', true );
	}
}

// Backups of the files overwritten by clones, in the uploads of the main site.
switch_to_blog( get_main_site_id() );
$apg_multisite_subidas = wp_upload_dir( null, false );
restore_current_blog();
$apg_multisite_borra_carpeta( trailingslashit( $apg_multisite_subidas['basedir'] ) . 'apg-multisite-copias' );

// Every site: its options, transients, scheduled events and meta of the plugin.
foreach ( get_sites(
	array(
		'number' => 0,
		'fields' => 'ids',
	)
) as $apg_multisite_sitio ) {
	switch_to_blog( $apg_multisite_sitio );
	$apg_multisite_borra_opciones();
	$apg_multisite_borra_metas();
	$apg_multisite_limpia_cron();
	restore_current_blog();
}
