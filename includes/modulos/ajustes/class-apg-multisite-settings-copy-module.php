<?php
/**
 * Settings copy module.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Copies the configuration of one site to others: menus, widgets, Customizer, Avada options,
 * reading and permalink settings, WooCommerce settings and any option by name. Links to content
 * point to its linked translation on the target site when there is one.
 */
class APG_Multisite_Settings_Copy_Module extends APG_Multisite_Module {

	/**
	 * AJAX action, and nonce action, of the copy.
	 */
	const AJAX_ACTION = 'apg_multisite_settings_copy';

	/**
	 * Network option with what the target sites had before the last copies, to undo them.
	 */
	const UNDO_OPTION = 'apg_multisite_copias_ajustes';

	/**
	 * Admin-post action, and nonce action, that undoes a copy.
	 */
	const UNDO_ACTION = 'apg_multisite_deshacer_copia';

	/**
	 * Copies that can be undone.
	 */
	const UNDO_KEEP = 5;

	/**
	 * Options that are never copied: they identify the site or belong to WordPress itself.
	 */
	const BLOCKED_OPTIONS = array( 'siteurl', 'home', 'blogname', 'admin_email', 'new_admin_email', 'admin_email_lifespan', 'db_version', 'initial_db_version', 'db_upgraded', 'fresh_site', 'can_compress_scripts', 'cron', 'rewrite_rules', 'upload_path', 'upload_url_path', 'fileupload_url', 'active_plugins', 'recently_activated', 'uninstall_plugins', 'wp_force_deactivated_plugins', 'stylesheet', 'template', 'current_theme', 'theme_switched', 'WPLANG', 'auth_key', 'auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secret_key', 'recovery_keys', 'recovery_mode_email_last_sent' );

	/**
	 * Prefix of the options this plugin keeps for each site (state of a test environment, links
	 * waiting for their address…): they belong to that site and are never copied.
	 */
	const OWN_PREFIX = 'apg_multisite_';

	/**
	 * What belongs to a block theme: copied only between sites with the same block theme.
	 */
	const BLOCK_ITEMS = array( 'block_menus', 'templates', 'global_styles', 'fonts' );

	/**
	 * Post meta never copied with a navigation menu, a template or a font.
	 */
	const BLOCK_META_SKIP = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date' );

	/**
	 * Whether the copy being worked out is a simulation: nothing is created on the target.
	 *
	 * @var bool
	 */
	private $previewing = false;

	/**
	 * Font files the copy being written has put in the fonts folder of the target, which did not
	 * have them: the undo takes them away.
	 *
	 * @var string[]
	 */
	private $font_files = array();

	/**
	 * Font files the copy being written has had to give another name on the target, because a
	 * different file had theirs: old name => new name.
	 *
	 * @var array
	 */
	private $font_renamed = array();

	/**
	 * {@inheritDoc}
	 */
	public function get_id() {
		return 'settings';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name() {
		return __( 'Settings copy', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description() {
		$description = __( 'Copy the menus, with their locations, and the widgets of one site to others.', 'apg-multisite-suite' );
		return $description;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return bool
	 */
	public function section_has_form( $section ) {
		return false;
	}

	/**
	 * What can be copied, as slug => label.
	 *
	 * @return array
	 */
	private function get_items() {
		$items = array(
			'menus'      => __( 'Menus and their locations', 'apg-multisite-suite' ),
			'widgets'    => __( 'Widgets', 'apg-multisite-suite' ),
		);
		// Offered only where they mean something: a network without block themes has none.
		$blocks = self::network_has_block_theme();
		if ( $blocks ) {
			$items['block_menus'] = __( 'Navigation menus of the block theme', 'apg-multisite-suite' );
		}


		return $items;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function render_section( $section ) {
		$network = APG_Multisite_Network::instance();
		?>
		<h2><?php esc_html_e( 'Copy settings between sites', 'apg-multisite-suite' ); ?></h2>
		<?php
		$intro = __( 'Overwrites the chosen settings of the target sites with those of the source site. Menu items point to the linked translation on each target site when there is one.', 'apg-multisite-suite' );
		?>
		<p><?php echo esc_html( $intro ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="apg_multisite_copy_source"><?php esc_html_e( 'Source site', 'apg-multisite-suite' ); ?></label></th>
				<td><?php APG_Multisite_Settings::render_site_select( 'apg_multisite_copy_source', array(), '', get_main_site_id() ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="apg_multisite_copy_targets"><?php esc_html_e( 'Target sites', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<select multiple="multiple" id="apg_multisite_copy_targets" class="apg-multisite-select" data-placeholder="<?php esc_attr_e( 'Choose the target sites…', 'apg-multisite-suite' ); ?>">
						<?php foreach ( $network->get_site_ids() as $site_id ) : ?>
							<option value="<?php echo esc_attr( (string) $site_id ); ?>"><?php echo esc_html( $network->get_site_label( $site_id ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="apg_multisite_copy_items"><?php esc_html_e( 'What to copy', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<select multiple="multiple" id="apg_multisite_copy_items" class="apg-multisite-select" data-placeholder="<?php esc_attr_e( 'Choose what to copy…', 'apg-multisite-suite' ); ?>">
						<?php foreach ( $this->get_items() as $item => $label ) : ?>
							<option value="<?php echo esc_attr( $item ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<?php
			$fields = array( 'apg_multisite_copy_source', 'apg_multisite_copy_targets', 'apg_multisite_copy_items', 'apg_multisite_copy_preview' );
			?>
			<tr>
				<th scope="row"><label for="apg_multisite_copy_preview"><?php esc_html_e( 'Simulation', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<input type="checkbox" id="apg_multisite_copy_preview" checked="checked" aria-describedby="apg_multisite_copy_preview-description" />
					<p class="description" id="apg_multisite_copy_preview-description"><?php esc_html_e( 'List what would change on each target site, without changing anything.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
		</table>
		<p class="submit">
			<?php
			APG_Multisite_Settings::render_process_button(
				__( 'Copy settings', 'apg-multisite-suite' ),
				self::AJAX_ACTION,
				__( 'Copying settings', 'apg-multisite-suite' ),
				$fields,
				__( 'Unless it is a simulation, the chosen settings of the target sites are overwritten. What they had is kept to undo the copy. Go on?', 'apg-multisite-suite' )
			);
			?>
		</p>
		<?php
		$this->render_undo();
	}

	/**
	 * List of the last copies, each with its button to undo it.
	 */
	private function render_undo() {
		$network = APG_Multisite_Network::instance();
		$copies  = $this->get_undo();
		?>
		<h3><?php esc_html_e( 'Undo a copy', 'apg-multisite-suite' ); ?></h3>
		<?php
		/* translators: %d: number of copies. */
		$text = __( 'The last %d copies keep what the target sites had before: their menus with their locations, and their widgets. Undoing a copy gives it back to them.', 'apg-multisite-suite' );
		?>
		<p><?php echo esc_html( sprintf( $text, self::UNDO_KEEP ) ); ?></p>
		<?php
		$label = function ( $site_id ) use ( $network ) {
			return $network->site_exists( (int) $site_id ) ? $network->get_site_label( (int) $site_id ) : '#' . (int) $site_id;
		};
		$rows  = array();
		foreach ( $copies as $id => $copy ) {
			$url    = wp_nonce_url(
				add_query_arg(
					array(
						'action' => self::UNDO_ACTION,
						'copia'  => rawurlencode( (string) $id ),
					),
					network_admin_url( 'edit.php' )
				),
				self::UNDO_ACTION . $id
			);
			$rows[] = array(
				'date'    => esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $copy['time'] ) ),
				'source'  => esc_html( $label( $copy['source'] ) ),
				'targets' => esc_html( implode( ', ', array_map( $label, array_keys( (array) $copy['targets'] ) ) ) ),
				'actions' => sprintf(
					'<a href="%1$s" class="button apg-multisite-delete apg-multisite-confirm" data-confirm="%2$s">%3$s</a>',
					esc_url( $url ),
					esc_attr__( 'The target sites get back the settings they had before this copy. Go on?', 'apg-multisite-suite' ),
					esc_html__( 'Undo', 'apg-multisite-suite' )
				),
			);
		}

		require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-list-table.php';
		APG_Multisite_List_Table::show(
			array(
				'id'       => 'apg-multisite-copies',
				'columns'  => array(
					'date'    => __( 'Date', 'apg-multisite-suite' ),
					'source'  => __( 'Source site', 'apg-multisite-suite' ),
					'targets' => __( 'Target sites', 'apg-multisite-suite' ),
					'actions' => '<span class="screen-reader-text">' . esc_html__( 'Actions', 'apg-multisite-suite' ) . '</span>',
				),
				'rows'     => $rows,
				'no_items' => __( 'No copy to undo yet.', 'apg-multisite-suite' ),
			)
		);
	}

	/**
	 * Copies that can be undone, newest first.
	 *
	 * @return array ID => time, source and targets with what they had.
	 */
	private function get_undo() {
		$copies = get_site_option( self::UNDO_OPTION, array() );

		return is_array( $copies ) ? $copies : array();
	}

	/**
	 * Undoes a copy: every target site gets back what it had. network_admin_edit_ handler.
	 */
	public function undo() {
		$id = isset( $_GET['copia'] ) ? sanitize_key( wp_unslash( $_GET['copia'] ) ) : '';
		check_admin_referer( self::UNDO_ACTION . $id );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		$copies = $this->get_undo();
		$notice = 'copy_undo_none';
		if ( isset( $copies[ $id ] ) ) {
			$copy   = $copies[ $id ];
			$undone = array();
			foreach ( (array) $copy['targets'] as $site_id => $before ) {
				if ( ! APG_Multisite_Network::instance()->site_exists( (int) $site_id ) ) {
					$undone[] = (int) $site_id;
					continue;
				}
				switch_to_blog( (int) $site_id );
				$ok = $this->restore_target( (int) $site_id, (array) $before );
				restore_current_blog();
				APG_Multisite_Log::add(
					$this->get_id(),
					'undo',
					array(
						'status'      => $ok ? 'ok' : 'failed',
						'blog_id'     => (int) $copy['source'],
						'target_blog' => (int) $site_id,
					)
				);
				if ( $ok ) {
					$undone[] = (int) $site_id;
				}
			}
			// Only what was given back leaves the list: a site that failed can be undone again.
			$saved  = $this->update_undo(
				function ( array $copies ) use ( $id, $undone ) {
					foreach ( $undone as $site_id ) {
						unset( $copies[ $id ]['targets'][ $site_id ] );
					}
					if ( isset( $copies[ $id ] ) && empty( $copies[ $id ]['targets'] ) ) {
						unset( $copies[ $id ] );
					}
					return $copies;
				},
				function ( array $saved ) use ( $id, $undone ) {
					foreach ( $undone as $site_id ) {
						if ( isset( $saved[ $id ]['targets'][ $site_id ] ) ) {
							return false;
						}
					}
					return true;
				}
			);
			$notice = $saved && count( $undone ) === count( (array) $copy['targets'] ) ? 'copy_undone' : 'copy_undo_partial';
		}

		APG_Multisite_Settings::redirect_with_notice( $notice, $this->get_id() );
	}

	/**
	 * A link of the source site, on the target site. Only a link to the source site itself moves:
	 * the address of /es does not take /esp/ or /es-old/ along.
	 *
	 * @param string $url  Link.
	 * @param string $from Address of the source site.
	 * @param string $to   Address of the target site.
	 * @return string
	 */
	private static function move_url( $url, $from, $to ) {
		$from = untrailingslashit( $from );
		if ( '' === $from ) {
			return $url;
		}
		if ( $url === $from ) {
			return untrailingslashit( $to );
		}
		foreach ( array( '/', '?', '#' ) as $glue ) {
			if ( 0 === strpos( $url, $from . $glue ) ) {
				// A link to another site of the network that lives under this address (the sites of
				// a network of folders live under the address of the main site) stays as it is.
				return self::under_other_site( $url, $from ) ? $url : untrailingslashit( $to ) . substr( $url, strlen( $from ) );
			}
		}

		return $url;
	}

	/**
	 * Whether a link under the address of a site goes to another site of the network whose
	 * address is longer: https://example.com/en/ is not the main site https://example.com.
	 *
	 * @param string $url  Link.
	 * @param string $from Address of the site.
	 * @return bool
	 */
	private static function under_other_site( $url, $from ) {
		$place = function ( $address ) {
			return strtolower( trailingslashit( (string) wp_parse_url( $address, PHP_URL_HOST ) . (string) wp_parse_url( $address, PHP_URL_PATH ) ) );
		};
		$base  = $place( $from );
		$where = $place( $url );

		foreach ( APG_Multisite_Network::instance()->get_sites() as $site ) {
			$other = strtolower( $site->domain . $site->path );
			if ( strlen( $other ) > strlen( $base ) && 0 === strpos( $other, $base ) && 0 === strpos( $where, $other ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an option holds the value it had. Read back from the table every scalar is a string,
	 * while the value kept before the copy can be a number or a boolean read from the object
	 * cache: they are compared as WordPress stores them.
	 *
	 * @param mixed $now    Value now.
	 * @param mixed $before Value before.
	 * @return bool
	 */
	private static function same_value( $now, $before ) {
		$normalize = function ( $value ) use ( &$normalize ) {
			if ( is_array( $value ) ) {
				return array_map( $normalize, $value );
			}
			if ( is_bool( $value ) ) {
				return $value ? '1' : '';
			}
			if ( null === $value || is_scalar( $value ) ) {
				return (string) $value;
			}
			return maybe_serialize( $value );
		};

		return $normalize( $now ) === $normalize( $before );
	}

	/**
	 * Gives the current (target) site back what it had before a copy.
	 *
	 * @param int   $site_id Site.
	 * @param array $before  What it had.
	 * @return bool Whether everything is as it was.
	 */
	private function restore_target( $site_id, array $before ) {
		$ok = true;
		foreach ( isset( $before['options'] ) ? (array) $before['options'] : array() as $name => $old ) {
			wp_cache_delete( $name, 'options' );
			if ( ! empty( $old['existed'] ) ) {
				update_option( $name, $old['value'] );
			} else {
				delete_option( $name );
			}
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$ok = $ok && ( ! empty( $old['existed'] ) ? self::same_value( get_option( $name, null ), $old['value'] ) : null === get_option( $name, null ) );
		}
		if ( isset( $before['menus'] ) && is_array( $before['menus'] ) ) {
			// The menus it had go back in place of the copied ones; menus the copy created go.
			$ok = $this->write_menus( $before['menus'], $site_id, $site_id ) && $ok;
			foreach ( isset( $before['created_menus'] ) ? (array) $before['created_menus'] : array() as $slug ) {
				$menu = get_term_by( 'slug', $slug, 'nav_menu' );
				if ( $menu instanceof WP_Term ) {
					wp_delete_nav_menu( $menu->term_id );
					clean_term_cache( $menu->term_id, 'nav_menu' );
					$ok = $ok && ! get_term_by( 'slug', $slug, 'nav_menu' );
				}
			}
			$locations = array_map( 'intval', (array) $before['menus']['locations'] );
			// A site that had no menu locations is left without them, as it was. Copies made before
			// 2.0.6 did not note it: those keep what they had (possibly an empty list).
			if ( isset( $before['had_locations'] ) && ! $before['had_locations'] && ! $locations ) {
				remove_theme_mod( 'nav_menu_locations' );
				$ok = $ok && false === get_theme_mod( 'nav_menu_locations', false );
			} else {
				set_theme_mod( 'nav_menu_locations', $locations );
			}
			$ok = $ok && array_map( 'intval', (array) get_theme_mod( 'nav_menu_locations', array() ) ) == $locations; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same keys and values, in any order.
		}
		if ( isset( $before['css']['stylesheet'] ) ) {
			$stylesheet = (string) $before['css']['stylesheet'];
			if ( ! empty( $before['css']['existed'] ) ) {
				$result = wp_update_custom_css_post( (string) $before['css']['css'], array( 'stylesheet' => $stylesheet ) );
				$ok     = $ok && ! is_wp_error( $result );
			} else {
				// The copy created it: it goes.
				$post = wp_get_custom_css_post( $stylesheet );
				if ( $post ) {
					wp_delete_post( $post->ID, true );
				}
				$ok = $ok && ! wp_get_custom_css_post( $stylesheet );
			}
		}
		if ( isset( $before['blocks'] ) && is_array( $before['blocks'] ) ) {
			$ok = $this->restore_blocks( $before['blocks'] ) && $ok;
		}
		delete_option( 'rewrite_rules' );

		return $ok;
	}

	/**
	 * Notices of the undo.
	 *
	 * @param array $messages Notice slug => message.
	 * @return array
	 */
	public function notices( $messages ) {
		$messages['copy_undone']       = __( 'The copy has been undone: the target sites have the settings they had before.', 'apg-multisite-suite' );
		$messages['copy_undo_none']    = __( 'That copy can no longer be undone.', 'apg-multisite-suite' );
		$messages['copy_undo_partial'] = __( 'Some target site could not get back everything it had: the copy is still in the list, so you can undo it again. The details are in the Activity tab.', 'apg-multisite-suite' );
		return $messages;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'copy' ) );
		add_action( 'network_admin_edit_' . self::UNDO_ACTION, array( $this, 'undo' ) );
		add_filter( 'apg_multisite_settings_notices', array( $this, 'notices' ) );
	}

	/**
	 * Copies the settings to one target site per request. AJAX.
	 */
	public function copy() {
		if ( false === check_ajax_referer( self::AJAX_ACTION, 'nonce', false ) ) {
			APG_Multisite_Settings::send_nonce_error();
		}
		// Menus and widgets are free; what else can be copied is checked in get_items().
		APG_Multisite_Settings::check_ajax_request( self::AJAX_ACTION, 'manage_network_options', false );

		if ( ! APG_Multisite::is_module_enabled( $this->get_id() ) ) {
			wp_send_json_error(
				array(
					'code'    => 'module_off',
					'message' => __( 'The module is off.', 'apg-multisite-suite' ),
				),
				400
			);
		}

		$network = APG_Multisite_Network::instance();
		$source  = isset( $_POST['apg_multisite_copy_source'] ) ? absint( wp_unslash( $_POST['apg_multisite_copy_source'] ) ) : 0;
		$targets = isset( $_POST['apg_multisite_copy_targets'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['apg_multisite_copy_targets'] ) ) : array();
		$items   = isset( $_POST['apg_multisite_copy_items'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['apg_multisite_copy_items'] ) ) : array();
		$names   = array();
		// The state: target sites done and, after a colon, those where some menu failed.
		$state   = isset( $_POST['state'] ) ? explode( ':', sanitize_text_field( wp_unslash( $_POST['state'] ) ) ) : array();
		$done    = isset( $state[0] ) ? absint( $state[0] ) : 0;
		$partial = isset( $state[1] ) ? absint( $state[1] ) : 0;
		$preview = isset( $_POST['apg_multisite_copy_preview'] ) && 'yes' === $_POST['apg_multisite_copy_preview'];
		// The run: every target of one copy is undone together.
		$run = isset( $_POST['apg_multisite_op'] ) ? substr( sanitize_key( wp_unslash( $_POST['apg_multisite_op'] ) ), 0, 32 ) : '';
		$run = '' !== $run ? $run : 'copia' . $source . '_' . gmdate( 'YmdHi' );

		$targets = array_values( array_filter( array_unique( $targets ), array( $network, 'site_exists' ) ) );
		$targets = array_values( array_diff( $targets, array( $source ) ) );
		$items   = array_values( array_intersect( $items, array_keys( $this->get_items() ) ) );

		if ( ! $source || ! $network->site_exists( $source ) || empty( $targets ) || ( empty( $items ) && empty( $names ) ) ) {
			wp_send_json_error(
				array(
					'code'    => 'missing',
					'message' => __( 'Choose a source site, at least one different target site and something to copy.', 'apg-multisite-suite' ),
				),
				400
			);
		}

		$target = isset( $targets[ $done ] ) ? $targets[ $done ] : 0;
		$step   = '';

		if ( $target ) {
			$result = $preview ? null : $this->copy_to( $source, $target, $items, $names, $run );
			if ( $preview ) {
				$this->preview_to( $source, $target, $items, $names );
			} elseif ( is_wp_error( $result ) ) {
				wp_send_json_error(
					array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
					),
					500
				);
			} elseif ( false === $result ) {
				++$partial;
			}
			$step = $network->get_site_label( $target );
			++$done;
		}

		$remaining = max( 0, count( $targets ) - $done );
		$message   = $preview ? __( 'Simulation finished: nothing has changed. What would change on each target site is in the Activity tab.', 'apg-multisite-suite' ) : __( 'The settings have been copied. You can undo the copy below the form.', 'apg-multisite-suite' );
		if ( ! $preview && $partial ) {
			$message = sprintf(
				/* translators: %d: number of target sites. */
				_n( 'The settings have been copied, but some menu could not be copied to %d site and its menus were left as they were (see the Activity tab). Run the copy again to retry them; you can undo it below the form.', 'The settings have been copied, but some menu could not be copied to %d sites and their menus were left as they were (see the Activity tab). Run the copy again to retry them; you can undo it below the form.', $partial, 'apg-multisite-suite' ),
				$partial
			);
		}

		wp_send_json_success(
			array(
				'total'     => count( $targets ),
				'remaining' => $remaining,
				'state'     => $done . ':' . $partial,
				'step'      => $step,
				'message'   => 0 === $remaining ? $message : '',
			)
		);
	}

	/**
	 * Copies the settings of the source site to a target site.
	 *
	 * @param int      $source Source site.
	 * @param int      $target Target site.
	 * @param string[] $items  What to copy.
	 * @param string[] $names  Other option names.
	 * @param string   $run    Copy, to undo it; '' for none.
	 * @return bool|WP_Error Whether every menu was copied; an error, with nothing changed, when
	 *                       what the target had could not be kept to undo the copy.
	 */
	private function copy_to( $source, $target, array $items, array $names, $run = '' ) {
		$blocks = $this->block_items_for( $source, $target, $items, true );
		switch_to_blog( $source );
		$blocks = $blocks ? $this->read_blocks( $blocks ) : null;

		$menus = in_array( 'menus', $items, true ) ? $this->read_menus() : null;
		$css   = null;
		$options = $this->read_options( $items, $names );
		restore_current_blog();

		switch_to_blog( $target );

		// What the target has now, kept before anything changes, to undo the copy: without it,
		// nothing is changed.
		if ( '' !== $run && ! $this->keep_before( $run, $source, $target, array_keys( $options ), $menus, $css, $blocks ) ) {
			restore_current_blog();
			return new WP_Error( 'backup', __( 'What the target site had could not be kept to undo the copy, so nothing has been copied. Try again.', 'apg-multisite-suite' ) );
		}
		$ok = true;

		// The menus first: the options that name a menu (the Navigation Menu widget) find it here.
		if ( null !== $menus ) {
			$ok = $this->write_menus( $menus, $source, $target );
		}

		foreach ( $options as $name => $value ) {
			$value = $this->map_option( $name, $value, $source, $target );
			if ( null !== $value ) {
				update_option( $name, $value );
			}
		}


		if ( null !== $blocks ) {
			$ok = $this->write_blocks( $blocks, $source, $target ) && $ok;
			if ( '' !== $run && $this->font_files ) {
				$ok = $this->keep_font_files( $run, $target, $this->font_files ) && $ok;
			}
		}

		// The pages cached with the settings before the copy.
		APG_Multisite_Cache::purge_site( $target );

		restore_current_blog();

		return $ok;
	}

	/**
	 * Copies settings of one site to another outside this tab (the Copy to translate tool of the
	 * Content tab copies the menus with it). The copy can be undone like any other.
	 *
	 * @param int      $source Source site.
	 * @param int      $target Target site.
	 * @param string[] $items  What to copy, as in this tab.
	 * @param string   $run    Copy, to undo it: the same one when the call is repeated.
	 * @return bool Whether everything was copied.
	 */
	public function copy_items( $source, $target, array $items, $run = '' ) {
		$items = array_values( array_intersect( $items, array_keys( $this->get_items() ) ) );
		if ( ! $items ) {
			return true;
		}
		$run    = '' !== $run ? substr( sanitize_key( $run ), 0, 32 ) : 'copia' . (int) $source . '_' . (int) $target . '_' . gmdate( 'YmdHis' );
		$result = $this->copy_to( (int) $source, (int) $target, $items, array(), $run );

		return true === $result;
	}

	/**
	 * The menus of a site and their locations, as a copy reads them.
	 *
	 * @param int $site_id Site.
	 * @return array Menus, locations and home URL.
	 */
	public function menus_of( $site_id ) {
		switch_to_blog( (int) $site_id );
		$menus = $this->read_menus();
		restore_current_blog();

		return $menus;
	}

	/**
	 * Writes on a site some menus read with menus_of() and changed by the caller (the menus of one
	 * language and their locations, in a conversion from WPML or Polylang). The copy can be undone
	 * like any other.
	 *
	 * @param int    $source Site the menus come from: their items point to its content.
	 * @param int    $target Target site.
	 * @param array  $menus  Menus, locations and home URL.
	 * @param string $run    Copy, to undo it: the same one when the call is repeated.
	 * @return bool Whether every menu was copied.
	 */
	public function copy_menus( $source, $target, array $menus, $run ) {
		$run = substr( sanitize_key( (string) $run ), 0, 32 );

		switch_to_blog( (int) $target );
		$ok = $this->keep_before( $run, (int) $source, (int) $target, array(), $menus, null ) && $this->write_menus( $menus, (int) $source, (int) $target );
		restore_current_blog();

		return $ok;
	}

	/**
	 * Keeps what the current (target) site has before a copy.
	 *
	 * @param string     $run    Copy.
	 * @param int        $source Source site.
	 * @param int        $target Target site (the current one).
	 * @param string[]   $names  Options the copy writes.
	 * @param array|null $menus  Menus the copy writes, null when it writes none.
	 * @param array|null $css    Stylesheet and CSS the copy writes, null when none.
	 * @param array|null $blocks Block theme settings the copy writes, null when none.
	 * @return bool Whether it is saved.
	 */
	private function keep_before( $run, $source, $target, array $names, $menus, $css, $blocks = null ) {
		$before = array( 'options' => array() );
		foreach ( $names as $name ) {
			$value                      = get_option( $name, null );
			$before['options'][ $name ] = array(
				'existed' => null !== $value,
				'value'   => $value,
			);
		}
		if ( null !== $menus ) {
			$before['menus']         = $this->read_menus();
			$before['had_locations'] = false !== get_theme_mod( 'nav_menu_locations', false );
			$before['created_menus'] = array();
			foreach ( $menus['menus'] as $menu ) {
				if ( ! get_term_by( 'slug', $menu['slug'], 'nav_menu' ) ) {
					$before['created_menus'][] = $menu['slug'];
				}
			}
		}
		if ( null !== $css ) {
			// The CSS of the theme the copy writes it for, which may not be the active one here.
			$before['css'] = array(
				'stylesheet' => (string) $css[0],
				'css'        => wp_get_custom_css( (string) $css[0] ),
				'existed'    => (bool) wp_get_custom_css_post( (string) $css[0] ),
			);
		}
		if ( null !== $blocks ) {
			$before['blocks'] = $this->snapshot_blocks( $blocks );
		}

		return $this->update_undo(
			function ( array $copies ) use ( $run, $source, $target, $before ) {
				if ( ! isset( $copies[ $run ] ) ) {
					$copies = array(
						$run => array(
							'time'    => time(),
							'source'  => (int) $source,
							'targets' => array(),
						),
					) + $copies;
				}
				// A target is kept once per copy: a repeated request never replaces what it had
				// with what the copy already wrote.
				if ( ! isset( $copies[ $run ]['targets'][ $target ] ) ) {
					$copies[ $run ]['targets'][ $target ] = $before;
				}
				return array_slice( $copies, 0, self::UNDO_KEEP, true );
			},
			function ( array $saved ) use ( $run, $target ) {
				return isset( $saved[ $run ]['targets'][ $target ] );
			}
		);
	}

	/**
	 * Adds to what a copy keeps of a target site the font files it has put there, which are
	 * known only once they are written, so undoing the copy takes them away.
	 *
	 * @param string   $run    Copy.
	 * @param int      $target Target site.
	 * @param string[] $files  Names of the files, relative to the fonts folder of the target.
	 * @return bool Whether it is saved.
	 */
	private function keep_font_files( $run, $target, array $files ) {
		$target = (int) $target;

		return $this->update_undo(
			function ( array $copies ) use ( $run, $target, $files ) {
				if ( isset( $copies[ $run ]['targets'][ $target ]['blocks'] ) ) {
					$kept = isset( $copies[ $run ]['targets'][ $target ]['blocks']['files'] ) ? (array) $copies[ $run ]['targets'][ $target ]['blocks']['files'] : array();

					$copies[ $run ]['targets'][ $target ]['blocks']['files'] = array_values( array_unique( array_merge( $kept, $files ) ) );
				}
				return $copies;
			},
			function ( array $saved ) use ( $run, $target, $files ) {
				$kept = isset( $saved[ $run ]['targets'][ $target ]['blocks']['files'] ) ? (array) $saved[ $run ]['targets'][ $target ]['blocks']['files'] : array();
				return ! array_diff( $files, $kept );
			}
		);
	}

	/**
	 * Changes the saved copies under a lock, so two copies at once never lose each other's,
	 * and checks the result.
	 *
	 * @param callable $change Receives the copies and returns them changed.
	 * @param callable $check  Receives the copies read back; whether they are right.
	 * @return bool
	 */
	private function update_undo( $change, $check ) {
		global $wpdb;
		$lock = $wpdb->base_prefix . self::UNDO_OPTION;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ) ) {
			return false;
		}
		$key = get_current_network_id() . ':' . self::UNDO_OPTION;
		wp_cache_delete( $key, 'site-options' );
		update_site_option( self::UNDO_OPTION, call_user_func( $change, $this->get_undo() ) );
		wp_cache_delete( $key, 'site-options' );
		$ok = (bool) call_user_func( $check, $this->get_undo() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );

		return $ok;
	}

	/**
	 * Lists, without changing anything, what a copy would change on a target site, in the
	 * Activity tab.
	 *
	 * @param int      $source Source site.
	 * @param int      $target Target site.
	 * @param string[] $items  What to copy.
	 * @param string[] $names  Other option names.
	 */
	private function preview_to( $source, $target, array $items, array $names ) {
		$no_store = false;
		$blocks   = $this->block_items_for( $source, $target, $items, false );
		$other    = array_intersect( $items, self::BLOCK_ITEMS ) && ! $blocks;
		switch_to_blog( $source );
		$blocks = $blocks ? $this->read_blocks( $blocks ) : null;

		$menus = in_array( 'menus', $items, true ) ? wp_list_pluck( wp_get_nav_menus(), 'name' ) : array();
		$css   = null;
		$theme   = (string) get_option( 'stylesheet' );
		$options = $this->read_options( $items, $names );
		restore_current_blog();

		switch_to_blog( $target );
		$changed          = array();
		$this->previewing = true;
		foreach ( $options as $name => $value ) {
			$value = $this->map_option( $name, $value, $source, $target );
			if ( null !== $value && maybe_serialize( get_option( $name, null ) ) !== maybe_serialize( $value ) ) {
				$changed[] = $name;
			}
		}
		$this->previewing = false;
		$css_changes = null !== $css && '' !== $css && wp_get_custom_css( $theme ) !== $css;
		restore_current_blog();

		$parts = array();
		/* translators: 1: number of options, 2: their names. */
		$parts[] = $changed ? sprintf( _n( '%1$d option would change: %2$s.', '%1$d options would change: %2$s.', count( $changed ), 'apg-multisite-suite' ), count( $changed ), implode( ', ', array_slice( $changed, 0, 40 ) ) . ( count( $changed ) > 40 ? '…' : '' ) ) : __( 'No option would change.', 'apg-multisite-suite' );
		if ( $menus ) {
			/* translators: %s: names of the menus. */
			$parts[] = sprintf( __( 'Menus that would be replaced: %s.', 'apg-multisite-suite' ), implode( ', ', $menus ) );
		}
		if ( $css_changes ) {
			$parts[] = __( 'The additional CSS would change.', 'apg-multisite-suite' );
		}
		if ( $no_store ) {
			$parts[] = __( 'WooCommerce is not active on this site: its settings are not copied.', 'apg-multisite-suite' );
		}
		if ( $other ) {
			$parts[] = self::block_theme_notice();
		}
		if ( null !== $blocks ) {
			$parts = array_merge( $parts, $this->describe_blocks( $blocks, $target ) );
		}

		APG_Multisite_Log::add(
			$this->get_id(),
			'preview',
			array(
				'blog_id'     => (int) $source,
				'target_blog' => (int) $target,
				'quantity'    => count( $changed ),
				'detail'      => array( 'message' => implode( ' ', $parts ) ),
			)
		);
	}

	/**
	 * Values of the options to copy from the current (source) site; those that do not exist are
	 * left out.
	 *
	 * @param string[] $items What to copy.
	 * @param string[] $names Other option names, with * wildcards.
	 * @return array Name => value.
	 */
	private function read_options( array $items, array $names ) {
		$options = array();
		foreach ( $this->get_option_names( $items, $names ) as $name ) {
			$value = get_option( $name, null );
			if ( null !== $value ) {
				$options[ $name ] = $value;
			}
		}

		return $options;
	}

	/**
	 * Names of the options to copy from the current (source) site.
	 *
	 * @param string[] $items What to copy.
	 * @param string[] $names Other option names, with * wildcards.
	 * @return string[]
	 */
	private function get_option_names( array $items, array $names ) {
		$result = array();

		if ( in_array( 'widgets', $items, true ) ) {
			$result[] = 'sidebars_widgets';
			$names[]  = 'widget_*';
		}


		foreach ( $names as $name ) {
			$name = preg_replace( '/[^A-Za-z0-9_\-\.\*]/', '', (string) $name );
			if ( '' === $name ) {
				continue;
			}
			if ( '*' === substr( $name, -1 ) ) {
				$result = array_merge( $result, $this->find_options( $name ) );
			} else {
				$result[] = $name;
			}
		}

		return array_values( array_filter( array_unique( $result ), array( $this, 'is_copyable' ) ) );
	}

	/**
	 * Whether an option of the current site may be copied: not one that identifies the site or
	 * belongs to WordPress, nor a transient, nor what this plugin keeps for that site.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private function is_copyable( $name ) {
		$blocked = array_merge( self::BLOCKED_OPTIONS, array( $GLOBALS['wpdb']->get_blog_prefix() . 'user_roles' ) );

		// The role definitions of ANY site (wp_user_roles, wp_3_user_roles…) are never copied:
		// a stale one from another site would become the live roles of the target.
		return ! in_array( $name, $blocked, true ) && 0 !== strpos( $name, '_transient' ) && 0 !== strpos( $name, '_site_transient' ) && 0 !== strpos( $name, self::OWN_PREFIX ) && 'user_roles' !== substr( $name, -10 );
	}

	/**
	 * Names of the options of the current site that start with a prefix ending in *.
	 *
	 * @param string $pattern Prefix followed by *.
	 * @return string[]
	 */
	private function find_options( $pattern ) {
		global $wpdb;

		$prefix = rtrim( $pattern, '*' );
		if ( strlen( $prefix ) < 3 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Options listed by prefix, on demand.
		return (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
	}

	/**
	 * Maps the content references of an option to the target site.
	 *
	 * @param string $name   Option name.
	 * @param mixed  $value  Option value.
	 * @param int    $source Source site.
	 * @param int    $target Target site.
	 * @return mixed Value for the target; null when the option is not to be written there.
	 */
	private function map_option( $name, $value, $source, $target ) {
		// The menu of a Navigation Menu widget, found by its slug: the same number is another menu
		// here, or none.
		if ( 'widget_nav_menu' === $name && is_array( $value ) ) {
			foreach ( $value as $key => $instance ) {
				if ( is_array( $instance ) && ! empty( $instance['nav_menu'] ) ) {
					$value[ $key ]['nav_menu'] = $this->menu_here( (int) $instance['nav_menu'], $source );
				}
			}
		}


		return $value;
	}

	/**
	 * The menu of the current (target) site with the slug of a menu of the source site.
	 *
	 * @param int $menu_id Menu of the source site.
	 * @param int $source  Source site.
	 * @return int Menu ID here, 0 when there is none.
	 */
	private function menu_here( $menu_id, $source ) {
		switch_to_blog( (int) $source );
		$menu = get_term( (int) $menu_id, 'nav_menu' );
		restore_current_blog();

		$here = $menu instanceof WP_Term ? get_term_by( 'slug', $menu->slug, 'nav_menu' ) : false;

		return $here instanceof WP_Term ? (int) $here->term_id : 0;
	}


	/**
	 * Reads the menus of the current (source) site.
	 *
	 * @return array
	 */
	private function read_menus() {
		$menus = array();

		foreach ( wp_get_nav_menus() as $menu ) {
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'any' ) ) as $item ) {
				$meta = array();
				foreach ( (array) get_post_meta( $item->ID ) as $key => $values ) {
					// The standard fields go through wp_update_nav_menu_item(); every other field
					// (mega menus, icons, fields of the theme) is copied as it is, with all its values.
					if ( in_array( $key, array( '_menu_item_type', '_menu_item_menu_item_parent', '_menu_item_object_id', '_menu_item_object', '_menu_item_target', '_menu_item_classes', '_menu_item_xfn', '_menu_item_url', '_menu_item_orphaned', '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date' ), true ) ) {
						continue;
					}
					$meta[ $key ] = array_map( 'maybe_unserialize', (array) $values );
				}
				$items[] = array(
					'id'          => (int) $item->ID,
					'parent'      => (int) $item->menu_item_parent,
					'type'        => $item->type,
					'object'      => $item->object,
					'object_id'   => (int) $item->object_id,
					'title'       => $item->post_title,
					// What the menu shows: the title of the page or category when the item has none.
					'label'       => $item->title,
					'url'         => $item->url,
					'description' => $item->post_content,
					'attr_title'  => $item->post_excerpt,
					'target'      => $item->target,
					'classes'     => implode( ' ', array_filter( (array) $item->classes ) ),
					'xfn'         => $item->xfn,
					'position'    => (int) $item->menu_order,
					'status'      => $item->post_status,
					'metas'       => $meta,
				);
			}
			$menus[] = array(
				'name'  => $menu->name,
				'slug'  => $menu->slug,
				'id'    => (int) $menu->term_id,
				'items' => $items,
			);
		}

		return array(
			'menus'     => $menus,
			'locations' => get_nav_menu_locations(),
			'home'      => home_url(),
		);
	}

	/**
	 * Writes the menus on the current (target) site, replacing the menus with the same slug.
	 *
	 * @param array $data   Menus read from the source site.
	 * @param int   $source Source site.
	 * @param int   $target Target site.
	 * @return bool Whether every menu was written.
	 */
	private function write_menus( array $data, $source, $target ) {
		$menu_ids = array();
		$home     = home_url();
		$ok       = true;
		// Putting a site's own menus back (undo) keeps the status of every item; a copy publishes them.
		$own = (int) $source === (int) $target;

		foreach ( $data['menus'] as $menu ) {
			$existing = get_term_by( 'slug', $menu['slug'], 'nav_menu' );

			// The items the menu had go only once every new one is in place.
			$old_items = array();
			if ( $existing instanceof WP_Term ) {
				$menu_id   = (int) $existing->term_id;
				$old_items = wp_list_pluck( (array) wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'any' ) ), 'ID' );
			} else {
				$menu_id = wp_create_nav_menu( $menu['name'] );
				if ( ! is_wp_error( $menu_id ) && $menu_id ) {
					// The slug of the source menu: the one a later copy and its undo look for.
					wp_update_term( (int) $menu_id, 'nav_menu', array( 'slug' => $menu['slug'] ) );
					clean_term_cache( (int) $menu_id, 'nav_menu' );
					$created = get_term( (int) $menu_id, 'nav_menu' );
					if ( ! $created instanceof WP_Term || $created->slug !== $menu['slug'] ) {
						wp_delete_nav_menu( (int) $menu_id );
						$menu_id = new WP_Error( 'slug', 'slug' );
					}
				}
				if ( is_wp_error( $menu_id ) || ! $menu_id ) {
					$ok = false;
					$this->log_menu_failure( $source, $target, $menu['slug'] );
					continue;
				}
			}

			$item_ids = array();
			$failed   = false;

			foreach ( $menu['items'] as $item ) {
				$args = array(
					'menu-item-title'       => $item['title'],
					'menu-item-description' => $item['description'],
					'menu-item-attr-title'  => $item['attr_title'],
					'menu-item-target'      => $item['target'],
					'menu-item-classes'     => $item['classes'],
					'menu-item-xfn'         => $item['xfn'],
					'menu-item-position'    => $item['position'],
					'menu-item-status'      => $own && ! empty( $item['status'] ) ? $item['status'] : 'publish',
					'menu-item-parent-id'   => isset( $item_ids[ $item['parent'] ] ) ? $item_ids[ $item['parent'] ] : 0,
				);

				$mapped = 0;
				if ( $own && in_array( $item['type'], array( 'post_type', 'taxonomy' ), true ) ) {
					// Putting a site's own menus back (undo): the same objects.
					$mapped = (int) $item['object_id'];
				} elseif ( 'post_type' === $item['type'] ) {
					$mapped = APG_Multisite_Translations::get_translation( $source, 'post', $item['object_id'], $target );
				} elseif ( 'taxonomy' === $item['type'] ) {
					$mapped = APG_Multisite_Translations::get_translation( $source, 'term', $item['object_id'], $target );
				}

				if ( $mapped ) {
					$args['menu-item-type']      = $item['type'];
					$args['menu-item-object']    = $item['object'];
					$args['menu-item-object-id'] = $mapped;
				} else {
					// No equivalent on this site: a custom link, to the target site when it is local,
					// with the text the menu showed (an item of a page has no title of its own).
					$args['menu-item-type'] = 'custom';
					$args['menu-item-url']  = self::move_url( (string) $item['url'], (string) $data['home'], $home );
					if ( '' === (string) $item['title'] && ! empty( $item['label'] ) ) {
						$args['menu-item-title'] = (string) $item['label'];
					}
				}

				$new_item = wp_update_nav_menu_item( $menu_id, 0, wp_slash( $args ) );
				if ( is_wp_error( $new_item ) || ! $new_item ) {
					$failed = true;
					break;
				}

				$item_ids[ $item['id'] ] = (int) $new_item;
				// Every value of every field; copies kept before this format had one value each.
				$fields = isset( $item['metas'] ) ? (array) $item['metas'] : array_map(
					function ( $value ) {
						return array( $value );
					},
					isset( $item['meta'] ) ? (array) $item['meta'] : array()
				);
				foreach ( $fields as $key => $values ) {
					delete_post_meta( $new_item, $key );
					foreach ( (array) $values as $value ) {
						if ( ! add_post_meta( $new_item, $key, wp_slash( $value ) ) ) {
							$failed = true;
						}
					}
				}
				if ( $failed ) {
					break;
				}
			}

			// A menu that could not be copied whole stays as it was, and the failure is logged.
			$discard = $failed ? array_values( $item_ids ) : $old_items;
			foreach ( $discard as $item_id ) {
				wp_delete_post( (int) $item_id, true );
				if ( get_post( (int) $item_id ) ) {
					// An item that stays would leave the menu with old and new items at once.
					$ok = false;
				}
			}
			if ( $failed ) {
				$ok = false;
				$this->log_menu_failure( $source, $target, $menu['slug'] );
				continue;
			}
			$menu_ids[ $menu['id'] ] = (int) $menu_id;
		}

		$locations = array();
		foreach ( (array) $data['locations'] as $location => $menu_id ) {
			if ( isset( $menu_ids[ (int) $menu_id ] ) ) {
				$locations[ $location ] = $menu_ids[ (int) $menu_id ];
			}
		}
		if ( $locations ) {
			set_theme_mod( 'nav_menu_locations', array_merge( (array) get_theme_mod( 'nav_menu_locations', array() ), $locations ) );
			$saved = (array) get_theme_mod( 'nav_menu_locations', array() );
			foreach ( $locations as $location => $menu_id ) {
				$ok = $ok && isset( $saved[ $location ] ) && (int) $saved[ $location ] === (int) $menu_id;
			}
		}

		return $ok;
	}

	/**
	 * Logs a menu that could not be copied whole: it was left as it was.
	 *
	 * @param int    $source Source site.
	 * @param int    $target Target site.
	 * @param string $slug   Menu slug.
	 */
	private function log_menu_failure( $source, $target, $slug ) {
		APG_Multisite_Log::add(
			$this->get_id(),
			'menu',
			array(
				'status'      => 'failed',
				'blog_id'     => (int) $source,
				'target_blog' => (int) $target,
				'reference'   => (string) $slug,
			)
		);
	}

	/**
	 * Whether any site of the network uses a block theme.
	 *
	 * @return bool
	 */
	private static function network_has_block_theme() {
		foreach ( APG_Multisite_Network::instance()->get_site_ids() as $site_id ) {
			$theme = wp_get_theme( (string) get_blog_option( $site_id, 'stylesheet', '' ) );
			if ( $theme->exists() && $theme->is_block_theme() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Why the block theme settings are not copied to a site.
	 *
	 * @return string
	 */
	private static function block_theme_notice() {
		return __( 'The source and target sites do not use the same block theme: their navigation menus, templates, global styles and fonts are not copied.', 'apg-multisite-suite' );
	}

	/**
	 * Block theme settings that can be copied from one site to another: none unless both use the
	 * same block theme, since templates and styles belong to a theme and a menu of blocks means
	 * nothing to a classic theme.
	 *
	 * @param int      $source Source site.
	 * @param int      $target Target site.
	 * @param string[] $items  What to copy.
	 * @param bool     $log    Whether to log the settings left out.
	 * @return string[]
	 */
	private function block_items_for( $source, $target, array $items, $log ) {
		$blocks = array_values( array_intersect( $items, self::BLOCK_ITEMS ) );
		if ( ! $blocks ) {
			return array();
		}

		$stylesheet = (string) get_blog_option( (int) $source, 'stylesheet', '' );
		$theme      = wp_get_theme( $stylesheet );
		if ( '' !== $stylesheet && (string) get_blog_option( (int) $target, 'stylesheet', '' ) === $stylesheet && $theme->exists() && $theme->is_block_theme() ) {
			return $blocks;
		}

		if ( $log ) {
			$this->log_block_failure( $source, $target, '', self::block_theme_notice() );
		}

		return array();
	}

	/**
	 * Logs block theme settings that were not copied.
	 *
	 * @param int    $source    Source site.
	 * @param int    $target    Target site.
	 * @param string $reference What was not copied.
	 * @param string $message   Why.
	 */
	private function log_block_failure( $source, $target, $reference, $message ) {
		APG_Multisite_Log::add(
			$this->get_id(),
			'block_settings',
			array(
				'status'      => 'failed',
				'blog_id'     => (int) $source,
				'target_blog' => (int) $target,
				'reference'   => (string) $reference,
				'detail'      => array( 'message' => (string) $message ),
			)
		);
	}

	/**
	 * Posts of the current site of a block type, of the active theme when they belong to one.
	 *
	 * @param string   $type   Post type.
	 * @param string   $slug   Slug, '' for every one.
	 * @param string   $theme  Theme (term of wp_theme), '' when the type has none.
	 * @param int|null $parent_id Parent post, null for any.
	 * @return WP_Post[]
	 */
	private static function block_posts( $type, $slug = '', $theme = '', $parent_id = null ) {
		$args = array(
			'post_type'        => $type,
			'post_status'      => 'any',
			'numberposts'      => '' === $slug ? -1 : 1,
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'suppress_filters' => true,
		);
		if ( '' !== $slug ) {
			$args['name'] = $slug;
		}
		if ( '' !== $theme ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- As core finds the templates of a theme.
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'wp_theme',
					'field'    => 'name',
					'terms'    => $theme,
				),
			);
		}
		if ( null !== $parent_id ) {
			$args['post_parent'] = (int) $parent_id;
		}

		return get_posts( $args );
	}

	/**
	 * A post of a block type as a copy keeps it: fields, every meta value and its terms.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	private static function export_block_post( WP_Post $post ) {
		$meta = array();
		foreach ( (array) get_post_meta( $post->ID ) as $key => $values ) {
			if ( ! in_array( $key, self::BLOCK_META_SKIP, true ) ) {
				$meta[ $key ] = array_map( 'maybe_unserialize', (array) $values );
			}
		}
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$names = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $names ) && $names ) {
				$terms[ $taxonomy ] = $names;
			}
		}

		return array(
			'id'      => (int) $post->ID,
			'type'    => $post->post_type,
			'slug'    => $post->post_name,
			'title'   => $post->post_title,
			'content' => $post->post_content,
			'excerpt' => $post->post_excerpt,
			'status'  => $post->post_status,
			'meta'    => $meta,
			'terms'   => $terms,
		);
	}

	/**
	 * Key of a font face inside its family: style, weight and range of characters.
	 *
	 * @param string $content Settings of the face, JSON.
	 * @return string
	 */
	private static function font_face_key( $content ) {
		$face = json_decode( (string) $content, true );
		$face = is_array( $face ) ? $face : array();

		return strtolower( implode( '|', array( isset( $face['fontStyle'] ) ? (string) $face['fontStyle'] : 'normal', isset( $face['fontWeight'] ) ? (string) $face['fontWeight'] : '400', isset( $face['unicodeRange'] ) ? (string) $face['unicodeRange'] : '' ) ) );
	}

	/**
	 * Reads the block theme settings of the current (source) site.
	 *
	 * @param string[] $items Block items to copy.
	 * @return array Theme, addresses and the posts to copy.
	 */
	private function read_blocks( array $items ) {
		$theme = (string) get_option( 'stylesheet' );
		$fonts = wp_get_font_dir();
		$data  = array(
			'items'      => $items,
			'theme'      => $theme,
			'home'       => home_url(),
			'fonts_url'  => untrailingslashit( (string) $fonts['baseurl'] ),
			'fonts_path' => untrailingslashit( (string) $fonts['basedir'] ),
			'menus'      => array(),
			'patterns'   => array(),
			'posts'      => array(),
		);

		// Slugs of the menus and synced patterns, to find their equivalents by them.
		foreach ( self::block_posts( 'wp_navigation' ) as $post ) {
			$data['menus'][ (int) $post->ID ] = $post->post_name;
			if ( in_array( 'block_menus', $items, true ) ) {
				$data['posts'][] = array( 'kind' => 'menu' ) + self::export_block_post( $post );
			}
		}
		foreach ( self::block_posts( 'wp_block' ) as $post ) {
			$data['patterns'][ (int) $post->ID ] = $post->post_name;
		}

		if ( in_array( 'templates', $items, true ) ) {
			foreach ( array( 'wp_template_part', 'wp_template' ) as $type ) {
				foreach ( self::block_posts( $type, '', $theme ) as $post ) {
					$data['posts'][] = array( 'kind' => 'template' ) + self::export_block_post( $post );
				}
			}
		}

		if ( in_array( 'global_styles', $items, true ) ) {
			foreach ( self::block_posts( 'wp_global_styles', 'wp-global-styles-' . rawurlencode( $theme ), $theme ) as $post ) {
				$data['posts'][] = array( 'kind' => 'styles' ) + self::export_block_post( $post );
			}
		}

		if ( in_array( 'fonts', $items, true ) ) {
			foreach ( self::block_posts( 'wp_font_family' ) as $post ) {
				$family          = array( 'kind' => 'font' ) + self::export_block_post( $post );
				$family['faces'] = array();
				foreach ( self::block_posts( 'wp_font_face', '', '', $post->ID ) as $face ) {
					$family['faces'][] = self::export_block_post( $face );
				}
				$data['posts'][] = $family;
			}
		}

		return $data;
	}

	/**
	 * The post of the current (target) site a copied post goes to: the same type and slug, of the
	 * same theme for templates and styles.
	 *
	 * @param array  $entry Post read from the source site.
	 * @param string $theme Theme.
	 * @return WP_Post|null
	 */
	private static function block_post_here( array $entry, $theme ) {
		$posts = self::block_posts( $entry['type'], $entry['slug'], in_array( $entry['kind'], array( 'template', 'styles' ), true ) ? $theme : '' );

		return $posts ? $posts[0] : null;
	}

	/**
	 * What the current (target) site has of the block theme settings a copy writes, to undo it.
	 *
	 * @param array $data Settings read from the source site.
	 * @return array
	 */
	private function snapshot_blocks( array $data ) {
		$before = array(
			'theme' => $data['theme'],
			'posts' => array(),
		);
		foreach ( $data['posts'] as $entry ) {
			$post = self::block_post_here( $entry, $data['theme'] );
			$kept = array(
				'kind'    => $entry['kind'],
				'type'    => $entry['type'],
				'slug'    => $entry['slug'],
				'existed' => null !== $post,
			);
			if ( null !== $post ) {
				$kept['post'] = self::export_block_post( $post );
				if ( 'font' === $entry['kind'] ) {
					$kept['faces'] = array_map( array( __CLASS__, 'export_block_post' ), self::block_posts( 'wp_font_face', '', '', $post->ID ) );
				}
			}
			$before['posts'][] = $kept;
		}

		return $before;
	}

	/**
	 * Writes a post of a block type on the current site, in place of the one it has, and checks
	 * it was saved as it was meant to.
	 *
	 * @param array        $entry    Post: type, slug, title, content, excerpt, status, meta, terms.
	 * @param WP_Post|null $existing Post it replaces, null to create one.
	 * @param int          $parent_id Parent post (the family of a font face).
	 * @return int Post ID, 0 when it could not be written.
	 */
	private static function put_block_post( array $entry, $existing, $parent_id = 0 ) {
		$post = array(
			'post_type'    => $entry['type'],
			'post_name'    => $entry['slug'],
			'post_title'   => $entry['title'],
			'post_content' => $entry['content'],
			'post_excerpt' => $entry['excerpt'],
			'post_status'  => $entry['status'],
			'post_parent'  => (int) $parent_id,
		);
		if ( $existing instanceof WP_Post ) {
			$post['ID'] = (int) $existing->ID;
			$id         = wp_update_post( wp_slash( $post ), true );
		} else {
			$id = wp_insert_post( wp_slash( $post ), true );
		}
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		$id = (int) $id;

		foreach ( isset( $entry['terms'] ) ? (array) $entry['terms'] : array() as $taxonomy => $names ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				wp_set_object_terms( $id, (array) $names, $taxonomy );
			}
		}
		self::put_block_meta( $id, isset( $entry['meta'] ) ? (array) $entry['meta'] : array() );

		clean_post_cache( $id );
		$saved = get_post( $id );

		return $saved instanceof WP_Post && $saved->post_content === $entry['content'] && $saved->post_type === $entry['type'] ? $id : 0;
	}

	/**
	 * Leaves a post with exactly these meta fields, every value of each.
	 *
	 * @param int   $id   Post ID.
	 * @param array $meta Key => values.
	 */
	private static function put_block_meta( $id, array $meta ) {
		foreach ( array_keys( (array) get_post_meta( $id ) ) as $key ) {
			if ( ! isset( $meta[ $key ] ) && ! in_array( $key, self::BLOCK_META_SKIP, true ) ) {
				delete_post_meta( $id, $key );
			}
		}
		foreach ( $meta as $key => $values ) {
			delete_post_meta( $id, $key );
			foreach ( (array) $values as $value ) {
				add_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Deletes a post of a block type. The files of a font face are not deleted with it: they can
	 * be shared with the source site (a network with one uploads folder).
	 *
	 * @param int $id Post ID.
	 * @return bool Whether it is gone.
	 */
	private static function delete_block_post( $id ) {
		$id = (int) $id;
		if ( 'wp_font_family' === get_post_type( $id ) ) {
			foreach ( self::block_posts( 'wp_font_face', '', '', $id ) as $face ) {
				self::delete_block_post( $face->ID );
			}
		}
		delete_post_meta( $id, '_wp_font_face_file' );
		wp_delete_post( $id, true );
		clean_post_cache( $id );

		return ! get_post( $id );
	}

	/**
	 * Content of a navigation menu or a template for the target (current) site: links to pages and
	 * terms point to their translations, menus and synced patterns to the ones with the same slug.
	 *
	 * @param string $content Block markup.
	 * @param array  $data    Settings read from the source site.
	 * @param array  $menus   Menus copied in this run: source ID => target ID.
	 * @param int    $source  Source site.
	 * @param int    $target  Target site.
	 * @return string
	 */
	private function map_block_content( $content, array $data, array $menus, $source, $target ) {
		if ( false === strpos( (string) $content, '<!-- wp:' ) ) {
			return (string) $content;
		}
		$home = home_url();

		return (string) preg_replace_callback(
			'/<!-- wp:(block|navigation|navigation-link|navigation-submenu) (\{.*?\}) (\/)?-->/s',
			function ( $found ) use ( $data, $menus, $source, $target, $home ) {
				$attributes = json_decode( $found[2], true );
				if ( ! is_array( $attributes ) ) {
					return $found[0];
				}
				if ( 'block' === $found[1] || 'navigation' === $found[1] ) {
					if ( empty( $attributes['ref'] ) || ! is_numeric( $attributes['ref'] ) ) {
						return $found[0];
					}
					$ref = (int) $attributes['ref'];
					if ( 'navigation' === $found[1] ) {
						$here = isset( $menus[ $ref ] ) ? $menus[ $ref ] : 0;
						if ( ! $here && isset( $data['menus'][ $ref ] ) ) {
							$posts = self::block_posts( 'wp_navigation', $data['menus'][ $ref ] );
							$here  = $posts ? (int) $posts[0]->ID : 0;
						}
						// Without one the block shows the menu WordPress falls back to, not another by ID.
						if ( $here ) {
							$attributes['ref'] = $here;
						} else {
							unset( $attributes['ref'] );
						}
					} else {
						$here = (int) APG_Multisite_Translations::get_translation( $source, 'post', $ref, $target );
						if ( ! $here && isset( $data['patterns'][ $ref ] ) ) {
							$posts = self::block_posts( 'wp_block', $data['patterns'][ $ref ] );
							$here  = $posts ? (int) $posts[0]->ID : 0;
						}
						if ( $here ) {
							$attributes['ref'] = $here;
						}
					}
				} else {
					$kind = isset( $attributes['kind'] ) ? (string) $attributes['kind'] : '';
					$here = 0;
					if ( ! empty( $attributes['id'] ) && is_numeric( $attributes['id'] ) && in_array( $kind, array( 'post-type', 'taxonomy' ), true ) ) {
						$here = (int) APG_Multisite_Translations::get_translation( $source, 'taxonomy' === $kind ? 'term' : 'post', (int) $attributes['id'], $target );
					}
					if ( $here ) {
						$link              = 'taxonomy' === $kind ? get_term_link( $here ) : get_permalink( $here );
						$attributes['id']  = $here;
						$attributes['url'] = is_string( $link ) ? $link : ( isset( $attributes['url'] ) ? $attributes['url'] : '' );
					} else {
						// As the classic menus: a custom link, to the target site when it is local.
						unset( $attributes['id'] );
						if ( in_array( $kind, array( 'post-type', 'taxonomy' ), true ) ) {
							$attributes['kind'] = 'custom';
						}
						if ( isset( $attributes['url'] ) && is_string( $attributes['url'] ) ) {
							$attributes['url'] = self::move_url( $attributes['url'], (string) $data['home'], $home );
						}
					}
				}

				return '<!-- wp:' . $found[1] . ' ' . serialize_block_attributes( $attributes ) . ' ' . $found[3] . '-->';
			},
			(string) $content
		);
	}

	/**
	 * Addresses of the fonts of the source site in some content, changed to the fonts folder of
	 * the current (target) site. JSON content keeps its slashes escaped, so both forms are changed.
	 *
	 * @param string $content Content.
	 * @param string $from    Fonts address of the source site.
	 * @param array  $renamed Files renamed on the target: old name => new name.
	 * @return string
	 */
	private static function move_font_urls( $content, $from, array $renamed = array() ) {
		$to = untrailingslashit( (string) wp_get_font_dir()['baseurl'] );
		if ( '' === $from || $from === $to ) {
			return (string) $content;
		}
		$pairs = array( $from . '/' => $to . '/' );
		foreach ( $renamed as $old => $new ) {
			$pairs[ $from . '/' . $old ] = $to . '/' . $new;
		}
		foreach ( $pairs as $old => $new ) {
			$pairs[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
		}

		return strtr( (string) $content, $pairs );
	}

	/**
	 * Copies a font file of the source site to the fonts folder of the current (target) site,
	 * unless both share the folder or it is already there. A different file with the same name
	 * gets a new one.
	 *
	 * @param string $file    Name of the file, relative to the fonts folder.
	 * @param string $from    Fonts folder of the source site.
	 * @param bool   $created Set to whether the file was written here (it was not before).
	 * @return string Name of the file here, '' when it could not be copied.
	 */
	private static function copy_font_file( $file, $from, &$created = false ) {
		$created = false;
		$file = (string) $file;
		$dir  = untrailingslashit( (string) wp_font_dir()['basedir'] );
		if ( '' === $file || 0 !== validate_file( $file ) ) {
			return '';
		}
		if ( $dir === $from ) {
			return $file;
		}
		$origin = $from . '/' . $file;
		if ( ! is_file( $origin ) ) {
			// Nothing to copy: the face keeps pointing to the name it had.
			return $file;
		}
		$destination = $dir . '/' . $file;
		if ( is_file( $destination ) ) {
			if ( md5_file( $destination ) === md5_file( $origin ) ) {
				return $file;
			}
			$file        = wp_unique_filename( dirname( $destination ), basename( $file ) );
			$destination = dirname( $destination ) . '/' . $file;
			$file        = ltrim( substr( $destination, strlen( $dir ) ), '/' );
		}
		wp_mkdir_p( dirname( $destination ) );
		$created = copy( $origin, $destination );

		return $created ? $file : '';
	}

	/**
	 * Writes on the current (target) site the block theme settings read from the source site:
	 * menus first, so the templates find them.
	 *
	 * @param array $data   Settings read from the source site.
	 * @param int   $source Source site.
	 * @param int   $target Target site.
	 * @return bool Whether everything was written.
	 */
	private function write_blocks( array $data, $source, $target ) {
		$ok                 = true;
		$menus              = array();
		$order              = array( 'menu', 'font', 'template', 'styles' );
		$this->font_files   = array();
		$this->font_renamed = array();
		usort(
			$data['posts'],
			function ( $a, $b ) use ( $order ) {
				return array_search( $a['kind'], $order, true ) - array_search( $b['kind'], $order, true );
			}
		);

		foreach ( $data['posts'] as $entry ) {
			$existing = self::block_post_here( $entry, $data['theme'] );
			if ( 'menu' === $entry['kind'] || 'template' === $entry['kind'] ) {
				$entry['content'] = $this->map_block_content( $entry['content'], $data, $menus, $source, $target );
				// Images, covers, galleries, files, videos and backgrounds: their equivalents here,
				// as a duplicate maps them, so the copy never shows an attachment of another site.
				$entry['content'] = APG_Multisite_Cloner::map_content_media( $entry['content'], $source, $target );
			} elseif ( 'styles' === $entry['kind'] ) {
				// The fonts are written first: a file renamed here is named so in the styles too.
				$entry['content'] = self::move_font_urls( $entry['content'], $data['fonts_url'], $this->font_renamed );
				$entry['content'] = APG_Multisite_Media_Mapper::map_background_images( $entry['content'], $source, $target );
			}

			if ( 'font' === $entry['kind'] ) {
				$id = $this->write_font( $entry, $existing, $data );
			} else {
				$id = self::put_block_post( $entry, $existing );
			}

			if ( ! $id ) {
				$ok = false;
				/* translators: %s: type of post (wp_template, wp_navigation…). */
				$this->log_block_failure( $source, $target, $entry['slug'], sprintf( __( 'This %s could not be written on the target site.', 'apg-multisite-suite' ), $entry['type'] ) );
			} elseif ( 'menu' === $entry['kind'] ) {
				$menus[ (int) $entry['id'] ] = $id;
			}
		}

		self::clean_block_caches();

		return $ok;
	}

	/**
	 * Writes a font family and its faces, with their files, on the current (target) site. Faces of
	 * the target that the source does not have are kept.
	 *
	 * @param array        $entry    Family read from the source site, with its faces.
	 * @param WP_Post|null $existing Family it replaces, null to create one.
	 * @param array        $data     Settings read from the source site.
	 * @return int Family ID, 0 when something could not be written.
	 */
	private function write_font( array $entry, $existing, array $data ) {
		$id = self::put_block_post( $entry, $existing );
		if ( ! $id ) {
			return 0;
		}

		$here = array();
		foreach ( self::block_posts( 'wp_font_face', '', '', $id ) as $face ) {
			$here[ self::font_face_key( $face->post_content ) ] = $face;
		}

		$ok = true;
		foreach ( $entry['faces'] as $face ) {
			$files   = isset( $face['meta']['_wp_font_face_file'] ) ? (array) $face['meta']['_wp_font_face_file'] : array();
			$renamed = array();
			foreach ( $files as $index => $file ) {
				$created = false;
				$copied  = self::copy_font_file( $file, $data['fonts_path'], $created );
				if ( '' === $copied ) {
					$ok = false;
					continue 2;
				}
				if ( $created ) {
					$this->font_files[] = $copied;
				}
				if ( $copied !== $file ) {
					$this->font_renamed[ $file ] = $copied;
				}
				$renamed[ $file ] = $copied;
				$files[ $index ]  = $copied;
			}
			if ( $files ) {
				$face['meta']['_wp_font_face_file'] = $files;
			}
			$face['content'] = self::move_font_urls( $face['content'], $data['fonts_url'], $renamed );
			$key             = self::font_face_key( $face['content'] );
			$ok              = self::put_block_post( $face, isset( $here[ $key ] ) ? $here[ $key ] : null, $id ) && $ok;
		}

		return $ok ? $id : 0;
	}

	/**
	 * Gives the current (target) site back the block theme settings it had before a copy.
	 *
	 * @param array $before What it had, from snapshot_blocks().
	 * @return bool Whether everything is as it was.
	 */
	private function restore_blocks( array $before ) {
		$ok    = true;
		$theme = isset( $before['theme'] ) ? (string) $before['theme'] : '';

		foreach ( isset( $before['posts'] ) ? (array) $before['posts'] : array() as $kept ) {
			$now = self::block_post_here( $kept, $theme );
			if ( empty( $kept['existed'] ) ) {
				// The copy created it: it goes.
				if ( null !== $now ) {
					$ok = self::delete_block_post( $now->ID ) && $ok;
				}
				continue;
			}

			$id = self::put_block_post( $kept['post'], $now );
			if ( ! $id ) {
				$ok = false;
				continue;
			}
			if ( 'font' === $kept['kind'] ) {
				$faces = array();
				foreach ( isset( $kept['faces'] ) ? (array) $kept['faces'] : array() as $face ) {
					$faces[ (int) $face['id'] ] = $face;
				}
				foreach ( self::block_posts( 'wp_font_face', '', '', $id ) as $face ) {
					if ( ! isset( $faces[ (int) $face->ID ] ) ) {
						$ok = self::delete_block_post( $face->ID ) && $ok;
					}
				}
				foreach ( $faces as $face_id => $face ) {
					$current = get_post( $face_id );
					$ok      = self::put_block_post( $face, $current instanceof WP_Post && 'wp_font_face' === $current->post_type ? $current : null, $id ) && $ok;
				}
			}
		}

		if ( ! empty( $before['files'] ) ) {
			$ok = self::delete_font_files( (array) $before['files'] ) && $ok;
		}

		self::clean_block_caches();

		return $ok;
	}

	/**
	 * Deletes from the fonts folder of the current (target) site the files a copy put there, once
	 * the copy is undone: those no font face of the site names any more.
	 *
	 * @param string[] $files Names of the files, relative to the fonts folder.
	 * @return bool Whether they are gone.
	 */
	private static function delete_font_files( array $files ) {
		$used = array();
		foreach ( self::block_posts( 'wp_font_face' ) as $face ) {
			foreach ( (array) get_post_meta( $face->ID, '_wp_font_face_file' ) as $file ) {
				$used[] = (string) $file;
			}
		}

		$ok  = true;
		$dir = untrailingslashit( (string) wp_get_font_dir()['basedir'] );
		foreach ( $files as $file ) {
			$file = (string) $file;
			if ( '' === $file || 0 !== validate_file( $file ) || in_array( $file, $used, true ) ) {
				continue;
			}
			$path = $dir . '/' . $file;
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
				$ok = ! is_file( $path ) && $ok;
			}
		}

		return $ok;
	}

	/**
	 * Forgets what WordPress keeps of the theme.json data of the current site, so the copied
	 * styles and fonts show at once.
	 */
	private static function clean_block_caches() {
		if ( function_exists( 'wp_clean_theme_json_cache' ) ) {
			wp_clean_theme_json_cache();
		}
		if ( class_exists( 'WP_Theme_JSON_Resolver' ) ) {
			WP_Theme_JSON_Resolver::clean_cached_data();
		}
	}

	/**
	 * Lines of a simulation about the block theme settings.
	 *
	 * @param array $data   Settings read from the source site.
	 * @param int   $target Target site.
	 * @return string[]
	 */
	private function describe_blocks( array $data, $target ) {
		$names = array(
			'menu'     => array(),
			'template' => array(),
			'styles'   => array(),
			'font'     => array(),
		);
		switch_to_blog( (int) $target );
		foreach ( $data['posts'] as $entry ) {
			$here = self::block_post_here( $entry, $data['theme'] );
			if ( null === $here || $here->post_content !== $entry['content'] || 'font' === $entry['kind'] ) {
				$names[ $entry['kind'] ][] = '' !== (string) $entry['title'] ? $entry['title'] : $entry['slug'];
			}
		}
		restore_current_blog();

		$parts = array();
		if ( $names['menu'] ) {
			/* translators: %s: names of the menus. */
			$parts[] = sprintf( __( 'Navigation menus that would be replaced or created: %s.', 'apg-multisite-suite' ), implode( ', ', $names['menu'] ) );
		}
		if ( $names['template'] ) {
			/* translators: %s: names of the templates. */
			$parts[] = sprintf( __( 'Templates and template parts that would be replaced or created: %s.', 'apg-multisite-suite' ), implode( ', ', $names['template'] ) );
		}
		if ( $names['styles'] ) {
			$parts[] = __( 'The global styles would change.', 'apg-multisite-suite' );
		}
		if ( $names['font'] ) {
			/* translators: %s: names of the font families. */
			$parts[] = sprintf( __( 'Font families that would be copied: %s.', 'apg-multisite-suite' ), implode( ', ', $names['font'] ) );
		}
		if ( ! $data['posts'] ) {
			$parts[] = __( 'The source site has no navigation menus, templates, global styles or fonts of its own to copy.', 'apg-multisite-suite' );
		}

		return $parts;
	}

}
