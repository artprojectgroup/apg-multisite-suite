<?php
/**
 * Protection of a staging: who gets in, and nothing that leaves it reaches the real world.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooked on every request; each callback first asks whether the current site is a staging made
 * by the module (owns()), so a request that switches between sites of a network gets the right
 * behaviour on each one.
 *
 * - Access: only signed-in users with one of the chosen roles, or someone with a temporary
 *   link. The REST API, the feeds, XML-RPC and AJAX without a session are closed too.
 * - Search engines: noindex in the robots meta, in the X-Robots-Tag header and in robots.txt.
 * - E-mail: blocked, redirected to one address (with the real recipients in the subject) or
 *   sent only to an allow list, through pre_wp_mail and wp_mail (wp_mail() is not replaced).
 * - Outgoing requests: only to the website itself, to WordPress.org (updates are what a
 *   staging is for), to the licenses of APG and to the hosts of the allow list.
 * - Payments only offline, no webhooks, no scheduled tasks of plugins, no Action Scheduler.
 * - A different admin bar, [Test] in the titles and a notice.
 * - Fingerprint: a staging is one only at its own address. Its tables copied somewhere else (a
 *   restore, an export) are not a staging there, and never turn production into one.
 */
class APG_Multisite_Staging_Guard {

	/**
	 * Query argument of a temporary link.
	 */
	const KEY_ARG = 'apg_staging_key';

	/**
	 * Mark of a test environment in its titles. Test environments made before 2.1.0 carry
	 * [Staging], which is still recognised and replaced.
	 */
	const MARK = '[Test]';

	/**
	 * Cookie that keeps a temporary link open.
	 */
	const COOKIE = 'apg_multisite_staging_key';

	/**
	 * Hosts always reachable from a staging, besides its own.
	 */
	const ALLOWED_HOSTS = array( 'api.wordpress.org', 'downloads.wordpress.org', 'wordpress.org', 'translate.wordpress.org', 'artprojectgroup.es', 'artprojectgroup.com', 'www.artprojectgroup.es', 'www.artprojectgroup.com', 'gitlab.com', 'api.github.com', 'github.com', 'objects.githubusercontent.com', 'codeload.github.com' );

	/**
	 * Tasks of WordPress itself, which a staging keeps.
	 */
	const CORE_HOOKS = array( 'publish_future_post', 'wp_version_check', 'wp_update_plugins', 'wp_update_themes', 'wp_maybe_auto_update', 'wp_scheduled_delete', 'wp_scheduled_auto_draft_delete', 'wp_privacy_delete_old_export_files', 'wp_site_health_scheduled_check', 'wp_https_detection', 'wp_update_user_counts', 'wp_delete_temp_updater_backups', 'delete_expired_transients', 'recovery_mode_clean_expired_keys' );

	/**
	 * Whether each site is a staging, by site ID.
	 *
	 * @var array
	 */
	private static $owned = array();

	/**
	 * Settings of the module, read once.
	 *
	 * @var array|null
	 */
	private static $settings = null;

	/**
	 * Hooks everything. Called on every request, with or without a staging.
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'open_link' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'gate_front' ), 0 );
		add_action( 'admin_init', array( __CLASS__, 'gate_admin' ), 0 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'gate_rest' ), PHP_INT_MAX );
		add_filter( 'xmlrpc_enabled', array( __CLASS__, 'xmlrpc' ), PHP_INT_MAX );

		add_filter( 'wp_robots', array( __CLASS__, 'robots' ), PHP_INT_MAX );
		add_filter( 'wp_headers', array( __CLASS__, 'headers' ), PHP_INT_MAX );
		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), PHP_INT_MAX );
		add_filter( 'pre_option_blog_public', array( __CLASS__, 'blog_public' ), PHP_INT_MAX );

		add_filter( 'wp_mail', array( __CLASS__, 'mail' ), PHP_INT_MAX );
		add_filter( 'pre_wp_mail', array( __CLASS__, 'pre_mail' ), PHP_INT_MAX - 1, 2 );
		add_filter( 'pre_http_request', array( __CLASS__, 'http' ), PHP_INT_MAX, 3 );

		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'gateways' ), PHP_INT_MAX );
		add_filter( 'woocommerce_webhook_should_deliver', array( __CLASS__, 'webhook' ), PHP_INT_MAX );
		add_filter( 'pre_schedule_event', array( __CLASS__, 'event' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_reschedule_event', array( __CLASS__, 'event' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_get_ready_cron_jobs', array( __CLASS__, 'cron_jobs' ), PHP_INT_MAX );
		add_filter( 'action_scheduler_queue_runner_concurrent_batches', array( __CLASS__, 'queue' ), PHP_INT_MAX );

		add_filter( 'admin_title', array( __CLASS__, 'admin_title' ), PHP_INT_MAX );
		add_filter( 'document_title_parts', array( __CLASS__, 'title_parts' ), PHP_INT_MAX );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'bar_style' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'bar_style' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );

		// The copies of APG Backup Suite leave out the stagings and the temporary tables.
		add_filter( 'apg_backup_tablas', array( __CLASS__, 'backup_tables' ) );
		add_filter( 'apg_backup_exclusiones', array( __CLASS__, 'backup_paths' ) );
	}

	/**
	 * Whether the current site (or the one given) is a staging of the module, at its own address.
	 *
	 * @param int $blog_id Site; the current one by default.
	 * @return bool
	 */
	public static function owns( $blog_id = 0 ) {
		$blog_id = $blog_id ? (int) $blog_id : get_current_blog_id();
		if ( isset( self::$owned[ $blog_id ] ) ) {
			return self::$owned[ $blog_id ];
		}

		$owned = false;
		if ( is_multisite() && in_array( $blog_id, array_map( 'intval', (array) get_site_option( APG_Multisite_Site_Cloner_Module::STAGING_SITES, array() ) ), true ) && APG_Multisite_Upgrades::table_exists( APG_Multisite_Staging_Store::table() ) ) {
			// Every staging of a network is a test copy of the cloner too: that list, already in
			// memory, spares the query on the other sites.
			$owned = null !== APG_Multisite_Staging_Store::for_staging_site( $blog_id );
		}
		// The fingerprint: the address the staging was made for. Tables copied to another address
		// do not make that address a staging.
		// A single website: the loader, from wp-config.php, is the fingerprint.
		if ( $owned && is_multisite() ) {
			$home  = untrailingslashit( preg_replace( '#^https?:#', '', (string) ( is_multisite() ? get_blog_option( $blog_id, 'apg_multisite_staging_home', '' ) : get_option( 'apg_multisite_staging_home', '' ) ) ) );
			$owned = '' !== $home && untrailingslashit( preg_replace( '#^https?:#', '', (string) get_home_url( $blog_id ) ) ) === $home;
		}

		self::$owned[ $blog_id ] = $owned;

		return $owned;
	}

	/**
	 * Forgets what owns() found, after a staging is made or removed in this request.
	 */
	public static function reset() {
		self::$owned    = array();
		self::$settings = null;
	}

	/**
	 * Settings of the module. A staging of a single website reads them from production: its own
	 * copy is the one of the day it was made.
	 *
	 * @return array
	 */
	public static function settings() {
		if ( null !== self::$settings ) {
			return self::$settings;
		}
		$module   = APG_Multisite::instance()->get_module( 'staging' );
		$defaults = $module ? $module->get_defaults() : array();
		$options  = $module ? $module->get_options() : array();

		self::$settings = wp_parse_args( (array) $options, $defaults );

		return self::$settings;
	}

	/**
	 * Whether a scheduled task is one of WordPress itself.
	 *
	 * @param string $hook Hook of the task.
	 * @return bool
	 */
	public static function is_core_hook( $hook ) {
		return in_array( (string) $hook, self::CORE_HOOKS, true );
	}

	/**
	 * The staging of the current site.
	 *
	 * @return object|null
	 */
	public static function current() {
		if ( ! self::owns() ) {
			return null;
		}
		if ( ! is_multisite() ) {
			return APG_Multisite_Staging_Store::get( (int) APG_MULTISITE_STAGING );
		}
		return APG_Multisite_Staging_Store::for_staging_site();
	}

	/**
	 * Whether the visitor may see the staging: a user with one of the chosen roles, or an open
	 * temporary link.
	 *
	 * @return bool
	 */
	public static function allowed() {
		if ( is_user_logged_in() ) {
			if ( is_super_admin() ) {
				return true;
			}
			$user  = wp_get_current_user();
			$roles = (array) self::settings()['roles'];
			if ( array_intersect( (array) $user->roles, $roles ) ) {
				return true;
			}
		}

		$key = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';

		return '' !== $key && self::valid_key( $key );
	}

	/**
	 * Whether a temporary link is open: known and not expired.
	 *
	 * @param string $key Key of the link.
	 * @return bool
	 */
	public static function valid_key( $key ) {
		$staging = self::current();
		if ( ! $staging || empty( $staging->data['links'] ) ) {
			return false;
		}
		foreach ( (array) $staging->data['links'] as $link ) {
			if ( isset( $link['hash'], $link['expires'] ) && hash_equals( (string) $link['hash'], wp_hash( $key, 'nonce' ) ) && (int) $link['expires'] > time() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Creates a temporary link to a staging.
	 *
	 * @param int $staging_id Staging.
	 * @param int $days       Days it stays open.
	 * @return string URL, or '' when the staging does not exist.
	 */
	public static function create_link( $staging_id, $days = 7 ) {
		$staging = APG_Multisite_Staging_Store::get( $staging_id );
		if ( ! $staging || '' === (string) $staging->address ) {
			return '';
		}
		$key   = strtolower( wp_generate_password( 32, false ) );
		$links = array_values(
			array_filter(
				isset( $staging->data['links'] ) ? (array) $staging->data['links'] : array(),
				static function ( $link ) {
					return isset( $link['expires'] ) && (int) $link['expires'] > time();
				}
			)
		);

		$links[] = array(
			'hash'    => wp_hash( $key, 'nonce' ),
			'expires' => time() + max( 1, (int) $days ) * DAY_IN_SECONDS,
			'user'    => get_current_user_id(),
		);
		APG_Multisite_Staging_Store::update( $staging_id, array( 'data' => array( 'links' => $links ) ) );

		return add_query_arg( self::KEY_ARG, $key, trailingslashit( $staging->address ) );
	}

	/**
	 * Opens a temporary link: keeps its key in a cookie and goes to the same address without it.
	 */
	public static function open_link() {
		if ( ! self::owns() || ! isset( $_GET[ self::KEY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The key is the credential.
			return;
		}
		$key = sanitize_key( wp_unslash( $_GET[ self::KEY_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
		if ( self::valid_key( $key ) ) {
			setcookie( self::COOKIE, $key, time() + DAY_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', (string) COOKIE_DOMAIN, is_ssl(), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.cookies_setcookie -- The cookie of a temporary link.
			$_COOKIE[ self::COOKIE ] = $key;
		}
		wp_safe_redirect( remove_query_arg( self::KEY_ARG ) );
		exit;
	}

	/**
	 * Requests that never need a session: the steps of APG Backup Suite and WP-Cron.
	 *
	 * @return bool
	 */
	private static function is_service_request() {
		if ( wp_doing_cron() ) {
			return true;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compared.
		return wp_doing_ajax() && 'apg_backup_paso' === $action;
	}

	/**
	 * Closes the front end, the feeds included, to who may not see the staging: the sign-in
	 * form for visitors, a refusal for users without the role.
	 */
	public static function gate_front() {
		// robots.txt stays open: it tells the search engines to keep out (see robots_txt()).
		if ( ! self::owns() || self::allowed() || self::is_service_request() || is_robots() ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}
		self::refuse();
	}

	/**
	 * Closes the administration and AJAX to who may not see the staging.
	 */
	public static function gate_admin() {
		if ( ! self::owns() || self::allowed() || self::is_service_request() ) {
			return;
		}
		if ( wp_doing_ajax() ) {
			wp_send_json_error( array( 'message' => __( 'This is a test environment: only its testers can use it.', 'apg-multisite-suite' ) ), 403 );
		}
		self::refuse();
	}

	/**
	 * The REST API of a staging, only for who may see it (and for the trigger of APG Backup Suite).
	 *
	 * @param WP_Error|null|true $result Result of the authentication.
	 * @return WP_Error|null|true
	 */
	public static function gate_rest( $result ) {
		if ( ! self::owns() || self::allowed() ) {
			return $result;
		}
		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
		if ( 0 === strpos( ltrim( $route, '/' ), 'apg-backup/v1/trigger' ) ) {
			return $result;
		}

		return new WP_Error( 'apg_multisite_staging', __( 'This is a test environment: only its testers can use it.', 'apg-multisite-suite' ), array( 'status' => 401 ) );
	}

	/**
	 * XML-RPC is off on a staging.
	 *
	 * @param bool $enabled Whether it is on.
	 * @return bool
	 */
	public static function xmlrpc( $enabled ) {
		return self::owns() ? false : $enabled;
	}

	/**
	 * Refuses the request with a page that says why.
	 */
	private static function refuse() {
		status_header( 403 );
		nocache_headers();
		wp_die(
			esc_html__( 'This website is a test environment: only the users with the roles chosen for it, or someone with a temporary link, can see it.', 'apg-multisite-suite' ) . ' <a href="' . esc_url( wp_logout_url( home_url( '/' ) ) ) . '">' . esc_html__( 'Log out', 'apg-multisite-suite' ) . '</a>',
			esc_html__( 'Test environment', 'apg-multisite-suite' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * Robots meta of a staging.
	 *
	 * @param array $robots Directives.
	 * @return array
	 */
	public static function robots( $robots ) {
		if ( self::owns() ) {
			unset( $robots['index'], $robots['follow'], $robots['max-image-preview'] );
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	/**
	 * X-Robots-Tag header of a staging.
	 *
	 * @param array $headers Headers.
	 * @return array
	 */
	public static function headers( $headers ) {
		if ( self::owns() ) {
			$headers['X-Robots-Tag'] = 'noindex, nofollow';
		}
		return $headers;
	}

	/**
	 * Contents of robots.txt on a staging.
	 *
	 * @param string $output Contents.
	 * @return string
	 */
	public static function robots_txt( $output ) {
		return self::owns() ? "User-agent: *\nDisallow: /\n" : $output;
	}

	/**
	 * A staging is never visible to search engines, whatever its setting says.
	 *
	 * @param mixed $value Short-circuit value.
	 * @return mixed
	 */
	public static function blog_public( $value ) {
		return self::owns() ? '0' : $value;
	}

	/**
	 * Recipients of an e-mail of a staging: redirected to one address, or only those of the
	 * allow list. Runs before pre_wp_mail, which stops what is left without recipients.
	 *
	 * @param array $atts to, subject, message, headers, attachments.
	 * @return array
	 */
	public static function mail( $atts ) {
		if ( ! self::owns() || ! is_array( $atts ) ) {
			return $atts;
		}
		$settings   = self::settings();
		$recipients = isset( $atts['to'] ) ? ( is_array( $atts['to'] ) ? $atts['to'] : explode( ',', (string) $atts['to'] ) ) : array();
		$recipients = array_values( array_filter( array_map( 'trim', array_map( 'strval', $recipients ) ) ) );

		if ( 'redirect' === $settings['mail'] && is_email( $settings['mail_to'] ) ) {
			$atts['subject'] = sprintf( '[Staging → %1$s] %2$s', implode( ', ', $recipients ), isset( $atts['subject'] ) ? (string) $atts['subject'] : '' );
			$atts['to']      = array( $settings['mail_to'] );
			$atts['headers'] = self::without_copies( isset( $atts['headers'] ) ? $atts['headers'] : array() );
		} elseif ( 'allow' === $settings['mail'] ) {
			$allowed         = array_filter( array_map( 'trim', explode( "\n", strtolower( (string) $settings['mail_allow'] ) ) ) );
			$atts['to']      = array_values(
				array_filter(
					$recipients,
					static function ( $address ) use ( $allowed ) {
						$email = strtolower( preg_replace( '/^.*<([^>]+)>.*$/', '$1', $address ) );
						foreach ( $allowed as $rule ) {
							if ( $email === $rule || ( '@' === $rule[0] && substr( $email, -strlen( $rule ) ) === $rule ) ) {
								return true;
							}
						}
						return false;
					}
				)
			);
			$atts['headers'] = self::without_copies( isset( $atts['headers'] ) ? $atts['headers'] : array() );
		}

		return $atts;
	}

	/**
	 * Headers of an e-mail without its copies (Cc, Bcc): they would reach the real recipients.
	 *
	 * @param string|array $headers Headers.
	 * @return array
	 */
	private static function without_copies( $headers ) {
		$headers = is_array( $headers ) ? $headers : explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
		return array_values(
			array_filter(
				$headers,
				static function ( $header ) {
					return ! preg_match( '/^\s*b?cc\s*:/i', (string) $header );
				}
			)
		);
	}

	/**
	 * Stops the e-mails of a staging that may not leave: all of them when blocked, and those
	 * left without recipients by the allow list.
	 *
	 * @param null|bool $short Short-circuit value.
	 * @param array     $atts  The e-mail.
	 * @return null|bool
	 */
	public static function pre_mail( $short, $atts ) {
		if ( ! self::owns() ) {
			return $short;
		}
		$mode = self::settings()['mail'];
		if ( 'block' === $mode || ( 'redirect' === $mode && ! is_email( self::settings()['mail_to'] ) ) || empty( $atts['to'] ) ) {
			// Only that an e-mail was stopped: its subject or recipients can be personal data.
			APG_Multisite_Log::add( 'staging', 'mail_blocked' );
			return false;
		}

		return $short;
	}

	/**
	 * Outgoing requests of a staging: only to the website, WordPress.org, the licenses of APG
	 * and the hosts of the allow list. The first refusal to each host in an hour is logged.
	 *
	 * @param false|array|WP_Error $response Short-circuit value.
	 * @param array                $args     Arguments.
	 * @param string               $url      Address.
	 * @return false|array|WP_Error
	 */
	public static function http( $response, $args, $url ) {
		unset( $args );
		if ( false !== $response || ! self::owns() ) {
			return $response;
		}
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( '' === $host || self::host_allowed( $host ) ) {
			return $response;
		}

		$flag = 'apg_multisite_staging_http_' . md5( $host );
		if ( ! get_transient( $flag ) ) {
			set_transient( $flag, 1, HOUR_IN_SECONDS );
			APG_Multisite_Log::add( 'staging', 'http_blocked', array( 'reference' => $host ) );
		}

		return new WP_Error( 'apg_multisite_staging_http', sprintf( /* translators: %s: host. */ __( 'This is a test environment: requests to %s are blocked. Add the host to the allow list of the test environment if it must be reached.', 'apg-multisite-suite' ), $host ) );
	}

	/**
	 * Whether a host may be reached from a staging.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function host_allowed( $host ) {
		$own = array( 'localhost', '127.0.0.1', '::1' );
		foreach ( array( home_url(), site_url(), network_home_url() ) as $url ) {
			$own[] = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		}
		$staging = self::current();
		if ( $staging && ! empty( $staging->data['production_home'] ) ) {
			$own[] = strtolower( (string) wp_parse_url( $staging->data['production_home'], PHP_URL_HOST ) );
		}
		$rules = array_merge( $own, self::ALLOWED_HOSTS, array_filter( array_map( 'trim', explode( "\n", strtolower( (string) self::settings()['http_allow'] ) ) ) ) );

		/**
		 * Hosts a staging may reach. A rule that starts with a dot (.example.com) takes in every
		 * subdomain.
		 *
		 * @param string[] $rules Hosts.
		 */
		foreach ( (array) apply_filters( 'apg_multisite_staging_allowed_hosts', $rules ) as $rule ) {
			$rule = (string) $rule;
			if ( '' === $rule ) {
				continue;
			}
			if ( $host === $rule || ( '.' === $rule[0] && ( substr( $host, -strlen( $rule ) ) === $rule || substr( $rule, 1 ) === $host ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Payment methods of a staging: only those that take no money online.
	 *
	 * @param array $gateways Gateways.
	 * @return array
	 */
	public static function gateways( $gateways ) {
		return self::owns() ? array_intersect_key( (array) $gateways, array_flip( array( 'bacs', 'cheque', 'cod' ) ) ) : $gateways;
	}

	/**
	 * No webhook deliveries from a staging.
	 *
	 * @param bool $deliver Whether to deliver.
	 * @return bool
	 */
	public static function webhook( $deliver ) {
		return self::owns() ? false : $deliver;
	}

	/**
	 * Plugins do not schedule tasks on a staging.
	 *
	 * @param null|bool|WP_Error $result Short-circuit value.
	 * @param object             $event  Event.
	 * @return null|bool|WP_Error
	 */
	public static function event( $result, $event ) {
		if ( ! self::owns() || ( isset( $event->hook ) && self::is_core_hook( $event->hook ) ) ) {
			return $result;
		}
		return false;
	}

	/**
	 * Tasks that run on a staging: only those of WordPress.
	 *
	 * @param null|array $jobs Short-circuit value.
	 * @return null|array
	 */
	public static function cron_jobs( $jobs ) {
		if ( ! self::owns() ) {
			return $jobs;
		}
		$ready = array();
		foreach ( null !== $jobs ? (array) $jobs : (array) _get_cron_array() as $time => $hooks ) {
			if ( $time > microtime( true ) ) {
				break;
			}
			foreach ( (array) $hooks as $hook => $events ) {
				if ( self::is_core_hook( $hook ) ) {
					$ready[ $time ][ $hook ] = $events;
				}
			}
		}
		return $ready;
	}

	/**
	 * The Action Scheduler does not run on a staging.
	 *
	 * @param int $batches Concurrent batches.
	 * @return int
	 */
	public static function queue( $batches ) {
		return self::owns() ? 0 : $batches;
	}

	/**
	 * [Test] in the title of the administration.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function admin_title( $title ) {
		return self::owns() ? self::mark_title( $title ) : $title;
	}

	/**
	 * A title with the mark of a staging, once: the name of the copy already carries it.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	private static function mark_title( $title ) {
		return self::mark() . ' ' . self::unmark_title( $title );
	}

	/**
	 * The mark of a test environment, translated. MARK is the English one, the source string.
	 *
	 * @param string $locale Locale to translate it to; empty for the current one.
	 * @return string
	 */
	public static function mark( $locale = '' ) {
		$switched = '' !== $locale && determine_locale() !== $locale && switch_to_locale( $locale );
		/* translators: Mark at the start of the name of a test environment, as in "[Test] Shop". Keep the brackets. */
		$mark = __( '[Test]', 'apg-multisite-suite' );
		if ( $switched ) {
			restore_previous_locale();
		}
		return '' !== trim( $mark ) ? $mark : self::MARK;
	}

	/**
	 * The mark in the language of a site.
	 *
	 * @param int $blog_id Site.
	 * @return string
	 */
	public static function mark_for_site( $blog_id ) {
		$locale = (string) get_blog_option( (int) $blog_id, 'WPLANG' );
		return self::mark( '' !== $locale ? $locale : 'en_US' );
	}

	/**
	 * Every mark a title can start with: English, the one before 2.1.0 and the translated ones in use.
	 *
	 * @return string[]
	 */
	private static function marks() {
		$marks = array( self::MARK, '[Staging]', self::mark() );
		if ( is_multisite() ) {
			$marks[] = self::mark_for_site( get_current_blog_id() );
		}
		return array_unique( $marks );
	}

	/**
	 * A title without the mark of a test environment, the current one or the one before 2.1.0.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function unmark_title( $title ) {
		$pattern = implode( '|', array_map( static function ( $mark ) { return preg_quote( $mark, '/' ); }, self::marks() ) );
		return (string) preg_replace( '/^(?:' . $pattern . ')\s*/u', '', (string) $title );
	}

	/**
	 * [Test] in the title of the pages.
	 *
	 * @param array $parts Parts of the title.
	 * @return array
	 */
	public static function title_parts( $parts ) {
		if ( self::owns() && isset( $parts['title'] ) && $parts['title'] === self::unmark_title( $parts['title'] ) ) {
			$parts['title'] = self::mark_title( $parts['title'] );
		}
		return $parts;
	}

	/**
	 * A node in the admin bar that says it is a staging, with a link to production.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		$staging = self::current();
		if ( ! $staging ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'apg-multisite-staging',
				'title' => esc_html__( 'Test environment', 'apg-multisite-suite' ),
				'href'  => ! empty( $staging->data['production_admin'] ) ? esc_url( $staging->data['production_admin'] ) : false,
				'meta'  => array( 'title' => __( 'This is a test environment. Go to the Test environment screen of production.', 'apg-multisite-suite' ) ),
			)
		);
	}

	/**
	 * Another color for the admin bar of a staging.
	 */
	public static function bar_style() {
		if ( self::owns() && is_admin_bar_showing() ) {
			wp_add_inline_style( 'admin-bar', '#wpadminbar{background:#8a4b00}#wpadminbar #wp-admin-bar-apg-multisite-staging>.ab-item{background:#d63638;color:#fff;font-weight:600}' );
		}
	}

	/**
	 * Notice on every screen of the administration of a staging.
	 */
	public static function notice() {
		$staging = self::current();
		if ( ! $staging ) {
			return;
		}
		$mode = self::settings()['mail'];
		$mail = 'redirect' === $mode ? __( 'emails go to the address chosen', 'apg-multisite-suite' ) : ( 'allow' === $mode ? __( 'emails only go to the allow list', 'apg-multisite-suite' ) : __( 'it sends no emails', 'apg-multisite-suite' ) );
		echo '<div class="notice notice-warning apg-multisite-staging-notice"><p><strong>' . esc_html__( 'Test environment.', 'apg-multisite-suite' ) . '</strong> ';
		/* translators: %s: what happens to the e-mails. */
		$text = __( 'This is a test environment, a copy of production: %s, it takes no online payments, delivers no webhooks, runs no scheduled tasks of plugins and is hidden from search engines. Changes stay here: make them in production when they are ready.', 'apg-multisite-suite' );
		echo esc_html( sprintf( $text, $mail ) );
		echo '</p></div>';
	}

	/**
	 * Tables left out of the copies of APG Backup Suite: those of the stagings, the temporary
	 * ones of jobs and the journal.
	 *
	 * @param array $tables Tables.
	 * @return array
	 */
	public static function backup_tables( $tables ) {
		global $wpdb;

		$prefixes = array( $wpdb->base_prefix . 'apgtmp_', $wpdb->base_prefix . 'apgold_', $wpdb->base_prefix . 'apgbak_', $wpdb->base_prefix . 'apgmsanon', $wpdb->base_prefix . 'apg_multisite_staging_journal' );
		if ( is_multisite() && APG_Multisite_Upgrades::table_exists( APG_Multisite_Staging_Store::table() ) ) {
			foreach ( APG_Multisite_Staging_Store::query() as $staging ) {
				if ( $staging->staging_blog > 1 ) {
					$prefixes[] = $wpdb->get_blog_prefix( $staging->staging_blog );
				}
			}
		}

		return array_values(
			array_filter(
				(array) $tables,
				static function ( $table ) use ( $prefixes ) {
					foreach ( $prefixes as $prefix ) {
						if ( 0 === strpos( (string) $table, $prefix ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * Folders left out of the copies of files of APG Backup Suite: the plugins and themes of a
	 * staging of a single website.
	 *
	 * @param array $paths Patterns.
	 * @return array
	 */
	public static function backup_paths( $paths ) {
		$paths = (array) $paths;
		return $paths;
	}
}
