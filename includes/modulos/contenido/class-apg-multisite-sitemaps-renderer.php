<?php
/**
 * Content module: renderer of the WordPress sitemaps with the alternate links.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress renderer, plus the alternate links of each entry. The renderer of WordPress only
 * accepts loc, lastmod, changefreq and priority: the links are taken out of the entries, the rest
 * is rendered by WordPress, and the links are added to each `<url>`, in the same order.
 */
final class APG_Multisite_Sitemaps_Renderer extends WP_Sitemaps_Renderer {

	/**
	 * Gets the XML for a sitemap.
	 *
	 * @param array $url_list Entries.
	 * @return string|false
	 */
	public function get_sitemap_xml( $url_list ) {
		$links = array();
		foreach ( $url_list as $index => $entry ) {
			if ( is_array( $entry ) && isset( $entry[ APG_Multisite_Sitemaps::KEY ] ) ) {
				$links[ $index ] = (array) $entry[ APG_Multisite_Sitemaps::KEY ];
				unset( $url_list[ $index ][ APG_Multisite_Sitemaps::KEY ] );
			}
		}

		$xml = parent::get_sitemap_xml( $url_list );
		if ( ! $links || ! is_string( $xml ) ) {
			return $xml;
		}

		// Each `</url>` in the order of the entries.
		$parts = explode( '</url>', $xml );
		$keys  = array_keys( $url_list );
		foreach ( $keys as $position => $index ) {
			if ( isset( $links[ $index ], $parts[ $position ] ) && $position < count( $parts ) - 1 ) {
				$parts[ $position ] .= APG_Multisite_Sitemaps::links_xml( $links[ $index ] );
			}
		}

		return implode( '</url>', $parts );
	}
}
