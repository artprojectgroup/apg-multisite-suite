<?php
/**
 * Conversion of a single WordPress installation into a network, in one click.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * On a single installation the plugin offers one thing: turning it into a network, by itself,
 * for people who cannot or do not know how to edit wp-config.php and .htaccess. It uses the
 * functions WordPress uses on its Network Setup screen (install_network(), populate_network()),
 * keeps the addresses of the website as they were, moves the license to the network, and
 * checks that the website still answers; if it does not, everything is put back.
 *
 * When the website is translated with WPML or Polylang, the same click goes on, once it is a
 * network, with the conversion into one site per language and the clean-up of the plugin.
 */
class APG_Multisite_Installer {

	/**
	 * Slug of the screen, under Tools.
	 */
	const PAGE = 'apg-multisite-convertir';

	/**
	 * AJAX action, and nonce action, of the conversion.
	 */
	const ACTION = 'apg_multisite_convertir_en_red';

	/**
	 * Option of the main site with the conversion: what was active, the addresses, the copies of
	 * the files and its state (converted, then finished).
	 */
	const OPTION = 'apg_multisite_conversion_red';

	/**
	 * Lines of wp-config.php written by the conversion, between these marks.
	 */
	const CONFIG_START = '/* APG Multisite Suite: multisite. */';

	/**
	 * Constants of a network in wp-config.php.
	 */
	const CONSTANTS = array( 'WP_ALLOW_MULTISITE', 'MULTISITE', 'SUBDOMAIN_INSTALL', 'DOMAIN_CURRENT_SITE', 'PATH_CURRENT_SITE', 'SITE_ID_CURRENT_SITE', 'BLOG_ID_CURRENT_SITE' );

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Registers the screen on a single installation.
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'convert' ) );
		add_action( 'admin_notices', array( __CLASS__, 'display_notice' ) );
	}

	/**
	 * Adds the screen under Tools.
	 */
	public static function add_page() {
		self::$hook = (string) add_management_page( __( 'Convert into a network', 'apg-multisite-suite' ), __( 'APG Multisite Suite', 'apg-multisite-suite' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
		if ( '' !== self::$hook ) {
			add_action( 'load-' . self::$hook, array( 'APG_Multisite_Help', 'add_tabs' ) );
		}
	}

	/**
	 * Scripts and styles of the screen: the license, the checks and the progress dialog.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		APG_Multisite_Settings::enqueue_process_script();
		APG_Multisite_Package_Admin::enqueue();
	}

	/**
	 * Points the administrator to the screen, on the dashboard and on the plugins screen.
	 */
	public static function display_notice() {
		$screen = get_current_screen();
		if ( ! current_user_can( 'manage_options' ) || ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><h3>%1$s</h3><p>%2$s</p><p><a href="%3$s" class="button button-primary">%4$s</a></p></div>',
			esc_html__( 'APG Multisite Suite', 'apg-multisite-suite' ),
			esc_html__( 'APG Multisite Suite works on a WordPress network: it can turn this website into one, in one click.', 'apg-multisite-suite' ),
			esc_url( admin_url( 'tools.php?page=' . self::PAGE ) ),
			esc_html__( 'Convert into a network', 'apg-multisite-suite' )
		);
	}

	/**
	 * What the website needs to become a network, each one with whether it is met.
	 *
	 * @return array[] Each one: ok (bool), label, detail, required (bool).
	 */
	public static function checks() {
		$home   = (string) get_option( 'home' );
		$parts  = wp_parse_url( $home );
		$config = APG_Multisite_Site_Cloner_Module::config_file();
		$server = self::server();
		$checks = array();

		$checks['address']     = array(
			'ok'       => ! isset( $parts['port'] ) && untrailingslashit( $home ) === untrailingslashit( (string) get_option( 'siteurl' ) ),
			'label'    => __( 'An address WordPress can turn into a network', 'apg-multisite-suite' ),
			'detail'   => isset( $parts['port'] ) ? __( 'WordPress networks cannot work on an address with a port number (such as :8080).', 'apg-multisite-suite' ) : __( 'WordPress is installed in a folder other than the address of the website (siteurl and home differ): move it first.', 'apg-multisite-suite' ),
			'required' => true,
		);
		$checks['permalinks']  = array(
			'ok'       => '' !== (string) get_option( 'permalink_structure' ),
			'label'    => __( 'Pretty permalinks', 'apg-multisite-suite' ),
			'detail'   => __( 'Choose any structure other than Plain in Settings → Permalinks: the sites of a network need it.', 'apg-multisite-suite' ),
			'required' => true,
		);
		$checks['config_line'] = array(
			'ok'       => '' !== $config && is_readable( $config ) && false !== self::config_anchor( (string) file_get_contents( $config ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
			'label'    => __( 'wp-config.php has the line that loads WordPress', 'apg-multisite-suite' ),
			'detail'   => __( 'The network is switched on in wp-config.php before the line require_once ABSPATH . \'wp-settings.php\';, and it is not there. Ask your hosting, or add the network by hand from Tools → Network Setup.', 'apg-multisite-suite' ),
			'required' => true,
		);
		$checks['config']      = array(
			'ok'       => '' !== $config && wp_is_writable( $config ),
			'label'    => __( 'wp-config.php can be written', 'apg-multisite-suite' ),
			'detail'   => __( 'The web server needs permission to write wp-config.php, where the network is switched on. Ask your hosting to allow it for a moment.', 'apg-multisite-suite' ),
			'required' => true,
		);
		if ( 'nginx' === $server ) {
			$checks['server'] = array(
				'ok'       => false,
				'label'    => __( 'Rules of the web server', 'apg-multisite-suite' ),
				'detail'   => __( 'The server is nginx: its rules for a WordPress network (subdirectories) must be added by your hosting. Ask for them before converting; the main site works without them, the other sites do not.', 'apg-multisite-suite' ),
				'required' => false,
			);
		} elseif ( 'iis' === $server ) {
			$checks['server'] = array(
				'ok'       => false,
				'label'    => __( 'Rules of the web server', 'apg-multisite-suite' ),
				'detail'   => __( 'The server is IIS: its rules (web.config) must be changed by hand, so the conversion is not available here.', 'apg-multisite-suite' ),
				'required' => true,
			);
		} else {
			$htaccess         = self::htaccess_file();
			$checks['server'] = array(
				'ok'       => file_exists( $htaccess ) ? wp_is_writable( $htaccess ) : wp_is_writable( dirname( $htaccess ) ),
				'label'    => __( '.htaccess can be written', 'apg-multisite-suite' ),
				'detail'   => __( 'The rules of the network go in the .htaccess file of the website. Give the web server permission to write it.', 'apg-multisite-suite' ),
				'required' => true,
			);
		}

		return $checks;
	}

	/**
	 * The first requirement that is not met.
	 *
	 * @param array[] $checks Checks, as checks() returns them.
	 * @return array|null The check, or null when every requirement is met.
	 */
	private static function blocking_check( array $checks ) {
		foreach ( $checks as $check ) {
			if ( $check['required'] && ! $check['ok'] ) {
				return $check;
			}
		}
		return null;
	}

	/**
	 * The web server: apache (Apache and LiteSpeed, which read .htaccess), nginx or iis.
	 *
	 * @return string
	 */
	private static function server() {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( false !== strpos( $software, 'nginx' ) ) {
			return 'nginx';
		}
		if ( false !== strpos( $software, 'microsoft-iis' ) ) {
			return 'iis';
		}
		return 'apache';
	}

	/**
	 * Path of the .htaccess of the website.
	 *
	 * @return string
	 */
	private static function htaccess_file() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return get_home_path() . '.htaccess';
	}

	/**
	 * The multilingual plugin of the website and its languages, or null.
	 *
	 * @return array|null
	 */
	private static function multilingual() {
		$found = null;
		return $found;
	}

	/**
	 * The screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$checks = self::checks();
		$ready  = null === self::blocking_check( $checks );
		$found  = self::multilingual();
		?>
		<div class="wrap apg-multisite">
			<h2><?php esc_html_e( 'APG Multisite Suite', 'apg-multisite-suite' ); ?></h2>
			<?php
			?>
			<h2><?php esc_html_e( 'Convert this website into a network', 'apg-multisite-suite' ); ?></h2>
			<p><?php esc_html_e( 'This website becomes the main site of a WordPress network (subdirectories), with every address as it is now: no link of the website changes. The plugin does what the network setup of WordPress asks you to do by hand: it writes wp-config.php and .htaccess, switches the plugins off and on again and leaves the network ready. If the website does not answer afterwards, everything is put back as it was.', 'apg-multisite-suite' ); ?></p>
			<table class="widefat striped apg-multisite-checks">
				<tbody>
					<?php foreach ( $checks as $check ) : ?>
						<tr>
							<td>
								<span class="dashicons <?php echo esc_attr( $check['ok'] ? 'dashicons-yes-alt apg-multisite-good' : ( $check['required'] ? 'dashicons-dismiss apg-multisite-bad' : 'dashicons-warning apg-multisite-warn' ) ); ?>" aria-hidden="true"></span>
								<strong><?php echo esc_html( $check['label'] ); ?></strong>
								<?php if ( ! $check['ok'] ) : ?>
									<br /><span class="description"><?php echo esc_html( $check['detail'] ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			?>
			<?php
			$backup_here = false;
			if ( ! $backup_here ) :
				?>
				<p class="description"><?php esc_html_e( 'No backup is made before the conversion: make one first with your hosting or with a backup plugin.', 'apg-multisite-suite' ); ?></p>
				<p><label><input type="checkbox" id="apg_multisite_red_copia" /> <?php esc_html_e( 'I have a recent backup of the files and the database of this website', 'apg-multisite-suite' ); ?></label></p>
			<?php else : ?>
			<fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Backup', 'apg-multisite-suite' ); ?></legend>
				<?php // One or the other: the backup of the plugin, or one of your own. ?>
				<p><label><input type="radio" name="apg_multisite_red_copia_elegida" id="apg_multisite_red_hacer_copia" checked="checked" /> <?php esc_html_e( 'Make a backup of the database, wp-config.php and .htaccess first (recommended)', 'apg-multisite-suite' ); ?></label></p>
				<p><label><input type="radio" name="apg_multisite_red_copia_elegida" id="apg_multisite_red_copia" /> <?php esc_html_e( 'I have a recent backup of the files and the database of this website', 'apg-multisite-suite' ); ?></label></p>
			</fieldset>
			<?php endif; ?>
			<p>
				<?php
				if ( $ready ) {
					APG_Multisite_Settings::render_process_button(
						__( 'Convert into a network', 'apg-multisite-suite' ),
						self::ACTION,
						__( 'Converting into a network', 'apg-multisite-suite' ),
						array( 'apg_multisite_red_hacer_copia', 'apg_multisite_red_copia', 'apg_multisite_red_idiomas' ),
						__( 'This website is going to become a WordPress network. The plugins are switched off and on again. Go on?', 'apg-multisite-suite' )
					);
				} else {
					echo '<button type="button" class="button button-primary" disabled="disabled">' . esc_html__( 'Convert into a network', 'apg-multisite-suite' ) . '</button> ';
					echo '<span class="description">' . esc_html__( 'Solve what is marked above first.', 'apg-multisite-suite' ) . '</span>';
				}
				?>
			</p>
			<?php APG_Multisite_Package_Admin::render(); ?>
			<?php
			?>
		</div>
		<?php
	}

	/**
	 * The conversion. AJAX: the backup first, in batches, when it was asked for; then the
	 * conversion, in one request.
	 */
	public static function convert() {
		if ( false === check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			APG_Multisite_Settings::send_nonce_error();
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'install_plugins' ) || is_multisite() ) {
			self::fail( __( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ) );
		}
		$make = false;
		$state = isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : '';
		if ( ! $make && ( ! isset( $_POST['apg_multisite_red_copia'] ) || 'yes' !== $_POST['apg_multisite_red_copia'] ) ) {
			self::fail( __( 'Tick that you have a backup of the website first.', 'apg-multisite-suite' ) );
		}
		$languages = isset( $_POST['apg_multisite_red_idiomas'] ) && 'yes' === $_POST['apg_multisite_red_idiomas'] && self::multilingual();

		// What the conversion needs is checked before the backup: no backup for nothing.
		$blocking = '' === $state ? self::blocking_check( self::checks() ) : null;
		if ( $blocking ) {
			self::fail( $blocking['detail'] );
		}


		$result = self::run( (bool) $languages );
		if ( is_wp_error( $result ) ) {
			self::fail( $result->get_error_message() . ( $make ? ' ' . __( 'The backup made before the conversion is in the list of backups of this screen, and its emergency link is in your email.', 'apg-multisite-suite' ) : '' ) );
		}

		wp_send_json_success(
			array(
				'total'     => 1,
				'remaining' => 0,
				'state'     => 'done',
				'message'   => __( 'This website is a network now. WordPress asks you to log in again, and then the network administration opens.', 'apg-multisite-suite' ),
				'redirect'  => $result,
			)
		);
	}

	/**
	 * Converts the installation. Every requirement is checked again here; whatever fails after
	 * the files changed puts them back.
	 *
	 * @param bool $languages Whether to go on with one site per language afterwards.
	 * @return string|WP_Error Address of the network administration to open.
	 */
	public static function run( $languages = false ) {
		global $wpdb;

		$blocking = self::blocking_check( self::checks() );
		if ( $blocking ) {
			return new WP_Error( 'checks', $blocking['detail'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One conversion at a time.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $wpdb->prefix . 'apg_multisite_red' ) ) ) {
			return new WP_Error( 'busy', __( 'The conversion is already running.', 'apg-multisite-suite' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		require_once ABSPATH . 'wp-admin/includes/network.php';

		// A conversion cut off halfway left the plugins switched off: the list it noted is the one.
		$previous = get_option( self::OPTION );
		$plugins  = is_array( $previous ) && 'converting' === $previous['status'] && ! empty( $previous['plugins'] ) ? $previous['plugins'] : (array) get_option( 'active_plugins', array() );

		$config   = APG_Multisite_Site_Cloner_Module::config_file();
		$htaccess = 'apache' === self::server() ? self::htaccess_file() : '';
		$copies   = self::copies_folder();
		$state    = array(
			'status'    => 'converting',
			'time'      => time(),
			'token'     => strtolower( wp_generate_password( 20, false ) ),
			'plugins'   => $plugins,
			'links'     => array(
				'permalink_structure' => (string) get_option( 'permalink_structure' ),
				'category_base'       => (string) get_option( 'category_base' ),
				'tag_base'            => (string) get_option( 'tag_base' ),
			),
			'config'    => $config,
			'config_bk' => '' !== $copies ? $copies . '/wp-config.php' : '',
			'htaccess'  => $htaccess,
			'ht_bk'     => '' !== $copies && '' !== $htaccess && file_exists( $htaccess ) ? $copies . '/htaccess.php' : '',
			'ht_new'    => '' !== $htaccess && ! file_exists( $htaccess ),
			'languages' => $languages,
		);

		// Copies of the two files first, where the web cannot read them: nothing changes without
		// them.
		if ( '' === $copies || ! self::keep_copy( $config, $state['config_bk'] ) || ( '' !== $state['ht_bk'] && ! self::keep_copy( $htaccess, $state['ht_bk'] ) ) ) {
			self::release();
			return new WP_Error( 'backup', __( 'wp-config.php and .htaccess could not be copied before changing them, so nothing has been changed.', 'apg-multisite-suite' ) );
		}
		update_option( self::OPTION, $state, false );

		// From here on, a request that dies (a time limit of the server, a closed browser) puts
		// everything back on its way out, instead of leaving the website halfway.
		ignore_user_abort( true );
		@set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Long step; some hosts forbid raising the limit, and then the step goes on with theirs.
		register_shutdown_function( array( __CLASS__, 'cut_off' ) );

		// The plugins are switched off while the network is set up, as WordPress asks; this one
		// stays, it is doing the work. Silently, both ways: what each plugin keeps (its scheduled
		// tasks, its settings) is exactly as it was when it comes back.
		$others = array_values( array_diff( $state['plugins'], array( APG_MULTISITE_DIRECCION ) ) );
		deactivate_plugins( $others, true, false );

		// The network tables, as the Network Setup screen of WordPress does; first without what
		// an attempt cut off halfway may have left (this website is not a network: nothing uses
		// them, and WordPress would refuse to create a network where one already is).
		self::drop_network_tables();
		install_network();
		$user   = wp_get_current_user();
		$parts  = wp_parse_url( (string) get_option( 'home' ) );
		$domain = strtolower( (string) $parts['host'] );
		$path   = isset( $parts['path'] ) ? trailingslashit( '/' . trim( (string) $parts['path'], '/' ) ) : '/';
		$path   = '//' === $path ? '/' : $path;
		// WordPress refuses a network without a name: a website without a title takes its domain.
		$name   = trim( (string) get_option( 'blogname' ) );
		$result = populate_network( 1, $domain, $user->user_email, '' !== $name ? $name : $domain, $path, false );
		if ( is_wp_error( $result ) && 'no_wildcard_dns' !== $result->get_error_code() ) {
			return self::undo( $state, $result );
		}

		// populate_network() gives the main site /blog/ addresses: its own ones come back, and the
		// rules it built with /blog/ are rebuilt on the next request.
		foreach ( $state['links'] as $name => $value ) {
			update_option( $name, $value );
		}
		delete_option( 'rewrite_rules' );

		// The settings and the license of the plugin move to the network, and it is active on it.
		self::move_options_to_network();
		self::set_network_meta( 'active_sitewide_plugins', maybe_serialize( array( APG_MULTISITE_DIRECCION => time() ) ) );

		$written = self::write_config( $config, $domain, $path );
		if ( true !== $written ) {
			return self::undo(
				$state,
				new WP_Error(
					'files',
					'anchor' === $written
						? __( 'wp-config.php could not be changed: the line that loads WordPress (require_once ABSPATH . \'wp-settings.php\';) is not in it, and the network must be switched on before it. Everything has been put back as it was.', 'apg-multisite-suite' )
						: __( 'wp-config.php could not be written: the web server has no permission to write it. Everything has been put back as it was.', 'apg-multisite-suite' )
				)
			);
		}
		if ( '' !== $htaccess && ! self::write_htaccess( $htaccess, $path ) ) {
			return self::undo( $state, new WP_Error( 'files', __( '.htaccess could not be written: the web server has no permission to write it, or to create it in the folder of the website. Everything has been put back as it was.', 'apg-multisite-suite' ) ) );
		}

		/**
		 * Filters whether the website is asked, after the conversion, whether it still answers.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $check Whether to check it. Default true.
		 */
		if ( apply_filters( 'apg_multisite_conversion_check', true ) && ! self::answers() ) {
			return self::undo( $state, new WP_Error( 'answer', __( 'The website did not answer as a network, so everything has been put back as it was and nothing is lost. A cache of the server may still be serving the old wp-config.php: ask your hosting, and try again.', 'apg-multisite-suite' ) ) );
		}

		$state['status'] = 'converted';
		update_option( self::OPTION, $state, false );
		self::release();

		return site_url( 'wp-admin/network/settings.php?page=' . APG_Multisite_Settings::PAGE_SLUG );
	}

	/**
	 * Copies the options of the plugin (settings, license, updates) to the network table, where a
	 * network reads them.
	 */
	private static function move_options_to_network() {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Moved once, during the conversion.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name IN ( %s, %s ) ) AND option_name <> %s",
				$wpdb->esc_like( 'apg_multisite_' ) . '%',
				'external_updates-apg-multisite-suite',
				'apg_actualizador_limpio_apg-multisite-suite',
				self::OPTION
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $rows as $row ) {
			self::set_network_meta( $row->option_name, $row->option_value );
		}
	}

	/**
	 * Writes a row of the network table straight into the database: the network exists only there
	 * until wp-config.php says so, and the functions of WordPress do not see it yet.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Meta value, already serialised.
	 */
	private static function set_network_meta( $key, $value ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Network table, one row.
		$wpdb->delete(
			$wpdb->sitemeta,
			array(
				'site_id'  => 1,
				'meta_key' => $key,
			)
		);
		$wpdb->insert(
			$wpdb->sitemeta,
			array(
				'site_id'    => 1,
				'meta_key'   => $key,
				'meta_value' => $value,
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	}

	/**
	 * Writes the constants of the network in wp-config.php, before the line that loads
	 * WordPress, replacing any of them already there. Written aside and moved in.
	 *
	 * @param string $file   Path of wp-config.php.
	 * @param string $domain Domain of the network.
	 * @param string $path   Path of the network.
	 * @return bool
	 */
	public static function write_config( $file, $domain, $path ) {
		$text = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		if ( '' === $text ) {
			return 'write';
		}
		foreach ( self::CONSTANTS as $constant ) {
			$text = preg_replace( '/^[ \t]*define\s*\(\s*[\'"]' . $constant . '[\'"].*?\)\s*;[^\n]*\n/mi', '', $text );
		}
		$text  = str_replace( self::CONFIG_START . "\n", '', (string) $text );
		$block = self::CONFIG_START . "\n"
			. "define( 'WP_ALLOW_MULTISITE', true );\n"
			. "define( 'MULTISITE', true );\n"
			. "define( 'SUBDOMAIN_INSTALL', false );\n"
			. "define( 'DOMAIN_CURRENT_SITE', '" . addslashes( $domain ) . "' );\n"
			. "define( 'PATH_CURRENT_SITE', '" . addslashes( $path ) . "' );\n"
			. "define( 'SITE_ID_CURRENT_SITE', 1 );\n"
			. "define( 'BLOG_ID_CURRENT_SITE', 1 );\n\n";

		$anchor = self::config_anchor( $text );
		if ( false === $anchor ) {
			return 'anchor';
		}
		$text = substr( $text, 0, $anchor ) . $block . substr( $text, $anchor );

		return self::replace_file( $file, $text ) ? true : 'write';
	}

	/**
	 * Where the constants of the network go in wp-config.php: before the comment "That's all,
	 * stop editing!", or before the line that loads WordPress, however it is written
	 * (require_once( ABSPATH . "wp-settings.php" ), require ABSPATH.'/wp-settings.php'…).
	 *
	 * @param string $text Content of wp-config.php.
	 * @return int|false Position, or false when there is none.
	 */
	private static function config_anchor( $text ) {
		foreach ( array( '/\/\*+\s*That\W?s all,?\s*stop editing/i', '/^[ \t]*(?:require|include)(?:_once)?\s*\(?\s*ABSPATH\s*\.\s*[\'"]\/?wp-settings\.php[\'"]\s*\)?\s*;/mi' ) as $pattern ) {
			if ( preg_match( $pattern, $text, $found, PREG_OFFSET_CAPTURE ) ) {
				return (int) $found[0][1];
			}
		}
		return false;
	}

	/**
	 * Replaces a file whole or not at all: written aside, with its permissions, and moved in.
	 * PHP is told the file changed, or a cache of the server could keep running the old one.
	 *
	 * @param string $file    File.
	 * @param string $content New content.
	 * @return bool
	 */
	private static function replace_file( $file, $content ) {
		$aside = $file . '.apg-tmp';
		if ( false === @file_put_contents( $aside, $content ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Written aside, then moved in; checked here.
			// The folder does not let a file be created next to it, but the file itself can be
			// written (a common setting of hostings): written in place, locked while it is.
			$written = wp_is_writable( $file ) && false !== @file_put_contents( $file, $content, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Checked here.
			if ( $written && function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( $file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every host allows it.
			}
			return $written;
		}
		if ( file_exists( $file ) ) {
			@chmod( $aside, fileperms( $file ) & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Same permissions as before.
		}
		$moved = @rename( $aside, $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replacement.
		if ( ! $moved ) {
			wp_delete_file( $aside );
		} elseif ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every host allows it.
		}
		return $moved;
	}

	/**
	 * Folder, among the backups, for the copies of wp-config.php and .htaccess of a conversion.
	 *
	 * @return string '' when it cannot be created.
	 */
	private static function copies_folder() {
		if ( ! APG_Multisite_Backup::prepare_root() ) {
			return '';
		}
		$folder = APG_Multisite_Backup::root() . '/conversion';
		if ( ! wp_mkdir_p( $folder ) ) {
			return '';
		}
		if ( ! file_exists( $folder . '/index.php' ) ) {
			file_put_contents( $folder . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Protection file.
		}
		return $folder;
	}

	/**
	 * Keeps a copy of a file that the web cannot read: a PHP file that ends the request first.
	 *
	 * @param string $file File.
	 * @param string $copy Copy.
	 * @return bool
	 */
	private static function keep_copy( $file, $copy ) {
		$content = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		return false !== $content && false !== file_put_contents( $copy, APG_Multisite_Backup_Engine::HEADER . $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Copy among the backups.
	}

	/**
	 * Puts a file back from its copy.
	 *
	 * @param string $copy Copy.
	 * @param string $file File.
	 * @return bool
	 */
	private static function put_back( $copy, $file ) {
		$content = is_readable( $copy ) ? file_get_contents( $copy ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Copy among the backups.
		if ( false === $content || 0 !== strpos( $content, APG_Multisite_Backup_Engine::HEADER ) ) {
			return false;
		}
		return self::replace_file( $file, substr( $content, strlen( APG_Multisite_Backup_Engine::HEADER ) ) );
	}

	/**
	 * Deletes the copies of a conversion that ended, well or not.
	 *
	 * @param array $state State of the conversion.
	 */
	private static function forget_copies( array $state ) {
		foreach ( array( 'config_bk', 'ht_bk' ) as $copy ) {
			if ( ! empty( $state[ $copy ] ) && file_exists( $state[ $copy ] ) ) {
				wp_delete_file( $state[ $copy ] );
			}
		}
	}

	/**
	 * The end of the request of a conversion: if it was cut off before ending, well or not,
	 * everything is put back.
	 */
	public static function cut_off() {
		wp_cache_delete( self::OPTION, 'options' );
		$state = get_option( self::OPTION );
		if ( is_array( $state ) && 'converting' === $state['status'] ) {
			self::undo( $state, new WP_Error( 'cut', __( 'The conversion was cut off before it ended, so everything has been put back as it was.', 'apg-multisite-suite' ) ) );
		}
	}

	/**
	 * Answers the check of the conversion: the request with its token gets a mark, only when
	 * WordPress runs as a network. A website that still runs as a single one (a cache of the
	 * server serving the old wp-config.php, a constant defined before) does not pass the check.
	 */
	public static function proof() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A token of the conversion, compared below.
		$token = isset( $_GET['apg_multisite_red'] ) ? sanitize_key( wp_unslash( $_GET['apg_multisite_red'] ) ) : '';
		if ( '' === $token ) {
			// Every other request of the website: the option is not autoloaded, so it is not read.
			return;
		}
		$state = get_option( self::OPTION );
		if ( is_multisite() && is_array( $state ) && ! empty( $state['token'] ) && hash_equals( (string) $state['token'], $token ) ) {
			header( 'X-APG-Multisite: red' );
		}
	}

	/**
	 * Writes the rules of a subdirectory network in the WordPress block of .htaccess: the same
	 * rules the Network Setup screen of WordPress shows.
	 *
	 * @param string $file .htaccess.
	 * @param string $path Path of the network.
	 * @return bool
	 */
	public static function write_htaccess( $file, $path ) {
		$base  = '/' === $path ? '/' : trailingslashit( $path );
		$inner = ''; // The folder of WordPress inside the website: none, as siteurl and home are the same.
		$rules = array(
			'RewriteEngine On',
			'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
			'RewriteBase ' . $base,
			'RewriteRule ^index\.php$ - [L]',
			'',
			'# add a trailing slash to /wp-admin',
			'RewriteRule ^([_0-9a-zA-Z-]+/)?wp-admin$ $1wp-admin/ [R=301,L]',
			'',
			'RewriteCond %{REQUEST_FILENAME} -f [OR]',
			'RewriteCond %{REQUEST_FILENAME} -d',
			'RewriteRule ^ - [L]',
			'RewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content|admin|includes).*) ' . $inner . '$2 [L]',
			'RewriteRule ^([_0-9a-zA-Z-]+/)?(.*\.php)$ ' . $inner . '$2 [L]',
			'RewriteRule . index.php [L]',
		);
		return insert_with_markers( $file, 'WordPress', $rules );
	}

	/**
	 * Whether the website answers after the conversion: its home page, without a server error.
	 *
	 * @return bool
	 */
	private static function answers() {
		$state    = get_option( self::OPTION );
		$response = wp_remote_get(
			add_query_arg( 'apg_multisite_red', is_array( $state ) && ! empty( $state['token'] ) ? $state['token'] : 'x', home_url( '/' ) ),
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'sslverify'   => false,
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 500 && 'red' === wp_remote_retrieve_header( $response, 'x-apg-multisite' );
	}

	/**
	 * Puts the website back as it was: its files, its plugins and its addresses. The tables of the
	 * network stay, empty of meaning without the constants of wp-config.php.
	 *
	 * @param array    $state State of the conversion.
	 * @param WP_Error $error What went wrong.
	 * @return WP_Error
	 */
	private static function undo( array $state, WP_Error $error ) {
		$back = self::put_back( $state['config_bk'], $state['config'] );
		if ( '' !== $state['ht_bk'] ) {
			$back = self::put_back( $state['ht_bk'], $state['htaccess'] ) && $back;
		} elseif ( ! empty( $state['ht_new'] ) && file_exists( $state['htaccess'] ) ) {
			// The conversion wrote it where there was none.
			wp_delete_file( $state['htaccess'] );
		}
		update_option( 'active_plugins', $state['plugins'] );
		foreach ( $state['links'] as $name => $value ) {
			update_option( $name, $value );
		}
		delete_option( 'rewrite_rules' );
		self::drop_network_tables();
		$state['status'] = 'failed';
		if ( $back ) {
			self::forget_copies( $state );
		}
		update_option( self::OPTION, $state, false );
		self::release();
		if ( ! $back ) {
			return new WP_Error( 'files', $error->get_error_message() . ' ' . __( 'wp-config.php or .htaccess could not be put back: copy them by hand from wp-content/apg-multisite-seguridad/conversion.', 'apg-multisite-suite' ) );
		}
		return $error;
	}

	/**
	 * Drops the tables of a network on this installation, which is not one: what an attempt that
	 * failed or was cut off left.
	 */
	private static function drop_network_tables() {
		global $wpdb;
		foreach ( $wpdb->tables( 'ms_global' ) as $table => $prefixed ) {
			$wpdb->$table = $prefixed;
			// Signups is also the table of BuddyPress on a single website: it stays.
			if ( 'signups' === $table ) {
				continue;
			}
			$wpdb->query( "DROP TABLE IF EXISTS `{$prefixed}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Network tables of a website that is not a network.
		}
	}

	/**
	 * Releases the lock of the conversion.
	 */
	private static function release() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $wpdb->prefix . 'apg_multisite_red' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
	}

	/**
	 * Sends an error to the progress dialog.
	 *
	 * @param string $message Message.
	 */
	private static function fail( $message ) {
		wp_send_json_error(
			array(
				'code'    => 'convert',
				'message' => $message,
			),
			400
		);
	}

	/**
	 * First request of the network administration after the conversion: the plugins come back on
	 * the main site (network-wide only those that ask for it), the addresses are rebuilt, and the
	 * administrator goes on to the conversion into languages, when it was asked for, or to the
	 * settings of the plugin. Each plugin is noted before it is activated, so one that breaks is
	 * not tried again.
	 */
	public static function finish() {
		if ( ! is_network_admin() || ! is_super_admin() ) {
			return;
		}
		$url = self::finish_network();
		if ( '' !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * After the conversion, the plugins that could not be switched on again: once, in the
	 * network administration.
	 */
	public static function plugins_notice() {
		if ( ! current_user_can( 'manage_network_plugins' ) ) {
			return;
		}
		$main  = get_main_site_id();
		$state = get_blog_option( $main, self::OPTION );
		if ( ! is_array( $state ) || 'finished' !== $state['status'] || ! empty( $state['told'] ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$missing = array();
		foreach ( array_keys( isset( $state['tried'] ) ? (array) $state['tried'] : array() ) as $plugin ) {
			switch_to_blog( $main );
			$active = is_plugin_active( $plugin );
			restore_current_blog();
			if ( ! $active && file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
				$data      = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin, false, false );
				$missing[] = '' !== $data['Name'] ? $data['Name'] : $plugin;
			}
		}
		$state['told'] = true;
		update_blog_option( $main, self::OPTION, $state );
		if ( $missing ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: list of plugins. */
						__( 'These plugins could not be switched on again after the conversion into a network, because they failed when they were activated: %s. Activate them by hand, one by one, from Plugins.', 'apg-multisite-suite' ),
						implode( ', ', $missing )
					)
				)
			);
		}
	}

	/**
	 * The work of finish(): plugins, addresses and modules.
	 *
	 * @return string Address to open next, or '' when there was nothing to finish.
	 */
	public static function finish_network() {
		$main  = get_main_site_id();
		$state = get_blog_option( $main, self::OPTION );
		// Converting: the request that converted died after writing wp-config.php, and this one
		// runs as a network, so the conversion did its job.
		if ( ! is_array( $state ) || ! in_array( $state['status'], array( 'converted', 'converting' ), true ) ) {
			return '';
		}
		self::forget_copies( $state );

		// The plugin was switched on in the network without its activation: its tables and
		// relationships are created now, before anything uses them.
		APG_Multisite_Upgrades::install();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$skip = array();
		foreach ( $state['plugins'] as $plugin ) {
			if ( APG_MULTISITE_DIRECCION === $plugin || in_array( $plugin, $skip, true ) || ! empty( $state['tried'][ $plugin ] ) || ! file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
				continue;
			}
			$state['tried'][ $plugin ] = true;
			update_blog_option( $main, self::OPTION, $state );
			$data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin, false, false );
			activate_plugin( $plugin, '', ! empty( $data['Network'] ), true );
		}

		switch_to_blog( $main );
		// Active on the whole network now, so not on the list of the site any more.
		update_option( 'active_plugins', array_values( array_diff( (array) get_option( 'active_plugins', array() ), array( APG_MULTISITE_DIRECCION ) ) ) );
		flush_rewrite_rules();
		restore_current_blog();

		$state['status'] = 'finished';
		update_blog_option( $main, self::OPTION, $state );

		$url = APG_Multisite_Settings::get_page_url();
		return $url;
	}
}
