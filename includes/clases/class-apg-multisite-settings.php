<?php
/**
 * Network settings page.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders and saves the network settings: the General tab (license and modules) and one tab per
 * enabled module, divided in sections.
 */
final class APG_Multisite_Settings {

	/**
	 * Settings page slug.
	 */
	const PAGE_SLUG = 'apg-multisite-suite';

	/**
	 * Network edit action that saves the settings (network_admin_edit_{action}).
	 */
	const SAVE_ACTION = 'apg_multisite_save';

	/**
	 * Handle of the batch process dialog script.
	 */
	const PROCESS_HANDLE = 'apg_multisite_proceso';

	/**
	 * Site transient prefix of the post-save notice, completed with the user ID.
	 */
	const NOTICE_TRANSIENT = 'apg_multisite_settings_notice_';

	/**
	 * Hook suffix of the settings page.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Returns the singleton.
	 *
	 * @return APG_Multisite_Settings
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
	 * Adds the page under Network Admin > Settings.
	 */
	public function add_plugin_page() {
		$this->hook_suffix = (string) add_submenu_page(
			'settings.php',
			__( 'APG Multisite Suite', 'apg-multisite-suite' ),
			__( 'APG Multisite Suite', 'apg-multisite-suite' ),
			'manage_network_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);

		// The native Help tab of WordPress explains every section of the current tab.
		if ( '' !== $this->hook_suffix ) {
			add_action( 'load-' . $this->hook_suffix, array( 'APG_Multisite_Help', 'add_tabs' ) );
		}
	}

	/**
	 * A direct link to the plugin in the Network Admin menu of the toolbar (My Sites), after
	 * the links of WordPress.
	 *
	 * @param WP_Admin_Bar $admin_bar Toolbar.
	 */
	public function add_admin_bar_link( $admin_bar ) {
		if ( ! current_user_can( 'manage_network_options' ) || ! $admin_bar->get_node( 'network-admin' ) ) {
			return;
		}

		$admin_bar->add_node(
			array(
				'parent' => 'network-admin',
				'id'     => 'network-admin-apg-multisite-suite',
				'title'  => __( 'APG Multisite Suite', 'apg-multisite-suite' ),
				'href'   => self::get_page_url(),
			)
		);
	}

	/**
	 * Loads the assets of the settings page.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		self::enqueue_process_script();
		self::enqueue_selectwoo();
		$this->enqueue_module_assets();
		if ( 'packages' === $this->get_current_tab() ) {
			APG_Multisite_Package_Admin::enqueue();
		}
	}

	/**
	 * Loads the progress dialog of the batch processes (assets/js/proceso.js) and its texts: also
	 * the Copy buttons and the links that confirm first, on every screen of the plugin.
	 *
	 * @param bool $style Whether to load the stylesheet of the plugin too, which draws the dialog,
	 *                    the Copy buttons and the delete buttons. Screens of WordPress that only
	 *                    use the confirmations (the editor) leave it out.
	 */
	public static function enqueue_process_script( $style = true ) {
		if ( $style ) {
			apg_multisite_encola_estilo();
		}
		wp_enqueue_script( self::PROCESS_HANDLE, APG_MULTISITE_URL . 'assets/js/proceso.js', array( 'jquery', 'wp-a11y' ), apg_multisite_version_de( 'assets/js/proceso.js' ), true );
		wp_localize_script(
			self::PROCESS_HANDLE,
			'apg_multisite_proceso',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'total_label'     => __( 'Total:', 'apg-multisite-suite' ),
				'remaining_label' => __( 'Remaining:', 'apg-multisite-suite' ),
				'calculating'     => __( 'calculating…', 'apg-multisite-suite' ),
				'pause'           => __( 'Pause process', 'apg-multisite-suite' ),
				'resume'          => __( 'Resume process', 'apg-multisite-suite' ),
				'terminate'       => __( 'Terminate process', 'apg-multisite-suite' ),
				'close'           => __( 'Close window', 'apg-multisite-suite' ),
				'confirm_end'     => __( 'Terminate the process? You can start it again later: what is done is kept.', 'apg-multisite-suite' ),
				'confirm_cancel'  => __( 'Stop the job? A site being overwritten goes back to how it was.', 'apg-multisite-suite' ),
				'checking'        => __( 'Checking what is going to be done…', 'apg-multisite-suite' ),
				'start'           => __( 'Start', 'apg-multisite-suite' ),
				'cancel'          => __( 'Cancel', 'apg-multisite-suite' ),
				'finished'        => __( 'The process has finished.', 'apg-multisite-suite' ),
				'error'           => __( 'The process has failed. Check the JavaScript console of your browser and the PHP error log of the server.', 'apg-multisite-suite' ),
				'stalled'         => __( 'The process has stalled: the last batch did nothing. Check the PHP error log of the server.', 'apg-multisite-suite' ),
				'missing'         => __( 'Fill in every field of the form first.', 'apg-multisite-suite' ),
				'copy'            => __( 'Copy', 'apg-multisite-suite' ),
				'copied'          => __( 'Copied', 'apg-multisite-suite' ),
				'copy_failed'     => __( 'It could not be copied: select it and copy it by hand.', 'apg-multisite-suite' ),
				'link_label'      => __( 'Link', 'apg-multisite-suite' ),
			)
		);
	}

	/**
	 * Loads the scripts and styles of the module of the current tab, and the shared ones.
	 */
	private function enqueue_module_assets() {
		$module = APG_Multisite::instance()->get_module( $this->get_current_tab() );
		if ( $module ) {
			$module->enqueue_settings_assets( $this->get_current_section( $module ) );
		}
	}

	/**
	 * Searchable selectors (.apg-multisite-select) with SelectWoo.
	 *
	 * The network admin rarely has WooCommerce loaded, and without it a native multiple select is
	 * a bare list box that needs Ctrl-click. So the copy already registered is used first, then
	 * the one of WooCommerce if it is installed, and only then the copy shipped with the plugin:
	 * a single SelectWoo is ever loaded. Without JavaScript the native select still works.
	 */
	public static function enqueue_selectwoo() {
		$woo_js  = WP_PLUGIN_DIR . '/woocommerce/assets/js/selectWoo/selectWoo.full.min.js';
		$woo_css = WP_PLUGIN_DIR . '/woocommerce/assets/css/select2.css';

		if ( ! wp_script_is( 'selectWoo', 'registered' ) && ! wp_script_is( 'select2', 'registered' ) ) {
			if ( file_exists( $woo_js ) ) {
				wp_register_script( 'selectWoo', plugins_url( 'woocommerce/assets/js/selectWoo/selectWoo.full.min.js' ), array( 'jquery' ), '1.0.6', true );
			} else {
				$min = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : '.min';
				wp_register_script( 'selectWoo', APG_MULTISITE_URL . 'assets/vendor/selectwoo/selectWoo.full' . $min . '.js', array( 'jquery' ), '1.0.10', true );
			}
		}
		if ( ! wp_style_is( 'select2', 'registered' ) ) {
			if ( file_exists( $woo_css ) ) {
				wp_register_style( 'select2', plugins_url( 'woocommerce/assets/css/select2.css' ), array(), '4.0.3' );
			} else {
				wp_register_style( 'select2', APG_MULTISITE_URL . 'assets/vendor/selectwoo/select2.css', array(), '1.0.10' );
			}
		}

		$handle = wp_script_is( 'selectWoo', 'registered' ) ? 'selectWoo' : 'select2';

		wp_enqueue_style( 'select2' );
		wp_enqueue_script( 'apg-multisite-selectores', APG_MULTISITE_URL . 'assets/js/selectores.js', array( 'jquery', $handle ), apg_multisite_version_de( 'assets/js/selectores.js' ), true );
		wp_localize_script(
			'apg-multisite-selectores',
			'apg_multisite_selectores',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'noResults'     => __( 'No matches found', 'apg-multisite-suite' ),
				'searching'     => __( 'Searching…', 'apg-multisite-suite' ),
				'errorLoading'  => __( 'The results could not be loaded.', 'apg-multisite-suite' ),
				'loadingMore'   => __( 'Loading more results…', 'apg-multisite-suite' ),
				/* translators: %d: number of characters. */
				'inputTooLong'  => __( 'Delete %d characters', 'apg-multisite-suite' ),
				/* translators: %d: number of characters. */
				'inputTooShort' => __( 'Type %d more characters', 'apg-multisite-suite' ),
				/* translators: %d: number of items. */
				'maximum'       => __( 'You can only choose %d items', 'apg-multisite-suite' ),
				'removeAll'     => __( 'Remove all', 'apg-multisite-suite' ),
				'removeItem'    => __( 'Remove item', 'apg-multisite-suite' ),
				'search'        => __( 'Search', 'apg-multisite-suite' ),
			)
		);
	}

	/**
	 * Tabs available with the current settings: General plus every enabled and available module.
	 *
	 * @return array Slug => label.
	 */
	public function get_tabs() {
		$tabs = array( 'general' => __( 'General', 'apg-multisite-suite' ) );

		foreach ( APG_Multisite::instance()->get_modules() as $id => $module ) {
			if ( APG_Multisite::is_module_enabled( $id ) && $module->is_available() ) {
				$tabs[ $id ] = $module->get_name();
			}
		}

		$tabs['packages'] = __( 'Export and import sites', 'apg-multisite-suite' );
		$tabs['activity'] = __( 'Activity', 'apg-multisite-suite' );

		return $tabs;
	}

	/**
	 * Sections of a module tab, the relationship matrix included when the module uses it.
	 *
	 * @param APG_Multisite_Module $module Module.
	 * @return array Slug => label.
	 */
	public function get_sections( APG_Multisite_Module $module ) {
		$sections = $module->get_sections();

		if ( $module->uses_relationships() ) {
			$first    = array_slice( $sections, 0, 1, true );
			$rest     = array_slice( $sections, 1, null, true );
			$sections = $first + array( 'relationships' => __( 'Site relationships', 'apg-multisite-suite' ) ) + $rest;
		}

		return $sections;
	}

	/**
	 * Tab requested in the URL. Only decides which section is displayed, so it needs no nonce:
	 * it is read through filter_input() and accepted only if it is one of the available tabs.
	 *
	 * @return string
	 */
	private function get_current_tab() {
		$tab = self::query_key( 'tab' );
		return array_key_exists( $tab, $this->get_tabs() ) ? $tab : 'general';
	}

	/**
	 * Section requested in the URL, validated against the sections of the module.
	 *
	 * @param APG_Multisite_Module $module Module.
	 * @return string
	 */
	private function get_current_section( APG_Multisite_Module $module ) {
		$sections = $this->get_sections( $module );
		$section  = self::query_key( 'section' );
		return array_key_exists( $section, $sections ) ? $section : (string) key( $sections );
	}

	/**
	 * Subsection requested in the URL, validated against the subsections of the section: the first
	 * one when it is missing or unknown, '' when the section has none.
	 *
	 * @param APG_Multisite_Module $module  Module.
	 * @param string               $section Section slug.
	 * @return string
	 */
	public static function get_current_subsection( APG_Multisite_Module $module, $section ) {
		$subsections = $module->get_subsections( $section );
		if ( ! $subsections ) {
			return '';
		}
		$sub = self::query_key( 'sub' );
		return array_key_exists( $sub, $subsections ) ? $sub : (string) key( $subsections );
	}

	/**
	 * Slug of a parameter of the URL, read through filter_input(): '' when it is missing.
	 *
	 * @param string $name Parameter name.
	 * @return string
	 */
	private static function query_key( $name ) {
		$value = filter_input( INPUT_GET, $name, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		return sanitize_key( is_string( $value ) ? $value : '' );
	}

	/**
	 * URL of the settings page.
	 *
	 * @param string $tab     Tab slug.
	 * @param string $section Section slug.
	 * @param string $sub     Subsection slug.
	 * @return string
	 */
	public static function get_page_url( $tab = 'general', $section = '', $sub = '' ) {
		$args = array(
			'page' => self::PAGE_SLUG,
			'tab'  => $tab,
		);
		if ( '' !== $section ) {
			$args['section'] = $section;
		}
		if ( '' !== $sub ) {
			$args['sub'] = $sub;
		}
		return add_query_arg( $args, network_admin_url( 'settings.php' ) );
	}

	/**
	 * Outputs the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'apg-multisite-suite' ), 403 );
		}

		$tab     = $this->get_current_tab();
		$module  = APG_Multisite::instance()->get_module( $tab );
		$section = $module ? $this->get_current_section( $module ) : '';
		?>
		<div class="wrap apg-multisite">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'APG Multisite Suite Options', 'apg-multisite-suite' ); ?></h1>
			<hr class="wp-header-end" />
			<?php
			$this->render_saved_notice();
			$this->render_switched_off_notice( $tab );
			?>
			<p><?php esc_html_e( 'Link the sites of your WordPress Multisite network: shared media, synchronised users, translated and cloned content with a language switcher, linked WooCommerce products, settings copy and site cloning.', 'apg-multisite-suite' ); ?></p>
			<?php
			$marca = false;
			if ( ! $marca ) {
				require APG_MULTISITE_PATH . 'includes/cuadro-informacion.php';
			}
			?>
			<div id="formulario">
				<?php $this->render_header(); ?>
				<?php
				$this->render_tabs( $tab );
				if ( $module ) {
					$this->render_module( $module, $section );
				} elseif ( 'activity' === $tab ) {
					APG_Multisite_Activity::render();
				} elseif ( 'packages' === $tab ) {
					APG_Multisite_Package_Admin::render();
				} else {
					$this->render_general_tab();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Opens the settings form of a tab and section.
	 *
	 * @param string $tab     Tab slug.
	 * @param string $section Section slug.
	 * @param string $sub     Subsection slug, if the section has subsections.
	 */
	private function open_form( $tab, $section, $sub = '' ) {
		$action_url = add_query_arg( 'action', self::SAVE_ACTION, network_admin_url( 'edit.php' ) );
		?>
		<form method="post" action="<?php echo esc_url( $action_url ); ?>">
			<?php wp_nonce_field( self::SAVE_ACTION ); ?>
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>" />
			<input type="hidden" name="section" value="<?php echo esc_attr( $section ); ?>" />
			<?php if ( '' !== $sub ) : ?>
				<input type="hidden" name="sub" value="<?php echo esc_attr( $sub ); ?>" />
			<?php endif; ?>
		<?php
	}

	/**
	 * Outputs a module tab: the section navigation and the current section.
	 *
	 * @param APG_Multisite_Module $module  Module.
	 * @param string               $section Current section.
	 */
	private function render_module( APG_Multisite_Module $module, $section ) {
		$sections = $this->get_sections( $module );

		$this->render_section_links(
			$sections,
			$section,
			'apg-multisite-sections',
			function ( $slug ) use ( $module ) {
				return self::get_page_url( $module->get_id(), $slug );
			}
		);

		// A section that gathers several tools: one subsection each, on a line of its own.
		$sub = self::get_current_subsection( $module, $section );
		$this->render_section_links(
			$module->get_subsections( $section ),
			$sub,
			'apg-multisite-sections apg-multisite-subsections',
			function ( $slug ) use ( $module, $section ) {
				return self::get_page_url( $module->get_id(), $section, $slug );
			}
		);

		$has_form = 'relationships' === $section || $module->section_has_form( $section );

		if ( $has_form ) {
			$this->open_form( $module->get_id(), $section, $sub );
		}

		if ( 'relationships' === $section ) {
			$this->render_relationships( $module );
		} else {
			$module->render_section( $section );
		}

		if ( $has_form ) {
			$label = 'relationships' === $section ? __( 'Save Changes', 'apg-multisite-suite' ) : $module->get_submit_label( $section );
			if ( '' !== $label ) {
				submit_button( $label );
			}
			echo '</form>';
		}
	}

	/**
	 * Outputs a line of links to the sections or subsections of a tab, when there is more than one.
	 *
	 * @param array    $links   Slug => label.
	 * @param string   $current Current slug.
	 * @param string   $class   Classes of the list.
	 * @param callable $url     Receives a slug and returns its address.
	 */
	private function render_section_links( array $links, $current, $class, $url ) {
		if ( count( $links ) < 2 ) {
			return;
		}

		echo '<ul class="subsubsub ' . esc_attr( $class ) . '">';
		$last = (string) array_key_last( $links );
		foreach ( $links as $slug => $label ) {
			printf(
				'<li><a href="%1$s" class="%2$s"%3$s>%4$s</a>%5$s</li>',
				esc_url( $url( $slug ) ),
				esc_attr( $slug === $current ? 'current' : '' ),
				$slug === $current ? ' aria-current="page"' : '',
				esc_html( $label ),
				$slug === $last ? '' : ' |'
			);
		}
		echo '</ul><br class="clear" />';
	}

	/**
	 * Header image of the settings page, linked to the page of the plugin.
	 */
	private function render_header() {
		global $apg_multisite;

		if ( ! file_exists( APG_MULTISITE_PATH . 'assets/images/cabecera.jpg' ) ) {
			return;
		}
		?>
		<div class="cabecera"><a href="<?php echo esc_url( $apg_multisite['plugin_url'] ); ?>" title="<?php echo esc_attr( $apg_multisite['plugin'] ); ?>" target="_blank"><img src="<?php echo esc_url( APG_MULTISITE_URL . 'assets/images/cabecera.jpg' ); ?>" class="imagen" alt="<?php echo esc_attr( $apg_multisite['plugin'] ); ?>" /></a></div>
		<?php
	}


	/**
	 * Shows, once, the result of the last save of the current user.
	 */
	private function render_saved_notice() {
		$key    = self::NOTICE_TRANSIENT . get_current_user_id();
		$notice = get_site_transient( $key );

		if ( ! $notice ) {
			return;
		}

		delete_site_transient( $key );

		$messages = array(
			'saved'   => __( 'Settings saved.', 'apg-multisite-suite' ),
			'cleared' => __( 'The “ignore” flags have been cleared on every site.', 'apg-multisite-suite' ),
		);

		/**
		 * Filters the messages shown after saving the settings, keyed by notice slug.
		 *
		 * @since 0.1.0
		 *
		 * @param array $messages Notice slug => message.
		 */
		$messages = apply_filters( 'apg_multisite_settings_notices', $messages );

		if ( isset( $messages[ $notice ] ) ) {
			wp_admin_notice(
				esc_html( $messages[ $notice ] ),
				array(
					'type'        => self::get_notice_type( (string) $notice ),
					'dismissible' => true,
				)
			);
		}
	}

	/**
	 * Type of a notice shown after a redirect: success, warning, error or info.
	 *
	 * The keys of every module are listed here; a key that is not listed is an error when it
	 * ends in _failed, a warning when it ends in _none, _busy or _partial, and a success
	 * otherwise.
	 *
	 * @param string $notice Notice slug.
	 * @return string
	 */
	public static function get_notice_type( $notice ) {
		$types = array(
			// General and configuration.
			'saved'              => 'success',
			'cleared'            => 'success',
			'config_imported'    => 'success',
			'config_failed'      => 'error',
			// Activity.
			'retry_ok'           => 'success',
			'retry_failed'       => 'error',
			'retry_none'         => 'warning',
			'log_cleared'        => 'success',
			// Settings copy.
			'copy_undone'        => 'success',
			'copy_undo_none'     => 'warning',
			'copy_undo_partial'  => 'warning',
			// Site cloner.
			'tables_dropped'     => 'success',
			'tables_none'        => 'warning',
			'jobs_deleted'          => 'success',
			'jobs_finished_deleted' => 'success',
			'jobs_partial'          => 'warning',
			'jobs_bulk_none'        => 'warning',
			'job_paused'         => 'success',
			'job_resumed'        => 'success',
			'job_cancelled'      => 'success',
			'job_restored'       => 'success',
			'job_dropped'        => 'success',
			'job_site'           => 'success',
			'job_none'           => 'warning',
			'job_busy'           => 'warning',
			'job_changed_since'  => 'warning',
			'job_restore_failed' => 'error',
			// Machine translation.
			'mt_saved'           => 'success',
			'mt_failed'          => 'warning',
		);

		/**
		 * Filters the type of the notices shown after saving the settings, keyed by notice slug.
		 *
		 * @since 2.1.0
		 *
		 * @param array $types Notice slug => success, warning, error or info.
		 */
		$types = apply_filters( 'apg_multisite_settings_notice_types', $types );

		if ( isset( $types[ $notice ] ) && in_array( $types[ $notice ], array( 'success', 'warning', 'error', 'info' ), true ) ) {
			return $types[ $notice ];
		}
		if ( preg_match( '/_failed$/', $notice ) ) {
			return 'error';
		}
		return preg_match( '/(_none|_busy|_partial)$/', $notice ) ? 'warning' : 'success';
	}

	/**
	 * Tells why a module tab asked for in the address is not shown: the module is switched off,
	 * or it cannot work on this network.
	 *
	 * @param string $tab Tab being shown.
	 */
	private function render_switched_off_notice( $tab ) {
		$asked  = self::query_key( 'tab' );
		$module = '' !== $asked && $asked !== $tab ? APG_Multisite::instance()->get_module( $asked ) : null;
		if ( ! $module ) {
			return;
		}
		wp_admin_notice(
			esc_html( $module->is_available() ? __( 'This module is switched off: switch it on in General.', 'apg-multisite-suite' ) : $module->get_unavailable_reason() ),
			array( 'type' => 'warning' )
		);
	}

	/**
	 * Outputs the navigation tabs.
	 *
	 * @param string $current Current tab.
	 */
	private function render_tabs( $current ) {
		echo '<nav class="nav-tab-wrapper wp-clearfix apg-multisite-tabs" aria-label="' . esc_attr__( 'Secondary menu', 'apg-multisite-suite' ) . '">';
		foreach ( $this->get_tabs() as $tab => $name ) {
			printf(
				'<a class="%1$s" href="%2$s"%3$s>%4$s</a>',
				esc_attr( 'nav-tab' . ( $tab === $current ? ' nav-tab-active' : '' ) ),
				esc_url( self::get_page_url( $tab ) ),
				$tab === $current ? ' aria-current="page"' : '',
				esc_html( $name )
			);
		}
		echo '</nav>';
	}

	/**
	 * General tab: the modules and the uninstall behaviour.
	 */
	private function render_general_tab() {
		$options = APG_Multisite::get_options();

		APG_Multisite_Health::render_steps();
		$this->open_form( 'general', '' );
		?>
		<h2><?php esc_html_e( 'Modules', 'apg-multisite-suite' ); ?></h2>
		<p><?php esc_html_e( 'Switch on the features you need. Every module gets its own tab with its settings.', 'apg-multisite-suite' ); ?></p>
		<p>
			<button type="button" class="button apg-multisite-modules-all"><?php esc_html_e( 'Switch on every module', 'apg-multisite-suite' ); ?></button>
			<button type="button" class="button apg-multisite-modules-none"><?php esc_html_e( 'Switch off every module', 'apg-multisite-suite' ); ?></button>
		</p>
		<table class="form-table apg-multisite-table apg-multisite-modules" role="presentation">
			<?php foreach ( APG_Multisite::instance()->get_modules() as $id => $module ) : ?>
				<?php
				$available = $module->is_available();
				$enabled   = isset( $options['modules'][ $id ] ) && 'yes' === $options['modules'][ $id ];
				?>
				<tr>
					<th scope="row"><label for="<?php echo esc_attr( 'apg_multisite_module_' . $id ); ?>"><?php echo esc_html( $module->get_name() ); ?></label></th>
					<td>
						<input type="checkbox" id="<?php echo esc_attr( 'apg_multisite_module_' . $id ); ?>" name="<?php echo esc_attr( 'apg_multisite_settings[modules][' . $id . ']' ); ?>" value="yes" <?php checked( $enabled && $available ); ?> <?php disabled( ! $available ); ?> />
						<p class="description"><?php echo esc_html( $module->get_description() ); ?></p>
						<?php if ( ! $available ) : ?>
							<p class="description apg-multisite-unavailable"><?php echo esc_html( $module->get_unavailable_reason() ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
		<h2><?php esc_html_e( 'Uninstall', 'apg-multisite-suite' ); ?></h2>
		<table class="form-table apg-multisite-table" role="presentation">
			<tr>
				<th scope="row"><label for="apg_multisite_remove_data"><?php esc_html_e( 'Remove all data', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<input type="checkbox" id="apg_multisite_remove_data" name="apg_multisite_settings[remove_data]" value="yes" <?php checked( $options['remove_data'], 'yes' ); ?> />
					<?php
					$text = __( 'When the plugin is deleted, also delete the links between translations and between media items. Leave it off to keep them for a reinstallation. The content, the users and the files are never deleted.', 'apg-multisite-suite' );
					?>
					<p class="description"><?php echo esc_html( $text ); ?></p>
				</td>
			</tr>
		</table>
		<?php
		submit_button();
		echo '</form>';
		APG_Multisite_Health::render_checks();
		APG_Multisite_Config::render();
	}

	/**
	 * Outputs the relationship matrix of a module.
	 *
	 * @param APG_Multisite_Module $module Module.
	 */
	private function render_relationships( APG_Multisite_Module $module ) {
		$network = APG_Multisite_Network::instance();
		$sites   = array_values( $network->get_sites() );
		$count   = count( $sites );
		$id      = $module->get_id();
		?>
		<h2><?php esc_html_e( 'Site relationships', 'apg-multisite-suite' ); ?></h2>
		<p><?php echo esc_html( $module->get_relationships_help() ); ?></p>
		<p>
			<button type="button" class="button apg-multisite-matrix-all"><?php esc_html_e( 'Link every site', 'apg-multisite-suite' ); ?></button>
			<button type="button" class="button apg-multisite-matrix-none"><?php esc_html_e( 'Unlink every site', 'apg-multisite-suite' ); ?></button>
		</p>
		<?php
		/*
		 * One row per site with every other site as a toggle. A link always goes both ways, so
		 * each pair appears twice (in the row of each site) and assets/js/proceso.js keeps both
		 * copies in step; build_map() stores the union anyway, so a stale copy cannot break it.
		 */
		?>
		<table class="widefat striped apg-multisite-relationships">
			<thead>
				<tr>
					<th scope="col" class="apg-multisite-relationships__site"><?php esc_html_e( 'Site', 'apg-multisite-suite' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Linked with', 'apg-multisite-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php for ( $row = 0; $row < $count; $row++ ) : ?>
					<tr>
						<th scope="row" class="apg-multisite-relationships__site">
							<strong><?php echo esc_html( $sites[ $row ]->blogname ); ?></strong>
							<span class="apg-multisite-relationships__url"><?php echo esc_html( '#' . $sites[ $row ]->id . ' · ' . untrailingslashit( preg_replace( '#^https?://#', '', $sites[ $row ]->siteurl ) ) ); ?></span>
						</th>
						<td>
							<?php if ( $count < 2 ) : ?>
								<span class="description"><?php esc_html_e( 'There are no other sites in the network.', 'apg-multisite-suite' ); ?></span>
							<?php endif; ?>
							<?php for ( $col = 0; $col < $count; $col++ ) : ?>
								<?php
								if ( $row === $col ) {
									continue;
								}
								$title = sprintf(
									/* translators: 1: First site name, 2: Second site name. */
									__( 'Link sites \'%1$s\' and \'%2$s\'?', 'apg-multisite-suite' ),
									$sites[ $row ]->blogname,
									$sites[ $col ]->blogname
								);
								?>
								<label class="apg-multisite-pill" title="<?php echo esc_attr( $title ); ?>">
									<input type="checkbox" name="<?php echo esc_attr( 'apg_multisite_matrix[' . $sites[ $row ]->id . '][]' ); ?>" value="<?php echo esc_attr( $sites[ $col ]->id ); ?>" data-pair="<?php echo esc_attr( min( $sites[ $row ]->id, $sites[ $col ]->id ) . '-' . max( $sites[ $row ]->id, $sites[ $col ]->id ) ); ?>" <?php checked( $network->is_paired( $id, $sites[ $row ]->id, $sites[ $col ]->id ) ); ?> />
									<span><?php echo esc_html( $sites[ $col ]->blogname ); ?></span>
								</label>
							<?php endfor; ?>
						</td>
					</tr>
				<?php endfor; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Outputs the source and target selectors of a tool as two rows of a form table: the caller
	 * opens and closes <table class="form-table" role="presentation">.
	 *
	 * @param string $prefix       Field ID prefix: the fields are {prefix}_source and {prefix}_target.
	 * @param string $source_label Label of the source selector.
	 * @param string $target_label Label of the target selector.
	 * @param int[]  $site_ids     Sites to offer. Default: every site.
	 * @param array  $descriptions Explanation under each selector: 'source' and 'target', optional.
	 */
	public static function render_site_pair( $prefix, $source_label, $target_label, array $site_ids = array(), array $descriptions = array() ) {
		foreach ( array(
			'source' => $source_label,
			'target' => $target_label,
		) as $suffix => $label ) {
			$id          = $prefix . '_' . $suffix;
			$description = isset( $descriptions[ $suffix ] ) ? (string) $descriptions[ $suffix ] : '';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
			self::render_site_select( $id, $site_ids, null, 0, '' !== $description ? $id . '-description' : '' );
			if ( '' !== $description ) {
				echo '<p class="description" id="' . esc_attr( $id . '-description' ) . '">' . esc_html( $description ) . '</p>';
			}
			echo '</td></tr>';
		}
	}

	/**
	 * Outputs a list of replacements: one row per replacement, with a field for what is searched
	 * and another for what replaces it, and a button to add rows. The pairs travel in a hidden
	 * field, as a JSON list, so nothing written in them can be taken for a separator.
	 *
	 * @param string $id          ID of the hidden field sent with the form.
	 * @param string $label       Label.
	 * @param string $description Description.
	 */
	public static function render_pairs_field( $id, $label, $description ) {
		?>
		<div class="apg-multisite-pairs" data-field="<?php echo esc_attr( $id ); ?>">
			<p><strong><?php echo esc_html( $label ); ?></strong></p>
			<input type="hidden" id="<?php echo esc_attr( $id ); ?>" value="" />
			<table class="apg-multisite-pairs__rows" role="presentation">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Search', 'apg-multisite-suite' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Replace with', 'apg-multisite-suite' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'apg-multisite-suite' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<tr class="apg-multisite-pair">
						<td><input type="text" class="code apg-multisite-pair__search" aria-label="<?php esc_attr_e( 'Search', 'apg-multisite-suite' ); ?>" /></td>
						<td><input type="text" class="code apg-multisite-pair__replace" aria-label="<?php esc_attr_e( 'Replace with', 'apg-multisite-suite' ); ?>" /></td>
						<td><button type="button" class="button apg-multisite-pair__remove" aria-label="<?php esc_attr_e( 'Remove this replacement', 'apg-multisite-suite' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></td>
					</tr>
				</tbody>
			</table>
			<p><button type="button" class="button apg-multisite-pair__add"><?php esc_html_e( 'Add another replacement', 'apg-multisite-suite' ); ?></button></p>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		</div>
		<?php
	}

	/**
	 * Reads a list of replacements sent by render_pairs_field() (or written by hand as
	 * "search => replacement" lines, as saved settings had them) and returns it as a JSON list.
	 * The texts are not filtered: they are only searched and written in the database.
	 *
	 * @param mixed $raw Value sent, unslashed.
	 * @return string JSON list of [ search, replacement ], '' when there is none.
	 */
	public static function read_pairs( $raw ) {
		$raw   = is_scalar( $raw ) ? (string) $raw : '';
		$list  = json_decode( $raw, true );
		$pairs = array();
		if ( is_array( $list ) ) {
			foreach ( $list as $pair ) {
				if ( is_array( $pair ) && isset( $pair[0] ) && is_scalar( $pair[0] ) ) {
					$pairs[] = array( (string) $pair[0], isset( $pair[1] ) && is_scalar( $pair[1] ) ? (string) $pair[1] : '' );
				}
			}
		} else {
			foreach ( preg_split( '/\R/', $raw ) as $line ) {
				if ( false !== strpos( $line, '=>' ) ) {
					$pairs[] = array_map( 'trim', explode( '=>', $line, 2 ) );
				}
			}
		}

		$clean = array();
		foreach ( array_slice( $pairs, 0, 50 ) as $pair ) {
			// Valid UTF-8, without null bytes; spaces at the ends are kept, they may be meant.
			$search  = str_replace( "\0", '', wp_check_invalid_utf8( $pair[0] ) );
			$replace = str_replace( "\0", '', wp_check_invalid_utf8( $pair[1] ) );
			if ( '' !== $search && $search !== $replace ) {
				$clean[] = array( $search, $replace );
			}
		}

		return $clean ? (string) wp_json_encode( $clean ) : '';
	}

	/**
	 * Outputs a site selector.
	 *
	 * @param string      $id          Element ID and name.
	 * @param int[]       $site_ids    Sites to offer. Default: every site.
	 * @param string|null $empty_label Label of the empty option, '' for none, null for
	 *                                 "— Select —".
	 * @param int         $selected    Site chosen when the page loads, 0 for none.
	 * @param string      $describedby ID of the explanation of the field, '' for none.
	 */
	public static function render_site_select( $id, array $site_ids = array(), $empty_label = null, $selected = 0, $describedby = '' ) {
		$network     = APG_Multisite_Network::instance();
		$site_ids    = $site_ids ? $site_ids : $network->get_site_ids();
		$empty_label = null === $empty_label ? self::select_label() : (string) $empty_label;

		printf(
			'<select id="%1$s" name="%1$s" class="apg-multisite-select"%2$s>',
			esc_attr( $id ),
			'' !== $describedby ? ' aria-describedby="' . esc_attr( $describedby ) . '"' : ''
		);
		if ( '' !== $empty_label ) {
			printf( '<option value="">%s</option>', esc_html( $empty_label ) );
		}
		foreach ( $site_ids as $site_id ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $site_id, selected( (int) $selected, (int) $site_id, false ), esc_html( $network->get_site_label( $site_id ) ) );
		}
		echo '</select>';
	}

	/**
	 * Label of the empty option of every selector: "— Select —".
	 *
	 * @return string
	 */
	public static function select_label() {
		return __( '&mdash; Select &mdash;', 'apg-multisite-suite' );
	}

	/**
	 * Saves the settings of the submitted tab and section, then redirects back and exits.
	 */
	public function save() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		check_admin_referer( self::SAVE_ACTION );

		$tab     = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		$section = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : '';
		$sub     = isset( $_POST['sub'] ) ? sanitize_key( wp_unslash( $_POST['sub'] ) ) : '';
		$input   = isset( $_POST['apg_multisite_settings'] ) && is_array( $_POST['apg_multisite_settings'] )
			? map_deep( wp_unslash( $_POST['apg_multisite_settings'] ), 'sanitize_textarea_field' )
			: array();
		$notice  = 'saved';

		// A tab that is not available saves nothing: falling back to another one would switch every
		// checkbox of that tab off, because none of them was submitted.
		if ( ! array_key_exists( $tab, $this->get_tabs() ) ) {
			wp_safe_redirect( self::get_page_url() );
			exit;
		}

		if ( 'general' === $tab ) {
			$options = APG_Multisite::get_options();
			foreach ( APG_Multisite::instance()->get_modules() as $id => $module ) {
				$options['modules'][ $id ] = ( $module->is_available() && isset( $input['modules'][ $id ] ) && 'yes' === $input['modules'][ $id ] ) ? 'yes' : 'no';
			}
			$options['remove_data'] = ( isset( $input['remove_data'] ) && 'yes' === $input['remove_data'] ) ? 'yes' : 'no';
			APG_Multisite::update_options( $options );

			$section = '';
		} else {
			$module = APG_Multisite::instance()->get_module( $tab );

			if ( ! $module || ! array_key_exists( $section, $this->get_sections( $module ) ) ) {
				wp_safe_redirect( self::get_page_url( $tab ) );
				exit;
			}

			if ( 'relationships' === $section ) {
				$submitted = array();
				if ( isset( $_POST['apg_multisite_matrix'] ) && is_array( $_POST['apg_multisite_matrix'] ) ) {
					foreach ( wp_unslash( $_POST['apg_multisite_matrix'] ) as $site_id => $linked ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every key and value is cast to int right here.
						$submitted[ absint( $site_id ) ] = array_map( 'absint', (array) $linked );
					}
				}
				$network = APG_Multisite_Network::instance();
				$network->save_map( $module->get_id(), $network->build_map( $submitted ) );
			} else {
				$result = $module->sanitize_section( $section, $input, $module->get_options() );
				if ( is_string( $result ) ) {
					// The section handled the request itself and returns the notice to show.
					$notice = $result;
				} elseif ( is_array( $result ) ) {
					APG_Multisite::update_module_options( $module->get_id(), $result );
				}
			}
		}

		self::redirect_with_notice( $notice, $tab, $section, $sub );
	}

	/**
	 * Keeps a notice for the next load of the settings page of the current user, then redirects
	 * there and exits.
	 *
	 * @param string $notice  Notice slug (see the apg_multisite_settings_notices filter).
	 * @param string $tab     Tab slug.
	 * @param string $section Section slug.
	 * @param string $sub     Subsection slug.
	 */
	public static function redirect_with_notice( $notice, $tab = 'general', $section = '', $sub = '' ) {
		set_site_transient( self::NOTICE_TRANSIENT . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect( self::get_page_url( $tab, $section, $sub ) );
		exit;
	}

	/**
	 * Sends the JSON error of an expired nonce and exits.
	 */
	public static function send_nonce_error() {
		wp_send_json_error(
			array(
				'code'    => 'invalid_nonce',
				'message' => __( 'The link you followed has expired. Please reload the page and try again.', 'apg-multisite-suite' ),
			),
			403
		);
	}

	/**
	 * Common checks of the AJAX tools: capability, nonce and license. Sends the JSON error and
	 * exits when one fails.
	 *
	 * @param string $nonce_action Nonce action.
	 * @param string $capability   Capability required. Default manage_network_options.
	 * @param bool   $license      Whether a working license is required. Tools that take a site
	 *                             out of the plugin work without one.
	 */
	public static function check_ajax_request( $nonce_action, $capability = 'manage_network_options', $license = true ) {
		if ( ! current_user_can( $capability ) ) {
			wp_send_json_error(
				array(
					'code'    => 'forbidden',
					'message' => __( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ),
				),
				403
			);
		}

		if ( false === check_ajax_referer( $nonce_action, 'nonce', false ) ) {
			self::send_nonce_error();
		}

		unset( $license );
	}

	/**
	 * Outputs the button that starts a batch process in the progress dialog (assets/js/proceso.js).
	 *
	 * @param string $label   Button label.
	 * @param string $action  AJAX action; also the nonce action.
	 * @param string $title   Dialog heading.
	 * @param array  $fields  IDs of the form fields whose values are sent with every request.
	 * @param string $confirm Confirmation asked before starting, '' for none.
	 * @param array  $server  AJAX actions, with the nonce of $action: 'preflight' shows a plan
	 *                        before starting, 'cancel' stops the job on the server and
	 *                        'pause' pauses and resumes it there. 'auto' => true starts it as
	 *                        soon as the page loads, without asking: for a process the user
	 *                        already confirmed on another screen. 'secondary' => true gives
	 *                        it the look of a secondary button, for the actions of a list.
	 *                        'delete' => true makes it a secondary button in red, for the
	 *                        processes that delete or undo (apg-multisite-delete).
	 */
	public static function render_process_button( $label, $action, $title, array $fields, $confirm = '', array $server = array() ) {
		$class = empty( $server['secondary'] ) && empty( $server['delete'] ) ? 'button button-primary' : 'button';
		if ( ! empty( $server['delete'] ) ) {
			$class .= ' apg-multisite-delete';
		}
		printf(
			'<button type="button" class="%11$s apg-multisite-proceso" data-action="%1$s" data-nonce="%2$s" data-title="%3$s" data-fields="%4$s" data-confirm="%5$s" data-preflight="%6$s" data-cancel="%7$s" data-pause="%8$s" data-auto="%10$s">%9$s</button>',
			esc_attr( $action ),
			esc_attr( wp_create_nonce( $action ) ),
			esc_attr( $title ),
			esc_attr( implode( ',', $fields ) ),
			esc_attr( $confirm ),
			esc_attr( isset( $server['preflight'] ) ? $server['preflight'] : '' ),
			esc_attr( isset( $server['cancel'] ) ? $server['cancel'] : '' ),
			esc_attr( isset( $server['pause'] ) ? $server['pause'] : '' ),
			esc_html( $label ),
			empty( $server['auto'] ) ? '' : '1',
			esc_attr( $class )
		);
	}
}
