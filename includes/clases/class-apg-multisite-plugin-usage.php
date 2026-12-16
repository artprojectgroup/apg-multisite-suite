<?php
/**
 * Where each plugin and theme is active in the network.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Where each plugin and theme is active in the network.
 *
 * Adds the «Active in» column to Plugins and Themes of the network administration and the
 * «Unused» view to Plugins. The map of what each site uses is read from the options table of
 * every site with a few direct queries (never one switch_to_blog() per site) and kept in a
 * network transient that is dropped whenever a site activates or deactivates a plugin, switches
 * its theme, or a site is created or deleted.
 */
final class APG_Multisite_Plugin_Usage {

	/**
	 * Network transient with the map of what each site uses.
	 */
	const CACHE = 'apg_multisite_plugin_usage';

	/**
	 * Column slug, in both lists.
	 */
	const COLUMN = 'apg_multisite_active_in';

	/**
	 * Slug of the «Unused» view of the Plugins screen of the network (plugin_status).
	 */
	const VIEW = 'apg_unused';

	/**
	 * Tables read in a single query.
	 */
	const CHUNK = 100;

	/**
	 * Sites listed in the column before the rest is only counted.
	 */
	const SHOWN = 20;

	/**
	 * Map of this request: 'plugins' => file => int[], 'themes' => stylesheet => array( 'own' => int[],
	 * 'parent' => int[] ).
	 *
	 * @var array|null
	 */
	private static $map = null;

	/**
	 * Registers the hooks.
	 */
	public static function register() {
		if ( ! is_multisite() ) {
			return;
		}

		// What invalidates the map: any change of the active plugins or the theme of any site, and
		// sites coming and going. Network activations do not change it (they are read live).
		add_action( 'update_option_active_plugins', array( __CLASS__, 'flush' ) );
		add_action( 'add_option_active_plugins', array( __CLASS__, 'flush' ) );
		add_action( 'switch_theme', array( __CLASS__, 'flush' ) );
		add_action( 'update_option_stylesheet', array( __CLASS__, 'flush' ) );
		add_action( 'update_option_template', array( __CLASS__, 'flush' ) );
		add_action( 'wp_initialize_site', array( __CLASS__, 'flush' ), 1000 );
		add_action( 'wp_uninitialize_site', array( __CLASS__, 'flush' ), 1000 );
		add_action( 'make_delete_blog', array( __CLASS__, 'flush' ) );
		add_action( 'make_undelete_blog', array( __CLASS__, 'flush' ) );

		if ( ! is_network_admin() ) {
			return;
		}

		add_filter( 'manage_plugins-network_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_plugins_custom_column', array( __CLASS__, 'plugin_column' ), 10, 2 );
		add_filter( 'manage_themes-network_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_themes_custom_column', array( __CLASS__, 'theme_column' ), 10, 2 );

		// The «Unused» view: a status of the list of WordPress (plugin_status), so its links,
		// pagination, search and bulk actions keep working as in the other views.
		add_filter( 'plugins_list', array( __CLASS__, 'add_view' ) );
		add_filter( 'plugins_list_status_text', array( __CLASS__, 'view_label' ), 10, 3 );
		add_filter( 'views_plugins-network', array( __CLASS__, 'view_label_fallback' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Drops the map: it is built again the next time it is needed.
	 */
	public static function flush() {
		self::$map = null;
		delete_site_transient( self::CACHE );
	}

	/*
	 * Public API.
	 */

	/**
	 * Sites where a plugin is active. A plugin active in the whole network is active in every site.
	 *
	 * @param string $file Plugin file, relative to the plugins folder (akismet/akismet.php).
	 * @return int[]
	 */
	public static function sites_with_plugin( $file ) {
		$file = (string) $file;
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active_for_network( $file ) ) {
			return APG_Multisite_Network::instance()->get_site_ids();
		}
		$map = self::map();
		return isset( $map['plugins'][ $file ] ) ? $map['plugins'][ $file ] : array();
	}

	/**
	 * Sites that use a theme, as their theme or as the parent of their theme.
	 *
	 * @param string $stylesheet Folder of the theme.
	 * @return int[]
	 */
	public static function sites_with_theme( $stylesheet ) {
		$uses = self::theme_uses( $stylesheet );
		$ids  = array_values( array_unique( array_merge( $uses['own'], $uses['parent'] ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Whether a plugin is active nowhere: neither in the network nor in any site.
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	public static function is_unused( $file ) {
		return ! self::sites_with_plugin( $file );
	}

	/**
	 * Sites that use a theme, apart: as their own theme and only as a parent theme.
	 *
	 * @param string $stylesheet Folder of the theme.
	 * @return array 'own' => int[], 'parent' => int[] (the parent ones are not in 'own').
	 */
	private static function theme_uses( $stylesheet ) {
		$map = self::map();
		$use = isset( $map['themes'][ (string) $stylesheet ] ) ? $map['themes'][ (string) $stylesheet ] : array();
		$own = isset( $use['own'] ) ? $use['own'] : array();
		return array(
			'own'    => $own,
			'parent' => isset( $use['parent'] ) ? array_values( array_diff( $use['parent'], $own ) ) : array(),
		);
	}

	/*
	 * The map.
	 */

	/**
	 * What every site uses, from the cache or read again.
	 *
	 * @return array See $map.
	 */
	private static function map() {
		if ( null !== self::$map ) {
			return self::$map;
		}

		$cached = get_site_transient( self::CACHE );
		if ( is_array( $cached ) && isset( $cached['plugins'], $cached['themes'] ) ) {
			self::$map = $cached;
			return self::$map;
		}

		self::$map = self::build();
		// A change made straight in the database is not seen: half a day at most.
		set_site_transient( self::CACHE, self::$map, 12 * HOUR_IN_SECONDS );
		return self::$map;
	}

	/**
	 * Reads the active plugins, the theme and the parent theme of every site of the network.
	 *
	 * @return array See $map.
	 */
	private static function build() {
		$map = array(
			'plugins' => array(),
			'themes'  => array(),
		);

		foreach ( array_chunk( APG_Multisite_Network::instance()->get_site_ids(), self::CHUNK ) as $chunk ) {
			foreach ( self::read_chunk( $chunk ) as $row ) {
				$site_id = (int) $row->blog_id;
				switch ( $row->option_name ) {
					case 'active_plugins':
						$plugins = maybe_unserialize( $row->option_value );
						foreach ( is_array( $plugins ) ? $plugins : array() as $file ) {
							if ( is_string( $file ) && '' !== $file ) {
								$map['plugins'][ $file ][] = $site_id;
							}
						}
						break;
					case 'stylesheet':
						$map['themes'][ (string) $row->option_value ]['own'][] = $site_id;
						break;
					case 'template':
						$map['themes'][ (string) $row->option_value ]['parent'][] = $site_id;
						break;
				}
			}
		}

		foreach ( $map['plugins'] as $file => $ids ) {
			$map['plugins'][ $file ] = array_values( array_unique( $ids ) );
		}

		return $map;
	}

	/**
	 * Rows of the three options of a group of sites: one query for the whole group, and one per
	 * site only when the group fails (a site whose tables are missing).
	 *
	 * @param int[] $site_ids Sites.
	 * @return object[] Rows with blog_id, option_name and option_value.
	 */
	private static function read_chunk( array $site_ids ) {
		global $wpdb;

		$args = array();
		foreach ( $site_ids as $site_id ) {
			$args[] = (int) $site_id;
			$args[] = $wpdb->get_blog_prefix( $site_id ) . 'options';
		}

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Options of every site in one query; cached in a network transient by map().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				implode(
					' UNION ALL ',
					array_fill( 0, count( $site_ids ), "(SELECT %d AS blog_id, option_name, option_value FROM %i WHERE option_name IN ('active_plugins', 'stylesheet', 'template'))" )
				),
				$args
			)
		);
		$failed = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );

		if ( ! $failed || 1 === count( $site_ids ) ) {
			return is_array( $rows ) ? $rows : array();
		}

		$rows = array();
		foreach ( $site_ids as $site_id ) {
			$rows = array_merge( $rows, self::read_chunk( array( (int) $site_id ) ) );
		}
		return $rows;
	}

	/*
	 * Columns.
	 */

	/**
	 * Adds the «Active in» column after the description.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$columns[ self::COLUMN ] = __( 'Active in', 'apg-multisite-suite' );
		return $columns;
	}

	/**
	 * Prints the column of a plugin.
	 *
	 * @param string $column Column.
	 * @param string $file   Plugin file.
	 */
	public static function plugin_column( $column, $file ) {
		if ( self::COLUMN !== $column ) {
			return;
		}

		global $status;
		if ( 'mustuse' === $status || is_plugin_active_for_network( $file ) ) {
			echo esc_html__( 'The whole network', 'apg-multisite-suite' );
			return;
		}
		if ( 'dropins' === $status ) {
			echo '&#8212;';
			return;
		}

		self::print_sites( self::sites_with_plugin( $file ), array(), 'plugins' );
	}

	/**
	 * Prints the column of a theme.
	 *
	 * @param string $column     Column.
	 * @param string $stylesheet Theme folder.
	 */
	public static function theme_column( $column, $stylesheet ) {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$uses = self::theme_uses( $stylesheet );
		self::print_sites( $uses['own'], $uses['parent'], 'themes' );
	}

	/**
	 * Prints «Unused», the sites with links when there are a few, or their number with the list
	 * folded when there are many.
	 *
	 * @param int[]  $own    Sites that use it.
	 * @param int[]  $parent Sites that use it as the parent of their theme.
	 * @param string $type   plugins|themes: which tab of the site the links open.
	 */
	private static function print_sites( array $own, array $parent, $type ) {
		$total = count( $own ) + count( $parent );
		if ( 0 === $total ) {
			echo esc_html__( 'Unused', 'apg-multisite-suite' );
			return;
		}

		$items = array();
		foreach ( array_slice( $own, 0, self::SHOWN ) as $site_id ) {
			$items[] = self::site_link( $site_id, $type, false );
		}
		foreach ( array_slice( $parent, 0, max( 0, self::SHOWN - count( $items ) ) ) as $site_id ) {
			$items[] = self::site_link( $site_id, $type, true );
		}
		$more = $total - count( $items );

		/* translators: %s: number of sites. */
		$count = sprintf( _n( '%s site', '%s sites', $total, 'apg-multisite-suite' ), number_format_i18n( $total ) );

		if ( $total <= 3 ) {
			echo wp_kses_post( implode( '<br />', $items ) );
			return;
		}

		echo '<details><summary>' . esc_html( $count ) . '</summary><ul>';
		foreach ( $items as $item ) {
			echo '<li>' . wp_kses_post( $item ) . '</li>';
		}
		if ( $more > 0 ) {
			/* translators: %s: number of sites not listed. */
			echo '<li>' . esc_html( sprintf( _n( 'and %s more', 'and %s more', $more, 'apg-multisite-suite' ), number_format_i18n( $more ) ) ) . '</li>';
		}
		echo '</ul></details>';
	}

	/**
	 * Link to a site: its Plugins or Themes tab in Sites → Edit. The address names it, which needs
	 * no switch to the site (the name would).
	 *
	 * @param int    $site_id Site.
	 * @param string $type    plugins|themes.
	 * @param bool   $parent  Whether the site only uses it as a parent theme.
	 * @return string HTML.
	 */
	private static function site_link( $site_id, $type, $parent ) {
		$site    = get_site( $site_id );
		$address = $site ? untrailingslashit( $site->domain . $site->path ) : '#' . (int) $site_id;
		$url     = 'themes' === $type
			? network_admin_url( 'site-themes.php?id=' . (int) $site_id )
			: APG_Multisite_Sites::page_url( $site_id );
		$html    = '<a href="' . esc_url( $url ) . '">' . esc_html( $address ) . '</a>';
		if ( $parent ) {
			$html .= ' <span class="description">' . esc_html__( '(parent theme)', 'apg-multisite-suite' ) . '</span>';
		}
		return $html;
	}

	/**
	 * Width of the column and the look of its folded list.
	 *
	 * @param string $hook_suffix Screen.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( 'plugins.php' !== $hook_suffix && 'themes.php' !== $hook_suffix ) {
			return;
		}
		wp_register_style( 'apg-multisite-plugin-usage', false, array(), APG_MULTISITE_VERSION );
		wp_enqueue_style( 'apg-multisite-plugin-usage' );
		wp_add_inline_style( 'apg-multisite-plugin-usage', '.column-' . self::COLUMN . '{width:14em}.column-' . self::COLUMN . ' summary{cursor:pointer}.column-' . self::COLUMN . ' ul{margin:.5em 0 0}' );
	}

	/*
	 * The «Unused» view.
	 */

	/**
	 * Adds the plugins active nowhere as a status of the list.
	 *
	 * @param array $plugins Lists of plugins by status.
	 * @return array
	 */
	public static function add_view( $plugins ) {
		if ( ! is_array( $plugins ) || ! isset( $plugins['all'] ) || ! is_network_admin() ) {
			return $plugins;
		}
		$unused = array();
		foreach ( $plugins['all'] as $file => $data ) {
			if ( self::is_unused( $file ) ) {
				$unused[ $file ] = $data;
			}
		}
		if ( $unused ) {
			$plugins[ self::VIEW ] = $unused;
		}
		return $plugins;
	}

	/**
	 * Name of the view (WordPress 7.0 and later).
	 *
	 * @param string $text  Text.
	 * @param int    $count Plugins in the view.
	 * @param string $type  Status.
	 * @return string
	 */
	public static function view_label( $text, $count, $type ) {
		unset( $count );
		return self::VIEW === $type ? __( 'Unused', 'apg-multisite-suite' ) : $text;
	}

	/**
	 * Name of the view before WordPress 7.0, which prints the slug of an unknown status.
	 *
	 * @param array $views Links of the views.
	 * @return array
	 */
	public static function view_label_fallback( $views ) {
		if ( isset( $views[ self::VIEW ] ) && is_string( $views[ self::VIEW ] ) ) {
			$views[ self::VIEW ] = str_replace( '>' . self::VIEW . ' <span', '>' . esc_html__( 'Unused', 'apg-multisite-suite' ) . ' <span', $views[ self::VIEW ] );
		}
		return $views;
	}
}
