<?php
/**
 * Content module: administration screens.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Translations box of the editor, the languages column and the bulk actions of the content
 * lists, and the translations of the terms.
 */
final class APG_Multisite_Content_Admin {

	/**
	 * HTML a flag and its language name may carry when printed.
	 */
	const FLAG_HTML = array(
		'img'    => array(
			'class'  => true,
			'src'    => true,
			'alt'    => true,
			'title'  => true,
			'width'  => true,
			'height' => true,
		),
		'span'   => array( 'class' => true ),
		'strong' => array(),
		'p'      => array( 'class' => true ),
	);

	/**
	 * AJAX action and nonce action of the Translations box.
	 */
	const AJAX_ACTION = 'apg_multisite_content';

	/**
	 * AJAX action of the search of existing content on another site.
	 */
	const SEARCH_ACTION = 'apg_multisite_search';

	/**
	 * AJAX action, and nonce action, of the term search; also the nonce action of linking and
	 * unlinking terms (with the term ID appended).
	 */
	const TERM_ACTION = 'apg_multisite_term';

	/**
	 * Script and style handle.
	 */
	const HANDLE = 'apg_multisite_contenido';

	/**
	 * Site transient prefix of the notice shown after an action, completed with the user ID.
	 */
	const NOTICE_TRANSIENT = 'apg_multisite_content_notice_';


	/**
	 * Returns the singleton.
	 *
	 * @return APG_Multisite_Content_Admin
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
	 * Registers the request handlers: they work while the module is on, and check everything.
	 */
	public function register() {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_action' ) );
		add_action( 'wp_ajax_' . self::SEARCH_ACTION, array( $this, 'ajax_search' ) );
		add_action( 'admin_post_apg_multisite_duplicate', array( $this, 'duplicate_from_list' ) );
		add_action( 'admin_post_apg_multisite_duplicate_term', array( $this, 'duplicate_term' ) );
		add_action( 'wp_ajax_' . self::TERM_ACTION, array( $this, 'ajax_search_terms' ) );
		add_action( 'admin_post_apg_multisite_link_term', array( $this, 'link_term' ) );
		add_action( 'admin_post_apg_multisite_unlink_term', array( $this, 'unlink_term' ) );
	}

	/**
	 * Registers the hooks of the administration screens.
	 *
	 * @param bool $licensed Whether the license is operational.
	 */
	public function boot( $licensed ) {

		if ( ! is_admin() ) {
			return;
		}

		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'display_notice' ) );
		add_action( 'admin_init', array( $this, 'register_list_hooks' ) );
		add_filter( 'allowed_redirect_hosts', array( $this, 'allow_network_hosts' ) );
	}

	/**
	 * Lets wp_safe_redirect() open the editor of a duplicate on another site of the network,
	 * whatever its domain.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public function allow_network_hosts( $hosts ) {
		foreach ( APG_Multisite_Network::instance()->get_sites() as $site ) {
			$hosts[] = $site->domain;
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Whether a request handler may run: module on.
	 *
	 * @return bool
	 */
	private function module_enabled() {
		return APG_Multisite::is_module_enabled( 'content' );
	}

	/**
	 * Registers the columns, bulk actions and term fields of the enabled content types.
	 */
	public function register_list_hooks() {
		$taxonomies = array();

		foreach ( APG_Multisite_Content_Module::get_post_types() as $post_type ) {
			add_filter( 'manage_' . $post_type . '_posts_columns', array( $this, 'add_column' ) );
			add_action( 'manage_' . $post_type . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );


			foreach ( get_object_taxonomies( $post_type ) as $taxonomy ) {
				if ( APG_Multisite_Cloner::is_linkable_taxonomy( $taxonomy ) ) {
					$taxonomies[ $taxonomy ] = true;
				}
			}
		}

		foreach ( array_keys( $taxonomies ) as $taxonomy ) {
			add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_term_fields' ), 10, 2 );
		}
	}

	/**
	 * Sites of the language group of the current site, the current one excluded.
	 *
	 * @return int[]
	 */
	public function get_other_language_sites() {
		return array_values( array_diff( APG_Multisite_Content_Module::get_language_sites( get_current_blog_id() ), array( get_current_blog_id() ) ) );
	}

	/**
	 * Outputs a flag.
	 *
	 * @param int $site_id Site ID.
	 * @return string
	 */
	public function flag( $site_id ) {
		$language = APG_Multisite_Languages::get( $site_id );

		if ( '' === $language['flag_url'] ) {
			return '<span class="apg-multisite-lang-code">' . esc_html( strtoupper( substr( $language['hreflang'], 0, 2 ) ) ) . '</span>';
		}

		return sprintf(
			'<img class="apg-multisite-flag" src="%1$s" alt="%2$s" title="%2$s" width="20" height="15" />',
			esc_url( $language['flag_url'] ),
			esc_attr( $language['name'] )
		);
	}

	/**
	 * Admin URL of the editor of a post on another site.
	 *
	 * @param int $site_id Site ID.
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function edit_url( $site_id, $post_id ) {
		return get_admin_url( (int) $site_id, 'post.php?post=' . (int) $post_id . '&action=edit' );
	}

	/**
	 * Admin URL of the editor of a term on a site.
	 *
	 * @param int    $site_id  Site ID.
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	private function term_edit_url( $site_id, $term_id, $taxonomy ) {
		return get_admin_url( (int) $site_id, 'term.php?taxonomy=' . rawurlencode( $taxonomy ) . '&tag_ID=' . (int) $term_id );
	}

	/**
	 * Whether the current user has a capability over an object of another site.
	 *
	 * @param int    $site_id    Site ID.
	 * @param string $capability edit_post|edit_term.
	 * @param int    $object_id  Object ID.
	 * @return bool
	 */
	public function user_can_on( $site_id, $capability, $object_id ) {
		switch_to_blog( (int) $site_id );
		$can = current_user_can( $capability, (int) $object_id );
		restore_current_blog();

		return $can;
	}

	/**
	 * Adds the Translations box to the editor of the enabled content types.
	 *
	 * @param string $post_type Post type of the editor.
	 */
	public function add_meta_box( $post_type ) {
		if ( ! in_array( $post_type, APG_Multisite_Content_Module::get_post_types(), true ) ) {
			return;
		}

		add_meta_box( 'apg-multisite-translations', __( 'Translations', 'apg-multisite-suite' ), array( $this, 'render_meta_box' ), $post_type, 'side', 'high' );
	}

	/**
	 * Outputs the Translations box.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	public function render_meta_box( $post ) {
		printf(
			'<div class="apg-multisite-box" data-post="%1$d" data-nonce="%2$s">',
			(int) $post->ID,
			esc_attr( wp_create_nonce( self::AJAX_ACTION ) )
		);
		$this->render_meta_box_content( $post );
		echo '</div>';
	}

	/**
	 * Outputs the content of the Translations box, also returned by the AJAX actions.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	private function render_meta_box_content( WP_Post $post ) {
		if ( 'auto-draft' === $post->post_status ) {
			$save = __( 'Save the content to translate it.', 'apg-multisite-suite' );
			echo '<p>' . esc_html( $save ) . '</p>';
			return;
		}

		$current = get_current_blog_id();
		$sites   = $this->get_other_language_sites();

		echo wp_kses( '<p class="apg-multisite-current">' . $this->flag( $current ) . ' ' . esc_html( APG_Multisite_Languages::get( $current )['name'] ) . '</p>', self::FLAG_HTML );

		// This post is a translation and its original changed after it was translated.
		$origin = APG_Multisite_Translations::outdated( $current, $post->ID );
		if ( $origin ) {
			printf(
				'<div class="apg-multisite-outdated notice notice-warning inline" data-site="%1$d"><p>%2$s <a href="%3$s">%4$s</a></p><button type="button" class="button button-small apg-multisite-op" data-op="synced_self">%5$s</button></div>',
				(int) $origin['blog'],
				esc_html(
					sprintf(
						/* translators: 1: language name, 2: date. */
						__( 'The %1$s original changed on %2$s, after this translation. The notice goes away when you update this translation.', 'apg-multisite-suite' ),
						APG_Multisite_Languages::get( $origin['blog'] )['name'],
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $origin['modified'] . ' UTC' ) )
					)
				),
				esc_url( $this->edit_url( $origin['blog'], $origin['id'] ) ),
				esc_html__( 'See the original', 'apg-multisite-suite' ),
				esc_html__( 'No changes needed', 'apg-multisite-suite' )
			);
		}

		if ( empty( $sites ) ) {
			$text = esc_html__( 'This site has no linked languages yet. Link sites in the Content tab of the network settings.', 'apg-multisite-suite' );
			// Only those who can change the network settings get the link to them.
			if ( current_user_can( 'manage_network_options' ) ) {
				$text = sprintf(
					/* translators: %s: link to the Content tab of the network settings. */
					esc_html__( 'This site has no linked languages yet. Link sites in the %s of the network settings.', 'apg-multisite-suite' ),
					'<a href="' . esc_url( APG_Multisite_Settings::get_page_url( 'content', 'relationships' ) ) . '">' . esc_html__( 'Content tab', 'apg-multisite-suite' ) . '</a>'
				);
			}
			echo '<p>' . wp_kses( $text, array( 'a' => array( 'href' => array() ) ) ) . '</p>';
		} else {
			echo '<ul class="apg-multisite-translation-list">';
			foreach ( $sites as $site_id ) {
				$this->render_translation_row( $post, $site_id );
			}
			echo '</ul>';
			if ( count( $this->missing_sites( $post ) ) > 1 ) {
				printf(
					'<p><button type="button" class="button apg-multisite-op" data-op="duplicate_all">%s</button></p>',
					esc_html__( 'Duplicate to every language', 'apg-multisite-suite' )
				);
				if ( APG_Multisite_MT::is_enabled() ) {
					printf(
						'<p><button type="button" class="button button-primary apg-multisite-op" data-op="mt_translate_all">%s</button></p>',
						esc_html__( 'Duplicate and translate into every language', 'apg-multisite-suite' )
					);
				}
			}
		}

	}

	/**
	 * Outputs the row of a language in the Translations box.
	 *
	 * @param WP_Post $post    Post being edited.
	 * @param int     $site_id Site of the language.
	 */
	private function render_translation_row( WP_Post $post, $site_id ) {
		$language    = APG_Multisite_Languages::get( $site_id );
		$translation = APG_Multisite_Translations::get_translation( get_current_blog_id(), 'post', $post->ID, $site_id );

		echo '<li class="apg-multisite-translation" data-site="' . esc_attr( (string) $site_id ) . '">';
		echo wp_kses( $this->flag( $site_id ) . ' <strong>' . esc_html( $language['name'] ) . '</strong>', self::FLAG_HTML );

		if ( $translation ) {
			switch_to_blog( $site_id );
			$target = get_post( $translation );
			$status = $target ? get_post_status_object( $target->post_status ) : null;
			$view   = $target && is_post_publicly_viewable( $target ) ? get_permalink( $target ) : '';
			// The buttons that change the translation only for whoever can edit it there.
			$can    = $target && current_user_can( 'edit_post', $target->ID );
			restore_current_blog();

			if ( $target ) {
				printf(
					'<br /><a href="%1$s">%2$s</a> <span class="apg-multisite-status">(%3$s)</span>',
					esc_url( $this->edit_url( $site_id, $translation ) ),
					esc_html( '' !== $target->post_title ? $target->post_title : __( '(no title)', 'apg-multisite-suite' ) ),
					esc_html( $status ? $status->label : $target->post_status )
				);
				if ( $view ) {
					printf(
						' <a href="%1$s" target="_blank" rel="noopener">%2$s<span class="screen-reader-text"> %3$s</span></a>',
						esc_url( $view ),
						esc_html__( 'View', 'apg-multisite-suite' ),
						/* translators: Accessibility text. */
						esc_html__( '(opens in a new tab)', 'apg-multisite-suite' )
					);
				}
				if ( $can ) {
					printf(
						' <button type="button" class="button button-small apg-multisite-op apg-multisite-unlink" data-op="unlink">%s</button>',
						esc_html__( 'Unlink', 'apg-multisite-suite' )
					);
				}
				if ( APG_Multisite_Translate_Site::needs_copy( get_current_blog_id(), $post->ID, $site_id ) && APG_Multisite_Network::user_can_create( $post->post_type, $site_id ) && $this->can_duplicate( $post->ID ) ) {
					printf(
						'<br /><span class="apg-multisite-needs-update">%1$s</span> <button type="button" class="button button-small apg-multisite-op" data-op="duplicate">%2$s</button>',
						esc_html__( 'The copy was left unfinished.', 'apg-multisite-suite' ),
						esc_html__( 'Make it again', 'apg-multisite-suite' )
					);
				}
				$origin = APG_Multisite_Translations::outdated( $site_id, $translation );
				if ( $origin && get_current_blog_id() === (int) $origin['blog'] ) {
					echo '<br /><span class="apg-multisite-needs-update">' . esc_html__( 'Needs an update: this post changed after it was translated.', 'apg-multisite-suite' ) . '</span>';
					if ( $can ) {
						printf( ' <button type="button" class="button button-small apg-multisite-op" data-op="synced">%s</button>', esc_html__( 'No changes needed', 'apg-multisite-suite' ) );
					}
				}
				if ( $can && $this->machine_translates( $site_id ) && ! $this->render_machine_job( $post, $site_id ) ) {
					printf(
						'<br /><button type="button" class="button button-small apg-multisite-op" data-op="mt_update">%s</button>',
						esc_html__( 'Translate again by machine', 'apg-multisite-suite' )
					);
				}
			}
		} elseif ( APG_Multisite_Network::user_can_create( $post->post_type, $site_id ) ) {
			echo '<br /><span class="apg-multisite-missing">' . esc_html__( 'Not translated', 'apg-multisite-suite' ) . '</span><br />';
			if ( $this->can_duplicate( $post->ID ) ) {
				printf(
					'<button type="button" class="button button-small apg-multisite-op" data-op="duplicate">%s</button>',
					esc_html__( 'Duplicate to translate', 'apg-multisite-suite' )
				);
				if ( $this->machine_translates( $site_id ) && ! $this->render_machine_job( $post, $site_id ) ) {
					printf(
						' <button type="button" class="button button-small button-primary apg-multisite-op" data-op="mt_translate">%s</button>',
						esc_html__( 'Duplicate and translate', 'apg-multisite-suite' )
					);
				}
			}
			printf(
				'<span class="apg-multisite-link"><select class="apg-multisite-select apg-multisite-target" data-ajax-action="%1$s" data-nonce="%2$s" data-site="%3$d" data-params="%4$s" data-placeholder="%5$s" aria-label="%5$s"></select> <button type="button" class="button button-small apg-multisite-op" data-op="link">%6$s</button></span>',
				esc_attr( self::SEARCH_ACTION ),
				esc_attr( wp_create_nonce( self::AJAX_ACTION ) ),
				(int) $site_id,
				esc_attr( (string) wp_json_encode( array( 'post_type' => $post->post_type ) ) ),
				esc_attr__( 'Search existing content…', 'apg-multisite-suite' ),
				esc_html__( 'Link', 'apg-multisite-suite' )
			);
		} else {
			echo '<br /><span class="apg-multisite-missing">' . esc_html__( 'Not translated', 'apg-multisite-suite' ) . '</span>';
		}

		echo '</li>';
	}

	/**
	 * Loads the scripts and styles of the editor, the content lists and the term editor.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php', 'edit.php', 'term.php' ), true ) ) {
			return;
		}

		apg_multisite_registra_estilos_comunes();
		wp_enqueue_style( self::HANDLE, APG_MULTISITE_URL . 'assets/css/contenido.css', array( 'apg_multisite_comun' ), apg_multisite_version_de( 'assets/css/contenido.css' ) );

		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php', 'term.php' ), true ) ) {
			return;
		}

		APG_Multisite_Settings::enqueue_selectwoo();
		// proceso.js asks the questions of the links that confirm first (unlink a term).
		APG_Multisite_Settings::enqueue_process_script( false );
		wp_enqueue_script( self::HANDLE, APG_MULTISITE_URL . 'assets/js/contenido.js', array( 'jquery', 'apg-multisite-selectores', APG_Multisite_Settings::PROCESS_HANDLE ), apg_multisite_version_de( 'assets/js/contenido.js' ), true );
		wp_localize_script(
			self::HANDLE,
			'apg_multisite_contenido',
			array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'action'           => self::AJAX_ACTION,
				'search'           => self::SEARCH_ACTION,
				'working'          => __( 'Working…', 'apg-multisite-suite' ),
				'edit'             => __( 'Edit it in a new tab', 'apg-multisite-suite' ),
				'error'            => __( 'The action has failed. Reload the page and try again.', 'apg-multisite-suite' ),
				'choose'           => __( 'Search and choose the content to link first.', 'apg-multisite-suite' ),
				'confirmUnlink'    => __( 'Unlink this translation? Neither of the two is deleted.', 'apg-multisite-suite' ),
				'chooseTerm'       => __( 'Search and choose the term to link first.', 'apg-multisite-suite' ),
				'unsaved'          => __( 'The duplicate is made from the saved content. Save your changes first if you want them in it. Duplicate anyway?', 'apg-multisite-suite' ),
				'confirmMachine'   => __( 'That translation gets the content of this post, as saved now, translated again by machine, over what it has, also if someone edited it by hand. Its address and its status do not change, and what it had is kept in its revisions. Go on?', 'apg-multisite-suite' ),
			)
		);
	}

	/**
	 * Sends a JSON error and exits.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private function json_error( $message, $status = 400 ) {
		wp_send_json_error( array( 'message' => $message ), $status );
	}

	/**
	 * Answers an action of the Translations box with the box as it is now, and exits.
	 *
	 * @param int    $post_id  Post being edited.
	 * @param string $message  Message.
	 * @param string $edit_url Editor of the content made, '' for none.
	 */
	private function send_box( $post_id, $message, $edit_url = '' ) {
		ob_start();
		$this->render_meta_box_content( get_post( $post_id ) );
		$html = (string) ob_get_clean();

		wp_send_json_success(
			array(
				'html'    => $html,
				'message' => $message,
				'editUrl' => $edit_url,
			)
		);
	}

	/**
	 * Handles the buttons of the Translations box: duplicate, link, unlink and copy.
	 */
	public function ajax_action() {
		if ( false === check_ajax_referer( self::AJAX_ACTION, 'nonce', false ) ) {
			$this->json_error( __( 'The link you followed has expired. Please reload the page and try again.', 'apg-multisite-suite' ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$site_id = isset( $_POST['site'] ) ? absint( wp_unslash( $_POST['site'] ) ) : 0;
		$op      = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$post    = get_post( $post_id );
		$current = get_current_blog_id();

		if ( ! $this->module_enabled() || ! $post || ! current_user_can( 'edit_post', $post_id ) || ! in_array( $post->post_type, APG_Multisite_Content_Module::get_post_types(), true ) ) {
			$this->json_error( __( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		if ( 'duplicate_all' === $op ) {
			$this->duplicate_all( $post );
		}

		if ( 'refresh' === $op ) {
			$this->send_box( $post_id, '' );
		}

		if ( 'mt_translate_all' === $op ) {
			$this->machine_translate_all( $post );
		}

		$ops = array( 'duplicate', 'link', 'unlink', 'synced', 'synced_self', 'mt_translate', 'mt_update' );
		if ( ! in_array( $op, $ops, true ) ) {
			$this->json_error( __( 'That action is not available in this version of APG Multisite Suite.', 'apg-multisite-suite' ) );
		}
		if ( ! $site_id || $site_id === $current || ! APG_Multisite_Network::instance()->site_exists( $site_id ) ) {
			$this->json_error( __( 'The target site is not valid.', 'apg-multisite-suite' ) );
		}

		// Copying to any site and overwriting a translation are Pro; the rest works without license.

		// Translations live only between linked sites; copies may go anywhere the user can write.
		$is_copy = false;
		if ( ! $is_copy && ! in_array( $site_id, $this->get_other_language_sites(), true ) ) {
			$this->json_error( __( 'The target site is not linked with this one.', 'apg-multisite-suite' ) );
		}

		$message  = '';
		$edit_url = '';

		switch ( $op ) {
			case 'duplicate':
				if ( ! APG_Multisite_Network::user_can_create( $post->post_type, $site_id ) ) {
					$this->json_error( __( 'Sorry, you are not allowed to create content on that site.', 'apg-multisite-suite' ), 403 );
				}
				if ( ! APG_Multisite_Translate_Site::needs_copy( $current, $post_id, $site_id ) ) {
					$this->json_error( __( 'This content is already translated on that site.', 'apg-multisite-suite' ) );
				}
				$new_id = $this->translate_post( $post_id, $site_id );
				if ( is_wp_error( $new_id ) ) {
					$this->json_error( $new_id->get_error_message() );
				}
				$edit_url = $this->edit_url( $site_id, $new_id );
				$message  = __( 'The translation has been created.', 'apg-multisite-suite' );
				break;


			case 'link':
				$target_id = isset( $_POST['target'] ) ? absint( wp_unslash( $_POST['target'] ) ) : 0;
				switch_to_blog( $site_id );
				$target  = $target_id ? get_post( $target_id ) : null;
				$allowed = $target && $target->post_type === $post->post_type && current_user_can( 'edit_post', $target_id );
				restore_current_blog();
				if ( ! $allowed ) {
					$this->json_error( __( 'Choose existing content of the same type that you can edit.', 'apg-multisite-suite' ) );
				}

				/*
				 * Linking merges both groups: every member of the target group moves, and where both
				 * groups have a member on the same site one of them leaves. The user must be able to
				 * edit every member of both groups, not only the two posts on screen.
				 */
				$members = array();
				foreach ( array( APG_Multisite_Translations::get_translations( $current, 'post', $post_id ), APG_Multisite_Translations::get_translations( $site_id, 'post', $target_id ) ) as $group ) {
					foreach ( $group as $member_site => $member ) {
						$members[] = array( (int) $member_site, $member );
					}
				}
				foreach ( $members as $pair ) {
					list( $member_site, $member ) = $pair;
					if ( ! $this->user_can_on( $member_site, 'edit_post', $member->object_id ) ) {
						$this->json_error( __( 'Linking this content would change translations that you cannot edit.', 'apg-multisite-suite' ), 403 );
					}
				}
				APG_Multisite_Translations::link( $current, 'post', $post_id, $site_id, $target_id, $post->post_type );
				APG_Multisite_Translations::mark_synced( $site_id, 'post', $target_id, $current, $post_id );
				$this->store_urls( $post_id, $site_id, $target_id );
				$message = __( 'The translation has been linked.', 'apg-multisite-suite' );
				break;


			case 'synced':
				// The translation on that site is up to date with this post.
				$translation = APG_Multisite_Translations::get_translation( $current, 'post', $post_id, $site_id );
				if ( ! $translation || ! $this->user_can_on( $site_id, 'edit_post', $translation ) ) {
					$this->json_error( __( 'Sorry, you are not allowed to edit that translation.', 'apg-multisite-suite' ), 403 );
				}
				APG_Multisite_Translations::mark_synced( $site_id, 'post', (int) $translation, $current, $post_id );
				$message = __( 'Done: the translation no longer shows the notice.', 'apg-multisite-suite' );
				break;

			case 'synced_self':
				// This post, a translation, is up to date with its original on that site.
				$origin = APG_Multisite_Translations::outdated( $current, $post_id );
				if ( $origin && (int) $origin['blog'] === $site_id ) {
					APG_Multisite_Translations::mark_synced( $current, 'post', $post_id, $site_id, $origin['id'] );
				}
				$message = __( 'Done: the translation no longer shows the notice.', 'apg-multisite-suite' );
				break;

			case 'mt_translate':
			case 'mt_update':
				if ( ! $this->machine_translates( $site_id ) ) {
					$this->json_error( __( 'No provider is set up to translate into this language.', 'apg-multisite-suite' ) );
				}
				$translation = APG_Multisite_Translations::get_translation( $current, 'post', $post_id, $site_id );
				if ( 'mt_translate' === $op && ! APG_Multisite_Network::user_can_create( $post->post_type, $site_id ) ) {
					$this->json_error( __( 'Sorry, you are not allowed to create content on that site.', 'apg-multisite-suite' ), 403 );
				}
				if ( 'mt_translate' === $op && ! APG_Multisite_Translate_Site::needs_copy( $current, $post_id, $site_id ) ) {
					$this->json_error( __( 'This content is already translated on that site.', 'apg-multisite-suite' ) );
				}
				if ( 'mt_translate' === $op && ! $this->can_duplicate( $post_id ) ) {
					$this->json_error( __( 'This type of product cannot be duplicated as a translation.', 'apg-multisite-suite' ) );
				}
				if ( 'mt_update' === $op && ( ! $translation || ! $this->user_can_on( $site_id, 'edit_post', $translation ) ) ) {
					$this->json_error( __( 'Sorry, you are not allowed to edit that translation.', 'apg-multisite-suite' ), 403 );
				}
				APG_Multisite_MT_Queue::add( 'post', $current, $post_id, $site_id, (int) $translation, 'mt_update' === $op ? 'force' : 'new' );
				APG_Multisite_MT_Queue::kick();
				$message = __( 'The translation is in the queue: it is done in the background, and this box shows when it is ready.', 'apg-multisite-suite' );
				break;

			case 'unlink':
				$translation = APG_Multisite_Translations::get_translation( $current, 'post', $post_id, $site_id );
				if ( $translation ) {
					if ( ! $this->user_can_on( $site_id, 'edit_post', $translation ) ) {
						$this->json_error( __( 'Sorry, you are not allowed to unlink that translation.', 'apg-multisite-suite' ), 403 );
					}
					APG_Multisite_Translations::unlink( $site_id, 'post', $translation );
				}
				$message = __( 'The translation has been unlinked.', 'apg-multisite-suite' );
				break;
		}

		$this->send_box( $post_id, $message, $edit_url );
	}

	/**
	 * Whether machine translation can translate into a site.
	 *
	 * @param int $site_id Site.
	 * @return bool
	 */
	private function machine_translates( $site_id ) {
		return APG_Multisite_MT::is_enabled() && null !== APG_Multisite_MT::for_site( (int) $site_id );
	}

	/**
	 * Outputs the state of the machine translation of a post into a site, if one is waiting or
	 * failed.
	 *
	 * @param WP_Post $post    Post.
	 * @param int     $site_id Site.
	 * @return bool Whether one is waiting (its buttons are not shown meanwhile).
	 */
	private function render_machine_job( WP_Post $post, $site_id ) {
		$jobs = APG_Multisite_MT_Queue::open_jobs( 'post', get_current_blog_id(), array( $post->ID ) );
		$job  = isset( $jobs[ $post->ID ][ $site_id ] ) ? $jobs[ $post->ID ][ $site_id ] : null;
		if ( ! $job ) {
			return false;
		}
		if ( 'pending' === $job['status'] ) {
			echo '<br /><span class="apg-multisite-mt-pending">' . esc_html__( 'Translating by machine…', 'apg-multisite-suite' );
			if ( '' !== $job['message'] ) {
				echo ' ' . esc_html( sprintf( /* translators: %s: reason. */ __( 'It will try again: %s', 'apg-multisite-suite' ), $job['message'] ) );
			}
			echo '</span>';
			return true;
		}
		echo '<br /><span class="apg-multisite-needs-update">' . esc_html( sprintf( /* translators: %s: reason. */ __( 'The machine translation failed: %s', 'apg-multisite-suite' ), $job['message'] ) ) . '</span>';

		return false;
	}

	/**
	 * Puts in the queue the machine translation of a post into every linked site that has no
	 * translation of it yet, and answers with the box. AJAX, called from ajax_action().
	 *
	 * @param WP_Post $post Post.
	 */
	private function machine_translate_all( WP_Post $post ) {
		$added = 0;
		foreach ( $this->missing_sites( $post ) as $site_id ) {
			if ( $this->machine_translates( $site_id ) && APG_Multisite_MT_Queue::add( 'post', get_current_blog_id(), $post->ID, $site_id ) ) {
				++$added;
			}
		}
		APG_Multisite_MT_Queue::kick();

		$this->send_box(
			$post->ID,
			sprintf(
				/* translators: %d: number of languages. */
				_n( '%d translation is in the queue: it is done in the background.', '%d translations are in the queue: they are done in the background.', $added, 'apg-multisite-suite' ),
				$added
			)
		);
	}

	/**
	 * Linked sites where a post has no translation yet and the user may create one.
	 *
	 * @param WP_Post $post Post.
	 * @return int[]
	 */
	private function missing_sites( WP_Post $post ) {
		$missing = array();
		if ( ! $this->can_duplicate( $post->ID ) ) {
			return $missing;
		}
		foreach ( $this->get_other_language_sites() as $site_id ) {
			if ( APG_Multisite_Translate_Site::needs_copy( get_current_blog_id(), $post->ID, $site_id ) && APG_Multisite_Network::user_can_create( $post->post_type, $site_id ) ) {
				$missing[] = (int) $site_id;
			}
		}
		return $missing;
	}

	/**
	 * Duplicates a post to translate it on every linked site that has no translation of it yet,
	 * and answers with the box. AJAX, called from ajax_action() once the request is checked.
	 *
	 * @param WP_Post $post Post.
	 */
	private function duplicate_all( WP_Post $post ) {
		$made   = 0;
		$errors = array();
		foreach ( $this->missing_sites( $post ) as $site_id ) {
			$new_id = $this->translate_post( $post->ID, $site_id );
			if ( is_wp_error( $new_id ) ) {
				$errors[] = APG_Multisite_Languages::get( $site_id )['name'] . ': ' . $new_id->get_error_message();
			} else {
				++$made;
			}
		}

		$message = sprintf(
			/* translators: %d: number of translations. */
			_n( '%d translation has been created.', '%d translations have been created.', $made, 'apg-multisite-suite' ),
			$made
		);
		if ( $errors ) {
			$message .= ' ' . __( 'Not created:', 'apg-multisite-suite' ) . ' ' . implode( '; ', $errors );
		}

		$this->send_box( $post->ID, $message );
	}

	/**
	 * Whether a post of the current site can be duplicated as a translation: everything but the
	 * products this version does not copy (in the free one, only simple products are).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function can_duplicate( $post_id ) {
		return ! class_exists( 'APG_Multisite_Products_Module' ) || APG_Multisite_Products_Module::can_duplicate( get_current_blog_id(), (int) $post_id );
	}

	/**
	 * Duplicates a post of the current site to translate it on another site: through the copy
	 * of the Copy to translate tool, which takes its lock, recovers a copy cut off halfway and
	 * only answers with a translation once it is whole.
	 *
	 * @param int $post_id Post ID.
	 * @param int $site_id Target site.
	 * @return int|WP_Error
	 */
	public function translate_post( $post_id, $site_id ) {
		if ( ! $this->can_duplicate( $post_id ) ) {
			return new WP_Error( 'apg_multisite_product_type', __( 'This type of product cannot be duplicated as a translation.', 'apg-multisite-suite' ) );
		}
		$options = APG_Multisite::instance()->get_module( 'content' )->get_options();
		$new_id  = APG_Multisite_Translate_Site::duplicate( get_current_blog_id(), $post_id, $site_id, $options['status'] );

		if ( ! is_wp_error( $new_id ) ) {
			APG_Multisite_Translations::set_url( get_current_blog_id(), 'post', $post_id, APG_Multisite_Content_Module::compute_post_url( $post_id ) );
		}

		return $new_id;
	}


	/**
	 * Stores the URLs of two posts just linked: the local one now, the other on its site.
	 *
	 * @param int $post_id   Post of the current site.
	 * @param int $site_id   Site of the other post.
	 * @param int $target_id Other post.
	 */
	private function store_urls( $post_id, $site_id, $target_id ) {
		APG_Multisite_Translations::set_url( get_current_blog_id(), 'post', $post_id, APG_Multisite_Content_Module::compute_post_url( $post_id ) );

		switch_to_blog( $site_id );
		APG_Multisite_Cloner::schedule_url_refresh( 'post', $target_id );
		restore_current_blog();
	}

	/**
	 * Searches content of another site by title, for the Link field. Answers as SelectWoo expects.
	 */
	public function ajax_search() {
		if ( false === check_ajax_referer( self::AJAX_ACTION, 'nonce', false ) ) {
			wp_send_json( array( 'results' => array() ) );
		}

		$site_id   = isset( $_GET['site'] ) ? absint( wp_unslash( $_GET['site'] ) ) : 0;
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		$term      = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		if ( ! $this->module_enabled() || ! in_array( $site_id, $this->get_other_language_sites(), true ) || ! in_array( $post_type, APG_Multisite_Content_Module::get_post_types(), true ) || ! APG_Multisite_Network::user_can_create( $post_type, $site_id ) ) {
			wp_send_json( array( 'results' => array() ) );
		}

		switch_to_blog( $site_id );

		$query = new WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				's'              => $term,
				'posts_per_page' => 20,
				'no_found_rows'  => true,
			)
		);

		$results = array();
		foreach ( $query->posts as $found ) {
			if ( ! current_user_can( 'edit_post', $found->ID ) ) {
				continue;
			}
			$results[] = array(
				'id'   => (int) $found->ID,
				'text' => ( '' !== $found->post_title ? $found->post_title : __( '(no title)', 'apg-multisite-suite' ) ) . ' (#' . $found->ID . ')',
			);
		}

		restore_current_blog();

		wp_send_json( array( 'results' => $results ) );
	}

	/**
	 * Searches terms of a taxonomy on another site by name, for linking. Answers as SelectWoo
	 * expects. Only terms the user can edit there.
	 */
	public function ajax_search_terms() {
		if ( false === check_ajax_referer( self::TERM_ACTION, 'nonce', false ) ) {
			wp_send_json( array( 'results' => array() ) );
		}

		$site_id  = isset( $_GET['site'] ) ? absint( wp_unslash( $_GET['site'] ) ) : 0;
		$taxonomy = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';
		$search   = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		if ( ! $this->module_enabled() || ! APG_Multisite_Cloner::is_linkable_taxonomy( $taxonomy ) || ! in_array( $site_id, $this->get_other_language_sites(), true ) ) {
			wp_send_json( array( 'results' => array() ) );
		}

		switch_to_blog( $site_id );
		$terms   = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'search'     => $search,
				'number'     => 20,
			)
		);
		$results = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( current_user_can( 'edit_term', $term->term_id ) && ! APG_Multisite_Translations::get_translations( $site_id, 'term', $term->term_id ) ) {
				$results[] = array(
					'id'   => (int) $term->term_id,
					'text' => $term->name . ' (#' . $term->term_id . ')',
				);
			}
		}
		restore_current_blog();

		wp_send_json( array( 'results' => $results ) );
	}

	/**
	 * Whether the user can edit every member of the translation groups of some terms.
	 *
	 * @param array $groups Groups, as returned by APG_Multisite_Translations::get_translations().
	 * @return bool
	 */
	private function can_edit_term_groups( array $groups ) {
		foreach ( $groups as $group ) {
			foreach ( $group as $member_site => $member ) {
				if ( ! $this->user_can_on( $member_site, 'edit_term', $member->object_id ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Common checks of linking and unlinking a term, once its nonce is verified; dies when one
	 * fails.
	 *
	 * @param int    $term_id  Term of the current site.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $site_id  Other site.
	 */
	private function check_term_request( $term_id, $taxonomy, $site_id ) {
		if ( ! $this->module_enabled() || ! APG_Multisite_Cloner::is_linkable_taxonomy( $taxonomy ) || ! current_user_can( 'edit_term', $term_id )
			|| ! in_array( $site_id, $this->get_other_language_sites(), true ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}
	}

	/**
	 * Links a term with an existing term of another site. admin-post.php handler.
	 */
	public function link_term() {
		// The nonce is bound to the term, so the term is read to check it, before anything else.
		$term_id = isset( $_GET['term'] ) ? absint( wp_unslash( $_GET['term'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Needed to build the nonce action, verified on the next line.
		check_admin_referer( self::TERM_ACTION . $term_id );

		$site_id  = isset( $_GET['site'] ) ? absint( wp_unslash( $_GET['site'] ) ) : 0;
		$target   = isset( $_GET['target'] ) ? absint( wp_unslash( $_GET['target'] ) ) : 0;
		$taxonomy = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';
		$current  = get_current_blog_id();

		$this->check_term_request( $term_id, $taxonomy, $site_id );

		switch_to_blog( $site_id );
		$exists = $target && get_term( $target, $taxonomy ) instanceof WP_Term;
		restore_current_blog();

		// Linking merges both groups: every member of both must be editable by the user.
		$groups = array(
			APG_Multisite_Translations::get_translations( $current, 'term', $term_id ),
			APG_Multisite_Translations::get_translations( $site_id, 'term', $target ),
			array( $site_id => (object) array( 'object_id' => $target ) ),
		);
		if ( ! $exists ) {
			wp_die( esc_html__( 'The term to link does not exist on that site.', 'apg-multisite-suite' ), 404 );
		}
		if ( ! $this->can_edit_term_groups( $groups ) ) {
			wp_die( esc_html__( 'Linking these terms would change translations that you cannot edit.', 'apg-multisite-suite' ), 403 );
		}

		APG_Multisite_Translations::link( $current, 'term', $term_id, $site_id, $target, $taxonomy );
		APG_Multisite_Translations::set_url( $current, 'term', $term_id, APG_Multisite_Content_Module::compute_term_url( $term_id, $taxonomy ) );
		switch_to_blog( $site_id );
		APG_Multisite_Translations::set_url( $site_id, 'term', $target, APG_Multisite_Content_Module::compute_term_url( $target, $taxonomy ) );
		restore_current_blog();

		wp_safe_redirect( $this->term_edit_url( get_current_blog_id(), $term_id, $taxonomy ) );
		exit;
	}

	/**
	 * Unlinks the translation of a term on another site. admin-post.php handler.
	 */
	public function unlink_term() {
		// The nonce is bound to the term, so the term is read to check it, before anything else.
		$term_id = isset( $_GET['term'] ) ? absint( wp_unslash( $_GET['term'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Needed to build the nonce action, verified on the next line.
		check_admin_referer( self::TERM_ACTION . $term_id );

		$site_id  = isset( $_GET['site'] ) ? absint( wp_unslash( $_GET['site'] ) ) : 0;
		$taxonomy = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';

		$this->check_term_request( $term_id, $taxonomy, $site_id );

		$translation = APG_Multisite_Translations::get_translation( get_current_blog_id(), 'term', $term_id, $site_id );
		if ( $translation ) {
			if ( ! $this->user_can_on( $site_id, 'edit_term', $translation ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to unlink that translation.', 'apg-multisite-suite' ), 403 );
			}
			APG_Multisite_Translations::unlink( $site_id, 'term', (int) $translation );
		}

		wp_safe_redirect( $this->term_edit_url( get_current_blog_id(), $term_id, $taxonomy ) );
		exit;
	}

	/**
	 * Adds the languages column to the content lists.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$sites = $this->get_other_language_sites();
		if ( empty( $sites ) ) {
			return $columns;
		}

		$flags = '';
		foreach ( $sites as $site_id ) {
			$flags .= $this->flag( $site_id );
		}

		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['apg_multisite'] = '<span class="apg-multisite-column-flags">' . $flags . '</span><span class="screen-reader-text">' . esc_html__( 'Translations', 'apg-multisite-suite' ) . '</span>';
			}
		}
		if ( ! isset( $new['apg_multisite'] ) ) {
			$new['apg_multisite'] = $flags;
		}

		return $new;
	}

	/**
	 * Outputs the languages column of a post: edit the translation, or duplicate it.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 */
	public function render_column( $column, $post_id ) {
		global $wp_query;

		if ( 'apg_multisite' !== $column ) {
			return;
		}

		static $primed = false;
		if ( ! $primed && $wp_query instanceof WP_Query ) {
			APG_Multisite_Translations::prime( get_current_blog_id(), 'post', wp_list_pluck( (array) $wp_query->posts, 'ID' ) );
			$primed = true;
		}

		$post_type = (string) get_post_type( $post_id );

		echo '<span class="apg-multisite-column">';
		foreach ( $this->get_other_language_sites() as $site_id ) {
			$language    = APG_Multisite_Languages::get( $site_id );
			$translation = APG_Multisite_Translations::get_translation( get_current_blog_id(), 'post', $post_id, $site_id );

			if ( $translation ) {
				$outdated = APG_Multisite_Translations::outdated( $site_id, $translation );
				printf(
					'<a href="%1$s" title="%2$s"><span class="dashicons %3$s" aria-hidden="true"></span><span class="screen-reader-text">%2$s</span></a>',
					esc_url( $this->edit_url( $site_id, $translation ) ),
					/* translators: %s: language name. */
					esc_attr( sprintf( $outdated ? __( 'The %s translation needs an update', 'apg-multisite-suite' ) : __( 'Edit the %s translation', 'apg-multisite-suite' ), $language['name'] ) ),
					esc_attr( $outdated ? 'dashicons-update apg-multisite-outdated-icon' : 'dashicons-edit' )
				);
			} elseif ( current_user_can( 'edit_post', $post_id ) && APG_Multisite_Network::user_can_create( $post_type, $site_id ) && $this->can_duplicate( $post_id ) ) {
				$url = wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'apg_multisite_duplicate',
							'post'   => $post_id,
							'site'   => $site_id,
						),
						admin_url( 'admin-post.php' )
					),
					'apg_multisite_duplicate_' . $post_id . '_' . $site_id
				);
				printf(
					'<a href="%1$s" title="%2$s"><span class="dashicons dashicons-plus" aria-hidden="true"></span><span class="screen-reader-text">%2$s</span></a>',
					esc_url( $url ),
					/* translators: %s: language name. */
					esc_attr( sprintf( __( 'Duplicate to translate into %s', 'apg-multisite-suite' ), $language['name'] ) )
				);
			} else {
				echo '<span class="dashicons dashicons-minus" aria-hidden="true"></span>';
			}
		}
		echo '</span>';
	}

	/**
	 * Duplicates a post to translate it, from the languages column, and opens the duplicate.
	 */
	public function duplicate_from_list() {
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;
		$site_id = isset( $_GET['site'] ) ? absint( wp_unslash( $_GET['site'] ) ) : 0;

		check_admin_referer( 'apg_multisite_duplicate_' . $post_id . '_' . $site_id );

		$post = get_post( $post_id );

		if ( ! $this->module_enabled() || ! $post || ! current_user_can( 'edit_post', $post_id ) || ! in_array( $post->post_type, APG_Multisite_Content_Module::get_post_types(), true )
			|| ! in_array( $site_id, $this->get_other_language_sites(), true ) || ! APG_Multisite_Network::user_can_create( $post->post_type, $site_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		$existing = APG_Multisite_Translate_Site::needs_copy( get_current_blog_id(), $post_id, $site_id ) ? 0 : APG_Multisite_Translations::get_translation( get_current_blog_id(), 'post', $post_id, $site_id );
		$new_id   = $existing ? $existing : $this->translate_post( $post_id, $site_id );

		if ( is_wp_error( $new_id ) ) {
			wp_die( esc_html( $new_id->get_error_message() ) );
		}

		wp_safe_redirect( $this->edit_url( $site_id, $new_id ) );
		exit;
	}


	/**
	 * Shows, once, the result of the last bulk action of the current user.
	 */
	public function display_notice() {
		$key     = self::NOTICE_TRANSIENT . get_current_user_id();
		$message = get_site_transient( $key );

		if ( ! $message ) {
			return;
		}

		delete_site_transient( $key );
		// A message with its type (success, warning, error or info), or only the message.
		$type    = is_array( $message ) && isset( $message['type'] ) && in_array( $message['type'], array( 'success', 'warning', 'error', 'info' ), true ) ? $message['type'] : 'success';
		$message = is_array( $message ) ? ( isset( $message['message'] ) ? (string) $message['message'] : '' ) : (string) $message;
		if ( '' === $message ) {
			return;
		}
		wp_admin_notice(
			esc_html( $message ),
			array(
				'type'        => $type,
				'dismissible' => true,
			)
		);
	}

	/**
	 * Outputs the translations of a term in its editor.
	 *
	 * @param WP_Term $term     Term.
	 * @param string  $taxonomy Taxonomy.
	 */
	public function render_term_fields( $term, $taxonomy ) {
		$sites = $this->get_other_language_sites();
		if ( empty( $sites ) ) {
			return;
		}
		?>
		<tr class="form-field apg-multisite-term-translations">
			<th scope="row"><?php esc_html_e( 'Translations', 'apg-multisite-suite' ); ?></th>
			<td>
				<ul class="apg-multisite-translation-list">
					<?php foreach ( $sites as $site_id ) : ?>
						<?php
						$language    = APG_Multisite_Languages::get( $site_id );
						$translation = APG_Multisite_Translations::get_translation( get_current_blog_id(), 'term', $term->term_id, $site_id );
						?>
						<li>
							<?php echo wp_kses( $this->flag( $site_id ) . ' <strong>' . esc_html( $language['name'] ) . '</strong> ', self::FLAG_HTML ); ?>
							<?php if ( $translation ) : ?>
								<?php
								switch_to_blog( $site_id );
								$target = get_term( $translation, $taxonomy );
								$can    = current_user_can( 'edit_term', $translation );
								restore_current_blog();
								?>
								<a href="<?php echo esc_url( $this->term_edit_url( $site_id, $translation, $taxonomy ) ); ?>"><?php echo esc_html( $target instanceof WP_Term ? $target->name : '#' . $translation ); ?></a>
								<?php if ( $can ) : ?>
									<a class="apg-multisite-confirm" data-confirm="<?php esc_attr_e( 'Unlink this translation? Neither of the two is deleted.', 'apg-multisite-suite' ); ?>" href="<?php echo esc_url( $this->term_url( 'apg_multisite_unlink_term', $term->term_id, $taxonomy, $site_id ) ); ?>"><?php esc_html_e( 'Unlink', 'apg-multisite-suite' ); ?></a>
								<?php endif; ?>
							<?php elseif ( $this->user_can_manage_terms( $taxonomy, $site_id ) ) : ?>
								<?php
								$url = wp_nonce_url(
									add_query_arg(
										array(
											'action'   => 'apg_multisite_duplicate_term',
											'term'     => $term->term_id,
											'taxonomy' => $taxonomy,
											'site'     => $site_id,
										),
										admin_url( 'admin-post.php' )
									),
									'apg_multisite_duplicate_term_' . $term->term_id . '_' . $site_id
								);
								?>
								<a class="button button-small" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Duplicate to translate', 'apg-multisite-suite' ); ?></a>
								<span class="apg-multisite-link">
									<select class="apg-multisite-select apg-multisite-term-target" data-ajax-action="<?php echo esc_attr( self::TERM_ACTION ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::TERM_ACTION ) ); ?>" data-site="<?php echo esc_attr( (string) $site_id ); ?>" data-params="<?php echo esc_attr( (string) wp_json_encode( array( 'taxonomy' => $taxonomy ) ) ); ?>" data-placeholder="<?php esc_attr_e( 'Search an existing term…', 'apg-multisite-suite' ); ?>" aria-label="<?php esc_attr_e( 'Search an existing term…', 'apg-multisite-suite' ); ?>"></select>
									<button type="button" class="button button-small apg-multisite-term-link" data-url="<?php echo esc_url( $this->term_url( 'apg_multisite_link_term', $term->term_id, $taxonomy, $site_id ) ); ?>"><?php esc_html_e( 'Link', 'apg-multisite-suite' ); ?></button>
								</span>
							<?php else : ?>
								<span class="apg-multisite-missing"><?php esc_html_e( 'Not translated', 'apg-multisite-suite' ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</td>
		</tr>
		<?php
	}

	/**
	 * Address of linking or unlinking a term, with its nonce.
	 *
	 * @param string $action   admin-post action.
	 * @param int    $term_id  Term of the current site.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $site_id  Other site.
	 * @return string
	 */
	private function term_url( $action, $term_id, $taxonomy, $site_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => $action,
					'term'     => (int) $term_id,
					'taxonomy' => $taxonomy,
					'site'     => (int) $site_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::TERM_ACTION . (int) $term_id
		);
	}

	/**
	 * Whether the current user can manage the terms of a taxonomy on a site.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $site_id  Site ID.
	 * @return bool
	 */
	private function user_can_manage_terms( $taxonomy, $site_id ) {
		$object = get_taxonomy( $taxonomy );
		if ( ! $object ) {
			return false;
		}

		/**
		 * Filters whether terms of a taxonomy can be created on a site at all, whoever the user is.
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $allowed  Whether the site accepts the taxonomy. Default true.
		 * @param string $taxonomy Taxonomy.
		 * @param int    $site_id  Site ID.
		 */
		if ( ! apply_filters( 'apg_multisite_site_accepts_taxonomy', true, $taxonomy, (int) $site_id ) ) {
			return false;
		}

		switch_to_blog( (int) $site_id );
		$can = current_user_can( $object->cap->manage_terms );
		restore_current_blog();

		return $can;
	}

	/**
	 * Duplicates a term to translate it and opens the duplicate.
	 */
	public function duplicate_term() {
		$term_id  = isset( $_GET['term'] ) ? absint( wp_unslash( $_GET['term'] ) ) : 0;
		$site_id  = isset( $_GET['site'] ) ? absint( wp_unslash( $_GET['site'] ) ) : 0;
		$taxonomy = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';

		check_admin_referer( 'apg_multisite_duplicate_term_' . $term_id . '_' . $site_id );

		$object = get_taxonomy( $taxonomy );

		if ( ! $this->module_enabled() || ! $object || ! APG_Multisite_Cloner::is_linkable_taxonomy( $taxonomy ) || ! current_user_can( $object->cap->edit_terms )
			|| ! in_array( $site_id, $this->get_other_language_sites(), true ) || ! $this->user_can_manage_terms( $taxonomy, $site_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		$new_id = APG_Multisite_Cloner::clone_term( get_current_blog_id(), $term_id, $taxonomy, $site_id );

		if ( is_wp_error( $new_id ) ) {
			wp_die( esc_html( $new_id->get_error_message() ) );
		}

		APG_Multisite_Translations::set_url( get_current_blog_id(), 'term', $term_id, APG_Multisite_Content_Module::compute_term_url( $term_id, $taxonomy ) );

		wp_safe_redirect( $this->term_edit_url( $site_id, $new_id, $taxonomy ) );
		exit;
	}
}
