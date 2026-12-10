<?php
/**
 * Details of each site in the network administration, and the plugins each site may activate.
 *
 * - Sites list: ID with the site icon, last access, theme and active plugins, and a state for the
 *   sites hidden from search engines.
 * - Sites -> Edit site -> Plugins: what the site uses, and which plugins its administrators may
 *   activate. The themes keep the native Themes tab of the same screen.
 * - In each site, the administrators who are not super admins only see, and only activate, the
 *   plugins allowed there. Plugins already active stay active and visible: nothing is switched off.
 *
 * Free feature: no license involved.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Network administration of the sites.
 */
final class APG_Multisite_Sites {

	/**
	 * Slug of the Plugins tab of the edition of a site.
	 */
	const PAGE = 'apg-multisite-site-plugins';

	/**
	 * Action of the form of that tab.
	 */
	const SAVE_ACTION = 'apg_multisite_site_plugins';

	/**
	 * Site meta (or site option without site meta) with the last access to the site.
	 */
	const LAST_ACCESS = 'apg_multisite_last_access';

	/**
	 * Site meta (or site option) with the mode: 'all' (default) or 'list'.
	 */
	const MODE = 'apg_multisite_plugins_mode';

	/**
	 * Site meta (or site option) with the plugins allowed in 'list' mode.
	 */
	const ALLOWED = 'apg_multisite_plugins_allowed';

	/**
	 * Registers the hooks. Runs on every request of a network.
	 */
	public static function register() {
		add_action( 'wp_login', array( __CLASS__, 'record_access' ), 10, 2 );

		// The restriction applies in the administration of every site.
		add_filter( 'all_plugins', array( __CLASS__, 'filter_all_plugins' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_activate_cap' ), 10, 4 );
		add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'filter_activation' ), 10, 2 );

		if ( ! is_network_admin() ) {
			return;
		}

		add_filter( 'wpmu_blogs_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_sites_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'display_site_states', array( __CLASS__, 'site_states' ), 10, 2 );

		add_filter( 'network_edit_site_nav_links', array( __CLASS__, 'nav_link' ) );
		add_action( 'network_admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'network_admin_edit_' . self::SAVE_ACTION, array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/*
	 * Storage. Site meta (the network table, WordPress 5.1+) when the network has it, so nothing of
	 * this lands in the options of the site (and in its copies, clones and staging comparisons).
	 */

	/**
	 * Reads a value of a site.
	 *
	 * @param int    $site_id Site.
	 * @param string $key     Key.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	private static function get( $site_id, $key, $fallback ) {
		if ( is_site_meta_supported() ) {
			$value = get_site_meta( $site_id, $key, true );
			return '' === $value ? $fallback : $value;
		}
		return get_blog_option( $site_id, $key, $fallback );
	}

	/**
	 * Saves a value of a site.
	 *
	 * @param int    $site_id Site.
	 * @param string $key     Key.
	 * @param mixed  $value   Value.
	 */
	private static function set( $site_id, $key, $value ) {
		if ( is_site_meta_supported() ) {
			update_site_meta( $site_id, $key, $value );
			return;
		}
		update_blog_option( $site_id, $key, $value );
	}

	/**
	 * Removes a value of a site.
	 *
	 * @param int    $site_id Site.
	 * @param string $key     Key.
	 */
	private static function forget( $site_id, $key ) {
		if ( is_site_meta_supported() ) {
			delete_site_meta( $site_id, $key );
			return;
		}
		delete_blog_option( $site_id, $key );
	}

	/**
	 * Plugins a site may activate, or null if it may activate every plugin.
	 *
	 * @param int $site_id Site.
	 * @return string[]|null
	 */
	public static function allowed_plugins( $site_id ) {
		if ( 'list' !== self::get( $site_id, self::MODE, 'all' ) ) {
			return null;
		}
		$allowed = self::get( $site_id, self::ALLOWED, array() );
		return is_array( $allowed ) ? array_values( array_filter( $allowed, 'is_string' ) ) : array();
	}

	/*
	 * Last access.
	 */

	/**
	 * Records the access to the site where a user logs in.
	 *
	 * @param string  $user_login Login.
	 * @param WP_User $user       User.
	 */
	public static function record_access( $user_login, $user = null ) {
		unset( $user_login, $user );
		self::set( get_current_blog_id(), self::LAST_ACCESS, time() );
	}

	/*
	 * Restriction in each site.
	 */

	/**
	 * Whether the screen and the second barrier apply to the current user in the current site. The
	 * REST API is held by the capability (map_activate_cap()). WP-CLI is not restricted: whoever
	 * runs it has the server.
	 *
	 * @return bool
	 */
	private static function restricts() {
		return is_admin() && ! is_network_admin() && ! is_super_admin();
	}

	/**
	 * Hides from the Plugins screen of a site the plugins it may not activate. The active ones stay.
	 *
	 * @param array $plugins Installed plugins.
	 * @return array
	 */
	public static function filter_all_plugins( $plugins ) {
		if ( ! self::restricts() || ! is_array( $plugins ) ) {
			return $plugins;
		}
		$allowed = self::allowed_plugins( get_current_blog_id() );
		if ( null === $allowed ) {
			return $plugins;
		}
		$active = (array) get_option( 'active_plugins', array() );
		foreach ( array_keys( $plugins ) as $file ) {
			if ( ! in_array( $file, $allowed, true ) && ! in_array( $file, $active, true ) ) {
				unset( $plugins[ $file ] );
			}
		}
		return $plugins;
	}

	/**
	 * Refuses the capability to activate a plugin the site may not activate. It is checked before
	 * WordPress loads the plugin to activate it (plugins.php, bulk activation and the REST API), so
	 * a refused plugin never runs in the site, not even its activation hook.
	 *
	 * @param string[] $caps    Primitive capabilities.
	 * @param string   $cap     Capability checked.
	 * @param int      $user_id User.
	 * @param array    $args    Arguments: the plugin file.
	 * @return string[]
	 */
	public static function map_activate_cap( $caps, $cap, $user_id, $args ) {
		if ( 'activate_plugin' !== $cap || empty( $args[0] ) || ! is_string( $args[0] ) || is_super_admin( $user_id ) || is_network_admin() ) {
			return $caps;
		}
		$allowed = self::allowed_plugins( get_current_blog_id() );
		if ( null !== $allowed && ! in_array( $args[0], $allowed, true ) ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	}

	/**
	 * Second barrier, for activations that do not check the capability: keeps out of the active plugins of a site the plugins it may not activate. What was already
	 * active stays: only new activations are refused.
	 *
	 * @param mixed $value     New list.
	 * @param mixed $old_value Previous list.
	 * @return mixed
	 */
	public static function filter_activation( $value, $old_value ) {
		if ( ! self::restricts() || ! is_array( $value ) ) {
			return $value;
		}
		$allowed = self::allowed_plugins( get_current_blog_id() );
		if ( null === $allowed ) {
			return $value;
		}
		$old_value = is_array( $old_value ) ? $old_value : array();
		$kept      = array();
		foreach ( $value as $file ) {
			if ( in_array( $file, $allowed, true ) || in_array( $file, $old_value, true ) ) {
				$kept[] = $file;
			}
		}
		return $kept;
	}

	/*
	 * Sites list.
	 */

	/**
	 * Adds the columns: ID after the checkbox, the rest after the address.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$result = array();
		foreach ( $columns as $key => $label ) {
			$result[ $key ] = $label;
			if ( 'cb' === $key ) {
				$result['apg_multisite_id'] = __( 'ID', 'apg-multisite-suite' );
			}
			if ( 'blogname' === $key ) {
				$result['apg_multisite_uses']   = __( 'Theme and plugins', 'apg-multisite-suite' );
				$result['apg_multisite_access'] = __( 'Last access', 'apg-multisite-suite' );
			}
		}
		if ( ! isset( $result['apg_multisite_id'] ) ) {
			$result = array( 'apg_multisite_id' => __( 'ID', 'apg-multisite-suite' ) ) + $result;
		}
		return $result;
	}

	/**
	 * Prints a column.
	 *
	 * @param string $column  Column.
	 * @param int    $site_id Site.
	 */
	public static function column( $column, $site_id ) {
		$site_id = (int) $site_id;

		if ( 'apg_multisite_id' === $column ) {
			$icon = has_site_icon( $site_id ) ? get_site_icon_url( 32, '', $site_id ) : '';
			if ( '' !== $icon ) {
				echo '<img class="apg-multisite-site-icon" src="' . esc_url( $icon ) . '" width="16" height="16" alt="" /> ';
			}
			echo esc_html( (string) $site_id );
			return;
		}

		if ( 'apg_multisite_access' === $column ) {
			$time = (int) self::get( $site_id, self::LAST_ACCESS, 0 );
			if ( $time <= 0 ) {
				echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'No access recorded', 'apg-multisite-suite' ) . '</span>';
				return;
			}
			printf(
				'<span title="%1$s">%2$s</span>',
				esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) ),
				/* translators: %s: time passed, as "3 days". */
				esc_html( sprintf( __( '%s ago', 'apg-multisite-suite' ), human_time_diff( $time ) ) )
			);
			return;
		}

		if ( 'apg_multisite_uses' === $column ) {
			$uses = self::uses( $site_id );
			echo esc_html( $uses['theme'] ) . '<br />';
			printf(
				'<a href="%1$s">%2$s</a>',
				esc_url( self::page_url( $site_id ) ),
				/* translators: %d: number of plugins active in the site. */
				esc_html( sprintf( _n( '%d active plugin', '%d active plugins', count( $uses['plugins'] ), 'apg-multisite-suite' ), count( $uses['plugins'] ) ) )
			);
		}
	}

	/**
	 * Marks the sites hidden from search engines.
	 *
	 * @param string[] $states States.
	 * @param WP_Site  $site   Site.
	 * @return string[]
	 */
	public static function site_states( $states, $site ) {
		if ( $site instanceof WP_Site && '0' === (string) $site->public ) {
			$states['apg-multisite-noindex'] = __( 'Hidden from search engines', 'apg-multisite-suite' );
		}
		return $states;
	}

	/**
	 * Theme and active plugins of a site (the ones network-active are counted apart).
	 *
	 * @param int $site_id Site.
	 * @return array Theme name and list of plugin files active in the site.
	 */
	public static function uses( $site_id ) {
		$stylesheet = (string) get_blog_option( $site_id, 'stylesheet', '' );
		$theme      = '' !== $stylesheet ? wp_get_theme( $stylesheet ) : null;
		$plugins    = get_blog_option( $site_id, 'active_plugins', array() );

		return array(
			'theme'   => ( $theme && $theme->exists() ) ? $theme->get( 'Name' ) : $stylesheet,
			'plugins' => is_array( $plugins ) ? array_values( array_filter( $plugins, 'is_string' ) ) : array(),
		);
	}

	/*
	 * Plugins tab of the edition of a site.
	 */

	/**
	 * Address of the tab.
	 *
	 * @param int $site_id Site.
	 * @return string
	 */
	public static function page_url( $site_id ) {
		return add_query_arg(
			array(
				'page' => self::PAGE,
				'id'   => (int) $site_id,
			),
			network_admin_url( 'sites.php' )
		);
	}

	/**
	 * Adds the tab next to Info, Users, Themes and Settings.
	 *
	 * @param array $links Tabs.
	 * @return array
	 */
	public static function nav_link( $links ) {
		$links[ self::PAGE ] = array(
			'label' => __( 'Plugins', 'apg-multisite-suite' ),
			'url'   => 'sites.php?page=' . self::PAGE,
			'cap'   => 'manage_sites',
		);
		return $links;
	}

	/**
	 * Registers the screen of the tab, without its own menu entry.
	 */
	public static function add_page() {
		$hook = add_submenu_page( 'sites.php', __( 'Plugins of the site', 'apg-multisite-suite' ), '', 'manage_sites', self::PAGE, array( __CLASS__, 'render' ) );
		remove_submenu_page( 'sites.php', self::PAGE );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( 'APG_Multisite_Help', 'add_tabs' ) );
			add_action( 'load-' . $hook, array( __CLASS__, 'set_title' ) );
		}
	}

	/**
	 * Title of the hidden tab, as core gives the other «Edit Site» tabs: a submenu taken out of
	 * the menu has no title, and admin-header.php would pass null to strip_tags().
	 */
	public static function set_title() {
		$site = get_site( self::requested_site() );
		/* translators: %s: site title. */
		$GLOBALS['title'] = $site ? sprintf( __( 'Edit Site: %s', 'apg-multisite-suite' ), $site->blogname ) : __( 'Plugins of the site', 'apg-multisite-suite' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core reads the page title from this global, and a hidden submenu leaves it empty.
	}

	/**
	 * Width of the ID column in the sites list, and SelectWoo for the allowed plugins in the tab.
	 *
	 * @param string $hook_suffix Screen.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( 'sites.php' === $hook_suffix ) {
			wp_register_style( 'apg-multisite-sites', false, array(), APG_MULTISITE_VERSION );
			wp_enqueue_style( 'apg-multisite-sites' );
			wp_add_inline_style( 'apg-multisite-sites', '.column-apg_multisite_id{width:5em}.apg-multisite-site-icon{vertical-align:text-bottom}' );
		}
		if ( 'sites_page_' . self::PAGE === $hook_suffix ) {
			APG_Multisite_Settings::enqueue_selectwoo();
		}
	}

	/**
	 * Site of the tab, from the address.
	 *
	 * @return int
	 */
	private static function requested_site() {
		return absint( filter_input( INPUT_GET, 'id', FILTER_SANITIZE_NUMBER_INT ) );
	}

	/**
	 * Prints the tab.
	 */
	public static function render() {
		$site_id = self::requested_site();
		$site    = $site_id ? get_site( $site_id ) : null;
		if ( ! $site || ! current_user_can( 'manage_sites' ) ) {
			wp_die( esc_html__( 'The site does not exist.', 'apg-multisite-suite' ) );
		}

		$installed = get_plugins();
		$network   = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
		$uses      = self::uses( $site_id );
		$mode      = 'list' === self::get( $site_id, self::MODE, 'all' ) ? 'list' : 'all';
		$allowed   = (array) self::get( $site_id, self::ALLOWED, array() );
		$name      = '' !== $site->blogname ? $site->blogname : $site->domain . $site->path;
		$updated   = '1' === filter_input( INPUT_GET, 'updated', FILTER_SANITIZE_NUMBER_INT );
		?>
		<div class="wrap">
			<h1 id="edit-site">
				<?php
				/* translators: %s: name of the site. */
				echo esc_html( sprintf( __( 'Edit Site: %s', 'apg-multisite-suite' ), $name ) );
				?>
			</h1>
			<p class="edit-site-actions"><a href="<?php echo esc_url( get_home_url( $site_id, '/' ) ); ?>"><?php esc_html_e( 'Visit', 'apg-multisite-suite' ); ?></a> | <a href="<?php echo esc_url( get_admin_url( $site_id ) ); ?>"><?php esc_html_e( 'Dashboard', 'apg-multisite-suite' ); ?></a></p>
			<?php
			network_edit_site_nav(
				array(
					'blog_id'  => $site_id,
					'selected' => self::PAGE,
				)
			);

			if ( $updated ) {
				wp_admin_notice(
					__( 'Settings saved.', 'apg-multisite-suite' ),
					array(
						'type'        => 'success',
						'dismissible' => true,
						'id'          => 'message',
					)
				);
			}
			?>

			<h2><?php esc_html_e( 'What the site uses', 'apg-multisite-suite' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Theme', 'apg-multisite-suite' ); ?></th>
					<td>
						<?php echo esc_html( $uses['theme'] ); ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: link to the Themes tab of the site. */
								esc_html__( 'The themes the site may activate are chosen in its %s tab.', 'apg-multisite-suite' ),
								'<a href="' . esc_url( network_admin_url( 'site-themes.php?id=' . $site_id ) ) . '">' . esc_html__( 'Themes', 'apg-multisite-suite' ) . '</a>'
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Plugins active in the site', 'apg-multisite-suite' ); ?></th>
					<td>
						<?php if ( $uses['plugins'] ) : ?>
							<ul>
								<?php foreach ( $uses['plugins'] as $file ) : ?>
									<li><?php echo esc_html( isset( $installed[ $file ] ) ? $installed[ $file ]['Name'] : $file ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php else : ?>
							<p><?php echo esc_html_x( 'None.', 'plugins', 'apg-multisite-suite' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Plugins active in the whole network', 'apg-multisite-suite' ); ?></th>
					<td>
						<?php if ( $network ) : ?>
							<ul>
								<?php foreach ( $network as $file ) : ?>
									<li><?php echo esc_html( isset( $installed[ $file ] ) ? $installed[ $file ]['Name'] : $file ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php else : ?>
							<p><?php echo esc_html_x( 'None.', 'plugins', 'apg-multisite-suite' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Plugins the site may activate', 'apg-multisite-suite' ); ?></h2>
			<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=' . self::SAVE_ACTION ) ); ?>">
				<?php wp_nonce_field( self::SAVE_ACTION . '_' . $site_id ); ?>
				<input type="hidden" name="id" value="<?php echo esc_attr( (string) $site_id ); ?>" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Administrators of the site', 'apg-multisite-suite' ); ?></th>
						<td>
							<fieldset>
								<label><input type="radio" name="apg_multisite_mode" value="all" <?php checked( 'all', $mode ); ?> /> <?php esc_html_e( 'May activate every installed plugin', 'apg-multisite-suite' ); ?></label><br />
								<label><input type="radio" name="apg_multisite_mode" value="list" <?php checked( 'list', $mode ); ?> /> <?php esc_html_e( 'May only activate the plugins below', 'apg-multisite-suite' ); ?></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Super admins always see every plugin. The plugins already active in the site stay active.', 'apg-multisite-suite' ); ?></p>
							<?php if ( ! self::plugins_menu_enabled() ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: link to the network settings. */
										esc_html__( 'The administrators of the sites do not see the Plugins menu now: it is turned on in %s.', 'apg-multisite-suite' ),
										'<a href="' . esc_url( network_admin_url( 'settings.php' ) ) . '">' . esc_html__( 'Network Settings → Menu Settings', 'apg-multisite-suite' ) . '</a>'
									);
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="apg_multisite_allowed"><?php esc_html_e( 'Allowed plugins', 'apg-multisite-suite' ); ?></label></th>
						<td>
							<select id="apg_multisite_allowed" name="apg_multisite_allowed[]" class="apg-multisite-select" multiple="multiple" data-placeholder="<?php esc_attr_e( 'Choose…', 'apg-multisite-suite' ); ?>">
								<?php foreach ( $installed as $file => $data ) : ?>
									<?php
									if ( in_array( $file, $network, true ) || is_network_only_plugin( $file ) ) {
										continue;
									}
									?>
									<option value="<?php echo esc_attr( $file ); ?>" <?php selected( in_array( $file, $allowed, true ) ); ?>><?php echo esc_html( $data['Name'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Only used when the site may only activate the plugins in this list.', 'apg-multisite-suite' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Whether the network shows the Plugins menu to the administrators of the sites.
	 *
	 * @return bool
	 */
	private static function plugins_menu_enabled() {
		$menu = get_site_option( 'menu_items', array() );
		return is_array( $menu ) && ! empty( $menu['plugins'] );
	}

	/**
	 * Saves the tab.
	 */
	public static function save() {
		$site_id = absint( filter_input( INPUT_POST, 'id', FILTER_SANITIZE_NUMBER_INT ) );
		if ( ! $site_id || ! get_site( $site_id ) ) {
			wp_die( esc_html__( 'The site does not exist.', 'apg-multisite-suite' ) );
		}
		check_admin_referer( self::SAVE_ACTION . '_' . $site_id );
		if ( ! current_user_can( 'manage_sites' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this site.', 'apg-multisite-suite' ) );
		}

		$mode      = 'list' === sanitize_key( (string) filter_input( INPUT_POST, 'apg_multisite_mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ? 'list' : 'all';
		$requested = filter_input( INPUT_POST, 'apg_multisite_allowed', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$installed = get_plugins();
		$allowed   = array();
		foreach ( is_array( $requested ) ? $requested : array() as $file ) {
			// Only installed plugins: each value is checked against the list of files, not trusted.
			$file = is_string( $file ) ? $file : '';
			if ( isset( $installed[ $file ] ) ) {
				$allowed[] = $file;
			}
		}

		if ( 'all' === $mode ) {
			self::forget( $site_id, self::MODE );
		} else {
			self::set( $site_id, self::MODE, 'list' );
		}
		if ( $allowed ) {
			self::set( $site_id, self::ALLOWED, array_values( array_unique( $allowed ) ) );
		} else {
			self::forget( $site_id, self::ALLOWED );
		}

		wp_safe_redirect( add_query_arg( 'updated', '1', self::page_url( $site_id ) ) );
		exit;
	}
}
