<?php
/**
 * Media module.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shares every upload with the linked sites: each site gets its own media item, linked to one
 * single file on disk.
 */
class APG_Multisite_Media_Module extends APG_Multisite_Module {

	/**
	 * AJAX action, and nonce action, of the bulk replication.
	 */
	const AJAX_ACTION = 'apg_multisite_media_replicate';

	/**
	 * Meta key with the folder an attachment was uploaded to: 'shared' or 'own'.
	 */
	const STORAGE_META = '_apg_multisite_almacen';

	/**
	 * Replicator engine.
	 *
	 * @var APG_Multisite_Media_Replicator_Engine
	 */
	private $replicator;

	/**
	 * Files that must survive the attachment deletion in progress, keyed by normalised path.
	 *
	 * @var array
	 */
	private $protected_files = array();


	/**
	 * Whether the module itself is writing the file of a member, so it is not followed again.
	 *
	 * @var bool
	 */
	private $following = false;


	/**
	 * {@inheritDoc}
	 */
	public function get_id() {
		return 'media';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name() {
		return __( 'Media', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description() {
		return __( 'Share every upload with the linked sites without duplicating the file: each site gets its own media item, linked to one single file on disk.', 'apg-multisite-suite' );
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
		return __( 'Choose which sites share media with each other (both ways). Only original media items are shared: an item replicated from site A to site B does not reach site C by linking B and C; to get it from A to C, link A and C.', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_defaults() {
		return array(
			'delete' => 'no',
			'owner'  => get_main_site_id(),
		);
	}


	/**
	 * {@inheritDoc}
	 */
	public function get_sections() {
		$sections = array(
			'settings'     => __( 'Settings', 'apg-multisite-suite' ),
			'troubleshoot' => __( 'Troubleshoot', 'apg-multisite-suite' ),
		);
		return $sections;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return array
	 */
	public function get_subsections( $section ) {
		if ( 'troubleshoot' !== $section ) {
			return array();
		}

		$subsections = array(
			'audit'  => __( 'Check and repair the links', 'apg-multisite-suite' ),
			'detach' => __( 'Give a site its own copy of the files', 'apg-multisite-suite' ),
		);
		return $subsections;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return bool
	 */
	public function section_has_form( $section ) {
		if ( 'troubleshoot' === $section ) {
			// Only the ignored media are sent with the form; the other tools run through AJAX.
			return 'ignored' === APG_Multisite_Settings::get_current_subsection( $this, $section );
		}

		return 'settings' === $section;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return string
	 */
	public function get_submit_label( $section ) {
		return 'troubleshoot' === $section ? '' : parent::get_submit_label( $section );
	}

	/**
	 * Whether uploads are being shared right now: module on and Multisite Shared Media not active.
	 *
	 * @return bool
	 */
	public static function is_sharing() {
		return APG_Multisite::is_module_enabled( 'media' ) && ! defined( 'MULTISITE_SHARED_MEDIA_VERSION' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function render_section( $section ) {
		switch ( $section ) {
			case 'troubleshoot':
				$this->render_troubleshoot();
				break;
			default:
				?>
				<h2><?php esc_html_e( 'Media settings', 'apg-multisite-suite' ); ?></h2>
				<p><?php esc_html_e( 'Every file uploaded to a site is stored once, in the uploads folder of the network, and is added to the media library of every linked site.', 'apg-multisite-suite' ); ?></p>
				<table class="form-table apg-multisite-table" role="presentation">
					<?php
					$sites = array();
					foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
						$sites[ $site_id ] = APG_Multisite_Network::instance()->get_site_label( $site_id );
					}
					$owner_help = __( 'Media File Renamer only renames on this site the files that are not shared; on the other sites that share media it does nothing.', 'apg-multisite-suite' );
					$this->render_select_row( 'owner', __( 'Site that owns the media library', 'apg-multisite-suite' ), $sites, $owner_help );
					?>
				</table>
				<?php
		}
	}


	/**
	 * Troubleshooting section.
	 */
	private function render_troubleshoot() {
		// One tool per subsection.
		$sub = APG_Multisite_Settings::get_current_subsection( $this, 'troubleshoot' );
		if ( 'audit' === $sub ) {
			$this->tools()->render_audit();
			return;
		}
		if ( 'detach' === $sub ) {
			$this->tools()->render_detach();
			return;
		}
	}

	/**
	 * Check, repair and detach tools.
	 *
	 * @return APG_Multisite_Media_Tools
	 */
	private function tools() {
		static $tools = null;
		if ( null === $tools ) {
			$tools = new APG_Multisite_Media_Tools( $this );
		}
		return $tools;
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
		if ( 'troubleshoot' === $section ) {
			return 'cleared';
		}
		$options['owner']  = (int) $this->input_choice( $input, 'owner', APG_Multisite_Network::instance()->get_site_ids(), (string) get_main_site_id() );

		return $options;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		$this->tools()->register();

		/*
		 * Media of a subsite can live in two places: its own folder (uploads/sites/X, everything
		 * uploaded before the module was switched on) and the shared folder (everything uploaded
		 * with the module on). WordPress looks for every file in the folder of the moment, so
		 * switching the module on would lose the old files and switching it off the shared ones.
		 * Registered always, with the module on or off: a file that is not where WordPress looks
		 * for it, but is in the other folder, is served from there. Nothing is moved or copied.
		 */
		add_filter( 'get_attached_file', array( $this, 'locate_attached_file' ), 10, 2 );
		add_filter( 'wp_get_attachment_url', array( $this, 'locate_attachment_url' ), 10, 2 );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'locate_srcset' ), 10, 5 );
		add_action( 'add_attachment', array( $this, 'remember_storage' ), 1 );

		/*
		 * Files used by other sites are protected with the module on or off: switching it off must
		 * not make deleting one copy delete the file every other copy shows. boot() swaps these
		 * for the shared deletion when that is what the administrator chose.
		 */
		add_action( 'delete_attachment', array( $this, 'remember_shared_files' ) );
		add_action( 'delete_attachment', array( $this, 'forget_deleted_copy' ) );
		add_filter( 'wp_delete_file', array( $this, 'prevent_file_removal' ) );

		/*
		 * Also with the module off: a deleted site hands its groups on before its tables go, and
		 * its own folder (uploads/sites/X) keeps the files other sites still show. The cleanups of
		 * WPOptimizing and the renames of Media File Renamer judge a shared file by one site only,
		 * so they are kept from breaking the others too.
		 */
		add_action( 'wp_uninitialize_site', array( $this, 'release_site_media' ), 5 );
		add_filter( 'wpmu_delete_blog_upload_dir', array( $this, 'prevent_uploads_removal' ), 10, 2 );
		add_filter( 'mfrh_allow_rename', array( $this, 'allow_rename' ), 10, 3 );
		( new APG_Multisite_Media_WPOptimizing( $this ) )->register();
	}

	/**
	 * Notes the folder an attachment is uploaded to. The resolver trusts this note before looking
	 * at the disk, so a file with the same name in the other folder is never taken for it.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function remember_storage( $attachment_id ) {
		if ( ! $this->upload_bases() || '' !== (string) get_post_meta( $attachment_id, self::STORAGE_META, true ) ) {
			return;
		}

		$shared = false !== has_filter( 'upload_dir', array( $this, 'rewrite_upload_dir' ) );
		update_post_meta( $attachment_id, self::STORAGE_META, $shared ? 'shared' : 'own' );
	}

	/**
	 * Upload folders of the current site: the one WordPress uses now and the other one.
	 *
	 * @return array|null array( current basedir, current baseurl, other basedir, other baseurl ),
	 *                    or null on the main site, where both are the same folder.
	 */
	private function upload_bases() {
		static $cache = array();

		$blog_id = get_current_blog_id();
		if ( isset( $cache[ $blog_id ] ) ) {
			return $cache[ $blog_id ];
		}

		$filtered = has_filter( 'upload_dir', array( $this, 'rewrite_upload_dir' ) );
		$own      = $this->own_upload_dir();
		$shared   = $this->get_shared_upload_base();

		if ( ! empty( $own['error'] ) || untrailingslashit( $own['basedir'] ) === untrailingslashit( $shared['basedir'] ) ) {
			$cache[ $blog_id ] = null;
			return null;
		}

		$own = array( untrailingslashit( $own['basedir'] ), untrailingslashit( $own['baseurl'] ) );
		$shr = array( untrailingslashit( $shared['basedir'] ), untrailingslashit( $shared['baseurl'] ) );

		$cache[ $blog_id ] = false !== $filtered ? array_merge( $shr, $own ) : array_merge( $own, $shr );

		return $cache[ $blog_id ];
	}

	/**
	 * Upload folder of the current site as WordPress gives it without the shared folder rewrite.
	 *
	 * @return array wp_upload_dir() data.
	 */
	private function own_upload_dir() {
		$filtered = has_filter( 'upload_dir', array( $this, 'rewrite_upload_dir' ) );
		if ( false !== $filtered ) {
			remove_filter( 'upload_dir', array( $this, 'rewrite_upload_dir' ) );
		}
		$own = wp_upload_dir( null, false, true );
		if ( false !== $filtered ) {
			add_filter( 'upload_dir', array( $this, 'rewrite_upload_dir' ), $filtered );
		}

		return $own;
	}

	/**
	 * Whether an attachment of the current site lives in the other upload folder.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|null The upload bases when it does, null otherwise.
	 */
	private function lives_elsewhere( $attachment_id ) {
		static $cache = array();

		// The folder noted for it is part of the key: giving a site its own files changes it.
		$storage = (string) get_post_meta( (int) $attachment_id, self::STORAGE_META, true );
		$key     = get_current_blog_id() . ':' . (int) $attachment_id . ':' . $storage;
		if ( array_key_exists( $key, $cache ) ) {
			return $cache[ $key ];
		}

		$cache[ $key ] = null;
		$bases         = $this->upload_bases();
		$relative      = (string) get_post_meta( (int) $attachment_id, '_wp_attached_file', true );

		if ( ! $bases || '' === $relative || 0 === strpos( $relative, '/' ) || preg_match( '#^[A-Za-z]:[\\\\/]#', $relative ) || false !== strpos( $relative, '..' ) ) {
			return null;
		}

		// The folder noted on upload decides; the disk is only looked at for media uploaded before
		// the plugin noted it (a copy of a shared original lives in the shared folder).
		if ( '' === $storage && get_post_meta( (int) $attachment_id, 'apg_multisite_media_original_file', true ) ) {
			$storage = 'shared';
		}
		if ( '' !== $storage ) {
			$current = false !== has_filter( 'upload_dir', array( $this, 'rewrite_upload_dir' ) ) ? 'shared' : 'own';
			if ( $storage !== $current ) {
				$cache[ $key ] = $bases;
			}
		} elseif ( ! file_exists( $bases[0] . '/' . $relative ) && file_exists( $bases[2] . '/' . $relative ) ) {
			$cache[ $key ] = $bases;
		}

		return $cache[ $key ];
	}

	/**
	 * Path of an attachment that lives in the other upload folder.
	 *
	 * @param string|false $file          Path.
	 * @param int          $attachment_id Attachment ID.
	 * @return string|false
	 */
	public function locate_attached_file( $file, $attachment_id ) {
		$bases = is_string( $file ) ? $this->lives_elsewhere( $attachment_id ) : null;

		return $bases && 0 === strpos( $file, $bases[0] . '/' ) ? $bases[2] . substr( $file, strlen( $bases[0] ) ) : $file;
	}

	/**
	 * URL of an attachment that lives in the other upload folder.
	 *
	 * @param string $url           URL.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public function locate_attachment_url( $url, $attachment_id ) {
		$bases = is_string( $url ) ? $this->lives_elsewhere( $attachment_id ) : null;

		return $bases && 0 === strpos( $url, $bases[1] . '/' ) ? $bases[3] . substr( $url, strlen( $bases[1] ) ) : $url;
	}

	/**
	 * Responsive image sizes of an attachment that lives in the other upload folder.
	 *
	 * @param array  $sources       Sources.
	 * @param array  $size_array    Width and height.
	 * @param string $image_src     Image URL.
	 * @param array  $image_meta    Image metadata.
	 * @param int    $attachment_id Attachment ID.
	 * @return array
	 */
	public function locate_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		$bases = is_array( $sources ) ? $this->lives_elsewhere( $attachment_id ) : null;
		if ( ! $bases ) {
			return $sources;
		}

		foreach ( $sources as $width => $source ) {
			if ( isset( $source['url'] ) && 0 === strpos( $source['url'], $bases[1] . '/' ) ) {
				$sources[ $width ]['url'] = $bases[3] . substr( $source['url'], strlen( $bases[1] ) );
			}
		}

		return $sources;
	}

	/**
	 * Registers the hooks.
	 *
	 * Without an operational license the module stops creating copies and stops the shared
	 * deletion, but it never stops serving what already exists: the uploads path rewrite and the
	 * protection of shared files stay on, or every copy on every site would lose its image and
	 * deleting one copy would delete the file the others use.
	 *
	 * @param bool $licensed Whether the license is operational.
	 */
	public function boot( $licensed ) {
		// Multisite Shared Media active again next to this plugin: every upload would be
		// replicated twice. Keep the settings reachable, do nothing else.
		if ( defined( 'MULTISITE_SHARED_MEDIA_VERSION' ) ) {
			add_action( 'network_admin_notices', array( $this, 'display_legacy_active_notice' ) );
			return;
		}

		$this->replicator = APG_Multisite_Media_Replicator_Engine::instance();

		/*
		 * Media File Renamer renames the shared file wherever it acts, but only rewrites the links
		 * of its own site. It may only rename on the site that owns the media library (register()
		 * hooks allow_rename(), so renames through REST, cron or WP-CLI are covered as well), and
		 * the links it rewrites there are rewritten on the other sites too.
		 */
		add_action( 'admin_notices', array( $this, 'display_rename_owner_notice' ) );

		add_filter( 'upload_dir', array( $this, 'rewrite_upload_dir' ) );
		// Every upload is shared with the linked sites: it works without a license too.
		add_action( 'add_attachment', array( $this, 'maybe_enqueue_item' ) );


		/*
		 * Media File Renamer reads the uploads folder when its file loads, before the shared one is
		 * set. On a subsite it keeps its own (wp-content/uploads/sites/X), recognises no URL of a
		 * shared file, and rewrites no link at all, not even on its own site. Read again now, as it
		 * reads it.
		 */
		global $mfrh_core;
		if ( is_object( $mfrh_core ) && property_exists( $mfrh_core, 'contentDir' ) && property_exists( $mfrh_core, 'upload_folder' ) ) {
			$mfrh_core->upload_folder = wp_upload_dir();
			$mfrh_core->contentDir    = substr( $mfrh_core->upload_folder['baseurl'], 1 + strlen( get_site_url() ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Property of Media File Renamer.
		}


		add_action( 'admin_bar_menu', array( $this, 'add_media_library' ), 999 );

		// Where each file is used, in the list of the media library.
		add_filter( 'manage_media_columns', array( $this, 'add_sites_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_sites_column' ), 10, 2 );
	}

	/**
	 * Adds the column of the sites that share a media item.
	 *
	 * @param array $columns Columns of the media list.
	 * @return array
	 */
	public function add_sites_column( $columns ) {
		$columns['apg_multisite_sites'] = __( 'Shared with', 'apg-multisite-suite' );

		return $columns;
	}

	/**
	 * The sites that share a media item: the original and every copy, each a link to its media
	 * library, and whether this one is the original or a copy.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Attachment.
	 */
	public function render_sites_column( $column, $post_id ) {
		if ( 'apg_multisite_sites' !== $column ) {
			return;
		}

		$network  = APG_Multisite_Network::instance();
		$current  = get_current_blog_id();
		$original = get_post_meta( $post_id, 'apg_multisite_media_original_file', true );
		$members  = array();
		if ( is_array( $original ) && $original ) {
			// A copy: the original and its copies.
			$root_site             = (int) key( $original );
			$root_id               = (int) current( $original );
			$members[ $root_site ] = $root_id;
			if ( $network->site_exists( $root_site ) ) {
				switch_to_blog( $root_site );
				$copies = get_post_meta( $root_id, 'apg_multisite_media_replication_info', true );
				restore_current_blog();
				$members += is_array( $copies ) ? $copies : array();
			}
		} else {
			$root_site = $current;
			$copies    = get_post_meta( $post_id, 'apg_multisite_media_replication_info', true );
			$members   = array( $current => (int) $post_id ) + ( is_array( $copies ) ? $copies : array() );
		}
		unset( $members[ $current ] );

		$links = array();
		foreach ( $members as $site_id => $id ) {
			if ( ! $network->site_exists( (int) $site_id ) ) {
				continue;
			}
			$label   = $network->get_site_label( (int) $site_id ) . ( (int) $site_id === $root_site ? ' ' . __( '(original)', 'apg-multisite-suite' ) : '' );
			$links[] = '<a href="' . esc_url( get_admin_url( (int) $site_id, 'post.php?post=' . (int) $id . '&action=edit' ) ) . '">' . esc_html( $label ) . '</a>';
		}

		if ( ! $links ) {
			// Not shared, or only with sites that are gone.
			echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'Not shared', 'apg-multisite-suite' ) . '</span>';
			return;
		}
		echo wp_kses_post( implode( ', ', $links ) );
	}

	/**
	 * Tells the network administrator to deactivate Multisite Shared Media.
	 */
	public function display_legacy_active_notice() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		wp_admin_notice( esc_html__( 'Multisite Shared Media is active. APG Multisite Suite replaces it and does not share media until you network deactivate it, so media is not replicated twice.', 'apg-multisite-suite' ), array( 'type' => 'error' ) );
	}


	/**
	 * Returns the shared upload base: the uploads root of the network, without the "/sites/X" part.
	 *
	 * @return array {
	 *     @type string $basedir Absolute path.
	 *     @type string $baseurl URL.
	 * }
	 */
	private function get_shared_upload_base() {
		if ( defined( 'UPLOADS' ) ) {
			$uploads = '/' . ltrim( UPLOADS, '/' );

			return array(
				'basedir' => untrailingslashit( ABSPATH ) . $uploads,
				'baseurl' => untrailingslashit( network_site_url() ) . $uploads,
			);
		}

		return array(
			'basedir' => WP_CONTENT_DIR . '/uploads',
			'baseurl' => WP_CONTENT_URL . '/uploads',
		);
	}

	/**
	 * Upload folders of a site: the shared one of the network and its own (uploads/sites/X).
	 *
	 * @param int $site_id Site ID.
	 * @return array shared and own base folders, without trailing slash.
	 */
	public function get_folders( $site_id ) {
		switch_to_blog( (int) $site_id );
		$own = $this->own_upload_dir();
		restore_current_blog();
		$shared = $this->get_shared_upload_base();

		return array(
			'shared'     => untrailingslashit( $shared['basedir'] ),
			'own'        => untrailingslashit( $own['basedir'] ),
			'shared_url' => untrailingslashit( $shared['baseurl'] ),
			'own_url'    => untrailingslashit( $own['baseurl'] ),
		);
	}

	/**
	 * Centralises the uploads of every site in the same directory (removes the "/sites/X" paths), so
	 * every site refers to the same physical files.
	 *
	 * @param array $dirs Upload directory data.
	 * @return array
	 */
	public function rewrite_upload_dir( $dirs ) {
		$base = $this->get_shared_upload_base();

		$dirs['basedir'] = $base['basedir'];
		$dirs['baseurl'] = $base['baseurl'];
		$dirs['path']    = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']     = $dirs['baseurl'] . $dirs['subdir'];

		return $dirs;
	}

	/**
	 * Enqueues an original media item for replication and sets the triggers that start it.
	 *
	 * Replication starts when WordPress finishes generating the attachment metadata, which every
	 * upload path does (form, AJAX, REST, WP-CLI), so the copies get the complete metadata with
	 * every image size. Shutdown is the fallback for anything that never generates it.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function maybe_enqueue_item( $attachment_id ) {
		// Copies being created by the engine are not originals, and must not start a new replication.
		if ( false !== $this->replicator->what_is_replicating() ) {
			return;
		}

		$media_item = new APG_Multisite_Media_Item( (int) $attachment_id );

		if ( ! $media_item->exists() || ! $media_item->is_original() ) {
			return;
		}

		// Only one item waits at a time: an import of several files in one request must not lose
		// the previous one.
		$this->replicator->replicate_item();
		$this->replicator->enqueue_for_replication( $media_item );

		add_filter( 'wp_generate_attachment_metadata', array( $this->replicator, 'replicate_with_metadata' ), PHP_INT_MAX, 2 );
		add_action( 'shutdown', array( $this->replicator, 'replicate_item' ), 0, 0 );
	}


	/**
	 * Site whose media library is the only one where Media File Renamer may rename files.
	 *
	 * @return int
	 */
	public function owner_site() {
		$options = $this->get_options();
		$owner   = (int) $options['owner'];

		return APG_Multisite_Network::instance()->site_exists( $owner ) ? $owner : get_main_site_id();
	}

	/**
	 * Whether Media File Renamer may not rename on the current site: it shares media and is not
	 * the owner of the media library.
	 *
	 * @return bool
	 */
	private function renaming_elsewhere() {
		$blog_id = get_current_blog_id();

		return $blog_id !== $this->owner_site() && (bool) APG_Multisite_Network::instance()->get_linked( $this->get_id(), $blog_id );
	}

	/**
	 * Media File Renamer asks whether it may rename a file.
	 *
	 * Only on the site that owns the media library: anywhere else it would rename the file every
	 * site shows and rewrite the links of that site only. Without license, or with the module off,
	 * the links of the other sites are not rewritten, so not even there is a shared file renamed.
	 *
	 * @param bool                    $allowed         Whether it may.
	 * @param int|array|WP_Post|mixed $media           Attachment, as its ID, array or object.
	 * @param string|null             $manual_filename File name typed by hand.
	 * @return bool
	 */
	public function allow_rename( $allowed, $media, $manual_filename ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature of the filter.
		if ( ! $allowed ) {
			return $allowed;
		}
		if ( self::is_sharing() && $this->renaming_elsewhere() ) {
			return false;
		}
			// A shared file is only renamed where its links are rewritten on every site too.
			$id = is_numeric( $media ) ? (int) $media : ( is_array( $media ) && isset( $media['ID'] ) ? (int) $media['ID'] : ( is_object( $media ) && isset( $media->ID ) ? (int) $media->ID : 0 ) );
			if ( $id && $this->group_root( get_current_blog_id(), $id ) ) {
				return false;
			}

		return $allowed;
	}

	/**
	 * Tells, in the media library of a site that shares media and does not own it, why Media File
	 * Renamer renames nothing there.
	 */
	public function display_rename_owner_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! defined( 'MFRH_VERSION' ) || ! $screen || ! in_array( $screen->id, array( 'upload', 'attachment' ), true ) || ! $this->renaming_elsewhere() ) {
			return;
		}
		$owner = $this->owner_site();
		$url   = get_admin_url( $owner, 'upload.php' );
		?>
		<div class="notice notice-info">
			<p>
				<?php
				/* translators: %s: name of the site that owns the media library, linked to its media library. */
				$notice = __( 'Media File Renamer does not rename files on this site: they are shared, and only %s, which owns the media library, renames the files that are not shared.', 'apg-multisite-suite' );
				printf(
					esc_html( $notice ),
					'<a href="' . esc_url( $url ) . '">' . esc_html( get_blog_details( $owner )->blogname ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
	}


	/**
	 * Repairs an attachment whose file, sizes or original image are not on disk from a member of
	 * its group that has them (Check and repair the links): the original of the group first.
	 *
	 * @param int  $blog_id       Site of the attachment.
	 * @param int  $attachment_id Attachment.
	 * @param bool $apply         Whether to repair it or only say whether it can be.
	 * @return bool|null Null when no member can give it its files; whether it was repaired (or can be).
	 */
	public function heal_from_group( $blog_id, $attachment_id, $apply ) {
		$root = $this->group_root( (int) $blog_id, (int) $attachment_id );
		if ( ! $root || $this->files_of( (int) $blog_id, (int) $attachment_id )['whole'] ) {
			return null;
		}
		if ( $apply ) {
			// Under the lock of the group it is in once the lock is taken: its original may have
			// changed while this request waited for it.
			for ( $attempt = 0; $attempt < 2; $attempt++ ) {
				if ( ! self::lock_group( $root[0], $root[1] ) ) {
					return false;
				}
				$now = $this->group_root( (int) $blog_id, (int) $attachment_id );
				if ( $now === $root ) {
					break;
				}
				self::unlock_group( $root[0], $root[1] );
				$root = $now;
				if ( ! $root ) {
					return null;
				}
			}
			if ( $this->group_root( (int) $blog_id, (int) $attachment_id ) !== $root ) {
				self::unlock_group( $root[0], $root[1] );
				return false;
			}
		}
		$result = null;
		foreach ( $this->group_members( $root ) as $member ) {
			if ( $member[0] === (int) $blog_id && $member[1] === (int) $attachment_id ) {
				continue;
			}
			if ( ! $apply ) {
				if ( $this->can_repair( $member[0], $member[1], (int) $blog_id, (int) $attachment_id ) ) {
					$result = false;
					break;
				}
				continue;
			}
			$result = $this->repair_member( $member[0], $member[1], (int) $blog_id, (int) $attachment_id, null );
			if ( null !== $result ) {
				$result = true === $result;
				break;
			}
		}
		if ( $apply ) {
			self::unlock_group( $root[0], $root[1] );
		}

		return $result;
	}

	/**
	 * Original of the group of an attachment: its own when it is a copy, itself when it has copies.
	 *
	 * @param int $blog_id       Site.
	 * @param int $attachment_id Attachment.
	 * @return array|null Site and ID, or null when it shares nothing.
	 */
	private function group_root( $blog_id, $attachment_id ) {
		switch_to_blog( (int) $blog_id );
		wp_cache_delete( (int) $attachment_id, 'post_meta' );
		$original = get_post_meta( (int) $attachment_id, 'apg_multisite_media_original_file', true );
		$map      = get_post_meta( (int) $attachment_id, 'apg_multisite_media_replication_info', true );
		restore_current_blog();

		if ( is_array( $original ) && $original ) {
			return array( (int) key( $original ), (int) current( $original ) );
		}

		return is_array( $map ) && $map ? array( (int) $blog_id, (int) $attachment_id ) : null;
	}

	/**
	 * The original and the copies of the group of an attachment.
	 *
	 * @param int $blog_id       Site.
	 * @param int $attachment_id Attachment.
	 * @return int[] Site ID => attachment ID; empty when it shares nothing.
	 */
	public function get_group( $blog_id, $attachment_id ) {
		$root  = $this->group_root( (int) $blog_id, (int) $attachment_id );
		$group = array();
		foreach ( $root ? $this->group_members( $root ) : array() as $member ) {
			$group[ $member[0] ] = $member[1];
		}

		return $group;
	}

	/**
	 * The original and the copies of a group.
	 *
	 * @param array $root Site and ID of the original.
	 * @return array[] Site and ID of each member.
	 */
	private function group_members( array $root ) {
		if ( ! APG_Multisite_Network::instance()->site_exists( $root[0] ) ) {
			return array();
		}
		$members = array( $root );
		switch_to_blog( $root[0] );
		wp_cache_delete( $root[1], 'post_meta' );
		$map      = get_post_meta( $root[1], 'apg_multisite_media_replication_info', true );
		$is_copy  = (bool) get_post_meta( $root[1], 'apg_multisite_media_original_file', true );
		$is_media = 'attachment' === get_post_type( $root[1] );
		restore_current_blog();
		if ( ! $is_media || $is_copy || ! is_array( $map ) || ! $map ) {
			// No longer the original of a group (it left it, or it is a copy of another one now).
			return array();
		}
		foreach ( $map as $site_id => $copy_id ) {
			if ( APG_Multisite_Network::instance()->site_exists( (int) $site_id ) ) {
				$members[] = array( (int) $site_id, (int) $copy_id );
			}
		}

		return $members;
	}

	/**
	 * Where the files of an attachment are, as WordPress resolves them for its site.
	 *
	 * @param int $blog_id       Site.
	 * @param int $attachment_id Attachment.
	 * @return array relative, main (absolute path), meta, mime, all (every declared file),
	 *               main_ok and whole (every declared file on disk).
	 */
	private function files_of( $blog_id, $attachment_id ) {
		switch_to_blog( (int) $blog_id );
		wp_cache_delete( (int) $attachment_id, 'post_meta' );
		clean_post_cache( (int) $attachment_id );
		$is   = 'attachment' === get_post_type( (int) $attachment_id );
		$rel  = $is ? (string) get_post_meta( (int) $attachment_id, '_wp_attached_file', true ) : '';
		$main = $is && '' !== $rel ? (string) get_attached_file( (int) $attachment_id ) : '';
		$meta = $is ? wp_get_attachment_metadata( (int) $attachment_id ) : array();
		$mime = $is ? (string) get_post_mime_type( (int) $attachment_id ) : '';
		restore_current_blog();

		$all = '' !== $main ? array( 'main' => wp_normalize_path( $main ) ) : array();
		if ( '' !== $main && is_array( $meta ) ) {
			foreach ( isset( $meta['sizes'] ) ? (array) $meta['sizes'] : array() as $name => $size ) {
				if ( ! empty( $size['file'] ) ) {
					$all[ 'size:' . $name ] = wp_normalize_path( dirname( $main ) . '/' . $size['file'] );
				}
			}
			if ( ! empty( $meta['original_image'] ) ) {
				$all['original'] = wp_normalize_path( dirname( $main ) . '/' . $meta['original_image'] );
			}
		}

		$whole = (bool) $all;
		foreach ( $all as $path ) {
			$whole = $whole && file_exists( $path );
		}

		return array(
			'relative' => $rel,
			'main'     => isset( $all['main'] ) ? $all['main'] : '',
			'meta'     => is_array( $meta ) ? $meta : array(),
			'mime'     => $mime,
			'all'      => $all,
			'main_ok'  => isset( $all['main'] ) && file_exists( $all['main'] ),
			'whole'    => $whole,
		);
	}

	/**
	 * Whether a member could give another its files (for the count of the link check).
	 *
	 * @param int $from_blog Site of the member whose files are whole.
	 * @param int $from_id   That member.
	 * @param int $to_blog   Site of the member to repair.
	 * @param int $to_id     That member.
	 * @return bool
	 */
	private function can_repair( $from_blog, $from_id, $to_blog, $to_id ) {
		$from = $this->files_of( $from_blog, $from_id );
		$to   = $this->files_of( $to_blog, $to_id );

		return $from['whole'] && ! $to['whole'] && ( ! $to['main_ok'] || $to['main'] === $from['main'] );
	}

	/**
	 * Gives a member of a group the file names of another, and checks the result.
	 *
	 * A member whose main file is gone gets the new file (after a rename, only if it used the
	 * very file that was renamed); a member that uses the same main file but misses a size or the
	 * original image gets the sizes. A member whose main file is another one, still on disk, is
	 * never touched: it is an edited variant, not a rename. After writing, the member must use
	 * the very same file as the donor, and every value must read back as written; otherwise what
	 * it had is put back.
	 *
	 * @param int        $from_blog Site of the donor, whose files are whole.
	 * @param int        $from_id   Donor.
	 * @param int        $to_blog   Site of the member to repair.
	 * @param int        $to_id     Member.
	 * @param array|null $before    Files the donor had before a rename, or null.
	 * @return bool|string|null Null when there is nothing to do; true; or the reason it failed.
	 */
	private function repair_member( $from_blog, $from_id, $to_blog, $to_id, $before ) {
		$from = $this->files_of( $from_blog, $from_id );
		$to   = $this->files_of( $to_blog, $to_id );
		if ( ! $from['whole'] || '' === $to['relative'] ) {
			return null;
		}

		if ( $to['main_ok'] ) {
			// Its main file is there: only the sizes of that very file, never another image.
			if ( $to['main'] !== $from['main'] ) {
				return null;
			}
			/*
			 * Whole, but with other sizes, dimensions or type than the same file has now: the file
			 * was replaced under its name (Enable Media Replace), its sizes regenerated (Regenerate
			 * Thumbnails) or converted. Both show one file on disk, so they must say the same.
			 */
			if ( $to['whole'] && self::same_files( $from, $to ) ) {
				return null;
			}
			$relative = $to['relative'];
		} else {
			if ( is_array( $before ) && $to['main'] !== $before['main'] ) {
				return null; // It did not use the file that was renamed.
			}
			// The new name in its own folder of the uploads (renamers keep the folder); else the
			// name of the donor, which is only kept if it ends up in the very same file.
			$relative = ( '.' === dirname( $to['relative'] ) ? '' : dirname( $to['relative'] ) . '/' ) . wp_basename( $from['main'] );
		}

		$meta = $to['meta'];
		foreach ( array( 'sizes', 'width', 'height', 'filesize', 'original_image' ) as $key ) {
			if ( array_key_exists( $key, $from['meta'] ) ) {
				$meta[ $key ] = $from['meta'][ $key ];
			} else {
				unset( $meta[ $key ] );
			}
		}

		// The second name is only tried when the first one was put back as it was: after a
		// rollback that could not be checked, its state is not the one to start from.
		$result = $this->write_member( $to_blog, $to_id, $relative, $meta, $from['mime'], $from['main'] );
		if ( is_wp_error( $result ) && 'left' === $result->get_error_code() && ! $to['main_ok'] && $relative !== $from['relative'] ) {
			$result = $this->write_member( $to_blog, $to_id, $from['relative'], $meta, $from['mime'], $from['main'] );
		}

		return is_wp_error( $result ) ? $result->get_error_message() : $result;
	}

	/**
	 * Whether two members using the same file say the same of it: the same sizes, with the same
	 * files and dimensions, the same dimensions, original image and type. Other keys a site adds
	 * to its own metadata (the sources of an image optimizer, for example) do not count.
	 *
	 * @param array $from Files of one, from files_of().
	 * @param array $to   Files of the other.
	 * @return bool
	 */
	private static function same_files( array $from, array $to ) {
		$sign = function ( array $files ) {
			$meta  = $files['meta'];
			$sizes = array();
			foreach ( isset( $meta['sizes'] ) ? (array) $meta['sizes'] : array() as $name => $size ) {
				$sizes[ $name ] = array(
					isset( $size['file'] ) ? (string) $size['file'] : '',
					isset( $size['width'] ) ? (int) $size['width'] : 0,
					isset( $size['height'] ) ? (int) $size['height'] : 0,
				);
			}
			ksort( $sizes );

			return array(
				$sizes,
				isset( $meta['width'] ) ? (int) $meta['width'] : 0,
				isset( $meta['height'] ) ? (int) $meta['height'] : 0,
				isset( $meta['original_image'] ) ? (string) $meta['original_image'] : '',
				(string) $files['mime'],
			);
		};

		return $sign( $from ) === $sign( $to );
	}

	/**
	 * Writes the file of a member, checks it, and puts back what it had if anything is wrong.
	 *
	 * @param int    $blog_id  Site of the member.
	 * @param int    $id       Member.
	 * @param string $relative Path relative to its uploads.
	 * @param array  $meta     Metadata (its own, with the names of the donor).
	 * @param string $mime     MIME type of the donor.
	 * @param string $file     Physical file it must end up using.
	 * @return true|WP_Error True, or why it failed: 'left' when it was put back as it was,
	 *                       'broken' when what it had could not be put back either.
	 */
	private function write_member( $blog_id, $id, $relative, array $meta, $mime, $file ) {
		$meta['file'] = $relative;

		// It may run inside another following (a rename while the texts are followed): it keeps it.
		$following       = $this->following;
		$this->following = true;
		switch_to_blog( (int) $blog_id );
		$old_relative = get_post_meta( (int) $id, '_wp_attached_file', true );
		$old_meta     = get_post_meta( (int) $id, '_wp_attachment_metadata', true );
		$old_mime     = (string) get_post_mime_type( (int) $id );
		update_post_meta( (int) $id, '_wp_attached_file', wp_slash( $relative ) );
		update_post_meta( (int) $id, '_wp_attachment_metadata', wp_slash( $meta ) );
		if ( '' !== $mime && $mime !== $old_mime ) {
			// A file converted to another format (to WebP, for example) changes its type too.
			wp_update_post(
				array(
					'ID'             => (int) $id,
					'post_mime_type' => $mime,
				)
			);
		}
		restore_current_blog();

		$now = $this->files_of( $blog_id, $id );
		$ok  = $now['whole'] && $now['main'] === $file && $now['relative'] === $relative
			&& maybe_serialize( $now['meta'] ) === maybe_serialize( $meta )
			&& ( '' === $mime || $now['mime'] === $mime );
		$why = true;
		if ( ! $ok ) {
			switch_to_blog( (int) $blog_id );
			update_post_meta( (int) $id, '_wp_attached_file', wp_slash( $old_relative ) );
			update_post_meta( (int) $id, '_wp_attachment_metadata', wp_slash( $old_meta ) );
			if ( '' !== $mime && $mime !== $old_mime ) {
				wp_update_post(
					array(
						'ID'             => (int) $id,
						'post_mime_type' => $old_mime,
					)
				);
			}
			wp_cache_delete( (int) $id, 'post_meta' );
			clean_post_cache( (int) $id );
			$back = (string) get_post_meta( (int) $id, '_wp_attached_file', true ) === (string) $old_relative
				&& maybe_serialize( get_post_meta( (int) $id, '_wp_attachment_metadata', true ) ) === maybe_serialize( $old_meta )
				&& (string) get_post_mime_type( (int) $id ) === $old_mime;
			restore_current_blog();
			$why = $back ? new WP_Error( 'left', __( 'The new name did not lead this site to the same file, so it was left as it was.', 'apg-multisite-suite' ) ) : new WP_Error( 'broken', __( 'The new name could not be written and what it had could not be put back either. Run Check and repair the links.', 'apg-multisite-suite' ) );
		}
		$this->following = $following;

		return $why;
	}


	/**
	 * Takes the database lock of a group of copies, named after its original. Every change of the
	 * list of copies (replication, deletion, promotion, the tools, the cloner) is made under it,
	 * so two requests never write back each other's stale list.
	 *
	 * @param int $site_id Site of the original.
	 * @param int $id      Original.
	 * @return bool Whether it was taken within 10 seconds.
	 */
	public static function lock_group( $site_id, $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', self::group_lock_name( $site_id, $id ) ) );
		// What another request wrote while this one waited; the original of a copy may be on a
		// site already deleted, whose tables are gone.
		if ( $locked && get_site( (int) $site_id ) ) {
			switch_to_blog( (int) $site_id );
			wp_cache_delete( (int) $id, 'post_meta' );
			restore_current_blog();
		}

		return $locked;
	}

	/**
	 * Releases the lock of a group of copies.
	 *
	 * @param int $site_id Site of the original.
	 * @param int $id      Original.
	 */
	public static function unlock_group( $site_id, $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::group_lock_name( $site_id, $id ) ) );
	}

	/**
	 * Name of the lock of a group of copies.
	 *
	 * @param int $site_id Site of the original.
	 * @param int $id      Original.
	 * @return string
	 */
	private static function group_lock_name( $site_id, $id ) {
		global $wpdb;

		return $wpdb->base_prefix . 'apg_multisite_medio_' . (int) $site_id . '_' . (int) $id;
	}

	/**
	 * An attachment is deleted on its own site only (shared deletion off).
	 *
	 * A copy: its original forgets it, so the bulk replication can create it again instead of
	 * taking it for replicated. An original with copies: the first copy that still exists becomes
	 * the original of the others, so the group keeps working without the deleted one.
	 *
	 * @param int $post_id Attachment being deleted.
	 * @param int $attempt Times the group changed its original while waiting.
	 * @return bool Whether its group knows it now (false if the lock of the group was not taken).
	 */
	public function forget_deleted_copy( $post_id, $attempt = 0 ) {
		wp_cache_delete( $post_id, 'post_meta' );
		$original = get_post_meta( $post_id, 'apg_multisite_media_original_file', true );
		if ( ! is_array( $original ) || empty( $original ) ) {
			return $this->promote_successor( $post_id );
		}

		$orig_blog = (int) key( $original );
		$orig_id   = (int) current( $original );
		$this_blog = get_current_blog_id();
		if ( ! $orig_blog || ! APG_Multisite_Network::instance()->site_exists( $orig_blog ) ) {
			return true;
		}

		// Without the lock the entry stays: the replication drops entries of copies that no longer
		// exist, so for a deleted copy it is only late, never wrong.
		if ( ! self::lock_group( $orig_blog, $orig_id ) ) {
			return false;
		}
		// While this request waited, the group may have been handed on to another original: then
		// it starts again with the one it has now.
		wp_cache_delete( $post_id, 'post_meta' );
		if ( get_post_meta( $post_id, 'apg_multisite_media_original_file', true ) !== $original ) {
			self::unlock_group( $orig_blog, $orig_id );
			return $attempt < 3 ? $this->forget_deleted_copy( $post_id, $attempt + 1 ) : false;
		}
		switch_to_blog( $orig_blog );
		$copies = get_post_meta( $orig_id, 'apg_multisite_media_replication_info', true );
		if ( is_array( $copies ) && isset( $copies[ $this_blog ] ) && (int) $copies[ $this_blog ] === (int) $post_id ) {
			unset( $copies[ $this_blog ] );
			// Its last copy gone, the original is no longer shared: no empty map is left.
			$copies ? update_post_meta( $orig_id, 'apg_multisite_media_replication_info', $copies ) : delete_post_meta( $orig_id, 'apg_multisite_media_replication_info' );
		}
		// Checked, not assumed: the original no longer counts this copy.
		wp_cache_delete( $orig_id, 'post_meta' );
		$now = get_post_meta( $orig_id, 'apg_multisite_media_replication_info', true );
		restore_current_blog();
		self::unlock_group( $orig_blog, $orig_id );

		return ! ( is_array( $now ) && isset( $now[ $this_blog ] ) && (int) $now[ $this_blog ] === (int) $post_id );
	}

	/**
	 * Makes the first copy that still exists the original of the other copies. Also used by the
	 * tools of the Troubleshoot section.
	 *
	 * @param int $post_id Original being deleted.
	 * @return bool Whether its copies were handed on.
	 */
	public function promote_successor( $post_id ) {
		$site_id = get_current_blog_id();
		if ( ! self::lock_group( $site_id, $post_id ) ) {
			return false;
		}
		$done = $this->hand_on( $post_id );
		self::unlock_group( $site_id, $post_id );

		return $done;
	}

	/**
	 * Hands the copies of an original on to the first one that still exists, under the lock of
	 * its group.
	 *
	 * @param int $post_id Original.
	 * @return bool Whether the group was handed on (true when there was nothing to hand on).
	 */
	private function hand_on( $post_id ) {
		$copies = get_post_meta( $post_id, 'apg_multisite_media_replication_info', true );
		if ( ! is_array( $copies ) || empty( $copies ) ) {
			return true;
		}

		$network   = APG_Multisite_Network::instance();
		$remaining = array();
		foreach ( $copies as $site_id => $copy_id ) {
			if ( ! $network->site_exists( (int) $site_id ) ) {
				continue;
			}
			switch_to_blog( (int) $site_id );
			$exists = 'attachment' === get_post_type( (int) $copy_id );
			restore_current_blog();
			if ( $exists ) {
				$remaining[ (int) $site_id ] = (int) $copy_id;
			}
		}
		if ( empty( $remaining ) ) {
			return true;
		}

		$heir_site = (int) key( $remaining );
		$heir_id   = (int) current( $remaining );
		unset( $remaining[ $heir_site ] );

		// The heir names the group from now on: its lock is taken too, so nobody starts working
		// under the new name while the group is being handed on.
		if ( ! self::lock_group( $heir_site, $heir_id ) ) {
			return false;
		}

		switch_to_blog( $heir_site );
		// A copy uses the shared file: that is where its file is, also once it is the original.
		if ( '' === (string) get_post_meta( $heir_id, self::STORAGE_META, true ) ) {
			update_post_meta( $heir_id, self::STORAGE_META, 'shared' );
		}
		delete_post_meta( $heir_id, 'apg_multisite_media_original_file' );
		if ( $remaining ) {
			update_post_meta( $heir_id, 'apg_multisite_media_replication_info', $remaining );
		}
		restore_current_blog();

		foreach ( $remaining as $site_id => $copy_id ) {
			switch_to_blog( $site_id );
			update_post_meta( $copy_id, 'apg_multisite_media_original_file', array( $heir_site => $heir_id ) );
			restore_current_blog();
		}

		// Checked, not assumed: the heir is an original with the rest of the copies.
		switch_to_blog( $heir_site );
		wp_cache_delete( $heir_id, 'post_meta' );
		$done = '' === get_post_meta( $heir_id, 'apg_multisite_media_original_file', true ) && ( ! $remaining || get_post_meta( $heir_id, 'apg_multisite_media_replication_info', true ) == $remaining ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same map.
		restore_current_blog();
		// And every other copy names the heir as its original.
		foreach ( $remaining as $site_id => $copy_id ) {
			switch_to_blog( $site_id );
			wp_cache_delete( $copy_id, 'post_meta' );
			$points = get_post_meta( $copy_id, 'apg_multisite_media_original_file', true );
			restore_current_blog();
			$done = $done && is_array( $points ) && (int) key( $points ) === $heir_site && (int) current( $points ) === $heir_id;
		}
		self::unlock_group( $heir_site, $heir_id );

		return $done;
	}


	/**
	 * Before an attachment is deleted, remembers its files if other sites use them.
	 *
	 * Used when shared deletion is off. The post meta is gone by the time WordPress deletes the
	 * files, so the decision is taken here, while the attachment still has its replication data.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function remember_shared_files( $post_id ) {
		$this->protected_files = array();

		$is_shared = ! empty( get_post_meta( $post_id, 'apg_multisite_media_original_file', true ) )
			|| ! empty( get_post_meta( $post_id, 'apg_multisite_media_replication_info', true ) );

		if ( ! $is_shared ) {
			return;
		}

		$file = get_attached_file( $post_id );
		if ( ! $file ) {
			return;
		}

		$dir   = dirname( $file );
		$files = array( $file );

		$original = wp_get_original_image_path( $post_id );
		if ( $original ) {
			$files[] = $original;
		}

		$metadata = wp_get_attachment_metadata( $post_id );
		if ( is_array( $metadata ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[] = path_join( $dir, $size['file'] );
				}
			}
		}

		$backup_sizes = get_post_meta( $post_id, '_wp_attachment_backup_sizes', true );
		if ( is_array( $backup_sizes ) ) {
			foreach ( $backup_sizes as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[] = path_join( $dir, $size['file'] );
				}
			}
		}

		foreach ( $files as $path ) {
			$this->protected_files[ wp_normalize_path( $path ) ] = true;
		}
	}

	/**
	 * Keeps on disk the files of a shared attachment being deleted, because other sites use them.
	 *
	 * @param string $file Path of the file to delete.
	 * @return string Empty string to cancel the deletion.
	 */
	public function prevent_file_removal( $file ) {
		if ( is_string( $file ) && isset( $this->protected_files[ wp_normalize_path( $file ) ] ) ) {
			return '';
		}

		return $file;
	}

	/**
	 * Stops WordPress from deleting the shared uploads root when a site is deleted, which happens
	 * because the deleted site's upload path is that root. The site's own folder (sites/X, where
	 * its files were before sharing, or its plugins write) is removed instead.
	 *
	 * @param string $dir     Upload directory WordPress is about to remove.
	 * @param int    $blog_id Site being deleted.
	 * @return string|false
	 */
	public function prevent_uploads_removal( $dir, $blog_id = 0 ) {
		if ( empty( $dir ) ) {
			return false;
		}

		$base   = $this->get_shared_upload_base();
		$shared = untrailingslashit( wp_normalize_path( $base['basedir'] ) );

		if ( untrailingslashit( wp_normalize_path( $dir ) ) === $shared ) {
			$own = $shared . '/sites/' . (int) $blog_id;
			if ( ! $blog_id || is_main_site( $blog_id ) || ! is_dir( $own ) ) {
				return false;
			}
			$dir = $own;
		}

		return $this->empty_own_folder( (string) $dir, (int) $blog_id );
	}

	/**
	 * Empties the own folder of a site being deleted except the files that media items of other
	 * sites still use: the copies of what it uploaded before media was shared, replicated with
	 * their files where they were. Everything else goes, as WordPress would remove it.
	 *
	 * @param string $dir     Folder WordPress is about to remove.
	 * @param int    $blog_id Site being deleted.
	 * @return string|false The folder, for WordPress to remove it whole; false when it is kept.
	 */
	private function empty_own_folder( $dir, $blog_id ) {
		$folder = untrailingslashit( wp_normalize_path( $dir ) );
		$keep   = $blog_id && is_dir( $folder ) ? $this->files_used_elsewhere( $blog_id, $folder ) : array();
		if ( ! $keep ) {
			return $dir;
		}

		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			$path = wp_normalize_path( $file->getPathname() );
			if ( $file->isDir() && ! $file->isLink() ) {
				@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Only an empty folder goes; one with kept files stays.
			} elseif ( ! isset( $keep[ $path ] ) ) {
				wp_delete_file( $path );
			}
		}

		APG_Multisite_Log::add(
			$this->get_id(),
			'folder_kept',
			array(
				'status'  => 'ok',
				'blog_id' => $blog_id,
				'detail'  => array(
					'path'    => $folder,
					/* translators: %d: number of files kept. */
					'message' => sprintf( _n( 'The site was deleted, but %d file of its own folder was kept because other sites use it.', 'The site was deleted, but %d files of its own folder were kept because other sites use them.', count( $keep ), 'apg-multisite-suite' ), count( $keep ) ),
				),
			)
		);

		return false;
	}

	/**
	 * Files of a folder that the media items of the other sites use: their file, sizes, original
	 * image and backup sizes.
	 *
	 * @param int    $blog_id Site whose folder it is, left out.
	 * @param string $folder  Normalised folder, without trailing slash.
	 * @return array<string,true> Normalised path => true.
	 */
	private function files_used_elsewhere( $blog_id, $folder ) {
		global $wpdb;

		$relative = 'sites/' . (int) $blog_id . '/';
		$keep     = array();
		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			if ( (int) $blog_id === $site_id ) {
				continue;
			}
			switch_to_blog( $site_id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Once per site when a site is deleted.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND ( meta_value LIKE %s OR meta_value LIKE %s )", $wpdb->esc_like( $relative ) . '%', '%' . $wpdb->esc_like( '/' . $relative ) . '%' ) );
			foreach ( array_map( 'intval', (array) $ids ) as $id ) {
				$main = wp_normalize_path( (string) get_attached_file( $id ) );
				if ( 0 !== strpos( $main, $folder . '/' ) ) {
					continue;
				}
				$keep[ $main ] = true;
				$dir           = dirname( $main );
				$meta          = wp_get_attachment_metadata( $id );
				$sizes         = array_merge( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array(), (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true ) );
				if ( ! empty( $meta['original_image'] ) ) {
					$sizes[] = array( 'file' => $meta['original_image'] );
				}
				foreach ( $sizes as $size ) {
					if ( is_array( $size ) && ! empty( $size['file'] ) ) {
						$keep[ $dir . '/' . wp_basename( (string) $size['file'] ) ] = true;
					}
				}
			}
			restore_current_blog();
		}

		return $keep;
	}

	/**
	 * A site is being deleted, with its tables still there: its media items leave their groups
	 * as if each were deleted on its own. A copy leaves the list of its original; an original
	 * hands its copies on to one of them, so they keep a group, their texts and their files.
	 *
	 * @param WP_Site $site Site being deleted.
	 */
	public function release_site_media( $site ) {
		global $wpdb;

		if ( ! $site instanceof WP_Site ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The shared media of a site being deleted, once.
		$ids = $wpdb->get_col( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( 'apg_multisite_media_original_file', 'apg_multisite_media_replication_info' )" );
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			if ( 'attachment' === get_post_type( $id ) ) {
				$this->forget_deleted_copy( $id );
			}
		}
		restore_current_blog();
	}

	/**
	 * Adds a "Media" link to every site under My Sites in the toolbar.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Toolbar instance.
	 */
	public function add_media_library( $wp_admin_bar ) {
		if ( empty( $wp_admin_bar->user->blogs ) ) {
			return;
		}

		foreach ( (array) $wp_admin_bar->user->blogs as $blog ) {
			$blog_id = (int) $blog->userblog_id;

			if ( ! $this->user_can_upload_to( $blog_id ) ) {
				continue;
			}

			$wp_admin_bar->add_node(
				array(
					'id'     => 'blog-' . $blog_id . '-m',
					'title'  => __( 'Media', 'apg-multisite-suite' ),
					'parent' => 'blog-' . $blog_id,
					'href'   => get_admin_url( $blog_id, 'upload.php' ),
				)
			);
		}
	}

	/**
	 * Whether the current user may manage media on the given site.
	 *
	 * @param int $blog_id Site ID.
	 * @return bool
	 */
	private function user_can_upload_to( $blog_id ) {
		// Same approach as the core My Sites menu; current_user_can_for_site() needs WordPress 6.7.
		$switched = get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}

		$can = current_user_can( 'upload_files' );

		if ( $switched ) {
			restore_current_blog();
		}

		return $can;
	}
}
