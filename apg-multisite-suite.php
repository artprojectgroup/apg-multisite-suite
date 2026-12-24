<?php
/*
Plugin Name: APG Multisite Suite
Version: 2.3.1
Plugin URI: https://artprojectgroup.es/plugins-para-wordpress/apg-multisite-suite
Description: Link the sites of your Multisite network: shared media, synced users, translations with a language switcher, linked WooCommerce products and cloning.
Author URI: https://artprojectgroup.es
Author: Art Project Group
License: GNU General Public License v3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Network: true
Requires at least: 6.6
Requires PHP: 7.4
WC requires at least: 9.1
WC tested up to: 11.3.1
Text Domain: apg-multisite-suite
Domain Path: /languages

@package APG_Multisite_Suite
@category Core
@author Art Project Group
*/

// You should not access this file directly.
defined( 'ABSPATH' ) || exit;

// Define constants.
define( 'APG_MULTISITE_DIRECCION', plugin_basename( __FILE__ ) );
define( 'APG_MULTISITE_VERSION', '2.3.1' );
define( 'APG_MULTISITE_FILE', __FILE__ );
define( 'APG_MULTISITE_PATH', plugin_dir_path( __FILE__ ) );
define( 'APG_MULTISITE_URL', plugin_dir_url( __FILE__ ) );

/**
 * Version of a stylesheet or script of the plugin: the version of the plugin and the time the
 * file last changed, so a browser never keeps an old copy after an update.
 *
 * @param string $file Path inside the plugin.
 * @return string
 */
function apg_multisite_version_de( $file ) {
	$time = @filemtime( APG_MULTISITE_PATH . ltrim( $file, '/' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file keeps the version alone.

	return APG_MULTISITE_VERSION . ( $time ? '.' . $time : '' );
}

/**
 * Points the translation loader at the bundled languages folder.
 *
 * WordPress only discovers translations on its own in wp-content/languages; the files shipped
 * inside the plugin need the Domain Path header and this filter (WordPress 6.6+), the Plugin
 * Check friendly replacement for load_plugin_textdomain().
 *
 * @param string $path   Resolved language directory, or '' when none was found.
 * @param string $domain Text domain being loaded.
 * @return string
 */
function apg_multisite_lang_dir_for_domain( $path, $domain ) {
	// The plugin root (what core registers when it ignores Domain Path) holds no translations.
	if ( 'apg-multisite-suite' === $domain && ( ! $path || untrailingslashit( $path ) === untrailingslashit( APG_MULTISITE_PATH ) ) ) {
		return APG_MULTISITE_PATH . 'languages/';
	}
	return $path;
}
add_filter( 'lang_dir_for_domain', 'apg_multisite_lang_dir_for_domain', 10, 2 );

// Named locks and table copies that also work on SQLite (WordPress Playground).
require_once APG_MULTISITE_PATH . 'includes/admin/base-de-datos.php';
// The data saved with the previous prefix is moved before anything reads it; while another
// request is moving it, the plugin sits this one out.
require_once APG_MULTISITE_PATH . 'includes/admin/prefijo-anterior.php';
if ( ! apg_multisite_prefijo_al_dia() ) {
	return;
}

// Links, notices and styles of the plugin screens, common to both versions.
require_once APG_MULTISITE_PATH . 'includes/admin/funciones-comunes.php';
// Encryption key shared by the APG plugins, in wp-content/apg-claves/: it survives a rotation of the
// salts of wp-config.php. Loaded before the machine translation, which encrypts its keys with it.
require_once APG_MULTISITE_PATH . 'includes/admin/clave-compartida.php';


/*
 * Network-wide settings, license key included. Declared global on purpose: WordPress is not
 * always loaded at global scope (WP-CLI, the plugin activation sandbox), and a file-scope
 * variable would then be local and every license check would see no license at all.
 */
global $apg_multisite_settings;
$apg_multisite_settings = get_site_option( 'apg_multisite_settings', array() );
if ( ! is_array( $apg_multisite_settings ) ) {
	$apg_multisite_settings = array();
}

// Core classes.
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-module.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-network.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-languages.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-translations.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-log.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-config.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-health.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-sites.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-site-groups.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-plugin-usage.php';
if ( is_admin() ) {
	require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-activity.php';
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-cli.php';
	WP_CLI::add_command( 'apg-multisite', 'APG_Multisite_CLI' );
}
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-media-mapper.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-cloner.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-settings.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-help.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-upgrades.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-backup-engine.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-backup-db.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-backup.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-replacer.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-tar.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-package.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-importer.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-package-admin.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-installer.php';
require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite.php';

// Modules.
require_once APG_MULTISITE_PATH . 'includes/modulos/medios/class-apg-multisite-media-item.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/medios/class-apg-multisite-media-item-list.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/medios/class-apg-multisite-media-replicator-engine.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/medios/class-apg-multisite-media-module.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/medios/class-apg-multisite-media-tools.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/medios/class-apg-multisite-media-parents.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/medios/class-apg-multisite-media-wpoptimizing.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/usuarios/class-apg-multisite-users-module.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/class-apg-multisite-content-admin.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/class-apg-multisite-switcher.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/class-apg-multisite-switcher-widget.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/class-apg-multisite-sitemaps.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/class-apg-multisite-translation-status.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/class-apg-multisite-content-module.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/class-apg-multisite-translate-site.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-provider.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-llm.php';
$apg_multisite_mt_providers = array( 'wordpress' );
foreach ( $apg_multisite_mt_providers as $apg_multisite_mt_provider ) {
	require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/proveedores/class-apg-multisite-mt-' . $apg_multisite_mt_provider . '.php';
}
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-text.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-memory.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-engine.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-queue.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-post.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-menu.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/contenido/traduccion/class-apg-multisite-mt-admin.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/productos/class-apg-multisite-products-module.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/ajustes/class-apg-multisite-settings-copy-module.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/clonador/class-apg-multisite-clone-jobs.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/clonador/class-apg-multisite-site-cloner-module.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-store.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-map.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-photo.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-objects.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-guard.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-runner.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-creator.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-neighbours.php';
require_once APG_MULTISITE_PATH . 'includes/modulos/pruebas/class-apg-multisite-staging-module.php';

// Compatibility layers.
require_once APG_MULTISITE_PATH . 'includes/compatibilidad/woocommerce-multistore.php';
require_once APG_MULTISITE_PATH . 'includes/compatibilidad/avada.php';
require_once APG_MULTISITE_PATH . 'includes/compatibilidad/elementor.php';
require_once APG_MULTISITE_PATH . 'includes/compatibilidad/editores/class-apg-multisite-builders.php';
require_once APG_MULTISITE_PATH . 'includes/compatibilidad/editores/definiciones.php';
APG_Multisite_Builders::register();
require_once APG_MULTISITE_PATH . 'includes/compatibilidad/class-apg-multisite-cache.php';


/**
 * Sets the plugin up on network activation, importing Multisite Shared Media when present.
 *
 * @return void
 */
function apg_multisite_activacion() {
	if ( is_multisite() ) {
		APG_Multisite_Upgrades::install();
	}
}
register_activation_hook( __FILE__, 'apg_multisite_activacion' );

/**
 * Stops the scheduled tasks on deactivation.
 *
 * @return void
 */
function apg_multisite_desactivacion() {
	wp_clear_scheduled_hook( 'apg_multisite_limpia_copias' );
	wp_clear_scheduled_hook( 'apg_multisite_limpia_registro' );
}
register_deactivation_hook( __FILE__, 'apg_multisite_desactivacion' );

/**
 * Declares compatibility with WooCommerce features. High-Performance Order Storage: the plugin
 * never reads orders, it only reacts to stock changes through the product API. Cart and checkout
 * blocks: nothing is added to the cart or checkout pages, and the network stock hold goes through
 * woocommerce_query_for_reserved_stock, which the Store API checkout runs too.
 *
 * @return void
 */
function apg_multisite_declara_compatibilidad_hpos() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', APG_MULTISITE_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', APG_MULTISITE_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'apg_multisite_declara_compatibilidad_hpos' );

/**
 * Boots the plugin once every plugin has been loaded.
 *
 * @return void
 */
function apg_multisite_inicia() {
	APG_Multisite::instance()->run();
}
add_action( 'plugins_loaded', 'apg_multisite_inicia' );

/**
 * Outputs the language switcher. Template tag for themes.
 *
 * @param array $args {
 *     Optional. Display arguments.
 *
 *     @type string $style  dropdown|list|flags. Default dropdown.
 *     @type bool   $flags  Whether to show the flags. Default true.
 *     @type string $names  native, translated and code, separated by commas, or none. Default native.
 *     @type bool   $current Whether the lists show the current language too. Default true.
 *     @type bool   $echo   Whether to print the switcher. Default true.
 * }
 * @return string The switcher markup.
 */
function apg_multisite_language_switcher( $args = array() ) {
	$args = wp_parse_args( $args, array( 'echo' => true ) );
	$html = APG_Multisite_Switcher::instance()->render( $args );

	if ( $args['echo'] ) {
		echo wp_kses( $html, APG_Multisite_Switcher::allowed_html() );
	}

	return $html;
}

/**
 * Returns the translations of a post on the linked sites.
 *
 * @param int $post_id Post ID on the current site. Default: the current post.
 * @return array Site ID => post ID, the current site included.
 */
function apg_multisite_get_post_translations( $post_id = 0 ) {
	$post_id = $post_id ? (int) $post_id : (int) get_the_ID();
	$result  = array();

	foreach ( APG_Multisite_Translations::get_translations( get_current_blog_id(), 'post', $post_id ) as $blog_id => $row ) {
		$result[ (int) $blog_id ] = (int) $row->object_id;
	}

	return $result;
}

/**
 * Returns the media item of every site that shares a file: its original and its copies. Each
 * site numbers its media library on its own, so an attachment is never looked up on one site
 * with the ID it has on another.
 *
 * @param int $attachment_id Attachment ID on the current site.
 * @return array Site ID => attachment ID, the current site included; only the current site when
 *               the item is not shared, and empty when it is not an attachment.
 */
function apg_multisite_get_media_copies( $attachment_id ) {
	$attachment_id = (int) $attachment_id;
	if ( 'attachment' !== get_post_type( $attachment_id ) ) {
		return array();
	}

	$media = APG_Multisite::instance()->get_module( 'media' );
	$group = $media ? $media->get_group( get_current_blog_id(), $attachment_id ) : array();

	return $group ? $group : array( get_current_blog_id() => $attachment_id );
}

/**
 * The original of a comment that is a copy of another one, shared from a linked site.
 *
 * @param int $comment_id Comment ID, on the current site.
 * @return array|null Site (blog) and comment ID (comment) of the original, or null when the
 *                    comment is an original or is not shared.
 */
function apg_multisite_comment_original( $comment_id ) {
	$original = null;
	return $original;
}

/**
 * Previous names of the template tags, before the prefix of the plugin changed.
 *
 * @deprecated 0.1.0 Use apg_multisite_language_switcher().
 *
 * @param array $args See apg_multisite_language_switcher().
 * @return string
 */
function apg_linked_language_switcher( $args = array() ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Previous name, kept for themes that call it.
	return apg_multisite_language_switcher( $args );
}

/**
 * Previous name of apg_multisite_get_post_translations().
 *
 * @deprecated 0.1.0 Use apg_multisite_get_post_translations().
 *
 * @param int $post_id Post ID.
 * @return array
 */
function apg_linked_get_post_translations( $post_id = 0 ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Previous name, kept for themes that call it.
	return apg_multisite_get_post_translations( $post_id );
}
