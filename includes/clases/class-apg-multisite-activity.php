<?php
/**
 * Activity tab of the settings page: the log of the network, its retries, its CSV export and the
 * support report.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Native list table of the activity log.
 */
final class APG_Multisite_Activity extends WP_List_Table {

	/**
	 * Admin-post action, and nonce action, of the buttons of the tab.
	 */
	const ACTION = 'apg_multisite_actividad';

	/**
	 * Rows per page.
	 */
	const PER_PAGE = 50;

	/**
	 * Filters of the request.
	 *
	 * @var array
	 */
	private $filters = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'apg_multisite_entry',
				'plural'   => 'apg_multisite_entries',
				'ajax'     => false,
				'screen'   => 'apg-multisite-activity',
			)
		);

		$this->filters = self::request_filters();
	}

	/**
	 * Filters of the list in the request.
	 *
	 * @return array
	 */
	private static function request_filters() {
		// Only read to filter the list, never to change anything.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filters of a list that only reads, each one a sanitized key; nothing changes.
		return array(
			'module'  => isset( $_GET['module'] ) ? sanitize_key( wp_unslash( $_GET['module'] ) ) : '',
			'status'  => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'job'     => isset( $_GET['job'] ) ? sanitize_key( wp_unslash( $_GET['job'] ) ) : '',
			// A site, as origin or as target of the operation.
			'blog_id' => isset( $_GET['apg-multisite-filter-site'] ) ? absint( wp_unslash( $_GET['apg-multisite-filter-site'] ) ) : 0,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The filters of the list as arguments of an address, with the names request_filters() reads.
	 *
	 * @return array
	 */
	private function filter_args() {
		$args = array_filter( $this->filters );
		if ( isset( $args['blog_id'] ) ) {
			$args['apg-multisite-filter-site'] = $args['blog_id'];
			unset( $args['blog_id'] );
		}
		return $args;
	}

	/**
	 * Registers the handler of the buttons.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Names of the modules.
	 *
	 * @return array Slug => name.
	 */
	private static function modules() {
		$names = array();
		foreach ( APG_Multisite::instance()->get_modules() as $id => $module ) {
			$names[ $id ] = $module->get_name();
		}
		// What is not a module: the plugins and themes of the network.
		$names['plugins'] = __( 'Plugins and themes', 'apg-multisite-suite' );
		return $names;
	}

	/**
	 * Text of an action.
	 *
	 * @param string $action Action slug.
	 * @param string $module Module slug: the same slug can mean something else in another module.
	 * @return string
	 */
	private static function action_label( $action, $module = '' ) {
		$own = array(
			'staging:undo' => __( 'Last push to production undone', 'apg-multisite-suite' ),
		);
		if ( isset( $own[ $module . ':' . $action ] ) ) {
			return $own[ $module . ':' . $action ];
		}

		$labels = array(
			'stock'               => __( 'Stock moved', 'apg-multisite-suite' ),
			'plugins_activate'    => __( 'Plugins activated in sites', 'apg-multisite-suite' ),
			'plugins_deactivate'  => __( 'Plugins deactivated in sites', 'apg-multisite-suite' ),
			'new_site_defaults'   => __( 'Plugins or theme of a new site not applied', 'apg-multisite-suite' ),
			'html_filtered'       => __( 'HTML removed from a copy', 'apg-multisite-suite' ),
			'block_settings'      => __( 'Block theme settings not copied', 'apg-multisite-suite' ),
			'variation'           => __( 'Variation added to the linked products', 'apg-multisite-suite' ),
			'coupon'              => __( 'Coupon shared', 'apg-multisite-suite' ),
			'member_add'          => __( 'Member added', 'apg-multisite-suite' ),
			'member_remove'       => __( 'Member removed', 'apg-multisite-suite' ),
			'role'                => __( 'Role changed', 'apg-multisite-suite' ),
			'clone_start'         => __( 'Clone started', 'apg-multisite-suite' ),
			'clone_done'          => __( 'Clone finished', 'apg-multisite-suite' ),
			'replace_start'       => __( 'Search and replace started', 'apg-multisite-suite' ),
			'replace_done'        => __( 'Search and replace finished', 'apg-multisite-suite' ),
			'file'                => __( 'File not copied', 'apg-multisite-suite' ),
			'value'               => __( 'Value not replaced', 'apg-multisite-suite' ),
			'template'            => __( 'Template not applied', 'apg-multisite-suite' ),
			'replicate'           => __( 'Media item not replicated', 'apg-multisite-suite' ),
			'job_pause'           => __( 'Job paused', 'apg-multisite-suite' ),
			'job_resume'          => __( 'Job resumed', 'apg-multisite-suite' ),
			'job_cancel'          => __( 'Job cancelled', 'apg-multisite-suite' ),
			'job_restore'         => __( 'Job undone', 'apg-multisite-suite' ),
			'job_drop'            => __( 'Backup deleted', 'apg-multisite-suite' ),
			'job_delete_site'     => __( 'New site deleted', 'apg-multisite-suite' ),
			'job_delete'          => __( 'Job deleted', 'apg-multisite-suite' ),
			'member_preview'      => __( 'Simulated membership', 'apg-multisite-suite' ),
			'check'               => __( 'Product checked', 'apg-multisite-suite' ),
			'audit'               => __( 'Media link checked', 'apg-multisite-suite' ),
			'detach'              => __( 'Own files not copied', 'apg-multisite-suite' ),
			'mail_blocked'        => __( 'Email stopped in a test environment', 'apg-multisite-suite' ),
			'preview'             => __( 'Settings copy simulated', 'apg-multisite-suite' ),
			'undo'                => __( 'Settings copy undone', 'apg-multisite-suite' ),
			'menu'                => __( 'Menu not copied, left as it was', 'apg-multisite-suite' ),
			'stock_unlocked'      => __( 'Stock changed during a reconciliation', 'apg-multisite-suite' ),
			'stock_unshared'      => __( 'Stock change not shared', 'apg-multisite-suite' ),
			'translate_copy'      => __( 'Content copied to translate', 'apg-multisite-suite' ),
			'fields_unlocked'     => __( 'Product edited during the catch-up', 'apg-multisite-suite' ),
			'renamed'             => __( 'Changed file followed on another site', 'apg-multisite-suite' ),
			'machine_translation' => __( 'Machine translation', 'apg-multisite-suite' ),
			'links_followed'      => __( 'Links to a changed file updated on another site', 'apg-multisite-suite' ),
			'folder_kept'         => __( 'Files of a deleted site kept', 'apg-multisite-suite' ),
			'convert'             => __( 'Conversion from WPML or Polylang', 'apg-multisite-suite' ),
			'convert_post'        => __( 'Content not converted', 'apg-multisite-suite' ),
			'mirror'              => __( 'Mirrored content not copied', 'apg-multisite-suite' ),
			'create_start'        => __( 'Test environment started', 'apg-multisite-suite' ),
			'create'              => __( 'Test environment created', 'apg-multisite-suite' ),
			'delete'              => __( 'Test environment deleted', 'apg-multisite-suite' ),
			'push'                => __( 'Test environment pushed to production', 'apg-multisite-suite' ),
			'refresh'             => __( 'Test environment refreshed from production', 'apg-multisite-suite' ),
			'backup_suite'        => __( 'Backup with APG Backup Suite', 'apg-multisite-suite' ),
			'http_blocked'        => __( 'Request stopped in a test environment', 'apg-multisite-suite' ),
		);

		return isset( $labels[ $action ] ) ? $labels[ $action ] : $action;
	}

	/**
	 * Texts of the statuses.
	 *
	 * @return array
	 */
	private static function statuses() {
		return array(
			'ok'      => __( 'Done', 'apg-multisite-suite' ),
			'failed'  => __( 'Failed', 'apg-multisite-suite' ),
			'retried' => __( 'Retried', 'apg-multisite-suite' ),
			'pending' => __( 'Pending', 'apg-multisite-suite' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_columns() {
		return array(
			'created' => __( 'Date', 'apg-multisite-suite' ),
			'action'  => __( 'What', 'apg-multisite-suite' ),
			'object'  => __( 'Where', 'apg-multisite-suite' ),
			'status'  => __( 'Status', 'apg-multisite-suite' ),
			'detail'  => __( 'Detail', 'apg-multisite-suite' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * The columns take the width of their content: the detail is the long one.
	 *
	 * @return string[]
	 */
	protected function get_table_classes() {
		return array( 'widefat', 'striped', $this->_args['plural'] );
	}

	/**
	 * {@inheritDoc}
	 */
	public function prepare_items() {
		// Movements a dead request left pending show as failed, ready to retry.
		APG_Multisite_Log::expire_pending();
		$this->_column_headers = array( $this->get_columns(), array(), array() );

		$page  = $this->get_pagenum();
		$total = APG_Multisite_Log::count( $this->filters );

		$this->items = APG_Multisite_Log::query( $this->filters, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function no_items() {
		esc_html_e( 'Nothing has been logged yet.', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'created':
				return esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $item['created'] . ' UTC' ) ) );
			case 'action':
				$modules = self::modules();
				return '<strong>' . esc_html( self::action_label( $item['action'], $item['module'] ) ) . '</strong><br /><span class="description">' . esc_html( isset( $modules[ $item['module'] ] ) ? $modules[ $item['module'] ] : $item['module'] ) . '</span>';
			case 'object':
				$parts = array( __( 'Site', 'apg-multisite-suite' ) . ' #' . (int) $item['blog_id'] . ( $item['target_blog'] ? ' → #' . (int) $item['target_blog'] : '' ) );
				if ( $item['object_id'] ) {
					$parts[] = '#' . (int) $item['object_id'] . ( $item['target_id'] ? ' → #' . (int) $item['target_id'] : '' );
				}
				if ( null !== $item['quantity'] ) {
					$parts[] = ( (float) $item['quantity'] > 0 ? '+' : '' ) . rtrim( rtrim( number_format( (float) $item['quantity'], 4, '.', '' ), '0' ), '.' );
				}
				if ( '' !== $item['reference'] ) {
					$parts[] = $item['reference'];
				}
				if ( '' !== $item['job'] ) {
					$parts[] = $item['job'];
				}
				return esc_html( implode( ' · ', $parts ) );
			case 'status':
				$statuses = self::statuses();
				$html     = '<strong>' . esc_html( isset( $statuses[ $item['status'] ] ) ? $statuses[ $item['status'] ] : $item['status'] ) . '</strong>';
				if ( APG_Multisite_Log::can_retry( $item ) ) {
					$html .= '<div class="row-actions visible"><a href="' . esc_url( self::url( 'retry', array( 'id' => (int) $item['id'] ) ) ) . '">' . esc_html__( 'Retry', 'apg-multisite-suite' ) . '</a></div>';
				}
				return $html;
			case 'detail':
				$detail = $item['detail'];
				$text   = isset( $detail['message'] ) ? (string) $detail['message'] : '';
				if ( isset( $detail['path'] ) ) {
					$text = $detail['path'] . ( '' !== $text ? ': ' . $text : '' );
				} elseif ( isset( $detail['table'] ) ) {
					$text = $detail['table'] . ' #' . $detail['row'] . ' (' . $detail['column'] . ')' . ( '' !== $text ? ': ' . $text : '' );
				}
				return '<span class="apg-multisite-break">' . esc_html( $text ) . '</span>';
		}

		return '';
	}

	/**
	 * Address of a button of the tab.
	 *
	 * @param string $what What to do.
	 * @param array  $args More arguments.
	 * @return string
	 */
	private static function url( $what, array $args = array() ) {
		return wp_nonce_url(
			add_query_arg(
				array_merge(
					array(
						'action' => self::ACTION,
						'do'     => $what,
					),
					$args
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * Outputs the tab.
	 */
	public static function render() {
		$table = new self();
		$table->prepare_items();
		$failed = APG_Multisite_Log::count_retryable();
		?>
		<h2><?php esc_html_e( 'Activity', 'apg-multisite-suite' ); ?></h2>
		<?php
		$intro   = __( 'Everything the plugin did on other sites: members added, clones and their problems. What failed can be retried from here. Every day the entries older than 90 days are deleted; to delete them all now, use Delete the log.', 'apg-multisite-suite' );
		$confirm = __( 'The whole log is going to be deleted. Go on?', 'apg-multisite-suite' );
		?>
		<p><?php echo esc_html( $intro ); ?></p>
		<p>
			<?php if ( $failed ) : ?>
				<a class="button" href="<?php echo esc_url( self::url( 'retry_all' ) ); ?>">
					<?php
					/* translators: %d: number of failed operations. */
					echo esc_html( sprintf( _n( 'Retry the %d failed operation', 'Retry the %d failed operations', $failed, 'apg-multisite-suite' ), $failed ) );
					?>
				</a>
			<?php endif; ?>
			<a class="button" href="<?php echo esc_url( self::url( 'csv', $table->filter_args() ) ); ?>"><?php esc_html_e( 'Download as CSV', 'apg-multisite-suite' ); ?></a>
			<a class="button" href="<?php echo esc_url( self::url( 'report' ) ); ?>"><?php esc_html_e( 'Download the support report', 'apg-multisite-suite' ); ?></a>
			<a class="button apg-multisite-delete apg-multisite-confirm" href="<?php echo esc_url( self::url( 'clear' ) ); ?>" data-confirm="<?php echo esc_attr( $confirm ); ?>"><?php esc_html_e( 'Delete the log', 'apg-multisite-suite' ); ?></a>
		</p>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( APG_Multisite_Settings::PAGE_SLUG ); ?>" />
			<input type="hidden" name="tab" value="activity" />
			<div class="tablenav top">
				<div class="alignleft actions">
					<label class="screen-reader-text" for="apg-multisite-filter-module"><?php esc_html_e( 'Module', 'apg-multisite-suite' ); ?></label>
					<select name="module" id="apg-multisite-filter-module">
						<option value=""><?php esc_html_e( 'All modules', 'apg-multisite-suite' ); ?></option>
						<?php foreach ( self::modules() as $id => $name ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $table->filters['module'], $id ); ?>><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
					<label class="screen-reader-text" for="apg-multisite-filter-status"><?php esc_html_e( 'Status', 'apg-multisite-suite' ); ?></label>
					<select name="status" id="apg-multisite-filter-status">
						<option value=""><?php esc_html_e( 'All statuses', 'apg-multisite-suite' ); ?></option>
						<?php foreach ( self::statuses() as $id => $name ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $table->filters['status'], $id ); ?>><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
					<label class="screen-reader-text" for="apg-multisite-filter-site"><?php esc_html_e( 'Site', 'apg-multisite-suite' ); ?></label>
					<?php APG_Multisite_Settings::render_site_select( 'apg-multisite-filter-site', array(), __( 'All sites', 'apg-multisite-suite' ), $table->filters['blog_id'] ); ?>
					<?php submit_button( __( 'Filter', 'apg-multisite-suite' ), '', '', false ); ?>
				</div>
				<br class="clear" />
			</div>
		</form>
		<div class="apg-multisite-table-scroll">
			<?php $table->display(); ?>
		</div>
		<?php
	}

	/**
	 * Buttons of the tab. admin-post.php handler.
	 */
	public static function handle() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'apg-multisite-suite' ), 403 );
		}

		$do     = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$notice = '';

		switch ( $do ) {
			case 'csv':
				self::download_csv( self::request_filters(), 'apg-multisite-suite-activity.csv' );
				break;
			case 'report':
				self::download_report();
				break;
			case 'retry':
				$id  = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
				$row = APG_Multisite_Log::get( $id );
				if ( ! $row || ! APG_Multisite_Log::can_retry( $row ) ) {
					$notice = 'retry_none';
					break;
				}
				$notice = true === APG_Multisite_Log::retry( $id ) ? 'retry_ok' : 'retry_failed';
				break;
			case 'clear':
				APG_Multisite_Log::clear();
				$notice = 'log_cleared';
				break;
			case 'retry_all':
				$left = 0;
				foreach ( APG_Multisite_Log::query( array( 'status' => 'failed' ), 500 ) as $row ) {
					if ( APG_Multisite_Log::can_retry( $row ) && true !== APG_Multisite_Log::retry( (int) $row['id'] ) ) {
						++$left;
					}
				}
				$notice = $left ? 'retry_failed' : 'retry_ok';
				break;
		}

		APG_Multisite_Settings::redirect_with_notice( $notice, 'activity' );
	}

	/**
	 * Notices of the buttons.
	 *
	 * @param array $messages Notice slug => message.
	 * @return array
	 */
	public static function notices( $messages ) {
		$messages['retry_ok']     = __( 'Done: the failed operations have been applied.', 'apg-multisite-suite' );
		$messages['retry_failed'] = __( 'Some operations failed again; their detail says why.', 'apg-multisite-suite' );
		$messages['retry_none']   = __( 'This operation cannot be retried: it is not a failed one, or there is no way to apply it again.', 'apg-multisite-suite' );
		$messages['log_cleared']  = __( 'The log has been deleted.', 'apg-multisite-suite' );
		return $messages;
	}

	/**
	 * Sends rows of the log as a CSV file and exits.
	 *
	 * @param array  $filters  Filters.
	 * @param string $filename File name.
	 */
	public static function download_csv( array $filters, $filename ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming the download.
		fputcsv( $out, array( 'id', 'created_utc', 'module', 'action', 'status', 'blog_id', 'object_id', 'target_blog', 'target_id', 'quantity', 'reference', 'job', 'user_id', 'detail' ), ',', '"', '' );
		for ( $offset = 0; $offset < 50000; $offset += 1000 ) {
			$rows = APG_Multisite_Log::query( $filters, 1000, $offset );
			foreach ( $rows as $row ) {
				$row['detail'] = wp_json_encode( $row['detail'] );
				// A cell that starts like a formula, also after spaces or control characters, is not
				// run by a spreadsheet.
				foreach ( $row as $key => $value ) {
					if ( is_string( $value ) && ! is_numeric( $value ) && preg_match( '/^[\s\x00-\x1f]*[=+\-@]|^[\t\r\n]/', $value ) ) {
						$row[ $key ] = "'" . $value;
					}
				}
				fputcsv( $out, array_values( $row ), ',', '"', '' );
			}
			if ( count( $rows ) < 1000 ) {
				break;
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming the download.
		exit;
	}

	/**
	 * Sends the support report as a JSON file and exits: versions, settings without the license
	 * key, the state of the jobs and of the catch-up, and the latest log rows. Nothing personal:
	 * no user names, emails or content.
	 */
	public static function download_report() {
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="apg-multisite-suite-support.json"' );
		echo wp_json_encode( self::support_report(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/**
	 * Contents of the support report: versions, settings without the license, jobs and recent
	 * activity, without names, e-mails, messages or content.
	 *
	 * @return array
	 */
	private static function support_report() {
		global $wpdb, $wp_version;

		$settings = APG_Multisite::get_options();
		if ( ! empty( $settings['licencia'] ) ) {
			$settings['licencia'] = substr( (string) $settings['licencia'], -4 );
		}

		$stores = array();
		foreach ( APG_Multisite_Network::instance()->get_woocommerce_sites() as $site_id ) {
			switch_to_blog( $site_id );
			$stores[ $site_id ] = array(
				'woocommerce' => (string) get_option( 'woocommerce_version' ),
				'hpos'        => (string) get_option( 'woocommerce_custom_orders_table_enabled' ),
				'stock'       => (string) get_option( 'woocommerce_manage_stock' ),
			);
			restore_current_blog();
		}

		$report = array(
			'generated'       => gmdate( 'c' ),
			'plugin'          => APG_MULTISITE_VERSION,
			'schema'          => (int) get_site_option( APG_Multisite_Upgrades::SCHEMA_OPTION ),
			'wordpress'       => $wp_version,
			'php'             => PHP_VERSION,
			'database'        => $wpdb->db_server_info(),
			'subdomains'      => is_subdomain_install(),
			'sites'           => count( APG_Multisite_Network::instance()->get_site_ids() ),
			'object_cache'    => wp_using_ext_object_cache(),
			'cron_disabled'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'settings'        => $settings,
			'relationships'   => get_site_option( 'apg_multisite_relationships', array() ),
			'languages'       => get_site_option( 'apg_multisite_languages', array() ),
			'stores'          => $stores,
			'network_plugins' => array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ),
			// Only what describes each job: its messages can carry paths or database errors.
			'jobs'            => array_map(
				function ( $job ) {
					return array_intersect_key( (array) $job, array_flip( array( 'type', 'mode', 'status', 'source', 'target', 'created', 'updated', 'step', 'backup' ) ) );
				},
				APG_Multisite_Clone_Jobs::index()
			),
			// Only what describes the operations: no references, messages or paths, which can hold
			// names, subjects or private data.
			'log'             => array_map(
				function ( $row ) {
					return array_intersect_key( $row, array_flip( array( 'id', 'created', 'module', 'action', 'status', 'blog_id', 'object_id', 'target_blog', 'target_id', 'quantity', 'job' ) ) );
				},
				APG_Multisite_Log::query( array(), 500 )
			),
		);

		return $report;
	}
}
