<?php
/**
 * Content module: hreflang links in the XML sitemaps.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds to every entry of the XML sitemaps the same alternate links the pages print in their head
 * (`<xhtml:link rel="alternate" hreflang="…">`), so search engines find the translations of a page
 * without having to visit it. Works with the sitemaps of WordPress, Rank Math, Yoast SEO, SEOPress,
 * All in One SEO and Slim SEO.
 *
 * Only the stored URLs of the translations are used: they are computed on their own site, they are
 * empty while a translation is not published, and reading them costs one indexed query per entry,
 * without switching sites. Each link declares its own namespace, so the `<urlset>` of the SEO
 * plugins does not have to change.
 */
final class APG_Multisite_Sitemaps {

	/**
	 * Namespace of the alternate links.
	 */
	const XHTML = 'http://www.w3.org/1999/xhtml';

	/**
	 * Key of the alternate links inside a sitemap entry.
	 */
	const KEY = 'apg_multisite_alternates';

	/**
	 * Option of a site with the sitemap types whose cache must be emptied there.
	 */
	const STALE = 'apg_multisite_sitemaps_stale';

	/**
	 * Returns the singleton.
	 *
	 * @return APG_Multisite_Sitemaps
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
	}

	/**
	 * Settings of the Content module.
	 *
	 * @return array
	 */
	private static function options() {
		return APG_Multisite::instance()->get_module( 'content' )->get_options();
	}

	/**
	 * Registers the hooks.
	 */
	public function boot() {
		// A changed URL changes the sitemaps of the other languages, cached by the SEO plugins.
		add_action( 'apg_multisite_translation_url_changed', array( $this, 'invalidate_others' ), 10, 3 );
		add_action( 'wp_loaded', array( $this, 'clear_stale' ) );

		if ( 'yes' !== self::options()['hreflang'] ) {
			return;
		}

		// WordPress.
		add_filter( 'wp_sitemaps_posts_entry', array( $this, 'core_post_entry' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_entry', array( $this, 'core_term_entry' ), 10, 4 );
		add_filter( 'wp_sitemaps_posts_show_on_front_entry', array( $this, 'core_home_entry' ) );
		add_action( 'wp_sitemaps_init', array( $this, 'core_renderer' ) );

		// Rank Math and Yoast SEO: the entry carries the links, the output of the entry prints them.
		add_filter( 'rank_math/sitemap/entry', array( $this, 'seo_entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/url', array( $this, 'seo_output' ), 10, 2 );
		add_filter( 'wpseo_sitemap_entry', array( $this, 'seo_entry' ), 10, 3 );
		add_filter( 'wpseo_sitemap_url', array( $this, 'seo_output' ), 10, 2 );

		// SEOPress: the same, with its own entry filters.
		add_filter( 'seopress_sitemaps_single_url', array( $this, 'seopress_post_entry' ), 10, 2 );
		add_filter( 'seopress_sitemaps_term_single_url', array( $this, 'seopress_term_entry' ), 10, 2 );
		add_filter( 'seopress_sitemaps_url', array( $this, 'seo_output' ), 10, 2 );

		// All in One SEO prints the alternate links of an entry itself, from its "languages".
		add_filter( 'aioseo_sitemap_post', array( $this, 'aioseo_entry' ), 10, 4 );
		add_filter( 'aioseo_sitemap_term', array( $this, 'aioseo_entry' ), 10, 4 );

		// Slim SEO: an action inside each <url>, where the links are printed.
		add_action( 'slim_seo_sitemap_post', array( $this, 'slim_seo_post' ) );
		add_action( 'slim_seo_sitemap_term', array( $this, 'slim_seo_term' ) );

		// The SEO Framework has no filter for an entry of its sitemap: with its option to use the
		// sitemap of WordPress, the links come with it.
	}

	/**
	 * Alternate links of an object of the current site: hreflang code => URL, x-default included.
	 * Empty when it has no published translation, as in the head of the page.
	 *
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @param string $own_url     URL of the object in the sitemap.
	 * @return array
	 */
	public static function alternates( $object_type, $object_id, $own_url ) {
		$current = get_current_blog_id();
		$group   = APG_Multisite_Translations::get_translations( $current, $object_type, (int) $object_id );
		if ( count( $group ) < 2 ) {
			return array();
		}

		$urls = array();
		foreach ( APG_Multisite_Content_Module::get_language_sites( $current ) as $site_id ) {
			if ( $site_id === $current ) {
				$urls[ $site_id ] = (string) $own_url;
			} elseif ( isset( $group[ $site_id ] ) && '' !== (string) $group[ $site_id ]->url ) {
				$urls[ $site_id ] = (string) $group[ $site_id ]->url;
			}
		}

		return self::to_codes( $urls, $current );
	}

	/**
	 * Turns site ID => URL into hreflang code => URL: one URL per code (the current site wins,
	 * then the first one in the language order), x-default for the default language, and nothing
	 * when fewer than two languages are left.
	 *
	 * @param array $urls    Site ID => URL, in the language order.
	 * @param int   $current Current site ID.
	 * @return array
	 */
	private static function to_codes( array $urls, $current ) {
		$codes   = array();
		$default = (int) self::options()['x_default'];
		$x       = '';

		foreach ( $urls as $site_id => $url ) {
			$code = APG_Multisite_Languages::get( (int) $site_id )['hreflang'];
			if ( '' === $code || '' === $url ) {
				continue;
			}
			$key = strtolower( $code );
			if ( ! isset( $codes[ $key ] ) || (int) $site_id === (int) $current ) {
				$codes[ $key ] = array( $code, $url );
			}
			if ( (int) $site_id === $default ) {
				$x = $url;
			}
		}

		if ( count( $codes ) < 2 ) {
			return array();
		}

		$links = array();
		foreach ( $codes as $pair ) {
			$links[ $pair[0] ] = $pair[1];
		}
		if ( '' !== $x ) {
			$links['x-default'] = $x;
		}

		/**
		 * Filters the alternate links of an entry of the XML sitemaps.
		 *
		 * @since 1.2.0
		 *
		 * @param array $links   hreflang code => URL.
		 * @param array $urls    Site ID => URL of the translations.
		 * @param int   $current Current site ID.
		 */
		return (array) apply_filters( 'apg_multisite_sitemap_alternates', $links, $urls, $current );
	}

	/**
	 * The alternate links of an entry, as XML.
	 *
	 * @param array $links hreflang code => URL.
	 * @return string
	 */
	public static function links_xml( array $links ) {
		$xml = '';
		foreach ( $links as $code => $url ) {
			$xml .= sprintf(
				"\t\t" . '<xhtml:link xmlns:xhtml="%1$s" rel="alternate" hreflang="%2$s" href="%3$s" />' . "\n",
				self::XHTML,
				htmlspecialchars( (string) $code, ENT_QUOTES | ENT_XML1, 'UTF-8' ),
				htmlspecialchars( esc_url_raw( (string) $url ), ENT_QUOTES | ENT_XML1, 'UTF-8' )
			);
		}
		return $xml;
	}

	/**
	 * WordPress sitemaps: links of a post.
	 *
	 * @param array   $entry Entry: loc, lastmod.
	 * @param WP_Post $post  Post.
	 * @return array
	 */
	public function core_post_entry( $entry, $post ) {
		return self::with_links( $entry, 'post', $post instanceof WP_Post ? $post->ID : 0 );
	}

	/**
	 * WordPress sitemaps: links of a term.
	 *
	 * @param array  $entry    Entry: loc.
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @param mixed  $term     Term, from WordPress 6.0.
	 * @return array
	 */
	public function core_term_entry( $entry, $term_id, $taxonomy = '', $term = null ) {
		unset( $taxonomy, $term );
		return self::with_links( $entry, 'term', (int) $term_id );
	}

	/**
	 * WordPress sitemaps: the home page when it shows the latest posts links to the home page of
	 * every language.
	 *
	 * @param array $entry Entry: loc.
	 * @return array
	 */
	public function core_home_entry( $entry ) {
		$current = get_current_blog_id();
		$urls    = array();
		foreach ( APG_Multisite_Content_Module::get_language_sites( $current ) as $site_id ) {
			$urls[ $site_id ] = $site_id === $current ? (string) $entry['loc'] : get_home_url( $site_id, '/' );
		}

		$links = self::to_codes( $urls, $current );
		if ( $links ) {
			$entry[ self::KEY ] = $links;
		}
		return $entry;
	}

	/**
	 * Adds the links of an object to its entry.
	 *
	 * @param array  $entry       Sitemap entry with its loc.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @return array
	 */
	private static function with_links( $entry, $object_type, $object_id ) {
		if ( ! is_array( $entry ) || empty( $entry['loc'] ) || ! $object_id ) {
			return $entry;
		}

		$links = self::alternates( $object_type, $object_id, (string) $entry['loc'] );
		if ( $links ) {
			$entry[ self::KEY ] = $links;
		}
		return $entry;
	}

	/**
	 * WordPress sitemaps: their renderer refuses unknown keys, so it is replaced by one that also
	 * prints the alternate links.
	 *
	 * @param WP_Sitemaps $sitemaps Sitemaps server.
	 */
	public function core_renderer( $sitemaps ) {
		if ( ! $sitemaps instanceof WP_Sitemaps || ! class_exists( 'WP_Sitemaps_Renderer' ) ) {
			return;
		}

		require_once __DIR__ . '/class-apg-multisite-sitemaps-renderer.php';
		$sitemaps->renderer = new APG_Multisite_Sitemaps_Renderer();
	}

	/**
	 * Rank Math and Yoast SEO: links of a post or a term in its entry.
	 *
	 * @param array  $url    Entry: loc and others.
	 * @param string $type   post|term|user.
	 * @param mixed  $object Post, term or user: Rank Math passes plain rows of the database.
	 * @return array
	 */
	public function seo_entry( $url, $type, $object ) {
		if ( 'post' === $type && is_object( $object ) && isset( $object->ID ) ) {
			return self::with_links( $url, 'post', (int) $object->ID );
		}
		if ( 'term' === $type && is_object( $object ) && isset( $object->term_id ) ) {
			return self::with_links( $url, 'term', (int) $object->term_id );
		}
		return $url;
	}

	/**
	 * Rank Math and Yoast SEO: prints the links of an entry inside its `<url>`.
	 *
	 * @param string $output XML of the entry.
	 * @param array  $url    Entry.
	 * @return string
	 */
	public function seo_output( $output, $url ) {
		if ( ! is_string( $output ) || empty( $url[ self::KEY ] ) || ! is_array( $url[ self::KEY ] ) ) {
			return $output;
		}

		$position = strrpos( $output, '</url>' );
		if ( false === $position ) {
			return $output;
		}

		// Before the indentation of the closing tag, so the links line up with the rest.
		$before = rtrim( substr( $output, 0, $position ), "\t " );

		return $before . self::links_xml( $url[ self::KEY ] ) . substr( $output, strlen( $before ) );
	}

	/**
	 * SEOPress: links of a post in its entry. Its loc comes with HTML entities.
	 *
	 * @param array   $url  Entry: loc, mod, images.
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public function seopress_post_entry( $url, $post ) {
		return self::seopress_entry( $url, 'post', $post instanceof WP_Post ? $post->ID : 0 );
	}

	/**
	 * SEOPress: links of a term in its entry.
	 *
	 * @param array   $url  Entry: loc, mod, images.
	 * @param WP_Term $term Term.
	 * @return array
	 */
	public function seopress_term_entry( $url, $term ) {
		return self::seopress_entry( $url, 'term', $term instanceof WP_Term ? $term->term_id : 0 );
	}

	/**
	 * SEOPress: adds the links of an object to its entry, computed from its decoded address.
	 *
	 * @param array  $url         Entry.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @return array
	 */
	private static function seopress_entry( $url, $object_type, $object_id ) {
		if ( ! is_array( $url ) || empty( $url['loc'] ) || ! $object_id ) {
			return $url;
		}
		$links = self::alternates( $object_type, (int) $object_id, html_entity_decode( (string) $url['loc'], ENT_QUOTES | ENT_HTML401, 'UTF-8' ) );
		if ( $links ) {
			$url[ self::KEY ] = $links;
		}
		return $url;
	}

	/**
	 * All in One SEO: the links of a post or a term, in the "languages" of its entry. A language it
	 * already has (from WPML or Weglot) is kept.
	 *
	 * @param array  $entry       Entry: loc and others.
	 * @param mixed  $object_id   Post or term ID.
	 * @param string $object_name Post type or taxonomy.
	 * @param string $entry_type  post|term.
	 * @return array
	 */
	public function aioseo_entry( $entry, $object_id, $object_name = '', $entry_type = '' ) {
		unset( $object_name );
		if ( ! is_array( $entry ) || empty( $entry['loc'] ) || ! is_numeric( $object_id ) || ! in_array( $entry_type, array( 'post', 'term' ), true ) ) {
			return $entry;
		}

		$links = self::alternates( $entry_type, (int) $object_id, (string) $entry['loc'] );
		if ( ! $links ) {
			return $entry;
		}

		$languages = isset( $entry['languages'] ) && is_array( $entry['languages'] ) ? $entry['languages'] : array();
		$known     = array();
		foreach ( $languages as $language ) {
			if ( isset( $language['language'] ) ) {
				$known[ strtolower( (string) $language['language'] ) ] = true;
			}
		}
		foreach ( $links as $code => $href ) {
			if ( ! isset( $known[ strtolower( (string) $code ) ] ) ) {
				$languages[] = array(
					'language' => (string) $code,
					'location' => (string) $href,
				);
			}
		}
		$entry['languages'] = $languages;

		return $entry;
	}

	/**
	 * Slim SEO: prints the links of a post inside its `<url>`.
	 *
	 * @param WP_Post $post Post.
	 */
	public function slim_seo_post( $post ) {
		if ( $post instanceof WP_Post ) {
			self::print_links( 'post', $post->ID, (string) get_permalink( $post ) );
		}
	}

	/**
	 * Slim SEO: prints the links of a term inside its `<url>`.
	 *
	 * @param WP_Term $term Term.
	 */
	public function slim_seo_term( $term ) {
		if ( $term instanceof WP_Term ) {
			$url = get_term_link( $term );
			self::print_links( 'term', $term->term_id, is_wp_error( $url ) ? '' : (string) $url );
		}
	}

	/**
	 * Prints the alternate links of an object, for the SEO plugins that print their entries.
	 *
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @param string $own_url     URL of the object in the sitemap.
	 */
	private static function print_links( $object_type, $object_id, $own_url ) {
		if ( '' === $own_url ) {
			return;
		}
		foreach ( self::alternates( $object_type, (int) $object_id, $own_url ) as $code => $url ) {
			printf(
				"\t\t" . '<xhtml:link xmlns:xhtml="%1$s" rel="alternate" hreflang="%2$s" href="%3$s" />' . "\n",
				esc_attr( self::XHTML ),
				esc_attr( (string) $code ),
				esc_url( (string) $url )
			);
		}
	}

	/**
	 * The URL of a translation changed: the sitemaps of the other languages that list it, cached
	 * by Rank Math or Yoast SEO, are rebuilt. The SEO plugin may be active only on those sites, so
	 * the change is noted on each one and its own cache is emptied on its next request there.
	 *
	 * @param int    $blog_id     Site of the changed object.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 */
	public function invalidate_others( $blog_id, $object_type, $object_id ) {
		$group = APG_Multisite_Translations::get_translations( (int) $blog_id, $object_type, (int) $object_id );

		foreach ( $group as $site_id => $row ) {
			if ( (int) $site_id === (int) $blog_id || '' === (string) $row->subtype ) {
				continue;
			}
			switch_to_blog( (int) $site_id );
			$types                            = (array) get_option( self::STALE, array() );
			$types[ (string) $row->subtype ] = true;
			update_option( self::STALE, $types, true );
			restore_current_blog();
		}
	}

	/**
	 * Empties the sitemap caches of Rank Math and Yoast SEO noted by invalidate_others().
	 */
	public function clear_stale() {
		$types = get_option( self::STALE );
		if ( false === $types ) {
			return;
		}
		delete_option( self::STALE );

		foreach ( array_keys( (array) $types ) as $type ) {
			if ( class_exists( '\RankMath\Sitemap\Cache' ) && is_callable( array( '\RankMath\Sitemap\Cache', 'invalidate_storage' ) ) ) {
				\RankMath\Sitemap\Cache::invalidate_storage( (string) $type );
			}
			if ( class_exists( 'WPSEO_Sitemaps_Cache' ) && is_callable( array( 'WPSEO_Sitemaps_Cache', 'invalidate' ) ) ) {
				WPSEO_Sitemaps_Cache::invalidate( (string) $type );
			}
		}
	}
}
