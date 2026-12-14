<?php
/**
 * State of the network for the plugin: the first steps still to take and the checks of what it
 * needs to work. Shown in the General tab and in the Site Health of the main site.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks of the network and steps of the setup.
 */
final class APG_Multisite_Health {

	/**
	 * Registers the test of Site Health, on the main site, where the network administrator looks.
	 */
	public static function register() {
		add_filter( 'site_status_tests', array( __CLASS__, 'site_status_tests' ) );
	}

	/**
	 * Adds the test to Site Health.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function site_status_tests( $tests ) {
		if ( is_main_site() ) {
			$tests['direct']['apg_multisite_network'] = array(
				'label' => __( 'APG Multisite Suite', 'apg-multisite-suite' ),
				'test'  => array( __CLASS__, 'site_status_result' ),
			);
		}
		return $tests;
	}

	/**
	 * Result of the Site Health test: the worst of the checks, with the list of what fails.
	 *
	 * @return array
	 */
	public static function site_status_result() {
		$checks = self::checks();
		$worst  = 'good';
		$items  = '';
		foreach ( $checks as $check ) {
			if ( 'critical' === $check['status'] || ( 'recommended' === $check['status'] && 'good' === $worst ) ) {
				$worst = $check['status'];
			}
			if ( 'good' !== $check['status'] ) {
				$items .= '<li><strong>' . esc_html( $check['label'] ) . '</strong>: ' . esc_html( $check['description'] ) . '</li>';
			}
		}

		return array(
			'label'       => 'good' === $worst ? __( 'APG Multisite Suite has everything it needs', 'apg-multisite-suite' ) : __( 'APG Multisite Suite needs your attention', 'apg-multisite-suite' ),
			'status'      => $worst,
			'badge'       => array(
				'label' => __( 'APG Multisite Suite', 'apg-multisite-suite' ),
				'color' => 'blue',
			),
			'description' => '' !== $items ? '<ul>' . $items . '</ul>' : '<p>' . esc_html__( 'Every check of the network passes.', 'apg-multisite-suite' ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( APG_Multisite_Settings::get_page_url() ) . '">' . esc_html__( 'Open the settings of APG Multisite Suite', 'apg-multisite-suite' ) . '</a></p>',
			'test'        => 'apg_multisite_network',
		);
	}

	/**
	 * Checks of the network.
	 *
	 * @return array[] Each one: label, status (good, recommended or critical) and description.
	 */
	public static function checks() {
		global $wpdb, $wp_version;

		$checks  = array();
		$network = APG_Multisite_Network::instance();
		$add     = function ( $label, $ok, $good, $bad = '', $level = 'recommended' ) use ( &$checks ) {
			$checks[] = array(
				'label'       => $label,
				'status'      => $ok ? 'good' : $level,
				'description' => $ok ? $good : $bad,
			);
		};

		$add(
			__( 'PHP and WordPress', 'apg-multisite-suite' ),
			version_compare( PHP_VERSION, '7.4', '>=' ) && version_compare( $wp_version, '6.6', '>=' ),
			/* translators: 1: PHP version, 2: WordPress version. */
			sprintf( __( 'PHP %1$s and WordPress %2$s.', 'apg-multisite-suite' ), PHP_VERSION, $wp_version ),
			/* translators: 1: PHP version, 2: WordPress version. */
			sprintf( __( 'PHP %1$s and WordPress %2$s: the plugin needs PHP 7.4 and WordPress 6.6 at least.', 'apg-multisite-suite' ), PHP_VERSION, $wp_version ),
			'critical'
		);

		$add(
			__( 'Tables of the plugin', 'apg-multisite-suite' ),
			APG_Multisite_Upgrades::table_exists( APG_Multisite_Translations::table() ) && APG_Multisite_Upgrades::table_exists( APG_Multisite_Log::table() ) && APG_Multisite_Upgrades::SCHEMA === (int) get_site_option( APG_Multisite_Upgrades::SCHEMA_OPTION ),
			__( 'Created and up to date.', 'apg-multisite-suite' ),
			__( 'Missing or out of date: deactivate the plugin in the network and activate it again.', 'apg-multisite-suite' ),
			'critical'
		);

		$lock = $wpdb->base_prefix . 'apg_multisite_prueba';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$add(
			__( 'Database locks', 'apg-multisite-suite' ),
			'1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) && false !== $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ),
			__( 'Available: two requests never run the same job at once.', 'apg-multisite-suite' ),
			__( 'The database does not allow GET_LOCK(): ask your hosting. Without it two requests could run the same job at once.', 'apg-multisite-suite' ),
			'critical'
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		/*
		 * With WP-Cron off the tasks depend on a cron of the server that the plugin cannot see,
		 * so it is judged by its effect: tasks of the main site more than 15 minutes late mean
		 * nobody runs wp-cron.php. A server that runs it every few minutes never gets there.
		 */
		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$late     = 0;
		if ( $cron_off && function_exists( '_get_cron_array' ) ) {
			foreach ( array_keys( (array) _get_cron_array() ) as $timestamp ) {
				$late += ( (int) $timestamp < time() - 15 * MINUTE_IN_SECONDS ) ? 1 : 0;
			}
		}
		$add(
			__( 'Scheduled tasks', 'apg-multisite-suite' ),
			0 === $late,
			$cron_off ? __( 'WP-Cron is off and the server runs wp-cron.php: no task is late.', 'apg-multisite-suite' ) : __( 'WP-Cron runs with the visits. A real cron of the server makes the background jobs faster on sites with few visits.', 'apg-multisite-suite' ),
			__( 'WP-Cron is off and there are tasks more than 15 minutes late: make sure the server runs wp-cron.php every few minutes, or the clones only advance while their window is open.', 'apg-multisite-suite' )
		);

		if ( defined( 'MULTISITE_SHARED_MEDIA_VERSION' ) ) {
			$add( __( 'Multisite Shared Media', 'apg-multisite-suite' ), false, '', __( 'It is still active: deactivate it in the network, or every upload is shared twice.', 'apg-multisite-suite' ), 'critical' );
		}

		if ( APG_Multisite::is_module_enabled( 'media' ) ) {
			$uploads = WP_CONTENT_DIR . '/uploads';
			$add(
				__( 'Shared uploads folder', 'apg-multisite-suite' ),
				wp_is_writable( $uploads ),
				__( 'It can be written.', 'apg-multisite-suite' ),
				__( 'It cannot be written: the uploads of every site fail. Check its permissions.', 'apg-multisite-suite' ),
				'critical'
			);
		}

		// The shared stock and the product tools are Pro: the free version only duplicates products.

		if ( APG_Multisite::is_module_enabled( 'content' ) ) {
			$dups = array();
			foreach ( $network->get_site_ids() as $site_id ) {
				$linked = APG_Multisite_Content_Module::get_language_sites( $site_id );
				if ( count( $linked ) < 2 ) {
					continue;
				}
				$code = APG_Multisite_Languages::get( $site_id )['hreflang'];
				foreach ( $linked as $other ) {
					if ( $other !== $site_id && APG_Multisite_Languages::get( $other )['hreflang'] === $code ) {
						$dups[ $code ] = true;
					}
				}
			}
			$add(
				__( 'Languages of the linked sites', 'apg-multisite-suite' ),
				empty( $dups ),
				__( 'Every linked site has its own hreflang code.', 'apg-multisite-suite' ),
				/* translators: %s: list of language codes. */
				sprintf( __( 'Linked sites share these hreflang codes, and search engines take them for the same page: %s. Give each one its own in Content → Languages (for example es-ES and es-MX).', 'apg-multisite-suite' ), implode( ', ', array_keys( $dups ) ) )
			);
		}

		$failed = APG_Multisite_Log::count_retryable();
		$add(
			__( 'Failed operations', 'apg-multisite-suite' ),
			0 === $failed,
			__( 'None.', 'apg-multisite-suite' ),
			/* translators: %d: number of operations. */
			sprintf( _n( '%d operation failed. See it, and retry it, in the Activity tab.', '%d operations failed. See them, and retry them, in the Activity tab.', $failed, 'apg-multisite-suite' ), $failed )
		);

		// Machine translation, when it is on: every language with a provider, and the queue moving.
		if ( 'yes' === APG_Multisite_MT::settings()['enabled'] ) {
			$without = array();
			foreach ( APG_Multisite_MT_Admin::language_sites() as $site_id ) {
				if ( ! APG_Multisite_MT::for_site( $site_id ) ) {
					$without[] = APG_Multisite_Languages::get( $site_id )['name'];
				}
			}
			$add(
				__( 'Machine translation', 'apg-multisite-suite' ),
				empty( $without ),
				sprintf(
					/* translators: %d: number of translations waiting. */
					_n( 'Every language has a provider; %d translation is waiting in the queue.', 'Every language has a provider; %d translations are waiting in the queue.', APG_Multisite_MT_Queue::count_waiting(), 'apg-multisite-suite' ),
					APG_Multisite_MT_Queue::count_waiting()
				),
				/* translators: %s: list of languages. */
				sprintf( __( 'These languages have no provider that works, so nothing is translated into them: %s. Set one up in Content → Machine translation.', 'apg-multisite-suite' ), implode( ', ', $without ) )
			);
		}


		return $checks;
	}

	/**
	 * First steps, each one done or not, with where to do it.
	 *
	 * @return array[] label, done and url.
	 */
	public static function steps() {
		$options = APG_Multisite::get_options();
		$modules = array_keys( (array) $options['modules'], 'yes', true );
		$maps    = get_site_option( 'apg_multisite_relationships', array() );
		$steps   = array();
		$steps[] = array(
			'label' => __( 'Switch on the modules you need', 'apg-multisite-suite' ),
			'done'  => ! empty( $modules ),
			'url'   => APG_Multisite_Settings::get_page_url(),
		);

		foreach ( $modules as $id ) {
			$module = APG_Multisite::instance()->get_module( $id );
			if ( $module && $module->uses_relationships() ) {
				$steps[] = array(
					/* translators: %s: module name. */
					'label' => sprintf( __( 'Choose which sites are linked in %s', 'apg-multisite-suite' ), $module->get_name() ),
					'done'  => ! empty( $maps[ $id ] ) && array_filter( (array) $maps[ $id ] ),
					'url'   => APG_Multisite_Settings::get_page_url( $id, 'relationships' ),
				);
			}
		}
		if ( in_array( 'content', $modules, true ) ) {
			$steps[] = array(
				'label' => __( 'Review the language of every site', 'apg-multisite-suite' ),
				'done'  => (bool) get_site_option( 'apg_multisite_languages' ),
				'url'   => APG_Multisite_Settings::get_page_url( 'content', 'languages' ),
			);
		}

		return $steps;
	}

	/**
	 * Outputs the first steps while some are missing.
	 */
	public static function render_steps() {
		$steps = self::steps();
		$todo  = array_filter(
			$steps,
			function ( $step ) {
				return ! $step['done'];
			}
		);

		if ( $todo ) {
			?>
			<div class="card apg-multisite-steps">
				<h2><?php esc_html_e( 'First steps', 'apg-multisite-suite' ); ?></h2>
				<ol>
					<?php foreach ( $steps as $step ) : ?>
						<li>
							<span class="dashicons <?php echo esc_attr( $step['done'] ? 'dashicons-yes-alt apg-multisite-good' : 'dashicons-marker' ); ?>" aria-hidden="true"></span>
							<?php if ( $step['done'] ) : ?>
								<?php echo esc_html( $step['label'] ); ?> <span class="screen-reader-text"><?php esc_html_e( '(done)', 'apg-multisite-suite' ); ?></span>
							<?php else : ?>
								<a href="<?php echo esc_url( $step['url'] ); ?>"><?php echo esc_html( $step['label'] ); ?></a>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>
			</div>
			<?php
		}
	}

	/**
	 * Outputs the checks of the network.
	 */
	public static function render_checks() {
		$icons = array(
			'good'        => array( 'dashicons-yes-alt apg-multisite-good', __( 'Right', 'apg-multisite-suite' ) ),
			'recommended' => array( 'dashicons-warning apg-multisite-warn', __( 'Worth looking at', 'apg-multisite-suite' ) ),
			'critical'    => array( 'dashicons-dismiss apg-multisite-bad', __( 'Needs action', 'apg-multisite-suite' ) ),
		);
		?>
		<h2><?php esc_html_e( 'Network check', 'apg-multisite-suite' ); ?></h2>
		<p><?php esc_html_e( 'What the plugin needs to work, checked every time you open this page. It is also in Tools → Site Health of the main site.', 'apg-multisite-suite' ); ?></p>
		<div class="apg-multisite-table-scroll">
			<table class="widefat striped apg-multisite-checks">
				<tbody>
					<?php foreach ( self::checks() as $check ) : ?>
						<tr>
							<td><span class="dashicons <?php echo esc_attr( $icons[ $check['status'] ][0] ); ?>" aria-hidden="true"></span><span class="screen-reader-text"><?php echo esc_html( $icons[ $check['status'] ][1] ); ?></span> <strong><?php echo esc_html( $check['label'] ); ?></strong></td>
							<td><?php echo esc_html( $check['description'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
