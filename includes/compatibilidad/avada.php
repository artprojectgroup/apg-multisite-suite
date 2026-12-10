<?php
/**
 * Compatibility with Avada.
 *
 * An Avada layout keeps, in its content, the IDs of its layout sections (header, footer, content,
 * page title bar…) and of the pages, posts and terms its conditions name. Copied as they are, on
 * another site they would point to whatever has those IDs there. Cloned, they point to their
 * translations; a section without one on the target site is cloned first.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps the IDs of a cloned Avada layout to the target site.
 *
 * @param string $content     Content of the clone.
 * @param array  $source      Source post, as an array.
 * @param int    $source_blog Source site.
 * @param int    $target_blog Target site.
 * @return string
 */
function apg_multisite_avada_clone_layout( $content, $source, $source_blog, $target_blog ) {
	// A conversion from WPML or Polylang copies the sections itself, keeping their IDs, and
	// points every layout to them at the end (apg_multisite_avada_conversion_layout()).
	if ( ! isset( $source['post_type'] ) || 'fusion_tb_layout' !== $source['post_type'] ) {
		return $content;
	}

	return apg_multisite_avada_map_layout( $content, $source_blog, $target_blog );
}
add_filter( 'apg_multisite_clone_content', 'apg_multisite_avada_clone_layout', 10, 4 );

/**
 * Maps the IDs of a layout, as Avada stores it (JSON, sometimes with its quotes escaped), to the
 * target site. Only the numbers change: the text keeps its exact form.
 *
 * @param string $layout      Layout.
 * @param int    $source_blog Source site.
 * @param int    $target_blog Target site.
 * @return string
 */
function apg_multisite_avada_map_layout( $layout, $source_blog, $target_blog ) {
	$source_blog = (int) $source_blog;
	$target_blog = (int) $target_blog;

	return apg_multisite_avada_map_layout_with(
		$layout,
		function ( $id ) use ( $source_blog, $target_blog ) {
			return apg_multisite_avada_section( (int) $id, $source_blog, $target_blog );
		},
		function ( $kind, $id ) use ( $source_blog, $target_blog ) {
			$translation = APG_Multisite_Translations::get_translation( $source_blog, $kind, (int) $id, $target_blog );
			// Without a translation the ID stays: a clone of the whole site keeps the same IDs.
			return $translation ? $translation : (int) $id;
		}
	);
}

/**
 * The layouts of a site of a language at the end of a conversion from WPML or Polylang: their
 * sections and the pages, posts and terms of their conditions, in that language.
 *
 * @param string   $content  Content.
 * @param string   $type     Content type.
 * @param callable $map_post Post of the original site => its version on this site.
 * @param callable $map_term Term of the original site => its version on this site.
 * @return string
 */
function apg_multisite_avada_conversion_layout( $content, $type, $map_post, $map_term ) {
	if ( 'fusion_tb_layout' !== $type ) {
		return $content;
	}

	return apg_multisite_avada_map_layout_with(
		$content,
		$map_post,
		function ( $kind, $id ) use ( $map_post, $map_term ) {
			return 'term' === $kind ? $map_term( $id ) : $map_post( $id );
		}
	);
}
add_filter( 'apg_multisite_conversion_references', 'apg_multisite_avada_conversion_layout', 10, 4 );

/**
 * Maps the IDs of a layout with the functions given: one for its sections and one for the
 * objects of its conditions ("specific_page|18650", in their keys and values).
 *
 * @param string   $layout  Layout.
 * @param callable $section Section ID => ID on the target site.
 * @param callable $object  ( post|term, ID ) => ID on the target site.
 * @return string
 */
function apg_multisite_avada_map_layout_with( $layout, $section, $object ) {
	// The sections of the layout, the numbers of its template_terms (header, footer, content…).
	$layout = (string) preg_replace_callback(
		'/(template_terms\\\\*"\s*:\s*\{)([^}]*)(\})/',
		function ( $found ) use ( $section ) {
			$sections = preg_replace_callback(
				'/(:\s*\\\\*"?)(\d+)/',
				function ( $id ) use ( $section ) {
					return $id[1] . $section( (int) $id[2] );
				},
				$found[2]
			);
			return $found[1] . $sections . $found[3];
		},
		$layout
	);

	return (string) preg_replace_callback(
		'/(specific_|children_of_)([a-z0-9_\-]+)\|(\d+)/',
		function ( $found ) use ( $object ) {
			$kind = post_type_exists( $found[2] ) ? 'post' : ( taxonomy_exists( $found[2] ) ? 'term' : '' );
			return $found[1] . $found[2] . '|' . ( '' !== $kind ? $object( $kind, (int) $found[3] ) : $found[3] );
		},
		$layout
	);
}

/**
 * The translation of a layout section on the target site, cloned there (linked, with the status
 * of the original) when it has none yet.
 *
 * @param int $section_id  Section on the source site.
 * @param int $source_blog Source site.
 * @param int $target_blog Target site.
 * @return int Section on the target site; the same ID when it cannot be cloned.
 */
function apg_multisite_avada_section( $section_id, $source_blog, $target_blog ) {
	$translation = APG_Multisite_Translations::get_translation( $source_blog, 'post', $section_id, $target_blog );
	if ( $translation ) {
		return $translation;
	}

	switch_to_blog( $source_blog );
	$is_section = 'fusion_tb_section' === get_post_type( $section_id );
	restore_current_blog();
	if ( ! $is_section ) {
		return $section_id;
	}

	$clone = APG_Multisite_Cloner::clone_post(
		$source_blog,
		$section_id,
		$target_blog,
		array(
			'link'   => true,
			'status' => 'same',
		)
	);

	return is_wp_error( $clone ) || ! $clone ? $section_id : (int) $clone;
}

/**
 * The global layout of a site of a language (header, footer, content, 404… of the pages without
 * a layout of their own) and the conditions of its off-canvas, at the end of a conversion from
 * WPML or Polylang: in the language of the site, as WPML translated them on every visit.
 *
 * @param int      $site     Site of the language (the current one).
 * @param callable $map_post Post of the original site => its version on this site.
 * @param callable $map_term Term of the original site => its version on this site.
 */
function apg_multisite_avada_conversion_site( $site, $map_post, $map_term ) {
	$global = get_option( 'fusion_tb_layout_default' );
	if ( is_string( $global ) && '' !== $global ) {
		$mapped = apg_multisite_avada_conversion_layout( $global, 'fusion_tb_layout', $map_post, $map_term );
		if ( $mapped !== $global ) {
			update_option( 'fusion_tb_layout_default', $mapped );
		}
	}

	foreach ( get_posts(
		array(
			'post_type'        => 'awb_off_canvas',
			'post_status'      => 'any',
			'numberposts'      => -1,
			'fields'           => 'ids',
		)
	) as $off_canvas ) {
		$meta = get_post_meta( $off_canvas, '_fusion', true );
		if ( is_array( $meta ) && ! empty( $meta['layout_conditions'] ) && is_string( $meta['layout_conditions'] ) ) {
			$conditions = apg_multisite_avada_conversion_layout( $meta['layout_conditions'], 'fusion_tb_layout', $map_post, $map_term );
			if ( $conditions !== $meta['layout_conditions'] ) {
				$meta['layout_conditions'] = $conditions;
				update_post_meta( $off_canvas, '_fusion', $meta );
			}
		}
	}
}
add_action( 'apg_multisite_conversion_site_references', 'apg_multisite_avada_conversion_site', 10, 3 );
