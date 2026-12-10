<?php
/**
 * Screen of the packages: export, import and the list of packages.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The "Export and import" tab of the network, and the same tools on the screen of a single
 * installation. Exporting and importing one site work in every version.
 *
 * Every long task runs in the progress dialog of the plugin, a batch per request: making a
 * package, getting one (an upload in pieces, a file of the server or a link) and unpacking it, and
 * importing it. Once unpacked, the screen shows its sites and where each one can go.
 */
final class APG_Multisite_Package_Admin {

	/**
	 * AJAX actions, and nonce actions.
	 */
	const EXPORT_ACTION  = 'apg_multisite_paquete_exportar';
	const PREPARE_ACTION = 'apg_multisite_paquete_preparar';
	const UPLOAD_ACTION  = 'apg_multisite_paquete_subir';
	const IMPORT_ACTION  = 'apg_multisite_paquete_importar';
	const DELETE_ACTION  = 'apg_multisite_paquete_borrar';
	const DOWNLOAD       = 'apg_multisite_paquete_descargar';
	const LINK_ACTION    = 'apg_multisite_paquete_enlace';

	/**
	 * Site transient, followed by the ID of an unpacking, with the download links to revoke once
	 * its import ends well.
	 */
	const REVOKE = 'apg_multisite_revocar_';

	/**
	 * Folder, inside that of the packages, of the files received before they are unpacked.
	 */
	const INCOMING = 'entrada';

	/**
	 * Bytes of a piece of an upload, and of a request of a download.
	 */
	const PIECE = 4194304;

	/**
	 * Registers the hooks.
	 */
	public static function boot() {
		foreach ( array(
			self::EXPORT_ACTION  => 'ajax_export',
			self::PREPARE_ACTION => 'ajax_prepare',
			self::UPLOAD_ACTION  => 'ajax_upload',
			self::IMPORT_ACTION  => 'ajax_import',
			self::DELETE_ACTION  => 'ajax_delete',
		) as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
		add_action( 'admin_post_' . self::DOWNLOAD, array( __CLASS__, 'download' ) );
	}

	/**
	 * Loads the script of the screen.
	 */
	public static function enqueue() {
		APG_Multisite_Settings::enqueue_process_script();
		APG_Multisite_Settings::enqueue_selectwoo();
		wp_enqueue_script( 'apg-multisite-paquetes', APG_MULTISITE_URL . 'assets/js/paquetes.js', array( 'jquery', APG_Multisite_Settings::PROCESS_HANDLE ), apg_multisite_version_de( 'assets/js/paquetes.js' ), true );
		wp_localize_script(
			'apg-multisite-paquetes',
			'apg_multisite_paquetes',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'action'   => self::UPLOAD_ACTION,
				'nonce'    => wp_create_nonce( self::UPLOAD_ACTION ),
				'piece'    => self::PIECE,
				/* translators: %s: percentage. */
				'progress' => __( 'Uploading the package: %s', 'apg-multisite-suite' ),
				'uploaded' => __( 'The package has been uploaded. Prepare it to see what it carries.', 'apg-multisite-suite' ),
				'failed'   => __( 'The package could not be uploaded:', 'apg-multisite-suite' ),
			)
		);
	}

	/*
	 * ---------------------------------------------------------------------------------------------
	 * Screen.
	 * ---------------------------------------------------------------------------------------------
	 */

	/**
	 * Outputs the screen.
	 */
	public static function render() {
		if ( ! current_user_can( APG_Multisite_Package::capability() ) ) {
			return;
		}
		$all     = APG_Multisite_Package::all();
		$pending = array_filter(
			$all,
			function ( $state ) {
				return 'unpack' === $state['type'] && 'complete' === $state['status'] && ! APG_Multisite_Importer::state( $state['id'] );
			}
		);
		$intro = is_multisite() ? __( 'Move a site between installations: export a site of this network with its content, users and files, and import here a site of another network or a single website, as a new site or over an existing one.', 'apg-multisite-suite' ) : __( 'Take this website elsewhere or bring one here: export it with its content, users and files, or replace it with a site of a package, from another single website or from a network.', 'apg-multisite-suite' );
		?>
		<div class="apg-multisite-packages" id="apg-multisite-paquetes">
			<h2><?php esc_html_e( 'Export and import sites', 'apg-multisite-suite' ); ?></h2>
			<p><?php echo esc_html( $intro ); ?></p>
			<?php
			foreach ( $pending as $state ) {
				self::render_import_form( $state['id'] );
			}
			self::render_export();
			self::render_prepare();
			self::render_list( $all );
			?>
		</div>
		<?php
	}

	/**
	 * Outputs the export form.
	 */
	private static function render_export() {
		?>
		<h3><?php esc_html_e( 'Export', 'apg-multisite-suite' ); ?></h3>
		<?php
		// One site per package; several, or the whole network, with the Pro version and its license.
		$many        = false;
		$label       = __( 'Site', 'apg-multisite-suite' );
		$placeholder = '';
		$help        = __( 'The package carries the site with its users, and nothing of the other sites.', 'apg-multisite-suite' );
		?>
		<table class="form-table apg-multisite-table" role="presentation">
			<?php if ( is_multisite() ) : ?>
				<tr>
					<th scope="row"><label for="apg_multisite_paquete_sitios"><?php echo esc_html( $label ); ?></label></th>
					<td>
						<select id="apg_multisite_paquete_sitios" class="apg-multisite-select"<?php echo $many ? ' multiple="multiple" data-placeholder="' . esc_attr( $placeholder ) . '"' : ''; ?>>
							<?php foreach ( get_sites( array( 'number' => 0 ) ) as $site ) : ?>
								<option value="<?php echo esc_attr( (string) $site->blog_id ); ?>"><?php echo esc_html( self::site_label( (int) $site->blog_id ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php echo esc_html( $help ); ?></p>
					</td>
				</tr>
			<?php endif; ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Files', 'apg-multisite-suite' ); ?></th>
				<td><label><input type="checkbox" id="apg_multisite_paquete_ficheros" checked="checked" /> <?php esc_html_e( 'Include the uploaded files', 'apg-multisite-suite' ); ?></label></td>
			</tr>
			<?php if ( is_multisite() ) : ?>
				<tr>
					<th scope="row"><label for="apg_multisite_paquete_despues"><?php esc_html_e( 'After exporting', 'apg-multisite-suite' ); ?></label></th>
					<td>
						<select id="apg_multisite_paquete_despues" class="apg-multisite-select">
							<option value="keep"><?php esc_html_e( 'Leave the sites in the network', 'apg-multisite-suite' ); ?></option>
							<option value="archive"><?php esc_html_e( 'Archive them in the network', 'apg-multisite-suite' ); ?></option>
							<option value="delete"><?php esc_html_e( 'Delete them from the network', 'apg-multisite-suite' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'To take the sites out of this network once they are in the package: an archived site can be brought back from Sites; a deleted one only by importing the package. It happens only when the package is finished and checked, and never to the main site. Download the package before deleting anything.', 'apg-multisite-suite' ); ?></p>
					</td>
				</tr>
			<?php endif; ?>
		</table>
		<p class="submit">
			<?php
			APG_Multisite_Settings::render_process_button(
				__( 'Make the package', 'apg-multisite-suite' ),
				self::EXPORT_ACTION,
				__( 'Making the package', 'apg-multisite-suite' ),
				array( 'apg_multisite_paquete_sitios', 'apg_multisite_paquete_ficheros', 'apg_multisite_paquete_despues' ),
				is_multisite() ? __( 'If you chose to archive or delete the sites, they leave this network as soon as the package is finished. Go on?', 'apg-multisite-suite' ) : ''
			);
			?>
		</p>
		<?php
	}

	/**
	 * Outputs the form that gets a package ready to import.
	 */
	private static function render_prepare() {
		// Packages of this plugin; the backups of other plugins, with the Pro version.
		$accept    = '.tar';
		$several   = false;
		$path_help = __( 'Full path of a package uploaded by FTP, inside the folder of WordPress or the one that holds it. It is read where it is.', 'apg-multisite-suite' );
		$link_help = __( 'Address that downloads the package directly, such as a cloud storage link. It is downloaded in pieces.', 'apg-multisite-suite' );
		?>
		<h3><?php esc_html_e( 'Import', 'apg-multisite-suite' ); ?></h3>
		<p><?php esc_html_e( 'First the package is unpacked, aside: nothing of this website changes. Then you choose where each of its sites goes.', 'apg-multisite-suite' ); ?></p>
		<?php
		?>
		<table class="form-table apg-multisite-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Package', 'apg-multisite-suite' ); ?></th>
				<td>
					<fieldset id="apg_multisite_paquete_origen">
						<legend class="screen-reader-text"><?php esc_html_e( 'Package', 'apg-multisite-suite' ); ?></legend>
						<p><label><input type="radio" name="apg_multisite_paquete_origen" id="apg_multisite_paquete_origen_subida" value="upload" checked="checked" /> <?php esc_html_e( 'Upload it from your computer', 'apg-multisite-suite' ); ?></label></p>
						<p class="apg-multisite-paquete-campo" data-origen="upload">
							<label for="apg_multisite_paquete_fichero" class="screen-reader-text"><?php esc_html_e( 'Package file', 'apg-multisite-suite' ); ?></label>
							<input type="file" id="apg_multisite_paquete_fichero"<?php echo $several ? ' multiple="multiple"' : ''; ?> accept="<?php echo esc_attr( $accept ); ?>" />
							<input type="hidden" id="apg_multisite_paquete_subida" value="" />
							<span class="description" id="apg_multisite_paquete_estado"></span>
						</p>
						<p><label><input type="radio" name="apg_multisite_paquete_origen" id="apg_multisite_paquete_origen_servidor" value="server" /> <?php esc_html_e( 'A file on this server', 'apg-multisite-suite' ); ?></label></p>
						<p class="apg-multisite-paquete-campo" data-origen="server" hidden="hidden">
							<label for="apg_multisite_paquete_ruta" class="screen-reader-text"><?php esc_html_e( 'Path of the package on this server', 'apg-multisite-suite' ); ?></label>
							<input type="text" id="apg_multisite_paquete_ruta" class="large-text code" placeholder="<?php echo esc_attr( trailingslashit( dirname( untrailingslashit( ABSPATH ) ) ) . 'package.tar' ); ?>" />
							<br /><span class="description"><?php echo esc_html( $path_help ); ?></span>
						</p>
						<p><label><input type="radio" name="apg_multisite_paquete_origen" id="apg_multisite_paquete_origen_enlace" value="url" /> <?php esc_html_e( 'A link', 'apg-multisite-suite' ); ?></label></p>
						<p class="apg-multisite-paquete-campo" data-origen="url" hidden="hidden">
							<label for="apg_multisite_paquete_enlace" class="screen-reader-text"><?php esc_html_e( 'Link of the package', 'apg-multisite-suite' ); ?></label>
							<input type="text" id="apg_multisite_paquete_enlace" class="large-text code" placeholder="https://" />
							<br /><span class="description"><?php echo esc_html( $link_help ); ?></span>
						</p>
					</fieldset>
				</td>
			</tr>
		</table>
		<p class="submit">
			<?php
			APG_Multisite_Settings::render_process_button(
				__( 'Prepare the package', 'apg-multisite-suite' ),
				self::PREPARE_ACTION,
				__( 'Preparing the package', 'apg-multisite-suite' ),
				array( 'apg_multisite_paquete_origen_subida', 'apg_multisite_paquete_origen_servidor', 'apg_multisite_paquete_origen_enlace', 'apg_multisite_paquete_subida', 'apg_multisite_paquete_ruta', 'apg_multisite_paquete_enlace' )
			);
			?>
		</p>
		<?php
	}

	/**
	 * Outputs where each site of an unpacked package can go, and the button that imports it.
	 *
	 * @param string $id ID of the unpacking.
	 */
	private static function render_import_form( $id ) {
		$manifest = APG_Multisite_Package::manifest( $id );
		if ( ! $manifest ) {
			return;
		}
		$field  = 'apg_multisite_imp_' . md5( $id );
		$fields = array( $field . '_id' );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="notice notice-info inline apg-multisite-paquete-listo">
			<h3>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: address of the source, 2: date of the package. */
						__( 'Package of %1$s, made on %2$s, ready to import', 'apg-multisite-suite' ),
						(string) $manifest['source']['url'],
						wp_date( $format, (int) strtotime( (string) $manifest['created'] ) )
					)
				);
				?>
			</h3>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of users, 2: number of files, 3: their size. */
						__( 'It carries %1$s and %2$s (%3$s).', 'apg-multisite-suite' ),
						/* translators: %s: number of users. */
						sprintf( _n( '%s user', '%s users', (int) $manifest['users'], 'apg-multisite-suite' ), number_format_i18n( (int) $manifest['users'] ) ),
						/* translators: %s: number of files. */
						sprintf( _n( '%s file', '%s files', (int) $manifest['files']['total'], 'apg-multisite-suite' ), number_format_i18n( (int) $manifest['files']['total'] ) ),
						size_format( (int) $manifest['files']['bytes'] )
					)
				);
				?>
			</p>
			<input type="hidden" id="<?php echo esc_attr( $field . '_id' ); ?>" value="<?php echo esc_attr( $id ); ?>" />
			<?php
			// The free version imports one site of the package, and makes no backup first.
			$one     = true;
			$confirm = __( 'The site of the package is going to be imported. A site that is replaced loses what it has for good: no backup is made. Go on?', 'apg-multisite-suite' );
			if ( $one ) :
				?>
				<p><strong><?php esc_html_e( 'No backup is made before the import.', 'apg-multisite-suite' ); ?></strong> <?php esc_html_e( 'A site imported over an existing one replaces its content, users and settings for good. Back up the database and the uploads first, with your hosting or a backup plugin, if you may want to go back. Choose one site of the package each time.', 'apg-multisite-suite' ); ?></p>
				<?php
			endif;
			?>
			<table class="widefat striped apg-multisite-paquete-sitios">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Site of the package', 'apg-multisite-suite' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Where it goes', 'apg-multisite-suite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $manifest['sites'] as $n => $site ) :
						$site_id  = (int) $site['id'];
						$mode     = $field . '_modo_' . $site_id;
						$fields[] = $mode;
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( (string) $site['title'] ); ?></strong><br />
								<span class="description"><?php echo esc_html( (string) $site['home'] . ' · ' . (string) $site['locale'] ); ?></span>
							</td>
							<td>
								<?php if ( is_multisite() ) : ?>
									<?php
									$path     = $field . '_ruta_' . $site_id;
									$fields[] = $path;
									?>
									<select id="<?php echo esc_attr( $mode ); ?>" class="apg-multisite-select apg-multisite-paquete-modo">
										<option value=""><?php esc_html_e( 'Do not import', 'apg-multisite-suite' ); ?></option>
										<option value="new"<?php selected( ! $one || 0 === $n ); ?>><?php esc_html_e( 'A new site', 'apg-multisite-suite' ); ?></option>
										<?php foreach ( get_sites( array( 'number' => 0 ) ) as $target ) : ?>
											<?php if ( ! is_main_site( (int) $target->blog_id ) ) : ?>
												<option value="<?php echo esc_attr( 'replace:' . (int) $target->blog_id ); ?>">
													<?php
													/* translators: %s: site. */
													echo esc_html( sprintf( __( 'Over %s', 'apg-multisite-suite' ), self::site_label( (int) $target->blog_id ) ) );
													?>
												</option>
											<?php endif; ?>
										<?php endforeach; ?>
									</select>
									<p class="apg-multisite-paquete-ruta">
										<label>
											<?php echo esc_html( is_subdomain_install() ? __( 'Subdomain or domain of the new site', 'apg-multisite-suite' ) : __( 'Address of the new site', 'apg-multisite-suite' ) ); ?>
											<input type="text" id="<?php echo esc_attr( $path ); ?>" class="regular-text code" value="<?php echo esc_attr( self::suggested_path( $site ) ); ?>" />
										</label>
									</p>
								<?php else : ?>
									<label><input type="radio" name="<?php echo esc_attr( $field . '_sitio' ); ?>" id="<?php echo esc_attr( $mode ); ?>" value="<?php echo esc_attr( (string) $site_id ); ?>" <?php checked( 0, $n ); ?> /> <?php esc_html_e( 'Over this website', 'apg-multisite-suite' ); ?></label>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="submit">
				<?php
				APG_Multisite_Settings::render_process_button(
					__( 'Import', 'apg-multisite-suite' ),
					self::IMPORT_ACTION,
					__( 'Importing the package', 'apg-multisite-suite' ),
					$fields,
					$confirm
				);
				echo ' ';
				self::render_delete_button( $id, __( 'Discard', 'apg-multisite-suite' ) );
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Address suggested for a new site: the path of the source, or its name.
	 *
	 * @param array $site Site of the manifest.
	 * @return string
	 */
	private static function suggested_path( array $site ) {
		$path = trim( (string) $site['path'], '/' );
		if ( '' === $path ) {
			$path = sanitize_title( (string) $site['title'] );
		}
		if ( is_subdomain_install() ) {
			return sanitize_title( $path ) . '.' . preg_replace( '|^www\.|', '', get_network()->domain );
		}

		return $path;
	}

	/**
	 * Outputs the list of packages.
	 *
	 * @param array $all Packages and unpackings.
	 */
	private static function render_list( array $all ) {
		$exports = array_filter(
			$all,
			function ( $state ) {
				return 'export' === $state['type'];
			}
		);
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$labels  = array(
			'complete' => __( 'Complete', 'apg-multisite-suite' ),
			'running'  => __( 'Unfinished', 'apg-multisite-suite' ),
			'failed'   => __( 'Failed', 'apg-multisite-suite' ),
		);
		?>
		<h3><?php esc_html_e( 'Packages on this server', 'apg-multisite-suite' ); ?></h3>
		<p class="description">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: 1: number of days, 2: folder. */
					_n( 'They are kept %1$d day in %2$s, closed to the web: they hold the users of the website. Download them to keep them.', 'They are kept %1$d days in %2$s, closed to the web: they hold the users of the website. Download them to keep them.', APG_Multisite_Package::KEEP_DAYS, 'apg-multisite-suite' ),
					APG_Multisite_Package::KEEP_DAYS,
					'<code>wp-content/apg-multisite-paquetes</code>'
				),
				array( 'code' => array() )
			);
			?>
		</p>
		<?php
		$rows = array();
		foreach ( $exports as $id => $state ) {
			$status = esc_html( isset( $labels[ $state['status'] ] ) ? $labels[ $state['status'] ] : $state['status'] );
			if ( '' !== (string) $state['message'] ) {
				$status .= '<br /><span class="description">' . esc_html( $state['message'] ) . '</span>';
			}

			ob_start();
			if ( 'complete' === $state['status'] ) {
				echo '<a class="button" href="' . esc_url( self::download_url( $id ) ) . '">' . esc_html__( 'Download', 'apg-multisite-suite' ) . '</a> ';
			}
			self::render_delete_button( $id, __( 'Delete', 'apg-multisite-suite' ) );

			$rows[] = array(
				'date'    => esc_html( wp_date( $format, (int) $state['created'] ) ),
				'package' => '<code>' . esc_html( (string) $state['name'] ) . '</code>',
				'size'    => esc_html( size_format( (int) $state['bytes'] ) ),
				'status'  => $status,
				'actions' => ob_get_clean(),
				'_sort'   => array(
					'date'    => (int) $state['created'],
					'package' => (string) $state['name'],
					'size'    => (int) $state['bytes'],
				),
			);
		}

		require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-list-table.php';
		APG_Multisite_List_Table::show(
			array(
				'id'       => 'apg-multisite-packages-list',
				'columns'  => array(
					'date'    => __( 'Date', 'apg-multisite-suite' ),
					'package' => __( 'Package', 'apg-multisite-suite' ),
					'size'    => __( 'Size', 'apg-multisite-suite' ),
					'status'  => __( 'Status', 'apg-multisite-suite' ),
					'actions' => __( 'Actions', 'apg-multisite-suite' ),
				),
				'rows'     => $rows,
				'no_items' => __( 'There are no packages yet.', 'apg-multisite-suite' ),
				'sortable' => array(
					'date'    => true,
					'package' => false,
					'size'    => true,
				),
			)
		);
	}

	/**
	 * Outputs the button that deletes a package or discards an unpacking.
	 *
	 * @param string $id    ID.
	 * @param string $label Label.
	 */
	private static function render_delete_button( $id, $label ) {
		$field = 'apg_multisite_paquete_borrar_' . md5( $id );
		echo '<input type="hidden" id="' . esc_attr( $field ) . '" value="' . esc_attr( $id ) . '" />';
		APG_Multisite_Settings::render_process_button(
			$label,
			self::DELETE_ACTION,
			$label,
			array( $field ),
			__( 'This package, and what was unpacked from it, are going to be deleted for good. Go on?', 'apg-multisite-suite' ),
			array(
				'secondary' => true,
				'delete'    => true,
			)
		);
	}

	/**
	 * Name of a site of this network in the lists.
	 *
	 * @param int $site Site.
	 * @return string
	 */
	private static function site_label( $site ) {
		return APG_Multisite_Network::instance()->get_site_label( (int) $site );
	}

	/**
	 * Address that downloads a package.
	 *
	 * @param string $id ID.
	 * @return string
	 */
	private static function download_url( $id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => self::DOWNLOAD,
					'paquete' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			self::DOWNLOAD . $id
		);
	}

	/*
	 * ---------------------------------------------------------------------------------------------
	 * Requests.
	 * ---------------------------------------------------------------------------------------------
	 */

	/**
	 * Checks a request: who asks and its nonce. Exporting and importing one site work without a
	 * license.
	 *
	 * @param string $action Nonce action.
	 */
	private static function check( $action ) {
		APG_Multisite_Settings::check_ajax_request( $action, APG_Multisite_Package::capability(), false );
	}

	/**
	 * A text field of the request.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function field( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check() before any field is read.
		return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
	}

	/**
	 * Sends the error of a request and stops.
	 *
	 * @param string $message Message.
	 */
	private static function fail( $message ) {
		wp_send_json_error(
			array(
				'code'    => 'package',
				'message' => $message,
			),
			400
		);
	}

	/**
	 * Sends the progress of a step.
	 *
	 * @param string $state   State the dialog sends back.
	 * @param array  $result  done, total, remaining and step.
	 * @param string $message Message when it ends.
	 * @param string $link    Link shown apart, with its Copy button, when it ends.
	 */
	private static function progress( $state, array $result, $message = '', $link = '' ) {
		if ( 'busy' === $result['error'] ) {
			wp_send_json_success(
				array(
					'busy'  => true,
					'state' => $state,
				)
			);
		}
		wp_send_json_success(
			array(
				'total'     => (int) $result['total'],
				'remaining' => $result['done'] ? 0 : max( 1, (int) $result['remaining'] ),
				'step'      => (string) $result['step'],
				// A new state every time: the dialog takes a state that does not change, with the
				// same work left, for a step that did nothing.
				'state'     => $state . ':' . uniqid(),
				'message'   => $result['done'] ? $message : '',
				'link'      => $result['done'] ? $link : '',
			)
		);
	}

	/**
	 * Makes a package. AJAX, in batches.
	 */
	public static function ajax_export() {
		self::check( self::EXPORT_ACTION );
		$id = (string) strtok( self::field( 'state' ), ':' );
		if ( '' === $id ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check().
			$sites = isset( $_POST['apg_multisite_paquete_sitios'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['apg_multisite_paquete_sitios'] ) ) : array();
			$id    = APG_Multisite_Package::start_export(
				$sites,
				array(
					'files' => 'yes' === self::field( 'apg_multisite_paquete_ficheros' ),
					'after' => self::field( 'apg_multisite_paquete_despues' ),
				)
			);
			if ( is_wp_error( $id ) ) {
				self::fail( $id->get_error_message() );
			}
		}
		if ( ! APG_Multisite_Backup::valid_id( $id ) ) {
			self::fail( __( 'That package does not exist.', 'apg-multisite-suite' ) );
		}
		$result = APG_Multisite_Package::export_step( $id );
		if ( '' !== $result['error'] && 'busy' !== $result['error'] ) {
			self::fail( __( 'The package could not be made:', 'apg-multisite-suite' ) . ' ' . $result['error'] );
		}
		$result['step'] = self::step_label( $result['step'] );
		$message        = __( 'The package is ready: download it from the list.', 'apg-multisite-suite' );
		$state          = $result['done'] ? APG_Multisite_Package::state( $id ) : null;
		if ( $state && ! empty( $state['left'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of sites. */
				'delete' === $state['after'] ? _n( '%s site has been deleted from the network.', '%s sites have been deleted from the network.', count( $state['left'] ), 'apg-multisite-suite' ) : _n( '%s site has been archived in the network.', '%s sites have been archived in the network.', count( $state['left'] ), 'apg-multisite-suite' ),
				number_format_i18n( count( $state['left'] ) )
			);
		} elseif ( $state && '' !== (string) $state['message'] ) {
			$message .= ' ' . $state['message'];
		}
		self::progress( $id, $result, $message );
	}

	/**
	 * What a step is doing, for the dialog.
	 *
	 * @param string $step Step.
	 * @return string
	 */
	private static function step_label( $step ) {
		switch ( $step ) {
			case '':
				return '';
			case 'files':
				return __( 'Copying the files', 'apg-multisite-suite' );
			case 'manifest':
				return __( 'Closing the package', 'apg-multisite-suite' );
			case 'download':
				return __( 'Downloading the package', 'apg-multisite-suite' );
			case 'create':
				return __( 'Creating the sites', 'apg-multisite-suite' );
			case 'users':
				return __( 'Merging the users', 'apg-multisite-suite' );
			case 'prepare':
			case 'replace':
				return __( 'Adapting the content to its new address', 'apg-multisite-suite' );
			case 'place':
				return __( 'Putting the sites in place', 'apg-multisite-suite' );
			case 'links':
				return __( 'Linking the translations', 'apg-multisite-suite' );
			case 'finish':
				return __( 'Finishing', 'apg-multisite-suite' );
		}
		/* translators: %s: database table. */
		return sprintf( __( 'Copying the table %s', 'apg-multisite-suite' ), $step );
	}

	/**
	 * Folder of the files received before they are unpacked.
	 *
	 * @return string
	 */
	public static function incoming() {
		return APG_Multisite_Package::root() . '/' . self::INCOMING;
	}

	/**
	 * Receives a piece of an upload. AJAX, called by assets/js/paquetes.js before the package is
	 * prepared: one piece per request, so the limits of the server for an upload do not apply.
	 */
	public static function ajax_upload() {
		self::check( self::UPLOAD_ACTION );
		$token  = self::field( 'token' );
		$offset = (int) self::field( 'offset' );
		if ( ! preg_match( '/^[a-z0-9]{24}$/', $token ) || ! isset( $_FILES['piece']['tmp_name'] ) || ! is_uploaded_file( $_FILES['piece']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- A path given by PHP itself, checked with is_uploaded_file(); nonce verified by check().
			self::fail( __( 'The package could not be uploaded.', 'apg-multisite-suite' ) );
		}
		if ( ! wp_mkdir_p( self::incoming() ) || ! APG_Multisite_Package::root_ready() ) {
			self::fail( __( 'The folder of the packages cannot be created in wp-content. Give the web server permission to write there.', 'apg-multisite-suite' ) );
		}
		$file = self::incoming() . '/' . $token . '.part';
		$size = file_exists( $file ) ? (int) filesize( $file ) : 0;
		// The pieces go in order, each one where the last ended: a repeated piece is not added twice.
		if ( $offset !== $size ) {
			wp_send_json_success( array( 'size' => $size ) );
		}
		$in  = fopen( $_FILES['piece']['tmp_name'], 'rb' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.Security.NonceVerification.Missing -- Checked above.
		$out = fopen( $file, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The package being received.
		if ( ! $in || ! $out ) {
			self::fail( __( 'The package could not be uploaded: the disk may be full.', 'apg-multisite-suite' ) );
		}
		stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		clearstatcache( true, $file );

		wp_send_json_success( array( 'size' => (int) filesize( $file ) ) );
	}

	/**
	 * Gets a package ready: received in pieces, read where it is or downloaded, then unpacked.
	 * AJAX, in batches.
	 */
	public static function ajax_prepare() {
		self::check( self::PREPARE_ACTION );
		$state = self::field( 'state' );
		$id    = (string) strtok( $state, ':' );

		// Unpacking.
		if ( APG_Multisite_Backup::valid_id( $id ) ) {
			$result = APG_Multisite_Package::unpack_step( $id );
			if ( '' !== $result['error'] && 'busy' !== $result['error'] ) {
				self::fail( __( 'The package could not be unpacked:', 'apg-multisite-suite' ) . ' ' . $result['error'] );
			}
			$result['step'] = '' !== $result['step'] ? __( 'Unpacking', 'apg-multisite-suite' ) . ' · ' . $result['step'] : '';
			self::progress( $id, $result, __( 'The package is unpacked: choose where its sites go.', 'apg-multisite-suite' ) );
		}

		// Downloading, a piece per request, one link after the other: "d:{token}.{token}…".
		if ( 'd' === $id ) {
			$tokens = array_filter( explode( '.', (string) strtok( ':' ) ) );
			$paths  = array();
			foreach ( $tokens as $number => $token ) {
				// The state comes back from the browser: a token is checked before it names a file.
				if ( ! preg_match( '/^[a-z0-9]{24}$/', $token ) ) {
					self::fail( __( 'The package could not be downloaded.', 'apg-multisite-suite' ) );
				}
				$paths[] = self::incoming() . '/' . $token . '.tar';
				if ( file_exists( self::incoming() . '/' . $token . '.tar' ) ) {
					continue;
				}
				$done = self::download_piece( $token );
				if ( is_wp_error( $done ) ) {
					self::fail( $done->get_error_message() );
				}
				if ( true !== $done ) {
					self::progress(
						'd:' . implode( '.', $tokens ),
						array(
							'done'      => false,
							'total'     => max( 2, (int) $done['total'] ),
							'remaining' => max( 1, (int) $done['total'] - (int) $done['size'] ),
							/* translators: 1: number of the link, 2: number of links. */
							'step'      => count( $tokens ) > 1 ? sprintf( __( 'Downloading the package (%1$s of %2$s)', 'apg-multisite-suite' ), $number + 1, count( $tokens ) ) : self::step_label( 'download' ),
							'error'     => '',
						)
					);
				}
			}
			$revoke = array();
			self::start_unpacking( $paths, array_filter( $revoke ) );
		}

		// The first request: where the package is.
		if ( 'yes' === self::field( 'apg_multisite_paquete_origen_servidor' ) ) {
			$paths = array();
			foreach ( array_filter( array_map( 'trim', explode( ',', self::field( 'apg_multisite_paquete_ruta' ) ) ) ) as $given ) {
				$path = self::server_file( $given );
				if ( is_wp_error( $path ) ) {
					self::fail( $path->get_error_message() );
				}
				$paths[] = $path;
			}
			if ( ! $paths ) {
				self::fail( __( 'That file does not exist, cannot be read or is outside the folder of WordPress and the one that holds it.', 'apg-multisite-suite' ) );
			}
			self::start_unpacking( $paths );
		}
		if ( 'yes' === self::field( 'apg_multisite_paquete_origen_enlace' ) ) {
			// Several links of the same backup (UpdraftPlus), separated by commas or spaces.
			$tokens = array();
			foreach ( preg_split( '/[\s,]+/', self::field( 'apg_multisite_paquete_enlace' ), -1, PREG_SPLIT_NO_EMPTY ) as $given ) {
				$url = esc_url_raw( $given, array( 'http', 'https' ) );
				if ( '' === $url ) {
					self::fail( __( 'Write the address of the package.', 'apg-multisite-suite' ) );
				}
				$token = strtolower( wp_generate_password( 24, false ) );
				if ( ! wp_mkdir_p( self::incoming() ) || ! APG_Multisite_Package::root_ready() || false === file_put_contents( self::incoming() . '/' . $token . '.url', $url ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Address of a download of the plugin.
					self::fail( __( 'The folder of the packages cannot be created in wp-content. Give the web server permission to write there.', 'apg-multisite-suite' ) );
				}
				$tokens[] = $token;
			}
			if ( ! $tokens ) {
				self::fail( __( 'Write the address of the package.', 'apg-multisite-suite' ) );
			}
			self::progress(
				'd:' . implode( '.', $tokens ),
				array(
					'done'      => false,
					'total'     => 2,
					'remaining' => 2,
					'step'      => self::step_label( 'download' ),
					'error'     => '',
				)
			);
		}
		$paths = array();
		foreach ( array_filter( explode( ',', self::field( 'apg_multisite_paquete_subida' ) ) ) as $token ) {
			$file = preg_match( '/^[a-z0-9]{24}$/', $token ) ? self::incoming() . '/' . $token . '.part' : '';
			if ( '' === $file || ! file_exists( $file ) ) {
				self::fail( __( 'Choose the package to upload first, and wait until it is uploaded.', 'apg-multisite-suite' ) );
			}
			// What it is is read from its content, never from its name.
			rename( $file, self::incoming() . '/' . $token . '.recibido' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The package received.
			$paths[] = self::incoming() . '/' . $token . '.recibido';
		}
		if ( ! $paths ) {
			self::fail( __( 'Choose the package to upload first, and wait until it is uploaded.', 'apg-multisite-suite' ) );
		}
		self::start_unpacking( $paths );
	}

	/**
	 * Starts the unpacking of a package and sends the first progress.
	 *
	 * @param string|string[] $paths  Package, or the files of a backup of another plugin.
	 * @param string[]        $revoke Download links of this plugin it came from, revoked when the
	 *                                import ends well (see revoke_links()).
	 */
	private static function start_unpacking( $paths, array $revoke = array() ) {
		$id = APG_Multisite_Package::start_unpack( $paths );
		if ( is_wp_error( $id ) ) {
			// A file received for nothing goes.
			foreach ( (array) $paths as $path ) {
				if ( 0 === strpos( $path, self::incoming() . '/' ) ) {
					wp_delete_file( $path );
				}
			}
			self::fail( $id->get_error_message() );
		}
		self::progress(
			$id,
			array(
				'done'      => false,
				'total'     => 2,
				'remaining' => 2,
				'step'      => __( 'Unpacking', 'apg-multisite-suite' ),
				'error'     => '',
			)
		);
	}

	/**
	 * A package given by its path on the server: a readable file inside the folder of WordPress or
	 * the one that holds it.
	 *
	 * @param string $path Path.
	 * @return string|WP_Error Real path.
	 */
	private static function server_file( $path ) {
		$real  = '' !== $path ? realpath( $path ) : false;
		$scope = realpath( dirname( untrailingslashit( ABSPATH ) ) );
		if ( false === $real || false === $scope || 0 !== strpos( $real, $scope . DIRECTORY_SEPARATOR ) || ! is_file( $real ) || ! is_readable( $real ) ) {
			return new WP_Error( 'path', __( 'That file does not exist, cannot be read or is outside the folder of WordPress and the one that holds it.', 'apg-multisite-suite' ) );
		}

		return $real;
	}

	/**
	 * Downloads the next piece of a package given by a link, asking for a range of bytes; a server
	 * that does not give ranges sends it whole, in one request.
	 *
	 * @param string $token Download.
	 * @return array|true|WP_Error size and total so far; true when it is complete.
	 */
	private static function download_piece( $token ) {
		if ( ! preg_match( '/^[a-z0-9]{24}$/', $token ) ) {
			return new WP_Error( 'token', __( 'The package could not be downloaded.', 'apg-multisite-suite' ) );
		}
		$base = self::incoming() . '/' . $token;
		$url  = file_exists( $base . '.url' ) ? (string) file_get_contents( $base . '.url' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of the plugin.
		if ( '' === $url ) {
			return new WP_Error( 'token', __( 'The package could not be downloaded.', 'apg-multisite-suite' ) );
		}
		$size  = file_exists( $base . '.part' ) ? (int) filesize( $base . '.part' ) : 0;
		$piece = $base . '.piece';

		/*
		 * What it may still download: what the disk has, keeping room to unpack, and never more than
		 * the biggest package accepted. A server that ignores the range sends the whole file in one
		 * answer, so the answer is limited too, not only the total.
		 */
		$room = self::download_room( $size ) - $size;
		if ( $room < self::PIECE ) {
			wp_delete_file( $piece );
			return new WP_Error( 'download', __( 'The package could not be downloaded: it is bigger than the space left on the disk or than the biggest package accepted.', 'apg-multisite-suite' ) );
		}
		@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Long step; some hosts forbid raising the limit, and then the step goes on with theirs.
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 300,
				'stream'              => true,
				'filename'            => $piece,
				'limit_response_size' => $room,
				'headers'             => array( 'Range' => 'bytes=' . $size . '-' . ( $size + self::PIECE - 1 ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			wp_delete_file( $piece );
			return new WP_Error( 'download', __( 'The package could not be downloaded:', 'apg-multisite-suite' ) . ' ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		clearstatcache( true, $piece );
		$got_bytes = file_exists( $piece ) ? (int) filesize( $piece ) : 0;
		if ( 200 === $code && $got_bytes >= $room ) {
			// Cut at the limit: the whole file did not fit.
			wp_delete_file( $piece );
			return new WP_Error( 'download', __( 'The package could not be downloaded: it is bigger than the space left on the disk or than the biggest package accepted.', 'apg-multisite-suite' ) );
		}
		if ( 200 === $code ) {
			// The whole file, without ranges.
			rename( $piece, $base . '.tar' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The package downloaded.
			self::downloaded( $base );
			wp_delete_file( $base . '.part' );
			return true;
		}
		if ( 416 === $code && $size ) {
			wp_delete_file( $piece );
			rename( $base . '.part', $base . '.tar' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The package downloaded.
			self::downloaded( $base );
			return true;
		}
		if ( 206 !== $code ) {
			wp_delete_file( $piece );
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'download', sprintf( __( 'The package could not be downloaded: the server answered with the code %d.', 'apg-multisite-suite' ), $code ) );
		}
		// The piece must be the one asked for: where the file goes on, no longer than a piece, and of
		// a total that fits.
		$range = (string) wp_remote_retrieve_header( $response, 'content-range' );
		$valid = preg_match( '#^bytes (\d+)-(\d+)/(\d+|\*)$#', trim( $range ), $parts )
			&& (int) $parts[1] === $size
			&& (int) $parts[2] - (int) $parts[1] + 1 === $got_bytes
			&& $got_bytes <= self::PIECE
			&& ( '*' === $parts[3] || (int) $parts[3] <= $size + $room );
		if ( ! $valid ) {
			wp_delete_file( $piece );
			return new WP_Error( 'download', __( 'The package could not be downloaded: the server did not send the part of the file that was asked for, or the file is bigger than the space left.', 'apg-multisite-suite' ) );
		}
		$in  = fopen( $piece, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The piece downloaded.
		$out = fopen( $base . '.part', 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The package being downloaded.
		$got = $in && $out ? (int) stream_copy_to_stream( $in, $out ) : 0;
		if ( $in ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		}
		if ( $out ) {
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		}
		wp_delete_file( $piece );
		$total = '*' !== $parts[3] ? (int) $parts[3] : 0;
		$size += $got;
		if ( ! $got || ( $total && $size >= $total ) ) {
			rename( $base . '.part', $base . '.tar' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The package downloaded.
			self::downloaded( $base );
			return true;
		}

		// In megabytes, for the progress bar.
		return array(
			'size'  => (int) floor( $size / MB_IN_BYTES ),
			'total' => (int) ceil( max( $total, $size + 1 ) / MB_IN_BYTES ),
		);
	}

	/**
	 * A download finished: its address goes, or, in the Pro version, it is kept to revoke the link
	 * once the import ends well, if it is a download link of this plugin.
	 *
	 * @param string $base Path of the download without its extension.
	 */
	private static function downloaded( $base ) {
		wp_delete_file( $base . '.url' );
	}



	/**
	 * Bytes a download may reach in all: the free space of the disk plus what it already took,
	 * keeping twice as much again to unpack it and 100 MB to spare, and never more than the
	 * biggest package accepted.
	 *
	 * @param int $done Bytes already downloaded.
	 * @return int
	 */
	private static function download_room( $done ) {
		/**
		 * Filters the biggest package that can be downloaded from a link, in bytes.
		 *
		 * @since 1.1.0
		 *
		 * @param int $bytes 50 GB by default.
		 */
		$room = (int) apply_filters( 'apg_multisite_package_download_max', 50 * GB_IN_BYTES );
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( self::incoming() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every host allows it.
		if ( false !== $free ) {
			$room = (int) min( $room, max( 0, ( $free + $done - 100 * MB_IN_BYTES ) / 3 ) );
		}

		return $room;
	}

	/**
	 * Imports an unpacked package. AJAX, in batches.
	 */
	public static function ajax_import() {
		self::check( self::IMPORT_ACTION );
		$state = self::field( 'state' );
		$id    = '' !== $state ? (string) strtok( $state, ':' ) : '';
		if ( '' === $id ) {
			$placements = self::read_placements();
			$id         = $placements['id'];
			$started    = APG_Multisite_Importer::start( $id, $placements['placements'] );
			if ( is_wp_error( $started ) ) {
				self::fail( $started->get_error_message() );
			}
		}
		if ( ! APG_Multisite_Backup::valid_id( $id ) ) {
			self::fail( __( 'That package does not exist.', 'apg-multisite-suite' ) );
		}

		$result = APG_Multisite_Importer::step( $id );
		if ( '' !== $result['error'] && 'busy' !== $result['error'] ) {
			self::fail( __( 'The package could not be imported:', 'apg-multisite-suite' ) . ' ' . $result['error'] );
		}
		$message = '';
		$link    = '';
		if ( $result['done'] ) {
			$message = self::import_summary( $id );
			APG_Multisite_Package::delete( $id );
		}
		$result['step'] = self::step_label( $result['step'] );
		self::progress( $id, $result, $message, $link );
	}



	/**
	 * Where each site of the package goes, as the form says.
	 *
	 * @return array id and placements.
	 */
	private static function read_placements() {
		$id     = '';
		$prefix = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check().
		foreach ( array_keys( $_POST ) as $name ) {
			if ( preg_match( '/^(apg_multisite_imp_[a-f0-9]{32})_id$/', (string) $name, $match ) ) {
				$id     = self::field( $name );
				$prefix = $match[1];
				break;
			}
		}
		$manifest = APG_Multisite_Backup::valid_id( $id ) ? APG_Multisite_Package::manifest( $id ) : null;
		if ( ! $manifest || 'apg_multisite_imp_' . md5( $id ) !== $prefix ) {
			self::fail( __( 'That package does not exist.', 'apg-multisite-suite' ) );
		}

		$placements = array();
		foreach ( $manifest['sites'] as $site ) {
			$site_id = (int) $site['id'];
			$mode    = self::field( $prefix . '_modo_' . $site_id );
			if ( ! is_multisite() ) {
				if ( 'yes' === $mode ) {
					$placements[] = array(
						'site' => $site_id,
						'mode' => 'replace',
					);
				}
				continue;
			}
			if ( 'new' === $mode ) {
				// A domain (with a dot), with or without a folder, or a folder of the network.
				$address = trim( (string) preg_replace( '#^[a-z]+://#i', '', self::field( $prefix . '_ruta_' . $site_id ) ), '/' );
				$domain  = '';
				$path    = $address;
				if ( false !== strpos( (string) strtok( $address, '/' ), '.' ) ) {
					$domain = (string) strtok( $address, '/' );
					$path   = (string) substr( $address, strlen( $domain ) );
				}
				$placements[] = array(
					'site'   => $site_id,
					'mode'   => 'new',
					'domain' => $domain,
					'path'   => '' !== $domain ? $path : get_network()->path . $path,
				);
			} elseif ( 0 === strpos( $mode, 'replace:' ) ) {
				$placements[] = array(
					'site'   => $site_id,
					'mode'   => 'replace',
					'target' => (int) substr( $mode, 8 ),
				);
			}
		}
		if ( ! $placements ) {
			self::fail( __( 'Choose where each site of the package goes.', 'apg-multisite-suite' ) );
		}

		return array(
			'id'         => $id,
			'placements' => $placements,
		);
	}

	/**
	 * What an import did, in a sentence.
	 *
	 * @param string $id ID of the unpacking.
	 * @return string
	 */
	private static function import_summary( $id ) {
		$state = APG_Multisite_Importer::state( $id );
		if ( ! $state ) {
			return __( 'The package has been imported.', 'apg-multisite-suite' );
		}
		$added   = (int) $state['users']['added'];
		$matched = (int) $state['users']['matched'];
		$moved   = (int) $state['files']['moved'];
		$summary = sprintf(
			/* translators: 1: "3 users added", 2: "2 who were already here", 3: "40 files". */
			__( 'The package has been imported: %1$s, %2$s, and %3$s.', 'apg-multisite-suite' ),
			/* translators: %s: number of users. */
			sprintf( _n( '%s user added', '%s users added', $added, 'apg-multisite-suite' ), number_format_i18n( $added ) ),
			/* translators: %s: number of users. */
			sprintf( _n( '%s who was already here', '%s who were already here', $matched, 'apg-multisite-suite' ), number_format_i18n( $matched ) ),
			/* translators: %s: number of files. */
			sprintf( _n( '%s file', '%s files', $moved, 'apg-multisite-suite' ), number_format_i18n( $moved ) )
		);
		$renamed = isset( $state['users']['renamed'] ) ? (int) $state['users']['renamed'] : 0;
		if ( $renamed ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: number of users. */
				_n( '%s user added got a new username, because theirs was already taken here (a number was added at the end).', '%s users added got a new username, because theirs was already taken here (a number was added at the end).', $renamed, 'apg-multisite-suite' ),
				number_format_i18n( $renamed )
			);
		}
		if ( $state['unsafe'] ) {
			$summary .= ' ' . sprintf(
				/* translators: %d: number of values. */
				_n( '%d value could not be rebuilt safely and keeps the old address.', '%d values could not be rebuilt safely and keep the old address.', count( $state['unsafe'] ), 'apg-multisite-suite' ),
				count( $state['unsafe'] )
			);
		}
		$new = array_filter(
			$state['placements'],
			function ( $placement ) {
				return 'new' === $placement['mode'];
			}
		);
		if ( $new ) {
			$summary .= ' ' . __( 'The new sites are hidden from search engines until you make them visible in their Reading settings.', 'apg-multisite-suite' );
		}

		return $summary;
	}

	/**
	 * Deletes a package or an unpacking. AJAX.
	 */
	public static function ajax_delete() {
		self::check( self::DELETE_ACTION );
		$id = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check().
		foreach ( array_keys( $_POST ) as $name ) {
			if ( 0 === strpos( (string) $name, 'apg_multisite_paquete_borrar_' ) ) {
				$id = self::field( $name );
			}
		}
		$state = APG_Multisite_Importer::state( $id );
		if ( $state && 'running' === $state['status'] ) {
			self::fail( __( 'That package is being imported: wait until it ends.', 'apg-multisite-suite' ) );
		}
		if ( ! APG_Multisite_Backup::valid_id( $id ) || ! APG_Multisite_Package::delete( $id ) ) {
			self::fail( __( 'The package could not be deleted. Try again in a moment.', 'apg-multisite-suite' ) );
		}
		wp_send_json_success(
			array(
				'total'     => 1,
				'remaining' => 0,
				'state'     => 'done',
				'message'   => __( 'The package has been deleted.', 'apg-multisite-suite' ),
			)
		);
	}


	/**
	 * Sends a finished package to the browser.
	 */
	public static function download() {
		$id = isset( $_GET['paquete'] ) ? sanitize_text_field( wp_unslash( $_GET['paquete'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified right below.
		if ( ! current_user_can( APG_Multisite_Package::capability() ) || ! APG_Multisite_Backup::valid_id( $id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}
		check_admin_referer( self::DOWNLOAD . $id );
		$file = APG_Multisite_Package::file( $id );
		if ( '' === $file || ! is_readable( $file ) ) {
			wp_die( esc_html__( 'That package does not exist.', 'apg-multisite-suite' ), 404 );
		}

		while ( ob_get_level() ) {
			ob_end_clean();
		}
		@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Long step; some hosts forbid raising the limit, and then the step goes on with theirs.
		nocache_headers();
		header( 'Content-Type: application/x-tar' );
		header( 'Content-Disposition: attachment; filename="' . APG_Multisite_Package::download_name( $file ) . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The package being sent.
		while ( $handle && ! feof( $handle ) ) {
			echo fread( $handle, MB_IN_BYTES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Binary content of the package.
			flush();
		}
		if ( $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		}
		exit;
	}
}
