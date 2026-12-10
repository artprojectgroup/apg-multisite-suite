<?php
/**
 * Content module: list of Tools -> Translations.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The content of the current site with the status of its translation into each language,
 * filtered by type, language and status.
 */
final class APG_Multisite_Translation_Status_Table extends WP_List_Table {

	/**
	 * Post statuses of the translations shown on the page: language => translation ID => status.
	 *
	 * @var array
	 */
	private $translation_statuses = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'apg-multisite-translation',
				'plural'   => 'apg-multisite-translations',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Request argument of the filters.
	 *
	 * @param string $key Argument.
	 * @return string
	 */
	private static function arg( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Filters of a list: they only choose what is shown.
		return isset( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : '';
	}

	/**
	 * Chosen language, 0 for none.
	 *
	 * @return int
	 */
	private static function language() {
		$language = absint( self::arg( 'language' ) );
		return in_array( $language, APG_Multisite_Content_Admin::instance()->get_other_language_sites(), true ) ? $language : 0;
	}

	/**
	 * Chosen status, '' for any.
	 *
	 * @return string
	 */
	private static function status() {
		$status = sanitize_key( self::arg( 'status' ) );
		return self::language() && in_array( $status, APG_Multisite_Translation_Status::STATUSES, true ) ? $status : '';
	}

	/**
	 * Chosen post types: one, or every type of the module.
	 *
	 * @return string[]
	 */
	private static function types() {
		$types = APG_Multisite_Content_Module::get_post_types();
		$type  = sanitize_key( self::arg( 'post_type' ) );
		return in_array( $type, $types, true ) ? array( $type ) : $types;
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		$columns = array();
		// The checkboxes are for the bulk actions, which are Pro.
		$columns['title'] = __( 'Title', 'apg-multisite-suite' );
		$columns['type']  = __( 'Type', 'apg-multisite-suite' );

		foreach ( APG_Multisite_Content_Admin::instance()->get_other_language_sites() as $language ) {
			// The flag says the language (its alt text); when two sites share it, the name of
			// the site tells the columns apart.
			$label = APG_Multisite_Translation_Status::language_label( $language );
			$name  = APG_Multisite_Languages::get( $language )['name'];

			$columns[ 'language_' . $language ] = APG_Multisite_Content_Admin::instance()->flag( $language ) . ( $label !== $name ? ' <span class="apg-multisite-column-site">' . esc_html( get_blog_details( $language )->blogname ) . '</span><span class="screen-reader-text">' . esc_html( $label ) . '</span>' : '' );
		}

		$columns['modified'] = __( 'Last modified', 'apg-multisite-suite' );

		return $columns;
	}


	/**
	 * Loads the page of content.
	 */
	public function prepare_items() {
		global $wpdb;

		$per_page = $this->get_items_per_page( 'apg_multisite_translations_per_page', 20 );
		$page     = $this->get_pagenum();
		$language = self::language();
		$status   = self::status();
		$search   = self::arg( 's' );

		// Only what the user may read: a contributor does not see the private posts of others.
		$sql   = APG_Multisite_Translation_Status::sql( $language ? $language : get_current_blog_id(), self::types(), true );
		$where = $sql['where'];
		$args  = $sql['args'];
		if ( '' !== $status ) {
			$where .= " AND {$sql['status']} = %s";
			$args[] = $status;
		}
		if ( '' !== $search ) {
			$where .= ' AND p.post_title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		// Each query prepared once, whole: placeholders of sql() and of the filters above.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tables from the network prefix and the fixed CASE of sql(); every value through a placeholder.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sql['from']} WHERE {$where}", $args ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- As above.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$sql['from']} WHERE {$where} ORDER BY p.post_modified_gmt DESC, p.ID DESC LIMIT %d OFFSET %d", array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) ) ) );

		$ids = array_map( 'intval', (array) $ids );
		if ( $ids ) {
			_prime_post_caches( $ids, false, false );
			APG_Multisite_Translations::prime( get_current_blog_id(), 'post', $ids );
		}
		$this->items = array_filter( array_map( 'get_post', $ids ) );
		$this->load_translation_statuses( $ids );

		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Loads the status of the translations of the page, one query per language.
	 *
	 * @param int[] $ids Posts of the page.
	 */
	private function load_translation_statuses( array $ids ) {
		global $wpdb;

		foreach ( APG_Multisite_Content_Admin::instance()->get_other_language_sites() as $language ) {
			$translations = array();
			foreach ( $ids as $id ) {
				$translation = APG_Multisite_Translations::get_translation( get_current_blog_id(), 'post', $id, $language );
				if ( $translation ) {
					$translations[] = (int) $translation;
				}
			}

			$this->translation_statuses[ $language ] = array();
			if ( ! $translations ) {
				continue;
			}

			$posts = $wpdb->get_blog_prefix( $language ) . 'posts';
			$in    = implode( ',', array_fill( 0, count( $translations ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from the network prefix; one placeholder per ID.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_status FROM `{$posts}` WHERE ID IN ({$in})", $translations ) );
			foreach ( (array) $rows as $row ) {
				$this->translation_statuses[ $language ][ (int) $row->ID ] = (string) $row->post_status;
			}
		}
	}

	/**
	 * Filters above the list.
	 *
	 * @param string $which top|bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		$type     = sanitize_key( self::arg( 'post_type' ) );
		$language = self::language();
		$status   = self::status();
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="apg-multisite-filter-type"><?php esc_html_e( 'Type', 'apg-multisite-suite' ); ?></label>
			<select name="post_type" id="apg-multisite-filter-type">
				<option value=""><?php esc_html_e( 'All types', 'apg-multisite-suite' ); ?></option>
				<?php foreach ( APG_Multisite_Content_Module::get_post_types() as $post_type ) : ?>
					<?php $object = get_post_type_object( $post_type ); ?>
					<option value="<?php echo esc_attr( $post_type ); ?>" <?php selected( $type, $post_type ); ?>><?php echo esc_html( $object ? $object->labels->name : $post_type ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="apg-multisite-filter-language"><?php esc_html_e( 'Language', 'apg-multisite-suite' ); ?></label>
			<select name="language" id="apg-multisite-filter-language">
				<option value=""><?php esc_html_e( 'Choose a language', 'apg-multisite-suite' ); ?></option>
				<?php foreach ( APG_Multisite_Content_Admin::instance()->get_other_language_sites() as $site_id ) : ?>
					<option value="<?php echo esc_attr( (string) $site_id ); ?>" <?php selected( $language, $site_id ); ?>><?php echo esc_html( APG_Multisite_Translation_Status::language_label( $site_id ) ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="apg-multisite-filter-status"><?php esc_html_e( 'Status of the translation', 'apg-multisite-suite' ); ?></label>
			<select name="status" id="apg-multisite-filter-status">
				<option value=""><?php esc_html_e( 'All statuses', 'apg-multisite-suite' ); ?></option>
				<?php foreach ( APG_Multisite_Translation_Status::status_labels() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>

			<?php submit_button( __( 'Filter', 'apg-multisite-suite' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}

	/**
	 * Message when there is no content.
	 */
	public function no_items() {
		esc_html_e( 'There is no content with this status.', 'apg-multisite-suite' );
	}


	/**
	 * Title column, with its status when it is not published.
	 *
	 * @param WP_Post $item Post.
	 * @return string
	 */
	protected function column_title( $item ) {
		$title  = '' !== $item->post_title ? $item->post_title : __( '(no title)', 'apg-multisite-suite' );
		$status = 'publish' !== $item->post_status ? ' — <span class="post-state">' . esc_html( (string) get_post_status_object( $item->post_status )->label ) . '</span>' : '';
		$link   = current_user_can( 'edit_post', $item->ID ) ? get_edit_post_link( $item->ID ) : '';

		return '<strong>' . ( $link ? '<a class="row-title" href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . $status . '</strong>';
	}

	/**
	 * Type column.
	 *
	 * @param WP_Post $item Post.
	 * @return string
	 */
	protected function column_type( $item ) {
		$object = get_post_type_object( $item->post_type );
		return esc_html( $object ? $object->labels->singular_name : $item->post_type );
	}

	/**
	 * Last modified column.
	 *
	 * @param WP_Post $item Post.
	 * @return string
	 */
	protected function column_modified( $item ) {
		return esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $item->post_modified ) );
	}

	/**
	 * Language columns: the status of the translation, linked to it.
	 *
	 * @param WP_Post $item        Post.
	 * @param string  $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		if ( 0 !== strpos( $column_name, 'language_' ) ) {
			return '';
		}

		$language    = (int) substr( $column_name, 9 );
		$admin       = APG_Multisite_Content_Admin::instance();
		$labels      = APG_Multisite_Translation_Status::status_labels();
		$translation = (int) APG_Multisite_Translations::get_translation( get_current_blog_id(), 'post', $item->ID, $language );
		$post_status = $translation && isset( $this->translation_statuses[ $language ][ $translation ] ) ? $this->translation_statuses[ $language ][ $translation ] : '';

		if ( ! $translation || '' === $post_status ) {
			$status = 'missing';
		} elseif ( 'publish' !== $post_status ) {
			$status = 'draft';
		} else {
			// As in the counts: outdated only against this site, the original of the list.
			$origin = APG_Multisite_Translations::outdated( $language, $translation );
			$status = $origin && get_current_blog_id() === (int) $origin['blog'] ? 'outdated' : 'done';
		}

		$icons = array(
			'missing'  => 'dashicons-minus',
			'draft'    => 'dashicons-edit-page',
			'outdated' => 'dashicons-update apg-multisite-outdated-icon',
			'done'     => 'dashicons-yes',
		);
		$icon  = sprintf( '<span class="dashicons %1$s" aria-hidden="true"></span><span class="screen-reader-text">%2$s</span>', esc_attr( $icons[ $status ] ), esc_html( $labels[ $status ] ) );

		if ( 'missing' === $status ) {
			return '<span title="' . esc_attr( $labels[ $status ] ) . '">' . $icon . '</span>';
		}

		return sprintf( '<a href="%1$s" title="%2$s">%3$s</a>', esc_url( $admin->edit_url( $language, $translation ) ), esc_attr( $labels[ $status ] ), $icon );
	}
}
