<?php
/**
 * Compatibility with page caches: purges across sites.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Purges the cached pages of other sites when something of this site changes them: a translation
 * published, linked or unlinked changes the hreflang links and the language switcher of every
 * page of its group, on every site.
 *
 * A page cache can only be purged well on its own site: it may be active only there, it computes
 * the addresses with the permalinks of that site, and some (LiteSpeed) purge through the headers
 * of the response. So the purges of other sites are queued during the request and, at its end,
 * scheduled on each site as a single cron event, whose request is started at once. Only what is
 * safe from anywhere runs immediately: the object cache of the posts and the files of the page
 * cache of WPOptimizing, which are found by address.
 *
 * Other modules call purge_post(), purge_group() or purge_site() after changing content of
 * another site (prices, stock, a merge of a staging site, copied settings).
 */
final class APG_Multisite_Cache {

	/**
	 * Cron hook that runs the purges of a site on that site.
	 */
	const CRON_HOOK = 'apg_multisite_cache_purge';

	/**
	 * Most items of one kind purged one by one; past it, the whole site is purged.
	 */
	const MAX_ITEMS = 200;

	/**
	 * Purges waiting for the end of the request: site ID => array( post => IDs, term => IDs,
	 * url => URLs, site => bool ).
	 *
	 * @var array
	 */
	private static $queue = array();

	/**
	 * Registers the hooks.
	 */
	public static function boot() {
		add_action( 'apg_multisite_translation_url_changed', array( __CLASS__, 'on_url_changed' ), 20, 3 );
		add_action( 'apg_multisite_translation_linked', array( __CLASS__, 'on_linked' ), 20, 5 );
		add_action( 'apg_multisite_translation_unlinked', array( __CLASS__, 'on_unlinked' ), 20, 4 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled' ) );

		// A product of another store written from this request (synchronised fields, shared stock,
		// variations): its pages are cached in that store. Writes in the current store are left
		// to the cache plugin, which already watches them.
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_written' ), 20 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_product_written' ), 20 );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'on_product_written' ), 20 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_product_written' ), 20 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_product_written' ), 20 );
	}

	/**
	 * The URL of a linked object changed (published, unpublished, moved): every page of its group
	 * links to it.
	 *
	 * @param int    $blog_id     Site of the object.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 */
	public static function on_url_changed( $blog_id, $object_type, $object_id ) {
		self::purge_group( $blog_id, $object_type, $object_id );
	}

	/**
	 * Two objects were linked: the pages of the whole group gain links.
	 *
	 * @param int    $blog_a      Site of the first object.
	 * @param string $object_type post|term.
	 * @param int    $id_a        First object.
	 * @param int    $blog_b      Site of the second object.
	 * @param int    $id_b        Second object.
	 */
	public static function on_linked( $blog_a, $object_type, $id_a, $blog_b, $id_b ) {
		unset( $blog_b, $id_b );
		self::purge_group( $blog_a, $object_type, $id_a );
	}

	/**
	 * An object left its group: the pages of the group it had lose their links to it.
	 *
	 * @param int      $blog_id     Site of the object.
	 * @param string   $object_type post|term.
	 * @param int      $object_id   Object.
	 * @param object[] $former      Members the group had: site ID => row.
	 */
	public static function on_unlinked( $blog_id, $object_type, $object_id, $former ) {
		unset( $blog_id, $object_id );
		foreach ( (array) $former as $site_id => $row ) {
			self::queue( (int) $site_id, $object_type, (int) $row->object_id, isset( $row->url ) ? (string) $row->url : '' );
		}
	}

	/**
	 * Purges the cached pages of every member of the group of an object, the object included.
	 *
	 * @param int    $blog_id     Site of the object.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 */
	public static function purge_group( $blog_id, $object_type, $object_id ) {
		$group = APG_Multisite_Translations::get_translations( (int) $blog_id, $object_type, (int) $object_id );
		if ( ! $group ) {
			self::queue( (int) $blog_id, $object_type, (int) $object_id );
			return;
		}
		foreach ( $group as $site_id => $row ) {
			self::queue( (int) $site_id, $object_type, (int) $row->object_id, (string) $row->url );
		}
	}

	/**
	 * Purges a product written in another store than the one of the request.
	 *
	 * @param int|WC_Product $product Product or variation, or its ID.
	 */
	public static function on_product_written( $product ) {
		if ( ! ( is_multisite() && ms_is_switched() ) ) {
			return;
		}
		$product = $product instanceof WC_Product ? $product : ( function_exists( 'wc_get_product' ) ? wc_get_product( (int) $product ) : null );
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		self::purge_post( get_current_blog_id(), (int) $id );
	}

	/**
	 * Purges the cached pages of a post of a site (a product whose price or stock changed, a page
	 * a merge rewrote). With $group, those of its translations too.
	 *
	 * @param int  $blog_id Site of the post.
	 * @param int  $post_id Post ID.
	 * @param bool $group   Whether to purge its translations too.
	 */
	public static function purge_post( $blog_id, $post_id, $group = false ) {
		if ( $group ) {
			self::purge_group( $blog_id, 'post', $post_id );
		} else {
			self::queue( (int) $blog_id, 'post', (int) $post_id );
		}
	}

	/**
	 * Purges the cached pages of a term archive of a site.
	 *
	 * @param int $blog_id Site of the term.
	 * @param int $term_id Term ID.
	 */
	public static function purge_term( $blog_id, $term_id ) {
		self::queue( (int) $blog_id, 'term', (int) $term_id );
	}

	/**
	 * Purges every cached page of a site (settings copied to it, a staging site merged into it),
	 * with the caches that can purge one site of a network without the others.
	 *
	 * @param int $blog_id Site ID.
	 */
	public static function purge_site( $blog_id ) {
		self::queue( (int) $blog_id, 'site', 0 );
	}

	/**
	 * Adds a purge to the queue of the request.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term|site.
	 * @param int    $object_id   Object ID.
	 * @param string $url         Stored public URL of the object, if known.
	 */
	private static function queue( $blog_id, $object_type, $object_id, $url = '' ) {
		if ( ! $blog_id || ( is_multisite() && ! get_site( $blog_id ) ) || ! in_array( $object_type, array( 'post', 'term', 'site' ), true ) ) {
			return;
		}
		if ( ! self::$queue ) {
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		}
		if ( ! isset( self::$queue[ $blog_id ] ) ) {
			self::$queue[ $blog_id ] = array(
				'post' => array(),
				'term' => array(),
				'url'  => array(),
				'site' => false,
			);
		}

		$item = &self::$queue[ $blog_id ];
		if ( 'site' === $object_type ) {
			$item['site'] = true;
			return;
		}
		if ( $object_id ) {
			$item[ $object_type ][ $object_id ] = $object_id;
		}
		if ( '' !== $url ) {
			$item['url'][ $url ] = $url;
		}
		// A long list costs more than a purge of the whole site.
		if ( count( $item['post'] ) + count( $item['term'] ) > self::MAX_ITEMS ) {
			$item['site'] = true;
		}
	}

	/**
	 * Runs the queue at the end of the request: the purges of this site here, those of other sites
	 * scheduled there.
	 */
	public static function flush() {
		$queue       = self::$queue;
		self::$queue = array();

		foreach ( $queue as $blog_id => $item ) {
			$item = array(
				'post' => array_values( array_map( 'intval', $item['post'] ) ),
				'term' => array_values( array_map( 'intval', $item['term'] ) ),
				'url'  => array_values( array_map( 'strval', $item['url'] ) ),
				'site' => (bool) $item['site'],
			);

			if ( get_current_blog_id() === (int) $blog_id && ! ( is_multisite() && ms_is_switched() ) ) {
				self::run( $item );
				continue;
			}

			switch_to_blog( (int) $blog_id );
			// What is right from any site: the object cache, and the files of WPOptimizing.
			foreach ( $item['post'] as $post_id ) {
				clean_post_cache( $post_id );
			}
			foreach ( $item['term'] as $term_id ) {
				clean_term_cache( $term_id );
			}
			if ( function_exists( 'wpoptimizing_page_cache_clear_url' ) ) {
				foreach ( $item['url'] as $url ) {
					wpoptimizing_page_cache_clear_url( $url );
				}
			}
			// The rest, on the site itself.
			if ( ! wp_next_scheduled( self::CRON_HOOK, array( $item ) ) ) {
				wp_schedule_single_event( time(), self::CRON_HOOK, array( $item ) );
			}
			$cron_url = site_url( 'wp-cron.php' );
			restore_current_blog();

			self::spawn( $cron_url );
		}
	}

	/**
	 * Starts the cron of another site without waiting, as spawn_cron() does for its own site.
	 *
	 * @param string $url Address of wp-cron.php of the site.
	 */
	private static function spawn( $url ) {
		// A server cron runs it soon anyway, and some hosts block requests to themselves.
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return;
		}
		wp_remote_post(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
	}

	/**
	 * Cron: the purges scheduled for this site.
	 *
	 * @param array $item Purges: post, term, url, site.
	 */
	public static function run_scheduled( $item ) {
		if ( is_array( $item ) ) {
			self::run(
				array(
					'post' => isset( $item['post'] ) ? array_map( 'intval', (array) $item['post'] ) : array(),
					'term' => isset( $item['term'] ) ? array_map( 'intval', (array) $item['term'] ) : array(),
					'url'  => isset( $item['url'] ) ? array_map( 'strval', (array) $item['url'] ) : array(),
					'site' => ! empty( $item['site'] ),
				)
			);
		}
	}

	/**
	 * Purges on the current site, with the API of every page cache present.
	 *
	 * @param array $item Purges: post, term, url, site.
	 */
	private static function run( array $item ) {
		if ( $item['site'] ) {
			self::purge_whole_site();
			// Some caches purge only addresses: the home page, at least.
			$item['url'][] = home_url( '/' );
		}

		$urls = $item['url'];
		foreach ( $item['post'] as $post_id ) {
			if ( ! get_post( $post_id ) ) {
				continue;
			}
			clean_post_cache( $post_id );
			self::purge_post_now( $post_id );
			$url = get_permalink( $post_id );
			if ( $url ) {
				$urls[] = (string) $url;
			}
		}
		foreach ( $item['term'] as $term_id ) {
			clean_term_cache( $term_id );
			$url = get_term_link( $term_id );
			if ( ! is_wp_error( $url ) ) {
				$urls[] = (string) $url;
			}
		}

		foreach ( array_unique( array_filter( $urls ) ) as $url ) {
			self::purge_url_now( $url );
		}

		/**
		 * Fires after the cached pages of the current site have been purged for a change made on
		 * another site, so a cache without a known integration can purge them too.
		 *
		 * @since 2.2.0
		 *
		 * @param array $item Purged: post (IDs), term (IDs), url (addresses) and site (bool).
		 */
		do_action( 'apg_multisite_cache_purged', $item );
	}

	/**
	 * Purges a post with the caches that purge by post: they know its pages (archives, feeds).
	 *
	 * @param int $post_id Post ID.
	 */
	private static function purge_post_now( $post_id ) {
		do_action( 'litespeed_purge_post', $post_id );
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $post_id );
		}
		if ( function_exists( 'wpsc_delete_post_cache' ) ) {
			wpsc_delete_post_cache( $post_id );
		}
		if ( has_action( 'wpfc_clear_post_cache_by_id' ) ) {
			do_action( 'wpfc_clear_post_cache_by_id', false, $post_id );
		}
		// Breeze.
		if ( has_action( 'purge_post_cache' ) ) {
			do_action( 'purge_post_cache', $post_id );
		}
		// Cloudflare (official plugin): purges only with its page cache or APO on.
		$cloudflare = isset( $GLOBALS['cloudflareHooks'] ) ? $GLOBALS['cloudflareHooks'] : null;
		if ( is_object( $cloudflare ) && method_exists( $cloudflare, 'purgeCacheByRelevantURLs' ) ) {
			$cloudflare->purgeCacheByRelevantURLs( array( $post_id ) );
		}
		if ( function_exists( 'wpoptimizing_page_cache_purge_post' ) ) {
			wpoptimizing_page_cache_purge_post( $post_id );
		}
	}

	/**
	 * Purges one address with the caches that purge by address.
	 *
	 * @param string $url Address.
	 */
	private static function purge_url_now( $url ) {
		do_action( 'litespeed_purge_url', $url );
		if ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( array( $url ) );
		}
		if ( function_exists( 'w3tc_flush_url' ) ) {
			w3tc_flush_url( $url );
		}
		if ( function_exists( 'wpsc_delete_url_cache' ) ) {
			wpsc_delete_url_cache( $url );
		}
		if ( has_action( 'wpfc_clear_cache_by_url' ) ) {
			do_action( 'wpfc_clear_cache_by_url', $url );
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( $url );
		}
		global $nginx_purger;
		if ( is_object( $nginx_purger ) && method_exists( $nginx_purger, 'purge_url' ) ) {
			$nginx_purger->purge_url( $url );
		}
		if ( function_exists( 'wpoptimizing_page_cache_clear_url' ) ) {
			wpoptimizing_page_cache_clear_url( $url );
		}
	}

	/**
	 * Purges the whole current site with the caches that keep one site apart from the others.
	 * W3 Total Cache, SiteGround, Nginx Helper, Breeze and Cloudflare purge the whole network or
	 * the whole zone with their "purge all": for them, the home page and the addresses given.
	 */
	private static function purge_whole_site() {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		do_action( 'litespeed_purge_all' );
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache( get_current_blog_id() );
		}
		// WPOptimizing: per site only in its version for networks.
		if ( function_exists( 'wpoptimizing_page_cache_clear_site' ) && function_exists( 'wpoptimizing_page_cache_clear' ) ) {
			wpoptimizing_page_cache_clear();
		}
	}
}

APG_Multisite_Cache::boot();
