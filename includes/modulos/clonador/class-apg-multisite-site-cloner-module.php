<?php
/**
 * Site cloning module.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Clones a whole site into a new one or over an existing one: database tables (all or some, with
 * all the content or part of it), addresses (serialised data included), roles, users and files.
 * The clone can be linked with its source as a translation, content by content, so cloning a site
 * is the first step to translate it.
 *
 * It also searches and replaces in the tables of any site, turns a site into the template of every
 * new site of the network, and drops the tables left behind by deleted sites.
 *
 * The work is split in steps and batches, each one a request of the progress dialog, so a large
 * site never hits the time limit.
 */
class APG_Multisite_Site_Cloner_Module extends APG_Multisite_Module {

	/**
	 * AJAX action, and nonce action, of the cloning.
	 */
	const AJAX_ACTION = 'apg_multisite_clone_site';

	/**
	 * AJAX action, and nonce action, of the search and replace tool.
	 */
	const REPLACE_ACTION = 'apg_multisite_search_replace';

	/**
	 * AJAX action, and nonce action, of the tool that links a clone made before with its original.
	 */
	const LINK_ACTION = 'apg_multisite_link_clone';

	/**
	 * AJAX action, and nonce action, of the change of the address of a site.
	 */
	const ADDRESS_ACTION = 'apg_multisite_change_address';

	/**
	 * Start of the replacement keys that only match a whole value: an address with nothing after
	 * it (see apply_pairs()). No text of a database holds it.
	 */
	const EXACT = APG_Multisite_Replacer::EXACT;


	/**
	 * AJAX action, and nonce action, that describes a source site (tables and content types).
	 */
	const INFO_ACTION = 'apg_multisite_clone_info';

	/**
	 * Option of a site that is a test copy.
	 */
	const STAGING_OPTION = 'apg_multisite_staging';

	/**
	 * Option of a site cloned into a new site that is hidden from search engines until someone
	 * makes it visible.
	 */
	const HIDDEN_OPTION = 'apg_multisite_hidden_clone';

	/**
	 * Network option with the sites that are test copies, or are becoming one: set when the job
	 * starts, before any table is copied, and kept outside the options of the site, which the
	 * copy replaces.
	 */
	const STAGING_SITES = 'apg_multisite_staging_sites';

	/**
	 * Value of the operation key of a job that is still being built.
	 */
	const OP_PENDING = 'creando';

	/**
	 * Network option with the saved settings of the clone form, name => fields.
	 */
	const PRESETS_OPTION = 'apg_multisite_clone_presets';

	/**
	 * AJAX action, and nonce action, that saves or deletes saved clone settings.
	 */
	const PRESET_ACTION = 'apg_multisite_clone_preset';

	/**
	 * Fields of the clone form kept in saved settings. The address, the domain and the title
	 * change with every clone, so they are not kept.
	 */
	const PRESET_FIELDS = array( 'source', 'mode', 'address', 'target', 'locale', 'content', 'types', 'from', 'to', 'tables', 'pairs', 'users', 'files', 'relationships', 'link', 'staging' );

	/**
	 * Admin-post action, and nonce action, that removes the test copy mark.
	 */
	const STAGING_ACTION = 'apg_multisite_quita_pruebas';

	/**
	 * Admin-post action, and nonce action, that makes a hidden clone visible to search engines.
	 */
	const VISIBLE_ACTION = 'apg_multisite_haz_visible';

	/**
	 * AJAX action of the plan of a clone (nonce of AJAX_ACTION).
	 */
	const PREFLIGHT_ACTION = 'apg_multisite_clone_preflight';

	/**
	 * AJAX action that cancels a job from its progress window (nonce of AJAX_ACTION).
	 */
	const CANCEL_ACTION = 'apg_multisite_clone_cancel';

	/**
	 * AJAX action that pauses or resumes a job from its progress window (nonce of AJAX_ACTION).
	 */
	const PAUSE_ACTION = 'apg_multisite_clone_pause';

	/**
	 * Admin-post action, and nonce action, of the buttons of the job list.
	 */
	const JOBS_ACTION = 'apg_multisite_clone_job';

	/**
	 * ID of the job list: its classes, and the name of its bulk action nonce ("bulk-" and this).
	 */
	const JOBS_LIST = 'apg-multisite-jobs';

	/**
	 * Hidden field of the form of the job list, to know its bulk actions on admin_init.
	 */
	const JOBS_LIST_FIELD = 'apg_multisite_list';

	/**
	 * Seconds of work per request.
	 */
	const TIME_BUDGET = 5;

	/**
	 * Table suffixes of the content: left out when no content is copied.
	 */
	const CONTENT_TABLES = array( 'posts', 'postmeta', 'comments', 'commentmeta', 'term_relationships', 'term_taxonomy', 'terms', 'termmeta' );

	/**
	 * WooCommerce tables of orders and customers (HPOS and lookups): content too, so they are left
	 * out without content, and with a choice of content types that does not include orders.
	 */
	const ORDER_TABLES = array( 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'wc_order_stats', 'wc_order_product_lookup', 'wc_order_tax_lookup', 'wc_order_coupon_lookup', 'wc_customer_lookup', 'wc_download_log', 'woocommerce_downloadable_product_permissions' );

	/**
	 * Tables that only make sense together: choosing one of a group copies the whole group, or
	 * the target would get posts without their meta, terms without their taxonomy or orders
	 * without their items.
	 */
	const TABLE_GROUPS = array(
		array( 'posts', 'postmeta', 'term_relationships', 'comments', 'commentmeta', 'wc_product_meta_lookup', 'wc_product_attributes_lookup' ),
		array( 'terms', 'term_taxonomy', 'termmeta', 'term_relationships' ),
		array( 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'wc_order_stats', 'wc_order_product_lookup', 'wc_order_tax_lookup', 'wc_order_coupon_lookup' ),
	);

	/**
	 * Tables of queued work, sessions and temporary data: the clone gets them empty. Pending
	 * scheduled actions copied with their arguments would run the work of the source again on
	 * the clone (emails, exports, payments), and sessions or held stock belong to the source.
	 * The saved cards of the customers and the API keys are credentials: never copied either.
	 */
	const EMPTY_TABLES = array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_logs', 'wc_reserved_stock', 'woocommerce_sessions', 'wc_rate_limits', 'woocommerce_log', 'woocommerce_payment_tokens', 'woocommerce_payment_tokenmeta', 'woocommerce_api_keys' );

	/**
	 * WooCommerce tables of settings (taxes, shipping, attributes, webhooks, notes) and data
	 * WooCommerce rebuilds: copied whole whatever the content, as settings and not as content.
	 */
	const SETTINGS_TABLES = array( 'wc_tax_rate_classes', 'woocommerce_tax_rates', 'woocommerce_tax_rate_locations', 'woocommerce_shipping_zones', 'woocommerce_shipping_zone_locations', 'woocommerce_shipping_zone_methods', 'woocommerce_attribute_taxonomies', 'wc_webhooks', 'wc_admin_notes', 'wc_admin_note_actions', 'wc_category_lookup', 'wc_product_download_directories', 'actionscheduler_groups' );

	/**
	 * Post types of the design of the site: global styles, templates, template parts, navigation
	 * menus and installed fonts of block themes, and the Additional CSS of the theme. The theme
	 * and its settings are copied with the options, so these go with them whatever content is
	 * chosen: without them a block theme loses its design.
	 */
	const DESIGN_TYPES = array( 'wp_global_styles', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'custom_css' );

	/**
	 * Tables of WordPress itself, as named without the prefix of the site.
	 */
	const CORE_TABLES = array( 'options', 'posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'termmeta', 'term_relationships', 'links' );

	/**
	 * Whether this module is creating a site right now, so the template is not applied to it.
	 *
	 * @var bool
	 */
	private static $creating = false;

	/**
	 * {@inheritDoc}
	 */
	public function get_id() {
		return 'cloner';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name() {
		return __( 'Site cloning', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description() {
		$description = __( 'Clone a whole site into a new one, with its content, settings, users and files. Also search and replace texts in any site.', 'apg-multisite-suite' );
		return $description;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_defaults() {
		return array( 'template' => 0 );
	}


	/**
	 * {@inheritDoc}
	 */
	public function get_sections() {
		$sections = array(
			'clone'   => __( 'Clone a site', 'apg-multisite-suite' ),
			'replace' => __( 'Search and replace', 'apg-multisite-suite' ),
			'jobs'    => __( 'Jobs', 'apg-multisite-suite' ),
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
		return in_array( $section, array( 'template', 'tables' ), true );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return string
	 */
	public function get_submit_label( $section ) {
		return 'tables' === $section ? '' : parent::get_submit_label( $section );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function enqueue_settings_assets( $section ) {
		if ( 'clone' !== $section ) {
			return;
		}

		wp_enqueue_script( 'apg_multisite_clonador', APG_MULTISITE_URL . 'assets/js/clonador.js', array( 'jquery', APG_Multisite_Settings::PROCESS_HANDLE, 'apg-multisite-selectores' ), apg_multisite_version_de( 'assets/js/clonador.js' ), true );
		wp_localize_script(
			'apg_multisite_clonador',
			'apg_multisite_clonador',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'action'       => self::INFO_ACTION,
				'nonce'        => wp_create_nonce( self::INFO_ACTION ),
				'loading'      => __( 'Loading…', 'apg-multisite-suite' ),
				'choose'       => __( 'Choose…', 'apg-multisite-suite' ),
				'error'        => __( 'Something went wrong. Try again.', 'apg-multisite-suite' ),
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function render_section( $section ) {
		switch ( $section ) {
			case 'replace':
				$this->render_replace();
				break;
			case 'jobs':
				$this->render_jobs();
				break;
			default:
				$this->render_clone();
		}
	}


	/**
	 * Clone section.
	 */
	private function render_clone() {
		$network     = get_network();
		$locales     = APG_Multisite_Languages::get_locale_choices();
		$intro       = __( 'Copies a site, all of it or part of it, into a new site: content, settings, theme options, plugin data and, if you want, its users and files. The source site is not modified.', 'apg-multisite-suite' );
		$title_help  = __( 'Title of the new site.', 'apg-multisite-suite' );
		$locale_help = __( 'Unchanged: the new site gets the language of the source site.', 'apg-multisite-suite' );
		?>
		<h2><?php esc_html_e( 'Clone a site', 'apg-multisite-suite' ); ?></h2>
		<p><?php echo esc_html( $intro ); ?></p>
		<?php
		?>
		<table class="form-table apg-multisite-clone" role="presentation">
			<tr>
				<th scope="row"><label for="apg_multisite_clone_source"><?php esc_html_e( 'Source site', 'apg-multisite-suite' ); ?></label></th>
				<td><?php APG_Multisite_Settings::render_site_select( 'apg_multisite_clone_source', array(), '', get_main_site_id() ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="apg_multisite_clone_mode"><?php esc_html_e( 'Target', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<select id="apg_multisite_clone_mode" class="apg-multisite-select">
						<option value="new"><?php esc_html_e( 'A new site', 'apg-multisite-suite' ); ?></option>
						<?php
						?>
					</select>
				</td>
			</tr>
			<tr class="apg-multisite-clone-new">
				<th scope="row"><label for="apg_multisite_clone_address"><?php esc_html_e( 'Address of the new site', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<select id="apg_multisite_clone_address" class="apg-multisite-select">
						<option value="network"><?php echo esc_html( is_subdomain_install() ? __( 'A subdomain of the network', 'apg-multisite-suite' ) : __( 'A subdirectory of the network', 'apg-multisite-suite' ) ); ?></option>
						<option value="domain"><?php esc_html_e( 'Its own domain', 'apg-multisite-suite' ); ?></option>
					</select>
				</td>
			</tr>
			<tr class="apg-multisite-clone-new apg-multisite-clone-address-network">
				<th scope="row"><label for="apg_multisite_clone_slug"><?php echo esc_html( is_subdomain_install() ? __( 'Subdomain', 'apg-multisite-suite' ) : __( 'Subdirectory', 'apg-multisite-suite' ) ); ?></label></th>
				<td>
					<span class="apg-multisite-inline">
						<?php if ( is_subdomain_install() ) : ?>
							<input type="text" id="apg_multisite_clone_slug" class="regular-text" pattern="[a-z0-9\-]+" aria-describedby="apg_multisite_clone_slug-description" /> .<?php echo esc_html( preg_replace( '|^www\.|', '', $network->domain ) ); ?>
						<?php else : ?>
							<?php echo esc_html( $network->domain . $network->path ); ?><input type="text" id="apg_multisite_clone_slug" class="regular-text" pattern="[a-z0-9\-]+" aria-describedby="apg_multisite_clone_slug-description" />
						<?php endif; ?>
					</span>
					<p class="description" id="apg_multisite_clone_slug-description"><?php esc_html_e( 'Lowercase letters, numbers and hyphens only.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<tr class="apg-multisite-clone-new apg-multisite-clone-address-domain">
				<th scope="row"><label for="apg_multisite_clone_domain"><?php esc_html_e( 'Domain of the new site', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<span class="apg-multisite-inline">https://<input type="text" id="apg_multisite_clone_domain" class="regular-text" placeholder="example.es" aria-describedby="apg_multisite_clone_domain-description" /></span>
					<p class="description" id="apg_multisite_clone_domain-description"><?php esc_html_e( 'For example, to clone example.com into example.es. The domain must already point to this server (DNS) and have its SSL certificate; WordPress serves it as one more site of the network, without any domain mapping plugin.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<?php
			?>
			<tr>
				<th scope="row"><label for="apg_multisite_clone_title"><?php esc_html_e( 'Title', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<input type="text" id="apg_multisite_clone_title" class="regular-text" aria-describedby="apg_multisite_clone_title-description" />
					<p class="description" id="apg_multisite_clone_title-description"><?php echo esc_html( $title_help ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="apg_multisite_clone_locale"><?php esc_html_e( 'Language', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<select id="apg_multisite_clone_locale" class="apg-multisite-select" aria-describedby="apg_multisite_clone_locale-description">
						<option value=""><?php esc_html_e( 'Unchanged', 'apg-multisite-suite' ); ?></option>
						<?php foreach ( $locales as $locale => $label ) : ?>
							<option value="<?php echo esc_attr( $locale ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description" id="apg_multisite_clone_locale-description"><?php echo esc_html( $locale_help ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="apg_multisite_clone_content"><?php esc_html_e( 'Content', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<select id="apg_multisite_clone_content" class="apg-multisite-select">
						<option value="all"><?php esc_html_e( 'All the content', 'apg-multisite-suite' ); ?></option>
						<option value="types"><?php esc_html_e( 'Only the content types chosen below', 'apg-multisite-suite' ); ?></option>
						<option value="none"><?php esc_html_e( 'No content: only settings, theme and plugin data', 'apg-multisite-suite' ); ?></option>
					</select>
				</td>
			</tr>
			<tr class="apg-multisite-clone-types">
				<th scope="row"><label for="apg_multisite_clone_types"><?php esc_html_e( 'Content types', 'apg-multisite-suite' ); ?></label></th>
				<td><select multiple="multiple" id="apg_multisite_clone_types" class="apg-multisite-select" data-placeholder="<?php esc_attr_e( 'Choose the source site first.', 'apg-multisite-suite' ); ?>"></select></td>
			</tr>
			<tr class="apg-multisite-clone-dates">
				<th scope="row"><?php esc_html_e( 'Only the blog posts published between', 'apg-multisite-suite' ); ?></th>
				<td>
					<label class="screen-reader-text" for="apg_multisite_clone_from"><?php esc_html_e( 'From', 'apg-multisite-suite' ); ?></label>
					<input type="date" id="apg_multisite_clone_from" aria-describedby="apg_multisite_clone_dates-description" />
					<label class="screen-reader-text" for="apg_multisite_clone_to"><?php esc_html_e( 'To', 'apg-multisite-suite' ); ?></label>
					<input type="date" id="apg_multisite_clone_to" aria-describedby="apg_multisite_clone_dates-description" />
					<p class="description" id="apg_multisite_clone_dates-description"><?php esc_html_e( 'Leave both empty to copy every post. Pages, products, orders and the rest of the content are not filtered by date: they are copied whole.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="apg_multisite_clone_tables"><?php esc_html_e( 'Tables to copy', 'apg-multisite-suite' ); ?></label></th>
				<td class="apg-multisite-clone-tables">
					<select multiple="multiple" id="apg_multisite_clone_tables" class="apg-multisite-select" data-placeholder="<?php esc_attr_e( 'Choose the source site first.', 'apg-multisite-suite' ); ?>" aria-describedby="apg_multisite_clone_tables-description"></select>
					<input type="hidden" id="apg_multisite_clone_tables_set" value="loading" />
					<p class="description" id="apg_multisite_clone_tables-description"><?php esc_html_e( 'The options table is always copied. Tables left out keep what the target site had, or the WordPress defaults on a new site.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Other replacements', 'apg-multisite-suite' ); ?></th>
				<td><?php APG_Multisite_Settings::render_pairs_field( 'apg_multisite_clone_pairs', __( 'Other replacements', 'apg-multisite-suite' ), __( 'For example, an email address of the source site. The addresses of the site are replaced on their own. Case sensitive.', 'apg-multisite-suite' ) ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="apg_multisite_clone_files"><?php esc_html_e( 'Uploaded files', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<select id="apg_multisite_clone_files" class="apg-multisite-select" aria-describedby="apg_multisite_clone_files-description">
						<?php if ( APG_Multisite_Media_Module::is_sharing() ) : ?>
							<option value="share" selected="selected"><?php esc_html_e( 'Share them with the source site (Media module): the shared files are not duplicated', 'apg-multisite-suite' ); ?></option>
						<?php endif; ?>
						<option value="copy"><?php esc_html_e( 'Give the target site its own copy of them (a standard clone)', 'apg-multisite-suite' ); ?></option>
					</select>
					<p class="description" id="apg_multisite_clone_files-description">
						<?php
						$shared_help = __( 'Shared, the media items of the target site point to the same files as those of the source site. With its own copy, the target site keeps its files in its own folder and its media is independent.', 'apg-multisite-suite' );
						echo esc_html(
							APG_Multisite_Media_Module::is_sharing()
								? $shared_help
								: __( 'The Media module does not share files on this network, so the target site gets its own copy of them.', 'apg-multisite-suite' )
						);
						?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Options', 'apg-multisite-suite' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Options', 'apg-multisite-suite' ); ?></legend>
						<label><input type="checkbox" id="apg_multisite_clone_users" checked="checked" /> <?php esc_html_e( 'Copy the users of the source site, with their roles', 'apg-multisite-suite' ); ?></label><br />
						<label><input type="checkbox" id="apg_multisite_clone_relationships" checked="checked" /> <?php esc_html_e( 'Give the target site the same relationships as the source site in every module', 'apg-multisite-suite' ); ?></label><br />
						<?php
						?>
						<label><input type="checkbox" id="apg_multisite_clone_staging" /> <?php esc_html_e( 'Make it a test environment: no emails, no online payments, no webhooks, no scheduled tasks of plugins, hidden from search engines', 'apg-multisite-suite' ); ?></label><br />
						<?php
						?>
					</fieldset>
				</td>
			</tr>
			<?php
			?>
		</table>
		<?php
		$fields = array( 'apg_multisite_clone_source', 'apg_multisite_clone_mode', 'apg_multisite_clone_address', 'apg_multisite_clone_slug', 'apg_multisite_clone_domain', 'apg_multisite_clone_title', 'apg_multisite_clone_locale', 'apg_multisite_clone_content', 'apg_multisite_clone_types', 'apg_multisite_clone_from', 'apg_multisite_clone_to', 'apg_multisite_clone_tables', 'apg_multisite_clone_tables_set', 'apg_multisite_clone_pairs', 'apg_multisite_clone_users', 'apg_multisite_clone_files', 'apg_multisite_clone_relationships', 'apg_multisite_clone_staging' );
		echo '<p class="submit">';
		APG_Multisite_Settings::render_process_button(
			__( 'Clone site', 'apg-multisite-suite' ),
			self::AJAX_ACTION,
			__( 'Cloning the site', 'apg-multisite-suite' ),
			$fields,
			'',
			array(
				'preflight' => self::PREFLIGHT_ACTION,
				'cancel'    => self::CANCEL_ACTION,
				'pause'     => self::PAUSE_ACTION,
			)
		);
		echo '</p>';
	}


	/**
	 * Saved settings of the clone form, cleaned: only the known fields, each with its type
	 * (lists, the replacements, or short texts).
	 *
	 * @param array $fields Fields as sent.
	 * @return array
	 */
	public static function clean_preset( array $fields ) {
		$clean = array();
		foreach ( self::PRESET_FIELDS as $key ) {
			$value = isset( $fields[ $key ] ) ? $fields[ $key ] : '';
			if ( in_array( $key, array( 'types', 'tables' ), true ) ) {
				$clean[ $key ] = array_values( array_filter( array_map( 'sanitize_text_field', array_filter( (array) $value, 'is_scalar' ) ), 'strlen' ) );
			} elseif ( 'pairs' === $key ) {
				$clean[ $key ] = APG_Multisite_Settings::read_pairs( $value );
			} else {
				$clean[ $key ] = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
			}
		}

		return $clean;
	}



	/**
	 * Search and replace section.
	 */
	private function render_replace() {
		?>
		<h2><?php esc_html_e( 'Search and replace', 'apg-multisite-suite' ); ?></h2>
		<p><?php esc_html_e( 'Replaces texts in every table of a site, serialised data included: a change of domain, of email address, of a word in all the content… Run it first as a simulation to see how many rows would change.', 'apg-multisite-suite' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="apg_multisite_sr_site"><?php esc_html_e( 'Site', 'apg-multisite-suite' ); ?></label></th>
				<td><?php APG_Multisite_Settings::render_site_select( 'apg_multisite_sr_site' ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Replacements', 'apg-multisite-suite' ); ?></th>
				<td><?php APG_Multisite_Settings::render_pairs_field( 'apg_multisite_sr_pairs', __( 'Replacements', 'apg-multisite-suite' ), __( 'Each search is replaced in every table of the site, in the order of the list. Case sensitive.', 'apg-multisite-suite' ) ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Options', 'apg-multisite-suite' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Options', 'apg-multisite-suite' ); ?></legend>
						<label><input type="checkbox" id="apg_multisite_sr_dry" checked="checked" /> <?php esc_html_e( 'Simulation: count the rows that would change, without changing anything', 'apg-multisite-suite' ); ?></label>
						<?php
						?>
					</fieldset>
				</td>
			</tr>
		</table>
		<?php
		$fields = array( 'apg_multisite_sr_site', 'apg_multisite_sr_pairs', 'apg_multisite_sr_dry' );
		echo '<p class="submit">';
		APG_Multisite_Settings::render_process_button(
			__( 'Search and replace', 'apg-multisite-suite' ),
			self::REPLACE_ACTION,
			__( 'Searching and replacing', 'apg-multisite-suite' ),
			$fields,
			__( 'Unless it is a simulation, the texts are going to be replaced. Every changed table is kept to undo it from the job list. Go on?', 'apg-multisite-suite' ),
			array(
				'cancel' => self::CANCEL_ACTION,
				'pause'  => self::PAUSE_ACTION,
			)
		);
		echo '</p>';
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

		return $options;
	}

	/**
	 * Adds the message shown after dropping orphan tables.
	 *
	 * @param array $messages Notice slug => message.
	 * @return array
	 */
	public function add_notices( $messages ) {
		$messages['tables_dropped']     = __( 'The chosen tables have been dropped.', 'apg-multisite-suite' );
		$messages['tables_none']        = __( 'No table has been dropped: choose the deleted sites whose tables you want to drop.', 'apg-multisite-suite' );
		$messages['job_paused']         = __( 'The job has been paused.', 'apg-multisite-suite' );
		$messages['job_resumed']        = __( 'The job goes on in the background.', 'apg-multisite-suite' );
		$messages['job_cancelled']      = __( 'The job has been cancelled. If it was overwriting a site, the site is as it was before.', 'apg-multisite-suite' );
		$messages['job_restored']       = __( 'The site is as it was before the job: its tables, translation links and files are back.', 'apg-multisite-suite' );
		$messages['job_dropped']        = __( 'The backup of the job has been deleted.', 'apg-multisite-suite' );
		$messages['job_site']           = __( 'The site created by the job has been deleted.', 'apg-multisite-suite' );
		$messages['job_none']           = __( 'Nothing has been done: the job is not in a state that allows it.', 'apg-multisite-suite' );
		$messages['job_busy']           = __( 'The job is working right now. Try again in a few seconds.', 'apg-multisite-suite' );
		$messages['job_changed_since']  = __( 'Not undone: sites have been created or deleted since this job ended (or its site was deleted), and undoing it would bring back or lose sites. Use a backup of the Backups tab instead.', 'apg-multisite-suite' );
		$messages['job_restore_failed'] = __( 'Part of the site could not be put back; what is missing is kept to try again with Undo.', 'apg-multisite-suite' );
		$messages['jobs_deleted']          = __( 'The chosen jobs have been deleted, with their backups.', 'apg-multisite-suite' );
		$messages['jobs_finished_deleted'] = __( 'The finished jobs have been deleted, with their backups.', 'apg-multisite-suite' );
		$messages['jobs_partial']          = __( 'Some jobs have not been deleted: they are working, or another request is using them or their site. Try again in a few seconds.', 'apg-multisite-suite' );
		$messages['jobs_bulk_none']        = __( 'No job has been deleted: choose the jobs you want to delete.', 'apg-multisite-suite' );
		return $messages;
	}

	/**
	 * Job list: every clone and search and replace, with what can be done with each one.
	 */
	private function render_jobs() {
		$jobs   = APG_Multisite_Clone_Jobs::index();
		$labels = array(
			'running'   => __( 'Running', 'apg-multisite-suite' ),
			'paused'    => __( 'Paused', 'apg-multisite-suite' ),
			'done'      => __( 'Finished', 'apg-multisite-suite' ),
			'failed'    => __( 'Failed', 'apg-multisite-suite' ),
			'cancelled' => __( 'Cancelled', 'apg-multisite-suite' ),
			'restored'  => __( 'Undone', 'apg-multisite-suite' ),
		);
		$days   = (int) apply_filters( 'apg_multisite_clone_backup_days', APG_Multisite_Clone_Jobs::KEEP_DAYS ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Documented in APG_Multisite_Clone_Jobs::purge().
		?>
		<h2><?php esc_html_e( 'Jobs', 'apg-multisite-suite' ); ?></h2>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: number of days. */
					__( 'Clones and search and replace jobs run on the server: they go on with the browser closed. When a job overwrites a site, what it replaces is kept for %d days, and the job can be undone from here.', 'apg-multisite-suite' ),
					$days
				)
			);
			?>
		</p>
		<?php
		$status = self::requested_job_status( $labels );
		$search = self::requested_job_search();
		$counts = array_count_values( wp_list_pluck( $jobs, 'status' ) );
		$url    = APG_Multisite_Settings::get_page_url( $this->get_id(), 'jobs' );
		$views  = array(
			'all' => array(
				'url'     => $url,
				'label'   => esc_html_x( 'All', 'jobs', 'apg-multisite-suite' ) . ' <span class="count">(' . esc_html( number_format_i18n( count( $jobs ) ) ) . ')</span>',
				'current' => '' === $status,
			),
		);
		// Only the states some job is in, as the lists of WordPress.
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $counts[ $key ] ) ) {
				$views[ $key ] = array(
					'url'     => add_query_arg( 'status', $key, $url ),
					'label'   => esc_html( $label ) . ' <span class="count">(' . esc_html( number_format_i18n( $counts[ $key ] ) ) . ')</span>',
					'current' => $key === $status,
				);
			}
		}

		$rows = array();
		foreach ( $jobs as $summary ) {
			if ( ( '' !== $status && $summary['status'] !== $status ) || ( '' !== $search && ! $this->job_matches( $summary, $search ) ) ) {
				continue;
			}
			if ( 'address' === $summary['type'] ) {
				$kind = __( 'Change of address', 'apg-multisite-suite' );
			} elseif ( 'replace' === $summary['type'] ) {
				$kind = __( 'Search and replace', 'apg-multisite-suite' );
			} else {
				$kind = 'over' === $summary['mode'] ? __( 'Clone over a site', 'apg-multisite-suite' ) : __( 'Clone into a new site', 'apg-multisite-suite' );
			}

			$state  = '<strong>' . esc_html( isset( $labels[ $summary['status'] ] ) ? $labels[ $summary['status'] ] : $summary['status'] ) . '</strong>';
			if ( in_array( $summary['status'], array( 'running', 'paused' ), true ) ) {
				$state .= '<br /><progress max="100" value="' . esc_attr( (string) (int) $summary['done'] ) . '">' . esc_html( (int) $summary['done'] . ' %' ) . '</progress>';
			} elseif ( '' !== $summary['message'] ) {
				$state .= '<br /><span class="description">' . esc_html( $summary['message'] ) . '</span>';
			}

			$row = array(
				'job'      => '<strong>' . esc_html( $kind ) . '</strong><br /><code>' . esc_html( $summary['id'] ) . '</code>',
				'sites'    => esc_html( 'clone' !== $summary['type'] ? $this->site_label( $summary['target'] ) : $this->site_label( $summary['source'] ) . ' → ' . $this->site_label( $summary['target'] ) ),
				'started'  => esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $summary['created'] ) ),
				'status'   => $state,
				'_actions' => $this->job_actions( $summary ),
			);
			// A job that is working has no checkbox: it is never deleted.
			if ( ! in_array( $summary['status'], array( 'running', 'paused' ), true ) ) {
				$row['_id']    = $summary['id'];
				$row['_label'] = $kind . ' ' . $summary['id'];
			}
			$rows[] = $row;
		}

		$extra = '';
		if ( ! empty( $counts['done'] ) ) {
			$extra = get_submit_button(
				__( 'Delete finished', 'apg-multisite-suite' ),
				'apply apg-multisite-confirm',
				'delete_finished',
				false,
				array( 'data-confirm' => __( 'Every finished job is going to be deleted, with its backup: none of them can be undone after this. Go on?', 'apg-multisite-suite' ) )
			);
		}

		require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-list-table.php';
		APG_Multisite_List_Table::show(
			array(
				'id'       => self::JOBS_LIST,
				'columns'  => array(
					'cb'      => '',
					'job'     => __( 'Job', 'apg-multisite-suite' ),
					'sites'   => __( 'Sites', 'apg-multisite-suite' ),
					'started' => __( 'Started', 'apg-multisite-suite' ),
					'status'  => __( 'Status', 'apg-multisite-suite' ),
				),
				'primary'  => 'job',
				'rows'     => $rows,
				'checkbox' => 'job',
				'per_page' => 20,
				'no_items' => '' !== $search || '' !== $status ? __( 'No job matches.', 'apg-multisite-suite' ) : __( 'There are no jobs yet.', 'apg-multisite-suite' ),
				'views'    => $views,
				'search'   => __( 'Search jobs', 'apg-multisite-suite' ),
				'bulk'     => array( 'delete' => __( 'Delete', 'apg-multisite-suite' ) ),
				'confirm'  => __( 'The chosen jobs are going to be deleted, with their backups: none of them can be undone after this. Go on?', 'apg-multisite-suite' ),
				'extra'    => $extra,
				'form'     => array(
					'page'                => APG_Multisite_Settings::PAGE_SLUG,
					'tab'                 => $this->get_id(),
					'section'             => 'jobs',
					self::JOBS_LIST_FIELD => self::JOBS_LIST,
				),
			)
		);
	}

	/**
	 * State asked for in the URL of the job list, checked against the states: '' for every job.
	 *
	 * @param array $labels State => label.
	 * @return string
	 */
	private static function requested_job_status( array $labels ) {
		$status = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only which jobs are listed.
		return array_key_exists( $status, $labels ) ? $status : '';
	}

	/**
	 * Text searched in the job list.
	 *
	 * @return string
	 */
	private static function requested_job_search() {
		return isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only which jobs are listed.
	}

	/**
	 * Whether a job matches the text searched: its ID, or the name, address or ID of its source
	 * or target site.
	 *
	 * @param array  $summary Job summary.
	 * @param string $search  Text searched.
	 * @return bool
	 */
	private function job_matches( array $summary, $search ) {
		$haystack = array( $summary['id'] );
		foreach ( array( 'source', 'target' ) as $key ) {
			if ( ! empty( $summary[ $key ] ) ) {
				$haystack[] = '#' . (int) $summary[ $key ];
				$haystack[] = $this->site_label( $summary[ $key ] );
				$site       = get_site( (int) $summary[ $key ] );
				if ( $site ) {
					$haystack[] = $site->domain . $site->path;
				}
			}
		}
		foreach ( $haystack as $text ) {
			if ( false !== stripos( (string) $text, $search ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Bulk actions of the job list, sent by its GET form to the settings page: deleting the
	 * chosen jobs, or every finished one. On admin_init, before the page is printed.
	 */
	public function job_bulk_action() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Checked below, before anything is done.
		if ( ! isset( $_GET[ self::JOBS_LIST_FIELD ], $_GET['page'] ) || self::JOBS_LIST !== $_GET[ self::JOBS_LIST_FIELD ] || APG_Multisite_Settings::PAGE_SLUG !== $_GET['page'] ) {
			return;
		}
		$action = '';
		foreach ( array( 'action', 'action2' ) as $field ) {
			if ( isset( $_GET[ $field ] ) && is_string( $_GET[ $field ] ) && '-1' !== $_GET[ $field ] ) {
				$action = sanitize_key( wp_unslash( $_GET[ $field ] ) );
				break;
			}
		}
		if ( isset( $_GET['delete_finished'] ) ) {
			$action = 'delete_finished';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $action, array( 'delete', 'delete_finished' ), true ) ) {
			// A search, a view or a page: the address without the fields of the form, as WordPress.
			if ( ! empty( $_GET['_wp_http_referer'] ) && isset( $_SERVER['REQUEST_URI'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only cleans the address.
				wp_safe_redirect( remove_query_arg( array( '_wp_http_referer', '_wpnonce', 'action', 'action2', 'bulk_action', 'job', self::JOBS_LIST_FIELD ), esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) );
				exit;
			}
			return;
		}

		check_admin_referer( 'bulk-' . self::JOBS_LIST );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		if ( 'delete_finished' === $action ) {
			$ids = array_keys(
				wp_list_filter( APG_Multisite_Clone_Jobs::index(), array( 'status' => 'done' ) )
			);
		} else {
			$ids = isset( $_GET['job'] ) ? array_filter( array_map( 'sanitize_key', wp_unslash( (array) $_GET['job'] ) ) ) : array();
			$ids = array_intersect( $ids, APG_Multisite_Clone_Jobs::stored_ids() );
		}
		if ( ! $ids ) {
			APG_Multisite_Settings::redirect_with_notice( 'jobs_bulk_none', $this->get_id(), 'jobs' );
		}

		$kept = 0;
		foreach ( array_unique( $ids ) as $id ) {
			if ( ! $this->delete_job( $id, 'delete_finished' === $action ? 'done' : '' ) ) {
				++$kept;
			}
		}

		if ( $kept ) {
			$notice = 'jobs_partial';
		} else {
			$notice = 'delete_finished' === $action ? 'jobs_finished_deleted' : 'jobs_deleted';
		}
		APG_Multisite_Settings::redirect_with_notice( $notice, $this->get_id(), 'jobs' );
	}

	/**
	 * Deletes a job with its backups, under its lock, as long as it is not working: the same
	 * checks as the Delete the backup action of its row, and then the job leaves the list.
	 *
	 * @param string $id     Job ID.
	 * @param string $status State the job must still be in, '' for any that is not working.
	 * @return bool Whether it was deleted.
	 */
	private function delete_job( $id, $status = '' ) {
		if ( ! APG_Multisite_Clone_Jobs::lock( $id ) ) {
			return false;
		}
		// Read again under its lock: it may have changed since the list was shown.
		$job = APG_Multisite_Clone_Jobs::get( $id );
		if ( ! $job || in_array( $job['status'], array( 'running', 'paused' ), true ) || ( '' !== $status && $status !== $job['status'] ) ) {
			APG_Multisite_Clone_Jobs::unlock( $id );
			return false;
		}
		if ( APG_Multisite_Clone_Jobs::has_backup( $job ) ) {
			$job = APG_Multisite_Clone_Jobs::drop_backup( $job );
			APG_Multisite_Clone_Jobs::save( $job );
		}
		APG_Multisite_Log::add( $this->get_id(), 'job_delete', $this->log_data( $job ) );
		// Unlocked first: the lock of its site is found through the job.
		APG_Multisite_Clone_Jobs::unlock( $id );
		APG_Multisite_Clone_Jobs::forget( $id );
		return true;
	}

	/**
	 * Name of a site for the job list.
	 *
	 * @param int $site_id Site ID.
	 * @return string
	 */
	private function site_label( $site_id ) {
		return APG_Multisite_Network::instance()->get_site_label( (int) $site_id );
	}

	/**
	 * Row actions of a job, as links to admin-post.php with a nonce of that job.
	 *
	 * @param array $summary Job summary.
	 * @return array Action => link.
	 */
	private function job_actions( array $summary ) {
		$actions = array();
		switch ( $summary['status'] ) {
			case 'running':
				$actions['pause']  = __( 'Pause', 'apg-multisite-suite' );
				$actions['cancel'] = __( 'Cancel', 'apg-multisite-suite' );
				break;
			case 'paused':
				$actions['resume'] = __( 'Resume', 'apg-multisite-suite' );
				$actions['cancel'] = __( 'Cancel', 'apg-multisite-suite' );
				break;
		}
		if ( ! empty( $summary['backup'] ) && ! in_array( $summary['status'], array( 'running', 'paused' ), true ) ) {
			$actions['restore'] = __( 'Undo', 'apg-multisite-suite' );
			$actions['drop']    = __( 'Delete the backup', 'apg-multisite-suite' );
		}
		if ( 'new' === $summary['mode'] && in_array( $summary['status'], array( 'failed', 'cancelled' ), true ) && get_site( (int) $summary['target'] ) && current_user_can( 'delete_sites' ) ) {
			$actions['delete_site'] = __( 'Delete the new site', 'apg-multisite-suite' );
		}
		$actions['log'] = __( 'Download the log', 'apg-multisite-suite' );

		$confirm = array(
			'cancel'      => __( 'The job is going to stop, and an overwritten site goes back to how it was. Go on?', 'apg-multisite-suite' ),
			'restore'     => __( 'The site is going to go back to how it was before the job: everything changed on it since then is lost. Go on?', 'apg-multisite-suite' ),
			'drop'        => __( 'The job cannot be undone after this. Go on?', 'apg-multisite-suite' ),
			'delete_site' => __( 'The site created by the job is going to be deleted for good. Go on?', 'apg-multisite-suite' ),
		);

		$links = array();
		foreach ( $actions as $do => $label ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action' => self::JOBS_ACTION,
						'job'    => $summary['id'],
						'do'     => $do,
					),
					admin_url( 'admin-post.php' )
				),
				self::JOBS_ACTION . $summary['id']
			);
			// The key is the class of the action: "delete" gives the red of the deletions of WordPress.
			$key           = in_array( $do, array( 'drop', 'delete_site' ), true ) ? $do . ' delete' : $do;
			$links[ $key ] = sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( $url ),
				isset( $confirm[ $do ] ) ? ' class="apg-multisite-confirm" data-confirm="' . esc_attr( $confirm[ $do ] ) . '"' : '',
				esc_html( $label )
			);
		}
		return $links;
	}

	/**
	 * Buttons of the job list. admin-post.php handler.
	 */
	public function job_action() {
		$id = isset( $_GET['job'] ) ? sanitize_key( wp_unslash( $_GET['job'] ) ) : '';
		check_admin_referer( self::JOBS_ACTION . $id );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		$do  = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$job = APG_Multisite_Clone_Jobs::get( $id );
		if ( ! $job ) {
			wp_die( esc_html__( 'The job has been lost.', 'apg-multisite-suite' ), 404 );
		}

		if ( 'log' === $do ) {
			APG_Multisite_Activity::download_csv( array( 'job' => $id ), 'apg-multisite-suite-' . $id . '.csv' );
		}

		$busy   = ! APG_Multisite_Clone_Jobs::lock( $id );
		$notice = $busy ? 'job_busy' : 'job_none';
		if ( ! $busy ) {
			$job = APG_Multisite_Clone_Jobs::get( $id );
			switch ( $do ) {
				case 'pause':
					if ( 'running' === $job['status'] ) {
						$job['status'] = 'paused';
						$notice        = 'job_paused';
					}
					break;
				case 'resume':
					if ( 'paused' === $job['status'] ) {
						$job['status'] = 'running';
						$notice        = 'job_resumed';
					}
					break;
				case 'cancel':
					if ( in_array( $job['status'], array( 'running', 'paused' ), true ) ) {
						$job            = APG_Multisite_Clone_Jobs::has_backup( $job ) ? APG_Multisite_Clone_Jobs::restore( $job ) : $job;
						$job['status']  = 'cancelled';
						$job['message'] = empty( $job['restore_failed'] ) ? __( 'Cancelled.', 'apg-multisite-suite' ) : __( 'Cancelled, but the site could not be put back entirely: undo it again.', 'apg-multisite-suite' );
						$notice         = empty( $job['restore_failed'] ) ? 'job_cancelled' : 'job_restore_failed';
					}
					break;
				case 'restore':
					if ( APG_Multisite_Clone_Jobs::changed_since( $job ) ) {
						$notice = 'job_changed_since';
					} elseif ( APG_Multisite_Clone_Jobs::has_backup( $job ) && ! in_array( $job['status'], array( 'running', 'paused' ), true ) && ! APG_Multisite_Clone_Jobs::busy_on( (int) $job['target'], $id ) ) {
						$job = APG_Multisite_Clone_Jobs::restore( $job );
						if ( empty( $job['restore_failed'] ) ) {
							$job['status']  = 'restored';
							$job['message'] = __( 'Undone.', 'apg-multisite-suite' );
							$notice         = 'job_restored';
						} else {
							$job['message'] = __( 'Part of the site could not be put back; what is missing is kept to try again.', 'apg-multisite-suite' );
							$notice         = 'job_restore_failed';
						}
					}
					break;
				case 'drop':
					if ( ! in_array( $job['status'], array( 'running', 'paused' ), true ) ) {
						$job    = APG_Multisite_Clone_Jobs::drop_backup( $job );
						$notice = 'job_dropped';
					}
					break;
				case 'delete_site':
					if ( 'new' === $job['mode'] && in_array( $job['status'], array( 'failed', 'cancelled' ), true ) && current_user_can( 'delete_sites' ) && ! is_main_site( (int) $job['target'] ) ) {
						require_once ABSPATH . 'wp-admin/includes/ms.php';
						wpmu_delete_blog( (int) $job['target'], true );
						$notice = 'job_site';
					}
					break;
			}
			if ( 'job_none' !== $notice ) {
				APG_Multisite_Clone_Jobs::save( $job );
				APG_Multisite_Log::add( $this->get_id(), 'job_' . $do, $this->log_data( $job ) );
			}
			APG_Multisite_Clone_Jobs::unlock( $id );
			if ( 'job_resumed' === $notice ) {
				APG_Multisite_Clone_Jobs::schedule( $id );
			}
		}

		APG_Multisite_Settings::redirect_with_notice( $notice, $this->get_id(), 'jobs' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		add_action( APG_Multisite_Clone_Jobs::CRON_HOOK, array( $this, 'advance_from_cron' ) );
		add_action( APG_Multisite_Clone_Jobs::PURGE_HOOK, array( 'APG_Multisite_Clone_Jobs', 'purge' ) );
		if ( is_main_site() && ! wp_next_scheduled( APG_Multisite_Clone_Jobs::PURGE_HOOK ) && ! wp_installing() ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', APG_Multisite_Clone_Jobs::PURGE_HOOK );
		}
		APG_Multisite_Log::register_retry( $this->get_id(), 'file', array( $this, 'retry_file' ) );
		add_action( 'admin_post_' . self::JOBS_ACTION, array( $this, 'job_action' ) );
		add_action( 'admin_init', array( $this, 'job_bulk_action' ) );
		add_action( 'admin_post_' . self::STAGING_ACTION, array( $this, 'remove_staging' ) );
		add_action( 'admin_post_' . self::VISIBLE_ACTION, array( $this, 'make_visible' ) );
		add_action( 'admin_notices', array( $this, 'display_hidden_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_notice_confirm' ) );
		$this->guard_staging();
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'clone_site' ) );
		add_action( 'wp_ajax_' . self::PREFLIGHT_ACTION, array( $this, 'preflight' ) );
		add_action( 'wp_ajax_' . self::CANCEL_ACTION, array( $this, 'cancel' ) );
		add_action( 'wp_ajax_' . self::PAUSE_ACTION, array( $this, 'pause' ) );
		add_action( 'wp_ajax_' . self::REPLACE_ACTION, array( $this, 'search_replace' ) );
		add_action( 'wp_ajax_' . self::INFO_ACTION, array( $this, 'source_info' ) );
		add_filter( 'wpmu_drop_tables', array( $this, 'drop_site_tables' ), 20, 2 );
		add_action( 'wp_uninitialize_site', array( $this, 'forget_staging_site' ) );
		add_filter( 'apg_multisite_settings_notices', array( $this, 'add_notices' ) );
	}

	/**
	 * Takes a deleted site out of the network list of test copies.
	 *
	 * @param WP_Site $site Deleted site.
	 */
	public function forget_staging_site( $site ) {
		if ( $site instanceof WP_Site && in_array( (int) $site->blog_id, array_map( 'intval', (array) get_site_option( self::STAGING_SITES, array() ) ), true ) ) {
			self::set_staging( (int) $site->blog_id, false );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param bool $licensed Whether the license is operational.
	 */
	public function boot( $licensed ) {
	}

	/**
	 * When a site is deleted, drops every table with its prefix, not only the WordPress ones: a
	 * cloned site has the tables of every plugin of its source, and nothing else would drop them.
	 *
	 * @param string[] $tables  Tables WordPress is going to drop.
	 * @param int      $site_id Site being deleted.
	 * @return string[]
	 */
	public function drop_site_tables( $tables, $site_id ) {
		global $wpdb;

		if ( is_main_site( $site_id ) ) {
			return $tables;
		}

		$prefix = $wpdb->get_blog_prefix( $site_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table list of a site being deleted.
		$own = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table list of a site being deleted.
		$all = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) );
		$own = array_filter(
			$own,
			function ( $table ) use ( $site_id, $all ) {
				return self::is_site_table( $table, (int) $site_id, $all );
			}
		);

		return array_values( array_unique( array_merge( (array) $tables, $own ) ) );
	}

	/**
	 * Whether a table named like those of a site (wp_404_…) is really one of that site, and not
	 * one of the main site whose name starts with a number: the plugin «404 to 301» keeps
	 * wp_404_to_301 on the main site, and deleting site 404 must not drop it. A table counts as
	 * the site's when its name after the prefix of the site is a table of WordPress, or another
	 * site (or the main one) has a table with that same name. A table of a plugin used only on
	 * that site is then left in the database, as WordPress does, instead of risking another's.
	 *
	 * @param string   $table   Table.
	 * @param int      $site_id Site the name points to.
	 * @param string[] $all     Every table of the network.
	 * @return bool
	 */
	private static function is_site_table( $table, $site_id, array $all ) {
		global $wpdb;

		$prefix = $wpdb->base_prefix . (int) $site_id . '_';
		if ( 0 !== strpos( $table, $prefix ) ) {
			return false;
		}
		$suffix = substr( $table, strlen( $prefix ) );
		if ( in_array( $suffix, $wpdb->tables( 'blog', false ), true ) ) {
			return true;
		}
		static $suffixes = array();
		$key = md5( implode( ',', $all ) );
		if ( ! isset( $suffixes[ $key ] ) ) {
			$suffixes[ $key ] = array();
			$quoted           = preg_quote( $wpdb->base_prefix, '/' );
			foreach ( $all as $name ) {
				if ( preg_match( '/^' . $quoted . '(\d+)_(.+)$/', $name, $match ) ) {
					$suffixes[ $key ][ $match[2] ][ (int) $match[1] ] = true;
				} elseif ( 0 === strpos( $name, $wpdb->base_prefix ) ) {
					$suffixes[ $key ][ substr( $name, strlen( $wpdb->base_prefix ) ) ][0] = true;
				}
			}
		}
		$owners = isset( $suffixes[ $key ][ $suffix ] ) ? $suffixes[ $key ][ $suffix ] : array();
		unset( $owners[ (int) $site_id ] );

		return (bool) $owners;
	}


	/**
	 * Sends a JSON error and exits.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 */
	private function fail( $code, $message ) {
		wp_send_json_error(
			array(
				'code'    => $code,
				'message' => $message,
			),
			400
		);
	}

	/**
	 * Parses "search => replacement" lines.
	 *
	 * @param string $text Lines.
	 * @return array Search => replacement.
	 */
	private function parse_pairs( $text ) {
		$pairs = array();
		foreach ( (array) json_decode( APG_Multisite_Settings::read_pairs( $text ), true ) as $pair ) {
			$pairs[ $pair[0] ] = $pair[1];
		}
		return $pairs;
	}

	/**
	 * Describes a source site: its tables and how many items of each content type it has. AJAX.
	 */
	public function source_info() {
		if ( false === check_ajax_referer( self::INFO_ACTION, 'nonce', false ) ) {
			APG_Multisite_Settings::send_nonce_error();
		}
		if ( ! current_user_can( 'manage_network_options' ) ) {
			$this->fail( 'forbidden', __( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ) );
		}

		global $wpdb;

		$site_id = isset( $_GET['site'] ) ? absint( wp_unslash( $_GET['site'] ) ) : 0;
		if ( ! $site_id || ! APG_Multisite_Network::instance()->site_exists( $site_id ) ) {
			$this->fail( 'source', __( 'Select a valid source site.', 'apg-multisite-suite' ) );
		}

		$prefix = $wpdb->get_blog_prefix( $site_id );
		$posts  = $prefix . 'posts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name built from the prefix.
		$rows  = (array) $wpdb->get_results( "SELECT post_type, COUNT(*) AS n FROM `{$posts}` WHERE post_type NOT IN ( 'revision', 'product_variation' ) GROUP BY post_type ORDER BY post_type" );
		$types = array();
		foreach ( $rows as $row ) {
			$object  = get_post_type_object( $row->post_type );
			$types[] = array(
				'type'  => $row->post_type,
				'label' => ( $object ? $object->labels->name : $row->post_type ) . ' (' . $row->post_type . ')',
				'count' => (int) $row->n,
			);
		}

		wp_send_json_success(
			array(
				'tables' => $this->get_source_tables( $site_id ),
				'types'  => $types,
			)
		);
	}

	/**
	 * Runs the next batch of a job, building it on the first request, and answers the dialog.
	 *
	 * @param array|null $form Form values for a new job; null to continue the job in $state.
	 * @param string     $state Opaque state from the dialog.
	 */
	private function run_request( $form, $state ) {
		// The browser names the operation before the first request: a retried first request finds
		// the job it already started instead of starting another one.
		$op       = $this->operation_key();
		$existing = '' !== $op ? (string) get_site_option( 'apg_multisite_op_' . $op, '' ) : '';
		if ( 0 === strpos( $existing, self::OP_PENDING ) ) {
			// Left by a request that died while building the job (older than ten minutes and
			// nobody creating jobs now): it is not waited for forever.
			global $wpdb;
			$started = (int) substr( $existing, strlen( self::OP_PENDING ) + 1 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
			if ( $started < time() - 10 * MINUTE_IN_SECONDS && '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', $wpdb->base_prefix . 'apg_multisite_trabajos_alta' ) ) ) {
				delete_site_option( 'apg_multisite_op_' . $op );
				delete_site_option( 'apg_multisite_op_cancel_' . $op );
				$this->fail( 'lost', __( 'The job was cut off while it was being created. If a new site was created, delete it from the network, and start again.', 'apg-multisite-suite' ) );
			}
			// The first request is still building the job: ask again in a moment.
			wp_send_json_success(
				array(
					'busy'  => true,
					'state' => '',
				)
			);
		}
		if ( null !== $form && '' !== $existing ) {
			$form  = null;
			$state = $existing;
		}

		if ( null !== $form ) {
			// Jobs are created one at a time, so two of them never pass the "site is free" check
			// together.
			if ( ! APG_Multisite_Clone_Jobs::get_lock( 'apg_multisite_trabajos_alta', 20 ) ) {
				$this->fail( 'busy', __( 'Another job is being created right now. Try again in a few seconds.', 'apg-multisite-suite' ) );
			}
			// The operation exists from now on, before the job is built (creating a site takes
			// time): a cancel sent meanwhile is noted and applied as soon as the job exists.
			if ( '' !== $op ) {
				add_site_option( 'apg_multisite_op_' . $op, self::OP_PENDING . ':' . time() );
			}
			// The backup of the database, when it was asked for, is started before anything changes
			// (building a clone may create its site already); it is the first step of the job.
			$job = null;
			if ( null === $job ) {
				$job = $this->build_job( $form );
			}
			if ( is_wp_error( $job ) ) {
				if ( '' !== $op ) {
					delete_site_option( 'apg_multisite_op_' . $op );
					delete_site_option( 'apg_multisite_op_cancel_' . $op );
				}
				APG_Multisite_Clone_Jobs::release_lock( 'apg_multisite_trabajos_alta' );
				$this->fail( $job->get_error_code(), $job->get_error_message() );
			}
			$job['status']    = 'running';
			$job['created']   = time();
			$job['remaining'] = $this->count_remaining( $job );
			if ( '' !== $op ) {
				$job['op'] = $op;
				if ( get_site_option( 'apg_multisite_op_cancel_' . $op ) ) {
					// Cancelled while it was being built: nothing was copied yet.
					$job['status']  = 'cancelled';
					$job['message'] = __( 'Cancelled before it started. Nothing was copied.', 'apg-multisite-suite' );
					delete_site_option( 'apg_multisite_op_cancel_' . $op );
				}
			}
			APG_Multisite_Clone_Jobs::save( $job );
			if ( '' !== $op ) {
				update_site_option( 'apg_multisite_op_' . $op, $job['id'] );
				// A cancel that arrived while the job was being published is applied now.
				wp_cache_delete( get_current_network_id() . ':apg_multisite_op_cancel_' . $op, 'site-options' );
				if ( 'running' === $job['status'] && get_site_option( 'apg_multisite_op_cancel_' . $op ) ) {
					$job['status']  = 'cancelled';
					$job['message'] = __( 'Cancelled before it started. Nothing was copied.', 'apg-multisite-suite' );
					APG_Multisite_Clone_Jobs::save( $job );
					delete_site_option( 'apg_multisite_op_cancel_' . $op );
				}
			}
			APG_Multisite_Clone_Jobs::release_lock( 'apg_multisite_trabajos_alta' );
			APG_Multisite_Log::add( $this->get_id(), 'clone' !== $job['type'] ? 'replace_start' : 'clone_start', $this->log_data( $job ) );
		} else {
			$job = APG_Multisite_Clone_Jobs::get( (string) strtok( $state, ':' ) );
			if ( ! $job ) {
				$this->fail( 'lost', __( 'The job has been lost. Delete the new site, if it was created, and start again.', 'apg-multisite-suite' ) );
			}
		}

		// The browser advances the job while it is open; if a cron run has it now, it only reports.
		$before = (int) $job['requests'];
		$job    = $this->advance( $job['id'] );
		$busy   = in_array( $job['status'], array( 'running', 'paused' ), true ) && (int) $job['requests'] === $before;

		if ( 'failed' === $job['status'] ) {
			$this->fail( 'step', (string) $job['message'] );
		}
		if ( 'cancelled' === $job['status'] ) {
			$this->fail( 'cancelled', __( 'The job has been cancelled.', 'apg-multisite-suite' ) );
		}

		$response = array(
			'total'     => $job['units'],
			'remaining' => 'done' === $job['status'] ? 0 : max( 1, (int) $job['remaining'] ),
			'state'     => $job['id'] . ':' . $job['requests'],
			'step'      => $this->step_label( $job ),
			// Another request (WP-Cron) has the job, or it is paused: nothing was done by this one.
			'busy'      => $busy,
		);
		if ( 'done' === $job['status'] ) {
			$response['message'] = $job['message'];
		}

		wp_send_json_success( $response );
	}

	/**
	 * Starts a clone job from other code (the converter of multilingual plugins): it is saved,
	 * logged and scheduled like one started from the form.
	 *
	 * @param array $form Values of the clone form, as read_clone_form() returns them.
	 * @return array|WP_Error The job.
	 */
	public function start_job( array $form ) {
		// A caller that names its operation gets the same job when it asks again.
		$op = isset( $form['op'] ) ? sanitize_key( (string) $form['op'] ) : '';
		if ( '' !== $op ) {
			$known = APG_Multisite_Clone_Jobs::get( (string) get_site_option( 'apg_multisite_op_' . $op, '' ) );
			if ( $known ) {
				return $known;
			}
		}

		// One job created at a time, as from the window: two never pass the "site is free" check together.
		if ( ! APG_Multisite_Clone_Jobs::get_lock( 'apg_multisite_trabajos_alta', 20 ) ) {
			return new WP_Error( 'busy', __( 'Another job is being created right now. Try again in a few seconds.', 'apg-multisite-suite' ) );
		}
		$job = $this->build_job( $form );
		if ( is_wp_error( $job ) ) {
			APG_Multisite_Clone_Jobs::release_lock( 'apg_multisite_trabajos_alta' );
			return $job;
		}

		$job['status']    = 'running';
		$job['created']   = time();
		$job['remaining'] = $this->count_remaining( $job );
		if ( '' !== $op ) {
			$job['op'] = $op;
			update_site_option( 'apg_multisite_op_' . $op, $job['id'] );
		}
		APG_Multisite_Clone_Jobs::save( $job );
		APG_Multisite_Clone_Jobs::release_lock( 'apg_multisite_trabajos_alta' );
		APG_Multisite_Log::add( $this->get_id(), 'clone_start', $this->log_data( $job ) );
		APG_Multisite_Clone_Jobs::schedule( $job['id'] );

		return $job;
	}

	/**
	 * Starts a copy of tables under another prefix, with the addresses replaced, for code that is
	 * not the clone form: the staging of a single website, whose tables live next to those of
	 * the website in the same database. Same engine as a clone (a table only replaces its copy
	 * once complete, batches that can be repeated), without the steps of a network site. The
	 * caller advances it with advance(); nothing is scheduled here.
	 *
	 * @param array $args tables (full names), source_prefix, target_prefix, pairs (search => replace).
	 * @return array|WP_Error The job.
	 */
	public function start_copy( array $args ) {
		$source_prefix = (string) $args['source_prefix'];
		$target_prefix = (string) $args['target_prefix'];
		if ( '' === $target_prefix || $source_prefix === $target_prefix || ! preg_match( '/^[A-Za-z0-9_]+$/', $source_prefix . $target_prefix ) ) {
			return new WP_Error( 'prefix', __( 'The prefix of the copy is not valid.', 'apg-multisite-suite' ) );
		}
		$keep   = function ( $table ) use ( $source_prefix ) {
			return 0 === strpos( (string) $table, $source_prefix ) && preg_match( '/^[A-Za-z0-9_]+$/', (string) $table );
		};
		$tables = array_values( array_filter( (array) $args['tables'], $keep ) );

		$job              = array(
			'id'            => strtolower( wp_generate_password( 12, false ) ),
			'type'          => 'copy',
			'mode'          => 'new',
			'requests'      => 0,
			'index'         => 0,
			'last'          => null,
			'offset'        => 0,
			'skipped'       => array(),
			'changed'       => 0,
			'touched'       => array(),
			'dry'           => false,
			'backup'        => false,
			'status'        => 'running',
			'source'        => 0,
			'target'        => 0,
			'content'       => 'all',
			'types'         => array(),
			'from'          => '',
			'to'            => '',
			'flags'         => array(),
			'source_prefix' => $source_prefix,
			'target_prefix' => $target_prefix,
			'tables'        => $tables,
			'pairs'         => $this->with_variants( (array) $args['pairs'] ),
			'step'          => 'tables',
			'units'         => count( $tables ) * 2 + 1,
			'created'       => time(),
		);
		$job['remaining'] = $this->count_remaining( $job );
		APG_Multisite_Clone_Jobs::save( $job );

		return $job;
	}

	/**
	 * Nonce action of the window that sends the request: the clone or the search and replace.
	 *
	 * @return string
	 */
	private function job_nonce_action() {
		return false !== check_ajax_referer( self::REPLACE_ACTION, 'nonce', false ) ? self::REPLACE_ACTION : self::AJAX_ACTION;
	}

	/**
	 * Key of the operation sent by the browser, or ''.
	 *
	 * @return string
	 */
	private function operation_key() {
		$op = isset( $_POST['apg_multisite_op'] ) ? sanitize_key( wp_unslash( $_POST['apg_multisite_op'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the callers.
		return strlen( $op ) >= 12 ? substr( $op, 0, 32 ) : '';
	}

	/**
	 * Job of the request: from its state, or from the key of its operation when the first answer
	 * has not arrived yet.
	 *
	 * @return string Job ID, or ''.
	 */
	private function requested_job() {
		$state = isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the callers.
		$id    = sanitize_key( (string) strtok( $state, ':' ) );
		$op    = $this->operation_key();

		return '' !== $id ? $id : ( '' !== $op ? (string) get_site_option( 'apg_multisite_op_' . $op, '' ) : '' );
	}

	/**
	 * Pauses or resumes a job from its progress window, on the server: WP-Cron stops or goes on
	 * with it too. AJAX.
	 */
	public function pause() {
		APG_Multisite_Settings::check_ajax_request( $this->job_nonce_action(), 'manage_network_options', false );

		$id     = $this->requested_job();
		$resume = isset( $_POST['do'] ) && 'resume' === $_POST['do']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.

		// The batch running now ends within seconds: wait for it.
		$locked = '' !== $id && APG_Multisite_Clone_Jobs::get_lock( APG_Multisite_Clone_Jobs::OPTION_PREFIX . $id, 30 );
		$job    = $locked ? APG_Multisite_Clone_Jobs::get( $id ) : null;
		if ( ! $job ) {
			$this->fail( 'busy', __( 'The job could not be paused now. Pause it from the job list.', 'apg-multisite-suite' ) );
		}

		if ( $resume && 'paused' === $job['status'] ) {
			$job['status'] = 'running';
		} elseif ( ! $resume && 'running' === $job['status'] ) {
			$job['status'] = 'paused';
		}
		APG_Multisite_Clone_Jobs::save( $job );
		APG_Multisite_Clone_Jobs::unlock( $id );
		if ( 'running' === $job['status'] ) {
			APG_Multisite_Clone_Jobs::schedule( $id );
		}

		wp_send_json_success( array( 'status' => $job['status'] ) );
	}

	/**
	 * Advances a job for a few seconds, if no other request is advancing it, and saves it. When it
	 * is not finished, a background run is scheduled, so it goes on with the browser closed.
	 *
	 * @param string $id Job ID.
	 * @return array The job as it is now.
	 */
	public function advance( $id ) {
		$job = APG_Multisite_Clone_Jobs::get( $id );
		if ( ! $job || 'running' !== $job['status'] || ! APG_Multisite_Clone_Jobs::lock( $id ) ) {
			return $job ? $job : array(
				'status'  => 'failed',
				'message' => __( 'The job has been lost.', 'apg-multisite-suite' ),
			);
		}

		// Read again under the lock: it may have changed while waiting for it.
		$job = APG_Multisite_Clone_Jobs::get( $id );
		if ( 'running' === $job['status'] ) {
			// The next run is scheduled before working: if this one dies, the job is not left alone.
			APG_Multisite_Clone_Jobs::schedule( $id );
			@set_time_limit( 60 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Long step; some hosts forbid raising the limit, and then the step goes on with theirs.
			$started = microtime( true );
			global $wpdb;
			do {
				/*
				 * Every step and the saving of the job go in one transaction: the rows a search and
				 * replace changes and its progress are kept together, so a request that dies never
				 * replaces the same rows twice. Steps that change tables (copies, renames) commit
				 * on their own and are written so that repeating them is harmless.
				 */
				$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction of a step and its progress.
				APG_Multisite_Translations::$outer_transaction = true;
				$job = $this->run_step( $job );
				APG_Multisite_Translations::$outer_transaction = false;
				// The rows of the step stay only if its progress is saved with them.
				if ( ! APG_Multisite_Clone_Jobs::save( $job ) || false === $wpdb->query( 'COMMIT' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
					$job = APG_Multisite_Clone_Jobs::get( $id );
					break;
				}
			} while ( 'done' !== $job['step'] && empty( $job['error'] ) && microtime( true ) - $started < self::TIME_BUDGET );

			++$job['requests'];
			$job['remaining'] = $this->count_remaining( $job );

			if ( ! empty( $job['error'] ) ) {
				$job = $this->finish_failed( $job );
			} elseif ( 'done' === $job['step'] ) {
				$job['status']  = 'done';
				$job            = APG_Multisite_Clone_Jobs::note_end( $job );
				$job['message'] = $this->final_message( $job ) . ( ! empty( $job['db_backup_message'] ) ? ' ' . $job['db_backup_message'] : '' );
				$this->log_failures( $job );
				APG_Multisite_Log::add( $this->get_id(), 'clone' !== $job['type'] ? 'replace_done' : 'clone_done', $this->log_data( $job, array( 'message' => $job['message'] ) ) );
			}
			APG_Multisite_Clone_Jobs::save( $job );
		}
		APG_Multisite_Clone_Jobs::unlock( $id );

		if ( 'running' === $job['status'] ) {
			APG_Multisite_Clone_Jobs::schedule( $id );
		}

		return $job;
	}

	/**
	 * A job could not go on: an overwrite is undone at once, so the target is never left half
	 * copied, and the failure is logged.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function finish_failed( array $job ) {
		$job['status']  = 'failed';
		$job['message'] = (string) $job['error'];

		if ( APG_Multisite_Clone_Jobs::has_backup( $job ) ) {
			$job             = APG_Multisite_Clone_Jobs::restore( $job );
			$job['message'] .= ' ' . ( empty( $job['restore_failed'] ) ? __( 'The target site has been restored as it was before the clone.', 'apg-multisite-suite' ) : __( 'The target site could not be put back entirely: undo the job from the job list.', 'apg-multisite-suite' ) );
		} elseif ( isset( $job['mode'] ) && 'new' === $job['mode'] ) {
			$job['message'] .= ' ' . __( 'Delete the new site from the job list and start again.', 'apg-multisite-suite' );
		}

		$this->log_failures( $job );
		APG_Multisite_Log::add( $this->get_id(), 'clone' !== $job['type'] ? 'replace_done' : 'clone_done', $this->log_data( $job, array( 'message' => $job['message'] ), 'failed' ) );

		return $job;
	}

	/**
	 * Background run of a job. WP-Cron callback.
	 *
	 * @param string $id Job ID.
	 */
	public function advance_from_cron( $id ) {
		$this->advance( sanitize_key( (string) $id ) );
	}

	/**
	 * Common data of the log rows of a job.
	 *
	 * @param array  $job    Job.
	 * @param array  $detail Detail.
	 * @param string $status ok|failed.
	 * @return array
	 */
	private function log_data( array $job, array $detail = array(), $status = 'ok' ) {
		return array(
			'status'      => $status,
			'blog_id'     => (int) $job['source'],
			'target_blog' => (int) $job['target'],
			'job'         => $job['id'],
			'reference'   => isset( $job['mode'] ) ? $job['mode'] : 'replace',
			'detail'      => $detail,
		);
	}

	/**
	 * Logs, one row each, the files that could not be copied (they can be retried) and the values
	 * the search and replace left as they were.
	 *
	 * @param array $job Job.
	 */
	private function log_failures( array $job ) {
		foreach ( isset( $job['skipped_rows'] ) ? (array) $job['skipped_rows'] : array() as $row ) {
			APG_Multisite_Log::add(
				$this->get_id(),
				'value',
				$this->log_data(
					$job,
					array(
						'table'   => $row[0],
						'row'     => $row[1],
						'column'  => $row[2],
						'message' => 'update' === $row[3] ? __( 'The database refused the change.', 'apg-multisite-suite' ) : __( 'Serialised data that could not be rebuilt safely (objects of other classes, very deep data or two keys that would become one).', 'apg-multisite-suite' ),
					),
					'failed'
				)
			);
		}
	}

	/**
	 * Text of a file error.
	 *
	 * @param string $code link|folder|copy.
	 * @return string
	 */
	private function file_error( $code ) {
		switch ( $code ) {
			case 'link':
				return __( 'Symbolic link: links are never followed nor written through.', 'apg-multisite-suite' );
			case 'folder':
				return __( 'The folder could not be created.', 'apg-multisite-suite' );
		}
		return __( 'The file could not be copied (no permission or no space).', 'apg-multisite-suite' );
	}

	/**
	 * Retries copying a file that failed. Callback of the activity log.
	 *
	 * @param array $row Log row.
	 * @return true|WP_Error
	 */
	public function retry_file( array $row ) {
		$detail = $row['detail'];
		if ( empty( $detail['path'] ) || false !== strpos( (string) $detail['path'], '..' ) || empty( $detail['source'] ) || empty( $detail['target'] ) || empty( $row['job'] ) ) {
			return new WP_Error( 'retry', __( 'This operation cannot be retried.', 'apg-multisite-suite' ) );
		}

		// Only for a job that finished and was not undone, and never while it works.
		$id = (string) $row['job'];
		if ( ! APG_Multisite_Clone_Jobs::lock( $id ) ) {
			return new WP_Error( 'retry', __( 'The job is working right now. Try again in a few seconds.', 'apg-multisite-suite' ) );
		}
		$job = APG_Multisite_Clone_Jobs::get( $id );
		if ( ! $job || 'done' !== $job['status'] ) {
			APG_Multisite_Clone_Jobs::unlock( $id );
			return new WP_Error( 'retry', __( 'The job of this file did not finish, or was undone: the file is not copied.', 'apg-multisite-suite' ) );
		}

		// A file outside the uploads of the job (the own folder of a site) is only retried when the
		// log says where its backup goes; otherwise the undo would put it in the wrong place.
		$base = untrailingslashit( (string) $job['target_uploads']['basedir'] );
		if ( untrailingslashit( (string) $detail['target'] ) !== $base && ( empty( $detail['backup'] ) || false !== strpos( (string) $detail['backup'], '..' ) || untrailingslashit( (string) $detail['target'] ) . '/' . $detail['path'] !== $base . '/' . $detail['backup'] ) ) {
			APG_Multisite_Clone_Jobs::unlock( $id );
			return new WP_Error( 'retry', __( 'This operation cannot be retried.', 'apg-multisite-suite' ) );
		}

		$source      = $detail['source'] . '/' . $detail['path'];
		$destination = $detail['target'] . '/' . $detail['path'];
		$error       = '';
		$from_root   = realpath( $detail['source'] );
		$from        = realpath( $source );
		$real        = wp_mkdir_p( dirname( $destination ) ) ? realpath( dirname( $destination ) ) : false;
		$root        = realpath( $detail['target'] );

		if ( is_link( $source ) || is_link( $destination ) || ! is_file( $source ) || false === $from || false === $from_root || 0 !== strpos( $from, $from_root . DIRECTORY_SEPARATOR ) ) {
			$error = 'link';
		} elseif ( false === $real || false === $root || ( $real !== $root && 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) ) {
			$error = 'folder';
		} else {
			$error = $this->install_file( $job, $source, $destination, ! empty( $detail['backup'] ) && false === strpos( (string) $detail['backup'], '..' ) ? (string) $detail['backup'] : (string) $detail['path'] );
		}

		// Saved also when it failed: the backup of the file may have changed on the way.
		APG_Multisite_Clone_Jobs::save( $job );
		APG_Multisite_Clone_Jobs::unlock( $id );

		return '' === $error ? true : new WP_Error( 'retry', $this->file_error( $error ) );
	}

	/**
	 * Message shown when a job ends.
	 *
	 * @param array $job Job.
	 * @return string
	 */
	private function final_message( array $job ) {
		if ( 'address' === $job['type'] ) {
			$move    = $job['moves'][ $job['source'] ];
			$new     = ( is_ssl() ? 'https://' : 'http://' ) . $move[2] . $move[3];
			$message = $job['dry']
				? sprintf(
					/* translators: 1: number of rows, 2: number of tables. */
					__( 'Simulation finished: %1$d rows in %2$d tables hold the old address and would change.', 'apg-multisite-suite' ),
					$job['changed'],
					count( $job['touched'] )
				)
				: sprintf(
					/* translators: 1: new address, 2: number of rows. */
					__( 'The site is now at %1$s (%2$d rows updated in the network).', 'apg-multisite-suite' ),
					$new,
					$job['changed']
				);
			if ( ! $job['dry'] && $job['main'] ) {
				$message .= ' ' . __( 'Sign in again at the new address.', 'apg-multisite-suite' );
			}
			return $message;
		}
		if ( 'copy' === $job['type'] ) {
			$message = __( 'The tables have been copied.', 'apg-multisite-suite' );
		} elseif ( 'replace' === $job['type'] ) {
			$message = sprintf(
				/* translators: 1: number of rows, 2: number of tables. */
				$job['dry'] ? __( 'Simulation finished: %1$s in %2$s would change.', 'apg-multisite-suite' ) : __( 'Search and replace finished: %1$s changed in %2$s.', 'apg-multisite-suite' ),
				/* translators: %s: number of rows. */
				sprintf( _n( '%s row', '%s rows', (int) $job['changed'], 'apg-multisite-suite' ), number_format_i18n( (int) $job['changed'] ) ),
				/* translators: %s: number of tables. */
				sprintf( _n( '%s table', '%s tables', count( $job['touched'] ), 'apg-multisite-suite' ), number_format_i18n( count( $job['touched'] ) ) )
			);
		} else {
			$message = sprintf(
				/* translators: %s: address of the target site. */
				__( 'The site has been cloned: %s.', 'apg-multisite-suite' ),
				$job['target_home']
			);
		}

		if ( ! empty( $job['skipped'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: list of database tables. */
				__( 'The addresses inside these tables could not be updated: they have no key to find each row, and the new text contains the old one, so a row could be changed twice. %s.', 'apg-multisite-suite' ),
				implode( ', ', array_unique( $job['skipped'] ) )
			);
		}

		if ( ! empty( $job['skipped_rows'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of values. */
				_n( '%d value holds the text but could not be changed safely; it is listed in the log.', '%d values hold the text but could not be changed safely; they are listed in the log.', count( $job['skipped_rows'] ), 'apg-multisite-suite' ),
				count( $job['skipped_rows'] )
			);
		}

		if ( ! empty( $job['failed_files'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of files. */
				_n( '%d file could not be copied (no permission, or a symbolic link); it is listed in the log.', '%d files could not be copied (no permission, or symbolic links); they are listed in the log.', (int) $job['failed_files'], 'apg-multisite-suite' ),
				(int) $job['failed_files']
			);
		}

		if ( ! empty( $job['added_tables'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: list of database tables. */
				__( 'These tables were copied too, because the chosen ones need them: %s.', 'apg-multisite-suite' ),
				implode( ', ', $job['added_tables'] )
			);
		}

		if ( ! empty( $job['plugin_tables'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: list of database tables. */
				__( 'These tables were copied whole, because the content types and the dates only filter the content tables of WordPress and WooCommerce: %s.', 'apg-multisite-suite' ),
				implode( ', ', array_slice( $job['plugin_tables'], 0, 5 ) ) . ( count( $job['plugin_tables'] ) > 5 ? '…' : '' )
			);
		}

		return $message;
	}

	/**
	 * Clone tool. AJAX.
	 */
	public function clone_site() {
		// A network-wide tool that can overwrite any site: network administrators only. Creating a
		// site needs create_sites on top of that (checked by build_job()).
		$state = $this->job_request_state( self::AJAX_ACTION );

		$this->run_request( '' === $state ? $this->read_clone_form() : null, $state );
	}

	/**
	 * Checks a request of a job tool (its nonce, the rights of the user and that the module is
	 * on) and returns the state sent by its window.
	 *
	 * @param string $action AJAX action, and nonce action, of the tool.
	 * @return string State, '' for the first request.
	 */
	private function job_request_state( $action ) {
		if ( false === check_ajax_referer( $action, 'nonce', false ) ) {
			APG_Multisite_Settings::send_nonce_error();
		}
		// Cloning into a new site and search and replace are free; the change of address is not.
		$license = false;
		APG_Multisite_Settings::check_ajax_request( $action, 'manage_network_options', $license );

		if ( ! APG_Multisite::is_module_enabled( $this->get_id() ) ) {
			$this->fail( 'module_off', __( 'The module is off.', 'apg-multisite-suite' ) );
		}

		return isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : '';
	}

	/**
	 * Values of the clone form sent with the request. The callers verify the nonce first.
	 *
	 * @return array
	 */
	private function read_clone_form() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by the callers.
		$text = function ( $key ) {
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};
		$list = function ( $key ) {
			return isset( $_POST[ $key ] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST[ $key ] ) ) : array();
		};

		$form = array(
			'source'     => absint( $text( 'apg_multisite_clone_source' ) ),
			'mode'       => 'new',
			'slug'       => strtolower( $text( 'apg_multisite_clone_slug' ) ),
			'address'    => 'domain' === $text( 'apg_multisite_clone_address' ) ? 'domain' : 'network',
			'domain'     => strtolower( $text( 'apg_multisite_clone_domain' ) ),
			'target'     => absint( $text( 'apg_multisite_clone_target' ) ),
			'title'      => $text( 'apg_multisite_clone_title' ),
			'locale'     => $text( 'apg_multisite_clone_locale' ),
			'content'    => $text( 'apg_multisite_clone_content' ),
			'types'      => array_map( 'sanitize_key', $list( 'apg_multisite_clone_types' ) ),
			'from'       => $text( 'apg_multisite_clone_from' ),
			'to'         => $text( 'apg_multisite_clone_to' ),
			'tables'     => $list( 'apg_multisite_clone_tables' ),
			'tables_set' => $text( 'apg_multisite_clone_tables_set' ),
			'pairs'      => isset( $_POST['apg_multisite_clone_pairs'] ) ? APG_Multisite_Settings::read_pairs( wp_unslash( $_POST['apg_multisite_clone_pairs'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in read_pairs().
			'flags'      => array(),
		);
		foreach ( array( 'users', 'relationships', 'staging' ) as $flag ) {
			$form['flags'][ $flag ] = 'yes' === $text( 'apg_multisite_clone_' . $flag );
		}
		$form['flags']['link'] = false;
		// Its own copy of the files ('yes' is how it was saved before there was a choice). Without
		// shared files there is no choice: a clone without its files would have no images.
		$form['flags']['files'] = ! APG_Multisite_Media_Module::is_sharing() || in_array( $text( 'apg_multisite_clone_files' ), array( 'copy', 'yes' ), true );
		$form['full_backup']    = false;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $form;
	}

	/**
	 * Plan of a clone, before anything is done: what is copied, how much it takes and whether
	 * there is room for it. AJAX.
	 */
	public function preflight() {
		if ( false === check_ajax_referer( self::AJAX_ACTION, 'nonce', false ) ) {
			APG_Multisite_Settings::send_nonce_error();
		}
		// What needs the license (overwriting, linking, the backup) is checked in read_clone_form().
		APG_Multisite_Settings::check_ajax_request( self::AJAX_ACTION, 'manage_network_options', false );

		$plan = $this->build_job( $this->read_clone_form(), true );
		if ( is_wp_error( $plan ) ) {
			$this->fail( $plan->get_error_code(), $plan->get_error_message() );
		}

		wp_send_json_success( $this->describe_plan( $plan ) );
	}

	/**
	 * Text of the plan of a clone, and whether it can start.
	 *
	 * @param array $plan Plan from build_job().
	 * @return array html (escaped here) and ok.
	 */
	private function describe_plan( array $plan ) {
		global $wpdb;

		$sizes = array();
		$rows  = 0;
		// The tables copied without their rows add nothing.
		$with_rows = array_values( array_diff( $plan['tables'], $plan['structure'] ) );
		if ( $with_rows ) {
			$placeholders = implode( ',', array_fill( 0, count( $with_rows ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per table.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT TABLE_NAME AS t, DATA_LENGTH + INDEX_LENGTH AS b, TABLE_ROWS AS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ( {$placeholders} )", $with_rows ) ) as $row ) {
				$sizes[ $row->t ] = (int) $row->b;
				$rows            += (int) $row->r;
			}
		}
		$database = array_sum( $sizes );

		$items    = array();
		$warnings = array();
		$ok       = true;

		$items[] = 'over' === $plan['mode']
			/* translators: %s: site name. */
			? sprintf( __( 'Overwrite %s. What it has now is kept, to undo the clone from the job list.', 'apg-multisite-suite' ), $this->site_label( (int) $plan['target'] ) )
			/* translators: %s: address of the new site. */
			: sprintf( __( 'Create the site %s.', 'apg-multisite-suite' ), $plan['address'] );
		$items[] = sprintf(
			/* translators: 1: number of tables, 2: size, 3: number of rows. */
			__( 'Copy %1$d tables (%2$s, about %3$s rows).', 'apg-multisite-suite' ),
			count( $plan['tables'] ),
			size_format( $database, 1 ),
			number_format_i18n( $rows )
		);
		if ( $plan['added_tables'] ) {
			/* translators: %s: list of tables. */
			$items[] = sprintf( __( 'Some tables are added because the chosen ones need them: %s.', 'apg-multisite-suite' ), implode( ', ', $plan['added_tables'] ) );
		}
		if ( $plan['plugin_tables'] ) {
			/* translators: %s: list of tables. */
			$warnings[] = sprintf( __( 'These tables are copied whole, because the content types and the dates only filter the content tables of WordPress and WooCommerce: %s.', 'apg-multisite-suite' ), implode( ', ', $plan['plugin_tables'] ) );
		}

		if ( ! empty( $plan['flags']['files'] ) && ! APG_Multisite_Media_Module::is_sharing() ) {
			switch_to_blog( (int) $plan['source'] );
			$uploads = wp_upload_dir( null, false );
			restore_current_blog();
			list( $count, $bytes, $complete ) = $this->measure_folder( (string) $uploads['basedir'], is_main_site( (int) $plan['source'] ) );
			$items[]                          = sprintf(
				/* translators: 1: number of files, 2: size. */
				$complete ? __( 'Copy %1$s files (%2$s).', 'apg-multisite-suite' ) : __( 'Copy more than %1$s files (more than %2$s).', 'apg-multisite-suite' ),
				number_format_i18n( $count ),
				size_format( $bytes, 1 )
			);
			$free = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not allowed on every host.
			if ( false !== $free && $free < $bytes * 1.1 ) {
				$ok         = false;
				$warnings[] = sprintf(
					/* translators: 1: free space, 2: space needed. */
					__( 'There is not enough disk space: %1$s free, %2$s needed. Free some space first.', 'apg-multisite-suite' ),
					size_format( $free, 1 ),
					size_format( $bytes * 1.1, 1 )
				);
			}
		}

		if ( ! empty( $plan['flags']['files'] ) && APG_Multisite_Media_Module::is_sharing() ) {
			// Its own copy of the shared files: those of the media items of the source.
			$posts = $wpdb->get_blog_prefix( (int) $plan['source'] ) . 'posts';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table of the source site, name built from the prefix.
			$media   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$posts}` WHERE post_type = 'attachment'" );
			$items[] = sprintf(
				/* translators: %s: number of media items. */
				__( 'Give the target site its own copy of the files of %s media items, with their sizes, in its own folder.', 'apg-multisite-suite' ),
				number_format_i18n( $media )
			);
		} elseif ( APG_Multisite_Media_Module::is_sharing() ) {
			$items[] = __( 'Share the uploaded files with the source site: only the files it keeps in its own folder are copied.', 'apg-multisite-suite' );
		}

		if ( ! empty( $plan['flags']['staging'] ) ) {
			$items[] = __( 'Make it a test environment: no emails, no payments other than offline ones, no webhooks, no scheduled tasks of plugins, hidden from search engines.', 'apg-multisite-suite' );
		} elseif ( 'over' === $plan['mode'] ) {
			$items[] = __( 'The site keeps the visibility in search engines it has now.', 'apg-multisite-suite' );
		} else {
			$items[] = __( 'The new site is hidden from search engines until you make it visible.', 'apg-multisite-suite' );
		}

		// Only an overwritten site keeps a copy of what it had, to undo the clone.
		if ( 'over' === $plan['mode'] ) {
			$items[] = sprintf(
				/* translators: %s: size. */
				__( 'The database grows by about %s while the copy is kept.', 'apg-multisite-suite' ),
				size_format( $database, 1 )
			);
		}
		$items[] = __( 'It runs on the server: you can close this window and follow it in the job list.', 'apg-multisite-suite' );

		$html = '<ul class="apg-multisite-plan">';
		foreach ( $items as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		$html .= '</ul>';
		foreach ( $warnings as $warning ) {
			$html .= wp_get_admin_notice(
				esc_html( $warning ),
				array(
					'type'               => 'warning',
					'additional_classes' => array( 'inline' ),
				)
			);
		}

		return array(
			'html' => $html,
			'ok'   => $ok,
		);
	}

	/**
	 * Number and size of the files of a folder, counted for three seconds at most.
	 *
	 * @param string $folder    Folder.
	 * @param bool   $main_site Whether it is the uploads folder of the main site (the folders of
	 *                          the other sites and the backups inside it are left out).
	 * @return array Count, bytes and whether everything was counted.
	 */
	private function measure_folder( $folder, $main_site ) {
		$folder = untrailingslashit( $folder );
		$count  = 0;
		$bytes  = 0;
		if ( ! is_dir( $folder ) ) {
			return array( 0, 0, true );
		}

		$started  = microtime( true );
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			$path = $file->getPathname();
			if ( $main_site && ( 0 === strpos( $path, $folder . '/sites/' ) || 0 === strpos( $path, $folder . '/' . APG_Multisite_Clone_Jobs::FILES_FOLDER ) ) ) {
				continue;
			}
			if ( $file->isFile() && ! $file->isLink() ) {
				++$count;
				$bytes += (int) $file->getSize();
			}
			if ( microtime( true ) - $started > 3 ) {
				return array( $count, $bytes, false );
			}
		}

		return array( $count, $bytes, true );
	}

	/**
	 * Cancels a running job from its progress window: an overwrite is undone. AJAX.
	 */
	public function cancel() {
		// Cancelling also works without a license: it only stops and undoes.
		APG_Multisite_Settings::check_ajax_request( $this->job_nonce_action(), 'manage_network_options', false );

		$id = $this->requested_job();

		// The job is still being built: the cancel is noted and applied as soon as it exists.
		$op = $this->operation_key();
		if ( 0 === strpos( $id, self::OP_PENDING ) && '' !== $op ) {
			update_site_option( 'apg_multisite_op_cancel_' . $op, 1 );
			// Read again: if the job was published meanwhile, it is cancelled like any other.
			wp_cache_delete( get_current_network_id() . ':apg_multisite_op_' . $op, 'site-options' );
			$id = (string) get_site_option( 'apg_multisite_op_' . $op, '' );
			if ( 0 === strpos( $id, self::OP_PENDING ) ) {
				wp_send_json_success( array( 'message' => __( 'Cancelled before it started. Nothing was copied.', 'apg-multisite-suite' ) ) );
			}
		}

		// The batch running now ends within seconds: wait for it.
		// The same locks as every other route: the job and its site, waiting for a batch at work.
		$locked = APG_Multisite_Clone_Jobs::lock( $id, 30 );
		$job    = APG_Multisite_Clone_Jobs::get( $id );
		if ( ! $locked || ! $job ) {
			$this->fail( 'busy', __( 'The job could not be stopped now. Cancel it from the job list.', 'apg-multisite-suite' ) );
		}

		if ( in_array( $job['status'], array( 'running', 'paused' ), true ) ) {
			$undo           = APG_Multisite_Clone_Jobs::has_backup( $job );
			$job            = $undo ? APG_Multisite_Clone_Jobs::restore( $job ) : $job;
			$job['status']  = 'cancelled';
			$job['message'] = $undo ? ( empty( $job['restore_failed'] ) ? __( 'Cancelled. The site is as it was before.', 'apg-multisite-suite' ) : __( 'Cancelled, but the site could not be put back entirely: undo it again.', 'apg-multisite-suite' ) ) : __( 'Cancelled.', 'apg-multisite-suite' );
			APG_Multisite_Clone_Jobs::save( $job );
			APG_Multisite_Log::add( $this->get_id(), 'job_cancel', $this->log_data( $job ) );
		}
		APG_Multisite_Clone_Jobs::unlock( $id );

		wp_send_json_success( array( 'message' => $job['message'] ) );
	}

	/**
	 * Search and replace tool. AJAX.
	 */
	public function search_replace() {
		$state = $this->job_request_state( self::REPLACE_ACTION );
		$form  = null;

		if ( '' === $state ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by job_request_state().
			$form = array(
				'type'        => 'replace',
				'site'        => isset( $_POST['apg_multisite_sr_site'] ) ? absint( wp_unslash( $_POST['apg_multisite_sr_site'] ) ) : 0,
				'pairs'       => isset( $_POST['apg_multisite_sr_pairs'] ) ? APG_Multisite_Settings::read_pairs( wp_unslash( $_POST['apg_multisite_sr_pairs'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in read_pairs().
				'dry'         => isset( $_POST['apg_multisite_sr_dry'] ) && 'yes' === $_POST['apg_multisite_sr_dry'],
				'full_backup' => false,
			);
			// phpcs:enable WordPress.Security.NonceVerification.Missing
		}

		$this->run_request( $form, $state );
	}



	/**
	 * Path of wp-config.php: in the WordPress folder or in the one above it, as WordPress looks
	 * for it. '' when there is none.
	 *
	 * @return string
	 */
	public static function config_file() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		if ( file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
			return dirname( ABSPATH ) . '/wp-config.php';
		}
		return '';
	}


	/**
	 * Applies the replacements to a text: a whole value that is an old address (EXACT keys), or
	 * every occurrence of the other keys.
	 *
	 * @param string $text  Text.
	 * @param array  $pairs Search => replacement.
	 * @return string
	 */
	private function apply_pairs( $text, array $pairs ) {
		return APG_Multisite_Replacer::apply_pairs( $text, $pairs );
	}


	/**
	 * Terms of a site in the linkable taxonomies of some content types.
	 *
	 * @param int      $site_id Site.
	 * @param string[] $types   Content types.
	 * @return WP_Term[]
	 */
	private function linkable_terms( $site_id, array $types ) {
		switch_to_blog( $site_id );
		$taxonomies = array();
		foreach ( $types as $post_type ) {
			foreach ( get_object_taxonomies( $post_type ) as $taxonomy ) {
				if ( APG_Multisite_Cloner::is_linkable_taxonomy( $taxonomy ) ) {
					$taxonomies[] = $taxonomy;
				}
			}
		}
		$terms = $taxonomies ? get_terms(
			array(
				'taxonomy'   => array_unique( $taxonomies ),
				'hide_empty' => false,
			)
		) : array();
		restore_current_blog();

		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * Builds a job: validates the form and, for a new site, creates it.
	 *
	 * @param array $form Form values.
	 * @param bool  $plan Only work out what would be done: the new site is not created.
	 * @return array|WP_Error Job, or the plan.
	 */
	private function build_job( array $form, $plan = false ) {
		global $wpdb;

		$network = APG_Multisite_Network::instance();
		$base    = array(
			'id'       => strtolower( wp_generate_password( 12, false ) ),
			'type'     => 'clone',
			'requests' => 0,
			'index'    => 0,
			'last'     => null,
			'offset'   => 0,
			'skipped'  => array(),
			'changed'  => 0,
			'touched'  => array(),
			'dry'      => false,
			'backup'   => true,
			'status'   => 'running',
		);


		// Search and replace on one site: the "source" and the "target" are the same tables.
		if ( isset( $form['type'] ) && 'replace' === $form['type'] ) {
			$site  = (int) $form['site'];
			$pairs = $this->parse_pairs( $form['pairs'] );
			if ( ! $site || ! $network->site_exists( $site ) ) {
				return new WP_Error( 'site', __( 'Select a valid site.', 'apg-multisite-suite' ) );
			}
			if ( APG_Multisite_Clone_Jobs::busy_on( $site ) ) {
				return new WP_Error( 'busy', __( 'Another job is working on that site. Wait until it ends, or cancel it from the job list.', 'apg-multisite-suite' ) );
			}
			if ( empty( $pairs ) ) {
				return new WP_Error( 'pairs', __( 'Write at least one replacement: what is searched and what replaces it.', 'apg-multisite-suite' ) );
			}
			$prefix = $wpdb->get_blog_prefix( $site );
			$tables = $this->get_source_tables( $site );

			return array_merge(
				$base,
				array(
					'type'          => 'replace',
					'source'        => $site,
					'target'        => $site,
					'source_prefix' => $prefix,
					'target_prefix' => $prefix,
					'tables'        => $tables,
					'pairs'         => $this->with_variants( $pairs ),
					'dry'           => ! empty( $form['dry'] ),
					'step'          => 'replace',
					'units'         => count( $tables ) + 1,
				)
			);
		}

		/*
		 * The form says whether its table list was loaded: an empty choice then means "no table",
		 * which is never what anyone wants (it used to copy every table). Requests without the
		 * list (scripts) copy every table.
		 */
		if ( isset( $form['tables_set'] ) && 'loading' === $form['tables_set'] ) {
			return new WP_Error( 'tables', __( 'Wait until the tables of the source site have loaded.', 'apg-multisite-suite' ) );
		}
		if ( isset( $form['tables_set'] ) && '1' === $form['tables_set'] && ! array_filter( (array) $form['tables'] ) ) {
			return new WP_Error( 'tables', __( 'Choose at least one table to copy.', 'apg-multisite-suite' ) );
		}

		$source = (int) $form['source'];
		$mode   = 'over' === $form['mode'] ? 'over' : 'new';
		$title  = (string) $form['title'];
		$locale = (string) $form['locale'];

		if ( ! $source || ! $network->site_exists( $source ) ) {
			return new WP_Error( 'source', __( 'Select a valid source site.', 'apg-multisite-suite' ) );
		}
		if ( '' !== $locale && ! array_key_exists( $locale, APG_Multisite_Languages::get_locale_choices() ) ) {
			$locale = '';
		}

		if ( 'over' === $mode ) {
			$target = (int) $form['target'];
			if ( ! $target || ! $network->site_exists( $target ) || is_main_site( $target ) ) {
				return new WP_Error( 'target', __( 'Select a valid site to overwrite. The main site cannot be overwritten.', 'apg-multisite-suite' ) );
			}
			if ( $target === $source ) {
				return new WP_Error( 'target', __( 'The source site and the site to overwrite cannot be the same.', 'apg-multisite-suite' ) );
			}
			// One job at a time on a site: two would mix their tables and undo each other.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
			if ( APG_Multisite_Clone_Jobs::busy_on( $target ) || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', $wpdb->base_prefix . 'apg_multisite_destino_' . (int) $target ) ) ) {
				return new WP_Error( 'busy', __( 'Another job is working on that site. Wait until it ends, or cancel it from the job list.', 'apg-multisite-suite' ) );
			}
		} else {
			// WP-CLI runs without a user unless --user is given: its operator manages the server.
			if ( ! current_user_can( 'create_sites' ) && ! ( defined( 'WP_CLI' ) && WP_CLI && ! get_current_user_id() ) ) {
				return new WP_Error( 'forbidden', __( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ) );
			}
			$target = $this->create_site( $source, 'domain' === $form['address'] ? '' : (string) $form['slug'], $title, 'domain' === $form['address'] ? (string) $form['domain'] : '', $plan );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
		}

		$content = in_array( $form['content'], array( 'all', 'types', 'none' ), true ) ? $form['content'] : 'all';
		$types   = 'types' === $content ? array_values( array_filter( (array) $form['types'] ) ) : array();
		if ( in_array( 'product', $types, true ) ) {
			$types[] = 'product_variation';
		}
		if ( in_array( 'shop_order', $types, true ) ) {
			// Refunds, and the posts that keep the IDs of HPOS orders, go with the orders.
			$types = array_merge( $types, array( 'shop_order_refund', 'shop_order_placehold' ) );
		}
		if ( 'types' === $content && empty( $types ) ) {
			$content = 'none';
		}
		// The design goes with the chosen types, with the media and synced patterns it uses
		// (kept with their IDs, as the rest of the copy). Without content it is added in its own step.
		$design_ids = array();
		if ( 'types' === $content ) {
			$types      = array_merge( $types, self::DESIGN_TYPES );
			$design_ids = $this->design_references( $source );
		}

		$from = isset( $form['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $form['from'] ) ? $form['from'] . ' 00:00:00' : '';
		$to   = isset( $form['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $form['to'] ) ? $form['to'] . ' 23:59:59' : '';

		$source_prefix = $wpdb->get_blog_prefix( $source );
		$tables        = $this->get_source_tables( $source );
		$chosen        = isset( $form['tables'] ) ? array_filter( (array) $form['tables'] ) : array();
		$added         = array();
		if ( ! empty( $chosen ) ) {
			// A table brings the rest of its group along, when the source has them.
			$chosen = array_values( array_intersect( $tables, array_merge( $chosen, array( $source_prefix . 'options' ) ) ) );
			// Without HPOS the orders are posts: their items need the posts table along.
			$groups = self::TABLE_GROUPS;
			if ( 'yes' !== get_blog_option( $source, 'woocommerce_custom_orders_table_enabled' ) ) {
				$groups[2][] = 'posts';
			}
			do {
				$before = count( $chosen );
				foreach ( $groups as $group ) {
					$names = array_map(
						function ( $name ) use ( $source_prefix ) {
							return $source_prefix . $name;
						},
						$group
					);
					if ( array_intersect( $names, $chosen ) ) {
						$chosen = array_values( array_unique( array_merge( $chosen, array_intersect( $tables, $names ) ) ) );
					}
				}
				$now = count( $chosen );
			} while ( $now !== $before );
			$added  = array_values( array_diff( $chosen, array_filter( (array) $form['tables'] ), array( $source_prefix . 'options' ) ) );
			$tables = array_values( array_intersect( $tables, $chosen ) );
		}
		$skip = array();
		if ( 'none' === $content ) {
			$skip = array_merge( self::CONTENT_TABLES, self::ORDER_TABLES, array( 'wc_product_meta_lookup', 'wc_product_attributes_lookup' ) );
		} elseif ( 'types' === $content && ! in_array( 'shop_order', $types, true ) ) {
			$skip = self::ORDER_TABLES;
		}
		$structure = array();
		if ( $skip ) {
			$kept = array();
			foreach ( $tables as $table ) {
				$suffix = substr( $table, strlen( $source_prefix ) );
				if ( ! in_array( $suffix, $skip, true ) ) {
					$kept[] = $table;
					continue;
				}
				// Left out with what it holds, but a target without the table gets it empty: the
				// plugins copied with the options (WooCommerce and its orders) need it to work. A
				// new site only has the tables of WordPress yet.
				$exists = is_array( $target ) ? in_array( $suffix, self::CORE_TABLES, true ) : APG_Multisite_Clone_Jobs::table_exists( $wpdb->get_blog_prefix( (int) $target ) . $suffix );
				if ( ! $exists ) {
					$kept[]      = $table;
					$structure[] = $table;
				}
			}
			$tables = $kept;
		}

		if ( $plan ) {
			return array(
				'mode'           => $mode,
				'source'         => $source,
				'target'         => is_array( $target ) ? 0 : (int) $target,
				'address'        => is_array( $target ) ? $target['domain'] . $target['path'] : '',
				'content'        => $content,
				'tables'         => $tables,
				'structure'      => $structure,
				'added_tables'   => $added,
				'plugin_tables'  => $this->plugin_tables( $tables, $source_prefix, $content, $from . $to ),
				'flags'          => (array) $form['flags'],
			);
		}

		$job = array_merge(
			$base,
			array(
				'mode'          => $mode,
				'source'        => $source,
				'target'        => (int) $target,
				'title'         => $title,
				'locale'        => $locale,
				'content'       => $content,
				'types'         => array_values( array_unique( $types ) ),
				'design_ids'    => $design_ids,
				'from'          => $from,
				'to'            => $to,
				'flags'         => wp_parse_args(
					(array) $form['flags'],
					array(
						'users'         => false,
						'files'         => false,
						'relationships' => false,
						'link'          => false,
						'staging'       => false,
					)
				),
				'source_prefix' => $source_prefix,
				'target_prefix' => $wpdb->get_blog_prefix( $target ),
				'tables'        => $tables,
				// Copied without their rows: see above.
				'structure'     => $structure,
				'added_tables'  => $added,
				'plugin_tables' => $this->plugin_tables( $tables, $source_prefix, $content, $from . $to ),
				'step'          => 'tables',
			)
		);

		// What identifies the target site, read before its tables are replaced.
		switch_to_blog( $target );
		$job['target_siteurl']     = (string) get_option( 'siteurl' );
		$job['target_home']        = (string) get_option( 'home' );
		$job['target_title']       = (string) get_option( 'blogname' );
		$job['target_admin_email'] = (string) get_option( 'admin_email' );
		$job['target_wplang']      = (string) get_option( 'WPLANG', '' );
		$job['target_uploads']     = wp_upload_dir( null, false );
		restore_current_blog();

		switch_to_blog( $source );
		$job['source_siteurl'] = (string) get_option( 'siteurl' );
		$job['source_home']    = (string) get_option( 'home' );
		$job['source_uploads'] = wp_upload_dir( null, false );
		restore_current_blog();

		$job['pairs'] = $this->build_pairs( $job, $this->parse_pairs( isset( $form['pairs'] ) ? $form['pairs'] : '' ) );
		$job['units'] = count( $tables ) * 2 + 5;

		if ( 'over' === $mode ) {
			// The copied options bring the visibility of the source: the target gets its own back.
			$job['blog_public_before'] = (string) get_blog_option( (int) $target, 'blog_public', '1' );
		}

		if ( ! empty( $job['flags']['staging'] ) ) {
			// Quarantined from now on: the tables of a live site can arrive in the next request.
			// What the site was is kept, so undoing the clone gives it back.
			$site                  = get_site( (int) $target );
			$job['public_before']  = $site ? (int) $site->public : 1;
			$job['staging_before'] = in_array( (int) $target, array_map( 'intval', (array) get_site_option( self::STAGING_SITES, array() ) ), true );
			if ( ! self::set_staging( (int) $target, true ) ) {
				return new WP_Error( 'busy', __( 'The test environment could not be marked right now. Try again in a few seconds.', 'apg-multisite-suite' ) );
			}
		}

		return $job;
	}

	/**
	 * Tables of plugins that are copied whole although the content is filtered: neither the
	 * content types nor the dates can apply to tables the plugin does not know. Noted so the
	 * final message says so.
	 *
	 * @param string[] $tables        Tables to copy.
	 * @param string   $source_prefix Prefix of the source site.
	 * @param string   $content       all|types|none.
	 * @param string   $dates         Date filter, '' when there is none.
	 * @return string[]
	 */
	private function plugin_tables( array $tables, $source_prefix, $content, $dates ) {
		if ( 'all' === $content && '' === $dates ) {
			return array();
		}

		// Every table this module knows what to do with: the rest, also of WooCommerce, is warned.
		$known = array_merge( self::CORE_TABLES, self::ORDER_TABLES, self::EMPTY_TABLES, self::SETTINGS_TABLES, array( 'wc_product_meta_lookup', 'wc_product_attributes_lookup' ) );

		return array_values(
			array_filter(
				$tables,
				function ( $table ) use ( $source_prefix, $known ) {
					return ! in_array( substr( $table, strlen( $source_prefix ) ), $known, true );
				}
			)
		);
	}

	/**
	 * Creates the new site of a clone.
	 *
	 * @param int    $source Source site.
	 * @param string $slug   Address of the new site inside the network, when it has no domain.
	 * @param string $title  Title.
	 * @param string $own    Own domain of the new site (example.es), or domain and folder
	 *                       (example.es/en), or '' for an address inside the network. WordPress serves any domain as a site of the network as
	 *                       long as it points to the server: no domain mapping plugin is needed.
	 * @param bool   $check Only check the address: return where the site would be, without creating it.
	 * @return int|array|WP_Error Site ID, or domain and path when only checking.
	 */
	private function create_site( $source, $slug, $title, $own = '', $check = false ) {
		$own      = strtolower( trim( preg_replace( '#^[a-z]+://#i', '', (string) $own ), "/ \t" ) );
		$own_path = '/';
		if ( false !== strpos( $own, '/' ) ) {
			// A domain and a folder, as WPML or Polylang serve a language (example.es/en).
			$own_path = '/' . trim( substr( $own, strpos( $own, '/' ) ), '/' ) . '/';
			$own      = substr( $own, 0, strpos( $own, '/' ) );
		}

		if ( '' !== $own ) {
			if ( ! preg_match( '/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9\-]{1,62}$/', $own ) || ( '/' !== $own_path && ! preg_match( '#^(/[a-z0-9][a-z0-9\-]*)+/$#', $own_path ) ) ) {
				return new WP_Error( 'domain', __( 'The domain of the new site is not valid. Write it without https://, like example.es or example.es/en.', 'apg-multisite-suite' ) );
			}
		} elseif ( ! preg_match( '/^[a-z0-9][a-z0-9\-]*$/', $slug ) || ( ! is_subdomain_install() && in_array( $slug, get_subdirectory_reserved_names(), true ) ) ) {
			return new WP_Error( 'slug', __( 'The address of the new site is not valid.', 'apg-multisite-suite' ) );
		}
		if ( '' === $title ) {
			return new WP_Error( 'title', __( 'Enter the title of the new site.', 'apg-multisite-suite' ) );
		}

		$network = get_network();
		if ( '' !== $own ) {
			$domain = $own;
			$path   = $own_path;
		} elseif ( is_subdomain_install() ) {
			$domain = $slug . '.' . preg_replace( '|^www\.|', '', $network->domain );
			$path   = $network->path;
		} else {
			$domain = $network->domain;
			$path   = $network->path . $slug . '/';
		}

		if ( domain_exists( $domain, $path, $network->id ) ) {
			return new WP_Error( 'exists', __( 'There is already a site at that address.', 'apg-multisite-suite' ) );
		}
		if ( $check ) {
			return array(
				'domain' => $domain,
				'path'   => $path,
			);
		}

		// Without a user (WP-CLI), the new site belongs to the first network administrator.
		$owner = get_current_user_id();
		if ( ! $owner ) {
			$admins = get_super_admins();
			$user   = $admins ? get_user_by( 'login', reset( $admins ) ) : false;
			$owner  = $user ? (int) $user->ID : 0;
		}

		// wpmu_create_blog() leaves wp_installing() on, and the rest of the request would not find
		// its transients (the download links to revoke after an import).
		$installing     = wp_installing();
		// The plugins and theme chosen for new sites are not applied: the copy brings its own.
		add_filter( 'apg_multisite_apply_new_site_defaults', '__return_false' );
		self::$creating = true;
		$new_id         = wpmu_create_blog(
			$domain,
			$path,
			$title,
			$owner,
			array( 'public' => (int) get_site( $source )->public ),
			$network->id
		);
		wp_installing( $installing );
		self::$creating = false;
		remove_filter( 'apg_multisite_apply_new_site_defaults', '__return_false' );

		return $new_id;
	}

	/**
	 * Tables of a site: those with its prefix, without the tables of other sites and the global
	 * tables of the network (the main site shares its prefix with them).
	 *
	 * @param int $source Site ID.
	 * @return string[]
	 */
	private function get_source_tables( $source ) {
		global $wpdb;

		$prefix = $wpdb->get_blog_prefix( $source );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table list, read once per job.
		$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );

		$global = array_merge( array( APG_Multisite_Translations::table(), APG_Multisite_Log::table() ), array_values( $wpdb->tables( 'global' ) ) );
		foreach ( array( 'blogmeta', 'blogs', 'blog_versions', 'registration_log', 'signups', 'site', 'sitemeta', 'sitecategories', 'users', 'usermeta' ) as $table ) {
			$global[] = $wpdb->base_prefix . $table;
		}

		/**
		 * Filters the network-wide tables that are never cloned with the main site.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $global Table names.
		 */
		$global = (array) apply_filters( 'apg_multisite_cloner_global_tables', array_unique( $global ) );

		$result = array();
		foreach ( $tables as $table ) {
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) || in_array( $table, $global, true ) ) {
				continue;
			}
			// Work tables and backups of the jobs of this plugin, and unpacked packages, are never site content.
			if ( preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . 'apg(tmp_|old_|bak_|imp)/', $table ) ) {
				continue;
			}
			// The main site's prefix is also the start of the prefix of every other site.
			if ( is_main_site( $source ) && preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '\d+_/', $table ) ) {
				continue;
			}
			$result[] = $table;
		}

		return $result;
	}

	/**
	 * Adds to some replacement pairs their forms in JSON (escaped slashes) and URL-encoded strings.
	 *
	 * @param array $pairs Search => replacement.
	 * @return array
	 */
	private function with_variants( array $pairs ) {
		foreach ( $pairs as $search => $replace ) {
			$search  = (string) $search;
			$replace = (string) $replace;
			if ( false !== strpos( $search, '/' ) ) {
				$pairs[ str_replace( '/', '\/', $search ) ] = str_replace( '/', '\/', $replace );
				$pairs[ rawurlencode( $search ) ]           = rawurlencode( $replace );
			}
		}
		return $pairs;
	}

	/**
	 * Replacement pairs of a clone: the addresses and the uploads URL of the source site, and the
	 * replacements of the form, in all their forms. The other sites of the network are mapped to
	 * themselves, so the address of the main site never rewrites the address of a subsite.
	 *
	 * @param array $job   Job.
	 * @param array $extra Replacements of the form.
	 * @return array Search => replacement, for strtr().
	 */
	private function build_pairs( array $job, array $extra ) {
		$strip = function ( $url ) {
			return untrailingslashit( preg_replace( '#^https?:#', '', (string) $url ) );
		};

		$pairs = array();

		foreach ( APG_Multisite_Network::instance()->get_sites() as $site ) {
			if ( in_array( (int) $site->blog_id, array( $job['source'], $job['target'] ), true ) ) {
				continue;
			}
			$other           = '//' . untrailingslashit( $site->domain . $site->path );
			$pairs[ $other ] = $other;
		}

		// The addresses of the uploads change only when the target gets its own copy of the files;
		// otherwise they keep pointing to the files of the source, which are still there.
		if ( ! empty( $job['flags']['files'] ) ) {
			if ( ! APG_Multisite_Media_Module::is_sharing() && ! empty( $job['source_uploads']['baseurl'] ) && ! empty( $job['target_uploads']['baseurl'] ) ) {
				$pairs[ $strip( $job['source_uploads']['baseurl'] ) ] = $strip( $job['target_uploads']['baseurl'] );
			} elseif ( APG_Multisite_Media_Module::is_sharing() ) {
				$media    = APG_Multisite::instance()->get_module( 'media' );
				$from     = $media->get_folders( (int) $job['source'] );
				$to       = $media->get_folders( (int) $job['target'] );
				$from_url = $from['own'] === $from['shared'] ? $from['shared_url'] : $from['own_url'];
				if ( '' !== $from_url && '' !== $to['own_url'] && $from_url !== $to['own_url'] ) {
					$pairs[ $strip( $from['shared_url'] ) ] = $strip( $to['own_url'] );
					$pairs[ $strip( $from['own_url'] ) ]    = $strip( $to['own_url'] );
				}
			}
		}

		$pairs[ $strip( $job['source_home'] ) ] = $strip( $job['target_home'] );
		if ( $strip( $job['source_siteurl'] ) !== $strip( $job['source_home'] ) ) {
			$pairs[ $strip( $job['source_siteurl'] ) ] = $strip( $job['target_siteurl'] );
		}

		// The identity pairs stay: strtr() tries the longest search first and never rewrites what it
		// has replaced, so they keep the address of the main site off the addresses of the others.
		return $this->with_variants( array_merge( $pairs, $extra ) );
	}

	/**
	 * Units of work left, for the progress bar.
	 *
	 * @param array $job Job.
	 * @return int
	 */
	private function count_remaining( array $job ) {

		$tables = count( $job['tables'] );

		if ( in_array( $job['type'], array( 'replace', 'address' ), true ) ) {
			return 'done' === $job['step'] ? 0 : max( 1, $tables + 1 - $job['index'] );
		}

		switch ( $job['step'] ) {
			case 'tables':
				return $tables * 2 + 5 - $job['index'];
			case 'replace':
				return $tables + 5 - $job['index'];
			case 'fix':
				return 5;
			case 'design':
			case 'media':
				return 4;
			case 'files':
				return 3;
			case 'link':
				return 2;
			case 'finish':
				return 1;
		}

		return 0;
	}

	/**
	 * Description of the current step.
	 *
	 * @param array $job Job.
	 * @return string
	 */
	private function step_label( array $job ) {
		switch ( $job['step'] ) {
			case 'db_backup':
				return __( 'Making the backup of the database', 'apg-multisite-suite' );
			case 'tables':
			case 'replace':
				$table = isset( $job['tables'][ $job['index'] ] ) ? $job['tables'][ $job['index'] ] : '';
				// The addresses change in the table of the target.
				$table = 'replace' === $job['step'] && '' !== $table ? $this->target_table( $job, $table ) : $table;
				/* translators: %s: database table. */
				return sprintf( 'tables' === $job['step'] ? __( 'Copying the table %s', 'apg-multisite-suite' ) : __( 'Updating the addresses of %s', 'apg-multisite-suite' ), $table );
			case 'design':
				return __( 'Copying the design of the theme', 'apg-multisite-suite' );
			case 'media':
				return __( 'Linking the media items', 'apg-multisite-suite' );
			case 'files':
				return __( 'Copying the files', 'apg-multisite-suite' );
			case 'link':
				return __( 'Linking the translations', 'apg-multisite-suite' );
			case 'network':
				return __( 'Changing the address of the network', 'apg-multisite-suite' );
		}
		return '';
	}


	/**
	 * Runs one unit of work and returns the job with its new state.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function run_step( array $job ) {
		switch ( $job['step'] ) {
			case 'tables':
				return $this->step_copy_table( $job );
			case 'replace':
				return $this->step_replace( $job );
			case 'fix':
				return $this->step_fix( $job );
			case 'design':
				return $this->step_design( $job );
			case 'media':
				return $this->step_media( $job );
			case 'files':
				return $this->step_files( $job );
			case 'link':
				return $this->step_link( $job );
			case 'finish':
				return $this->step_finish( $job );
		}
		$job['step'] = 'done';
		return $job;
	}

	/**
	 * Makes a site a test copy: hidden from search engines, and with nothing that reaches the
	 * outside world from a copy of a live site. The e-mails and the online payments are blocked
	 * while the mark is on (see guard_staging()); webhooks are paused, and the pending tasks of
	 * plugins and of the Action Scheduler are dropped, so the copy does not repeat what the live
	 * site already did (renewals, exports, feeds…).
	 *
	 * @param int $site_id Site.
	 */
	private function apply_staging( $site_id ) {
		global $wpdb;

		update_blog_status( $site_id, 'public', 0 );

		switch_to_blog( $site_id );
		update_option( 'blog_public', '0' );
		update_option( self::STAGING_OPTION, time() );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables of WooCommerce on the copy.
		$webhooks = $wpdb->prefix . 'wc_webhooks';
		if ( APG_Multisite_Clone_Jobs::table_exists( $webhooks ) ) {
			$wpdb->query( "UPDATE `{$webhooks}` SET status = 'paused' WHERE status = 'active'" );
		}
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		if ( APG_Multisite_Clone_Jobs::table_exists( $actions ) ) {
			$wpdb->query( "UPDATE `{$actions}` SET status = 'canceled' WHERE status = 'pending'" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Only the scheduled tasks of WordPress itself stay.
		$cron = _get_cron_array();
		foreach ( (array) $cron as $time => $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( ! self::is_core_hook( $hook ) ) {
					unset( $cron[ $time ][ $hook ] );
				}
			}
			if ( empty( $cron[ $time ] ) ) {
				unset( $cron[ $time ] );
			}
		}
		_set_cron_array( $cron );
		restore_current_blog();
	}

	/**
	 * Shows a site to search engines or hides it from them: the Search engine visibility setting
	 * of the site and its public status in the network, which WordPress keeps in step.
	 *
	 * @param int  $site_id Site.
	 * @param bool $visible Whether search engines may index it.
	 */
	private static function set_visibility( $site_id, $visible ) {
		update_blog_option( $site_id, 'blog_public', $visible ? '1' : '0' );
		update_blog_status( $site_id, 'public', $visible ? 1 : 0 );
		if ( $visible ) {
			delete_blog_option( $site_id, self::HIDDEN_OPTION );
		}
	}

	/**
	 * Protections of a test copy: no e-mails, only offline payment methods, no webhook
	 * deliveries, no scheduled tasks of plugins and no Action Scheduler queue, and a notice that
	 * says so. They are always hooked and ask on every call whether the current site is a test
	 * copy, so a request that switches between sites gets the right ones on each.
	 */
	public function guard_staging() {
		add_filter( 'pre_wp_mail', array( $this, 'block_mail' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_webhook_should_deliver', array( $this, 'block_webhook' ), PHP_INT_MAX );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'offline_gateways' ), PHP_INT_MAX );
		add_filter( 'pre_schedule_event', array( $this, 'block_event' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_reschedule_event', array( $this, 'block_event' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_get_ready_cron_jobs', array( $this, 'core_cron_jobs' ), PHP_INT_MAX );
		add_filter( 'action_scheduler_queue_runner_concurrent_batches', array( $this, 'stop_queue' ), PHP_INT_MAX );
		add_action( 'admin_notices', array( $this, 'display_staging_notice' ) );
	}

	/**
	 * Adds a site to the network list of test copies, or takes it out. The list is read and
	 * written under a lock: two changes at once never lose each other's site.
	 *
	 * @param int  $site_id Site.
	 * @param bool $on      Whether the site is a test copy.
	 * @return bool Whether the list says so now.
	 */
	public static function set_staging( $site_id, $on ) {
		if ( ! APG_Multisite_Clone_Jobs::get_lock( 'apg_multisite_pruebas', 10 ) ) {
			return false;
		}
		wp_cache_delete( get_current_network_id() . ':' . self::STAGING_SITES, 'site-options' );
		$sites = array_map( 'intval', (array) get_site_option( self::STAGING_SITES, array() ) );
		$sites = $on ? array_unique( array_merge( $sites, array( (int) $site_id ) ) ) : array_diff( $sites, array( (int) $site_id ) );
		update_site_option( self::STAGING_SITES, array_values( $sites ) );
		wp_cache_delete( get_current_network_id() . ':' . self::STAGING_SITES, 'site-options' );
		$now = in_array( (int) $site_id, array_map( 'intval', (array) get_site_option( self::STAGING_SITES, array() ) ), true );
		APG_Multisite_Clone_Jobs::release_lock( 'apg_multisite_pruebas' );

		return $now === (bool) $on;
	}

	/**
	 * Whether a site is a test copy, or is becoming one.
	 *
	 * @param int $site_id Site, the current one by default.
	 * @return bool
	 */
	public static function is_staging( $site_id = 0 ) {
		$site_id = $site_id ? (int) $site_id : get_current_blog_id();
		if ( in_array( $site_id, array_map( 'intval', (array) get_site_option( self::STAGING_SITES, array() ) ), true ) ) {
			return true;
		}

		return get_current_blog_id() === $site_id && (bool) get_option( self::STAGING_OPTION );
	}

	/**
	 * Whether a scheduled task is one of WordPress itself, which a test copy keeps.
	 *
	 * @param string $hook Hook of the task.
	 * @return bool
	 */
	private static function is_core_hook( $hook ) {
		// A closed list: a plugin can name its own tasks wp_something.
		return in_array(
			(string) $hook,
			array(
				// Without this one a test copy never publishes what is scheduled, which has
				// nothing to do with the mail, the payments and the plugin tasks it does stop.
				'publish_future_post',
				'wp_version_check',
				'wp_update_plugins',
				'wp_update_themes',
				'wp_maybe_auto_update',
				'wp_scheduled_delete',
				'wp_scheduled_auto_draft_delete',
				'wp_privacy_delete_old_export_files',
				'wp_site_health_scheduled_check',
				'wp_https_detection',
				'wp_update_user_counts',
				'wp_delete_temp_updater_backups',
				'delete_expired_transients',
				'recovery_mode_clean_expired_keys',
			),
			true
		);
	}

	/**
	 * Stops an e-mail of a test copy and logs it.
	 *
	 * @param null|bool $short Short-circuit value.
	 * @param array     $atts  wp_mail() arguments.
	 * @return null|bool
	 */
	public function block_mail( $short, $atts ) {
		unset( $atts );
		// A staging of the staging module has its own rules for the e-mails.
		if ( ! self::is_staging() || APG_Multisite_Staging_Guard::owns() ) {
			return $short;
		}
		// Only that an e-mail was stopped: its subject or recipients can be personal data.
		APG_Multisite_Log::add( $this->get_id(), 'mail_blocked' );

		return false;
	}

	/**
	 * Stops the webhook deliveries of a test copy.
	 *
	 * @param bool $deliver Whether to deliver.
	 * @return bool
	 */
	public function block_webhook( $deliver ) {
		return self::is_staging() ? false : $deliver;
	}

	/**
	 * Does not let plugins schedule tasks on a test copy.
	 *
	 * @param null|bool|WP_Error $result Short-circuit value.
	 * @param object             $event  Event.
	 * @return null|bool|WP_Error
	 */
	public function block_event( $result, $event ) {
		if ( ! self::is_staging() || ( isset( $event->hook ) && self::is_core_hook( $event->hook ) ) ) {
			return $result;
		}

		return false;
	}

	/**
	 * The scheduled tasks that run on a test copy: only those of WordPress itself, also the ones
	 * the copy brought from the live site before the mark was complete.
	 *
	 * @param null|array $jobs Short-circuit value.
	 * @return null|array
	 */
	public function core_cron_jobs( $jobs ) {
		if ( ! self::is_staging() ) {
			return $jobs;
		}

		// Also when another filter already gave the list: it is filtered the same way.
		$ready = array();
		foreach ( null !== $jobs ? (array) $jobs : (array) _get_cron_array() as $time => $hooks ) {
			if ( $time > microtime( true ) ) {
				break;
			}
			foreach ( (array) $hooks as $hook => $events ) {
				if ( self::is_core_hook( $hook ) ) {
					$ready[ $time ][ $hook ] = $events;
				}
			}
		}

		return $ready;
	}

	/**
	 * Stops the Action Scheduler queue of a test copy.
	 *
	 * @param int $batches Concurrent batches.
	 * @return int
	 */
	public function stop_queue( $batches ) {
		return self::is_staging() ? 0 : $batches;
	}

	/**
	 * Payment methods of a test copy: only those that take no money online.
	 *
	 * @param array $gateways Available gateways.
	 * @return array
	 */
	public function offline_gateways( $gateways ) {
		if ( ! self::is_staging() ) {
			return $gateways;
		}

		return array_intersect_key( (array) $gateways, array_flip( array( 'bacs', 'cheque', 'cod' ) ) );
	}

	/**
	 * Tells the administrators of a test copy what is blocked, with a link that removes the mark.
	 */
	public function display_staging_notice() {
		if ( ! self::is_staging() || APG_Multisite_Staging_Guard::owns() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$message = esc_html__( 'This site is a test environment made with APG Multisite Suite: it sends no emails, takes no online payments, delivers no webhooks and is hidden from search engines.', 'apg-multisite-suite' );
		if ( current_user_can( 'manage_network_options' ) ) {
			$url      = wp_nonce_url( add_query_arg( 'action', self::STAGING_ACTION, admin_url( 'admin-post.php' ) ), self::STAGING_ACTION );
			$message .= ' <a href="' . esc_url( $url ) . '" class="apg-multisite-confirm" data-confirm="' . esc_attr__( 'The site is going to send emails and take payments like a live site, and search engines will be able to index it. Go on?', 'apg-multisite-suite' ) . '">' . esc_html__( 'Make it a normal site', 'apg-multisite-suite' ) . '</a>';
		}
		wp_admin_notice( $message, array( 'type' => 'warning' ) );
	}

	/**
	 * Removes the test copy mark of the current site. admin-post.php handler.
	 */
	public function remove_staging() {
		check_admin_referer( self::STAGING_ACTION );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		delete_option( self::STAGING_OPTION );
		self::set_staging( get_current_blog_id(), false );
		// In production: a live site is indexed.
		self::set_visibility( get_current_blog_id(), true );
		wp_safe_redirect( admin_url() );
		exit;
	}

	/**
	 * Tells the administrators of a clone hidden from search engines, with a link that makes it
	 * visible. A site made visible from Settings, Reading loses the mark and the notice.
	 */
	public function display_hidden_notice() {
		if ( ! get_option( self::HIDDEN_OPTION ) || self::is_staging() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( '0' !== (string) get_option( 'blog_public' ) ) {
			delete_option( self::HIDDEN_OPTION );
			return;
		}

		$url = wp_nonce_url( add_query_arg( 'action', self::VISIBLE_ACTION, admin_url( 'admin-post.php' ) ), self::VISIBLE_ACTION );
		wp_admin_notice(
			esc_html__( 'This site is a copy made with APG Multisite Suite and is hidden from search engines, so its content is not indexed twice. Make it visible when it goes into production.', 'apg-multisite-suite' )
			. ' <a href="' . esc_url( $url ) . '" class="apg-multisite-confirm" data-confirm="' . esc_attr__( 'Search engines will be able to index this site. Go on?', 'apg-multisite-suite' ) . '">' . esc_html__( 'Make it visible to search engines', 'apg-multisite-suite' ) . '</a>',
			array( 'type' => 'warning' )
		);
	}

	/**
	 * Confirmation of the links of the notices of a test copy and of a hidden clone, on every
	 * admin screen: the scripts of the plugin only load on its own pages.
	 */
	public function enqueue_notice_confirm() {
		if ( ! current_user_can( 'manage_options' ) || ( ! self::is_staging() && ! get_option( self::HIDDEN_OPTION ) ) ) {
			return;
		}

		// The confirmation of .apg-multisite-confirm, without the styles of the settings page.
		APG_Multisite_Settings::enqueue_process_script( false );
	}

	/**
	 * Makes the current site visible to search engines. admin-post.php handler.
	 */
	public function make_visible() {
		check_admin_referer( self::VISIBLE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		self::set_visibility( get_current_blog_id(), true );
		wp_safe_redirect( admin_url() );
		exit;
	}

	/**
	 * Name of the table of the target site that matches a source table.
	 *
	 * @param array  $job   Job.
	 * @param string $table Source table.
	 * @return string
	 */
	private function target_table( array $job, $table ) {
		return $job['target_prefix'] . substr( $table, strlen( $job['source_prefix'] ) );
	}

	/**
	 * Whether the content is filtered by type or by date.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	private function is_filtered( array $job ) {
		return 'types' === $job['content'] || '' !== $job['from'] || '' !== $job['to'];
	}

	/**
	 * Condition that a row of the posts table (alias p) must meet to be copied.
	 *
	 * @param array  $job   Job.
	 * @param string $posts Source posts table.
	 * @return string SQL, values already prepared.
	 */
	private function posts_condition( array $job, $posts ) {
		global $wpdb;

		$conditions = array( '1 = 1' );

		if ( 'types' === $job['content'] ) {
			$placeholders = implode( ',', array_fill( 0, count( $job['types'] ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %s per type.
			$types = $wpdb->prepare( "p.post_type IN ( {$placeholders} )", $job['types'] );
			// The media and synced patterns the design uses (see design_references()).
			$ids          = ! empty( $job['design_ids'] ) ? array_filter( array_map( 'absint', (array) $job['design_ids'] ) ) : array();
			$conditions[] = $ids ? '( ' . $types . ' OR p.ID IN ( ' . implode( ',', $ids ) . ' ) )' : $types;
		}

		if ( '' !== $job['from'] || '' !== $job['to'] ) {
			$from = '' !== $job['from'] ? $job['from'] : '0000-01-01 00:00:00';
			$to   = '' !== $job['to'] ? $job['to'] : '9999-12-31 23:59:59';
			// Only blog posts are filtered by date, with their revisions.
			// A revision goes only with its post: its own date never brings it without it.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from the prefix.
			$conditions[] = $wpdb->prepare( "( ( p.post_type <> 'post' AND NOT ( p.post_type = 'revision' AND p.post_parent IN ( SELECT pp.ID FROM `{$posts}` pp WHERE pp.post_type = 'post' AND pp.post_date NOT BETWEEN %s AND %s ) ) ) OR ( p.post_type = 'post' AND p.post_date BETWEEN %s AND %s ) )", $from, $to, $from, $to );
		}

		return implode( ' AND ', $conditions );
	}

	/**
	 * Copies the next table, filtering the content tables when asked.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function step_copy_table( array $job ) {
		global $wpdb;

		if ( ! isset( $job['tables'][ $job['index'] ] ) ) {
			$job['step']  = 'replace';
			$job['index'] = 0;
			$job['last']  = null;
			return $job;
		}

		$source = $job['tables'][ $job['index'] ];
		$target = $this->target_table( $job, $source );
		$suffix = substr( $source, strlen( $job['source_prefix'] ) );
		$posts  = $job['source_prefix'] . 'posts';
		$select = "SELECT * FROM `{$source}`";

		if ( in_array( $suffix, self::EMPTY_TABLES, true ) || in_array( $source, isset( $job['structure'] ) ? (array) $job['structure'] : array(), true ) ) {
			$select = "SELECT * FROM `{$source}` WHERE 1 = 0";
		} elseif ( $this->is_filtered( $job ) ) {
			$condition = $this->posts_condition( $job, $posts );
			switch ( $suffix ) {
				case 'wc_product_meta_lookup':
				case 'wc_product_attributes_lookup':
					// Only the rows of the products that are copied.
					$select = "SELECT l.* FROM `{$source}` l INNER JOIN `{$posts}` p ON ( p.ID = l.product_id ) WHERE {$condition}";
					break;
				case 'posts':
					$select = "SELECT p.* FROM `{$source}` p WHERE {$condition}";
					break;
				case 'postmeta':
					$select = "SELECT m.* FROM `{$source}` m INNER JOIN `{$posts}` p ON ( p.ID = m.post_id ) WHERE {$condition}";
					break;
				case 'term_relationships':
					$select = "SELECT r.* FROM `{$source}` r INNER JOIN `{$posts}` p ON ( p.ID = r.object_id ) WHERE {$condition}";
					break;
				case 'comments':
					$select = "SELECT c.* FROM `{$source}` c INNER JOIN `{$posts}` p ON ( p.ID = c.comment_post_ID ) WHERE {$condition}";
					break;
				case 'commentmeta':
					$comments = $job['source_prefix'] . 'comments';
					$select   = "SELECT cm.* FROM `{$source}` cm INNER JOIN `{$comments}` c ON ( c.comment_ID = cm.comment_id ) INNER JOIN `{$posts}` p ON ( p.ID = c.comment_post_ID ) WHERE {$condition}";
					break;
			}
		}

		// Names validated against /^[A-Za-z0-9_]+$/ when listed; identifiers cannot be prepared and
		// the values of the condition are prepared by posts_condition().
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names validated against /^[A-Za-z0-9_]+$/ when listed, values prepared by posts_condition(); closed at line 3643.

		/*
		 * The copy is made in a staging table and only replaces the target table once it is
		 * complete: a copy that fails (no disk space, no permission) leaves the target as it was,
		 * instead of having already dropped it. The names carry the job, so two jobs on the same
		 * site never drop each other's tables, and the swap is one RENAME of both tables, which
		 * MySQL applies all at once or not at all: the target is never left without its table.
		 */
		$hash    = substr( md5( $target ), 0, 8 );
		$staging = $wpdb->base_prefix . 'apgtmp_' . $job['id'] . '_' . $hash;
		$old     = $wpdb->base_prefix . 'apgold_' . $job['id'] . '_' . $hash;
		$wpdb->query( "DROP TABLE IF EXISTS `{$staging}`" );
		$ok = false !== $wpdb->query( "CREATE TABLE `{$staging}` LIKE `{$source}`" );
		if ( $ok ) {
			// The copy only replaces the target when it has every row it should have.
			$expected = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( {$select} ) apg_cuenta" );
			$inserted = $wpdb->query( "INSERT INTO `{$staging}` {$select}" );
			$ok       = false !== $inserted && (int) $inserted === $expected;
			if ( false !== $inserted && ! $ok && '' === $wpdb->last_error ) {
				/* translators: 1: rows copied, 2: rows expected. */
				$wpdb->last_error = sprintf( __( '%1$d rows copied of %2$d.', 'apg-multisite-suite' ), (int) $inserted, $expected );
			}
		}
		$exists = false;
		if ( $ok && APG_Multisite_Clone_Jobs::table_exists( $old ) ) {
			// A request that died after swapping this table and before saving the job: the swap is
			// done and the old table is its backup. The new copy is not needed.
			$wpdb->query( "DROP TABLE IF EXISTS `{$staging}`" );
			$exists = true;
		} elseif ( $ok ) {
			$exists = APG_Multisite_Clone_Jobs::table_exists( $target );
			$ok     = false !== $wpdb->query( $exists ? "RENAME TABLE `{$target}` TO `{$old}`, `{$staging}` TO `{$target}`" : "RENAME TABLE `{$staging}` TO `{$target}`" );
		}
		$error = $wpdb->last_error;
		if ( ! $ok ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$staging}`" );
		} elseif ( ! empty( $job['backup'] ) && 'over' === $job['mode'] ) {
			// The old table stays as the backup that undoes the overwrite; a new one is removed.
			if ( $exists ) {
				$job['backups'][ $target ] = $old;
			} else {
				$job['created_tables'][] = $target;
			}
		} else {
			$wpdb->query( "DROP TABLE IF EXISTS `{$old}`" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! $ok ) {
			$job['error'] = sprintf(
				/* translators: 1: table name, 2: database error. */
				__( 'The table %1$s could not be copied, and it has been left as it was on the target site. Database error: %2$s', 'apg-multisite-suite' ),
				$target,
				'' !== $error ? $error : '-'
			);
			return $job;
		}

		++$job['index'];

		return $job;
	}

	/**
	 * Replaces the addresses (or the texts of the search and replace tool) in the next batch of
	 * rows of the current table.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function step_replace( array $job ) {
		global $wpdb;

		if ( ! isset( $job['tables'][ $job['index'] ] ) ) {
			if ( 'address' === $job['type'] ) {
				$job['step'] = 'network';
			} elseif ( 'replace' === $job['type'] ) {
				if ( ! $job['dry'] ) {
					wp_cache_flush();
				}
				$job['step'] = 'done';
			} elseif ( 'copy' === $job['type'] ) {
				$job['step'] = 'done';
			} else {
				$job['step'] = 'fix';
			}
			return $job;
		}

		$table   = $this->target_table( $job, $job['tables'][ $job['index'] ] );
		$needles = array_keys(
			array_filter(
				$job['pairs'],
				function ( $replace, $search ) {
					return $replace !== $search && 0 !== strpos( (string) $search, self::EXACT );
				},
				ARRAY_FILTER_USE_BOTH
			)
		);
		// Rows are found by the bare old address too: a value that is just the address.
		if ( ! empty( $job['find'] ) ) {
			$needles = array_values( array_unique( array_merge( $needles, $job['find'] ) ) );
		}
		$columns = $this->get_columns( $table );

		if ( empty( $needles ) || empty( $columns['text'] ) ) {
			return $this->next_table( $job );
		}

		$keys = $columns['keys'];
		if ( ! $keys ) {
			// Without a key, each row is found by all its values, and the rows already changed no
			// longer match the search. That needs a replacement that does not hold its own search:
			// otherwise the same row would be found, and changed, again.
			foreach ( $needles as $search ) {
				if ( isset( $job['pairs'][ $search ] ) && false !== strpos( (string) $job['pairs'][ $search ], (string) $search ) ) {
					$job['skipped'][] = $table;
					return $this->next_table( $job );
				}
			}
		}

		/*
		 * The search and replace tool never touches what identifies the site or decides who can do
		 * what: the address (changed through the network, not a text search), the active plugins,
		 * the roles. Option names are never changed either. A clone does replace the address: it
		 * is the point of it.
		 */
		$options_table = ( 'replace' === $job['type'] && $job['target_prefix'] . 'options' === $table ) || ( 'address' === $job['type'] && 'options' === substr( $table, -7 ) );
		if ( $options_table ) {
			$columns['text'] = array_values( array_diff( $columns['text'], array( 'option_name' ) ) );
			if ( empty( $columns['text'] ) ) {
				return $this->next_table( $job );
			}
		}

		$select = $keys ? '`' . implode( '`, `', array_unique( array_merge( $keys, $columns['text'] ) ) ) . '`' . ( $options_table ? ', `option_name`' : '' ) : '`' . implode( '`, `', $columns['all'] ) . '`';
		$where  = array();
		$args   = array();
		foreach ( $columns['text'] as $column ) {
			foreach ( $needles as $search ) {
				$where[] = '`' . $column . '` LIKE %s';
				$args[]  = '%' . $wpdb->esc_like( (string) $search ) . '%';
			}
		}
		$sql = "SELECT {$select} FROM `{$table}` WHERE ( " . implode( ' OR ', $where ) . ' )';
		if ( $keys ) {
			// After the last row done, in the order of the key (one column or more).
			if ( null !== $job['last'] ) {
				$last = array_values( (array) $job['last'] );
				$sql .= ' AND ( `' . implode( '`, `', $keys ) . '` ) > ( ' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ' )';
				$args = array_merge( $args, array_map( 'strval', array_pad( $last, count( $keys ), '' ) ) );
			}
			$sql .= ' ORDER BY `' . implode( '` ASC, `', $keys ) . '` ASC LIMIT 200';
		} else {
			// Without a key, $job['last'] counts the rows found that were not changed.
			$sql   .= ' LIMIT 200 OFFSET %d';
			$args[] = (int) $job['last'];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers validated; values prepared right here.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		$unchanged = 0;
		foreach ( $rows as $row ) {
			$skipped_before = isset( $job['skipped_rows'] ) ? $job['skipped_rows'] : array();
			$id             = $keys ? array_intersect_key( $row, array_flip( $keys ) ) : $row;
			$label          = $keys ? implode( ',', $id ) : '';
			// A change of address sets siteurl and home in its last step, with the rest of the address.
			if ( $options_table && ( in_array( $row['option_name'], array( 'siteurl', 'home', 'active_plugins', 'stylesheet', 'template', 'db_version', 'cron', 'rewrite_rules' ), true ) || 'user_roles' === substr( (string) $row['option_name'], -10 ) ) ) {
				$job['last'] = $keys ? array_values( $id ) : $job['last'];
				continue;
			}
			$changes = array();
			foreach ( $columns['text'] as $column ) {
				if ( null === $row[ $column ] ) {
					continue;
				}
				$complete = true;
				$value    = $this->replace_deep( $row[ $column ], $job['pairs'], $complete );
				if ( $complete && $value !== $row[ $column ] ) {
					$changes[ $column ] = $value;
				} elseif ( ! $complete && $this->apply_pairs( (string) $row[ $column ], $job['pairs'] ) !== $row[ $column ] ) {
					// It holds the text but could not be rebuilt safely: noted for the log.
					$job = $this->note_skipped_row( $job, $table, $label, $column, 'unsafe' );
				}
			}
			if ( $changes && ! $job['dry'] && in_array( $job['type'], array( 'replace', 'address' ), true ) && ! empty( $job['backup'] ) && ! isset( $job['backups'][ $table ] ) ) {
				// Before the first change of a table, a copy of it: the job list can undo it. The
				// step ends there, so the rows change in the next one, in a transaction of their own
				// (creating a table ends the current one). This row is read again then.
				$job['skipped_rows'] = $skipped_before;
				return $this->backup_table( $job, $table );
			}
			if ( $changes ) {
				++$job['changed'];
				$job['touched'][ $table ] = true;
				if ( ! $job['dry'] ) {
					// By its key, or by all its values (null ones as IS NULL).
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Row by row.
					$updated = $wpdb->update( $table, $changes, $id );
					if ( 0 === $updated && ! $keys && ! $this->row_exists( $table, $id ) ) {
						// An identical row found before changed this one too: nothing left to do.
						--$job['changed'];
						$changes = array();
					} elseif ( ! $updated ) {
						--$job['changed'];
						$changes = array();
						$job     = $this->note_skipped_row( $job, $table, $label, implode( ',', array_keys( $id ) ), 'update' );
					}
				}
			}
			if ( $keys ) {
				$job['last'] = array_values( $id );
			} elseif ( ! $changes || $job['dry'] ) {
				++$unchanged;
			}
		}
		if ( ! $keys ) {
			$job['last'] = (int) $job['last'] + $unchanged;
		}

		if ( count( $rows ) < 200 ) {
			return $this->next_table( $job );
		}

		return $job;
	}

	/**
	 * Whether a row with exactly these values is still in a table.
	 *
	 * @param string $table  Table.
	 * @param array  $values Column => value (null for NULL).
	 * @return bool
	 */
	private function row_exists( $table, array $values ) {
		global $wpdb;

		$where = array();
		$args  = array();
		foreach ( $values as $column => $value ) {
			if ( null === $value ) {
				$where[] = '`' . str_replace( '`', '', $column ) . '` IS NULL';
			} else {
				$where[] = '`' . str_replace( '`', '', $column ) . '` = %s';
				$args[]  = (string) $value;
			}
		}
		$sql = "SELECT 1 FROM `{$table}` WHERE " . implode( ' AND ', $where ) . ' LIMIT 1';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers read from the table itself; values prepared here.
		return (bool) $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql );
	}

	/**
	 * Moves the address replacement to the next table.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function next_table( array $job ) {
		++$job['index'];
		$job['last'] = null;
		return $job;
	}

	/**
	 * Key and text columns of a table. The key is the primary key, of one column or more; without
	 * it, the first unique index whose columns cannot be null; without that, none (the rows are
	 * then found by all their values).
	 *
	 * @param string $table Table name.
	 * @return array { string[] $keys, string[] $text, string[] $all }
	 */
	private function get_columns( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier validated when listed.
		$fields = (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`" );
		$keys   = array();
		$text   = array();

		$all  = array();
		$null = array();
		foreach ( $fields as $field ) {
			$all[] = $field->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
			if ( 'YES' === $field->Null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
				$null[] = $field->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
			}
			// The GUID is an identifier, not an address to follow: WordPress never changes it.
			if ( 'guid' !== $field->Field && preg_match( '/char|text|json/i', (string) $field->Type ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
				$text[] = $field->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
			}
		}

		// The primary key, in the order of its columns, or the first unique index without nulls.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier validated when listed.
		$indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`" );
		$unique  = array();
		foreach ( $indexes as $index ) {
			// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column names.
			if ( '0' === (string) $index->Non_unique ) {
				$unique[ (string) $index->Key_name ][ (int) $index->Seq_in_index ] = (string) $index->Column_name;
			}
			// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		if ( isset( $unique['PRIMARY'] ) ) {
			ksort( $unique['PRIMARY'] );
			$keys = array_values( $unique['PRIMARY'] );
		} else {
			foreach ( $unique as $columns ) {
				ksort( $columns );
				if ( ! array_intersect( $columns, $null ) ) {
					$keys = array_values( $columns );
					break;
				}
			}
		}

		return array(
			'keys' => $keys,
			'text' => array_values( array_diff( $text, $keys ) ),
			'all'  => $all,
		);
	}

	/**
	 * Copies a table aside before the search and replace changes it.
	 *
	 * @param array  $job   Job.
	 * @param string $table Table.
	 * @return array The job, with the backup noted or an error.
	 */
	private function backup_table( array $job, $table ) {
		global $wpdb;

		$hash = substr( md5( $table ), 0, 8 );
		$old  = $wpdb->base_prefix . 'apgold_' . $job['id'] . '_' . $hash;
		$part = $wpdb->base_prefix . 'apgbak_' . $job['id'] . '_' . $hash;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Names built from the prefixes.
		if ( APG_Multisite_Clone_Jobs::table_exists( $old ) ) {
			// Made by a request that died before saving the job. A backup only gets its final name
			// once it is complete, and before any row is changed: it is the original.
			$copied = true;
		} else {
			$wpdb->query( "DROP TABLE IF EXISTS `{$part}`" );
			$copied = false !== $wpdb->query( "CREATE TABLE `{$part}` LIKE `{$table}`" )
				&& false !== $wpdb->query( "INSERT INTO `{$part}` SELECT * FROM `{$table}`" )
				&& false !== $wpdb->query( "RENAME TABLE `{$part}` TO `{$old}`" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( $copied ) {
			$job['backups'][ $table ] = $old;
		} else {
			$job['error'] = sprintf(
				/* translators: %s: database table. */
				__( 'The backup of the table %s could not be made, so nothing has been changed in it.', 'apg-multisite-suite' ),
				$table
			);
		}

		return $job;
	}

	/**
	 * Notes a row the search and replace could not change, for the log of the job.
	 *
	 * @param array  $job    Job.
	 * @param string $table  Table.
	 * @param mixed  $id     Key of the row.
	 * @param string $column Column or columns.
	 * @param string $reason unsafe (serialised data that cannot be rebuilt) or update (the write failed).
	 * @return array
	 */
	private function note_skipped_row( array $job, $table, $id, $column, $reason ) {
		if ( ! isset( $job['skipped_rows'] ) || count( $job['skipped_rows'] ) < 1000 ) {
			$job['skipped_rows'][] = array( $table, (string) $id, $column, $reason );
		}

		return $job;
	}

	/**
	 * Replaces texts in a value, serialised data included: it is unserialised, changed and
	 * serialised again, so the string lengths stay right. The value is left as it was (and
	 * $complete set to false) when it cannot be rebuilt safely: objects of classes other than
	 * stdClass, data deeper than 64 levels or with more than 100,000 elements, and two keys that
	 * the replacement would merge into one.
	 *
	 * @param mixed    $value    Value.
	 * @param array    $pairs    Search => replacement.
	 * @param bool     $complete Set to false when something could not be replaced.
	 * @param int      $depth    Nesting level.
	 * @param int|null $budget   Elements left to visit in this value.
	 * @return mixed
	 */
	private function replace_deep( $value, array $pairs, &$complete, $depth = 0, &$budget = null ) {
		return APG_Multisite_Replacer::replace_deep( $value, $pairs, $complete, $depth, $budget );
	}

	/**
	 * Fixes what identifies the target site: addresses, title, administrator e-mail, language, the
	 * roles option and the users, and empties its caches.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function step_fix( array $job ) {
		global $wpdb;

		// The copy of the translation links is made first, on its own: creating a table ends the
		// transaction of the step, and the job must know it has the copy before any link goes.
		// Once made it is never made again, or a repeated step would copy the already changed links.
		if ( 'over' === $job['mode'] && ! empty( $job['backup'] ) && empty( $job['backup_translations'] ) && ( $this->copied( $job, 'posts' ) || $this->copied( $job, 'terms' ) || $this->copied( $job, 'term_taxonomy' ) ) ) {
			$job['backup_translations'] = $this->backup_translations( $job );
			if ( '' === $job['backup_translations'] ) {
				// Without the copy no link is removed: the job stops and can be undone.
				$job['error'] = __( 'The translation links of the target site could not be copied for the undo, so they have not been changed.', 'apg-multisite-suite' );
			}
			return $job;
		}

		$options = $job['target_prefix'] . 'options';
		$roles   = $job['source_prefix'] . 'user_roles';

		if ( $this->copied( $job, 'options' ) ) {
			// The roles option is named after the table prefix.
			if ( $roles !== $job['target_prefix'] . 'user_roles' ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Cloned table; name built from the prefix.
				$wpdb->query( $wpdb->prepare( "UPDATE `{$options}` SET option_name = %s WHERE option_name = %s", $job['target_prefix'] . 'user_roles', $roles ) );
			}

			// Transients of the source site mean nothing on the target one.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Cloned table; name built from the prefix.
			$wpdb->query( "DELETE FROM `{$options}` WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
		}

		clean_blog_cache( $job['target'] );

		switch_to_blog( $job['target'] );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		foreach ( array( 'siteurl', 'home', 'blogname', 'admin_email', 'WPLANG', 'rewrite_rules' ) as $option ) {
			wp_cache_delete( $option, 'options' );
		}
		update_option( 'siteurl', $job['target_siteurl'] );
		update_option( 'home', $job['target_home'] );
		update_option( 'blogname', '' !== $job['title'] ? $job['title'] : $job['target_title'] );
		update_option( 'admin_email', $job['target_admin_email'] );
		if ( '' !== $job['locale'] ) {
			update_option( 'WPLANG', 'en_US' === $job['locale'] ? '' : $job['locale'] );
		} elseif ( 'over' === $job['mode'] ) {
			update_option( 'WPLANG', $job['target_wplang'] );
		}
		delete_option( 'rewrite_rules' );
		delete_option( APG_Multisite_Content_Module::PENDING_OPTION );
		update_option( APG_Multisite_Content_Module::REFRESH_OPTION, 0, false );

		// The tasks of this plugin work for the whole network from the main site (jobs, clean-ups,
		// the license): copied with the options of the source, the clone would run them again.
		if ( $this->copied( $job, 'options' ) ) {
			$cron = _get_cron_array();
			foreach ( (array) $cron as $time => $hooks ) {
				foreach ( array_keys( (array) $hooks ) as $hook ) {
					if ( 0 === strpos( (string) $hook, 'apg_multisite_' ) ) {
						unset( $cron[ $time ][ $hook ] );
					}
				}
				if ( empty( $cron[ $time ] ) ) {
					unset( $cron[ $time ] );
				}
			}
			_set_cron_array( $cron );
		}

		// The counts of the terms follow the content that was really copied.
		if ( $this->is_filtered( $job ) ) {
			foreach ( get_taxonomies() as $taxonomy ) {
				$tt_ids = get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'fields'     => 'tt_ids',
					)
				);
				if ( is_array( $tt_ids ) && $tt_ids ) {
					wp_update_term_count_now( $tt_ids, $taxonomy );
				}
			}
		}
		restore_current_blog();

		// Whatever the target site was linked with is gone with its old content, but only the
		// content really replaced: posts with the posts table, terms with the taxonomy tables. A
		// clone of settings keeps the links of the content it kept.
		if ( 'over' === $job['mode'] ) {
			if ( $this->copied( $job, 'posts' ) ) {
				APG_Multisite_Translations::forget_site( $job['target'], 'post' );
			}
			if ( $this->copied( $job, 'terms' ) || $this->copied( $job, 'term_taxonomy' ) ) {
				APG_Multisite_Translations::forget_site( $job['target'], 'term' );
			}
		}

		if ( ! empty( $job['flags']['users'] ) ) {
			// Every member of the source site joins the target one with the same role.
			$usermeta = $wpdb->usermeta;
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Global table of the network.
			if ( 'over' === $job['mode'] ) {
				// Over an existing site, who joins is noted, and saved before joining, so undoing
				// the job takes them out again.
				$joining = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT m.user_id FROM {$usermeta} m
							LEFT JOIN {$usermeta} e ON ( e.user_id = m.user_id AND e.meta_key = %s )
							WHERE m.meta_key = %s AND e.umeta_id IS NULL",
						$job['target_prefix'] . 'capabilities',
						$job['source_prefix'] . 'capabilities'
					)
				);
				$known                = isset( $job['added_members'] ) ? (array) $job['added_members'] : array();
				$job['added_members'] = array_values( array_unique( array_merge( array_map( 'intval', $known ), array_map( 'intval', (array) $joining ) ) ) );
				if ( $joining && ! APG_Multisite_Clone_Jobs::save( $job ) ) {
					$job['error'] = __( 'The job could not be saved, so the members of the source site have not been added.', 'apg-multisite-suite' );
					return $job;
				}
			}
			foreach ( array( 'capabilities', 'user_level' ) as $suffix ) {
				$wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$usermeta} ( user_id, meta_key, meta_value )
							SELECT m.user_id, %s, m.meta_value FROM {$usermeta} m
							LEFT JOIN {$usermeta} e ON ( e.user_id = m.user_id AND e.meta_key = %s )
							WHERE m.meta_key = %s AND e.umeta_id IS NULL",
						$job['target_prefix'] . $suffix,
						$job['target_prefix'] . $suffix,
						$job['source_prefix'] . $suffix
					)
				);
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
				wp_cache_flush_group( 'user_meta' );
			} else {
				wp_cache_flush();
			}
		}

		$job['step']   = 'design';
		$job['offset'] = 0;
		$job['last']   = 0;

		return $job;
	}

	/**
	 * Media items and synced patterns used by the design of a site (see DESIGN_TYPES), with its
	 * logo and icon: a copy filtered by type keeps them with it.
	 *
	 * @param int $site_id Site.
	 * @return int[] Post IDs.
	 */
	private function design_references( $site_id ) {
		global $wpdb;

		$posts        = $wpdb->get_blog_prefix( (int) $site_id ) . 'posts';
		$placeholders = implode( ',', array_fill( 0, count( self::DESIGN_TYPES ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table built from the prefix; one %s per type.
		$contents = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_content FROM `{$posts}` WHERE post_type IN ( {$placeholders} ) AND post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )", self::DESIGN_TYPES ) );

		$ids = array();
		foreach ( $contents as $content ) {
			$ids = array_merge( $ids, self::referenced_ids( (string) $content ) );
		}
		foreach ( array( 'site_logo', 'site_icon' ) as $option ) {
			$ids[] = (int) get_blog_option( (int) $site_id, $option );
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Post IDs a block content refers to: images and other media (background images too), synced
	 * patterns and navigation menus.
	 *
	 * @param string $content Content.
	 * @return int[]
	 */
	private static function referenced_ids( $content ) {
		$ids = array();
		if ( preg_match_all( '/\bwp-image-(\d+)\b/', $content, $found ) ) {
			$ids = $found[1];
		}
		if ( preg_match_all( '/<!-- wp:(?:image|cover|file|video|audio|media-text|gallery|block|navigation)\s+(\{.*?\})\s*\/?-->/s', $content, $blocks ) ) {
			foreach ( $blocks[1] as $attributes ) {
				if ( preg_match_all( '/"(?:id|mediaId|ref)":(\d+)/', $attributes, $found ) ) {
					$ids = array_merge( $ids, $found[1] );
				}
				if ( preg_match_all( '/"ids":\[([\d,]*)\]/', $attributes, $found ) ) {
					foreach ( $found[1] as $list ) {
						$ids = array_merge( $ids, explode( ',', $list ) );
					}
				}
			}
		}
		$ids = array_merge( $ids, APG_Multisite_Media_Mapper::background_image_ids( $content ) );

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Without content, the design of the source still goes to the clone: its theme and settings
	 * came with the options, and a block theme keeps the rest in posts (see DESIGN_TYPES). They
	 * are added to the content of the target with new IDs, and what points to them follows: the
	 * menus of the navigation blocks, the synced patterns, the images (copied as a duplicate does),
	 * the font faces of each family and the Additional CSS of the theme mods. Over an existing
	 * site, its templates, parts, styles and CSS of the same theme give way to those of the source,
	 * and its menus and synced patterns with the same slug are overwritten in place.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function step_design( array $job ) {
		global $wpdb;

		if ( 'none' !== $job['content'] || ! $this->copied( $job, 'options' ) ) {
			$job['step'] = 'media';
			return $job;
		}

		// Over an existing site its content tables are copied aside first, one per request, so
		// undoing the job takes the design back out.
		if ( 'over' === $job['mode'] && ! empty( $job['backup'] ) ) {
			foreach ( array( 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta' ) as $suffix ) {
				$table = $job['target_prefix'] . $suffix;
				if ( ! isset( $job['backups'][ $table ] ) ) {
					return $this->backup_table( $job, $table );
				}
			}
		}

		$source = (int) $job['source'];
		$target = (int) $job['target'];
		$from   = $job['source_prefix'];
		$to     = $job['target_prefix'];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tables built from the prefixes; values prepared. Rows are written as they are, as the rest of the clone, so neither kses nor the hooks of a save change the markup.
		$placeholders = implode( ',', array_fill( 0, count( self::DESIGN_TYPES ), '%s' ) );
		$rows         = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$from}posts` WHERE post_type IN ( {$placeholders} ) AND post_status NOT IN ( 'auto-draft', 'trash', 'inherit' ) ORDER BY ID ASC", self::DESIGN_TYPES ), ARRAY_A );

		// The synced patterns the design uses.
		$refs = array();
		foreach ( $rows as $row ) {
			$refs = array_merge( $refs, self::referenced_ids( (string) $row['post_content'] ) );
		}
		$refs = array_values( array_unique( array_filter( array_map( 'intval', $refs ) ) ) );
		if ( $refs ) {
			$rows = array_merge( $rows, (array) $wpdb->get_results( "SELECT * FROM `{$from}posts` WHERE post_type = 'wp_block' AND post_status NOT IN ( 'auto-draft', 'trash', 'inherit' ) AND ID IN ( " . implode( ',', $refs ) . ' )', ARRAY_A ) );
		}

		if ( ! $rows ) {
			$job         = $this->design_options( $job, array() );
			$job['step'] = 'media';
			return $job;
		}

		$ids   = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'ID' ) ) );
		$terms = array();
		foreach ( (array) $wpdb->get_results( "SELECT r.object_id, tt.taxonomy, t.slug FROM `{$from}term_relationships` r INNER JOIN `{$from}term_taxonomy` tt ON ( tt.term_taxonomy_id = r.term_taxonomy_id ) INNER JOIN `{$from}terms` t ON ( t.term_id = tt.term_id ) WHERE r.object_id IN ( {$ids} ) AND tt.taxonomy IN ( 'wp_theme', 'wp_template_part_area' )" ) as $term ) {
			$terms[ (int) $term->object_id ][ $term->taxonomy ][] = $term->slug;
		}
		$meta = array();
		foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM `{$from}postmeta` WHERE post_id IN ( {$ids} ) AND meta_key NOT IN ( '_edit_lock', '_edit_last' ) ORDER BY meta_id ASC" ) as $field ) {
			$meta[ (int) $field->post_id ][] = array( $field->meta_key, $field->meta_value );
		}

		switch_to_blog( $target );

		// Over an existing site: what the source brings for the same theme replaces what it had, or
		// WordPress would pick one of the two. A font family it already has is kept with its faces.
		$map  = array();
		$kept = array();
		foreach ( $rows as $row ) {
			$id    = (int) $row['ID'];
			$theme = isset( $terms[ $id ]['wp_theme'][0] ) ? $terms[ $id ]['wp_theme'][0] : '';
			if ( in_array( $row['post_type'], array( 'wp_template', 'wp_template_part', 'wp_global_styles', 'custom_css' ), true ) ) {
				$same = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT p.ID FROM `{$to}posts` p WHERE p.post_type = %s AND p.post_name = %s AND ( %s = '' OR EXISTS ( SELECT 1 FROM `{$to}term_relationships` r INNER JOIN `{$to}term_taxonomy` tt ON ( tt.term_taxonomy_id = r.term_taxonomy_id ) INNER JOIN `{$to}terms` t ON ( t.term_id = tt.term_id ) WHERE r.object_id = p.ID AND tt.taxonomy = 'wp_theme' AND t.slug = %s ) )",
						$row['post_type'],
						$row['post_name'],
						$theme,
						$theme
					)
				);
				foreach ( $same as $old ) {
					wp_delete_post( (int) $old, true );
				}
			} elseif ( 'wp_font_family' === $row['post_type'] ) {
				$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM `{$to}posts` WHERE post_type = 'wp_font_family' AND post_name = %s AND post_status NOT IN ( 'auto-draft', 'trash' ) LIMIT 1", $row['post_name'] ) );
				if ( $existing ) {
					$map[ $id ]  = $existing;
					$kept[ $id ] = true;
					continue;
				}
			} elseif ( 'over' === $job['mode'] && in_array( $row['post_type'], array( 'wp_navigation', 'wp_block' ), true ) ) {
				// Recloning: the menu or pattern with the same slug is the one the previous clone
				// left. It is overwritten in place instead of added again, so the site does not end
				// up with two of each and whatever points to its ID keeps working.
				$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM `{$to}posts` WHERE post_type = %s AND post_name = %s AND post_status NOT IN ( 'auto-draft', 'trash', 'inherit' ) ORDER BY ID ASC LIMIT 1", $row['post_type'], $row['post_name'] ) );
				if ( $existing ) {
					$data = $row;
					unset( $data['ID'] );
					$data['post_parent'] = 0;
					$wpdb->update( "{$to}posts", $data, array( 'ID' => $existing ) );
					// Its fields are written again below, from the source.
					$wpdb->delete( "{$to}postmeta", array( 'post_id' => $existing ) );
					$map[ $id ] = $existing;
					continue;
				}
			}
			if ( 'wp_font_face' === $row['post_type'] && isset( $kept[ (int) $row['post_parent'] ] ) ) {
				continue;
			}

			$data = $row;
			unset( $data['ID'] );
			$data['post_parent'] = 0;
			if ( $wpdb->insert( "{$to}posts", $data ) ) {
				$map[ $id ] = (int) $wpdb->insert_id;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Then what each one holds, once every new ID is known.
		foreach ( $rows as $row ) {
			$id = (int) $row['ID'];
			if ( ! isset( $map[ $id ] ) || isset( $kept[ $id ] ) ) {
				continue;
			}
			$new = $map[ $id ];

			// Navigation menus and synced patterns, by ref; the images, as a duplicate does.
			$content = preg_replace_callback(
				'/<!-- wp:(?:navigation|block)\s+\{.*?\}\s*\/?-->/s',
				function ( $block ) use ( $map ) {
					return preg_replace_callback(
						'/"ref":(\d+)/',
						function ( $ref ) use ( $map ) {
							return '"ref":' . ( isset( $map[ (int) $ref[1] ] ) ? $map[ (int) $ref[1] ] : (int) $ref[1] );
						},
						$block[0]
					);
				},
				(string) $row['post_content']
			);
			// Images and backgrounds of blocks and of the global styles, which name their image by ID.
			$content = APG_Multisite_Cloner::map_content_media( $content, $source, $target );

			$changes = array(
				'post_parent' => isset( $map[ (int) $row['post_parent'] ] ) ? $map[ (int) $row['post_parent'] ] : 0,
			);
			$texts   = array(
				'post_content'          => $content,
				'post_content_filtered' => (string) $row['post_content_filtered'],
				'post_excerpt'          => (string) $row['post_excerpt'],
			);
			foreach ( $texts as $column => $value ) {
				$complete           = true;
				$changes[ $column ] = $this->replace_deep( $value, $job['pairs'], $complete );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Row written by this step.
			$wpdb->update( "{$to}posts", $changes, array( 'ID' => $new ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Rows written by this step, not a query.
			foreach ( isset( $meta[ $id ] ) ? $meta[ $id ] : array() as $field ) {
				$complete = true;
				$wpdb->insert(
					"{$to}postmeta",
					array(
						'post_id'    => $new,
						'meta_key'   => $field[0],
						'meta_value' => $this->replace_deep( $field[1], $job['pairs'], $complete ),
					)
				);
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			foreach ( isset( $terms[ $id ] ) ? $terms[ $id ] : array() as $taxonomy => $slugs ) {
				if ( taxonomy_exists( $taxonomy ) ) {
					wp_set_object_terms( $new, $slugs, $taxonomy );
				}
			}
			clean_post_cache( $new );
		}

		$job = $this->design_options( $job, $map );

		if ( function_exists( 'wp_clean_theme_json_cache' ) ) {
			wp_clean_theme_json_cache();
		}
		restore_current_blog();

		$job['step'] = 'media';

		return $job;
	}

	/**
	 * Options of the target (copied from the source) that point to posts of the design: the
	 * Additional CSS of each theme, and the logo and icon of the site, which get their copies.
	 * Runs on the target site.
	 *
	 * @param array $job Job.
	 * @param int[] $map Source post ID => post ID on the target.
	 * @return array
	 */
	private function design_options( array $job, array $map ) {
		global $wpdb;

		$switched = get_current_blog_id() !== (int) $job['target'];
		if ( $switched ) {
			switch_to_blog( (int) $job['target'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Option names, read as they are now.
		$names = (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'theme\\_mods\\_%'" );
		foreach ( $names as $name ) {
			$mods = get_option( $name );
			if ( ! is_array( $mods ) || empty( $mods['custom_css_post_id'] ) || (int) $mods['custom_css_post_id'] < 1 ) {
				continue;
			}
			// An ID of the source would name another post here: without its copy, WordPress finds
			// the CSS of the theme by its name.
			$old = (int) $mods['custom_css_post_id'];
			if ( isset( $map[ $old ] ) ) {
				$mods['custom_css_post_id'] = $map[ $old ];
			} else {
				unset( $mods['custom_css_post_id'] );
			}
			update_option( $name, $mods );
		}

		foreach ( array( 'site_logo', 'site_icon' ) as $option ) {
			$old = (int) get_option( $option );
			if ( $old ) {
				$new = APG_Multisite_Media_Mapper::get_equivalent( (int) $job['source'], $old, (int) $job['target'] );
				if ( $new ) {
					update_option( $option, $new );
				} else {
					delete_option( $option );
				}
			}
		}

		if ( $switched ) {
			restore_current_blog();
		}

		return $job;
	}

	/**
	 * Fixes the media references of the cloned attachments, a batch at a time.
	 *
	 * With media sharing on, a cloned attachment points to the same file as its source: it becomes
	 * a linked copy of the same original, registered with it, so the protection of shared files and
	 * the shared deletion know it. Otherwise it is an independent attachment and loses the
	 * references of its source.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function step_media( array $job ) {
		global $wpdb;

		$posts = $job['target_prefix'] . 'posts';
		$next  = ! empty( $job['flags']['files'] ) && ! APG_Multisite_Media_Module::is_sharing() ? 'files' : 'link';

		if ( ! $this->copied( $job, 'posts' ) ) {
			$job['step'] = $next;
			return $job;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name built from the prefix.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM `{$posts}` WHERE post_type = 'attachment' AND ID > %d ORDER BY ID ASC LIMIT 200", (int) $job['last'] ) ) );

		$sharing      = APG_Multisite_Media_Module::is_sharing();
		$origins      = array();
		$own          = array();
		$shared_files = array();
		$forget       = array();

		switch_to_blog( $job['target'] );
		foreach ( $ids as $attachment_id ) {
			$origin = get_post_meta( $attachment_id, 'apg_multisite_media_original_file', true );
			delete_post_meta( $attachment_id, 'apg_multisite_media_replication_info' );

			if ( ! $sharing ) {
				delete_post_meta( $attachment_id, 'apg_multisite_media_original_file' );
				continue;
			}

			// Its own copy of the files (a standard clone): independent media, in the own folder
			// of the target, never a member of the group of the original.
			if ( ! empty( $job['flags']['files'] ) ) {
				$origin = is_array( $origin ) && ! empty( $origin ) ? $origin : array( (int) $job['source'] => $attachment_id );
				if ( (int) key( $origin ) !== (int) $job['target'] ) {
					$forget[ (int) key( $origin ) ][] = (int) current( $origin );
				}
				delete_post_meta( $attachment_id, 'apg_multisite_media_original_file' );
				if ( 'own' === get_post_meta( $attachment_id, APG_Multisite_Media_Module::STORAGE_META, true ) ) {
					$own[] = $attachment_id;
				} else {
					$shared_files[] = $attachment_id;
				}
				update_post_meta( $attachment_id, APG_Multisite_Media_Module::STORAGE_META, 'own' );
				continue;
			}

			// A file the source kept in its own folder (uploaded before the sharing, or given back
			// to it) is not shared: the clone gets its own copy of it, in its own folder.
			if ( 'own' === get_post_meta( $attachment_id, APG_Multisite_Media_Module::STORAGE_META, true ) ) {
				delete_post_meta( $attachment_id, 'apg_multisite_media_original_file' );
				$own[] = $attachment_id;
				continue;
			}

			$origin = is_array( $origin ) && ! empty( $origin ) ? $origin : array( (int) $job['source'] => $attachment_id );
			if ( (int) key( $origin ) === (int) $job['target'] ) {
				// The original was an attachment of the site that has just been overwritten.
				delete_post_meta( $attachment_id, 'apg_multisite_media_original_file' );
				continue;
			}
			update_post_meta( $attachment_id, 'apg_multisite_media_original_file', $origin );
			$origins[ (int) key( $origin ) ][ (int) current( $origin ) ] = $attachment_id;
		}
		restore_current_blog();

		// An original whose copy on the target (overwritten) now has its own files forgets it.
		foreach ( $forget as $origin_blog => $ids_of ) {
			switch_to_blog( $origin_blog );
			foreach ( $ids_of as $origin_id ) {
				if ( 'attachment' !== get_post_type( $origin_id ) || ! APG_Multisite_Media_Module::lock_group( $origin_blog, $origin_id ) ) {
					continue;
				}
				$info = get_post_meta( $origin_id, 'apg_multisite_media_replication_info', true );
				if ( is_array( $info ) && isset( $info[ (int) $job['target'] ] ) ) {
					// Noted for the undo: the copy it had on the target before this job.
					$job['media_maps'][] = array( $origin_blog, (int) $origin_id, 0, (int) $info[ (int) $job['target'] ] );
					unset( $info[ (int) $job['target'] ] );
					$info ? update_post_meta( $origin_id, 'apg_multisite_media_replication_info', $info ) : delete_post_meta( $origin_id, 'apg_multisite_media_replication_info' );
				}
				APG_Multisite_Media_Module::unlock_group( $origin_blog, $origin_id );
			}
			restore_current_blog();
		}

		// Each original learns about its new copy.
		foreach ( $origins as $origin_blog => $copies ) {
			switch_to_blog( $origin_blog );
			foreach ( $copies as $origin_id => $copy_id ) {
				if ( 'attachment' !== get_post_type( $origin_id ) || ! APG_Multisite_Media_Module::lock_group( $origin_blog, $origin_id ) ) {
					continue;
				}
				$info = get_post_meta( $origin_id, 'apg_multisite_media_replication_info', true );
				$info = is_array( $info ) ? $info : array();

				// Noted for the undo: what the original said about the target before this job.
				$job['media_maps'][] = array( $origin_blog, (int) $origin_id, (int) $copy_id, isset( $info[ (int) $job['target'] ] ) ? (int) $info[ (int) $job['target'] ] : 0 );

				$info[ (int) $job['target'] ] = (int) $copy_id;
				update_post_meta( $origin_id, 'apg_multisite_media_replication_info', $info );
				APG_Multisite_Media_Module::unlock_group( $origin_blog, $origin_id );
			}
			restore_current_blog();
		}

		if ( $own ) {
			$this->copy_own_files( $job, $own );
		}
		if ( $shared_files ) {
			$this->copy_own_files( $job, $shared_files, 'shared' );
		}

		if ( count( $ids ) < 200 ) {
			$job['step']   = $next;
			$job['offset'] = 0;
		} else {
			$job['last'] = end( $ids );
		}

		return $job;
	}

	/**
	 * Copies the files of attachments the source kept in its own folder to the own folder of the
	 * target: the main file, every image size, the original of a scaled image and the backups of
	 * an edited one. They go through the same installer as the rest of the files, so what they
	 * replace is kept for the undo, and what fails is logged and can be retried.
	 *
	 * @param array  $job    Job.
	 * @param int[]  $ids    Attachments of the target.
	 * @param string $folder Folder of the source the files are in: own or shared (when the
	 *                       target gets its own copy of shared files).
	 */
	private function copy_own_files( array &$job, array $ids, $folder = 'own' ) {
		$media = APG_Multisite::instance()->get_module( 'media' );
		$from  = $media->get_folders( (int) $job['source'] )[ 'shared' === $folder ? 'shared' : 'own' ];
		$to    = $media->get_folders( (int) $job['target'] )['own'];
		$base  = untrailingslashit( (string) $job['target_uploads']['basedir'] );
		if ( $from === $to ) {
			return;
		}
		$src  = realpath( $from );
		$root = wp_mkdir_p( $to ) ? realpath( $to ) : false;

		// The failures point to the own folders, so a retry copies from the right place.
		$logged                              = $job;
		$logged['source_uploads']['basedir'] = $from;
		$logged['target_uploads']['basedir'] = $to;
		$broken                              = false === $src || false === $root || 0 !== strpos( $to . '/', $base . '/' );

		switch_to_blog( (int) $job['target'] );
		$sets = array();
		foreach ( $ids as $id ) {
			$relative = (string) get_post_meta( $id, '_wp_attached_file', true );
			if ( '' === $relative || false !== strpos( $relative, '..' ) ) {
				continue;
			}
			$dir   = dirname( $relative );
			$files = array( $relative );
			$meta  = wp_get_attachment_metadata( $id );
			$names = array();
			foreach ( array_merge( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array(), (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true ) ) as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$names[] = (string) $size['file'];
				}
			}
			if ( ! empty( $meta['original_image'] ) ) {
				$names[] = (string) $meta['original_image'];
			}
			foreach ( $names as $name ) {
				$files[] = ( '.' === $dir ? '' : $dir . '/' ) . wp_basename( $name );
			}
			$sets[] = array_unique( $files );
		}
		restore_current_blog();

		foreach ( $sets as $files ) {
			foreach ( $files as $file ) {
				$source      = $from . '/' . $file;
				$destination = $to . '/' . $file;
				// Where the undo and a retry find this file: relative to the uploads of the job.
				$backup_path = 0 === strpos( $destination, $base . '/' ) ? substr( $destination, strlen( $base ) + 1 ) : '';
				// Without its folders nothing can be copied: every file is noted, none skipped quietly.
				if ( $broken ) {
					$this->log_failed_file( $logged, $file, 'folder', $backup_path );
					continue;
				}
				$real = realpath( $source );
				// The source, links resolved, inside the own folder of the source site.
				if ( false === $real || is_link( $source ) || 0 !== strpos( $real, $src . DIRECTORY_SEPARATOR ) ) {
					$this->log_failed_file( $logged, $file, 'link', $backup_path );
					continue;
				}
				$folder = wp_mkdir_p( dirname( $destination ) ) ? realpath( dirname( $destination ) ) : false;
				if ( false === $folder || ( $folder !== $root && 0 !== strpos( $folder, $root . DIRECTORY_SEPARATOR ) ) || is_link( $destination ) ) {
					$this->log_failed_file( $logged, $file, 'folder', $backup_path );
					continue;
				}
				if ( is_file( $destination ) && md5_file( $destination ) === md5_file( $real ) ) {
					continue;
				}
				// Relative to the uploads of the target, where the undo puts the files back.
				$error = $this->install_file( $job, $real, $destination, $backup_path );
				if ( '' !== $error ) {
					$this->log_failed_file( $logged, $file, $error, $backup_path );
				}
			}
		}
	}

	/**
	 * Copies the next batch of uploaded files. Over an existing site, files that differ are
	 * replaced.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function step_files( array $job ) {
		$source = untrailingslashit( (string) $job['source_uploads']['basedir'] );
		$target = untrailingslashit( (string) $job['target_uploads']['basedir'] );

		if ( '' === $source || '' === $target || $source === $target || ! is_dir( $source ) ) {
			$job['step'] = 'link';
			return $job;
		}

		$skip_sites = is_main_site( $job['source'] ) ? $source . '/sites' : '';
		$position   = 0;
		$copied     = 0;
		wp_mkdir_p( $target );
		$root = realpath( $target );

		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );

		foreach ( $iterator as $file ) {
			$path = $file->getPathname();

			// The uploads of the main site hold the folders of every other site, and the backups of
			// the clones: leave them.
			if ( '' !== $skip_sites && ( 0 === strpos( $path, $skip_sites ) || 0 === strpos( $path, $source . '/' . APG_Multisite_Clone_Jobs::FILES_FOLDER ) ) ) {
				continue;
			}
			if ( $position++ < $job['offset'] ) {
				continue;
			}

			$relative    = substr( $path, strlen( $source ) );
			$destination = $target . $relative;
			$error       = '';
			if ( $file->isLink() || is_link( $destination ) ) {
				// Links can point outside the uploads folder: they are neither followed nor written through.
				$error = 'link';
			} elseif ( $file->isDir() ) {
				if ( ! wp_mkdir_p( $destination ) ) {
					$error = 'folder';
				}
			} elseif ( ! file_exists( $destination ) || 'over' === $job['mode'] ) {
				// Overwriting a site copies every file: two different images can have the same size.
				$folder = dirname( $destination );
				$real   = wp_mkdir_p( $folder ) ? realpath( $folder ) : false;
				if ( false === $real || false === $root || ( $real !== $root && 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) ) {
					// A folder of the target that is a link to somewhere else: never written through.
					$error = false === $real ? 'folder' : 'link';
				} else {
					$error = $this->install_file( $job, $path, $destination, $relative );
				}
			}
			if ( '' !== $error ) {
				// Logged at once, every one of them, so each can be retried from the Activity tab.
				$job['failed_files'] = isset( $job['failed_files'] ) ? $job['failed_files'] + 1 : 1;
				$this->log_failed_file( $job, ltrim( $relative, '/\\' ), $error );
			}

			++$job['offset'];
			if ( ++$copied >= 300 ) {
				return $job;
			}
		}

		$job['step']   = 'link';
		$job['offset'] = 0;

		return $job;
	}

	/**
	 * Keeps what an overwrite is about to replace: the file that was there is moved to the backup
	 * of the job, and a file that was not there is noted, so undoing the clone removes it.
	 *
	 * @param array  $job         Job. Its backup folder is set the first time.
	 * @param string $relative    Path inside the uploads.
	 * @param string $destination Path of the file on the target site.
	 * @param bool   $existed     Whether there was a file.
	 * @return bool Whether it could be kept.
	 */
	private function backup_file( array &$job, $relative, $destination, $existed ) {
		if ( 'over' !== $job['mode'] || empty( $job['backup'] ) ) {
			return true;
		}

		if ( empty( $job['files_backup'] ) ) {
			$job['files_backup'] = APG_Multisite_Clone_Jobs::files_folder( $job['id'] );
			wp_mkdir_p( $job['files_backup'] . '/archivos' );
			// The backup folder must never be listed or served.
			file_put_contents( $job['files_backup'] . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Backup folder of the plugin.
			file_put_contents( dirname( $job['files_backup'] ) . '/.htaccess', "Require all denied\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Backup folder of the plugin.
		}

		$relative = ltrim( $relative, '/\\' );
		$saved    = $job['files_backup'] . '/archivos/' . $relative;
		// A file whose original is already saved existed before the job, even if an attempt that
		// died moved it away: it is never noted as new, or the undo would delete it.
		if ( ! $existed && ! file_exists( $saved ) ) {
			return false !== file_put_contents( $job['files_backup'] . '/nuevos.txt', $relative . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Backup folder of the plugin.
		}
		// And the other way round: a file this job created (an attempt that died installed it)
		// is still new, never an original to give back.
		$manifest = $job['files_backup'] . '/nuevos.txt';
		if ( $existed && ! file_exists( $saved ) && file_exists( $manifest ) ) {
			$listed = is_readable( $manifest ) ? file( $manifest, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : false;
			if ( false === $listed ) {
				// The list cannot be read: nothing is taken for an original.
				return false;
			}
			if ( in_array( $relative, $listed, true ) ) {
				return true;
			}
		}

		// Already saved by an attempt that died: that copy is the original, never replaced.
		if ( file_exists( $saved ) ) {
			return true;
		}
		return wp_mkdir_p( dirname( $saved ) ) && rename( $destination, $saved ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Inside the uploads.
	}

	/**
	 * Puts a file of the source in its place on the target. It is copied to a temporary file with
	 * an unpredictable name first, so a copy cut halfway never leaves half a file; then the file
	 * that was there goes to the backup of the job; then the copy takes its place. If that last
	 * move fails, the old file goes back: the target is never left without it.
	 *
	 * @param array  $job         Job. Its backup folder is set the first time.
	 * @param string $path        File of the source.
	 * @param string $destination Path on the target.
	 * @param string $relative    Path inside the uploads.
	 * @return string '' when done, or the error code (link, copy).
	 */
	private function install_file( array &$job, $path, $destination, $relative ) {
		$temporary = $destination . '.apg-' . strtolower( wp_generate_password( 12, false ) ) . '.tmp';
		if ( file_exists( $temporary ) || is_link( $temporary ) ) {
			return 'link';
		}
		if ( ! copy( $path, $temporary ) ) {
			wp_delete_file( $temporary );
			return 'copy';
		}

		$existed = file_exists( $destination );
		if ( ! $this->backup_file( $job, $relative, $destination, $existed ) ) {
			wp_delete_file( $temporary );
			return 'copy';
		}

		if ( ! rename( $temporary, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Inside the uploads.
			wp_delete_file( $temporary );
			$saved = empty( $job['files_backup'] ) ? '' : $job['files_backup'] . '/archivos/' . ltrim( $relative, '/\\' );
			if ( $existed && '' !== $saved && file_exists( $saved ) && ! file_exists( $destination ) ) {
				rename( $saved, $destination ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Putting the old file back.
			}
			return 'copy';
		}

		return '';
	}

	/**
	 * Logs a file that could not be copied, with what is needed to retry it.
	 *
	 * @param array  $job         Job.
	 * @param string $relative    Path inside the uploads.
	 * @param string $error       link|folder|copy.
	 * @param string $backup_path Where its old version was kept, inside the uploads, if any.
	 */
	private function log_failed_file( array $job, $relative, $error, $backup_path = '' ) {
		APG_Multisite_Log::add(
			$this->get_id(),
			'file',
			$this->log_data(
				$job,
				array(
					'path'    => $relative,
					'message' => $this->file_error( $error ),
					'source'  => untrailingslashit( (string) $job['source_uploads']['basedir'] ),
					'target'  => untrailingslashit( (string) $job['target_uploads']['basedir'] ),
					// Where the undo looks for the file it replaced, when it is not the same path.
					'backup'  => (string) $backup_path,
				),
				'failed'
			)
		);
	}

	/**
	 * Links the next batch of posts and terms of the target site with the originals.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function step_link( array $job ) {
		global $wpdb;

		// Linking by ID is only right when the content tables were copied: otherwise the target keeps
		// its own objects, and an equal ID is a coincidence, not a copy. Posts and terms each need
		// their own tables.
		$link_terms = $this->copied( $job, 'terms' ) && $this->copied( $job, 'term_taxonomy' );
		if ( empty( $job['flags']['link'] ) || 'none' === $job['content'] || ( ! $this->copied( $job, 'posts' ) && ! $link_terms ) ) {
			$job['step'] = 'finish';
			return $job;
		}
		if ( ! $this->copied( $job, 'posts' ) ) {
			return $this->link_terms( $job, $link_terms );
		}

		$post_types = APG_Multisite_Content_Module::linkable_post_types();

		// The tables are copies, so every object keeps its ID on the target site.
		switch_to_blog( $job['source'] );
		$posts = get_posts(
			array(
				'post_type'      => $post_types,
				'post_status'    => 'any',
				'posts_per_page' => 100,
				'offset'         => $job['offset'],
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);
		$types = array();
		foreach ( $posts as $post_id ) {
			$types[ $post_id ] = (string) get_post_type( $post_id );
		}
		restore_current_blog();

		// Only what was really copied: the content may have been filtered.
		$copied = array();
		if ( $types ) {
			$target_posts = $job['target_prefix'] . 'posts';
			$placeholders = implode( ',', array_fill( 0, count( $types ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name built from the prefix; one %d per ID.
			$copied = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM `{$target_posts}` WHERE ID IN ( {$placeholders} )", array_keys( $types ) ) ) );
		}

		foreach ( $types as $post_id => $post_type ) {
			if ( in_array( (int) $post_id, $copied, true ) ) {
				APG_Multisite_Translations::link( $job['source'], 'post', $post_id, $job['target'], $post_id, $post_type );
				APG_Multisite_Translations::mark_synced( $job['target'], 'post', $post_id, $job['source'], $post_id );
			}
		}

		if ( count( $posts ) === 100 ) {
			$job['offset'] += 100;
			return $job;
		}

		return $this->link_terms( $job, $link_terms );
	}

	/**
	 * Copies aside every translation group the target site belongs to, so undoing the clone
	 * brings its links back, those of the other sites of each group included.
	 *
	 * @param array $job Job.
	 * @return string Backup table.
	 */
	private function backup_translations( array $job ) {
		global $wpdb;

		$table  = APG_Multisite_Translations::table();
		$backup = $wpdb->base_prefix . 'apgold_' . $job['id'] . '_tr';
		$stage  = $wpdb->base_prefix . 'apgbak_' . $job['id'] . '_tr';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin tables.
		// A complete copy from a request that died before saving the job is kept as it is.
		if ( APG_Multisite_Clone_Jobs::table_exists( $backup ) ) {
			return $backup;
		}
		// Made aside and renamed at the end: the backup name only exists once the copy is whole.
		$wpdb->query( "DROP TABLE IF EXISTS `{$stage}`" );
		$select   = $wpdb->prepare( "SELECT t.* FROM `{$table}` t INNER JOIN ( SELECT DISTINCT group_id FROM `{$table}` WHERE blog_id = %d ) g ON ( g.group_id = t.group_id )", (int) $job['target'] );
		$expected = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( {$select} ) apg_cuenta" );
		// Every statement is checked, and the copy only gets its name once it has every row.
		$ok = false !== $wpdb->query( "CREATE TABLE `{$stage}` LIKE `{$table}`" );
		if ( $ok ) {
			$inserted = $wpdb->query( "INSERT INTO `{$stage}` {$select}" );
			$ok       = false !== $inserted && (int) $inserted === $expected;
		}
		$ok = $ok && false !== $wpdb->query( "RENAME TABLE `{$stage}` TO `{$backup}`" );
		if ( ! $ok ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$stage}`" );
			return '';
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $backup;
	}

	/**
	 * Whether a table of the source site is among the copied ones.
	 *
	 * @param array  $job   Job.
	 * @param string $table Table name without prefix.
	 * @return bool
	 */
	private function copied( array $job, $table ) {
		return in_array( $job['source_prefix'] . $table, $job['tables'], true );
	}

	/**
	 * Links the terms of the clone with those of the source, all at once: there are far fewer
	 * than posts.
	 *
	 * @param array $job  Job.
	 * @param bool  $link Whether the taxonomy tables were copied.
	 * @return array
	 */
	private function link_terms( array $job, $link ) {
		if ( ! $link ) {
			$job['step'] = 'finish';
			return $job;
		}

		$terms = $this->linkable_terms( (int) $job['source'], APG_Multisite_Content_Module::linkable_post_types() );

		switch_to_blog( $job['source'] );
		update_option( APG_Multisite_Content_Module::REFRESH_OPTION, 0, false );
		restore_current_blog();

		foreach ( $terms as $term ) {
			APG_Multisite_Translations::link( $job['source'], 'term', $term->term_id, $job['target'], $term->term_id, $term->taxonomy );
		}

		$job['step'] = 'finish';

		return $job;
	}

	/**
	 * Last step: relationships, and the caches of an overwritten site.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function step_finish( array $job ) {
		if ( ! empty( $job['flags']['relationships'] ) ) {
			// Kept for the undo: the relationships before this job gave the target new ones.
			$job['relationships_before'] = get_site_option( 'apg_multisite_relationships', array() );
			APG_Multisite_Network::instance()->copy_relationships( $job['source'], $job['target'] );
		}

		if ( ! empty( $job['flags']['staging'] ) ) {
			$this->apply_staging( (int) $job['target'] );
		} elseif ( 'over' === $job['mode'] ) {
			self::set_visibility( (int) $job['target'], isset( $job['blog_public_before'] ) ? '1' === $job['blog_public_before'] : true );
		} else {
			// A new copy of a live site: duplicate content until someone puts it in production.
			self::set_visibility( (int) $job['target'], false );
			update_blog_option( (int) $job['target'], self::HIDDEN_OPTION, time() );
		}

		// An overwritten site may have anything of its old content in the object cache.
		if ( 'over' === $job['mode'] ) {
			wp_cache_flush();
		}

		/**
		 * Fires when a site has been cloned.
		 *
		 * @since 0.1.0
		 *
		 * @param int   $target Target site.
		 * @param int   $source Source site.
		 * @param array $job    Cloning job.
		 */
		do_action( 'apg_multisite_site_cloned', $job['target'], $job['source'], $job );

		$job['step'] = 'done';

		return $job;
	}
}
