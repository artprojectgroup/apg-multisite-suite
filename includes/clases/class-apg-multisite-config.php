<?php
/**
 * Export and import of the configuration of the plugin, to set a network up like another one
 * (development and production, or every network of an agency).
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Configuration as a JSON file: modules and their settings, and optionally the relationships
 * between sites and their languages. Never the license key.
 */
final class APG_Multisite_Config {

	/**
	 * Admin-post action, and nonce action.
	 */
	const ACTION = 'apg_multisite_configuracion';

	/**
	 * Registers the handler.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_filter( 'apg_multisite_settings_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Configuration of the network.
	 *
	 * @return array
	 */
	public static function export() {
		$options = APG_Multisite::get_options();
		unset( $options['licencia'] );

		$export = array(
			'plugin'        => 'apg-multisite-suite',
			'version'       => APG_MULTISITE_VERSION,
			'exported'      => gmdate( 'c' ),
			'settings'      => $options,
			'relationships' => get_site_option( 'apg_multisite_relationships', array() ),
			'languages'     => get_site_option( APG_Multisite_Languages::OPTION, array() ),
		);

		return $export;
	}

	/**
	 * Applies a configuration. Every value is checked against the settings the plugin knows:
	 * unknown keys are left out and every value takes the type of its default.
	 *
	 * @param array $data      Configuration, as export() makes it.
	 * @param bool  $structure Whether to import the relationships and languages too (only the
	 *                         sites that exist on this network).
	 * @return true|WP_Error
	 */
	public static function import( array $data, $structure ) {
		if ( ! isset( $data['plugin'], $data['settings'] ) || 'apg-multisite-suite' !== $data['plugin'] || ! is_array( $data['settings'] ) ) {
			return new WP_Error( 'config', __( 'This file is not a configuration of APG Multisite Suite.', 'apg-multisite-suite' ) );
		}

		// The settings keep the order of the file, and a module that is not in the file keeps what
		// this network has (nothing is added with its defaults: they are applied when read).
		$current = APG_Multisite::get_options();
		$parts   = array(
			'modules'     => array(),
			'remove_data' => isset( $data['settings']['remove_data'] ) && 'yes' === $data['settings']['remove_data'] ? 'yes' : 'no',
		);
		foreach ( APG_Multisite::instance()->get_modules() as $id => $module ) {
			if ( isset( $data['settings']['modules'][ $id ] ) ) {
				$parts['modules'][ $id ] = 'yes' === $data['settings']['modules'][ $id ] && $module->is_available() ? 'yes' : 'no';
			} elseif ( isset( $current['modules'][ $id ] ) ) {
				$parts['modules'][ $id ] = $current['modules'][ $id ];
			}
			if ( isset( $data['settings'][ $id ] ) && is_array( $data['settings'][ $id ] ) ) {
				$parts[ $id ] = self::clean( $data['settings'][ $id ], $module->get_defaults() );
			} elseif ( isset( $current[ $id ] ) && is_array( $current[ $id ] ) ) {
				$parts[ $id ] = $current[ $id ];
			}
		}
		if ( is_array( $data['settings']['modules'] ?? null ) ) {
			$parts['modules'] = array_merge( array_intersect_key( $data['settings']['modules'], $parts['modules'] ), $parts['modules'] );
		}
		$new = array();
		foreach ( array_keys( $data['settings'] ) as $key ) {
			if ( isset( $parts[ $key ] ) ) {
				$new[ $key ] = $parts[ $key ];
			}
		}
		$new += $parts;
		APG_Multisite::update_options( $new );

		// The saved settings of the clone form, each field with its type.

		if ( $structure ) {
			$network = APG_Multisite_Network::instance();
			if ( isset( $data['relationships'] ) && is_array( $data['relationships'] ) ) {
				foreach ( $data['relationships'] as $module => $map ) {
					if ( ! APG_Multisite::instance()->get_module( (string) $module ) || ! is_array( $map ) ) {
						continue;
					}
					$clean = array();
					foreach ( $map as $key => $linked ) {
						$site_id = (int) str_replace( 'site_', '', (string) $key );
						if ( $network->site_exists( $site_id ) ) {
							$clean[ 'site_' . $site_id ] = array_values( array_filter( array_map( 'intval', (array) $linked ), array( $network, 'site_exists' ) ) );
						}
					}
					$network->save_map( (string) $module, $clean );
				}
			}
			if ( isset( $data['languages'] ) && is_array( $data['languages'] ) ) {
				APG_Multisite_Languages::save( $data['languages'] );
			}
			$network->initialize();
		}

		return true;
	}

	/**
	 * Keeps the known keys of a module setting, in their order, with the type of their default.
	 *
	 * @param array $values   Imported values.
	 * @param array $defaults Defaults of the module.
	 * @return array
	 */
	private static function clean( array $values, array $defaults ) {
		// In the order of the file, and only what it carries: a missing key takes its default when
		// it is read, so it is not written here.
		$clean = array();
		foreach ( $values as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}
			$default = $defaults[ $key ];
			if ( 'site_roles' === $key ) {
				// Role per site: the site IDs are the keys.
				$clean[ $key ] = array();
				foreach ( array_filter( (array) $value, 'is_scalar' ) as $site_id => $role ) {
					$clean[ $key ][ absint( $site_id ) ] = sanitize_key( (string) $role );
				}
			} elseif ( is_array( $default ) ) {
				$clean[ $key ] = array_values( array_map( 'sanitize_text_field', array_filter( (array) $value, 'is_scalar' ) ) );
			} elseif ( is_int( $default ) ) {
				$clean[ $key ] = is_scalar( $value ) ? (int) $value : $default;
			} elseif ( in_array( $default, array( 'yes', 'no' ), true ) ) {
				$clean[ $key ] = 'yes' === $value ? 'yes' : 'no';
			} else {
				$clean[ $key ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : $default;
			}
		}
		return $clean;
	}

	/**
	 * Outputs the export and import, at the end of the General tab.
	 */
	public static function render() {
		?>
		<h2><?php esc_html_e( 'Export and import the configuration', 'apg-multisite-suite' ); ?></h2>
		<?php
		$intro = __( 'Set up a network like another one: the modules and their settings, and if you want the relationships between sites and their languages.', 'apg-multisite-suite' );
		?>
		<p><?php echo esc_html( $intro ); ?></p>
		<?php
		$export = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'do'     => 'export',
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
		?>
		<p><a class="button" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Download the configuration', 'apg-multisite-suite' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<?php wp_nonce_field( self::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<input type="hidden" name="do" value="import" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="apg_multisite_config_file"><?php esc_html_e( 'Configuration file', 'apg-multisite-suite' ); ?></label></th>
					<td><input type="file" id="apg_multisite_config_file" name="apg_multisite_config_file" accept=".json,application/json" required="required" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Relationships and languages', 'apg-multisite-suite' ); ?></th>
					<td>
						<label for="apg_multisite_config_structure"><input type="checkbox" id="apg_multisite_config_structure" name="apg_multisite_config_structure" value="yes" aria-describedby="apg_multisite_config_structure-description" /> <?php esc_html_e( 'Also the relationships between sites and their languages', 'apg-multisite-suite' ); ?></label>
						<p class="description" id="apg_multisite_config_structure-description"><?php esc_html_e( 'Only for the sites with the same ID on this network.', 'apg-multisite-suite' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Import the configuration', 'apg-multisite-suite' ), 'secondary apg-multisite-confirm', 'apg_multisite_config_import', true, array( 'data-confirm' => __( 'The settings of the plugin are going to be replaced by those of the file. Go on?', 'apg-multisite-suite' ) ) ); ?>
		</form>
		<?php
	}

	/**
	 * Export and import. admin-post.php handler.
	 */
	public static function handle() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';

		if ( 'export' === $do ) {
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="apg-multisite-suite-config.json"' );
			echo wp_json_encode( self::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			exit;
		}

		$notice = 'config_failed';
		if ( 'import' === $do && isset( $_FILES['apg_multisite_config_file']['tmp_name'] ) && is_uploaded_file( sanitize_text_field( $_FILES['apg_multisite_config_file']['tmp_name'] ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A temporary path checked by is_uploaded_file().
			$data = json_decode( (string) file_get_contents( sanitize_text_field( $_FILES['apg_multisite_config_file']['tmp_name'] ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reading the uploaded file.
			if ( is_array( $data ) && true === self::import( $data, isset( $_POST['apg_multisite_config_structure'] ) ) ) {
				$notice = 'config_imported';
			}
		}

		APG_Multisite_Settings::redirect_with_notice( $notice );
	}

	/**
	 * Notices of the import.
	 *
	 * @param array $messages Notice slug => message.
	 * @return array
	 */
	public static function notices( $messages ) {
		$messages['config_imported'] = __( 'The configuration has been imported.', 'apg-multisite-suite' );
		$messages['config_failed']   = __( 'The configuration could not be imported: the file is not a configuration of APG Multisite Suite.', 'apg-multisite-suite' );
		return $messages;
	}
}
