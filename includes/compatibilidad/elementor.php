<?php
/**
 * Compatibility with Elementor and Elementor Pro.
 *
 * Elementor keeps a page in the field _elementor_data, as JSON, with the IDs of its images
 * (image, background and gallery controls) and of the templates it embeds; Elementor Pro keeps the
 * conditions of its theme templates (header, footer, single, archive) with the IDs of the posts and
 * terms they name. Copied as they are, on another site they would point to whatever has those IDs
 * there. Cloned, they point to the copies of the images and to the translations of the templates,
 * posts and terms. The CSS and the caches Elementor builds from a page are left out: the clone
 * builds its own on its first visit.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fields Elementor builds from a page, never copied.
 */
const APG_MULTISITE_ELEMENTOR_GENERATED = array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_elementor_inline_svg', '_elementor_screenshot' );

/**
 * Maps the Elementor fields of a post that is about to be cloned.
 *
 * @param array $data        Post, meta and terms of the source post.
 * @param int   $source_blog Source site.
 * @param int   $post_id     Source post.
 * @param int   $target_blog Target site.
 * @return array
 */
function apg_multisite_elementor_clone_data( $data, $source_blog, $post_id, $target_blog, $args = array() ) {
	unset( $post_id );
	// A linked duplicate takes the templates it uses with it; a plain copy keeps their IDs.
	$clone = ! empty( $args['link'] );
	if ( ! is_array( $data ) || empty( $data['meta'] ) || ! is_array( $data['meta'] ) ) {
		return $data;
	}

	foreach ( APG_MULTISITE_ELEMENTOR_GENERATED as $key ) {
		unset( $data['meta'][ $key ] );
	}

	if ( ! empty( $data['meta']['_elementor_data'] ) ) {
		foreach ( $data['meta']['_elementor_data'] as $index => $value ) {
			$data['meta']['_elementor_data'][ $index ] = apg_multisite_elementor_map_data( $value, (int) $source_blog, (int) $target_blog, $clone );
		}
	}

	if ( ! empty( $data['meta']['_elementor_conditions'] ) ) {
		foreach ( $data['meta']['_elementor_conditions'] as $index => $conditions ) {
			$data['meta']['_elementor_conditions'][ $index ] = apg_multisite_elementor_map_conditions( $conditions, (int) $source_blog, (int) $target_blog );
		}
		// Elementor Pro reads the conditions of every template from a cache of its own.
		apg_multisite_elementor_conditions_changed( (int) $target_blog );
	}

	return $data;
}
add_filter( 'apg_multisite_clone_data', 'apg_multisite_elementor_clone_data', 10, 5 );

/**
 * Maps the IDs of a page of Elementor, as JSON, to the target site.
 *
 * @param mixed $value       Value of _elementor_data.
 * @param int   $source_blog Source site.
 * @param int   $target_blog Target site.
 * @param bool  $clone       Whether the templates without a translation are duplicated.
 * @return mixed
 */
function apg_multisite_elementor_map_data( $value, $source_blog, $target_blog, $clone = false ) {
	if ( ! is_string( $value ) || '' === $value ) {
		return $value;
	}

	$elements = json_decode( $value, true );
	if ( ! is_array( $elements ) ) {
		return $value;
	}

	$mapped = wp_json_encode( apg_multisite_elementor_map_elements( $elements, $source_blog, $target_blog, $clone ) );

	return false === $mapped ? $value : $mapped;
}

/**
 * Walks the elements of a page: sections, columns, containers and widgets, with their children.
 *
 * @param array $elements    Elements.
 * @param int   $source_blog Source site.
 * @param int   $target_blog Target site.
 * @param bool  $clone       Whether the templates without a translation are duplicated.
 * @return array
 */
function apg_multisite_elementor_map_elements( array $elements, $source_blog, $target_blog, $clone = false ) {
	foreach ( $elements as $index => $element ) {
		if ( ! is_array( $element ) ) {
			continue;
		}

		if ( isset( $element['settings'] ) && is_array( $element['settings'] ) ) {
			$element['settings'] = apg_multisite_elementor_map_settings( $element['settings'], $source_blog, $target_blog, $clone );
		}

		// A global widget of Elementor Pro is a template.
		if ( isset( $element['templateID'] ) && is_numeric( $element['templateID'] ) ) {
			$element['templateID'] = apg_multisite_elementor_post( (int) $element['templateID'], $source_blog, $target_blog, $clone );
		}

		if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
			$element['elements'] = apg_multisite_elementor_map_elements( $element['elements'], $source_blog, $target_blog, $clone );
		}

		$elements[ $index ] = $element;
	}

	return $elements;
}

/**
 * Maps the settings of an element: every media control ({id, url}), alone or in a list (gallery,
 * slides, repeaters), and the template a template widget shows.
 *
 * @param array $settings    Settings.
 * @param int   $source_blog Source site.
 * @param int   $target_blog Target site.
 * @param bool  $clone       Whether the templates without a translation are duplicated.
 * @return array
 */
function apg_multisite_elementor_map_settings( array $settings, $source_blog, $target_blog, $clone = false ) {
	foreach ( $settings as $key => $setting ) {
		if ( is_array( $setting ) ) {
			if ( isset( $setting['id'], $setting['url'] ) && is_numeric( $setting['id'] ) && (int) $setting['id'] > 0 ) {
				$attachment = APG_Multisite_Media_Mapper::get_equivalent( $source_blog, (int) $setting['id'], $target_blog );
				if ( $attachment ) {
					$setting['id'] = $attachment;
				}
			} else {
				$setting = apg_multisite_elementor_map_settings( $setting, $source_blog, $target_blog, $clone );
			}
			$settings[ $key ] = $setting;
		} elseif ( 'template_id' === $key && is_numeric( $setting ) && (int) $setting > 0 ) {
			$settings[ $key ] = (string) apg_multisite_elementor_post( (int) $setting, $source_blog, $target_blog, $clone );
		}
	}

	return $settings;
}

/**
 * The version of a template on the target site. A template of Elementor without one is duplicated
 * there first and linked, with its own templates, when the page is duplicated linked; otherwise
 * the ID stays (a clone of the whole site keeps the same IDs).
 *
 * @param int  $post_id     Template ID.
 * @param int  $source_blog Source site.
 * @param int  $target_blog Target site.
 * @param bool $clone       Whether a template without a translation is duplicated.
 * @return int
 */
function apg_multisite_elementor_post( $post_id, $source_blog, $target_blog, $clone = false ) {
	static $cloning = array();

	$translation = APG_Multisite_Translations::get_translation( $source_blog, 'post', (int) $post_id, $target_blog );
	if ( $translation ) {
		return (int) $translation;
	}

	$key = $source_blog . ':' . (int) $post_id . ':' . $target_blog;
	switch_to_blog( (int) $source_blog );
	$type = get_post_type( (int) $post_id );
	restore_current_blog();
	// A template that embeds itself, directly or not, is not duplicated twice.
	if ( ! $clone || 'elementor_library' !== $type || isset( $cloning[ $key ] ) ) {
		return (int) $post_id;
	}

	$cloning[ $key ] = true;
	$new_id          = APG_Multisite_Cloner::clone_post(
		(int) $source_blog,
		(int) $post_id,
		(int) $target_blog,
		array(
			'link'   => true,
			'status' => 'same',
		)
	);
	unset( $cloning[ $key ] );

	return is_wp_error( $new_id ) || ! $new_id ? (int) $post_id : (int) $new_id;
}

/**
 * Maps the conditions of a theme template of Elementor Pro: include/singular/page/12,
 * exclude/archive/category/7…, whose last part is the ID of a post or a term.
 *
 * @param mixed $conditions  Conditions.
 * @param int   $source_blog Source site.
 * @param int   $target_blog Target site.
 * @return mixed
 */
function apg_multisite_elementor_map_conditions( $conditions, $source_blog, $target_blog ) {
	if ( ! is_array( $conditions ) ) {
		return $conditions;
	}

	foreach ( $conditions as $index => $condition ) {
		if ( ! is_string( $condition ) || ! preg_match( '#^(include|exclude)/(singular|archive)/([^/]+)/(\d+)$#', $condition, $match ) ) {
			continue;
		}

		$kind = 'archive' === $match[2] || taxonomy_exists( $match[3] ) ? 'term' : 'post';
		// Conditions like in_category or child_of name terms or posts by the name of what they test.
		if ( preg_match( '/^in_(.+)$/', $match[3], $taxonomy ) && taxonomy_exists( $taxonomy[1] ) ) {
			$kind = 'term';
		}

		$translation = APG_Multisite_Translations::get_translation( $source_blog, $kind, (int) $match[4], $target_blog );
		if ( $translation ) {
			$conditions[ $index ] = $match[1] . '/' . $match[2] . '/' . $match[3] . '/' . (int) $translation;
		}
	}

	return $conditions;
}

/**
 * Notes that the conditions of the theme templates of a site changed: Elementor Pro rebuilds its
 * cache of them on the next request to that site, where it is loaded.
 *
 * @param int $site_id Site ID.
 */
function apg_multisite_elementor_conditions_changed( $site_id ) {
	switch_to_blog( (int) $site_id );
	update_option( 'apg_multisite_elementor_conditions', 1, true );
	restore_current_blog();
}

/**
 * Rebuilds the cache of the conditions of Elementor Pro on the current site when a clone changed
 * them. Without Elementor Pro loaded nothing is touched: an empty cache would hide every template.
 */
function apg_multisite_elementor_rebuild_conditions() {
	if ( false === get_option( 'apg_multisite_elementor_conditions' ) || ! class_exists( '\ElementorPro\Modules\ThemeBuilder\Module' ) ) {
		return;
	}

	$manager = \ElementorPro\Modules\ThemeBuilder\Module::instance()->get_conditions_manager();
	$cache   = is_object( $manager ) && method_exists( $manager, 'get_cache' ) ? $manager->get_cache() : null;
	if ( is_object( $cache ) && method_exists( $cache, 'regenerate' ) ) {
		$cache->regenerate();
	}
	delete_option( 'apg_multisite_elementor_conditions' );
}
add_action( 'wp_loaded', 'apg_multisite_elementor_rebuild_conditions' );
