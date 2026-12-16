<?php
/**
 * Content module: language switcher, hreflang tags and browser language redirect.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Works out the URL of the current page in every language of the group and shows it: in the
 * menus (as WPML does: the current language with a submenu of the others), as a block, a widget,
 * a shortcode or a template tag, and as hreflang tags.
 */
final class APG_Multisite_Switcher {

	/**
	 * Block name.
	 */
	const BLOCK = 'apg-multisite/language-switcher';

	/**
	 * Block of the switcher inside the Navigation block of block themes, where the menu
	 * locations of classic themes do not exist.
	 */
	const NAV_BLOCK = 'apg-multisite/navigation-language-switcher';

	/**
	 * Label given to the core navigation items before rendering them: core runs the label through
	 * wp_kses_post() and builds aria-label from it, so the real markup goes in afterwards.
	 */
	const NAV_PLACEHOLDER = '%%apg-multisite-%d%%';

	/**
	 * Names of the shortcode and of the block before the prefix of the plugin changed, still
	 * rendered so the switchers already placed in content keep working.
	 */
	const LEGACY_SHORTCODE = 'apg_linked_language_switcher';
	const LEGACY_BLOCK     = 'apg-linked/language-switcher';

	/**
	 * Cookie that remembers the language chosen by the visitor.
	 */
	const COOKIE = 'apg_multisite_lang';

	/**
	 * Colours that can be set, as in the menu switchers of WPML: text and background of the
	 * current language and of the others, normal and on hover. The background of the others is
	 * also the one of the submenu that opens.
	 */
	const COLOR_KEYS = array( 'current_text', 'current_text_hover', 'current_bg', 'current_bg_hover', 'other_text', 'other_text_hover', 'other_bg', 'other_bg_hover' );

	/**
	 * First ID of the virtual menu items, far from any real post ID.
	 */
	const MENU_ID_BASE = 2000000000;

	/**
	 * Option of each site with the URL of its post type archives: post type => URL.
	 */
	const ARCHIVE_LINKS_OPTION = 'apg_multisite_archive_links';

	/**
	 * Links of the current request, computed once.
	 *
	 * @var array|null
	 */
	private $links = null;

	/**
	 * Virtual menu items added in this request: ID => language link.
	 *
	 * @var array
	 */
	private $menu_items = array();

	/**
	 * Returns the singleton.
	 *
	 * @return APG_Multisite_Switcher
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
	private function get_options() {
		return APG_Multisite::instance()->get_module( 'content' )->get_options();
	}

	/**
	 * Registers the hooks.
	 */
	public function boot() {
		add_shortcode( 'apg_multisite_language_switcher', array( $this, 'shortcode' ) );
		add_shortcode( self::LEGACY_SHORTCODE, array( $this, 'shortcode' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'widgets_init', array( $this, 'register_widget' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'remember_archive_links' ) );

		if ( is_admin() ) {
			return;
		}

		add_filter( 'wp_nav_menu_objects', array( $this, 'add_menu_items' ), 10, 2 );
		add_filter( 'nav_menu_link_attributes', array( $this, 'menu_link_attributes' ), 10, 2 );
		add_action( 'wp_head', array( $this, 'output_hreflang' ), 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_footer', array( $this, 'output_footer' ) );
	}

	/**
	 * Styles of the switcher, as in WPML.
	 *
	 * @return array Style => label.
	 */
	public static function style_choices() {
		return array(
			'dropdown' => __( 'Dropdown', 'apg-multisite-suite' ),
			'list'     => __( 'Horizontal list', 'apg-multisite-suite' ),
			'vertical' => __( 'Vertical list', 'apg-multisite-suite' ),
			'flags'    => __( 'Flags only', 'apg-multisite-suite' ),
		);
	}

	/**
	 * The switcher at the end of every page, when it is on.
	 */
	public function output_footer() {
		$style = (string) $this->get_options()['switcher_footer'];
		if ( ! isset( self::style_choices()[ $style ] ) ) {
			return;
		}

		$html = $this->render( array( 'style' => $style ) );
		if ( '' !== $html ) {
			echo '<div class="apg-multisite-switcher-footer">' . wp_kses( $html, self::allowed_html() ) . '</div>';
		}
	}

	/**
	 * Markup allowed in the switcher, for wp_kses().
	 *
	 * @return array
	 */
	public static function allowed_html() {
		$link = array(
			'href'                    => true,
			'hreflang'                => true,
			'lang'                    => true,
			'class'                   => true,
			'title'                   => true,
			'aria-current'            => true,
			'data-apg-multisite-lang' => true,
		);

		return array(
			'div'     => array( 'class' => true ),
			'nav'     => array(
				'class'      => true,
				'aria-label' => true,
			),
			'details' => array(
				'class' => true,
				'open'  => true,
			),
			'summary' => array( 'class' => true ),
			'ul'      => array( 'class' => true ),
			'li'      => array( 'class' => true ),
			'a'       => $link,
			'span'    => array(
				'class' => true,
				'lang'  => true,
			),
			'img'     => array(
				'src'      => true,
				'alt'      => true,
				'class'    => true,
				'width'    => true,
				'height'   => true,
				'loading'  => true,
				'decoding' => true,
			),
		);
	}

	/**
	 * Works out what the current request shows.
	 *
	 * @return array {
	 *     @type string     $type post|term|home|archive|search|other.
	 *     @type int|string $id   Post or term ID, post type for archives, search terms for searches.
	 * }
	 */
	private function get_context() {
		if ( is_front_page() ) {
			return array(
				'type' => 'home',
				'id'   => 0,
			);
		}

		if ( is_home() ) {
			$page = (int) get_option( 'page_for_posts' );
			return $page ? array(
				'type' => 'post',
				'id'   => $page,
			) : array(
				'type' => 'home',
				'id'   => 0,
			);
		}

		if ( is_singular() ) {
			return array(
				'type' => 'post',
				'id'   => (int) get_queried_object_id(),
			);
		}

		if ( is_category() || is_tag() || is_tax() ) {
			return array(
				'type' => 'term',
				'id'   => (int) get_queried_object_id(),
			);
		}

		// The shop of WooCommerce is a page: it goes through its translations, which have the
		// right URL on each site, and not through the archive of products.
		if ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() && ! is_search() ) {
			$shop = (int) wc_get_page_id( 'shop' );
			if ( $shop > 0 ) {
				return array(
					'type' => 'post',
					'id'   => $shop,
				);
			}
		}

		if ( is_post_type_archive() ) {
			$post_type = get_query_var( 'post_type' );
			return array(
				'type' => 'archive',
				'id'   => is_array( $post_type ) ? (string) reset( $post_type ) : (string) $post_type,
			);
		}

		if ( is_search() ) {
			return array(
				'type' => 'search',
				'id'   => get_search_query( false ),
			);
		}

		return array(
			'type' => 'other',
			'id'   => 0,
		);
	}

	/**
	 * Returns the languages of the current request with the URL of the current page in each one.
	 *
	 * @return array[] Each one: site_id, hreflang, name, flag_url, url, current, missing.
	 */
	public function get_links() {
		if ( null !== $this->links ) {
			return $this->links;
		}

		$current = get_current_blog_id();
		$context = did_action( 'wp' ) ? $this->get_context() : array(
			'type' => 'home',
			'id'   => 0,
		);
		$group   = array();

		if ( in_array( $context['type'], array( 'post', 'term' ), true ) && $context['id'] ) {
			$group = APG_Multisite_Translations::get_translations( $current, $context['type'], (int) $context['id'] );
		}

		$links = array();
		foreach ( APG_Multisite_Content_Module::get_language_sites( $current ) as $site_id ) {
			$url     = $site_id === $current ? $this->current_url( $context ) : $this->other_url( $context, $site_id, $group );
			$links[] = self::language_link( $site_id, '' !== $url ? $url : get_home_url( $site_id, '/' ), $site_id === $current, '' === $url );
		}

		$this->links = $links;

		return $links;
	}

	/**
	 * A language link: the language of a site with the URL of the page there.
	 *
	 * @param int    $site_id Site ID.
	 * @param string $url     URL of the page on that site.
	 * @param bool   $current Whether it is the current site.
	 * @param bool   $missing Whether the page has no translation there.
	 * @return array site_id, locale, hreflang, name, flag_url, url, current, missing.
	 */
	private static function language_link( $site_id, $url, $current, $missing ) {
		$language = APG_Multisite_Languages::get( $site_id );

		return array(
			'site_id'  => $site_id,
			'locale'   => $language['locale'],
			'hreflang' => $language['hreflang'],
			'name'     => $language['name'],
			'flag_url' => $language['flag_url'],
			'url'      => $url,
			'current'  => $current,
			'missing'  => $missing,
		);
	}

	/**
	 * URL of the current page on the current site.
	 *
	 * @param array $context Request context.
	 * @return string
	 */
	private function current_url( array $context ) {
		global $wp;

		switch ( $context['type'] ) {
			case 'home':
				return home_url( '/' );
			case 'post':
				$url = APG_Multisite_Content_Module::compute_post_url( (int) $context['id'] );
				return '' !== $url ? $url : (string) get_permalink( (int) $context['id'] );
			case 'term':
				return APG_Multisite_Content_Module::compute_term_url( (int) $context['id'] );
			case 'archive':
				return (string) get_post_type_archive_link( (string) $context['id'] );
			case 'search':
				return add_query_arg( 's', rawurlencode( (string) $context['id'] ), home_url( '/' ) );
		}

		return home_url( isset( $wp->request ) ? user_trailingslashit( (string) $wp->request ) : '/' );
	}

	/**
	 * URL of the current page on another site, '' when it has no translation there.
	 *
	 * @param array    $context Request context.
	 * @param int      $site_id Site ID.
	 * @param object[] $group   Translations of the current object.
	 * @return string
	 */
	private function other_url( array $context, $site_id, array $group ) {
		switch ( $context['type'] ) {
			case 'home':
				return get_home_url( $site_id, '/' );

			case 'post':
			case 'term':
				if ( ! isset( $group[ $site_id ] ) ) {
					return '';
				}
				if ( '' !== $group[ $site_id ]->url ) {
					return (string) $group[ $site_id ]->url;
				}
				// Not computed on its site yet: compute it from here. Close enough until its site
				// stores the right one (see APG_Multisite_Content_Module::process_pending_urls()).
				switch_to_blog( $site_id );
				$url = 'term' === $context['type']
					? APG_Multisite_Content_Module::compute_term_url( (int) $group[ $site_id ]->object_id, $group[ $site_id ]->subtype )
					: APG_Multisite_Content_Module::compute_post_url( (int) $group[ $site_id ]->object_id );
				restore_current_blog();
				return $url;

			case 'archive':
				return self::archive_url( $site_id, (string) $context['id'] );

			case 'search':
				return add_query_arg( 's', rawurlencode( (string) $context['id'] ), get_home_url( $site_id, '/' ) );
		}

		return '';
	}

	/**
	 * URL of the archive of a post type on another site, '' when it is not known.
	 *
	 * Not get_post_type_archive_link() after switch_to_blog(): the post types stay registered as
	 * on the current site, so the slug of the archive would be the one of this language (the
	 * shop of WooCommerce, or any archive whose slug is translated). Each site stores its own
	 * URLs instead (see remember_archive_links()).
	 *
	 * @param int    $site_id   Site ID.
	 * @param string $post_type Post type.
	 * @return string
	 */
	private static function archive_url( $site_id, $post_type ) {
		$links = get_blog_option( $site_id, self::ARCHIVE_LINKS_OPTION, array() );
		$url   = is_array( $links ) && isset( $links[ $post_type ] ) ? (string) $links[ $post_type ] : '';

		/**
		 * Filters the URL of the archive of a post type on another site of the group.
		 *
		 * @param string $url       URL stored by that site, '' if none: the link then goes to
		 *                          the home page of that language.
		 * @param string $post_type Post type.
		 * @param int    $site_id   Site ID.
		 */
		return (string) apply_filters( 'apg_multisite_archive_url', $url, $post_type, $site_id );
	}

	/**
	 * Stores the URL of the archives of the current site, worked out on the site itself so the
	 * other sites can link to them. Only written when something changed.
	 */
	public static function remember_archive_links() {
		if ( wp_installing() ) {
			return;
		}

		$links = array();
		foreach ( get_post_types( array( 'has_archive' => true ) ) as $post_type ) {
			$url = get_post_type_archive_link( $post_type );
			if ( $url ) {
				$links[ $post_type ] = (string) $url;
			}
		}
		ksort( $links );

		if ( get_option( self::ARCHIVE_LINKS_OPTION ) !== $links ) {
			update_option( self::ARCHIVE_LINKS_OPTION, $links, false );
		}
	}

	/**
	 * Links shown by the switcher: the missing translations point to the home page of their
	 * language, or are left out, as set in the settings.
	 *
	 * @return array[]
	 */
	private function get_switcher_links() {
		$options = $this->get_options();
		$links   = $this->get_links();

		if ( 'hide' === $options['switcher_missing'] ) {
			$links = array_values( wp_list_filter( $links, array( 'missing' => false ) ) );
		}

		return $this->with_translated_names( $links, APG_Multisite_Languages::get( get_current_blog_id() )['locale'] );
	}

	/**
	 * Adds to every link the name of its language written in the language of the page. Two
	 * sites with the same language get the region too, so they can be told apart.
	 *
	 * @param array[] $links     Language links.
	 * @param string  $in_locale Locale of the page.
	 * @return array[]
	 */
	private function with_translated_names( array $links, $in_locale ) {
		$languages = array();
		foreach ( $links as $link ) {
			$code               = strtolower( substr( (string) $link['locale'], 0, 2 ) );
			$languages[ $code ] = isset( $languages[ $code ] ) ? $languages[ $code ] + 1 : 1;
		}

		foreach ( $links as $index => $link ) {
			$code  = strtolower( substr( (string) $link['locale'], 0, 2 ) );
			$twins = $languages[ $code ] > 1;
			// Twins tell their region by their hreflang code (en-US, en-GB), which is what differs.
			$locale                        = $twins ? str_replace( '-', '_', (string) $link['hreflang'] ) : (string) $link['locale'];
			$links[ $index ]['translated'] = APG_Multisite_Languages::translated_name( $locale, (string) $in_locale, $twins, $link['name'] );
		}

		return $links;
	}

	/**
	 * Combinations of names offered by the widget and the block.
	 *
	 * @return array Value => label.
	 */
	public static function name_choices() {
		return array(
			'native'            => __( 'Native name', 'apg-multisite-suite' ),
			'translated'        => __( 'Name in the current language', 'apg-multisite-suite' ),
			'native,translated' => __( 'Native name and name in the current language', 'apg-multisite-suite' ),
			'code'              => __( 'Code', 'apg-multisite-suite' ),
			'none'              => __( 'None', 'apg-multisite-suite' ),
		);
	}

	/**
	 * Names to show, from a list (native, translated, code) written as an array or separated by
	 * commas. "none", or nothing valid, shows no name.
	 *
	 * @param array|string $names Names.
	 * @return string[]
	 */
	public static function parse_names( $names ) {
		$list = is_array( $names ) ? $names : explode( ',', (string) $names );

		return array_values( array_intersect( array( 'native', 'translated', 'code' ), array_map( 'trim', array_map( 'strval', $list ) ) ) );
	}

	/**
	 * Markup of the label of a language: flag, native name, name in the language of the page and
	 * code, as set. Native and translated together read like in WPML: "Español (Spanish)", and
	 * once only when they are the same.
	 *
	 * @param array    $link  Language link.
	 * @param bool     $flags Whether to show the flag.
	 * @param string[] $names Names to show, see parse_names().
	 * @return string
	 */
	private function label( array $link, $flags, array $names ) {
		$html       = '';
		$lang       = esc_attr( $link['hreflang'] );
		$code       = esc_html( strtoupper( substr( $link['hreflang'], 0, 2 ) ) );
		$native     = in_array( 'native', $names, true );
		$translated = in_array( 'translated', $names, true ) ? ( isset( $link['translated'] ) ? (string) $link['translated'] : $link['name'] ) : '';
		$texts      = '';

		if ( $native ) {
			$texts .= '<span class="apg-multisite-switcher__name" lang="' . $lang . '">' . esc_html( $link['name'] ) . '</span>';
		}
		if ( '' !== $translated && ( ! $native || $translated !== $link['name'] ) ) {
			$texts .= '<span class="apg-multisite-switcher__translated">' . esc_html( $native ? '(' . $translated . ')' : $translated ) . '</span>';
		}
		if ( in_array( 'code', $names, true ) ) {
			$texts .= '<span class="apg-multisite-switcher__code" lang="' . $lang . '">' . $code . '</span>';
		}

		if ( $flags && '' !== $link['flag_url'] ) {
			$html .= sprintf(
				'<img class="apg-multisite-switcher__flag" src="%1$s" alt="%2$s" width="20" height="15" loading="lazy" decoding="async" />',
				esc_url( $link['flag_url'] ),
				esc_attr( '' === $texts ? $link['name'] : '' )
			);
		} elseif ( '' === $texts ) {
			// No flag to show and no name asked: the code is the minimum that works.
			$texts = '<span class="apg-multisite-switcher__code" lang="' . $lang . '">' . $code . '</span>';
		}

		return $html . $texts;
	}

	/**
	 * Stylesheet with the colours chosen in the settings, only for those chosen: what is left
	 * empty keeps the colours of the theme, in its menus and in its submenus. The selectors weigh
	 * more than the usual ones of a theme menu, so a chosen colour is the one shown.
	 *
	 * @param array  $colors Colours, by key of COLOR_KEYS.
	 * @param string $scope  Selector the rules are limited to, '' for the whole page.
	 * @return string
	 */
	public static function color_css( $colors, $scope = '' ) {
		$colors = is_array( $colors ) ? $colors : array();
		$prefix = '' !== $scope ? $scope . ' ' : '';
		$links  = array(
			'current' => array( '.apg-multisite-switcher .apg-multisite-switcher__current', '.apg-multisite-switcher .apg-multisite-switcher__item.is-current > .apg-multisite-switcher__link', '.menu-item > a[data-apg-multisite-lang][aria-current]', '.wp-block-navigation .apg-multisite-menu-current.apg-multisite-menu-current > .wp-block-navigation-item__content' ),
			'other'   => array( '.apg-multisite-switcher .apg-multisite-switcher__item:not(.is-current) > .apg-multisite-switcher__link', '.menu-item > a[data-apg-multisite-lang][data-apg-multisite-lang]:not([aria-current])', '.wp-block-navigation .apg-multisite-menu-item:not(.apg-multisite-menu-current) > .wp-block-navigation-item__content' ),
		);
		$css    = '';

		foreach ( $links as $group => $selectors ) {
			foreach ( array( '', '_hover' ) as $state ) {
				$list = array();
				foreach ( $selectors as $selector ) {
					if ( '' === $state ) {
						$list[] = $prefix . $selector;
					} else {
						$list[] = $prefix . $selector . ':hover';
						$list[] = $prefix . $selector . ':focus-visible';
					}
				}
				$text = isset( $colors[ $group . '_text' . $state ] ) ? sanitize_hex_color( $colors[ $group . '_text' . $state ] ) : '';
				$back = isset( $colors[ $group . '_bg' . $state ] ) ? sanitize_hex_color( $colors[ $group . '_bg' . $state ] ) : '';
				if ( $text || $back ) {
					$css .= implode( ',', $list ) . '{' . ( $text ? 'color:' . $text . ';' : '' ) . ( $back ? 'background-color:' . $back . ';' : '' ) . '}';
				}
				if ( $text ) {
					// Themes that colour the text inside the link.
					$css .= implode(
						',',
						array_map(
							function ( $selector ) {
								return $selector . ' span';
							},
							$list
						)
					) . '{color:' . $text . ';}';
				}
			}
		}

		$back = isset( $colors['other_bg'] ) ? sanitize_hex_color( $colors['other_bg'] ) : '';
		if ( $back ) {
			$css .= $prefix . '.apg-multisite-switcher--dropdown .apg-multisite-switcher__list,' . $prefix . '.apg-multisite-menu-current.apg-multisite-menu-current > .sub-menu,' . $prefix . '.wp-block-navigation .apg-multisite-menu-current.apg-multisite-menu-current > .wp-block-navigation__submenu-container{background-color:' . $back . ';}';
			// In a rule of its own: a browser without :has() would discard the whole list.
			$css .= $prefix . '.menu-item:has(> a[data-apg-multisite-lang][aria-current]) > .sub-menu{background-color:' . $back . ';}';
		}

		return $css;
	}

	/**
	 * Markup of a language link.
	 *
	 * @param array    $link  Language link.
	 * @param bool     $flags Whether to show the flag.
	 * @param string[] $names Names to show, see parse_names().
	 * @return string
	 */
	private function anchor( array $link, $flags, $names ) {
		return sprintf(
			'<a href="%1$s" hreflang="%2$s" lang="%2$s" class="%3$s" title="%4$s" data-apg-multisite-lang="%2$s"%5$s>%6$s</a>',
			esc_url( $link['url'] ),
			esc_attr( $link['hreflang'] ),
			esc_attr( 'apg-multisite-switcher__link' . ( $link['missing'] ? ' is-missing' : '' ) ),
			esc_attr( $link['name'] ),
			$link['current'] ? ' aria-current="page"' : '',
			$this->label( $link, $flags, $names )
		);
	}

	/**
	 * Builds the switcher.
	 *
	 * @param array $args {
	 *     Optional. Display arguments; the settings of the module by default.
	 *
	 *     @type string $style dropdown|list (horizontal)|vertical|flags; the one of the settings by default.
	 *     @type bool   $flags Whether to show the flags.
	 *     @type string $names   native, translated and code, separated by commas, or none.
	 *     @type bool   $current Whether the lists show the current language too.
	 * }
	 * @return string
	 */
	public function render( $args = array() ) {
		$options = $this->get_options();
		$args    = wp_parse_args(
			$args,
			array(
				'style'   => $options['switcher_style'],
				'flags'   => 'yes' === $options['switcher_flags'],
				'names'   => $options['switcher_names'],
				'current' => 'no' !== $options['switcher_current'],
			)
		);

		return $this->build( $this->get_switcher_links(), $args );
	}

	/**
	 * Preview of the switcher for the settings screen, with settings not saved yet. It uses the
	 * languages of a site with translations and marks the last one as untranslated, so hiding
	 * the untranslated languages can be seen too.
	 *
	 * @param array  $args    style, flags and names, as in render().
	 * @param string $missing home|hide.
	 * @return string
	 */
	public function preview( array $args, $missing ) {
		$reference = 0;
		foreach ( array_merge( array( get_main_site_id() ), APG_Multisite_Network::instance()->get_site_ids() ) as $site_id ) {
			if ( count( APG_Multisite_Content_Module::get_language_sites( (int) $site_id ) ) > 1 ) {
				$reference = (int) $site_id;
				break;
			}
		}
		if ( ! $reference ) {
			return '';
		}

		$links = array();
		foreach ( APG_Multisite_Content_Module::get_language_sites( $reference ) as $site_id ) {
			$links[] = self::language_link( $site_id, '#', $site_id === $reference, false );
		}
		$links = $this->with_translated_names( $links, APG_Multisite_Languages::get( $reference )['locale'] );
		if ( count( $links ) > 2 ) {
			$links[ count( $links ) - 1 ]['missing'] = true;
			if ( 'hide' === $missing ) {
				array_pop( $links );
			}
		}

		// Open, so the other languages of the submenu show too.
		return str_replace( '<details class="apg-multisite-switcher__details">', '<details class="apg-multisite-switcher__details" open>', $this->build( $links, $args ) );
	}

	/**
	 * Markup of the switcher for some languages.
	 *
	 * @param array[] $links Language links.
	 * @param array   $args  style, flags and names, as in render().
	 * @return string
	 */
	private function build( array $links, array $args ) {
		$style   = 'horizontal' === $args['style'] ? 'list' : (string) $args['style'];
		$style   = isset( self::style_choices()[ $style ] ) ? $style : 'dropdown';
		$flags   = filter_var( $args['flags'], FILTER_VALIDATE_BOOLEAN );
		$names   = self::parse_names( $args['names'] );
		$current = ! isset( $args['current'] ) || filter_var( $args['current'], FILTER_VALIDATE_BOOLEAN );

		if ( 'flags' === $style ) {
			$flags = true;
			$names = array();
		}

		if ( count( $links ) < 2 ) {
			return '';
		}

		wp_enqueue_style( 'apg_multisite_selector' );

		$items = '';
		foreach ( $links as $link ) {
			// The dropdown shows the current language as its button; the lists, if so set.
			if ( $link['current'] && ( 'dropdown' === $style || ! $current ) ) {
				continue;
			}
			$items .= '<li class="' . esc_attr( 'apg-multisite-switcher__item' . ( $link['current'] ? ' is-current' : '' ) ) . '">' . $this->anchor( $link, $flags, $names ) . '</li>';
		}

		$label = esc_attr__( 'Languages', 'apg-multisite-suite' );

		if ( 'dropdown' === $style ) {
			$current = '';
			foreach ( $links as $link ) {
				if ( $link['current'] ) {
					$current = $this->label( $link, $flags, $names );
				}
			}
			return '<nav class="apg-multisite-switcher apg-multisite-switcher--dropdown" aria-label="' . $label . '"><details class="apg-multisite-switcher__details"><summary class="apg-multisite-switcher__current">' . $current . '</summary><ul class="apg-multisite-switcher__list">' . $items . '</ul></details></nav>';
		}

		return '<nav class="' . esc_attr( 'apg-multisite-switcher apg-multisite-switcher--' . $style ) . '" aria-label="' . $label . '"><ul class="apg-multisite-switcher__list">' . $items . '</ul></nav>';
	}

	/**
	 * Shortcode [apg_multisite_language_switcher style="dropdown|list|vertical|flags" flags="yes|no"
	 * names="native,translated,code|none" current="yes|no"].
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode( $atts ) {
		$options = $this->get_options();
		$atts    = shortcode_atts(
			array(
				'style'   => $options['switcher_style'],
				'flags'   => $options['switcher_flags'],
				'names'   => $options['switcher_names'],
				'current' => $options['switcher_current'],
			),
			$atts,
			'apg_multisite_language_switcher'
		);

		return wp_kses( $this->render( $atts ), self::allowed_html() );
	}

	/**
	 * Registers the Language switcher block. Rendered on the server, so it needs no build step.
	 */
	public function register_block() {
		wp_register_style( 'apg_multisite_selector', APG_MULTISITE_URL . 'assets/css/selector.css', array(), apg_multisite_version_de( 'assets/css/selector.css' ) );

		wp_register_script(
			'apg_multisite_bloque_selector',
			APG_MULTISITE_URL . 'assets/js/bloque-selector.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render' ),
			apg_multisite_version_de( 'assets/js/bloque-selector.js' ),
			true
		);
		wp_localize_script(
			'apg_multisite_bloque_selector',
			'apg_multisite_bloque',
			array(
				'name'        => self::BLOCK,
				'title'       => __( 'Language switcher', 'apg-multisite-suite' ),
				'description' => __( 'Links the current page with its translations on the other sites of the network.', 'apg-multisite-suite' ),
				'style'       => __( 'Style', 'apg-multisite-suite' ),
				'styles'      => self::choice_list( self::style_choices() ),
				'flags'       => __( 'Show the flags', 'apg-multisite-suite' ),
				'names'       => __( 'Language names', 'apg-multisite-suite' ),
				'nameChoices' => self::choice_list( self::name_choices() ),
				'settings'    => __( 'Settings', 'apg-multisite-suite' ),
				'nav'         => array(
					'name'        => self::NAV_BLOCK,
					'title'       => __( 'Navigation language switcher', 'apg-multisite-suite' ),
					'description' => __( 'The languages of the current page as items of this menu.', 'apg-multisite-suite' ),
					'layouts'     => self::choice_list(
						array(
							''         => __( 'As in the settings', 'apg-multisite-suite' ),
							'dropdown' => __( 'Current language with a submenu of the others', 'apg-multisite-suite' ),
							'inline'   => __( 'Every language as a menu item', 'apg-multisite-suite' ),
						)
					),
					'flagChoices' => self::choice_list(
						array(
							''    => __( 'As in the settings', 'apg-multisite-suite' ),
							'yes' => __( 'Yes', 'apg-multisite-suite' ),
							'no'  => __( 'No', 'apg-multisite-suite' ),
						)
					),
					'nameChoices' => self::choice_list( array_merge( array( '' => __( 'As in the settings', 'apg-multisite-suite' ) ), self::name_choices() ) ),
				),
			)
		);

		$attributes = array(
			'style' => array(
				'type'    => 'string',
				'default' => 'list',
			),
			'flags' => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'names' => array(
				'type'    => 'string',
				'default' => 'native',
			),
		);

		register_block_type(
			self::BLOCK,
			array(
				'api_version'     => 3,
				'editor_script'   => 'apg_multisite_bloque_selector',
				'style'           => 'apg_multisite_selector',
				'render_callback' => array( $this, 'render_block' ),
				'attributes'      => $attributes,
				'supports'        => array(
					'html'  => false,
					'align' => array( 'left', 'center', 'right' ),
				),
			)
		);

		// The same attributes: without them WordPress drops the ones the old blocks carry.
		register_block_type(
			self::LEGACY_BLOCK,
			array(
				'api_version'     => 3,
				'style'           => 'apg_multisite_selector',
				'render_callback' => array( $this, 'render_block' ),
				'attributes'      => $attributes,
				'supports'        => array(
					'inserter' => false,
					'html'     => false,
					'align'    => array( 'left', 'center', 'right' ),
				),
			)
		);

		wp_register_style( 'apg_multisite_navegacion', APG_MULTISITE_URL . 'assets/css/navegacion.css', array( 'apg_multisite_selector' ), apg_multisite_version_de( 'assets/css/navegacion.css' ) );

		// Empty values follow the settings of the menus, so one change there reaches every menu.
		register_block_type(
			self::NAV_BLOCK,
			array(
				'api_version'     => 3,
				'parent'          => array( 'core/navigation' ),
				'editor_script'   => 'apg_multisite_bloque_selector',
				'style'           => 'apg_multisite_navegacion',
				'editor_style'    => 'apg_multisite_navegacion',
				'render_callback' => array( $this, 'render_navigation_block' ),
				'uses_context'    => array( 'textColor', 'customTextColor', 'backgroundColor', 'customBackgroundColor', 'overlayTextColor', 'customOverlayTextColor', 'overlayBackgroundColor', 'customOverlayBackgroundColor', 'fontSize', 'customFontSize', 'showSubmenuIcon', 'submenuVisibility', 'openSubmenusOnClick', 'style', 'maxNestingLevel' ),
				'attributes'      => array(
					'layout' => array(
						'type'    => 'string',
						'enum'    => array( '', 'dropdown', 'inline' ),
						'default' => '',
					),
					'flags'  => array(
						'type'    => 'string',
						'enum'    => array( '', 'yes', 'no' ),
						'default' => '',
					),
					'names'  => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'supports'        => array(
					'html'     => false,
					'reusable' => false,
				),
			)
		);
	}

	/**
	 * Whether any site of the network uses a block theme: their menus are Navigation blocks, not
	 * menu locations.
	 *
	 * @return bool
	 */
	public static function network_has_block_theme() {
		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			$theme = wp_get_theme( (string) get_blog_option( $site_id, 'stylesheet', '' ) );
			if ( $theme->exists() && $theme->is_block_theme() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Note for the "Add it to the menus" setting when the network has block themes, '' otherwise.
	 *
	 * @return string
	 */
	public static function block_theme_menus_note() {
		if ( ! self::network_has_block_theme() ) {
			return '';
		}

		return __( 'Block themes have no menu locations: in the Site Editor, add the “Navigation language switcher” block inside the Navigation block. It takes the style, the flags and the names set here, unless you change them in the block.', 'apg-multisite-suite' );
	}

	/**
	 * Renders the switcher inside a Navigation block as core navigation items, so it takes the
	 * colours, the typography, the submenus and the mobile overlay of the menu: the current
	 * language with a submenu of the others, or every language as an item.
	 *
	 * @param array         $attributes Block attributes.
	 * @param string        $content    Saved content, unused.
	 * @param WP_Block|null $block      Block instance, with the context of the navigation.
	 * @return string
	 */
	public function render_navigation_block( $attributes, $content = '', $block = null ) {
		unset( $content );
		$options = $this->get_options();
		$links   = $this->get_switcher_links();
		if ( count( $links ) < 2 ) {
			return '';
		}

		$layout = isset( $attributes['layout'] ) && in_array( $attributes['layout'], array( 'dropdown', 'inline' ), true ) ? $attributes['layout'] : ( 'inline' === $options['menu_style'] ? 'inline' : 'dropdown' );
		$flags  = isset( $attributes['flags'] ) && in_array( $attributes['flags'], array( 'yes', 'no' ), true ) ? 'yes' === $attributes['flags'] : 'yes' === $options['switcher_flags'];
		$names  = self::parse_names( isset( $attributes['names'] ) && '' !== $attributes['names'] ? (string) $attributes['names'] : $options['switcher_names'] );
		$extra  = isset( $attributes['className'] ) ? (string) $attributes['className'] : '';
		$labels = array();

		$item = function ( $name, array $link, array $classes, array $inner = array() ) use ( &$labels, $flags, $names, $extra ) {
			$placeholder            = sprintf( self::NAV_PLACEHOLDER, count( $labels ) );
			$labels[ $placeholder ] = array(
				'html' => $this->label( $link, $flags, $names ),
				'link' => $link,
			);
			// The site tells the items apart: two sites can share a language.
			$classes = array_merge( array( 'apg-multisite-menu-item', 'apg-multisite-menu-item-' . sanitize_html_class( strtolower( $link['hreflang'] ) ), 'apg-multisite-site-' . (int) $link['site_id'] ), $classes );

			return array(
				'blockName'    => $name,
				'attrs'        => array(
					'label'     => $placeholder,
					'url'       => $link['url'],
					'kind'      => 'custom',
					'title'     => $link['name'],
					'className' => trim( implode( ' ', $classes ) . ' ' . $extra ),
				),
				'innerBlocks'  => $inner,
				'innerHTML'    => '',
				'innerContent' => array(),
			);
		};

		$parsed = array();
		if ( 'dropdown' === $layout ) {
			$children = array();
			$parent   = null;
			foreach ( $links as $link ) {
				if ( $link['current'] ) {
					$parent = $link;
				} else {
					$children[] = $item( 'core/navigation-link', $link, array() );
				}
			}
			if ( null === $parent ) {
				return '';
			}
			// Built after its children, but its placeholder is unique all the same.
			$parsed[] = $item( 'core/navigation-submenu', $parent, array( 'apg-multisite-menu-current' ), $children );
		} else {
			foreach ( $links as $link ) {
				if ( $link['current'] && 'no' === $options['switcher_current'] ) {
					continue;
				}
				$parsed[] = $item( 'core/navigation-link', $link, $link['current'] ? array( 'apg-multisite-menu-current' ) : array() );
			}
		}

		$context = $block instanceof WP_Block ? $block->context : array();
		$html    = '';
		foreach ( $parsed as $parsed_block ) {
			$html .= ( new WP_Block( $parsed_block, $context ) )->render();
		}

		return $this->finish_navigation_markup( $html, $labels, $context );
	}

	/**
	 * Puts the labels in place of their placeholders and gives the links their language, as the
	 * menu items of the classic menus have.
	 *
	 * @param string $html    Markup rendered by core.
	 * @param array  $labels  Placeholder => label markup and language link.
	 * @param array  $context Context of the navigation.
	 * @return string
	 */
	private function finish_navigation_markup( $html, array $labels, array $context ) {
		if ( '' === $html ) {
			return '';
		}

		$tags    = new WP_HTML_Tag_Processor( $html );
		$pending = null;
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( 'LI' === $tag ) {
				$pending = null;
				foreach ( $labels as $data ) {
					if ( $tags->has_class( 'apg-multisite-site-' . (int) $data['link']['site_id'] ) ) {
						$pending = $data['link'];
						break;
					}
				}
			} elseif ( null !== $pending && in_array( $tag, array( 'A', 'BUTTON' ), true ) && $tags->has_class( 'wp-block-navigation-item__content' ) ) {
				if ( 'A' === $tag ) {
					$tags->set_attribute( 'hreflang', $pending['hreflang'] );
					$tags->set_attribute( 'lang', $pending['hreflang'] );
					$tags->set_attribute( 'data-apg-multisite-lang', $pending['hreflang'] );
					if ( $pending['current'] ) {
						$tags->set_attribute( 'aria-current', 'page' );
					}
				}
				$pending = null;
			}
			// The submenu button reads its name from the label: plain text there.
			$aria = $tags->get_attribute( 'aria-label' );
			if ( is_string( $aria ) && false !== strpos( $aria, '%apg-multisite-' ) ) {
				$tags->set_attribute( 'aria-label', __( 'Languages', 'apg-multisite-suite' ) );
			}
		}
		$html = $tags->get_updated_html();

		$replace = array();
		foreach ( $labels as $placeholder => $data ) {
			$replace[ $placeholder ] = $data['html'];
		}
		$html = strtr( $html, $replace );

		// Core adds the directives of its submenus only for its own submenu block.
		if ( function_exists( 'block_core_navigation_add_directives_to_submenu' ) && false !== strpos( $html, 'has-child' ) && ( ! empty( $context['openSubmenusOnClick'] ) || ! empty( $context['showSubmenuIcon'] ) || 'click' === ( isset( $context['submenuVisibility'] ) ? $context['submenuVisibility'] : '' ) ) ) {
			$html = block_core_navigation_add_directives_to_submenu( new WP_HTML_Tag_Processor( $html ), $context );
			wp_enqueue_script_module( '@wordpress/block-library/navigation/view' );
		}

		return $html;
	}

	/**
	 * Choices as the block editor takes them.
	 *
	 * @param array $choices Value => label.
	 * @return array[] Each one: value, label.
	 */
	private static function choice_list( array $choices ) {
		$list = array();
		foreach ( $choices as $value => $label ) {
			$list[] = array(
				'value' => $value,
				'label' => $label,
			);
		}

		return $list;
	}

	/**
	 * Renders the block.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public function render_block( $attributes ) {
		$html = $this->render(
			array(
				'style' => isset( $attributes['style'] ) ? (string) $attributes['style'] : 'list',
				'flags' => ! empty( $attributes['flags'] ),
				'names' => isset( $attributes['names'] ) ? (string) $attributes['names'] : 'native',
			)
		);

		if ( '' === $html ) {
			return '';
		}

		return '<div ' . get_block_wrapper_attributes() . '>' . wp_kses( $html, self::allowed_html() ) . '</div>';
	}

	/**
	 * Registers the widget.
	 */
	public function register_widget() {
		register_widget( 'APG_Multisite_Switcher_Widget' );
	}

	/**
	 * Loads the switcher styles and, when it is on, the browser language redirect.
	 */
	public function enqueue_assets() {
		wp_enqueue_style( 'apg_multisite_selector' );

		$options = $this->get_options();
		$css     = self::color_css( $options['switcher_colors'] );
		if ( '' !== $css ) {
			wp_add_inline_style( 'apg_multisite_selector', $css );
		}

		if ( 'yes' !== $options['redirect'] ) {
			return;
		}

		$languages = array();
		foreach ( $this->get_links() as $link ) {
			$languages[] = array(
				'code' => $link['hreflang'],
				'url'  => $link['url'],
			);
		}

		wp_enqueue_script( 'apg_multisite_redireccion', APG_MULTISITE_URL . 'assets/js/redireccion.js', array(), apg_multisite_version_de( 'assets/js/redireccion.js' ), array( 'in_footer' => false ) );
		wp_localize_script(
			'apg_multisite_redireccion',
			'apg_multisite_redireccion',
			array(
				'languages' => $languages,
				'current'   => APG_Multisite_Languages::get( get_current_blog_id() )['hreflang'],
				'cookie'    => self::COOKIE,
				'redirect'  => is_front_page(),
				'path'      => defined( 'SUBDOMAIN_INSTALL' ) && SUBDOMAIN_INSTALL ? '/' : (string) wp_parse_url( network_home_url( '/' ), PHP_URL_PATH ),
			)
		);
	}

	/**
	 * Outputs the hreflang tags of the current page.
	 */
	public function output_hreflang() {
		$options = $this->get_options();

		if ( 'yes' !== $options['hreflang'] || is_search() || is_404() || is_paged() ) {
			return;
		}

		$links = wp_list_filter( $this->get_links(), array( 'missing' => false ) );

		// One URL per code: two sites with the same language would be an hreflang error. The
		// current site wins, then the first one in the language order.
		$unique = array();
		foreach ( $links as $link ) {
			$code = strtolower( $link['hreflang'] );
			if ( ! isset( $unique[ $code ] ) || $link['current'] ) {
				$unique[ $code ] = $link;
			}
		}
		$links = array_values( $unique );

		if ( count( $links ) < 2 ) {
			return;
		}

		// The canonical address of the page in its own language, where WordPress does not give
		// one (the home page and the archives) and no SEO plugin does it: every language is the
		// original of its own page, as the alternate links say.
		if ( ! is_singular() && 'no' !== $options['canonical'] && ! self::seo_plugin_active() ) {
			foreach ( $links as $link ) {
				if ( $link['current'] ) {
					printf( '<link rel="canonical" href="%s" />' . "\n", esc_url( $link['url'] ) );
				}
			}
		}

		foreach ( $links as $link ) {
			printf( '<link rel="alternate" hreflang="%1$s" href="%2$s" />' . "\n", esc_attr( $link['hreflang'] ), esc_url( $link['url'] ) );
			if ( (int) $options['x_default'] === $link['site_id'] ) {
				printf( '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n", esc_url( $link['url'] ) );
			}
		}
	}

	/**
	 * Whether an SEO plugin that prints its own canonical address is active.
	 *
	 * @return bool
	 */
	private static function seo_plugin_active() {
		$active = defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' ) || defined( 'SLIM_SEO_VER' );

		/**
		 * Filters whether an SEO plugin prints the canonical address, so this plugin does not.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $active Whether a known SEO plugin is active.
		 */
		return (bool) apply_filters( 'apg_multisite_seo_plugin_active', $active );
	}

	/**
	 * Adds the languages to the menus of the chosen locations.
	 *
	 * @param WP_Post[] $items Menu items, sorted.
	 * @param stdClass  $args  wp_nav_menu() arguments.
	 * @return WP_Post[]
	 */
	public function add_menu_items( $items, $args ) {
		$options  = $this->get_options();
		$location = isset( $args->theme_location ) ? (string) $args->theme_location : '';

		if ( '' === $location || ! in_array( $location, (array) $options['menu_locations'], true ) ) {
			return $items;
		}

		$links = $this->get_switcher_links();
		if ( count( $links ) < 2 ) {
			return $items;
		}

		$flags = 'yes' === $options['switcher_flags'];
		$names = self::parse_names( $options['switcher_names'] );
		$order = count( $items ) + 1;
		$id    = self::MENU_ID_BASE + count( $this->menu_items );

		if ( 'dropdown' === $options['menu_style'] ) {
			$parent = 0;
			foreach ( $links as $link ) {
				if ( $link['current'] ) {
					$parent  = ++$id;
					$items[] = $this->menu_item( $parent, 0, $link, $this->label( $link, $flags, $names ), $order++, array( 'menu-item-has-children', 'apg-multisite-menu-current' ) );
				}
			}
			foreach ( $links as $link ) {
				if ( ! $link['current'] ) {
					$items[] = $this->menu_item( ++$id, $parent, $link, $this->label( $link, $flags, $names ), $order++ );
				}
			}
		} else {
			foreach ( $links as $link ) {
				if ( $link['current'] && 'no' === $options['switcher_current'] ) {
					continue;
				}
				$items[] = $this->menu_item( ++$id, 0, $link, $this->label( $link, $flags, $names ), $order++, $link['current'] ? array( 'apg-multisite-menu-current' ) : array() );
			}
		}

		return $items;
	}

	/**
	 * Builds a virtual menu item.
	 *
	 * @param int    $id        Item ID.
	 * @param int    $parent_id Parent item ID.
	 * @param array  $link      Language link.
	 * @param string $title     Item label, escaped markup.
	 * @param int    $order     Menu order.
	 * @param array  $classes   Extra classes.
	 * @return WP_Post
	 */
	private function menu_item( $id, $parent_id, array $link, $title, $order, array $classes = array() ) {
		$this->menu_items[ $id ] = $link;

		$classes = array_merge(
			array( 'menu-item', 'menu-item-type-custom', 'menu-item-object-custom', 'apg-multisite-menu-item', 'apg-multisite-menu-item-' . sanitize_html_class( strtolower( $link['hreflang'] ) ) ),
			$classes
		);

		return new WP_Post(
			(object) array(
				'ID'                    => $id,
				'db_id'                 => $id,
				'post_type'             => 'nav_menu_item',
				'post_status'           => 'publish',
				'post_title'            => $link['name'],
				'post_name'             => 'apg-multisite-' . $id,
				'menu_item_parent'      => (string) $parent_id,
				'object_id'             => (string) $id,
				'object'                => 'custom',
				'type'                  => 'custom',
				'type_label'            => __( 'Language', 'apg-multisite-suite' ),
				'title'                 => $title,
				'url'                   => $link['url'],
				'target'                => '',
				'attr_title'            => $link['name'],
				'description'           => '',
				'classes'               => $classes,
				'xfn'                   => '',
				'menu_order'            => $order,
				'current'               => false,
				'current_item_ancestor' => false,
				'current_item_parent'   => false,
				'filter'                => 'raw',
			)
		);
	}

	/**
	 * Adds the language attributes to the links of the virtual menu items. The styles of the plugin
	 * select the links by these attributes and not by the classes of the item, because some themes
	 * rebuild their mobile menu with classes of their own, as Avada does.
	 *
	 * @param array   $atts Link attributes.
	 * @param WP_Post $item Menu item.
	 * @return array
	 */
	public function menu_link_attributes( $atts, $item ) {
		if ( isset( $item->ID, $this->menu_items[ (int) $item->ID ] ) ) {
			$link                            = $this->menu_items[ (int) $item->ID ];
			$atts['hreflang']                = $link['hreflang'];
			$atts['lang']                    = $link['hreflang'];
			$atts['data-apg-multisite-lang'] = $link['hreflang'];
			if ( $link['current'] ) {
				$atts['aria-current'] = 'page';
			}
		}

		return $atts;
	}
}
