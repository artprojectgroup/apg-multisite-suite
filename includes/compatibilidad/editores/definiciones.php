<?php
/**
 * Page builders: where each one keeps a page, which keys are text and which are IDs.
 *
 * Read from the code of every builder; see APG_Multisite_Builders::add() for the format. The
 * IDs of Elementor and the layouts of Avada have their own files (elementor.php, avada.php).
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deletes the files of an uploads folder of the current site that match a pattern.
 *
 * @param string $pattern Pattern relative to the uploads folder.
 */
function apg_multisite_builders_delete_files( $pattern ) {
	$uploads = wp_upload_dir( null, false );
	if ( empty( $uploads['basedir'] ) ) {
		return;
	}
	foreach ( (array) glob( trailingslashit( $uploads['basedir'] ) . $pattern ) as $file ) {
		if ( is_string( $file ) && is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}
}

/**
 * Attributes of shortcodes that keep IDs, from the table the conversion from WPML or Polylang
 * uses (APG_Multisite_Converter::id_shortcodes()), as "tag.attribute" keys of a builder.
 *
 * @param string $pattern Regular expression of the tags of the builder.
 * @return array post => keys, term => keys.
 */
function apg_multisite_builders_converter_keys( $pattern ) {
	$keys = array(
		'post' => array(),
		'term' => array(),
	);
	if ( ! class_exists( 'APG_Multisite_Converter' ) || ! method_exists( 'APG_Multisite_Converter', 'id_shortcodes' ) ) {
		return $keys;
	}
	try {
		$method = new ReflectionMethod( 'APG_Multisite_Converter', 'id_shortcodes' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		// Without a plugin to convert from, only the shortcodes it knows itself.
		$table = $method->invoke(
			null,
			array(
				'id'     => 'apg_multisite_builders',
				'plugin' => '',
			)
		);
	} catch ( ReflectionException $e ) {
		return $keys;
	}
	foreach ( is_array( $table ) ? $table : array() as $tag => $attributes ) {
		if ( ! preg_match( $pattern, (string) $tag ) ) {
			continue;
		}
		foreach ( (array) $attributes as $attribute => $kind ) {
			if ( 'any_post' === $kind || 'any_term' === $kind ) {
				$keys[ 'any_term' === $kind ? 'term' : 'post' ][] = $tag . '.' . $attribute;
			}
		}
	}

	return $keys;
}

/**
 * Registers the builders.
 */
function apg_multisite_builders_register() {
	// Texts every builder names the same way.
	$common = array( 'title', 'subtitle', 'sub_title', 'heading', 'subheading', 'sub_heading', 'text', 'content', 'description', 'desc', 'caption', 'label', 'placeholder', 'button_text', 'btn_text', 'buttonText', 'link_text', 'read_more_text', 'readMoreText', 'alt', 'alt_text', 'tooltip', 'message', 'success_message', 'error_message', 'quote', 'cite', 'question', 'answer', 'prefix', 'suffix', 'before_text', 'after_text', 'tab_title', 'tab_content', 'editor' );

	// Elementor: only the texts (its IDs and caches are in elementor.php).
	APG_Multisite_Builders::add(
		array(
			'id'          => 'elementor',
			'metas'       => array( '_elementor_data' => 'json' ),
			'under'       => 'settings',
			'text_keys'   => array_merge( $common, array( 'title_text', 'description_text', 'item_description', 'alert_title', 'alert_description', 'testimonial_content', 'testimonial_job', 'highlighted_text', 'rotating_text', 'inner_text', 'field_label', 'required_field_message', 'ending_text', 'counter_title', 'price_label', 'period', 'footer_additional_info', 'ribbon_title', 'heading_text' ) ),
			'skip'        => '/^(html|custom_css|_element_id|_css_classes|shortcode|code)$/',
			'media_pairs' => false,
			'regenerate'  => function ( $post_id ) {
				foreach ( array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets' ) as $meta ) {
					delete_post_meta( $post_id, $meta );
				}
				apg_multisite_builders_delete_files( 'elementor/css/post-' . (int) $post_id . '.css' );
			},
		)
	);

	// Bricks: a flat list of elements, settings by element; images are {id, url} objects.
	APG_Multisite_Builders::add(
		array(
			'id'         => 'bricks',
			'metas'      => array(
				'_bricks_page_content_2' => 'array',
				'_bricks_page_header_2'  => 'array',
				'_bricks_page_footer_2'  => 'array',
			),
			'under'      => 'settings',
			'text_keys'  => array_merge( $common, array( 'no_results_text', 'html' ) ),
			'skip'       => '/^(customTag|_gridTemplateColumns|_gridTemplateRows|_cssId|targetSelector|_cssGlobalClasses|_cssCustom|code|svgCode)$/',
			'post_keys'  => array( 'template', 'templateId' ),
			'regenerate' => function ( $post_id ) {
				apg_multisite_builders_delete_files( 'bricks/css/post-' . (int) $post_id . '.min.css' );
			},
		)
	);

	// Beaver Builder: nodes as objects, settings by node; post_content is a render.
	APG_Multisite_Builders::add(
		array(
			'id'         => 'beaver',
			'metas'      => array(
				'_fl_builder_data'  => 'array',
				'_fl_builder_draft' => 'array',
			),
			'under'      => 'settings',
			'text_keys'  => array_merge( $common, array( 'btn_text', 'cta_text', 'no_results_message', 'more_link_text', 'title_prefix', 'separator_text' ) ),
			'skip'       => '/^(html|code|js|css|class|id|type)$/',
			'media_keys' => array( 'photo', 'bg_image', 'photos', 'image', 'bg_slideshow_photos' ),
			'post_keys'  => array( 'block_id' ),
			'caches'     => array( '_fl_builder_history_state', '_fl_builder_history_position' ),
			'regenerate' => function ( $post_id ) {
				apg_multisite_builders_delete_files( 'bb-plugin/cache/' . (int) $post_id . '-layout*' );
			},
		)
	);

	// Breakdance and Oxygen 6: the same engine, a JSON tree inside a JSON value.
	foreach ( array(
		'breakdance' => '_breakdance_',
		'oxygen'     => '_oxygen_',
	) as $id => $prefix ) {
		APG_Multisite_Builders::add(
			array(
				'id'         => $id,
				'metas'      => array( $prefix . 'data' => 'json_in:tree_json_string' ),
				'under'      => 'content',
				'text_keys'  => array_merge( $common, array( 'custom_alt', 'day', 'days', 'button', 'name' ) ),
				'skip'       => '/^(html|code|php|css|js|classes|class)$/',
				'post_keys'  => array( 'block', 'global_block', 'componentId', 'when_empty', 'after_title_bar', 'after_footer', 'form', 'post' ),
				'caches'     => array( $prefix . 'dependency_cache', $prefix . 'css_file_paths_cache' ),
				'regenerate' => function ( $post_id ) use ( $prefix, $id ) {
					delete_post_meta( $post_id, $prefix . 'dependency_cache' );
					delete_post_meta( $post_id, $prefix . 'css_file_paths_cache' );
					apg_multisite_builders_delete_files( $id . '/css/post-' . (int) $post_id . '*' );
				},
			)
		);
	}

	// Oxygen Classic (4.x): a JSON tree with the texts in options.ct_content, and its shortcodes.
	APG_Multisite_Builders::add(
		array(
			'id'        => 'oxygen_classic',
			'metas'     => array(
				'ct_builder_json'       => 'json',
				'ct_builder_shortcodes' => 'html',
			),
			'under'     => 'options',
			'text_keys' => array_merge( $common, array( 'ct_content' ) ),
			'skip'      => '/^(selector|code-php|code-css|code-js|classes|nicename|ct_id|ct_parent|ct_depth)$/',
			'post_keys' => array( 'ct_template', 'reusable_part' ),
		)
	);

	// Cornerstone (X and Pro): a JSON tree; images as "123:full".
	APG_Multisite_Builders::add(
		array(
			'id'          => 'cornerstone',
			'metas'       => array( '_cornerstone_data' => 'json' ),
			'text_keys'   => $common,
			'text_match'  => '/(^|_)(content|label|title|text)$/',
			'skip'        => '/^(_type|_id|_modules|customCSS|customJS|_region|_bp_.*|style|css|class|id)$/',
			'media_match' => '/^(image\|)?\d+:[\w\-]+$/',
			'post_keys'   => array( 'global_block_id', 'layoutSingle', 'layoutHeader', 'layoutFooter', 'looper_provider_query_post_ids' ),
			'caches'      => array( '_cs_generated_styles', '_cs_generated_tss', '_cs_component_map' ),
			'regenerate'  => function ( $post_id ) {
				delete_post_meta( $post_id, '_cs_generated_tss' );
				delete_post_meta( $post_id, '_cs_generated_styles' );
			},
		)
	);

	// BeTheme (BeBuilder): a serialized array, sometimes in base64; images as "URL#123".
	APG_Multisite_Builders::add(
		array(
			'id'          => 'betheme',
			'metas'       => array(
				'mfn-page-items'  => 'base64',
				'mfn-page-object' => 'json',
			),
			'text_keys'   => array_merge( $common, array( 'button_title', 'link_title', 'title_tag_text', 'subtitle' ) ),
			'skip'        => '/^(uid|type|size|style|css|class|classes|custom_css|code|html)$/',
			'media_match' => '#^https?://.+\#\d+$#',
			'media_keys'  => array( 'ids' ),
			'post_keys'   => array( 'mfn_global_section_id' ),
		)
	);

	// SeedProd: the JSON of the builder in post_content_filtered; images only as URLs.
	APG_Multisite_Builders::add(
		array(
			'id'          => 'seedprod',
			'field'       => 'post_content_filtered',
			'metas'       => array(),
			'under'       => 'settings',
			'text_keys'   => array_merge( $common, array( 'txt', 'headerTxt', 'headerBiggerTxt', 'btnTxt', 'btnSubTxt', 'altTxt', 'imgaltTxt', 'thankyouTxt', 'overlay_title', 'overlay_desc', 'dayTxt', 'hourTxt', 'minuteTxt', 'secondTxt', 'tweetText', 'loggedInText', 'formTitle', 'seo_title', 'seo_description' ) ),
			'skip'        => '/^(id|elType|type|css|customCss|code|html)$/',
			'media_pairs' => false,
			'media_keys'  => array( 'imagesid', 'galleryimgid' ),
			'post_keys'   => array( 'templateparts', 'templateparts2', 'formId', 'giveawayId', 'productId', 'productIds' ),
			'term_keys'   => array( 'queryCategory', 'queryTags' ),
			'caches'      => array( '_seedprod_css', '_seedprod_html', '_seedprod_builder_css', '_seedprod_block_usage' ),
		)
	);

	// SiteOrigin Page Builder: panels_data, widgets with their settings.
	APG_Multisite_Builders::add(
		array(
			'id'         => 'siteorigin',
			'metas'      => array( 'panels_data' => 'array' ),
			'under'      => 'widgets',
			'text_keys'  => array_merge( $common, array( 'headline', 'sub_headline', 'button_label' ) ),
			'skip'       => '/^(panels_info|class|style|css|id|grid|cell|widget_id|option_name)$/',
			'media_keys' => array( 'image', 'attachment_id', 'image_id', 'background_image_attachment', 'image_fallback', 'icon_image' ),
			'post_keys'  => array( 'builder_id' ),
		)
	);

	// Brizy: the page as JSON in base64 inside its storage, and the HTML the site shows, by
	// section, in another field: both are translated, so the page is right without opening it.
	APG_Multisite_Builders::add(
		array(
			'id'          => 'brizy',
			'metas'       => array( 'brizy' => 'brizy' ),
			'text_keys'   => array_merge( $common, array( 'text', 'labelText' ) ),
			'skip'        => '/^(_id|_styles|_thumbnailSrc|type|className|customCSS|customClassName|imageSrc|imageFileName)$/',
			'media_pairs' => false,
		)
	);
	APG_Multisite_Builders::add(
		array(
			'id'          => 'brizy_compiled',
			'metas'       => array( 'brizy-compiled-sections' => 'base64json' ),
			'text_keys'   => array( 'html' ),
			'guess'       => false,
			'media_pairs' => false,
		)
	);

	// Thrive Architect: the page as HTML in its own fields.
	APG_Multisite_Builders::add(
		array(
			'id'         => 'thrive',
			'metas'      => array(
				'tve_updated_post'        => 'html',
				'tve_content_before_more' => 'html',
			),
			'guess'      => false,
			'caches'     => array( '_tve_lightspeed_version', '_tve_assets_to_preload', '_tve_js_modules*' ),
			'regenerate' => function ( $post_id ) {
				delete_post_meta( $post_id, '_tve_lightspeed_version' );
			},
		)
	);

	// WPBakery and the themes built on it (Impreza and Zephyr, Total, Salient, Bridge, The7…).
	APG_Multisite_Builders::add(
		array(
			'id'         => 'wpbakery',
			'shortcodes' => '/^(vc_|vcex_|us_|nectar_|qode_|dt_|ult_|mk_|ts_)/',
			'text_keys'  => array_merge( $common, array( 'btn_title', 'title_text', 'info_title', 'info_text', 'counter_title', 'tab_id_title' ) ),
			'skip'       => '/^(el_class|el_id|css|css_animation|font_container|google_fonts|conditions|design_css_options|custom_css)$/',
			'encoded'    => array(
				'link'        => 'link',
				'btn_link'    => 'link',
				'button_link' => 'link',
				'url'         => 'link',
				'values'      => 'urljson',
				'items'       => 'urljson',
				'tabs'        => 'urljson',
			),
			'media_keys' => array( 'image', 'images', 'img_id', 'bg_image', 'us_bg_image', 'include', 'ids' ),
			'regenerate' => function ( $post_id ) {
				delete_post_meta( $post_id, '_wpb_shortcodes_custom_css_updated' );
				delete_post_meta( $post_id, '_wpb_shortcodes_default_css_updated' );
			},
		)
	);

	// Avada (Fusion Builder): its shortcodes; images and layouts are in the content and avada.php.
	// The forms, the global elements and the post cards point to posts.
	$avada = apg_multisite_builders_converter_keys( '/^fusion_/' );
	APG_Multisite_Builders::add(
		array(
			'id'         => 'avada',
			'shortcodes' => '/^fusion_/',
			'text_keys'  => array_merge( $common, array( 'title_text', 'button_title', 'content_title', 'caption_title', 'caption_text', 'sub_title' ) ),
			'skip'       => '/^(class|id|hide_on_mobile|sticky_display|animation_.*|.*_typography|.*_font.*|dynamic_params|link)$/',
			'post_keys'  => array_values( array_unique( array_merge( array( 'fusion_form.form_post_id', 'fusion_global.id', 'post_card' ), $avada['post'] ) ) ),
			'term_keys'  => $avada['term'],
		)
	);

	// Divi 4: its shortcodes.
	APG_Multisite_Builders::add(
		array(
			'id'         => 'divi',
			'shortcodes' => '/^et_pb_/',
			'text_keys'  => array_merge( $common, array( 'button_text', 'title_text', 'name', 'position', 'company_name', 'job_title', 'button_one_text', 'button_two_text', 'subhead', 'alt', 'logo_alt_text' ) ),
			'skip'       => '/^(module_class|module_id|_builder_version|_module_preset|global_colors_info|custom_css_.*|.*_font|.*_color|.*_icon)$/',
			'media_keys' => array( 'gallery_ids' ),
			// A global module, row or section: the post of the library that holds it.
			'post_keys'  => array( 'global_module' ),
		)
	);

	// Enfold (Avia Layout Builder): shortcodes, and a copy of the content that the site shows.
	APG_Multisite_Builders::add(
		array(
			'id'         => 'enfold',
			'shortcodes' => '/^av_/',
			'text_keys'  => array_merge( $common, array( 'linktext', 'custom_title', 'caption_title', 'caption_content', 'button_label', 'label' ) ),
			'skip'       => '/^(av_uid|custom_class|av-desktop-hide|av-medium-hide|av-small-hide|av-mini-hide|.*_font|.*_color|link|link2|linkelement)$/',
			'media_keys' => array( 'attachment', 'ids' ),
			'post_keys'  => array( 'link', 'link2', 'linkelement' ),
			'caches'     => array( '_av_css_styles', '_av_alb_posts_elements_state', '_av_el_mgr_version', '_av_alb_element_mgr_version', '_avia_sc_parser_state' ),
			'regenerate' => function ( $post_id ) {
				if ( 'active' === get_post_meta( $post_id, '_aviaLayoutBuilder_active', true ) ) {
					update_post_meta( $post_id, '_aviaLayoutBuilderCleanData', wp_slash( (string) get_post_field( 'post_content', $post_id ) ) );
				}
				delete_post_meta( $post_id, '_av_css_styles' );
			},
		)
	);

	// Flatsome (UX Builder): its shortcodes in the content.
	APG_Multisite_Builders::add(
		array(
			'id'         => 'flatsome',
			'shortcodes' => '/^(ux_[\w\-]+|section(_inner)?|row(_inner)?|col(_inner)?|button|title|gap|divider|tabgroup|tab|accordion(-item)?|featured_box|team_member|testimonial|text_box|message_box|bullet_item|countdown|page_header|lightbox|scroll_to|blog_posts|share|follow)$/',
			'text_keys'  => array_merge( $common, array( 'text', 'sub_title', 'label', 'tooltip', 'name' ) ),
			'skip'       => '/^(class|visibility|animate|depth|depth_hover|.*_color|style|size|link)$/',
			'media_keys' => array( 'id', 'ids', 'bg', 'img', 'image' ),
			'post_keys'  => array( 'post' ),
			'term_keys'  => array( 'term', 'cat' ),
		)
	);
}
add_action( 'plugins_loaded', 'apg_multisite_builders_register', 5 );
