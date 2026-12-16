<?php
/**
 * Plugin bootstrap.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads the modules, registers the settings page and boots the modules the network administrator
 * has switched on.
 */
final class APG_Multisite {

	/**
	 * Network option with every setting of the plugin.
	 */
	const OPTION = 'apg_multisite_settings';

	/**
	 * Modules, keyed by slug.
	 *
	 * @var APG_Multisite_Module[]
	 */
	private $modules = array();

	/**
	 * Returns the singleton.
	 *
	 * @return APG_Multisite
	 */
	public static function instance() {
		static $inst = null;
		if ( null === $inst ) {
			$inst = new self();
		}
		return $inst;
	}

	/**
	 * Private constructor: use instance().
	 */
	private function __construct() {
		$modules = array(
			new APG_Multisite_Media_Module(),
			new APG_Multisite_Users_Module(),
			new APG_Multisite_Content_Module(),
			new APG_Multisite_Products_Module(),
			new APG_Multisite_Settings_Copy_Module(),
			new APG_Multisite_Site_Cloner_Module(),
			new APG_Multisite_Staging_Module(),
		);

		foreach ( $modules as $module ) {
			$this->modules[ $module->get_id() ] = $module;
		}
	}

	/**
	 * Registers the hooks and boots the enabled modules.
	 */
	public function run() {
		// The backups of the database, before the conversion into a network too.
		APG_Multisite_Backup::boot();
		// The packages too: a single installation exports and imports them without a license.
		APG_Multisite_Package::boot();
		APG_Multisite_Package_Admin::boot();

		// A single installation gets one screen: the conversion into a network.
		if ( ! is_multisite() ) {
			$installer = is_admin();
			if ( $installer ) {
				APG_Multisite_Installer::boot();
			}
			// And the staging, which works on a single website too (with a license).
			$this->modules['staging']->register();
			return;
		}

		// The first visit to the network administration after that conversion finishes it; the
		// check of the conversion is answered here, and what did not come back is told.
		add_action( 'admin_init', array( 'APG_Multisite_Installer', 'finish' ), 1 );
		add_action( 'send_headers', array( 'APG_Multisite_Installer', 'proof' ) );
		add_action( 'network_admin_notices', array( 'APG_Multisite_Installer', 'plugins_notice' ) );

		$settings_page = APG_Multisite_Settings::instance();

		add_action( 'network_admin_menu', array( $settings_page, 'add_plugin_page' ) );
		add_action( 'admin_bar_menu', array( $settings_page, 'add_admin_bar_link' ), 25 );
		add_action( 'network_admin_edit_' . APG_Multisite_Settings::SAVE_ACTION, array( $settings_page, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $settings_page, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'check_version' ) );

		// A deleted site leaves no relationships or links behind.
		add_action( 'wp_uninitialize_site', array( $this, 'forget_site' ) );

		// Details of the sites and the plugins each one may activate.
		APG_Multisite_Sites::register();
		// Groups of sites, and where each plugin and theme is active.
		APG_Multisite_Site_Groups::register();
		APG_Multisite_Plugin_Usage::register();

		APG_Multisite_Log::boot();
		if ( is_admin() ) {
			APG_Multisite_Activity::register();
			APG_Multisite_Health::register();
			APG_Multisite_Config::register();
			add_filter( 'apg_multisite_settings_notices', array( 'APG_Multisite_Activity', 'notices' ) );
		}

		// Free features always work. The Pro ones need a working license: without it the Pro
		// behaves as the free version, and what was done with it keeps working.
		$pro = false;

		foreach ( $this->modules as $id => $module ) {
			$module->register();

			if ( self::is_module_enabled( $id ) && $module->is_available() ) {
				$module->boot( $pro );
			}
		}
	}

	/**
	 * Runs the version check (upgrade routines and notices) once translations can be loaded.
	 */
	public function check_version() {
		new APG_Multisite_Upgrades();
	}

	/**
	 * Forgets a deleted site.
	 *
	 * @param WP_Site $site Deleted site.
	 */
	public function forget_site( $site ) {
		if ( ! $site instanceof WP_Site ) {
			return;
		}

		APG_Multisite_Network::instance()->forget_site( (int) $site->blog_id );
		APG_Multisite_Translations::forget_site( (int) $site->blog_id );
		APG_Multisite_Languages::forget_site( (int) $site->blog_id );
	}

	/**
	 * Returns the modules.
	 *
	 * @return APG_Multisite_Module[]
	 */
	public function get_modules() {
		return $this->modules;
	}

	/**
	 * Returns a module.
	 *
	 * @param string $id Module slug.
	 * @return APG_Multisite_Module|null
	 */
	public function get_module( $id ) {
		return isset( $this->modules[ $id ] ) ? $this->modules[ $id ] : null;
	}

	/**
	 * Default values of the general settings.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		$defaults = array(
			'modules'     => array(),
			'remove_data' => 'no',
		);
		return $defaults;
	}

	/**
	 * Every setting of the plugin, read from the database (not from the request global, which
	 * does not see what this request saved).
	 *
	 * @return array
	 */
	public static function get_options() {
		$options = get_site_option( self::OPTION, array() );
		$options = wp_parse_args( is_array( $options ) ? $options : array(), self::get_defaults() );

		if ( ! is_array( $options['modules'] ) ) {
			$options['modules'] = array();
		}

		return $options;
	}

	/**
	 * Saves every setting of the plugin and refreshes the request global the license code reads.
	 *
	 * @param array $options Settings.
	 */
	public static function update_options( array $options ) {
		global $apg_multisite_settings;

		update_site_option( self::OPTION, $options );
		$apg_multisite_settings = $options;
	}

	/**
	 * Whether a module is switched on.
	 *
	 * @param string $id Module slug.
	 * @return bool
	 */
	public static function is_module_enabled( $id ) {
		$options = self::get_options();
		return isset( $options['modules'][ $id ] ) && 'yes' === $options['modules'][ $id ];
	}

	/**
	 * Settings of a module merged with its defaults.
	 *
	 * @param string $id       Module slug.
	 * @param array  $defaults Default values.
	 * @return array
	 */
	public static function get_module_options( $id, array $defaults ) {
		$options = self::get_options();
		$stored  = isset( $options[ $id ] ) && is_array( $options[ $id ] ) ? $options[ $id ] : array();
		return wp_parse_args( $stored, $defaults );
	}

	/**
	 * Saves the settings of a module.
	 *
	 * @param string $id     Module slug.
	 * @param array  $values Settings.
	 */
	public static function update_module_options( $id, array $values ) {
		$options        = self::get_options();
		$options[ $id ] = $values;
		self::update_options( $options );
	}
}
