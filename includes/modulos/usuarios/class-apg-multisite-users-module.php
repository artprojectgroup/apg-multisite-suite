<?php
/**
 * Users module.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the users of the linked sites in sync: a user who joins one site (registration, a
 * WooCommerce customer account, an administrator adding them) joins every linked site, with the
 * same role or the one chosen in the settings.
 */
class APG_Multisite_Users_Module extends APG_Multisite_Module {

	/**
	 * AJAX action, and nonce action, of the bulk synchronisation.
	 */

	/**
	 * Whether a synchronisation is running. Stops the changes it makes from cascading.
	 *
	 * @var bool
	 */
	private $running = false;

	/**
	 * Whether the person who made the change being applied is a super administrator, when it is
	 * not the current user (the catch-up replays changes made by others). Null: the current user.
	 *
	 * @var bool|null
	 */
	private $acting_super = null;


	/**
	 * Prefix of the network options of the memberships waiting to be spread.
	 */
	const PENDING_PREFIX = 'apg_multisite_alta_';

	/**
	 * Hourly event that spreads the memberships left pending.
	 */
	const SWEEP_HOOK = 'apg_multisite_altas_pendientes';

	/**
	 * Memberships waiting to be spread at the end of the request: user ID => site IDs.
	 *
	 * @var array
	 */
	private $pending = array();

	/**
	 * Site whose roles each user had changed last in this request: user ID => site ID.
	 *
	 * @var array
	 */
	private $role_site = array();

	/**
	 * {@inheritDoc}
	 */
	public function get_id() {
		return 'users';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name() {
		return __( 'Users', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description() {
		return __( 'Users who join a site, by registering, buying or being added, join every linked site too, with the same role or the one you choose.', 'apg-multisite-suite' );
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
		return __( 'Choose which sites share their users with each other (both ways). A user who joins a site joins every site linked with it.', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_defaults() {
		$defaults = array(
			'role'          => 'same',
			'site_roles'    => array(),
			'exclude_roles' => array( 'administrator' ),
		);

		return $defaults;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_sections() {
		$sections = array(
			'settings' => __( 'Settings', 'apg-multisite-suite' ),
		);

		return $sections;
	}


	/**
	 * Roles offered in the settings: the roles of the main site, as slug => name.
	 *
	 * @return array
	 */
	private function get_role_choices() {
		$roles = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[ $slug ] = translate_user_role( $name );
		}
		return $roles;
	}

	/**
	 * Roles of another site of the network, which may have roles of its own.
	 *
	 * @param int $site_id Site.
	 * @return array Slug => name.
	 */
	private function site_role_choices( $site_id ) {
		switch_to_blog( (int) $site_id );
		$roles = $this->get_role_choices();
		restore_current_blog();
		return $roles;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function render_section( $section ) {

		$roles = $this->get_role_choices();
		?>
		<h2><?php esc_html_e( 'User settings', 'apg-multisite-suite' ); ?></h2>
		<p><?php esc_html_e( 'On a network every user account is shared, but each site has its own members. These settings decide how membership spreads between linked sites.', 'apg-multisite-suite' ); ?></p>
		<table class="form-table apg-multisite-table" role="presentation">
			<?php
			$this->render_select_row(
				'role',
				__( 'Role on the linked sites', 'apg-multisite-suite' ),
				self::choices_keeping( array( 'same' => __( 'The same role the user has on the site they joined', 'apg-multisite-suite' ) ) + $roles, (string) $this->get_options()['role'] ),
				__( 'When the role does not exist on a linked site, the default role of that site is used.', 'apg-multisite-suite' )
			);
			$this->render_site_roles_row( $roles );
			$this->render_checklist_row(
				'exclude_roles',
				__( 'Roles left out', 'apg-multisite-suite' ),
				$roles,
				__( 'Users who join a site with one of these roles are not added to the linked sites.', 'apg-multisite-suite' )
			);
			?>
		</table>
		<?php
	}

	/**
	 * Row with the role every user gets on each site, when a site needs its own (customers on
	 * the stores, subscribers on the blogs…).
	 *
	 * @param array $roles Roles, slug => name.
	 */
	private function render_site_roles_row( array $roles ) {
		$network = APG_Multisite_Network::instance();
		$current = (array) $this->get_options()['site_roles'];
		?>
		<tr>
			<th scope="row" id="apg_multisite_users_site_roles-label"><?php esc_html_e( 'Role on each site', 'apg-multisite-suite' ); ?></th>
			<td>
				<table class="widefat striped apg-multisite-site-roles" aria-labelledby="apg_multisite_users_site_roles-label" aria-describedby="apg_multisite_users_site_roles-description">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Site', 'apg-multisite-suite' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Role', 'apg-multisite-suite' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $network->get_site_ids() as $site_id ) : ?>
							<?php $field = $this->field_id( 'site_roles_' . $site_id ); ?>
							<tr>
								<th scope="row"><label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $network->get_site_label( $site_id ) ); ?></label></th>
								<td>
									<select id="<?php echo esc_attr( $field ); ?>" name="<?php echo esc_attr( $this->field_name( 'site_roles' ) . '[' . (int) $site_id . ']' ); ?>" class="apg-multisite-select">
										<option value=""><?php esc_html_e( 'As set above', 'apg-multisite-suite' ); ?></option>
										<?php foreach ( self::choices_keeping( $this->site_role_choices( $site_id ), isset( $current[ $site_id ] ) ? (string) $current[ $site_id ] : '' ) as $slug => $name ) : ?>
											<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( isset( $current[ $site_id ] ) ? (string) $current[ $site_id ] : '', (string) $slug ); ?>><?php echo esc_html( $name ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php
				$text = __( 'The role users get on a site when they arrive from a linked one, whatever they had there; for example, Customer on the stores. Leave it as set above for the rest.', 'apg-multisite-suite' );
				?>
				<p class="description" id="apg_multisite_users_site_roles-description"><?php echo esc_html( $text ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Role a user gets on a linked site: the role of that site when it has one, otherwise the
	 * general setting (the same role they have, or a fixed one).
	 *
	 * @param string $role    Role on the site they came from.
	 * @param int    $site_id Linked site.
	 * @param array  $options Module settings.
	 * @return string
	 */
	private function wanted_role( $role, $site_id, array $options ) {
		$site_roles = isset( $options['site_roles'] ) ? (array) $options['site_roles'] : array();
		if ( ! empty( $site_roles[ $site_id ] ) ) {
			return $this->role_on_site( (string) $site_roles[ $site_id ], $site_id );
		}

		return $this->role_on_site( 'same' === $options['role'] ? $role : (string) $options['role'], $site_id );
	}


	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return bool
	 */
	public function section_has_form( $section ) {
		return 'settings' === $section;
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
		$roles = array_keys( $this->get_role_choices() );

		$options['role']          = $this->input_choice_keeping( $input, 'role', array_merge( array( 'same' ), $roles ), 'same', isset( $options['role'] ) ? (string) $options['role'] : '' );
		$stored_roles             = isset( $options['site_roles'] ) ? (array) $options['site_roles'] : array();
		$options['exclude_roles'] = $this->input_list_keeping( $input, 'exclude_roles', $roles, $options );
		$options['site_roles']    = array();
		$network                  = APG_Multisite_Network::instance();
		foreach ( isset( $input['site_roles'] ) && is_array( $input['site_roles'] ) ? $input['site_roles'] : array() as $site_id => $role ) {
			if ( $network->site_exists( absint( $site_id ) ) && ( array_key_exists( (string) $role, $this->site_role_choices( absint( $site_id ) ) ) || ( isset( $stored_roles[ absint( $site_id ) ] ) && '' !== (string) $role && (string) $stored_roles[ absint( $site_id ) ] === (string) $role ) ) ) {
				$options['site_roles'][ absint( $site_id ) ] = (string) $role;
			}
		}

		return $options;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		APG_Multisite_Log::register_retry( $this->get_id(), 'member_add', array( $this, 'retry_member_add' ) );
		add_action( self::SWEEP_HOOK, array( $this, 'sweep_pending' ) );
		if ( is_main_site() && ! wp_next_scheduled( self::SWEEP_HOOK ) && ! wp_installing() ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
		}
		// When each user joined each site, so an old removal never applies to a later membership.
		add_action( 'add_user_to_blog', array( $this, 'note_membership' ), 5, 3 );
		add_action( 'wp_uninitialize_site', array( $this, 'forget_memberships' ) );
	}

	/**
	 * A site has been deleted: when its members joined it is no longer needed.
	 *
	 * @param WP_Site $site Deleted site.
	 */
	public function forget_memberships( $site ) {
		if ( $site instanceof WP_Site ) {
			delete_metadata( 'user', 0, 'apg_multisite_miembro_desde_' . (int) $site->blog_id, '', true );
		}
	}

	/**
	 * Notes when a user joined a site.
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role.
	 * @param int    $blog_id Site ID.
	 */
	public function note_membership( $user_id, $role, $blog_id ) {
		unset( $role );
		update_user_meta( (int) $user_id, 'apg_multisite_miembro_desde_' . (int) $blog_id, (string) microtime( true ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param bool $licensed Whether the license is operational.
	 */
	public function boot( $licensed ) {
		// New members join the linked sites, with or without license.
		add_action( 'add_user_to_blog', array( $this, 'on_user_added' ), 20, 3 );
		add_action( 'added_user_meta', array( $this, 'note_role_site' ), 10, 3 );
		add_action( 'updated_user_meta', array( $this, 'note_role_site' ), 10, 3 );
		add_action( 'set_user_role', array( $this, 'on_role_set' ), 20, 3 );

	}

	/**
	 * A user has been added to a site.
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role on that site.
	 * @param int    $blog_id Site ID.
	 */
	public function on_user_added( $user_id, $role, $blog_id ) {
		$this->queue_membership( (int) $user_id, (int) $blog_id );
	}

	/**
	 * Notes that a user joined a site; the membership is spread at the end of the request.
	 *
	 * Not right away: creating a user from the admin (wpmu_create_user) first gives them the
	 * default role of the site, then takes it away and adds the chosen one. Spreading the first
	 * event made every new user a subscriber on the linked sites, administrators included even
	 * when their role is left out. At the end of the request the user has the role they keep.
	 *
	 * @param int $user_id User ID.
	 * @param int $blog_id Site ID.
	 */
	private function queue_membership( $user_id, $blog_id ) {
		if ( $this->running || ! $user_id || ! $blog_id ) {
			return;
		}

		if ( empty( $this->pending ) ) {
			add_action( 'shutdown', array( $this, 'spread_pending' ), 0 );
		}

		if ( ! isset( $this->pending[ $user_id ][ $blog_id ] ) ) {
			// Saved before it is done: if the request dies first, the hourly sweep does it.
			$this->pending[ $user_id ][ $blog_id ] = $this->note_intent( 'alta', $user_id, $blog_id );
		}
	}

	/**
	 * Memberships left pending by requests that died before spreading them. Hourly.
	 */
	public function sweep_pending() {
		global $wpdb;

		// Kept for later while the module is off: nothing is applied that the administrator has
		// switched off.
		if ( ! APG_Multisite::is_module_enabled( $this->get_id() ) ) {
			return;
		}

		// In the order they were made: a removal and a later addition of the same user end with
		// the user added.
		$entries = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Pending memberships are network options with a common prefix.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( self::PENDING_PREFIX ) . '%' ) ) as $name ) {
			$entry = get_site_option( $name );
			if ( ! is_array( $entry ) || (float) $entry['t'] > time() - 10 * MINUTE_IN_SECONDS ) {
				continue; // A request working on it right now.
			}
			$entries[ $name ] = $entry;
		}
		uasort(
			$entries,
			function ( $a, $b ) {
				return (float) $a['t'] <=> (float) $b['t'];
			}
		);

		foreach ( $entries as $name => $entry ) {
			$user_id = (int) $entry['user'];
			$blog_id = (int) $entry['blog'];
			$tipo    = isset( $entry['tipo'] ) ? $entry['tipo'] : 'alta';
			$this->act_as( ! empty( $entry['super'] ) );
			$applied = true;
			if ( 'alta' === $tipo ) {
				$this->spread_member( $user_id, $blog_id );
			} else {
				// Role changes and removals wait until they can be applied.
				$applied = false;
			}
			$this->act_as( null );
			// A role not applied stays for the next sweep.
			if ( $applied ) {
				delete_site_option( $name );
			}
		}
	}

	/**
	 * Notes a change before it is spread: if the request dies first, the hourly sweep does it.
	 *
	 * @param string $tipo    alta, perfil or baja.
	 * @param int    $user_id User ID.
	 * @param int    $blog_id Site where it happened.
	 * @param array  $extra   More data (the role of a role change).
	 * @return string Name of the note.
	 */
	private function note_intent( $tipo, $user_id, $blog_id, array $extra = array() ) {
		$name = self::PENDING_PREFIX . strtolower( wp_generate_password( 12, false ) );
		add_site_option(
			$name,
			array_merge(
				array(
					'tipo'  => $tipo,
					'user'  => (int) $user_id,
					'blog'  => (int) $blog_id,
					'super' => $this->is_acting_super(),
					't'     => microtime( true ),
				),
				$extra
			)
		);

		return $name;
	}

	/**
	 * Spreads the memberships noted during the request, with the role every user has now.
	 */
	public function spread_pending() {
		$pending       = $this->pending;
		$this->pending = array();

		foreach ( $pending as $user_id => $sites ) {
			foreach ( $sites as $blog_id => $name ) {
				$this->spread_member( (int) $user_id, (int) $blog_id );
				delete_site_option( $name );
			}
		}
	}

	/**
	 * Spreads now the membership of a user on a site, with the role they have there. Used at the
	 * end of the request and by the catch-up, which needs the work done before it moves on.
	 *
	 * @param int $user_id User ID.
	 * @param int $blog_id Site ID.
	 */
	public function spread_member( $user_id, $blog_id ) {
		if ( ! is_user_member_of_blog( $user_id, $blog_id ) ) {
			return;
		}

		$roles = $this->roles_on( $user_id, $blog_id );
		if ( $roles ) {
			$this->spread_membership( $user_id, (string) $roles[0], $blog_id );
		}
	}

	/**
	 * Notes the site whose roles of a user have just been saved. set_user_role does not say which
	 * site it is, and a role can be set on a site without switching to it (new WP_User( $id, '',
	 * $site )->set_role()): the current site is then another one.
	 *
	 * @param int    $meta_id  Meta ID.
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Meta key.
	 */
	public function note_role_site( $meta_id, $user_id, $meta_key ) {
		global $wpdb;

		unset( $meta_id );
		if ( preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:(\d+)_)?capabilities$/', (string) $meta_key, $match ) ) {
			// Site 1 keeps the prefix without a number (wpdb::get_blog_prefix()).
			$this->role_site[ (int) $user_id ] = empty( $match[1] ) ? 1 : (int) $match[1];
		}
	}

	/**
	 * A user has got a role on a site: a new member (registration, WooCommerce customer) when they
	 * had no role before, a role change otherwise.
	 *
	 * @param int      $user_id   User ID.
	 * @param string   $role      New role.
	 * @param string[] $old_roles Previous roles.
	 */
	public function on_role_set( $user_id, $role, $old_roles ) {
		$blog_id = isset( $this->role_site[ (int) $user_id ] ) ? $this->role_site[ (int) $user_id ] : get_current_blog_id();
		unset( $this->role_site[ (int) $user_id ] );

		if ( empty( $old_roles ) ) {
			$this->queue_membership( (int) $user_id, $blog_id );
			return;
		}
	}

	/**
	 * Applies the next changes with the rights of the person who made them: the catch-up replays
	 * changes made during the period by others.
	 *
	 * @param bool|null $super Whether that person was a super administrator; null to go back to
	 *                         the current user.
	 */
	public function act_as( $super ) {
		$this->acting_super = null === $super ? null : (bool) $super;
	}

	/**
	 * Whether the person who made the change being applied is a super administrator.
	 *
	 * @return bool
	 */
	private function is_acting_super() {
		return null !== $this->acting_super ? $this->acting_super : is_super_admin();
	}

	/**
	 * Roles of a user on a site.
	 *
	 * @param int $user_id User ID.
	 * @param int $site_id Site ID.
	 * @return string[]
	 */
	private function roles_on( $user_id, $site_id ) {
		switch_to_blog( (int) $site_id );
		$user  = get_userdata( (int) $user_id );
		$roles = $user ? array_values( (array) $user->roles ) : array();
		restore_current_blog();
		return $roles;
	}


	/**
	 * Adds a user to the sites linked with the one they joined.
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role on the site they joined.
	 * @param int    $blog_id Site they joined.
	 */
	private function spread_membership( $user_id, $role, $blog_id ) {
		if ( $this->running || ! $user_id || '' === $role ) {
			return;
		}

		$options = $this->get_options();
		if ( in_array( $role, (array) $options['exclude_roles'], true ) || is_super_admin( $user_id ) ) {
			return;
		}

		$this->running = true;

		foreach ( APG_Multisite_Network::instance()->get_linked( 'users', $blog_id ) as $site_id ) {
			$this->add_to_site( $user_id, $role, $site_id, $options, (int) $blog_id );
		}

		$this->running = false;
	}

	/**
	 * Adds a user to a site, unless they are a member already.
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role on the source site.
	 * @param int    $site_id Target site.
	 * @param array  $options Module settings.
	 * @param int    $source  Site the user joined, kept in the log for a retry.
	 * @return bool Whether the user was added.
	 */
	private function add_to_site( $user_id, $role, $site_id, array $options, $source = 0 ) {
		if ( is_user_member_of_blog( $user_id, $site_id ) ) {
			return false;
		}

		$target_role = $this->wanted_role( $role, $site_id, $options );
		if ( in_array( $target_role, (array) $options['exclude_roles'], true ) || $this->is_privileged( $target_role, $site_id ) ) {
			return false;
		}

		$result = add_user_to_blog( $site_id, $user_id, $target_role );
		APG_Multisite_Log::add(
			$this->get_id(),
			'member_add',
			array(
				'status'      => true === $result ? 'ok' : 'failed',
				'blog_id'     => (int) $source,
				'object_id'   => $user_id,
				'target_blog' => $site_id,
				'reference'   => $target_role,
				'detail'      => true === $result ? array() : array(
					'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
					'super'   => $this->is_acting_super(),
				),
			)
		);

		return true === $result;
	}


	/**
	 * Retries adding a member that failed. Callback of the activity log.
	 *
	 * @param array $row Log row.
	 * @return true|WP_Error
	 */
	public function retry_member_add( array $row ) {
		if ( is_user_member_of_blog( (int) $row['object_id'], (int) $row['target_blog'] ) ) {
			return true;
		}
		// Only while it is still wanted: the user is still on the site they joined, the sites are
		// still linked and the role may still travel there.
		$source  = (int) $row['blog_id'];
		$options = $this->get_options();
		// The role is worked out again from what the user has now and the current settings.
		$role = (string) $row['reference'];
		if ( $source ) {
			$user = new WP_User( (int) $row['object_id'], '', $source );
			$now  = $user->roles ? (string) reset( $user->roles ) : '';
			$role = '' !== $now ? $this->wanted_role( $now, (int) $row['target_blog'], $options ) : '';
		}
		$row['reference'] = $role;
		$this->act_as( isset( $row['detail']['super'] ) ? (bool) $row['detail']['super'] : false );
		$excluded   = $source && isset( $now ) && in_array( $now, (array) $options['exclude_roles'], true );
		$privileged = '' !== $role && $this->is_privileged( $role, (int) $row['target_blog'] );
		$this->act_as( null );
		if ( $excluded || $privileged || '' === $role || ( $source && ( ! is_user_member_of_blog( (int) $row['object_id'], $source ) || ! in_array( (int) $row['target_blog'], array_map( 'intval', APG_Multisite_Network::instance()->get_linked( 'users', $source ) ), true ) ) )
			|| in_array( $role, (array) $options['exclude_roles'], true ) ) {
			return new WP_Error( 'superseded', __( 'This change is no longer wanted: the user, the role or the linked sites have changed since. It is not applied.', 'apg-multisite-suite' ) );
		}

		$this->running = true;
		$result        = add_user_to_blog( (int) $row['target_blog'], (int) $row['object_id'], (string) $row['reference'] );
		$this->running = false;

		return true === $result ? true : ( is_wp_error( $result ) ? $result : new WP_Error( 'member', __( 'It failed again.', 'apg-multisite-suite' ) ) );
	}


	/**
	 * Whether a role can manage the site or its users (manage options, plugins or users) and the
	 * change is not made by a super administrator. Such roles never travel on their own, whatever
	 * the list of roles left out says: otherwise the administrator of one site could become an
	 * administrator of every linked site.
	 *
	 * @param string $role    Role.
	 * @param int    $site_id Site where the role would be given or taken.
	 * @return bool
	 */
	private function is_privileged( $role, $site_id ) {
		if ( $this->is_acting_super() ) {
			return false;
		}

		switch_to_blog( (int) $site_id );
		$object = get_role( $role );
		restore_current_blog();

		if ( ! $object ) {
			return false;
		}

		$caps = array_keys( array_filter( (array) $object->capabilities ) );

		return (bool) array_intersect( $caps, array( 'manage_options', 'promote_users', 'edit_users', 'create_users', 'delete_users', 'activate_plugins', 'install_plugins' ) );
	}

	/**
	 * Returns the role to give on a site: the wanted one when the site has it, its default role
	 * otherwise.
	 *
	 * @param string $role    Wanted role.
	 * @param int    $site_id Site ID.
	 * @return string
	 */
	private function role_on_site( $role, $site_id ) {
		switch_to_blog( $site_id );
		$exists  = null !== get_role( $role );
		$default = (string) get_option( 'default_role', 'subscriber' );
		restore_current_blog();

		return $exists ? $role : $default;
	}

}
