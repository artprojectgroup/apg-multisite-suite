<?php
/**
 * Staging module.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Test environments with a push to production: a copy of a site, of the whole network or of a
 * single website, where changes are tried, and that is merged back into production object by
 * object, keeping what production got meanwhile (orders, customers, comments).
 *
 * Its pieces:
 * - APG_Multisite_Staging_Store: the stagings and their state;
 * - APG_Multisite_Staging_Map: which object of production is which object of the staging, and
 *   the photo each one had when the staging was made;
 * - APG_Multisite_Staging_Photo and APG_Multisite_Staging_Objects: the photos, comparable
 *   between both sides, and the objects that take part;
 * - APG_Multisite_Staging_Journal: what changes in production while a staging exists;
 * - APG_Multisite_Staging_Runner: the jobs, in batches (create and delete:
 *   APG_Multisite_Staging_Creator; compare: APG_Multisite_Staging_Diff; push and refresh:
 *   APG_Multisite_Staging_Merge; the whole network: APG_Multisite_Staging_Network);
 * - APG_Multisite_Staging_Guard: the protection of the copies;
 * - APG_Multisite_Staging_Single: what a single website needs outside its tables.
 */
class APG_Multisite_Staging_Module extends APG_Multisite_Module {

	/**
	 * Ways to treat the e-mails of a staging.
	 */
	const MAIL_MODES = array( 'block', 'redirect', 'allow' );

	/**
	 * Screen of a single website, under Tools.
	 */
	const SINGLE_PAGE = 'apg-multisite-staging';

	/**
	 * AJAX action of the jobs (and nonce action).
	 */
	const AJAX_ACTION = 'apg_multisite_staging';

	/**
	 * Action of admin-post.php for the short actions (undo, links, settings of a single website).
	 */
	const POST_ACTION = 'apg_multisite_staging_action';

	/**
	 * Notice kept for the next screen.
	 */
	const NOTICE = 'apg_multisite_staging_notice_';

	/**
	 * {@inheritDoc}
	 */
	public function get_id() {
		return 'staging';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name() {
		return __( 'Test environment', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description() {
		$text = __( 'Make a hidden test environment of a site of the network, protected from visitors, emails and external services, and try your changes on it before making them in production.', 'apg-multisite-suite' );
		return $text;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_defaults() {
		return array(
			'roles'      => array( 'administrator' ),
			'mail'       => 'block',
			'mail_to'    => '',
			'mail_allow' => '',
			'http_allow' => '',
			'folder'     => 'staging',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_sections() {
		return array(
			'environments' => __( 'Environments', 'apg-multisite-suite' ),
			'settings'     => __( 'Settings', 'apg-multisite-suite' ),
		);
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
	 * Capability that manages the stagings.
	 *
	 * @return string
	 */
	public static function capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		// The journal, the protection and the jobs work whatever the state of the module and of
		// the license: a staging that exists has to stay protected and know what production does.
		APG_Multisite_Staging_Guard::register();
		APG_Multisite_Staging_Neighbours::register();
		APG_Multisite_Staging_Runner::register();
		add_action( 'wp_uninitialize_site', array( $this, 'forget_site' ) );
		// Not from inside the staging of a single website: there manage_options is checked against
		// the users of the copy, while the stagings are those of production, so an administrator
		// of the copy only (a designer) could push, undo or bring orders of production.
		if ( ! ( defined( 'APG_MULTISITE_STAGING' ) && ! is_multisite() ) ) {
			add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax' ) );
			add_action( 'admin_post_' . self::POST_ACTION, array( $this, 'post_action' ) );
		}

	}


	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function enqueue_settings_assets( $section ) {
		unset( $section );
		APG_Multisite_Settings::enqueue_process_script();
	}

	/**
	 * Forgets the stagings of a deleted site.
	 *
	 * @param WP_Site $site Deleted site.
	 */
	public function forget_site( $site ) {
		if ( $site instanceof WP_Site ) {
			APG_Multisite_Staging_Store::forget_site( (int) $site->blog_id );
		}
	}

	/**
	 * Address of the screen of the stagings, optionally of one of them.
	 *
	 * @param int    $staging_id Staging to review, 0 for the list.
	 * @param string $section    environments or settings.
	 * @return string
	 */
	public static function screen_url( $staging_id = 0, $section = 'environments' ) {
		$url = is_multisite() ? APG_Multisite_Settings::get_page_url( 'staging', $section ) : add_query_arg(
			array(
				'page'    => self::SINGLE_PAGE,
				'section' => $section,
			),
			admin_url( 'tools.php' )
		);
		return $staging_id ? add_query_arg( 'staging', (int) $staging_id, $url ) : $url;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function render_section( $section ) {
		if ( 'settings' === $section ) {
			$this->render_settings();
			return;
		}

		$this->render_environments();
	}


	/**
	 * Prints the notice kept for this screen.
	 */
	private function print_notice() {
		$notice = get_site_transient( self::NOTICE . get_current_user_id() );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_site_transient( self::NOTICE . get_current_user_id() );
		$message = '<p>' . esc_html( (string) $notice['text'] ) . '</p>';
		if ( ! empty( $notice['link'] ) ) {
			// The link, with the Copy button of proceso.js.
			$message .= '<p class="apg-multisite-copy-field"><label for="apg_msst_enlace" class="screen-reader-text">' . esc_html__( 'Temporary link', 'apg-multisite-suite' ) . '</label><input type="text" id="apg_msst_enlace" class="large-text code" readonly="readonly" value="' . esc_attr( $notice['link'] ) . '" /> <button type="button" class="button apg-multisite-copy" data-target="apg_msst_enlace">' . esc_html__( 'Copy', 'apg-multisite-suite' ) . '</button></p>';
		}
		// wp_admin_notice() would strip the field and the button: the same notice, with them allowed.
		echo wp_kses(
			wp_get_admin_notice(
				$message,
				array(
					'type'           => empty( $notice['error'] ) ? 'success' : 'error',
					'dismissible'    => true,
					'paragraph_wrap' => false,
				)
			),
			array_merge(
				wp_kses_allowed_html( 'post' ),
				array(
					'input'  => array(
						'type'     => true,
						'id'       => true,
						'class'    => true,
						'readonly' => true,
						'value'    => true,
					),
					'button' => array(
						'type'        => true,
						'class'       => true,
						'data-target' => true,
					),
				)
			)
		);
	}

	/**
	 * Outputs the list of stagings, with what can be done with each one, and the form that
	 * creates them.
	 */
	private function render_environments() {
		if ( is_multisite() ) {
			$this->print_notice();
		}
		$stagings = APG_Multisite_Upgrades::table_exists( APG_Multisite_Staging_Store::table() ) ? APG_Multisite_Staging_Store::query( array( 'parent_id' => 0 ) ) : array();
		// Only the stagings of a site: those of the whole network or of a website need the Pro version.
		$shown   = array_filter(
			$stagings,
			static function ( $staging ) {
				return 'site' === $staging->kind;
			}
		);
		$intro   = __( 'Each test environment is a copy of a site of the network, hidden from visitors and search engines. Try your changes on it and, when they are ready, make them in production.', 'apg-multisite-suite' );
		$columns = 6;
		?>
		<h2><?php esc_html_e( 'Test environments', 'apg-multisite-suite' ); ?></h2>
		<p><?php echo esc_html( $intro ); ?></p>
		<table class="widefat striped apg-multisite-stagings">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Production', 'apg-multisite-suite' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Test environment', 'apg-multisite-suite' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Type', 'apg-multisite-suite' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'apg-multisite-suite' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Created', 'apg-multisite-suite' ); ?></th>
					<?php
					?>
					<th scope="col"><?php esc_html_e( 'Actions', 'apg-multisite-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $shown ) : ?>
					<tr><td colspan="<?php echo (int) $columns; ?>"><?php esc_html_e( 'There are no test environments yet.', 'apg-multisite-suite' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $shown as $staging ) {
					$this->render_row( $staging, false );
				}
				?>
			</tbody>
		</table>
		<?php
		$this->render_create( $stagings );
	}

	/**
	 * One staging in the list.
	 *
	 * @param object $staging Staging.
	 * @param bool   $child   Whether it is a site of a staging of the whole network.
	 */
	private function render_row( $staging, $child ) {
		$kinds  = array(
			'site'    => __( 'Site', 'apg-multisite-suite' ),
			'network' => __( 'Whole network', 'apg-multisite-suite' ),
			'single'  => __( 'Website', 'apg-multisite-suite' ),
		);
		$states = array(
			'creating'   => __( 'Being created', 'apg-multisite-suite' ),
			'ready'      => __( 'Ready', 'apg-multisite-suite' ),
			'pushing'    => __( 'Being pushed to production', 'apg-multisite-suite' ),
			'refreshing' => __( 'Being refreshed from production', 'apg-multisite-suite' ),
			'deleting'   => __( 'Being deleted', 'apg-multisite-suite' ),
			'failed'     => __( 'Stopped by an error', 'apg-multisite-suite' ),
		);
		$job    = isset( $staging->data['job'] ) ? (array) $staging->data['job'] : array();
		$status = isset( $states[ $staging->status ] ) ? $states[ $staging->status ] : $staging->status;
		?>
		<tr>
			<td><?php echo $child ? '— ' : ''; ?><?php echo esc_html( $this->site_label( $staging, 'production' ) ); ?></td>
			<td>
				<?php if ( '' !== (string) $staging->address && 'ready' === $staging->status ) : ?>
					<a href="<?php echo esc_url( $staging->address ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $this->site_label( $staging, 'staging' ) ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $this->site_label( $staging, 'staging' ) ); ?>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( $child ? $kinds['site'] : ( isset( $kinds[ $staging->kind ] ) ? $kinds[ $staging->kind ] : $staging->kind ) ); ?></td>
			<td>
				<?php echo esc_html( $status ); ?>
				<?php if ( ! empty( $job['error'] ) ) : ?>
					<br /><span class="description"><?php echo esc_html( (string) $job['error'] ); ?></span>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( $this->date_label( $staging->created ) ); ?></td>
			<?php
			?>
			<td><?php $this->render_actions( $staging, $child ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Buttons of a staging.
	 *
	 * @param object $staging Staging.
	 * @param bool   $child   Whether it is a site of a staging of the whole network.
	 */
	private function render_actions( $staging, $child ) {
		$running = APG_Multisite_Staging_Runner::running( $staging );
		if ( $running ) {
			$job = (array) $staging->data['job'];
			$this->job_button( $staging, 'resume', __( 'See the progress', 'apg-multisite-suite' ), __( 'Job of the test environment', 'apg-multisite-suite' ), '', isset( $job['task'] ) ? (string) $job['task'] : '' );
			return;
		}
		if ( 'ready' === $staging->status ) {
			$reset = __( 'The test environment is made again from production as it is now. What was done in it is lost. Go on?', 'apg-multisite-suite' );
			if ( ! $child ) {
				$this->job_button( $staging, 'reset', __( 'Reset', 'apg-multisite-suite' ), __( 'Resetting the test environment', 'apg-multisite-suite' ), $reset, '', true );
				if ( 'network' !== $staging->kind ) {
					echo ' <a class="button" href="' . esc_url(
						wp_nonce_url(
							add_query_arg(
								array(
									'action'  => self::POST_ACTION,
									'do'      => 'link',
									'staging' => $staging->id,
								),
								admin_url( 'admin-post.php' )
							),
							self::POST_ACTION
						)
					) . '">' . esc_html__( 'Temporary link', 'apg-multisite-suite' ) . '</a>';
				}
			}
		}
		if ( ! $child ) {
			$delete = __( 'The test environment is deleted with everything done in it. Production is not touched. Go on?', 'apg-multisite-suite' );
			echo ' ';
			$this->job_button( $staging, 'delete', __( 'Delete', 'apg-multisite-suite' ), __( 'Deleting the test environment', 'apg-multisite-suite' ), $delete, '', true );
		}
	}

	/**
	 * A button that runs a job of a staging in the progress window.
	 *
	 * @param object $staging   Staging.
	 * @param string $operation create|diff|push|refresh|delete|resume.
	 * @param string $label     Label.
	 * @param string $title     Title of the window.
	 * @param string $confirm   Question asked first.
	 * @param string $extra     Field IDs sent too, comma separated.
	 * @param bool   $secondary Whether the button is secondary.
	 */
	private function job_button( $staging, $operation, $label, $title, $confirm = '', $extra = '', $secondary = false ) {
		$field = 'apg_msst_' . $operation . '_' . (int) $staging->id;
		echo '<input type="hidden" id="' . esc_attr( $field ) . '" value="' . esc_attr( $operation . ':' . (int) $staging->id ) . '" />';
		$fields = array( $field );
		if ( '' !== $extra && 'resume' !== $operation ) {
			$fields = array_merge( $fields, explode( ',', $extra ) );
		}
		APG_Multisite_Settings::render_process_button( $label, self::AJAX_ACTION, $title, $fields, $confirm, array( 'secondary' => $secondary ) );
	}

	/**
	 * Form that creates a staging.
	 *
	 * @param object[] $stagings Stagings.
	 */
	private function render_create( array $stagings ) {
		$backup = class_exists( 'APG_Backup_Anonimizar' );
		?>
		<h2><?php esc_html_e( 'New test environment', 'apg-multisite-suite' ); ?></h2>
		<table class="form-table" role="presentation">
			<?php if ( is_multisite() ) : ?>
				<?php
				$taken = array();
				foreach ( $stagings as $staging ) {
					$taken[] = (int) $staging->production_blog;
				}
				$help = __( 'The copy of a site is a new hidden site of the network, with the users and roles of production. Users are shared by the network: those created in the copy are users of the network too.', 'apg-multisite-suite' );
				?>
				<tr>
					<th scope="row"><label for="apg_msst_site"><?php esc_html_e( 'Copy of', 'apg-multisite-suite' ); ?></label></th>
					<td>
						<select id="apg_msst_site" class="apg-multisite-select">
							<?php
							?>
							<?php foreach ( APG_Multisite_Network::instance()->get_sites() as $site ) : ?>
								<?php
								if ( in_array( (int) $site->blog_id, $taken, true ) || APG_Multisite_Site_Cloner_Module::is_staging( (int) $site->blog_id ) ) {
									continue;
								}
								?>
								<option value="<?php echo esc_attr( (string) $site->blog_id ); ?>"><?php echo esc_html( untrailingslashit( $site->domain . $site->path ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php echo esc_html( $help ); ?></p>
					</td>
				</tr>
			<?php endif; ?>
			<?php
			?>
			<?php if ( $backup ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Personal data', 'apg-multisite-suite' ); ?></th>
					<td><label><input type="checkbox" id="apg_msst_anon" /> <?php esc_html_e( 'Anonymize the customers, orders and comments of the copy with APG Backup Suite', 'apg-multisite-suite' ); ?></label></td>
				</tr>
			<?php endif; ?>
		</table>
		<p>
			<?php
			echo '<input type="hidden" id="apg_msst_create_0" value="create:0" />';
			APG_Multisite_Settings::render_process_button( __( 'Create the test environment', 'apg-multisite-suite' ), self::AJAX_ACTION, __( 'Creating the test environment', 'apg-multisite-suite' ), array( 'apg_msst_create_0', 'apg_msst_site', 'apg_msst_host', 'apg_msst_anon' ) );
			?>
		</p>
		<?php
	}

	/**
	 * Name of one side of a staging.
	 *
	 * @param object $staging Staging.
	 * @param string $side    production or staging.
	 * @return string
	 */
	private function site_label( $staging, $side ) {
		if ( 'network' === $staging->kind ) {
			return 'production' === $side ? __( 'Every site', 'apg-multisite-suite' ) : __( 'A copy of every site', 'apg-multisite-suite' );
		}
		if ( 'single' === $staging->kind ) {
			return 'production' === $side ? home_url( '/' ) : ( '' !== (string) $staging->address ? (string) $staging->address : '—' );
		}

		$blog_id = 'production' === $side ? $staging->production_blog : $staging->staging_blog;
		$details = $blog_id ? get_site( $blog_id ) : null;

		return $details ? untrailingslashit( $details->domain . $details->path ) : '—';
	}

	/**
	 * A date of the table (GMT) in the time zone and format of the site.
	 *
	 * @param string $date Date (GMT, MySQL format).
	 * @return string
	 */
	private function date_label( $date ) {
		$time = strtotime( $date . ' UTC' );
		return $time ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '—';
	}


	/**
	 * Jobs of the stagings: the first request starts the job (create, compare, push, refresh,
	 * delete), the next ones advance it. AJAX.
	 */
	public function ajax() {
		APG_Multisite_Settings::check_ajax_request( self::AJAX_ACTION, self::capability(), false );

		$state = isset( $_POST['state'] ) ? absint( wp_unslash( $_POST['state'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( ! $state ) {
			$state = $this->start_from_request();
		}

		$job = APG_Multisite_Staging_Runner::advance( $state );
		if ( ! empty( $job['busy'] ) ) {
			wp_send_json_success(
				array(
					'busy'  => true,
					'state' => (string) $state,
				)
			);
		}
		$progress          = APG_Multisite_Staging_Runner::progress( $job );
		$progress['state'] = (string) $state;
		if ( 0 === $progress['remaining'] && ! $progress['failed'] ) {
			$staging              = APG_Multisite_Staging_Store::get( $state );
			$progress['redirect'] = $staging && in_array( $job['task'], array( 'diff', 'push' ), true ) && 'network' !== $staging->kind ? self::screen_url( $state ) : self::screen_url();
		}
		wp_send_json_success( $progress );
	}

	/**
	 * Starts the job asked for by the first request of the progress window.
	 *
	 * @return int Staging.
	 */
	private function start_from_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by the caller.
		$operation = '';
		$id        = 0;
		foreach ( array_keys( $_POST ) as $name ) {
			if ( 0 === strpos( (string) $name, 'apg_msst_' ) && isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) && preg_match( '/^(create|diff|push|refresh|delete|reset|resume):(\d+)$/', sanitize_text_field( wp_unslash( $_POST[ $name ] ) ), $found ) ) {
				$operation = $found[1];
				$id        = (int) $found[2];
				break;
			}
		}
		$text = static function ( $key ) {
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};
		$list = isset( $_POST['apg_msst_review'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['apg_msst_review'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// The free version creates, resets and deletes the staging of a site.
		$operations = array( 'create', 'delete', 'reset', 'resume' );
		$kinds      = array( 'site' );
		$current = $id ? APG_Multisite_Staging_Store::get( $id ) : null;
		if ( ! in_array( $operation, $operations, true ) || ( $current && ! in_array( $current->kind, $kinds, true ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown operation.', 'apg-multisite-suite' ) ) );
		}

		switch ( $operation ) {
			case 'create':
				$site   = $text( 'apg_msst_site' );
				$result = APG_Multisite_Staging_Creator::create(
					array(
						'kind'            => ! is_multisite() ? 'single' : ( 'network' === $site ? 'network' : 'site' ),
						'production_blog' => (int) $site,
						'host'            => $text( 'apg_msst_host' ),
						'anonymize'       => 'yes' === $text( 'apg_msst_anon' ),
					)
				);
				break;
			case 'delete':
			case 'reset':
				$result = APG_Multisite_Staging_Runner::start( $id, $operation );
				break;
			case 'resume':
				$result = $id;
				break;
			default:
				$result = new WP_Error( 'operation', __( 'Unknown operation.', 'apg-multisite-suite' ) );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		return 'create' === $operation ? (int) $result : $id;
	}


	/**
	 * Short actions: undo the last push, a temporary link, and the settings of a single website.
	 * admin-post.php handler.
	 */
	public function post_action() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}
		check_admin_referer( self::POST_ACTION );

		$do      = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$id      = isset( $_REQUEST['staging'] ) ? absint( $_REQUEST['staging'] ) : 0;
		$notice  = array( 'text' => '' );
		$section = 'environments';
		$back    = 0;

		switch ( $do ) {
			case 'link':
				$link           = APG_Multisite_Staging_Guard::create_link( $id, 7 );
				$notice['text'] = '' !== $link ? __( 'Temporary link to the test environment, open for 7 days for anyone who has it (no account needed). Share it only with who has to see the copy:', 'apg-multisite-suite' ) : __( 'The link could not be made.', 'apg-multisite-suite' );
				$notice['link'] = $link;
				break;
		}

		set_site_transient( self::NOTICE . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect( self::screen_url( $back, $section ) );
		exit;
	}

	/**
	 * Outputs the settings of the test environments.
	 */
	private function render_settings() {
		$options = $this->get_options();
		$roles   = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[ $slug ] = translate_user_role( $name );
		}
		?>
		<h2><?php esc_html_e( 'Protection of the test environments', 'apg-multisite-suite' ); ?></h2>
		<p><?php esc_html_e( 'A test environment is a copy of a live site: these settings keep it out of sight and stop it from reaching your customers or other services.', 'apg-multisite-suite' ); ?></p>
		<table class="form-table" role="presentation">
			<?php
			$this->render_checklist_row( 'roles', __( 'Who can enter', 'apg-multisite-suite' ), $roles, __( 'Only logged-in users with these roles see the test environments, also through the REST API and the feeds. Everybody else gets the login screen. Network administrators can always enter.', 'apg-multisite-suite' ) );
			$this->render_select_row(
				'mail',
				__( 'Emails', 'apg-multisite-suite' ),
				array(
					'block'    => __( 'Block every email', 'apg-multisite-suite' ),
					'redirect' => __( 'Send every email to one address', 'apg-multisite-suite' ),
					'allow'    => __( 'Only send to the addresses and domains allowed', 'apg-multisite-suite' ),
				),
				__( 'Blocked emails are recorded in the activity log, without their recipients or content.', 'apg-multisite-suite' )
			);
			?>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $this->field_id( 'mail_to' ) ); ?>"><?php esc_html_e( 'Address for every email', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<input type="email" class="regular-text" id="<?php echo esc_attr( $this->field_id( 'mail_to' ) ); ?>" name="<?php echo esc_attr( $this->field_name( 'mail_to' ) ); ?>" value="<?php echo esc_attr( $options['mail_to'] ); ?>" />
					<p class="description"><?php esc_html_e( 'With “Send every email to one address”: the real recipients are added to the subject.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $this->field_id( 'mail_allow' ) ); ?>"><?php esc_html_e( 'Allowed recipients', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<textarea class="large-text code" rows="3" id="<?php echo esc_attr( $this->field_id( 'mail_allow' ) ); ?>" name="<?php echo esc_attr( $this->field_name( 'mail_allow' ) ); ?>"><?php echo esc_textarea( $options['mail_allow'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'With Only send to the addresses and domains allowed: one address or domain per line, such as name@example.com or @example.com.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $this->field_id( 'http_allow' ) ); ?>"><?php esc_html_e( 'Allowed external services', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<textarea class="large-text code" rows="3" id="<?php echo esc_attr( $this->field_id( 'http_allow' ) ); ?>" name="<?php echo esc_attr( $this->field_name( 'http_allow' ) ); ?>"><?php echo esc_textarea( $options['http_allow'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One host per line, such as api.example.com. A test environment does not call payment gateways or deliver webhooks; WordPress.org, the updates and this list are allowed. The calls stopped are recorded in the activity log.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<?php
			?>
		</table>
		<?php
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @param array  $input   Submitted values.
	 * @param array  $options Current module settings.
	 * @return array
	 */
	public function sanitize_section( $section, array $input, array $options ) {
		if ( 'settings' !== $section ) {
			return $options;
		}

		$roles = array_keys( wp_roles()->get_names() );

		$options['roles']      = $this->input_list_keeping( $input, 'roles', $roles, $options );
		$options['mail']       = $this->input_choice( $input, 'mail', self::MAIL_MODES, 'block' );
		$options['mail_to']    = isset( $input['mail_to'] ) ? sanitize_email( (string) $input['mail_to'] ) : '';
		$options['mail_allow'] = self::clean_lines( isset( $input['mail_allow'] ) ? $input['mail_allow'] : '', 'mail' );
		$options['http_allow'] = self::clean_lines( isset( $input['http_allow'] ) ? $input['http_allow'] : '', 'host' );

		// Redirecting the e-mails without an address would lose them: they are blocked instead.
		if ( 'redirect' === $options['mail'] && '' === $options['mail_to'] ) {
			$options['mail'] = 'block';
		}

		return $options;
	}

	/**
	 * Cleans a list of one value per line.
	 *
	 * @param string $text Submitted text.
	 * @param string $kind mail (addresses and @domains) or host.
	 * @return string One valid value per line.
	 */
	private static function clean_lines( $text, $kind ) {
		$lines = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) $text ) as $line ) {
			$line = strtolower( trim( $line ) );
			if ( '' === $line ) {
				continue;
			}
			if ( 'host' === $kind ) {
				// A host name, or one that starts with a dot for its subdomains too (.example.com).
				$dot  = 0 === strpos( $line, '.' ) ? '.' : '';
				$host = wp_parse_url( false === strpos( $line, '//' ) ? 'https://' . ltrim( $line, '.' ) : $line, PHP_URL_HOST );
				if ( is_string( $host ) && preg_match( '/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)*$/', $host ) ) {
					$lines[] = $dot . $host;
				}
			} elseif ( 0 === strpos( $line, '@' ) ) {
				$domain = preg_replace( '/[^a-z0-9.\-]/', '', substr( $line, 1 ) );
				if ( false !== strpos( $domain, '.' ) ) {
					$lines[] = '@' . $domain;
				}
			} elseif ( is_email( $line ) ) {
				$lines[] = $line;
			}
		}

		return implode( "\n", array_unique( $lines ) );
	}
}
