<?php
/**
 * Content module.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns the linked sites into one multilingual site: each site is a language, every post, page or
 * term can be linked with its translations on the other sites, cloned to be translated or copied
 * from one site to another, and visitors get a language switcher and hreflang tags.
 */
class APG_Multisite_Content_Module extends APG_Multisite_Module {

	/**
	 * Fields where SEO plugins keep a canonical address set by hand (Yoast SEO, Rank Math,
	 * SEOPress, The SEO Framework, Slim SEO): never copied to a translation.
	 */
	const CANONICAL_META = array( '_yoast_wpseo_canonical', 'rank_math_canonical_url', '_seopress_robots_canonical', '_genesis_canonical_uri', 'slim_seo_canonical' );

	/**
	 * Site option with the linked objects whose URL must be computed on this site.
	 */
	const PENDING_OPTION = 'apg_multisite_pending_urls';

	/**
	 * Site option with the progress of a full URL refresh of this site.
	 */
	const REFRESH_OPTION = 'apg_multisite_refresh_urls';

	/**
	 * AJAX action, and nonce action, of the switcher preview.
	 */
	const PREVIEW_ACTION = 'apg_multisite_switcher_preview';

	/**
	 * AJAX action, and nonce action, of the search of custom field names.
	 */
	const META_ACTION = 'apg_multisite_meta_keys';

	/**
	 * {@inheritDoc}
	 */
	public function get_id() {
		return 'content';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name() {
		return __( 'Content', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description() {
		$description = __( 'One language per site: link every post, page or term with its translations, duplicate content to translate it, and add a language switcher and hreflang tags.', 'apg-multisite-suite' );
		return $description;
	}

	/**
	 * {@inheritDoc}
	 */
	public function uses_relationships() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_relationships_help() {
		return __( 'Choose which sites are translations of each other (both ways): they appear in the translation box of the editor, in the language switcher and in the hreflang tags. Copying content to another site works between any sites, linked or not.', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_defaults() {
		return array(
			'post_types'       => array( 'post', 'page' ),
			'status'           => 'draft',
			'hreflang'         => 'yes',
			'canonical'        => 'yes',
			'x_default'        => 0,
			'menu_locations'   => array(),
			'menu_style'       => 'dropdown',
			'switcher_flags'   => 'yes',
			'switcher_style'   => 'dropdown',
			'switcher_footer'  => '',
			'switcher_names'   => 'native',
			'switcher_current' => 'yes',
			'switcher_missing' => 'home',
			'switcher_colors'  => array(),
			'redirect'         => 'no',
			'meta_ignore'      => array(),
			'meta_translate'   => array(),
		);
	}


	/**
	 * {@inheritDoc}
	 */
	public function get_sections() {
		$sections = array(
			'settings'  => __( 'Settings', 'apg-multisite-suite' ),
			'languages' => __( 'Languages', 'apg-multisite-suite' ),
			'switcher'  => __( 'Language switcher', 'apg-multisite-suite' ),
			'fields'    => __( 'Custom fields', 'apg-multisite-suite' ),
			'machine'   => __( 'Machine translation', 'apg-multisite-suite' ),
		);

		return $sections;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return bool
	 */
	public function section_has_form( $section ) {
		// The converter has its own form, and a tool button.
		return ! in_array( $section, array( 'convert', 'translate' ), true );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return string
	 */
	public function get_submit_label( $section ) {
		// Comments and mirrored content prints its Save Changes itself, above its tool.
		return 'sync' === $section ? '' : parent::get_submit_label( $section );
	}

	/**
	 * Post types that can be linked and cloned.
	 *
	 * @return string[]
	 */
	public static function get_post_types() {
		$module  = APG_Multisite::instance()->get_module( 'content' );
		$options = $module ? $module->get_options() : array( 'post_types' => array() );

		/**
		 * Filters the post types the Content module links and clones.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $post_types Post type slugs.
		 */
		return array_values( array_unique( (array) apply_filters( 'apg_multisite_content_post_types', (array) $options['post_types'] ) ) );
	}

	/**
	 * Types that are records of what happened on a site, not content: orders, refunds,
	 * subscriptions, withdrawals and scheduled actions. Everything else that can be edited is
	 * offered, whatever theme or plugin registers it.
	 */
	const NOT_CONTENT = array( 'shop_order', 'shop_order_placehold', 'shop_order_refund', 'shop_subscription', 'scheduled-action', 'apg_withdrawal' );

	/**
	 * Types of WordPress that are edited without being public or having a screen of their own:
	 * the templates and template parts of block themes.
	 */
	const EDITED_ELSEWHERE = array( 'wp_template', 'wp_template_part' );

	/**
	 * File that registered each post type in this request: where it comes from.
	 *
	 * @var array Post type => file.
	 */
	private static $origins = array();

	/**
	 * Notes the file that registers a post type: the first one of the call that is not part of
	 * WordPress. Only in the administration, where the settings are shown.
	 *
	 * @param string $post_type Post type.
	 */
	public static function note_origin( $post_type ) {
		$core = array( self::real( ABSPATH . WPINC ) . '/', self::real( ABSPATH . 'wp-admin' ) . '/' );
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- WordPress does not keep who registers a post type.
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$file = self::real( $frame['file'] );
			if ( 0 !== strpos( $file, $core[0] ) && 0 !== strpos( $file, $core[1] ) ) {
				self::$origins[ (string) $post_type ] = $file;
				return;
			}
		}
	}

	/**
	 * A path with its links resolved and its separators as WordPress writes them: the files of
	 * a call come resolved, the folders of WordPress may not (a site deployed through a link).
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function real( $path ) {
		$real = realpath( $path );
		return untrailingslashit( wp_normalize_path( false !== $real ? $real : $path ) );
	}

	/**
	 * Where a post type comes from, as a group of the selectors: WordPress, a theme, a plugin.
	 *
	 * @param WP_Post_Type $post_type Post type.
	 * @return array Order key (0 WordPress, 1 theme, 2 plugin, 3 other) and label.
	 */
	private static function origin_of( $post_type ) {
		if ( $post_type->_builtin ) {
			return array( 0, 'WordPress' );
		}
		$file = isset( self::$origins[ $post_type->name ] ) ? self::$origins[ $post_type->name ] : '';
		if ( '' === $file ) {
			return array( 3, __( 'Others', 'apg-multisite-suite' ) );
		}

		$themes = self::real( get_theme_root() ) . '/';
		if ( 0 === strpos( $file, $themes ) ) {
			$folder = strtok( substr( $file, strlen( $themes ) ), '/' );
			$theme  = wp_get_theme( $folder );
			/* translators: %s: theme name. */
			return array( 1, sprintf( __( 'Theme: %s', 'apg-multisite-suite' ), $theme->exists() ? $theme->get( 'Name' ) : $folder ) );
		}

		foreach ( array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR ) as $folder_root ) {
			$root = self::real( $folder_root ) . '/';
			if ( 0 !== strpos( $file, $root ) ) {
				continue;
			}
			$relative = substr( $file, strlen( $root ) );
			$folder   = strtok( $relative, '/' );
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( WPMU_PLUGIN_DIR === $folder_root ? get_mu_plugins() : get_plugins() as $plugin => $data ) {
				if ( $plugin === $relative || 0 === strpos( $plugin, $folder . '/' ) ) {
					return array( 2, $data['Name'] );
				}
			}
			return array( 2, $folder );
		}

		return array( 3, __( 'Others', 'apg-multisite-suite' ) );
	}

	/**
	 * Post types offered in the settings, grouped by where they come from (WordPress, the theme,
	 * every plugin), each group sorted by name: group => ( slug => label ).
	 *
	 * @param string[] $without Post types left out.
	 * @return array
	 */
	private function get_post_type_groups( array $without = array() ) {
		$groups = array();
		foreach ( self::editable_post_types() as $post_type ) {
			if ( in_array( $post_type->name, $without, true ) ) {
				continue;
			}
			list( $order, $group )                            = self::origin_of( $post_type );
			$groups[ $order . $group ][0]                     = $group;
			$groups[ $order . $group ][1][ $post_type->name ] = $post_type->labels->name . ' (' . $post_type->name . ')';
		}
		ksort( $groups, SORT_NATURAL | SORT_FLAG_CASE );

		$choices = array();
		foreach ( $groups as $group ) {
			// Two origins with the same name (two plugins called alike) share their group.
			$choices[ $group[0] ] = isset( $choices[ $group[0] ] ) ? $choices[ $group[0] ] + $group[1] : $group[1];
			asort( $choices[ $group[0] ], SORT_NATURAL | SORT_FLAG_CASE );
		}
		return $choices;
	}

	/**
	 * Every content type that can be edited, from WordPress, the theme or any plugin: the public
	 * ones, those with an edit screen (layouts, sections and forms of Avada, patterns, field
	 * groups…) and the templates of block themes. Not the media library, which the Media module
	 * shares, nor the records of NOT_CONTENT.
	 *
	 * @return WP_Post_Type[]
	 */
	private static function editable_post_types() {
		/**
		 * Filters the content types that are never offered: records, not content.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $types Post type slugs.
		 */
		$excluded = (array) apply_filters( 'apg_multisite_not_content_types', self::NOT_CONTENT );
		$types    = array();
		foreach ( get_post_types( array(), 'objects' ) as $post_type ) {
			$editable = $post_type->public || $post_type->show_ui || in_array( $post_type->name, self::EDITED_ELSEWHERE, true );
			if ( $editable && 'attachment' !== $post_type->name && ! in_array( $post_type->name, $excluded, true ) ) {
				$types[] = $post_type;
			}
		}
		return $types;
	}

	/**
	 * Content types a clone links with its original: every editable one, translated in the
	 * settings or not yet, so ticking a type later finds its content already linked. Product
	 * variations go with their products.
	 *
	 * @return string[]
	 */
	public static function linkable_post_types() {
		$types = wp_list_pluck( self::editable_post_types(), 'name' );
		if ( in_array( 'product', $types, true ) ) {
			$types[] = 'product_variation';
		}
		return array_values( array_unique( array_merge( $types, self::get_post_types() ) ) );
	}

	/**
	 * Sites of the language group of a site: the site itself and the sites linked with it, ordered
	 * as set in the Languages section.
	 *
	 * @param int $site_id Site ID.
	 * @return int[]
	 */
	public static function get_language_sites( $site_id ) {
		$sites = array_merge( array( (int) $site_id ), APG_Multisite_Network::instance()->get_linked( 'content', $site_id ) );

		usort(
			$sites,
			function ( $a, $b ) {
				$order_a = APG_Multisite_Languages::get( $a )['order'];
				$order_b = APG_Multisite_Languages::get( $b )['order'];
				return $order_a === $order_b ? $a - $b : $order_a - $order_b;
			}
		);

		return $sites;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function render_section( $section ) {
		switch ( $section ) {
			case 'languages':
				$this->render_languages();
				break;
			case 'switcher':
				$this->render_switcher();
				break;
			case 'fields':
				$this->render_fields();
				break;
			case 'machine':
				APG_Multisite_MT_Admin::render();
				break;
			default:
				$this->render_settings();
		}
	}

	/**
	 * Settings section.
	 */
	private function render_settings() {
		$sites = array( 0 => __( 'None', 'apg-multisite-suite' ) );
		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			$sites[ $site_id ] = APG_Multisite_Network::instance()->get_site_label( $site_id );
		}
		?>
		<h2><?php esc_html_e( 'Content settings', 'apg-multisite-suite' ); ?></h2>
		<?php
		$intro       = __( 'Every linked site is a language. The editor of the content types below gets a Translations box to link and duplicate content between sites, and their lists get a column with the state of every translation.', 'apg-multisite-suite' );
		$status_help = __( 'Content duplicated to be translated is created with this status.', 'apg-multisite-suite' );
		?>
		<p><?php echo esc_html( $intro ); ?></p>
		<table class="form-table apg-multisite-table" role="presentation">
			<?php
			$this->render_checklist_row( 'post_types', __( 'Content types', 'apg-multisite-suite' ), $this->get_post_type_groups(), __( 'Their categories, tags and other public taxonomies are linked too.', 'apg-multisite-suite' ) );
			$this->render_select_row(
				'status',
				__( 'Status of the duplicates', 'apg-multisite-suite' ),
				array(
					'draft' => __( 'Draft', 'apg-multisite-suite' ),
					'same'  => __( 'The same status as the original', 'apg-multisite-suite' ),
				),
				$status_help
			);
			$this->render_checkbox_row( 'hreflang', __( 'Add hreflang tags', 'apg-multisite-suite' ), __( 'Tells search engines which page is the translation of which, so each visitor finds the page in their language.', 'apg-multisite-suite' ) );
			$this->render_checkbox_row( 'canonical', __( 'Add the canonical address', 'apg-multisite-suite' ), __( 'On the home page and the archives, next to the hreflang tags, when no known SEO plugin (Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework, Slim SEO) prints it. Uncheck it if your theme or another plugin already prints one.', 'apg-multisite-suite' ) );
			$this->render_select_row( 'x_default', __( 'Default language (x-default)', 'apg-multisite-suite' ), $sites, __( 'The version for visitors whose language has no site.', 'apg-multisite-suite' ) );
			$this->render_checkbox_row( 'redirect', __( 'Browser language redirect', 'apg-multisite-suite' ), __( 'On their first visit to the home page, visitors go to the site in the language of their browser. Done in the browser, so it works with page caching; search engines are never redirected.', 'apg-multisite-suite' ) );
			?>
		</table>
		<?php
	}

	/**
	 * Custom fields section: what is never copied and what stays the same in every translation.
	 */
	private function render_fields() {
		$options    = $this->get_options();
		$attributes = array(
			'data-ajax-action' => self::META_ACTION,
			'data-nonce'       => wp_create_nonce( self::META_ACTION ),
			'data-tags'        => 'any',
		);
		?>
		<h2><?php esc_html_e( 'Custom fields', 'apg-multisite-suite' ); ?></h2>
		<?php
		$intro       = __( 'A duplicate to translate copies every custom field of the original. Some must not travel: identifiers of other systems, statistics, fields that only make sense on one site.', 'apg-multisite-suite' );
		$ignore_help = __( 'These fields are left out when content is duplicated. A name ending with * covers every field that starts with it.', 'apg-multisite-suite' );
		?>
		<p><?php echo esc_html( $intro ); ?></p>
		<table class="form-table apg-multisite-table" role="presentation">
			<?php
			$this->render_multiselect_row(
				'meta_ignore',
				__( 'Never copy', 'apg-multisite-suite' ),
				$options['meta_ignore'] ? array_combine( (array) $options['meta_ignore'], (array) $options['meta_ignore'] ) : array(),
				$ignore_help,
				__( 'Type to search a field…', 'apg-multisite-suite' ),
				$attributes
			);
			$this->render_multiselect_row(
				'meta_translate',
				__( 'Translate by machine', 'apg-multisite-suite' ),
				$options['meta_translate'] ? array_combine( (array) $options['meta_translate'], (array) $options['meta_translate'] ) : array(),
				__( 'Fields with text that machine translation translates, besides the title, the excerpt, the content, the SEO fields of Yoast SEO, Rank Math, SEOPress and All in One SEO, and the data of the page builders. A name ending with * covers every field that starts with it.', 'apg-multisite-suite' ),
				__( 'Type to search a field…', 'apg-multisite-suite' ),
				$attributes
			);
			?>
		</table>
		<?php
	}


	/**
	 * Searches the names of the custom fields of the main site, for the selectors of the Custom
	 * fields section. AJAX, answers as SelectWoo expects.
	 */
	public function search_meta_keys() {
		APG_Multisite_Settings::check_ajax_request( self::META_ACTION, 'manage_network_options', false );
		global $wpdb;

		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by check_ajax_request().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Names of the fields, read on demand.
		$keys = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s ORDER BY meta_key LIMIT 30", '%' . $wpdb->esc_like( $term ) . '%' ) );

		wp_send_json(
			array(
				'results' => array_map(
					function ( $key ) {
						return array(
							'id'   => $key,
							'text' => $key,
						);
					},
					$keys
				),
			)
		);
	}

	/**
	 * Whether a field name matches a list of names, where a name ending with * is a prefix.
	 *
	 * @param string   $key   Field name.
	 * @param string[] $names Names.
	 * @return bool
	 */
	public static function matches_field( $key, array $names ) {
		foreach ( $names as $name ) {
			if ( '' === $name ) {
				continue;
			}
			if ( '*' === substr( $name, -1 ) ? 0 === strpos( (string) $key, substr( $name, 0, -1 ) ) : (string) $key === $name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Leaves out of a duplicate or a copy the fields that are never copied.
	 *
	 * @param mixed  $value Value of the field, null to leave it out.
	 * @param string $key   Field name.
	 * @return mixed
	 */
	public function skip_ignored_field( $value, $key ) {
		// The canonical address set by hand in an SEO plugin belongs to the original: copied to a
		// translation, it would tell search engines that the translation is the original page.
		if ( in_array( (string) $key, self::CANONICAL_META, true ) ) {
			return null;
		}

		return self::matches_field( $key, (array) $this->get_options()['meta_ignore'] ) ? null : $value;
	}


	/**
	 * Languages section: one row per site.
	 */
	private function render_languages() {
		$network = APG_Multisite_Network::instance();
		$locales = APG_Multisite_Languages::get_locale_choices();
		$flags   = APG_Multisite_Languages::get_flags();
		?>
		<h2><?php esc_html_e( 'Languages', 'apg-multisite-suite' ); ?></h2>
		<p><?php esc_html_e( 'The language of every site. By default it is the site language set in its General Settings; change it here only if the content of the site is in another language.', 'apg-multisite-suite' ); ?></p>
		<?php
		$repeated = array();
		foreach ( $network->get_site_ids() as $site_id ) {
			$code = strtolower( APG_Multisite_Languages::get( $site_id )['hreflang'] );
			foreach ( $network->get_linked( 'content', $site_id ) as $other ) {
				if ( $other > $site_id && strtolower( APG_Multisite_Languages::get( $other )['hreflang'] ) === $code ) {
					$repeated[ $code ][] = $network->get_site_label( $site_id );
					$repeated[ $code ][] = $network->get_site_label( $other );
				}
			}
		}
		foreach ( $repeated as $code => $labels ) {
			wp_admin_notice(
				esc_html(
					sprintf(
					/* translators: 1: hreflang code, 2: list of sites. */
					__( 'These linked sites share the hreflang code %1$s: %2$s. Search engines need one URL per code, so only one of them gets the hreflang tag; give each site its own code (es-ES, es-MX…) if they target different countries.', 'apg-multisite-suite' ),
					$code,
					implode( ', ', array_unique( $labels ) )
					)
				),
				array(
					'type'               => 'warning',
					'additional_classes' => array( 'inline' ),
				)
			);
		}
		?>
		<div class="apg-multisite-table-scroll">
		<table class="widefat striped apg-multisite-languages">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Site', 'apg-multisite-suite' ); ?></th>
					<th><?php esc_html_e( 'Language', 'apg-multisite-suite' ); ?></th>
					<th><?php esc_html_e( 'hreflang code', 'apg-multisite-suite' ); ?></th>
					<th><?php esc_html_e( 'Name in the switcher', 'apg-multisite-suite' ); ?></th>
					<th><?php esc_html_e( 'Flag', 'apg-multisite-suite' ); ?></th>
					<th><?php esc_html_e( 'Custom flag URL', 'apg-multisite-suite' ); ?></th>
					<th><?php esc_html_e( 'Order', 'apg-multisite-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $network->get_site_ids() as $site_id ) : ?>
					<?php
					$language = APG_Multisite_Languages::get( $site_id );
					$stored   = APG_Multisite_Languages::get_stored( $site_id );
					$name     = 'apg_multisite_settings[languages][' . $site_id . ']';
					?>
					<tr>
						<th scope="row"><?php echo esc_html( $network->get_site_label( $site_id ) ); ?></th>
						<td>
							<select name="<?php echo esc_attr( $name . '[locale]' ); ?>" class="apg-multisite-select" aria-label="<?php esc_attr_e( 'Language', 'apg-multisite-suite' ); ?>">
								<option value="">
									<?php
									/* translators: %s: locale of the site. */
									echo esc_html( sprintf( __( 'Site language (%s)', 'apg-multisite-suite' ), APG_Multisite_Languages::get_site_locale( $site_id ) ) );
									?>
								</option>
								<?php foreach ( $locales as $locale => $label ) : ?>
									<option value="<?php echo esc_attr( $locale ); ?>" <?php selected( $stored['locale'], $locale ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td><input type="text" class="small-text" name="<?php echo esc_attr( $name . '[hreflang]' ); ?>" value="<?php echo esc_attr( $stored['hreflang'] ); ?>" placeholder="<?php echo esc_attr( APG_Multisite_Languages::locale_to_hreflang( $language['locale'] ) ); ?>" aria-label="<?php esc_attr_e( 'hreflang code', 'apg-multisite-suite' ); ?>" /></td>
						<td><input type="text" class="regular-text" name="<?php echo esc_attr( $name . '[name]' ); ?>" value="<?php echo esc_attr( $stored['name'] ); ?>" placeholder="<?php echo esc_attr( APG_Multisite_Languages::locale_defaults( $language['locale'] )['name'] ); ?>" aria-label="<?php esc_attr_e( 'Name in the switcher', 'apg-multisite-suite' ); ?>" /></td>
						<td>
							<?php
							// selectores.js builds the flag of every option from data-flag-base and its value
							// (data-flag for the default one): one address for the list, not one per option.
							$default_flag = APG_Multisite_Languages::locale_defaults( $language['locale'] )['flag'];
							?>
							<div class="apg-multisite-flag-field">
							<img class="apg-multisite-flag-preview" src="<?php echo esc_url( $language['flag_url'] ); ?>" alt="" />
							<select name="<?php echo esc_attr( $name . '[flag]' ); ?>" class="apg-multisite-select apg-multisite-flag-select" data-auto-width="1" data-flag-base="<?php echo esc_url( APG_MULTISITE_URL . 'assets/images/banderas/' ); ?>" aria-label="<?php esc_attr_e( 'Flag', 'apg-multisite-suite' ); ?>">
								<option value="" data-flag="<?php echo esc_attr( $default_flag ); ?>"><?php esc_html_e( 'Default', 'apg-multisite-suite' ); ?></option>
								<?php foreach ( $flags as $flag ) : ?>
									<option value="<?php echo esc_attr( $flag ); ?>" <?php selected( $stored['flag'], $flag ); ?>><?php echo esc_html( strtoupper( $flag ) ); ?></option>
								<?php endforeach; ?>
							</select>
							</div>
						</td>
						<td><input type="url" class="regular-text" name="<?php echo esc_attr( $name . '[flag_url]' ); ?>" value="<?php echo esc_attr( $stored['flag_url'] ); ?>" aria-label="<?php esc_attr_e( 'Custom flag URL', 'apg-multisite-suite' ); ?>" /></td>
						<td><input type="number" class="small-text" min="0" step="1" name="<?php echo esc_attr( $name . '[order]' ); ?>" value="<?php echo esc_attr( (string) $stored['order'] ); ?>" aria-label="<?php esc_attr_e( 'Order', 'apg-multisite-suite' ); ?>" /></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * Language switcher section.
	 */
	private function render_switcher() {
		?>
		<h2><?php esc_html_e( 'Language switcher', 'apg-multisite-suite' ); ?></h2>
		<p><?php esc_html_e( 'The switcher links every page with its translations. Add it to the menus below, or anywhere else with the “Language switcher” block, the “Language switcher” widget, this shortcode or this function of PHP:', 'apg-multisite-suite' ); ?></p>
		<?php
		foreach ( array(
			'apg_multisite_switcher_shortcode' => '[apg_multisite_language_switcher]',
			'apg_multisite_switcher_function'  => '<?php apg_multisite_language_switcher(); ?>',
		) as $code_id => $code ) :
			?>
			<pre class="apg-multisite-code"><code id="<?php echo esc_attr( $code_id ); ?>"><?php echo esc_html( $code ); ?></code></pre>
			<p><button type="button" class="button apg-multisite-copy" data-target="<?php echo esc_attr( $code_id ); ?>"><?php esc_html_e( 'Copy', 'apg-multisite-suite' ); ?></button></p>
			<?php
		endforeach;
		?>
		<table class="form-table apg-multisite-table" role="presentation">
			<?php
			$this->render_multiselect_row( 'menu_locations', __( 'Add it to the menus', 'apg-multisite-suite' ), $this->get_menu_location_choices(), __( 'Menu locations of the themes of the linked sites. The menu assigned to each location gets the languages at the end.', 'apg-multisite-suite' ), __( 'Choose menus…', 'apg-multisite-suite' ) );
			$block_note = APG_Multisite_Switcher::block_theme_menus_note();
			if ( '' !== $block_note ) :
				?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Block themes', 'apg-multisite-suite' ); ?></th>
					<td><p class="description"><?php echo esc_html( $block_note ); ?></p></td>
				</tr>
				<?php
			endif;
			$this->render_select_row(
				'menu_style',
				__( 'Style in the menus', 'apg-multisite-suite' ),
				array(
					'dropdown' => __( 'Current language with a submenu of the others', 'apg-multisite-suite' ),
					'inline'   => __( 'Every language as a menu item', 'apg-multisite-suite' ),
				)
			);
			$this->render_select_row(
				'switcher_footer',
				__( 'At the end of every page', 'apg-multisite-suite' ),
				array_merge( array( '' => __( 'Do not show it', 'apg-multisite-suite' ) ), APG_Multisite_Switcher::style_choices() ),
				__( 'The switcher in the footer of the website, under the content of the theme, with the style chosen here.', 'apg-multisite-suite' )
			);
			$this->render_select_row(
				'switcher_style',
				__( 'Style of the shortcode and the function', 'apg-multisite-suite' ),
				APG_Multisite_Switcher::style_choices(),
				__( 'For the shortcode without a style of its own and for the function. The block and the widget choose theirs in their own settings.', 'apg-multisite-suite' )
			);
			$options = $this->get_options();
			$names   = APG_Multisite_Switcher::parse_names( $options['switcher_names'] );
			?>
			<tr>
				<th scope="row"><?php esc_html_e( 'What each language shows', 'apg-multisite-suite' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'What each language shows', 'apg-multisite-suite' ); ?></legend>
						<label><input type="checkbox" id="<?php echo esc_attr( $this->field_id( 'switcher_flags' ) ); ?>" name="<?php echo esc_attr( $this->field_name( 'switcher_flags' ) ); ?>" value="yes" <?php checked( $options['switcher_flags'], 'yes' ); ?> /> <?php esc_html_e( 'Flag', 'apg-multisite-suite' ); ?></label><br />
						<?php
						foreach ( $this->get_name_choices() as $name => $name_label ) :
							?>
							<label><input type="checkbox" class="apg-multisite-switcher-name" id="<?php echo esc_attr( $this->field_id( 'switcher_name_' . $name ) ); ?>" name="<?php echo esc_attr( $this->field_name( 'switcher_name_' . $name ) ); ?>" value="yes" <?php checked( in_array( $name, $names, true ) ); ?> /> <?php echo esc_html( $name_label ); ?></label><br />
						<?php endforeach; ?>
						<label><input type="checkbox" id="<?php echo esc_attr( $this->field_id( 'switcher_current' ) ); ?>" name="<?php echo esc_attr( $this->field_name( 'switcher_current' ) ); ?>" value="yes" <?php checked( $options['switcher_current'], 'yes' ); ?> /> <?php esc_html_e( 'Include the current language when every language is a menu item', 'apg-multisite-suite' ); ?></label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'The native name and the name in the current language together read like “Español (Spanish)”, and only once when they are the same.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<?php
			$this->render_select_row(
				'switcher_missing',
				__( 'Languages without translation', 'apg-multisite-suite' ),
				array(
					'home' => __( 'Link to the home page of that language', 'apg-multisite-suite' ),
					'hide' => __( 'Hide them', 'apg-multisite-suite' ),
				)
			);
			?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Colours', 'apg-multisite-suite' ); ?></th>
				<td>
					<table class="widefat striped apg-multisite-switcher-colors">
						<thead>
							<tr>
								<td></td>
								<th scope="col"><?php esc_html_e( 'Text', 'apg-multisite-suite' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Text on hover', 'apg-multisite-suite' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Background', 'apg-multisite-suite' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Background on hover', 'apg-multisite-suite' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							$rows = array(
								'current' => __( 'Current language', 'apg-multisite-suite' ),
								'other'   => __( 'Other languages and submenu', 'apg-multisite-suite' ),
							);
							foreach ( $rows as $row => $row_label ) :
								?>
								<tr>
									<th scope="row"><?php echo esc_html( $row_label ); ?></th>
									<?php
									foreach ( array( 'text', 'text_hover', 'bg', 'bg_hover' ) as $part ) :
										$key   = $row . '_' . $part;
										$value = isset( $options['switcher_colors'][ $key ] ) ? (string) $options['switcher_colors'][ $key ] : '';
										?>
										<td><input type="text" class="apg-multisite-color" data-key="<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $this->field_name( 'switcher_colors' ) . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( $value ); ?>" aria-label="<?php echo esc_attr( $row_label ); ?>" /></td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p class="description"><?php esc_html_e( 'Leave a colour empty and the switcher takes the one of the menu it is in, in each theme and in each menu, also in the submenu that opens. Choose one only to change it.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Preview', 'apg-multisite-suite' ); ?></th>
				<td>
					<div id="apg-multisite-switcher-preview" class="apg-multisite-switcher-preview" aria-live="polite">
						<?php echo wp_kses( $this->preview_markup( array( $options['menu_style'], $options['switcher_style'], $options['switcher_footer'] ), 'yes' === $options['switcher_flags'], $options['switcher_names'], $options['switcher_missing'], 'no' !== $options['switcher_current'] ), self::preview_html() ); ?>
					</div>
					<p class="description"><?php esc_html_e( 'It changes as you change the settings above. The last language plays an untranslated page. On the website the switcher takes the fonts and colours of your theme.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Names a language can show in the switcher, as in WPML, plus its code.
	 *
	 * @return array Name => label.
	 */
	private function get_name_choices() {
		return array(
			'native'     => __( 'Native language name (Español, English…)', 'apg-multisite-suite' ),
			'translated' => __( 'Language name in the current language (Spanish, English… on an English page)', 'apg-multisite-suite' ),
			'code'       => __( 'Language code (ES, EN…)', 'apg-multisite-suite' ),
		);
	}

	/**
	 * Colours of the switcher from the submitted input: only valid hexadecimal colours.
	 *
	 * @param mixed $input Submitted colours, by key.
	 * @return array
	 */
	public static function read_colors( $input ) {
		$colors = array();
		foreach ( APG_Multisite_Switcher::COLOR_KEYS as $key ) {
			$color = is_array( $input ) && isset( $input[ $key ] ) ? sanitize_hex_color( trim( (string) $input[ $key ] ) ) : '';
			if ( $color ) {
				$colors[ $key ] = $color;
			}
		}

		return $colors;
	}

	/**
	 * Menu locations offered in the settings: the locations registered by the theme of this
	 * request and those that have a menu on any linked site, as slug => label.
	 *
	 * @return array
	 */
	private function get_menu_location_choices() {
		$choices = get_registered_nav_menus();

		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			$stylesheet = (string) get_blog_option( $site_id, 'stylesheet', '' );
			$mods       = get_blog_option( $site_id, 'theme_mods_' . $stylesheet, array() );
			if ( is_array( $mods ) && ! empty( $mods['nav_menu_locations'] ) && is_array( $mods['nav_menu_locations'] ) ) {
				foreach ( array_keys( $mods['nav_menu_locations'] ) as $location ) {
					if ( ! isset( $choices[ $location ] ) ) {
						$choices[ $location ] = $location;
					}
				}
			}
		}

		foreach ( $choices as $slug => $label ) {
			$choices[ $slug ] = $label === $slug ? $slug : $label . ' (' . $slug . ')';
		}

		return $choices;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @param array  $input   Submitted values, already unslashed and sanitized as text.
	 * @param array  $options Current module settings.
	 * @return array|string
	 */
	public function sanitize_section( $section, array $input, array $options ) {
		switch ( $section ) {
			case 'machine':
				// Its own option, apart from these settings: the keys never travel in an export.
				return APG_Multisite_MT::save( isset( $input['mt'] ) && is_array( $input['mt'] ) ? $input['mt'] : array() );

			case 'languages':
				APG_Multisite_Languages::save( isset( $input['languages'] ) && is_array( $input['languages'] ) ? $input['languages'] : array() );
				break;

			case 'fields':
				$keys = array( 'meta_ignore', 'meta_translate' );
				foreach ( $keys as $key ) {
					$names           = isset( $input[ $key ] ) ? array_map( 'trim', (array) $input[ $key ] ) : array();
					$options[ $key ] = array_values(
						array_unique(
							array_filter(
								$names,
								function ( $name ) {
									return (bool) preg_match( '/^[A-Za-z0-9_\-.]+\*?$/', $name );
								}
							)
						)
					);
				}
				break;


			case 'switcher':
				$options['menu_locations']  = $this->input_list_keeping( $input, 'menu_locations', array_keys( $this->get_menu_location_choices() ), $options );
				$options['menu_style']      = $this->input_choice( $input, 'menu_style', array( 'dropdown', 'inline' ), 'dropdown' );
				$options['switcher_style']  = $this->input_choice( $input, 'switcher_style', array_keys( APG_Multisite_Switcher::style_choices() ), 'dropdown' );
				$options['switcher_footer'] = $this->input_choice( $input, 'switcher_footer', array_merge( array( '' ), array_keys( APG_Multisite_Switcher::style_choices() ) ), '' );
				$options['switcher_flags']  = $this->input_yes_no( $input, 'switcher_flags' );
				$names                      = array();
				foreach ( array_keys( $this->get_name_choices() ) as $name ) {
					if ( 'yes' === $this->input_yes_no( $input, 'switcher_name_' . $name ) ) {
						$names[] = $name;
					}
				}
				$options['switcher_names']   = $names ? implode( ',', $names ) : 'none';
				$options['switcher_current'] = $this->input_yes_no( $input, 'switcher_current' );
				$options['switcher_missing'] = $this->input_choice( $input, 'switcher_missing', array( 'home', 'hide' ), 'home' );
				$options['switcher_colors']  = self::read_colors( isset( $input['switcher_colors'] ) ? $input['switcher_colors'] : array() );
				break;

			default:
				$options['post_types'] = $this->input_list_keeping( $input, 'post_types', wp_list_pluck( self::editable_post_types(), 'name' ), $options );
				$options['status']     = $this->input_choice( $input, 'status', array( 'draft', 'same' ), 'draft' );
				$options['hreflang']   = $this->input_yes_no( $input, 'hreflang' );
				$options['canonical']  = $this->input_yes_no( $input, 'canonical' );
				$options['x_default']  = (int) $this->input_choice( $input, 'x_default', array_merge( array( 0 ), APG_Multisite_Network::instance()->get_site_ids() ), '0' );
				$options['redirect']   = $this->input_yes_no( $input, 'redirect' );
		}

		return $options;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		// Where every post type comes from, for the groups of the selectors of the settings.
		if ( is_network_admin() ) {
			add_action( 'registered_post_type', array( __CLASS__, 'note_origin' ) );
		}

		// Also when the module does not boot: no tool of the plugin copies a canonical address.
		add_filter( 'apg_multisite_clone_meta', array( $this, 'skip_ignored_field' ), 20, 2 );
		APG_Multisite_Content_Admin::instance()->register();
		add_action( 'wp_ajax_' . self::PREVIEW_ACTION, array( $this, 'switcher_preview' ) );
		add_action( 'wp_ajax_' . self::META_ACTION, array( $this, 'search_meta_keys' ) );
		APG_Multisite_Translate_Site::register();
		add_filter( 'apg_multisite_settings_notices', array( 'APG_Multisite_MT', 'notices' ) );
		APG_Multisite_MT_Queue::register();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function enqueue_settings_assets( $section ) {
		if ( 'machine' === $section ) {
			wp_enqueue_script( 'apg_multisite_traduccion_ajustes', APG_MULTISITE_URL . 'assets/js/traduccion-ajustes.js', array( 'jquery' ), apg_multisite_version_de( 'assets/js/traduccion-ajustes.js' ), true );
			return;
		}
		if ( 'switcher' !== $section ) {
			return;
		}

		if ( ! wp_style_is( 'apg_multisite_selector', 'registered' ) ) {
			wp_register_style( 'apg_multisite_selector', APG_MULTISITE_URL . 'assets/css/selector.css', array(), apg_multisite_version_de( 'assets/css/selector.css' ) );
		}
		wp_enqueue_style( 'apg_multisite_selector' );
		wp_enqueue_style( 'wp-color-picker' );
		$css = APG_Multisite_Switcher::color_css( $this->get_options()['switcher_colors'], '#apg-multisite-switcher-preview' );
		if ( '' !== $css ) {
			wp_add_inline_style( 'apg_multisite_selector', $css );
		}
		wp_enqueue_script( 'apg_multisite_vista_previa', APG_MULTISITE_URL . 'assets/js/vista-previa.js', array( 'jquery', 'wp-color-picker' ), apg_multisite_version_de( 'assets/js/vista-previa.js' ), true );
		wp_localize_script(
			'apg_multisite_vista_previa',
			'apg_multisite_vista_previa',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::PREVIEW_ACTION,
				'nonce'   => wp_create_nonce( self::PREVIEW_ACTION ),
				'fields'  => array(
					'style'   => $this->field_id( 'menu_style' ),
					'other'   => $this->field_id( 'switcher_style' ),
					'footer'  => $this->field_id( 'switcher_footer' ),
					'flags'   => $this->field_id( 'switcher_flags' ),
					'current' => $this->field_id( 'switcher_current' ),
					'missing' => $this->field_id( 'switcher_missing' ),
				),
			)
		);
	}

	/**
	 * Preview of the language switcher with the settings on screen, saved or not. AJAX.
	 */
	public function switcher_preview() {
		APG_Multisite_Settings::check_ajax_request( self::PREVIEW_ACTION );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by check_ajax_request().
		$styles = array();
		foreach ( array( 'style', 'other', 'footer' ) as $key ) {
			$styles[] = isset( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		$flags   = isset( $_POST['flags'] ) && 'yes' === $_POST['flags'];
		$names   = isset( $_POST['names'] ) ? APG_Multisite_Switcher::parse_names( sanitize_text_field( wp_unslash( $_POST['names'] ) ) ) : array();
		$missing = isset( $_POST['missing'] ) && 'hide' === $_POST['missing'] ? 'hide' : 'home';
		$current = ! isset( $_POST['current'] ) || 'no' !== $_POST['current'];
		$colors  = isset( $_POST['colors'] ) && is_array( $_POST['colors'] ) ? self::read_colors( map_deep( wp_unslash( $_POST['colors'] ), 'sanitize_text_field' ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		wp_send_json_success(
			array(
				'html' => $this->preview_markup( $styles, $flags, $names ? implode( ',', $names ) : 'none', $missing, $current ),
				'css'  => APG_Multisite_Switcher::color_css( $colors, '#apg-multisite-switcher-preview' ),
			)
		);
	}

	/**
	 * Markup of the preview, or a notice when no site has translations yet: the switcher in the
	 * menus, and with the style of the shortcode and of the footer when they differ.
	 *
	 * @param string[] $styles  Style in the menus (dropdown|inline), of the shortcode and of the
	 *                          footer ('' when it is off).
	 * @param bool     $flags   Whether to show the flags.
	 * @param string   $names   native, translated and code, separated by commas, or none.
	 * @param string   $missing home|hide.
	 * @param bool     $current Whether a list shows the current language too.
	 * @return string
	 */
	private function preview_markup( array $styles, $flags, $names, $missing, $current = true ) {
		$styles  = array_pad( array_values( $styles ), 3, '' );
		$choices = APG_Multisite_Switcher::style_choices();
		$parts   = array(
			__( 'In the menus', 'apg-multisite-suite' ) => 'inline' === $styles[0] ? 'list' : 'dropdown',
			__( 'Shortcode and function', 'apg-multisite-suite' ) => isset( $choices[ $styles[1] ] ) ? $styles[1] : 'dropdown',
		);
		if ( isset( $choices[ $styles[2] ] ) ) {
			$parts[ __( 'At the end of every page', 'apg-multisite-suite' ) ] = $styles[2];
		}

		$html = '';
		foreach ( $parts as $title => $style ) {
			$switcher = APG_Multisite_Switcher::instance()->preview(
				array(
					'style'   => $style,
					'flags'   => $flags,
					'names'   => $names,
					'current' => $current,
				),
				$missing
			);
			if ( '' === $switcher ) {
				return '<p>' . esc_html__( 'Link at least two sites in the Site relationships section to see the preview.', 'apg-multisite-suite' ) . '</p>';
			}
			$html .= '<div class="apg-multisite-switcher-preview__part"><p class="apg-multisite-switcher-preview__title">' . esc_html( $title ) . '</p>' . $switcher . '</div>';
		}

		return wp_kses( $html, self::preview_html() );
	}

	/**
	 * Markup allowed in the preview: the switcher and its titles.
	 *
	 * @return array
	 */
	private static function preview_html() {
		return array_merge(
			APG_Multisite_Switcher::allowed_html(),
			array(
				'div' => array( 'class' => true ),
				'p'   => array( 'class' => true ),
			)
		);
	}

	/**
	 * Registers the hooks.
	 *
	 * Without an operational license nothing new is linked or cloned, but the switcher, the
	 * hreflang tags and the links that already exist keep working: the visitors of a site never
	 * pay for a lapsed license.
	 *
	 * @param bool $licensed Whether the license is operational.
	 */
	public function boot( $licensed ) {
		// The free version has no license: what the license opens stays closed.
		$pro = false;
		APG_Multisite_Content_Admin::instance()->boot( $pro );
		APG_Multisite_Switcher::instance()->boot();
		APG_Multisite_Sitemaps::instance()->boot();
		APG_Multisite_Translation_Status::instance()->boot();

		// Updating a translation by hand brings it up to date with its original.
		add_action( 'post_updated', array( $this, 'translation_saved' ), 10, 3 );

		// The flag of every site in My Sites of the toolbar.
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_flags' ), 21 );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_bar_flag_style' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'admin_bar_flag_style' ) );

		// Translations updated when their original changes, and synchronised fields: Pro.

		// Links follow their objects: deleted content leaves its group.
		add_action( 'deleted_post', array( $this, 'forget_post' ) );
		add_action( 'delete_term', array( $this, 'forget_term' ), 10, 3 );

		// The stored URLs are computed on their own site, where the permalink settings are right.
		add_action( 'save_post', array( $this, 'refresh_post_url' ), 99, 2 );
		add_action( 'edited_term', array( $this, 'refresh_term_url' ), 99, 3 );
		add_action( 'wp_loaded', array( $this, 'process_pending_urls' ) );
		foreach ( array( 'permalink_structure', 'category_base', 'tag_base', 'woocommerce_permalinks', 'page_on_front', 'show_on_front' ) as $option ) {
			add_action( 'update_option_' . $option, array( $this, 'schedule_full_refresh' ) );
		}
	}

	/**
	 * A translation updated by someone is up to date with its original: the notice that the
	 * original changed goes away. Only saves made by a person, on the site of the translation;
	 * not those of the plugin, of scheduled tasks or of the stock of a store.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   The post now.
	 * @param WP_Post $before  The post before.
	 */
	public function translation_saved( $post_id, $after, $before ) {
		if ( ( is_multisite() && ms_is_switched() ) || ! get_current_user_id() || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_doing_cron() ) {
			return;
		}
		// Only when its text changed: sending it to the trash or a quick edit of its status is
		// not updating it.
		if ( $after->post_title === $before->post_title && $after->post_content === $before->post_content && $after->post_excerpt === $before->post_excerpt ) {
			return;
		}
		$origin = APG_Multisite_Translations::outdated( get_current_blog_id(), (int) $post_id );
		if ( $origin ) {
			APG_Multisite_Translations::mark_synced( get_current_blog_id(), 'post', (int) $post_id, $origin['blog'], $origin['id'] );
		}
	}

	/**
	 * Puts the flag of its language after the name of every site in My Sites of the toolbar, so
	 * sites with the same name are told apart at a glance.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Toolbar.
	 */
	public function admin_bar_flags( $wp_admin_bar ) {
		if ( empty( $wp_admin_bar->user->blogs ) ) {
			return;
		}
		foreach ( (array) $wp_admin_bar->user->blogs as $blog ) {
			$node     = $wp_admin_bar->get_node( 'blog-' . (int) $blog->userblog_id );
			$language = APG_Multisite_Languages::get( (int) $blog->userblog_id );
			if ( ! $node || '' === $language['flag_url'] ) {
				continue;
			}
			$wp_admin_bar->add_node(
				array(
					'id'    => $node->id,
					'title' => $node->title . sprintf( '<img class="apg-multisite-bandera-barra" src="%1$s" alt="%2$s" title="%2$s" />', esc_url( $language['flag_url'] ), esc_attr( $language['name'] ) ),
				)
			);
		}
	}

	/**
	 * Size and place of the flags of the toolbar, next to its own styles.
	 */
	public function admin_bar_flag_style() {
		if ( is_admin_bar_showing() ) {
			wp_add_inline_style( 'admin-bar', '#wpadminbar .apg-multisite-bandera-barra{display:inline-block;width:20px;height:auto;margin:0 0 0 8px;padding:0;vertical-align:middle;border-radius:2px;}' );
		}
	}

	/**
	 * Unlinks a deleted post.
	 *
	 * @param int $post_id Post ID.
	 */
	public function forget_post( $post_id ) {
		APG_Multisite_Translations::unlink( get_current_blog_id(), 'post', (int) $post_id );
	}

	/**
	 * Unlinks a deleted term.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public function forget_term( $term_id, $tt_id, $taxonomy ) {
		APG_Multisite_Translations::unlink( get_current_blog_id(), 'term', (int) $term_id );
	}

	/**
	 * Public URL of a post, '' when it is not public.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function compute_post_url( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
			return '';
		}

		// The page shown on the front page is the home URL, not its own permalink.
		if ( 'page' === $post->post_type && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
			return home_url( '/' );
		}

		$url = get_permalink( $post );
		return $url ? (string) $url : '';
	}

	/**
	 * Public URL of a term, '' when it has none.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	public static function compute_term_url( $term_id, $taxonomy = '' ) {
		$url = get_term_link( (int) $term_id, $taxonomy );
		return is_wp_error( $url ) ? '' : (string) $url;
	}

	/**
	 * Stores the URL of a linked post when it is saved on its own site.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public function refresh_post_url( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || ! APG_Multisite_Translations::get_group( get_current_blog_id(), 'post', $post_id ) ) {
			return;
		}
		// Saved from another site (a translation published by code, a mirrored status): here the
		// permalinks are those of the request, so the site computes it itself on its next visit.
		if ( ( is_multisite() && ms_is_switched() ) ) {
			APG_Multisite_Cloner::schedule_url_refresh( 'post', $post_id );
			return;
		}

		APG_Multisite_Translations::set_url( get_current_blog_id(), 'post', $post_id, self::compute_post_url( $post_id ) );
	}

	/**
	 * Stores the URL of a linked term when it is edited on its own site.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public function refresh_term_url( $term_id, $tt_id, $taxonomy ) {
		if ( ! APG_Multisite_Translations::get_group( get_current_blog_id(), 'term', $term_id ) ) {
			return;
		}
		if ( ( is_multisite() && ms_is_switched() ) ) {
			APG_Multisite_Cloner::schedule_url_refresh( 'term', $term_id );
			return;
		}

		APG_Multisite_Translations::set_url( get_current_blog_id(), 'term', $term_id, self::compute_term_url( $term_id, $taxonomy ) );
	}

	/**
	 * Marks every linked object of this site for a URL refresh, after a change of the permalink
	 * settings.
	 */
	public function schedule_full_refresh() {
		if ( ! ( is_multisite() && ms_is_switched() ) ) {
			update_option( self::REFRESH_OPTION, 0, false );
		}
	}

	/**
	 * Computes, on this site, the URLs other sites left pending (clones) and the next batch of a
	 * full refresh. Runs on every request until there is nothing left, a few objects at a time.
	 */
	public function process_pending_urls() {
		if ( ( is_multisite() && ms_is_switched() ) || wp_installing() ) {
			return;
		}

		$blog_id = get_current_blog_id();
		$pending = get_option( self::PENDING_OPTION, array() );

		if ( is_array( $pending ) && ! empty( $pending ) ) {
			$batch = array_splice( $pending, 0, 50 );
			update_option( self::PENDING_OPTION, $pending, false );

			foreach ( $batch as $item ) {
				if ( ! is_array( $item ) || 2 !== count( $item ) ) {
					continue;
				}
				list( $type, $object_id ) = $item;
				$url                      = 'term' === $type ? self::compute_term_url( (int) $object_id ) : self::compute_post_url( (int) $object_id );
				APG_Multisite_Translations::set_url( $blog_id, 'term' === $type ? 'term' : 'post', (int) $object_id, $url );
			}
		}

		$offset = get_option( self::REFRESH_OPTION, false );
		if ( false === $offset ) {
			return;
		}

		$rows = APG_Multisite_Translations::get_site_rows( $blog_id, 100, (int) $offset );
		foreach ( $rows as $row ) {
			$url = 'term' === $row->object_type ? self::compute_term_url( (int) $row->object_id, $row->subtype ) : self::compute_post_url( (int) $row->object_id );
			if ( $url !== $row->url ) {
				APG_Multisite_Translations::set_url( $blog_id, $row->object_type, (int) $row->object_id, $url );
			}
		}

		if ( count( $rows ) < 100 ) {
			delete_option( self::REFRESH_OPTION );
		} else {
			update_option( self::REFRESH_OPTION, (int) $offset + 100, false );
		}
	}
}
