<?php
/**
 * Groups of sites.
 *
 * Named groups of sites of the network ("Stores", "EU languages", "Customer X"), kept in one
 * network option. The free plugin manages them in Sites → Site Groups and in the list of sites
 * (column, filter and bulk actions); the Pro one also offers them in every multiple selector of
 * sites of the plugin, to choose all the sites of a group at once.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Groups of sites: storage, public API and screens.
 */
final class APG_Multisite_Site_Groups {

	/**
	 * Network option with the groups: slug => array( 'name' => string, 'sites' => int[] ).
	 */
	const OPTION = 'apg_multisite_site_groups';

	/**
	 * Slug of the screen, under Sites.
	 */
	const PAGE = 'apg-multisite-site-groups';

	/**
	 * Query argument of the list of sites that filters it by group.
	 */
	const FILTER = 'apg_group';

	/**
	 * Prefix of the bulk actions of the list of sites that add sites to a group.
	 */
	const BULK_ADD = 'apg_group_add__';

	/**
	 * Prefix of the bulk actions of the list of sites that remove sites from a group.
	 */
	const BULK_REMOVE = 'apg_group_remove__';

	/**
	 * Nonce action of the form that creates or edits a group.
	 */
	const SAVE_ACTION = 'apg_multisite_site_group_save';

	/**
	 * Nonce action of the link that deletes a group (the slug is appended).
	 */
	const DELETE_ACTION = 'apg_multisite_site_group_delete_';

	/**
	 * Nonce action of the redirections that carry a message back to the screen.
	 */
	const NOTICE_ACTION = 'apg_multisite_site_groups_notice';

	/**
	 * ID of the list of groups: its bulk nonce is "bulk-" and this ID.
	 */
	const LIST_ID = 'apg-multisite-site-groups';

	/**
	 * Longest name of a group, in characters.
	 */
	const NAME_LENGTH = 100;

	/**
	 * Registers the hooks. Runs on every request of a network.
	 */
	public static function register() {
		// A deleted site leaves no trace in the groups, whoever deletes it (screen, WP-CLI, REST).
		add_action( 'wp_uninitialize_site', array( __CLASS__, 'forget_site' ) );

		if ( ! is_network_admin() ) {
			return;
		}

		add_action( 'network_admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );

		// The list of sites of the network.
		add_filter( 'wpmu_blogs_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_sites_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'restrict_manage_sites', array( __CLASS__, 'filter_dropdown' ) );
		add_filter( 'ms_sites_list_table_query_args', array( __CLASS__, 'filter_query' ) );
		add_filter( 'bulk_actions-sites-network', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_network_bulk_actions-sites-network', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_filter( 'network_sites_updated_message_apg_group_add', array( __CLASS__, 'message_added' ) );
		add_filter( 'network_sites_updated_message_apg_group_remove', array( __CLASS__, 'message_removed' ) );

	}

	/*
	 * Public API.
	 */

	/**
	 * Every group, sorted by name, with only the sites that still exist.
	 *
	 * @return array Slug => array( 'name' => string, 'sites' => int[] ).
	 */
	public static function all() {
		$existing = self::existing_site_ids();
		$groups   = array();

		foreach ( self::stored() as $slug => $group ) {
			$groups[ $slug ] = array(
				'name'  => $group['name'],
				'sites' => array_values( array_intersect( $group['sites'], $existing ) ),
			);
		}

		return $groups;
	}

	/**
	 * Sites of a group that still exist.
	 *
	 * @param string $slug Slug of the group.
	 * @return int[] Empty when the group does not exist.
	 */
	public static function sites( $slug ) {
		$groups = self::all();
		$slug   = (string) $slug;
		return isset( $groups[ $slug ] ) ? $groups[ $slug ]['sites'] : array();
	}

	/**
	 * Groups a site belongs to.
	 *
	 * @param int $site_id Site ID.
	 * @return string[] Slugs of the groups, sorted by the name of the group.
	 */
	public static function of_site( $site_id ) {
		$site_id = (int) $site_id;
		$slugs   = array();

		foreach ( self::stored() as $slug => $group ) {
			if ( in_array( $site_id, $group['sites'], true ) ) {
				$slugs[] = (string) $slug;
			}
		}

		return $slugs;
	}

	/*
	 * Storage.
	 */

	/**
	 * The groups as stored, cleaned up: names as text, site IDs as unique positive integers,
	 * sorted by name.
	 *
	 * @return array Slug => array( 'name' => string, 'sites' => int[] ).
	 */
	private static function stored() {
		$raw    = get_site_option( self::OPTION, array() );
		$groups = array();

		foreach ( is_array( $raw ) ? $raw : array() as $slug => $group ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug || ! is_array( $group ) || ! isset( $group['name'] ) ) {
				continue;
			}
			$sites = isset( $group['sites'] ) ? array_filter( array_map( 'absint', (array) $group['sites'] ) ) : array();

			$groups[ $slug ] = array(
				'name'  => (string) $group['name'],
				'sites' => array_values( array_unique( $sites ) ),
			);
		}

		uasort(
			$groups,
			function ( $a, $b ) {
				return strnatcasecmp( $a['name'], $b['name'] );
			}
		);

		return $groups;
	}

	/**
	 * Saves the groups, sorted by name.
	 *
	 * @param array $groups Slug => array( 'name' => string, 'sites' => int[] ).
	 */
	private static function store( array $groups ) {
		uasort(
			$groups,
			function ( $a, $b ) {
				return strnatcasecmp( $a['name'], $b['name'] );
			}
		);

		if ( $groups ) {
			update_site_option( self::OPTION, $groups );
		} else {
			delete_site_option( self::OPTION );
		}
	}

	/**
	 * IDs of the sites of the network that are not flagged as deleted.
	 *
	 * @return int[]
	 */
	private static function existing_site_ids() {
		return APG_Multisite_Network::instance()->get_site_ids();
	}

	/**
	 * Keeps only the site IDs that exist on the network: never trusts the IDs of a request.
	 *
	 * @param mixed $ids Values received.
	 * @return int[]
	 */
	private static function valid_site_ids( $ids ) {
		$ids = array_filter( array_map( 'absint', is_array( $ids ) ? $ids : array() ) );
		return array_values( array_unique( array_intersect( $ids, self::existing_site_ids() ) ) );
	}

	/**
	 * A free slug for a new group, made from its name.
	 *
	 * @param string $name   Name of the group.
	 * @param array  $groups Groups that exist.
	 * @return string
	 */
	private static function new_slug( $name, array $groups ) {
		$base = (string) preg_replace( '/-{2,}/', '-', sanitize_key( remove_accents( str_replace( ' ', '-', $name ) ) ) );
		// Names in other scripts leave nothing usable: the slug is only an identifier.
		$base = '' === trim( $base, '-_' ) ? 'group' : substr( $base, 0, 60 );
		$slug = $base;

		for ( $i = 2; isset( $groups[ $slug ] ); $i++ ) {
			$slug = $base . '-' . $i;
		}

		return $slug;
	}

	/**
	 * Whether another group already has this name (without regard to case).
	 *
	 * @param string $name   Name.
	 * @param array  $groups Groups that exist.
	 * @param string $except Slug of the group being renamed.
	 * @return bool
	 */
	private static function name_taken( $name, array $groups, $except = '' ) {
		foreach ( $groups as $slug => $group ) {
			if ( $slug !== $except && 0 === strcasecmp( $group['name'], $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Creates a group (WP-CLI). The sites that do not exist on the network are left out.
	 *
	 * @param string $name  Name.
	 * @param int[]  $sites Site IDs.
	 * @return string|WP_Error Slug of the new group.
	 */
	public static function create( $name, array $sites = array() ) {
		$groups = self::stored();
		$name   = sanitize_text_field( (string) $name );
		$name   = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::NAME_LENGTH ) : substr( $name, 0, self::NAME_LENGTH );
		if ( '' === $name ) {
			return new WP_Error( 'apg_multisite_group_empty', __( 'The group needs a name.', 'apg-multisite-suite' ) );
		}
		if ( self::name_taken( $name, $groups ) ) {
			return new WP_Error( 'apg_multisite_group_taken', __( 'There is already a group with that name.', 'apg-multisite-suite' ) );
		}
		$slug            = self::new_slug( $name, $groups );
		$groups[ $slug ] = array(
			'name'  => $name,
			'sites' => self::valid_site_ids( $sites ),
		);
		self::store( $groups );
		return $slug;
	}

	/**
	 * Adds sites to a group or takes them out of it (WP-CLI).
	 *
	 * @param string $slug  Group.
	 * @param int[]  $sites Site IDs.
	 * @param bool   $add   True to add them, false to take them out.
	 * @return bool False if the group does not exist.
	 */
	public static function change_sites( $slug, array $sites, $add = true ) {
		$groups = self::stored();
		$slug   = sanitize_key( (string) $slug );
		if ( ! isset( $groups[ $slug ] ) ) {
			return false;
		}
		$sites                    = self::valid_site_ids( $sites );
		$current                  = $groups[ $slug ]['sites'];
		$groups[ $slug ]['sites'] = array_values( $add ? array_unique( array_merge( $current, $sites ) ) : array_diff( $current, $sites ) );
		self::store( $groups );
		return true;
	}

	/**
	 * Deletes a group (WP-CLI). Its sites are not touched.
	 *
	 * @param string $slug Group.
	 * @return bool False if the group does not exist.
	 */
	public static function delete( $slug ) {
		$slug = sanitize_key( (string) $slug );
		if ( ! isset( self::stored()[ $slug ] ) ) {
			return false;
		}
		self::delete_groups( array( $slug ) );
		return true;
	}

	/**
	 * Takes a deleted site out of every group.
	 *
	 * @param WP_Site $old_site The site being deleted.
	 */
	public static function forget_site( $old_site ) {
		if ( ! $old_site instanceof WP_Site ) {
			return;
		}

		$site_id = (int) $old_site->blog_id;
		$groups  = self::stored();
		$changed = false;

		foreach ( $groups as $slug => $group ) {
			if ( in_array( $site_id, $group['sites'], true ) ) {
				$groups[ $slug ]['sites'] = array_values( array_diff( $group['sites'], array( $site_id ) ) );
				$changed                  = true;
			}
		}

		if ( $changed ) {
			self::store( $groups );
		}
	}

	/*
	 * Screen Sites → Site Groups.
	 */

	/**
	 * Address of the screen.
	 *
	 * @param array $args More query arguments.
	 * @return string
	 */
	public static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), network_admin_url( 'sites.php' ) );
	}

	/**
	 * Adds the screen to the Sites menu.
	 */
	public static function add_page() {
		$hook = add_submenu_page(
			'sites.php',
			__( 'Site Groups', 'apg-multisite-suite' ),
			__( 'Site Groups', 'apg-multisite-suite' ),
			'manage_sites',
			self::PAGE,
			array( __CLASS__, 'render' )
		);

		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle_request' ) );
			add_action( 'load-' . $hook, array( 'APG_Multisite_Help', 'add_tabs' ) );
		}
	}

	/**
	 * SelectWoo for the sites of a group, and the confirmation of the deletions.
	 *
	 * @param string $hook_suffix Screen.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( 'sites_page_' . self::PAGE === $hook_suffix ) {
			APG_Multisite_Settings::enqueue_selectwoo();
			APG_Multisite_Settings::enqueue_process_script( false );
		}
	}

	/**
	 * Creates, edits and deletes groups before the screen is printed, then redirects back.
	 */
	public static function handle_request() {
		if ( ! current_user_can( 'manage_sites' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage the groups of sites.', 'apg-multisite-suite' ), 403 );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( 'POST' === $method && isset( $_POST['apg_multisite_group_save'] ) ) {
			self::save_group();
			exit;
		}

		if ( 'POST' === $method && isset( $_POST['groups'] ) ) {
			self::delete_selected();
			exit;
		}

		if ( isset( $_GET['action'], $_GET['group'] ) && 'delete' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			$slug = sanitize_key( wp_unslash( $_GET['group'] ) );
			check_admin_referer( self::DELETE_ACTION . $slug );
			self::delete_groups( array( $slug ) );
			self::redirect( 'deleted' );
			exit;
		}
	}

	/**
	 * Saves the form of a group: a new one, or the one named in the request.
	 */
	private static function save_group() {
		check_admin_referer( self::SAVE_ACTION );

		$groups = self::stored();
		$slug   = isset( $_POST['group'] ) ? sanitize_key( wp_unslash( $_POST['group'] ) ) : '';
		$name   = isset( $_POST['apg_multisite_group_name'] ) ? sanitize_text_field( wp_unslash( $_POST['apg_multisite_group_name'] ) ) : '';
		$name   = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::NAME_LENGTH ) : substr( $name, 0, self::NAME_LENGTH );
		$sites  = self::valid_site_ids( isset( $_POST['apg_multisite_group_sites'] ) ? map_deep( wp_unslash( $_POST['apg_multisite_group_sites'] ), 'absint' ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value goes through absint() and is checked against the sites of the network.
		$editing = '' !== $slug;

		if ( $editing && ! isset( $groups[ $slug ] ) ) {
			self::redirect( 'missing' );
			exit;
		}
		$back = $editing ? array( 'edit' => $slug ) : array();

		if ( '' === $name ) {
			self::redirect( 'empty', $back );
			exit;
		}
		if ( self::name_taken( $name, $groups, $slug ) ) {
			self::redirect( 'taken', $back );
			exit;
		}

		if ( ! $editing ) {
			$slug = self::new_slug( $name, $groups );
		}
		$groups[ $slug ] = array(
			'name'  => $name,
			'sites' => $sites,
		);
		self::store( $groups );

		self::redirect( $editing ? 'updated' : 'added' );
		exit;
	}

	/**
	 * Deletes the groups chosen in the list (bulk action).
	 */
	private static function delete_selected() {
		check_admin_referer( 'bulk-' . self::LIST_ID );

		$action  = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		$action2 = isset( $_POST['action2'] ) ? sanitize_key( wp_unslash( $_POST['action2'] ) ) : '';
		$slugs   = isset( $_POST['groups'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['groups'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value goes through sanitize_key() and is checked against the groups.

		if ( 'delete' !== $action && 'delete' !== $action2 ) {
			self::redirect( '' );
			exit;
		}

		self::delete_groups( $slugs );
		self::redirect( 'deleted' );
		exit;
	}

	/**
	 * Deletes groups.
	 *
	 * @param string[] $slugs Slugs of the groups.
	 */
	private static function delete_groups( array $slugs ) {
		$groups = self::stored();
		foreach ( $slugs as $slug ) {
			unset( $groups[ (string) $slug ] );
		}
		self::store( $groups );
	}

	/**
	 * Goes back to the screen with a message.
	 *
	 * @param string $message Code of the message ('' for none).
	 * @param array  $args    More query arguments.
	 */
	private static function redirect( $message, array $args = array() ) {
		if ( '' !== $message ) {
			$args['message']  = $message;
			$args['_wpnonce'] = wp_create_nonce( self::NOTICE_ACTION );
		}
		wp_safe_redirect( self::page_url( $args ) );
	}

	/**
	 * Message left by the last action, checked against its nonce.
	 *
	 * @return array Text and type ('success' or 'error'), or empty.
	 */
	private static function notice() {
		if ( ! isset( $_GET['message'], $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), self::NOTICE_ACTION ) ) {
			return array();
		}

		$messages = array(
			'added'   => array( __( 'Group added.', 'apg-multisite-suite' ), 'success' ),
			'updated' => array( __( 'Group updated.', 'apg-multisite-suite' ), 'success' ),
			'deleted' => array( __( 'Groups deleted.', 'apg-multisite-suite' ), 'success' ),
			'empty'   => array( __( 'The group needs a name.', 'apg-multisite-suite' ), 'error' ),
			'taken'   => array( __( 'There is already a group with that name.', 'apg-multisite-suite' ), 'error' ),
			'missing' => array( __( 'The group does not exist.', 'apg-multisite-suite' ), 'error' ),
		);
		$code     = sanitize_key( wp_unslash( $_GET['message'] ) );

		return isset( $messages[ $code ] ) ? $messages[ $code ] : array();
	}

	/**
	 * Group being edited, from the address ('' when none or it does not exist).
	 *
	 * @param array $groups Groups.
	 * @return string
	 */
	private static function requested_group( array $groups ) {
		$slug = sanitize_key( (string) filter_input( INPUT_GET, 'edit', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) );
		return isset( $groups[ $slug ] ) ? $slug : '';
	}

	/**
	 * Prints the screen: the list of groups and the form to add one, or the form of the group
	 * being edited.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_sites' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage the groups of sites.', 'apg-multisite-suite' ), 403 );
		}

		$groups = self::all();
		$edit   = self::requested_group( $groups );
		$notice = self::notice();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html( '' !== $edit ? __( 'Edit Group', 'apg-multisite-suite' ) : __( 'Site Groups', 'apg-multisite-suite' ) ); ?></h1>
			<hr class="wp-header-end">
			<?php
			if ( $notice ) {
				wp_admin_notice(
					$notice[0],
					array(
						'type'        => $notice[1],
						'dismissible' => true,
						'id'          => 'message',
					)
				);
			}

			if ( '' !== $edit ) {
				self::render_edit( $edit, $groups[ $edit ] );
				echo '</div>';
				return;
			}
			?>
			<p><?php esc_html_e( 'Groups gather sites under a name, such as “Stores” or “Customer X”. Filter the list of sites by group, add sites to a group from its bulk actions, and choose a whole group at once where the plugin asks for several sites.', 'apg-multisite-suite' ); ?></p>
			<div id="col-container" class="wp-clearfix">
				<div id="col-left">
					<div class="col-wrap">
						<div class="form-wrap">
							<h2><?php esc_html_e( 'Add New Group', 'apg-multisite-suite' ); ?></h2>
							<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
								<?php wp_nonce_field( self::SAVE_ACTION ); ?>
								<div class="form-field form-required">
									<label for="apg_multisite_group_name"><?php esc_html_e( 'Name', 'apg-multisite-suite' ); ?></label>
									<input type="text" id="apg_multisite_group_name" name="apg_multisite_group_name" maxlength="<?php echo esc_attr( (string) self::NAME_LENGTH ); ?>" required="required" aria-required="true" />
								</div>
								<div class="form-field">
									<label for="apg_multisite_group_sites"><?php esc_html_e( 'Sites', 'apg-multisite-suite' ); ?></label>
									<?php self::render_sites_select( array() ); ?>
								</div>
								<?php submit_button( __( 'Add New Group', 'apg-multisite-suite' ), 'primary', 'apg_multisite_group_save' ); ?>
							</form>
						</div>
					</div>
				</div>
				<div id="col-right">
					<div class="col-wrap">
						<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
							<?php self::render_list( $groups ); ?>
						</form>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints the form of a group being edited.
	 *
	 * @param string $slug  Slug of the group.
	 * @param array  $group The group.
	 */
	private static function render_edit( $slug, array $group ) {
		?>
		<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
			<?php wp_nonce_field( self::SAVE_ACTION ); ?>
			<input type="hidden" name="group" value="<?php echo esc_attr( $slug ); ?>" />
			<table class="form-table" role="presentation">
				<tr class="form-field form-required">
					<th scope="row"><label for="apg_multisite_group_name"><?php esc_html_e( 'Name', 'apg-multisite-suite' ); ?></label></th>
					<td><input type="text" id="apg_multisite_group_name" name="apg_multisite_group_name" value="<?php echo esc_attr( $group['name'] ); ?>" maxlength="<?php echo esc_attr( (string) self::NAME_LENGTH ); ?>" required="required" aria-required="true" /></td>
				</tr>
				<tr class="form-field">
					<th scope="row"><label for="apg_multisite_group_sites"><?php esc_html_e( 'Sites', 'apg-multisite-suite' ); ?></label></th>
					<td><?php self::render_sites_select( $group['sites'] ); ?></td>
				</tr>
			</table>
			<div class="edit-tag-actions">
				<?php submit_button( __( 'Update', 'apg-multisite-suite' ), 'primary', 'apg_multisite_group_save', false ); ?>
				<span id="delete-link">
					<a class="delete apg-multisite-confirm" href="<?php echo esc_url( self::delete_url( $slug ) ); ?>" data-confirm="<?php echo esc_attr( self::delete_question() ); ?>"><?php esc_html_e( 'Delete', 'apg-multisite-suite' ); ?></a>
				</span>
			</div>
		</form>
		<p><a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( '&larr; Go to Site Groups', 'apg-multisite-suite' ); ?></a></p>
		<?php
	}

	/**
	 * Prints the searchable selector of the sites of a group.
	 *
	 * @param int[] $selected Sites chosen.
	 */
	private static function render_sites_select( array $selected ) {
		$network = APG_Multisite_Network::instance();
		?>
		<select multiple="multiple" id="apg_multisite_group_sites" name="apg_multisite_group_sites[]" class="apg-multisite-select" data-site-select="1" data-placeholder="<?php esc_attr_e( 'Choose the sites…', 'apg-multisite-suite' ); ?>">
			<?php foreach ( $network->get_site_ids() as $site_id ) : ?>
				<option value="<?php echo esc_attr( (string) $site_id ); ?>" <?php selected( in_array( (int) $site_id, $selected, true ) ); ?>><?php echo esc_html( $network->get_site_label( $site_id ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Address that deletes a group, with its nonce.
	 *
	 * @param string $slug Slug of the group.
	 * @return string
	 */
	private static function delete_url( $slug ) {
		return wp_nonce_url(
			self::page_url(
				array(
					'action' => 'delete',
					'group'  => $slug,
				)
			),
			self::DELETE_ACTION . $slug
		);
	}

	/**
	 * Question asked before deleting groups.
	 *
	 * @return string
	 */
	private static function delete_question() {
		return __( 'Delete the group? Its sites are not touched.', 'apg-multisite-suite' );
	}

	/**
	 * Address of the list of sites filtered by a group.
	 *
	 * @param string $slug Slug of the group.
	 * @return string
	 */
	private static function sites_url( $slug ) {
		return add_query_arg( self::FILTER, $slug, network_admin_url( 'sites.php' ) );
	}

	/**
	 * Prints the list of groups.
	 *
	 * @param array $groups Groups.
	 */
	private static function render_list( array $groups ) {
		$rows = array();

		foreach ( $groups as $slug => $group ) {
			$count  = count( $group['sites'] );
			$rows[] = array(
				'_id'      => $slug,
				'_label'   => $group['name'],
				'_sort'    => array(
					'name'  => $group['name'],
					'sites' => $count,
				),
				'_actions' => array(
					'edit'   => '<a href="' . esc_url( self::page_url( array( 'edit' => $slug ) ) ) . '">' . esc_html__( 'Edit', 'apg-multisite-suite' ) . '</a>',
					'view'   => '<a href="' . esc_url( self::sites_url( $slug ) ) . '">' . esc_html__( 'View sites', 'apg-multisite-suite' ) . '</a>',
					'delete' => '<a class="delete apg-multisite-confirm" href="' . esc_url( self::delete_url( $slug ) ) . '" data-confirm="' . esc_attr( self::delete_question() ) . '">' . esc_html__( 'Delete', 'apg-multisite-suite' ) . '</a>',
				),
				'name'     => '<strong><a class="row-title" href="' . esc_url( self::page_url( array( 'edit' => $slug ) ) ) . '">' . esc_html( $group['name'] ) . '</a></strong>',
				'sites'    => $count ? '<a href="' . esc_url( self::sites_url( $slug ) ) . '">' . esc_html( number_format_i18n( $count ) ) . '</a>' : '0',
			);
		}

		require_once APG_MULTISITE_PATH . 'includes/clases/class-apg-multisite-list-table.php';
		APG_Multisite_List_Table::show(
			array(
				'id'       => self::LIST_ID,
				'columns'  => array(
					'cb'    => '',
					'name'  => __( 'Name', 'apg-multisite-suite' ),
					'sites' => __( 'Sites', 'apg-multisite-suite' ),
				),
				'primary'  => 'name',
				'rows'     => $rows,
				'checkbox' => 'groups',
				'per_page' => 50,
				'no_items' => __( 'No groups yet.', 'apg-multisite-suite' ),
				'sortable' => array(
					'name'  => false,
					'sites' => true,
				),
				'bulk'     => array( 'delete' => __( 'Delete', 'apg-multisite-suite' ) ),
				'confirm'  => __( 'Delete the chosen groups? Their sites are not touched.', 'apg-multisite-suite' ),
			)
		);
	}

	/*
	 * List of sites of the network.
	 */

	/**
	 * Adds the Groups column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$columns['apg_multisite_groups'] = __( 'Groups', 'apg-multisite-suite' );
		return $columns;
	}

	/**
	 * Prints the groups of a site, each one a link to the list filtered by it.
	 *
	 * @param string $column  Column.
	 * @param int    $site_id Site ID.
	 */
	public static function column( $column, $site_id ) {
		if ( 'apg_multisite_groups' !== $column ) {
			return;
		}

		$groups = self::stored();
		$links  = array();
		foreach ( self::of_site( $site_id ) as $slug ) {
			$links[] = '<a href="' . esc_url( self::sites_url( $slug ) ) . '">' . esc_html( $groups[ $slug ]['name'] ) . '</a>';
		}

		echo $links ? wp_kses( implode( wp_get_list_item_separator(), $links ), array( 'a' => array( 'href' => true ) ) ) : '<span aria-hidden="true">&#8212;</span>';
	}

	/**
	 * Group the list is filtered by, from the address ('' when none or it does not exist).
	 *
	 * @return string
	 */
	private static function current_filter() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only filters a list; the value is checked against the groups.
		$slug = isset( $_REQUEST[ self::FILTER ] ) && is_string( $_REQUEST[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_REQUEST[ self::FILTER ] ) ) : '';
		return '' !== $slug && array_key_exists( $slug, self::stored() ) ? $slug : '';
	}

	/**
	 * Prints the selector of the group above the list; WordPress adds its Filter button.
	 *
	 * @param string $which top or bottom.
	 */
	public static function filter_dropdown( $which ) {
		$groups = self::stored();
		if ( 'top' !== $which || ! $groups ) {
			return;
		}

		$current = self::current_filter();
		?>
		<label for="apg-multisite-group-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by group', 'apg-multisite-suite' ); ?></label>
		<select id="apg-multisite-group-filter" name="<?php echo esc_attr( self::FILTER ); ?>">
			<option value=""><?php esc_html_e( 'All groups', 'apg-multisite-suite' ); ?></option>
			<?php foreach ( $groups as $slug => $group ) : ?>
				<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $current, $slug ); ?>><?php echo esc_html( $group['name'] ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Limits the list to the sites of the group chosen.
	 *
	 * @param array $args Arguments of get_sites().
	 * @return array
	 */
	public static function filter_query( $args ) {
		$slug = self::current_filter();
		if ( '' === $slug ) {
			return $args;
		}

		$sites = self::sites( $slug );
		if ( ! empty( $args['site__in'] ) ) {
			$sites = array_values( array_intersect( $sites, array_map( 'intval', (array) $args['site__in'] ) ) );
		}
		// An empty site__in means "every site": a group without sites shows none.
		$args['site__in'] = $sites ? $sites : array( 0 );

		return $args;
	}

	/**
	 * Bulk actions «Add to group» and «Remove from group», one option per group.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$groups = self::stored();
		if ( ! $groups || ! current_user_can( 'manage_sites' ) ) {
			return $actions;
		}

		$add    = array();
		$remove = array();
		foreach ( $groups as $slug => $group ) {
			// WordPress prints the text of these options as it gets it.
			$add[ self::BULK_ADD . $slug ]       = esc_html( $group['name'] );
			$remove[ self::BULK_REMOVE . $slug ] = esc_html( $group['name'] );
		}

		$actions[ __( 'Add to group', 'apg-multisite-suite' ) ]      = $add;
		$actions[ __( 'Remove from group', 'apg-multisite-suite' ) ] = $remove;

		return $actions;
	}

	/**
	 * Adds the chosen sites to a group, or removes them from it.
	 *
	 * @param string $redirect_to Address to go back to.
	 * @param string $action      Bulk action.
	 * @param array  $site_ids    Sites chosen.
	 * @return string
	 */
	public static function handle_bulk_action( $redirect_to, $action, $site_ids ) {
		$action = (string) $action;
		if ( 0 === strpos( $action, self::BULK_ADD ) ) {
			$adding = true;
			$slug   = sanitize_key( substr( $action, strlen( self::BULK_ADD ) ) );
		} elseif ( 0 === strpos( $action, self::BULK_REMOVE ) ) {
			$adding = false;
			$slug   = sanitize_key( substr( $action, strlen( self::BULK_REMOVE ) ) );
		} else {
			return $redirect_to;
		}

		// WordPress already checked both before the filter; checked again here, where it is used.
		check_admin_referer( 'bulk-sites' );
		if ( ! current_user_can( 'manage_sites' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage the groups of sites.', 'apg-multisite-suite' ), 403 );
		}

		$groups = self::stored();
		if ( ! isset( $groups[ $slug ] ) ) {
			return $redirect_to;
		}

		$chosen = self::valid_site_ids( (array) $site_ids );
		$sites  = $groups[ $slug ]['sites'];
		$sites  = $adding ? array_values( array_unique( array_merge( $sites, $chosen ) ) ) : array_values( array_diff( $sites, $chosen ) );

		$groups[ $slug ]['sites'] = $sites;
		self::store( $groups );

		return add_query_arg( 'updated', $adding ? 'apg_group_add' : 'apg_group_remove', $redirect_to );
	}

	/**
	 * Message after adding sites to a group.
	 *
	 * @return string
	 */
	public static function message_added() {
		return __( 'Sites added to the group.', 'apg-multisite-suite' );
	}

	/**
	 * Message after removing sites from a group.
	 *
	 * @return string
	 */
	public static function message_removed() {
		return __( 'Sites removed from the group.', 'apg-multisite-suite' );
	}

}
