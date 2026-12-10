<?php
/**
 * Content module: status of the translations of a site.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tools -> Translations on every site with languages: how much of its content is translated into
 * each language, and what is left (missing, not published, original changed after translating),
 * with the content filtered by language and status and the bulk actions to catch up.
 *
 * The statuses are counted in SQL, against the table of links and the posts of each language, so
 * the screen costs the same with ten posts as with ten thousand. «Original changed» means that
 * the content of this site, the original, changed after the translation was made or marked up to
 * date, as the notice of the Translations box says.
 */
final class APG_Multisite_Translation_Status {

	/**
	 * Slug of the page.
	 */
	const PAGE = 'apg-multisite-translations';

	/**
	 * Statuses of a translation.
	 */
	const STATUSES = array( 'missing', 'draft', 'outdated', 'done' );

	/**
	 * Statuses of the content that is listed.
	 */
	const POST_STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Admin page hook.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Returns the singleton.
	 *
	 * @return APG_Multisite_Translation_Status
	 */
	public static function instance() {
		static $inst = null;
		if ( null === $inst ) {
			$inst = new self();
		}
		return $inst;
	}

	/**
	 * Private constructor: use instance().
	 */
	private function __construct() {
	}

	/**
	 * Registers the hooks.
	 */
	public function boot() {
		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'add_page' ) );
		}
	}

	/**
	 * Labels of the statuses.
	 *
	 * @return array
	 */
	public static function status_labels() {
		return array(
			'missing'  => __( 'Not translated', 'apg-multisite-suite' ),
			'draft'    => __( 'Translation not published', 'apg-multisite-suite' ),
			'outdated' => __( 'Original changed', 'apg-multisite-suite' ),
			'done'     => __( 'Up to date', 'apg-multisite-suite' ),
		);
	}

	/**
	 * Other languages of the current site.
	 *
	 * @return int[]
	 */
	private static function languages() {
		return APG_Multisite_Content_Admin::instance()->get_other_language_sites();
	}

	/**
	 * Adds Tools -> Translations where the site has other languages.
	 */
	public function add_page() {
		if ( ! APG_Multisite::is_module_enabled( 'content' ) || ! self::languages() ) {
			return;
		}

		$this->hook = (string) add_management_page(
			__( 'Translations', 'apg-multisite-suite' ),
			__( 'Translations', 'apg-multisite-suite' ),
			'edit_posts',
			self::PAGE,
			array( $this, 'render' )
		);

		add_action( 'load-' . $this->hook, array( $this, 'load' ) );
	}

	/**
	 * Name of the language of a site for this page: the name of the language, and the name of
	 * the site after it when another linked site has the same language (two "English").
	 *
	 * @param int $site_id Site of the language.
	 * @return string
	 */
	public static function language_label( $site_id ) {
		$name  = APG_Multisite_Languages::get( $site_id )['name'];
		$count = 0;
		foreach ( self::languages() as $other ) {
			if ( APG_Multisite_Languages::get( $other )['name'] === $name ) {
				++$count;
			}
		}
		if ( $count < 2 ) {
			return $name;
		}
		return sprintf(
			/* translators: 1: language name, 2: site name and address. */
			__( '%1$s: %2$s', 'apg-multisite-suite' ),
			$name,
			APG_Multisite_Network::instance()->get_site_label( $site_id )
		);
	}

	/**
	 * Runs the bulk actions before the page is printed, and loads the styles.
	 */
	public function load() {
		APG_Multisite_Help::add_tabs();

		add_action(
			'admin_enqueue_scripts',
			function () {
				apg_multisite_registra_estilos_comunes();
				wp_enqueue_style( APG_Multisite_Content_Admin::HANDLE, APG_MULTISITE_URL . 'assets/css/contenido.css', array( 'apg_multisite_comun' ), apg_multisite_version_de( 'assets/css/contenido.css' ) );
			}
		);

		require_once __DIR__ . '/class-apg-multisite-translation-status-table.php';

		// Bulk actions: Pro.
	}

	/**
	 * URL of the page.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'tools.php?page=' . self::PAGE ) );
	}


	/**
	 * SQL pieces shared by the list and the counts: the posts of the current site of the given
	 * types, with their translation into a language, its post and its status.
	 *
	 * The condition comes with its placeholders and their values apart, so that each query that
	 * adds its own is prepared once, whole.
	 *
	 * @param int      $language Site of the language.
	 * @param string[] $types    Post types.
	 * @param bool     $readable Only what the current user may read: the private posts of other
	 *                           authors are left out where they cannot read them, as in the list of
	 *                           posts of WordPress.
	 * @return array from, where (with placeholders), args (their values), status (a CASE that gives
	 *               the status of each row).
	 */
	public static function sql( $language, array $types, $readable = false ) {
		global $wpdb;

		$table   = APG_Multisite_Translations::table();
		$current = get_current_blog_id();
		$posts   = $wpdb->get_blog_prefix( $current ) . 'posts';
		$target  = $wpdb->get_blog_prefix( (int) $language ) . 'posts';

		$from = "`{$posts}` p
			LEFT JOIN `{$table}` me ON ( me.blog_id = " . (int) $current . " AND me.object_type = 'post' AND me.object_id = p.ID )
			LEFT JOIN `{$table}` x ON ( me.group_id > 0 AND x.group_id = me.group_id AND x.blog_id = " . (int) $language . " )
			LEFT JOIN `{$target}` xp ON ( xp.ID = x.object_id )";

		$types = $types ? $types : array( '' );
		$where = 'p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')'
			. " AND p.post_status IN ('" . implode( "','", self::POST_STATUSES ) . "')";
		$args  = array_values( $types );

		if ( $readable ) {
			$closed = array();
			foreach ( $types as $type ) {
				$object = '' !== $type ? get_post_type_object( $type ) : null;
				if ( ! $object || ! current_user_can( $object->cap->read_private_posts ) ) {
					$closed[] = $type;
				}
			}
			if ( $closed ) {
				$where .= " AND ( p.post_status <> 'private' OR p.post_author = %d OR p.post_type NOT IN (" . implode( ',', array_fill( 0, count( $closed ), '%s' ) ) . ') )';
				$args   = array_merge( $args, array( get_current_user_id() ), $closed );
			}
		}

		$status = "CASE
			WHEN x.id IS NULL OR xp.ID IS NULL THEN 'missing'
			WHEN xp.post_status <> 'publish' THEN 'draft'
			WHEN x.origin_id = me.id AND x.synced IS NOT NULL AND p.post_modified_gmt > x.synced THEN 'outdated'
			ELSE 'done' END";

		return array(
			'from'   => $from,
			'where'  => $where,
			'args'   => $args,
			'status' => $status,
		);
	}

	/**
	 * Counts the content of the current site by the status of its translation into a language.
	 *
	 * @param int      $language Site of the language.
	 * @param string[] $types    Post types.
	 * @param bool     $readable Only what the current user may read, see sql().
	 * @return array Status => count.
	 */
	public static function counts( $language, array $types, $readable = false ) {
		global $wpdb;

		$sql = self::sql( $language, $types, $readable );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tables from the network prefix and the fixed CASE of sql(); every value through the placeholders of sql(), prepared once here.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$sql['status']} AS status, COUNT(*) AS total FROM {$sql['from']} WHERE {$sql['where']} GROUP BY status", $sql['args'] ) );

		$counts = array_fill_keys( self::STATUSES, 0 );
		foreach ( (array) $rows as $row ) {
			$counts[ $row->status ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Prints the page.
	 */
	public function render() {
		$table = new APG_Multisite_Translation_Status_Table();
		$table->prepare_items();

		$types  = APG_Multisite_Content_Module::get_post_types();
		$labels = self::status_labels();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Translations', 'apg-multisite-suite' ); ?></h1>
			<hr class="wp-header-end" />
			<p><?php esc_html_e( 'How much of the content of this site is translated into each language, and what is left. Click a number to see that content.', 'apg-multisite-suite' ); ?></p>

			<table class="widefat striped apg-multisite-status-summary">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Language', 'apg-multisite-suite' ); ?></th>
						<?php foreach ( $labels as $label ) : ?>
							<th scope="col" class="num"><?php echo esc_html( $label ); ?></th>
						<?php endforeach; ?>
						<th scope="col" class="num"><?php esc_html_e( 'Translated', 'apg-multisite-suite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( self::languages() as $language ) :
						$counts = self::counts( $language, $types, true );
						$total  = array_sum( $counts );
						?>
						<tr>
							<th scope="row"><?php echo wp_kses_post( APG_Multisite_Content_Admin::instance()->flag( $language ) ); ?> <?php echo esc_html( self::language_label( $language ) ); ?></th>
							<?php foreach ( array_keys( $labels ) as $status ) : ?>
								<td class="num">
									<?php if ( $counts[ $status ] ) : ?>
										<?php
										$filtered = self::url(
											array(
												'language' => $language,
												'status'   => $status,
											)
										);
										?>
										<a href="<?php echo esc_url( $filtered ); ?>"><?php echo esc_html( number_format_i18n( $counts[ $status ] ) ); ?></a>
									<?php else : ?>
										0
									<?php endif; ?>
								</td>
							<?php endforeach; ?>
							<td class="num"><?php echo esc_html( $total ? number_format_i18n( 100 * $counts['done'] / $total ) . '%' : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
				<?php
				$table->search_box( __( 'Search', 'apg-multisite-suite' ), 'apg-multisite-translations' );
				$table->display();
				?>
			</form>
		</div>
		<?php
	}
}
