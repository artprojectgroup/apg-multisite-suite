<?php
/**
 * Simple list of the tool screens: backups, packages, clone jobs, orphan tables, undo points of
 * the settings copy and translated strings.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * A WP_List_Table fed with ready rows, so that every list of the plugin looks like the lists of
 * WordPress without a class for each one.
 *
 * Each row is an array of column => HTML, already escaped by the caller, plus these keys:
 * - '_id':      value of the checkbox, when the list has one.
 * - '_label':   plain text that names the row, for the label of its checkbox.
 * - '_actions': action => HTML of the row actions, shown under the primary column.
 * - '_sort':    column => plain value to sort by, for the sortable columns.
 *
 * The list only prints a nonce of its own when it has bulk actions ("bulk-" and its ID, as the
 * lists of WordPress): the other screens that use it are already inside a form with one, or send
 * their actions as links and AJAX requests with nonces of their own.
 */
final class APG_Multisite_List_Table extends WP_List_Table {

	/**
	 * Arguments: see make().
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Builds the list.
	 *
	 * @param array $config {
	 *     @type string $id       Slug of the list, for its classes and the IDs of its checkboxes.
	 *     @type array  $columns  Column => label. 'cb' adds the checkbox column.
	 *     @type string $primary  Primary column.
	 *     @type array  $rows     Rows, see the class description.
	 *     @type string $checkbox Name of the checkbox field, with [] added. Needed with 'cb'.
	 *     @type int    $per_page Rows per page; 0 shows them all, without pagination.
	 *     @type string $no_items Text of an empty list.
	 *     @type array  $sortable Column => true when it sorts descending first. Optional.
	 *     @type array  $views    Slug => array( url, label, current ), for the links above the
	 *                            list (get_views_links()). Optional.
	 *     @type string $search   Label of the search box. Optional.
	 *     @type array  $bulk     Action => label of the bulk actions. Optional.
	 *     @type string $confirm  Question asked before a bulk action (apg-multisite-confirm).
	 *     @type string $extra    HTML of the top bar, beside the bulk actions, already escaped.
	 *     @type array  $form     Name => value of the hidden fields of the GET form the list is
	 *                            put in, with its views and search box. Without it the list is
	 *                            printed alone, inside the form of whoever shows it.
	 * }
	 */
	public function __construct( array $config ) {
		$this->config = wp_parse_args(
			$config,
			array(
				'id'       => 'apg-multisite-list',
				'columns'  => array(),
				'primary'  => '',
				'rows'     => array(),
				'checkbox' => '',
				'per_page' => 0,
				'no_items' => __( 'No items found.', 'apg-multisite-suite' ),
				'sortable' => array(),
				'views'    => array(),
				'search'   => '',
				'bulk'     => array(),
				'confirm'  => '',
				'extra'    => '',
				'form'     => array(),
			)
		);

		parent::__construct(
			array(
				'singular' => $this->config['id'] . '-item',
				'plural'   => $this->config['id'],
				'ajax'     => false,
				'screen'   => get_current_screen() ? get_current_screen() : 'apg-multisite',
			)
		);
	}

	/**
	 * Builds the list, loads its rows and prints it.
	 *
	 * @param array $config See __construct().
	 */
	public static function show( array $config ) {
		$table = new self( $config );
		$table->prepare_items();

		if ( ! $table->config['form'] ) {
			$table->display();
			return;
		}

		// As the lists of WordPress: the views, then one GET form with the search box and the
		// list, sent to the same screen.
		$table->views();
		echo '<form method="get">';
		foreach ( $table->config['form'] as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		$current = self::current_view( $table->config['views'] );
		if ( '' !== $current ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $current ) . '" />';
		}
		if ( '' !== $table->config['search'] ) {
			$table->search_box( $table->config['search'], $table->config['id'] );
		}
		$table->display();
		echo '</form>';
	}

	/**
	 * Slug of the view that is shown, '' for the first one (every row).
	 *
	 * @param array $views See __construct().
	 * @return string
	 */
	private static function current_view( array $views ) {
		$first = true;
		foreach ( $views as $slug => $view ) {
			if ( ! empty( $view['current'] ) ) {
				return $first ? '' : (string) $slug;
			}
			$first = false;
		}
		return '';
	}

	/**
	 * Column and direction asked for in the URL, checked against the sortable columns.
	 *
	 * @param array $sortable Column => true when it sorts descending first.
	 * @return array Column ('' for the order of the rows as given) and 'asc' or 'desc'.
	 */
	public static function requested_order( array $sortable ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only how a list is sorted.
		$orderby = isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		$order   = isset( $_GET['order'] ) && is_string( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! array_key_exists( $orderby, $sortable ) ) {
			return array( '', 'desc' );
		}
		if ( ! in_array( $order, array( 'asc', 'desc' ), true ) ) {
			$order = $sortable[ $orderby ] ? 'desc' : 'asc';
		}
		return array( $orderby, $order );
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		$columns = $this->config['columns'];
		if ( isset( $columns['cb'] ) ) {
			$columns['cb'] = '<input type="checkbox" />';
		}
		return $columns;
	}

	/**
	 * Loads the rows of the current page.
	 */
	public function prepare_items() {
		$rows     = array_values( $this->config['rows'] );
		$per_page = (int) $this->config['per_page'];

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), $this->get_default_primary_column_name() );

		list( $orderby, $order ) = self::requested_order( $this->config['sortable'] );
		if ( '' !== $orderby ) {
			usort(
				$rows,
				function ( $a, $b ) use ( $orderby, $order ) {
					$x      = isset( $a['_sort'][ $orderby ] ) ? $a['_sort'][ $orderby ] : '';
					$y      = isset( $b['_sort'][ $orderby ] ) ? $b['_sort'][ $orderby ] : '';
					$result = is_numeric( $x ) && is_numeric( $y ) ? $x <=> $y : strnatcasecmp( (string) $x, (string) $y );
					return 'desc' === $order ? -$result : $result;
				}
			);
		}

		if ( $per_page > 0 ) {
			$total = count( $rows );
			// Set first, so that get_pagenum() keeps a page beyond the last one on the last one.
			$this->set_pagination_args(
				array(
					'total_items' => $total,
					'per_page'    => $per_page,
					'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
				)
			);
			$rows = array_slice( $rows, ( $this->get_pagenum() - 1 ) * $per_page, $per_page );
		}

		$this->items = $rows;
	}

	/**
	 * Sortable columns: column => array( orderby, whether it sorts descending first ).
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		$columns = array();
		foreach ( $this->config['sortable'] as $column => $desc_first ) {
			$columns[ $column ] = array( $column, (bool) $desc_first );
		}
		return $columns;
	}

	/**
	 * Links of the views above the list.
	 *
	 * @return array
	 */
	protected function get_views() {
		return $this->config['views'] ? $this->get_views_links( $this->config['views'] ) : array();
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return $this->config['bulk'];
	}

	/**
	 * Bulk actions of WordPress, with the question of the list on their button.
	 *
	 * @param string $which top or bottom.
	 */
	protected function bulk_actions( $which = '' ) {
		ob_start();
		parent::bulk_actions( $which );
		$html = (string) ob_get_clean();
		if ( '' !== $this->config['confirm'] ) {
			// The button of WordPress, with the class proceso.js asks with.
			$html = preg_replace( '/(<input type="submit"[^>]*class=")([^"]*)"/', '$1$2 apg-multisite-confirm" data-confirm="' . esc_attr( $this->config['confirm'] ) . '"', $html, 1 );
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup of WP_List_Table::bulk_actions(), with an escaped attribute added.
	}

	/**
	 * Primary column: the one given, or the first after the checkbox.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		if ( '' !== $this->config['primary'] ) {
			return $this->config['primary'];
		}
		foreach ( array_keys( $this->config['columns'] ) as $column ) {
			if ( 'cb' !== $column ) {
				return $column;
			}
		}
		return '';
	}

	/**
	 * Text of an empty list.
	 */
	public function no_items() {
		echo esc_html( $this->config['no_items'] );
	}

	/**
	 * Checkbox of a row, with a label for screen readers.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_cb( $item ) {
		if ( ! isset( $item['_id'] ) || '' === $this->config['checkbox'] ) {
			return '';
		}
		$id = $this->config['id'] . '-' . sanitize_html_class( (string) $item['_id'] );
		return sprintf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label><input type="checkbox" id="%1$s" name="%3$s[]" value="%4$s" />',
			esc_attr( $id ),
			esc_html(
				sprintf(
					/* translators: %s: name of a row of a list. */
					__( 'Select %s', 'apg-multisite-suite' ),
					isset( $item['_label'] ) ? $item['_label'] : $item['_id']
				)
			),
			esc_attr( $this->config['checkbox'] ),
			esc_attr( (string) $item['_id'] )
		);
	}

	/**
	 * Cell of a column: HTML escaped by whoever built the row.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		return isset( $item[ $column_name ] ) ? (string) $item[ $column_name ] : '';
	}

	/**
	 * Row actions under the primary column.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @param string $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $column_name !== $primary ) {
			return '';
		}
		$actions = isset( $item['_actions'] ) ? (array) $item['_actions'] : array();
		return $actions ? $this->row_actions( $actions ) : '<button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'apg-multisite-suite' ) . '</span></button>';
	}

	/**
	 * Top and bottom bars: the bulk actions, with their nonce, the extra buttons and the
	 * pagination, when the list has them.
	 *
	 * @param string $which top or bottom.
	 */
	protected function display_tablenav( $which ) {
		$bulk  = (bool) $this->config['bulk'];
		$pages = (int) $this->config['per_page'] > 0;
		$extra = 'top' === $which && '' !== $this->config['extra'];
		if ( 'top' === $which && $bulk ) {
			wp_nonce_field( 'bulk-' . $this->_args['plural'] );
		}
		if ( ! $this->has_items() || ( ! $bulk && ! $pages && ! $extra ) ) {
			return;
		}
		?>
		<div class="tablenav <?php echo esc_attr( $which ); ?>">
			<?php if ( $bulk ) : ?>
				<div class="alignleft actions bulkactions">
					<?php $this->bulk_actions( $which ); ?>
				</div>
			<?php endif; ?>
			<?php $this->extra_tablenav( $which ); ?>
			<?php
			if ( $pages ) {
				$this->pagination( $which );
			}
			?>
			<br class="clear" />
		</div>
		<?php
	}

	/**
	 * Extra buttons of the top bar.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' === $which && '' !== $this->config['extra'] ) {
			echo '<div class="alignleft actions">' . $this->config['extra'] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by whoever built the list.
		}
	}

	/**
	 * Classes of the table.
	 *
	 * @return array
	 */
	protected function get_table_classes() {
		// Without "fixed": the columns of buttons and long table names need their own width.
		return array( 'widefat', 'striped', 'table-view-list', sanitize_html_class( $this->config['id'] ) );
	}
}
