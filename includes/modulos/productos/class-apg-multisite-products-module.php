<?php
/**
 * WooCommerce module.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Links the products of the stores of the network and keeps them in sync: one shared stock, and
 * optionally the same SKU, prices, taxes and dimensions. Products are duplicated with their
 * variations, attributes, gallery and categories. Only available when WooCommerce is active on
 * some site.
 */
class APG_Multisite_Products_Module extends APG_Multisite_Module {

	/**
	 * Post types of WooCommerce products.
	 */
	const POST_TYPES = array( 'product', 'product_variation' );

	/**
	 * Whether a synchronisation is writing to other stores. Stops it from cascading.
	 *
	 * @var bool
	 */
	private $running = false;


	/**
	 * {@inheritDoc}
	 */
	public function get_id() {
		return 'products';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name() {
		return __( 'WooCommerce', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description() {
		$description = __( 'Duplicate your simple products into the other stores of the network as translations, from the Translations box of the product editor.', 'apg-multisite-suite' );
		return $description;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available() {
		return ! empty( APG_Multisite_Network::instance()->get_woocommerce_sites() );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_unavailable_reason() {
		return __( 'WooCommerce is not active on any site of the network.', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_defaults() {
		$defaults = array();
		return $defaults;
	}

	/**
	 * Fields that can be synchronised, as slug => label.
	 *
	 * @return array
	 */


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
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @return bool
	 */
	public function section_has_form( $section ) {
		$form = false;
		return $form;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 */
	public function render_section( $section ) {
		$network = APG_Multisite_Network::instance();
		$stores  = $network->get_woocommerce_sites();


		$labels = array();
		foreach ( $stores as $site_id ) {
			$labels[] = $network->get_site_label( $site_id );
		}
		?>
		<h2><?php esc_html_e( 'WooCommerce settings', 'apg-multisite-suite' ); ?></h2>
		<p>
			<?php
			/* translators: %s: list of sites. */
			echo esc_html( sprintf( __( 'Stores of the network: %s.', 'apg-multisite-suite' ), implode( ', ', $labels ) ) );
			?>
		</p>
		<?php
		$intro = __( 'Linked products are the same product in different stores. Link them by duplicating them from the Translations box of the product editor (Content module). Only simple products are duplicated, without their global attributes.', 'apg-multisite-suite' );
		?>
		<p><?php echo esc_html( $intro ); ?></p>
		<?php if ( ! APG_Multisite::is_module_enabled( 'content' ) ) : ?>
			<?php
			wp_admin_notice(
				esc_html__( 'Switch on the Content module to duplicate and link products one by one from the product editor.', 'apg-multisite-suite' ),
				array(
					'type'               => 'info',
					'additional_classes' => array( 'inline' ),
				)
			);
			?>
			<?php
		endif;
	}

	/**
	 * Outputs the source and target store selectors of a tool.
	 *
	 * @param string $prefix Field ID prefix.
	 * @param int[]  $stores Sites with WooCommerce.
	 * @param string $extra  More rows of the table, already escaped.
	 */

	/**
	 * {@inheritDoc}
	 *
	 * @param string $section Section slug.
	 * @param array  $input   Submitted values, already unslashed and sanitized as text.
	 * @param array  $options Current module settings.
	 * @return array|string
	 */
	public function sanitize_section( $section, array $input, array $options ) {
		return $options;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register() {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param bool $licensed Whether the license is operational.
	 */
	public function boot( $licensed ) {
		// Products are content the Content module links and duplicates, but only into stores.
		add_filter( 'apg_multisite_content_post_types', array( $this, 'add_product_type' ) );
		add_filter( 'apg_multisite_site_accepts', array( $this, 'only_stores' ), 10, 3 );
		add_filter( 'apg_multisite_site_accepts_taxonomy', array( $this, 'only_store_taxonomies' ), 10, 3 );
		// A duplicated product gets its lookup data on the target store.
		add_action( 'apg_multisite_post_cloned', array( $this, 'after_clone' ), 10, 6 );
		// Its up-sells and cross-sells point to the linked products of the target store.
		add_filter( 'apg_multisite_clone_meta', array( $this, 'map_product_meta' ), 10, 4 );
		add_filter( 'apg_multisite_clone_data', array( $this, 'without_global_attributes' ) );

	}

	/**
	 * Adds the products to the content types of the Content module.
	 *
	 * @param string[] $post_types Post types.
	 * @return string[]
	 */
	public function add_product_type( $post_types ) {
		if ( post_type_exists( 'product' ) ) {
			$post_types[] = 'product';
		}
		return $post_types;
	}

	/**
	 * Whether a post can be duplicated into another store: every post that is not a product, and
	 * simple products. Variable, grouped and external products need their variations, attributes
	 * and linked products, which only the Pro version copies with a working license.
	 *
	 * @param int $site_id Site of the post.
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function can_duplicate( $site_id, $post_id ) {
		$module = APG_Multisite::instance()->get_module( 'products' );
		switch_to_blog( (int) $site_id );
		$product = 'product' === get_post_type( (int) $post_id );
		$types   = $product ? wp_get_post_terms( (int) $post_id, 'product_type', array( 'fields' => 'slugs' ) ) : array();
		restore_current_blog();

		return ! $product || ( ! is_wp_error( $types ) && ( ! $types || array( 'simple' ) === array_values( $types ) ) );
	}

	/**
	 * Products can only be created on sites with WooCommerce.
	 *
	 * @param bool   $allowed   Whether the site accepts the content type.
	 * @param string $post_type Post type.
	 * @param int    $site_id   Site ID.
	 * @return bool
	 */
	public function only_stores( $allowed, $post_type, $site_id ) {
		if ( $allowed && in_array( $post_type, self::POST_TYPES, true ) ) {
			return in_array( (int) $site_id, APG_Multisite_Network::instance()->get_woocommerce_sites(), true );
		}
		return $allowed;
	}

	/**
	 * Product categories, tags and attributes can only be created on sites with WooCommerce.
	 *
	 * @param bool   $allowed  Whether the site accepts the taxonomy.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $site_id  Site ID.
	 * @return bool
	 */
	public function only_store_taxonomies( $allowed, $taxonomy, $site_id ) {
		// Global attributes need the Pro version (see without_global_attributes()).
		$attributes = false;
		if ( ! $attributes && 0 === strpos( $taxonomy, 'pa_' ) ) {
			return false;
		}
		if ( $allowed && ( 0 === strpos( $taxonomy, 'product_' ) || 0 === strpos( $taxonomy, 'pa_' ) ) ) {
			return in_array( (int) $site_id, APG_Multisite_Network::instance()->get_woocommerce_sites(), true );
		}
		return $allowed;
	}


	/**
	 * Maps the product references of a clone: up-sells, cross-sells and grouped products point to
	 * their linked equivalents on the target store, and are dropped when there is none.
	 *
	 * @param mixed  $value       Meta value.
	 * @param string $key         Meta key.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @return mixed
	 */
	public function map_product_meta( $value, $key, $source_blog, $target_blog ) {
		if ( ! in_array( $key, array( '_upsell_ids', '_crosssell_ids', '_children' ), true ) || ! is_array( $value ) ) {
			return $value;
		}

		$mapped = array();
		foreach ( $value as $product_id ) {
			$translation = APG_Multisite_Translations::get_translation( $source_blog, 'post', (int) $product_id, $target_blog );
			if ( $translation ) {
				$mapped[] = $translation;
			}
		}

		return $mapped;
	}

	/**
	 * Without the Pro version a duplicate gets no global attributes (pa_ taxonomies): their
	 * definitions are not created on the target store, so their terms would be left there without
	 * an attribute. The custom attributes of the product are kept.
	 *
	 * @param array $data Post, meta and terms of the source post.
	 * @return array
	 */
	public function without_global_attributes( $data ) {
		$attributes = false;
		if ( $attributes || ! isset( $data['post']['post_type'] ) || 'product' !== $data['post']['post_type'] ) {
			return $data;
		}

		foreach ( array_keys( (array) $data['terms'] ) as $taxonomy ) {
			if ( 0 === strpos( $taxonomy, 'pa_' ) ) {
				unset( $data['terms'][ $taxonomy ] );
			}
		}
		if ( ! empty( $data['meta']['_product_attributes'] ) ) {
			foreach ( $data['meta']['_product_attributes'] as $index => $list ) {
				if ( is_array( $list ) ) {
					$data['meta']['_product_attributes'][ $index ] = array_filter(
						$list,
						function ( $attribute ) {
							return empty( $attribute['is_taxonomy'] );
						}
					);
				}
			}
		}

		return $data;
	}

	/**
	 * After a product is cloned: clones its variations and lets WooCommerce rebuild its lookup
	 * data on the target store.
	 *
	 * @param int   $new_id      Clone ID.
	 * @param array $data        Source data.
	 * @param int   $source_blog Source site.
	 * @param int   $post_id     Source product.
	 * @param int   $target_blog Target site (the current one).
	 * @param array $args        Clone arguments.
	 */
	public function after_clone( $new_id, $data, $source_blog, $post_id, $target_blog, $args ) {
		if ( 'product' !== $data['post']['post_type'] || ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		// The parents WooCommerce queues while the clone is written are synced on this store.
		$held = self::hold_syncs();


		$this->refresh_product( $new_id );
		self::release_syncs( $held );
	}

	/**
	 * Lets WooCommerce rebuild the derived data of a product of the current site: price range of
	 * variable products, lookup tables and transients.
	 *
	 * @param int $product_id Product ID.
	 */
	private function refresh_product( $product_id ) {
		wc_delete_product_transients( $product_id );

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}

		// WooCommerce fills its lookup table only when a field of it changes, and a clone saved
		// as it was written changes none: without its row, the store does not find it when
		// sorting or filtering by price or stock. The rows of the variations go first: the stock
		// status of a variable product is worked out from them, and without them it would be
		// out of stock.
		foreach ( $product->get_children() as $id ) {
			self::refresh_lookup( (int) $id );
		}

		if ( $product->is_type( 'variable' ) && class_exists( 'WC_Product_Variable' ) ) {
			WC_Product_Variable::sync( $product, false );
		}

		$this->running = true;
		$product->save();
		$this->running = false;

		self::refresh_lookup( (int) $product_id );
	}

	/**
	 * Writes the row of a product or variation of the current site in wc_product_meta_lookup.
	 *
	 * @param int $product_id Product or variation.
	 */
	private static function refresh_lookup( $product_id ) {
		static $store = null;
		if ( null === $store ) {
			$store = new class() extends WC_Product_Data_Store_CPT {
				/**
				 * Writes the lookup row of a product.
				 *
				 * @param int $id Product ID.
				 */
				public function refresh( $id ) {
					wp_cache_delete( 'lookup_table', 'object_' . $id );
					$this->update_lookup_table( $id, 'wc_product_meta_lookup' );
				}
			};
		}
		$store->refresh( $product_id );
	}


	/**
	 * Takes the queue of parents WooCommerce syncs at the end of the request, and empties it.
	 *
	 * @return array Queue held.
	 */
	private static function hold_syncs() {
		global $wc_deferred_product_sync;
		$held                     = (array) $wc_deferred_product_sync;
		$wc_deferred_product_sync = array();
		return $held;
	}

	/**
	 * Syncs now, on the current store, the parents queued since hold_syncs(), and puts back the
	 * queue held.
	 *
	 * @param array $held Queue returned by hold_syncs().
	 */
	private static function release_syncs( array $held ) {
		global $wc_deferred_product_sync;
		if ( ! empty( $wc_deferred_product_sync ) && is_callable( array( 'WC_Post_Data', 'do_deferred_product_sync' ) ) ) {
			WC_Post_Data::do_deferred_product_sync();
		}
		$wc_deferred_product_sync = array_merge( $held, (array) $wc_deferred_product_sync );
	}

}
