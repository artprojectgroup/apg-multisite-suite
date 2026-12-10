<?php
/**
 * Admin helpers common to both versions: the plugin links, the notice below the plugin and the
 * styles of its screens. The license and the updater live in funciones-apg.php (Pro only).
 *
 * @package APG_Multisite_Suite
 */

// You should not access this file directly.
defined( 'ABSPATH' ) || exit;

// Define variables. Global on purpose, see the settings in the main plugin file.
global $apg_multisite;
$apg_multisite = array(
	'plugin'     => 'APG Multisite Suite',
	'plugin_uri' => 'apg-multisite-suite',
	'plugin_url' => 'https://artprojectgroup.es/plugins-para-wordpress/apg-multisite-suite',
	'ajustes'    => 'settings.php?page=apg-multisite-suite',
);

/**
 * Adds plugin row links.
 *
 * @param array  $enlaces Links.
 * @param string $archivo Plugin file.
 * @return array
 */
function apg_multisite_enlaces( $enlaces, $archivo ) {
	global $apg_multisite;

	if ( APG_MULTISITE_DIRECCION === $archivo ) {
		$enlaces[] = '<a href="' . esc_url( $apg_multisite['plugin_url'] ) . '" target="_blank" title="' . esc_attr( $apg_multisite['plugin'] ) . '"><strong class="artprojectgroup">APG</strong></a>';
		foreach ( array(
			'Facebook' => array( 'https://www.facebook.com/artprojectgroup', 'genericon-facebook-alt' ),
			'X'        => array( 'https://x.com/artprojectgroup', 'genericon-x-alt' ),
			'LinkedIn' => array( 'https://es.linkedin.com/in/artprojectgroup', 'genericon-linkedin' ),
		) as $red => $enlace ) {
			/* translators: %s: social network. */
			$titulo    = sprintf( __( 'Follow us on %s', 'apg-multisite-suite' ), $red );
			$enlaces[] = '<a href="' . esc_url( $enlace[0] ) . '" title="' . esc_attr( $titulo ) . '" target="_blank" rel="noopener"><span class="genericon ' . esc_attr( $enlace[1] ) . '" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $titulo ) . '</span></a>';
		}
		/* translators: %s: WordPress. */
		$titulo    = sprintf( __( 'More plugins on %s', 'apg-multisite-suite' ), 'WordPress' );
		$enlaces[] = '<a href="https://profiles.wordpress.org/artprojectgroup/" title="' . esc_attr( $titulo ) . '" target="_blank" rel="noopener"><span class="genericon genericon-wordpress" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $titulo ) . '</span></a>';
		$enlaces[] = '<a href="mailto:info@artprojectgroup.es" title="' . esc_attr__( 'Contact us by email', 'apg-multisite-suite' ) . '"><span class="genericon genericon-mail" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Contact us by email', 'apg-multisite-suite' ) . '</span></a>';
	}

	return $enlaces;
}
add_filter( 'plugin_row_meta', 'apg_multisite_enlaces', 10, 2 );

/**
 * Adds the settings link in the network plugin list.
 *
 * @param array $enlaces Links.
 * @return array
 */
function apg_multisite_enlace_de_ajustes( $enlaces ) {
	global $apg_multisite;

	array_unshift(
		$enlaces,
		'<a href="' . esc_url( network_admin_url( $apg_multisite['ajustes'] ) ) . '" title="' . esc_attr__( 'Settings of ', 'apg-multisite-suite' ) . esc_attr( $apg_multisite['plugin'] ) . '">' . esc_html__( 'Settings', 'apg-multisite-suite' ) . '</a>'
	);

	return $enlaces;
}
add_filter( 'network_admin_plugin_action_links_' . APG_MULTISITE_DIRECCION, 'apg_multisite_enlace_de_ajustes' );

/**
 * Below the plugin, in the network plugin list: deactivating it for good leaves the shared media
 * of the subsites without the plugin that finds their files. Said where the decision is taken,
 * with the native row WordPress uses for its own notices.
 *
 * @param string $archivo Plugin file.
 * @param array  $datos   Plugin data.
 * @return void
 */
function apg_multisite_aviso_desactivar( $archivo, $datos ) {
	if ( ! is_network_admin() || ! APG_Multisite::is_module_enabled( 'media' ) ) {
		return;
	}

	$url = APG_Multisite_Settings::get_page_url( 'media', 'troubleshoot', 'detach' );
	printf(
		'<tr class="plugin-update-tr active"><td colspan="%1$d" class="plugin-update colspanchange"><div class="notice inline notice-info notice-alt"><p>%2$s <a href="%3$s">%4$s</a></p></div></td></tr>',
		(int) ( isset( $GLOBALS['wp_list_table'] ) ? $GLOBALS['wp_list_table']->get_column_count() : 4 ),
		esc_html__( 'Media sharing is on: before deactivating the plugin for good, give every site its own copy of its files, or the images shared with them stop showing.', 'apg-multisite-suite' ),
		esc_url( $url ),
		esc_html__( 'Media, Troubleshoot', 'apg-multisite-suite' )
	);
	unset( $datos );
}
add_action( 'after_plugin_row_' . APG_MULTISITE_DIRECCION, 'apg_multisite_aviso_desactivar', 10, 2 );

/**
 * Colour of the primary buttons of the admin colour scheme of the current user, read from the
 * stylesheet of the scheme (core or added by a plugin).
 *
 * @return string Hex colour.
 */
function apg_multisite_color_del_esquema() {
	global $_wp_admin_css_colors;

	$scheme = (string) get_user_option( 'admin_color' );
	$scheme = '' !== $scheme && isset( $_wp_admin_css_colors[ $scheme ] ) ? $scheme : 'fresh';
	$color  = '#2271b1';
	if ( 'fresh' === $scheme || empty( $_wp_admin_css_colors[ $scheme ]->url ) ) {
		return $color;
	}

	$cache = get_site_transient( 'apg_multisite_color_' . $scheme );
	if ( is_string( $cache ) && preg_match( '/^#[0-9a-f]{3,6}$/i', $cache ) ) {
		return $cache;
	}

	$url  = (string) strtok( (string) $_wp_admin_css_colors[ $scheme ]->url, '?' );
	$path = 0 === strpos( $url, admin_url() ) ? ABSPATH . 'wp-admin/' . substr( $url, strlen( admin_url() ) ) : ( 0 === strpos( $url, content_url() ) ? WP_CONTENT_DIR . substr( $url, strlen( content_url() ) ) : '' );
	$css  = '' !== $path && is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local stylesheet.
	if ( preg_match( '/\.wp-core-ui \.button-primary\s*\{[^}]*?background(?:-color)?\s*:\s*(#[0-9a-f]{3,6})/i', $css, $match ) ) {
		$color = $match[1];
	} elseif ( isset( $_wp_admin_css_colors[ $scheme ]->colors[2] ) ) {
		$color = (string) $_wp_admin_css_colors[ $scheme ]->colors[2];
	}
	set_site_transient( 'apg_multisite_color_' . $scheme, $color, WEEK_IN_SECONDS );

	return $color;
}

/**
 * Registers the rules every admin stylesheet of the plugin shares (assets/css/comun.css), to be
 * named as a dependency.
 *
 * @return void
 */
function apg_multisite_registra_estilos_comunes() {
	if ( ! wp_style_is( 'apg_multisite_comun', 'registered' ) ) {
		wp_register_style( 'apg_multisite_comun', plugins_url( 'assets/css/comun.css', APG_MULTISITE_DIRECCION ), array(), apg_multisite_version_de( 'assets/css/comun.css' ) );
	}
}

/**
 * Enqueues the stylesheet of the plugin screens, once, with the colour of the admin colour scheme
 * of the user: the native variable when WordPress defines it, otherwise the colour of the primary
 * buttons of that scheme. Every screen that uses the progress dialog loads it too (see
 * APG_Multisite_Settings::enqueue_process_script()).
 *
 * @return void
 */
function apg_multisite_encola_estilo() {
	if ( wp_style_is( 'apg_multisite_hoja_de_estilo', 'enqueued' ) ) {
		return;
	}
	apg_multisite_registra_estilos_comunes();
	wp_register_style( 'apg_multisite_fuentes', plugins_url( 'assets/fonts/stylesheet.css', APG_MULTISITE_DIRECCION ), array(), apg_multisite_version_de( 'assets/fonts/stylesheet.css' ) );
	wp_enqueue_style( 'apg_multisite_hoja_de_estilo', plugins_url( 'assets/css/style.css', APG_MULTISITE_DIRECCION ), array( 'apg_multisite_comun', 'apg_multisite_fuentes' ), apg_multisite_version_de( 'assets/css/style.css' ) );
	wp_add_inline_style( 'apg_multisite_hoja_de_estilo', ':root{--apg-multisite-accent:var(--wp-admin-theme-color,' . apg_multisite_color_del_esquema() . ');}' );
}

/**
 * Enqueues the admin styles and the license script on the plugin screens.
 *
 * @param string $hook_suffix Current admin page.
 * @return void
 */
function apg_multisite_estilo( $hook_suffix ) {
	if ( ! in_array( $hook_suffix, array( 'plugins.php', 'settings_page_apg-multisite-suite', 'tools_page_apg-multisite-convertir', 'tools_page_apg-multisite-staging' ), true ) ) {
		return;
	}

	apg_multisite_encola_estilo();

	if ( 'plugins.php' === $hook_suffix ) {
		return;
	}

}
add_action( 'admin_enqueue_scripts', 'apg_multisite_estilo' );
