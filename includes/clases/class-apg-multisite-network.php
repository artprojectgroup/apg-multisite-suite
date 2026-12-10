<?php
/**
 * Network sites and their relationships.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides information about the network sites and which of them are linked, module by module.
 */
final class APG_Multisite_Network {

	/**
	 * Network option that stores every relationship map, keyed by module.
	 */
	const OPTION = 'apg_multisite_relationships';

	/**
	 * Network sites, loaded on first use.
	 *
	 * @var WP_Site[]|null
	 */
	private $sites = null;

	/**
	 * Relationship maps: module => 'site_{id}' => linked site IDs.
	 *
	 * @var array
	 */
	private $maps = array();

	/**
	 * Returns the singleton.
	 *
	 * @return APG_Multisite_Network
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
		$this->initialize();
	}

	/**
	 * Reloads sites and relationships.
	 */
	public function initialize() {
		$this->sites = null;
		$maps        = get_site_option( self::OPTION, array() );
		$this->maps  = is_array( $maps ) ? $maps : array();
	}

	/**
	 * Returns every site of the network.
	 *
	 * By default get_sites() stops at 100 sites, which hid the rest of a large network from the
	 * settings and wiped their relationships on save; the query is unbounded and only runs when
	 * something needs the list.
	 *
	 * @return WP_Site[]
	 */
	public function get_sites() {
		if ( null === $this->sites ) {
			$this->sites = get_sites(
				array(
					'network_id' => get_current_network_id(),
					'number'     => 0,
					'deleted'    => 0,
				)
			);
		}
		return $this->sites;
	}

	/**
	 * Returns the IDs of every site of the network.
	 *
	 * @return int[]
	 */
	public function get_site_ids() {
		return array_map( 'intval', wp_list_pluck( $this->get_sites(), 'blog_id' ) );
	}

	/**
	 * Whether a site exists on this network and is not flagged as deleted.
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	public function site_exists( $site_id ) {
		return in_array( (int) $site_id, $this->get_site_ids(), true );
	}

	/**
	 * The one label of a site in the whole interface: "Name (domain/path)". The address tells
	 * apart two sites with the same name; the ID goes in front only where it is needed too
	 * (lists that also show deleted sites, logs). A site that is not on the network is "#ID".
	 *
	 * Called on the instance: APG_Multisite_Network::instance()->get_site_label( $site_id ).
	 *
	 * @param int  $site_id Site ID.
	 * @param bool $with_id Whether to put "#ID" in front.
	 * @return string
	 */
	public function get_site_label( $site_id, $with_id = false ) {
		foreach ( $this->get_sites() as $site ) {
			if ( (int) $site->blog_id === (int) $site_id ) {
				$address = untrailingslashit( $site->domain . $site->path );
				$name    = trim( wp_strip_all_tags( (string) $site->blogname ) );
				$label   = '' === $name ? $address : sprintf(
					/* translators: 1: site name, 2: site address (domain and path). */
					__( '%1$s (%2$s)', 'apg-multisite-suite' ),
					$name,
					$address
				);
				return $with_id ? '#' . (int) $site_id . ' ' . $label : $label;
			}
		}
		return '#' . (int) $site_id;
	}

	/**
	 * Returns the IDs of the sites linked with the given site in a module.
	 *
	 * @param string $module  Module slug.
	 * @param int    $site_id Site ID.
	 * @return int[]
	 */
	public function get_linked( $module, $site_id ) {
		$key = 'site_' . (int) $site_id;
		if ( ! isset( $this->maps[ $module ][ $key ] ) ) {
			return array();
		}
		return array_values( array_intersect( array_map( 'intval', (array) $this->maps[ $module ][ $key ] ), $this->get_site_ids() ) );
	}

	/**
	 * Whether two sites are linked in a module.
	 *
	 * @param string $module Module slug.
	 * @param int    $site1  Site ID.
	 * @param int    $site2  Site ID.
	 * @return bool
	 */
	public function is_paired( $module, $site1, $site2 ) {
		return in_array( (int) $site2, $this->get_linked( $module, $site1 ), true );
	}

	/**
	 * Returns the relationship map of a module.
	 *
	 * @param string $module Module slug.
	 * @return array 'site_{id}' => linked site IDs.
	 */
	public function get_map( $module ) {
		return isset( $this->maps[ $module ] ) && is_array( $this->maps[ $module ] ) ? $this->maps[ $module ] : array();
	}

	/**
	 * Stores the relationship map of a module.
	 *
	 * @param string $module Module slug.
	 * @param array  $map    'site_{id}' => linked site IDs.
	 */
	public function save_map( $module, array $map ) {
		$this->maps[ $module ] = $map;
		update_site_option( self::OPTION, $this->maps );
	}

	/**
	 * Builds the symmetric relationship map from pairs of sites, accepting only existing sites
	 * and never linking a site with itself.
	 *
	 * @param array $submitted Site ID => site IDs linked with it.
	 * @return array 'site_{id}' => linked site IDs.
	 */
	public function build_map( array $submitted ) {
		$site_ids = $this->get_site_ids();
		$links    = array_fill_keys( $site_ids, array() );

		foreach ( $submitted as $site_a => $targets ) {
			$site_a = (int) $site_a;
			if ( ! isset( $links[ $site_a ] ) ) {
				continue;
			}
			foreach ( (array) $targets as $site_b ) {
				$site_b = (int) $site_b;
				if ( $site_a === $site_b || ! isset( $links[ $site_b ] ) ) {
					continue;
				}
				$links[ $site_a ][] = $site_b;
				$links[ $site_b ][] = $site_a;
			}
		}

		$map = array();
		foreach ( $links as $site_id => $linked ) {
			$linked = array_values( array_unique( $linked ) );
			sort( $linked );
			$map[ 'site_' . $site_id ] = $linked;
		}

		return $map;
	}

	/**
	 * Links every site with every other site in a module.
	 *
	 * @param string $module Module slug.
	 */
	public function link_all( $module ) {
		$sites = $this->get_site_ids();
		$map   = array();

		foreach ( $sites as $site ) {
			$map[ 'site_' . $site ] = array_values( array_diff( $sites, array( $site ) ) );
		}

		$this->save_map( $module, $map );
	}

	/**
	 * Adds a new site to every relationship the source site has, in every module.
	 *
	 * @param int $source_id Site whose relationships are copied.
	 * @param int $new_id    New site.
	 */
	public function copy_relationships( $source_id, $new_id ) {
		$this->sites = null;

		foreach ( array_keys( $this->maps ) as $module ) {
			$submitted = array();
			foreach ( $this->get_map( $module ) as $key => $linked ) {
				$submitted[ (int) substr( $key, 5 ) ] = (array) $linked;
			}
			$partners             = $this->get_linked( $module, $source_id );
			$partners[]           = (int) $source_id;
			$submitted[ $new_id ] = $partners;

			$this->save_map( $module, $this->build_map( $submitted ) );
		}
	}

	/**
	 * Removes a deleted site from every relationship map.
	 *
	 * @param int $site_id Site ID.
	 */
	public function forget_site( $site_id ) {
		$key = 'site_' . (int) $site_id;
		foreach ( $this->maps as $module => $map ) {
			if ( ! is_array( $map ) ) {
				continue;
			}
			unset( $map[ $key ] );
			foreach ( $map as $site => $linked ) {
				$map[ $site ] = array_values( array_diff( array_map( 'intval', (array) $linked ), array( (int) $site_id ) ) );
			}
			$this->maps[ $module ] = $map;
		}
		update_site_option( self::OPTION, $this->maps );
	}

	/**
	 * Whether a plugin is active on a site, network activation included.
	 *
	 * @param string $plugin  Plugin basename.
	 * @param int    $site_id Site ID.
	 * @return bool
	 */
	public function is_plugin_active_on( $plugin, $site_id ) {
		$network = get_site_option( 'active_sitewide_plugins', array() );
		if ( is_array( $network ) && isset( $network[ $plugin ] ) ) {
			return true;
		}

		$active = get_blog_option( (int) $site_id, 'active_plugins', array() );

		return is_array( $active ) && in_array( $plugin, $active, true );
	}

	/**
	 * Returns the IDs of the sites where WooCommerce is active.
	 *
	 * @return int[]
	 */
	public function get_woocommerce_sites() {
		static $sites = null;

		if ( null === $sites ) {
			$sites = array();
			foreach ( $this->get_site_ids() as $site_id ) {
				if ( $this->is_plugin_active_on( 'woocommerce/woocommerce.php', $site_id ) ) {
					$sites[] = $site_id;
				}
			}
		}

		return $sites;
	}

	/**
	 * Returns the sites where the current user can create posts of a type, as site ID => label.
	 *
	 * @param string $post_type Post type.
	 * @param int[]  $site_ids  Sites to check. Default: every site of the network.
	 * @return array
	 */
	public function get_sites_user_can_write( $post_type, array $site_ids = array() ) {
		$site_ids = $site_ids ? $site_ids : $this->get_site_ids();
		$result   = array();

		foreach ( $site_ids as $site_id ) {
			if ( self::user_can_create( $post_type, $site_id ) ) {
				$result[ (int) $site_id ] = $this->get_site_label( $site_id );
			}
		}

		return $result;
	}

	/**
	 * Whether the current user can create posts of a type on a site.
	 *
	 * The capability comes from the post type object registered in this request, which is the
	 * one the source site uses; the role that holds it is the user's role on the target site.
	 *
	 * @param string $post_type Post type.
	 * @param int    $site_id   Site ID.
	 * @return bool
	 */
	public static function user_can_create( $post_type, $site_id ) {
		/**
		 * Filters whether content of a type can be created on a site at all, whoever the user is.
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $allowed   Whether the site accepts the content type. Default true.
		 * @param string $post_type Post type.
		 * @param int    $site_id   Site ID.
		 */
		if ( ! apply_filters( 'apg_multisite_site_accepts', true, $post_type, (int) $site_id ) ) {
			return false;
		}

		$object = get_post_type_object( $post_type );
		$cap    = $object ? $object->cap->create_posts : 'edit_posts';

		if ( is_super_admin() ) {
			return true;
		}

		if ( ! is_user_member_of_blog( get_current_user_id(), (int) $site_id ) ) {
			return false;
		}

		$switched = get_current_blog_id() !== (int) $site_id;
		if ( $switched ) {
			switch_to_blog( (int) $site_id );
		}

		$can = current_user_can( $cap );

		if ( $switched ) {
			restore_current_blog();
		}

		return $can;
	}
}
