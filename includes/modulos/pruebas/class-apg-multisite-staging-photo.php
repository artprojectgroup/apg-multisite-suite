<?php
/**
 * Photos of objects: what an object is, reduced to fields and hashes that can be compared
 * between production and its staging.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Takes the photo of posts (any type, with their meta and terms), terms (with their meta) and
 * options, reading straight from the tables of a given prefix: the tables of a site of the
 * network or those of the staging of a single website, without switching to them.
 *
 * Both sides are photographed in the same terms, so the photo of the staging is first brought to
 * production terms:
 * - its addresses become those of production (the pairs of the context);
 * - the IDs of other objects it points to (parent, featured image, terms) become the IDs they
 *   have in production, through the translator of the context; an object that does not exist in
 *   production yet keeps a mark with its staging ID.
 *
 * What changes by itself without anyone editing the object stays out of the photo: dates of
 * modification, comment counters, edit locks and the like. Otherwise saving a post without
 * changes, or a comment on it in production, would look like an edit.
 */
class APG_Multisite_Staging_Photo {

	/**
	 * Columns of the posts table left out of the photo.
	 */
	const IGNORED_POST_COLUMNS = array( 'ID', 'post_modified', 'post_modified_gmt', 'comment_count', 'guid' );

	/**
	 * Meta keys left out of the photo of every object. The filter apg_multisite_staging_ignored_meta
	 * adds more (caches of page builders and the like).
	 */
	const IGNORED_META = array( '_edit_lock', '_edit_last', '_encloseme', '_pingme', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_trash_meta_comments_status', '_wc_review_count', '_wc_rating_count', '_wc_average_rating', 'total_sales', '_apg_multisite_almacen', 'apg_multisite_media_replication_info' );

	/**
	 * Context: pairs (staging text => production text), translator and the table prefix in option
	 * names.
	 *
	 * @var array
	 */
	private $context;

	/**
	 * Meta keys left out, built once.
	 *
	 * @var array
	 */
	private $ignored_meta;

	/**
	 * Builds a photographer.
	 *
	 * @param array $context {
	 *     Optional. How to bring the staging to production terms. Empty for production.
	 *
	 *     @type array    $pairs     Text of the staging => text of production (addresses, paths).
	 *     @type callable $translate function( $object_type, $key ) returning the key of an object in
	 *                               production, or null when it does not exist there.
	 * }
	 */
	public function __construct( array $context = array() ) {
		$pairs = isset( $context['pairs'] ) ? array_filter( (array) $context['pairs'], 'strlen', ARRAY_FILTER_USE_KEY ) : array();
		// The longest first: an address that contains another one is replaced whole.
		uksort(
			$pairs,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		$this->context = array(
			'pairs'     => $pairs,
			'translate' => isset( $context['translate'] ) && is_callable( $context['translate'] ) ? $context['translate'] : null,
		);

		/**
		 * Meta keys left out of the photos of a staging: values that change by themselves (caches,
		 * counters, locks), which would make an object look edited when nobody touched it.
		 *
		 * @param string[] $keys Meta keys.
		 */
		$this->ignored_meta = array_flip( (array) apply_filters( 'apg_multisite_staging_ignored_meta', self::IGNORED_META ) );
	}

	/**
	 * Photos of posts of any type.
	 *
	 * @param int[]  $ids    Post IDs.
	 * @param string $prefix Table prefix of the site (wp_, wp_2_, apgstg_…).
	 * @return array ID => photo (hash, fields).
	 */
	public function posts( array $ids, $prefix ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}

		$in     = implode( ', ', $ids );
		$posts  = "`{$prefix}posts`";
		$meta   = "`{$prefix}postmeta`";
		$rels   = "`{$prefix}term_relationships`";
		$taxes  = "`{$prefix}term_taxonomy`";
		$fields = array();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables of a site or of its staging, by prefix; the IDs are integers.
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$posts} WHERE ID IN ({$in})", ARRAY_A ) as $row ) {
			$id = (int) $row['ID'];
			foreach ( $row as $column => $value ) {
				if ( in_array( $column, self::IGNORED_POST_COLUMNS, true ) ) {
					continue;
				}
				if ( 'post_parent' === $column ) {
					$value = $this->reference( 'post', $value );
				}
				$fields[ $id ][ 'post:' . $column ] = $this->normalize( $value );
			}
		}

		foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$meta} WHERE post_id IN ({$in}) ORDER BY meta_id", ARRAY_A ) as $row ) {
			$id = (int) $row['post_id'];
			if ( ! isset( $fields[ $id ] ) || isset( $this->ignored_meta[ $row['meta_key'] ] ) ) {
				continue;
			}
			$value = '_thumbnail_id' === $row['meta_key'] ? $this->reference( 'post', $row['meta_value'] ) : $this->normalize( $row['meta_value'] );

			$fields[ $id ][ 'meta:' . $row['meta_key'] ][] = $value;
		}

		foreach ( (array) $wpdb->get_results( "SELECT r.object_id, t.taxonomy, t.term_id FROM {$rels} r INNER JOIN {$taxes} t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id IN ({$in})", ARRAY_A ) as $row ) {
			$id = (int) $row['object_id'];
			if ( isset( $fields[ $id ] ) ) {
				$fields[ $id ][ 'tax:' . $row['taxonomy'] ][] = $this->reference( 'term', $row['term_id'] );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $this->develop( $fields );
	}

	/**
	 * Photos of terms of any taxonomy (menus are terms too).
	 *
	 * @param int[]  $ids    Term IDs.
	 * @param string $prefix Table prefix of the site.
	 * @return array ID => photo.
	 */
	public function terms( array $ids, $prefix ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}

		$in     = implode( ', ', $ids );
		$terms  = "`{$prefix}terms`";
		$taxes  = "`{$prefix}term_taxonomy`";
		$meta   = "`{$prefix}termmeta`";
		$fields = array();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables of a site or of its staging, by prefix; the IDs are integers.
		foreach ( (array) $wpdb->get_results( "SELECT t.term_id, t.name, t.slug, t.term_group, x.taxonomy, x.description, x.parent FROM {$terms} t INNER JOIN {$taxes} x ON x.term_id = t.term_id WHERE t.term_id IN ({$in})", ARRAY_A ) as $row ) {
			$id                                = (int) $row['term_id'];
			$fields[ $id ]['term:name']        = $this->normalize( $row['name'] );
			$fields[ $id ]['term:slug']        = $row['slug'];
			$fields[ $id ]['term:term_group']  = $row['term_group'];
			$fields[ $id ]['term:taxonomy']    = $row['taxonomy'];
			$fields[ $id ]['term:description'] = $this->normalize( $row['description'] );
			$fields[ $id ]['term:parent']      = $this->reference( 'term', $row['parent'] );
		}

		foreach ( (array) $wpdb->get_results( "SELECT term_id, meta_key, meta_value FROM {$meta} WHERE term_id IN ({$in}) ORDER BY meta_id", ARRAY_A ) as $row ) {
			$id = (int) $row['term_id'];
			if ( isset( $fields[ $id ] ) && ! isset( $this->ignored_meta[ $row['meta_key'] ] ) ) {
				$fields[ $id ][ 'meta:' . $row['meta_key'] ][] = $this->normalize( $row['meta_value'] );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $this->develop( $fields );
	}

	/**
	 * Photos of options. An option whose name carries the table prefix ({prefix}user_roles) is
	 * named without it, so the same option has the same name on both sides.
	 *
	 * @param string[] $names  Option names, without the table prefix where they carry it.
	 * @param string   $prefix Table prefix of the site.
	 * @return array Name => photo. An option that does not exist is left out.
	 */
	public function options( array $names, $prefix ) {
		global $wpdb;

		$names = array_values( array_unique( array_filter( array_map( 'strval', $names ), 'strlen' ) ) );
		if ( ! $names ) {
			return array();
		}

		$lookup = array();
		foreach ( $names as $name ) {
			$lookup[ $name ]           = $name;
			$lookup[ $prefix . $name ] = $name;
		}

		$table  = "`{$prefix}options`";
		$sql    = "SELECT option_name, option_value FROM {$table} WHERE option_name IN (" . implode( ', ', array_fill( 0, count( $lookup ), '%s' ) ) . ')';
		$fields = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, array_keys( $lookup ) ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Options table of a site or of its staging, by prefix; the names go through prepare().
			$name = isset( $lookup[ $row['option_name'] ] ) ? $lookup[ $row['option_name'] ] : $row['option_name'];
			// An option kept as a whole array is compared key by key: two people who change two
			// settings of the same group do not collide.
			$value = $this->normalize( $row['option_value'] );
			if ( is_array( $value ) ) {
				foreach ( $value as $key => $item ) {
					$fields[ $name ][ 'key:' . $key ] = $item;
				}
				if ( ! $value ) {
					$fields[ $name ]['value'] = array();
				}
			} else {
				$fields[ $name ]['value'] = $value;
			}
		}

		return $this->develop( $fields );
	}

	/**
	 * Turns the fields of each object into its photo: a hash of every field and one of the whole.
	 *
	 * @param array $fields Key => ( field => value ).
	 * @return array Key => array( hash, fields ).
	 */
	private function develop( array $fields ) {
		$photos = array();
		foreach ( $fields as $key => $object ) {
			$photos[ $key ] = self::develop_fields( $object );
		}

		return $photos;
	}

	/**
	 * The photo of one set of fields.
	 *
	 * @param array $item Field => value.
	 * @return array hash (32 characters) and fields (field => 16 characters).
	 */
	public static function develop_fields( array $item ) {
		ksort( $item );
		$hashes = array();
		foreach ( $item as $field => $value ) {
			// serialize() and not JSON: it is exact with binary text and keeps the types apart.
			$hashes[ $field ] = substr( md5( serialize( $value ) ), 0, 16 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed, never stored or read back.
		}

		return array(
			'hash'   => md5( implode( '|', array_keys( $hashes ) ) . '#' . implode( '|', $hashes ) ),
			'fields' => $hashes,
		);
	}

	/**
	 * Which fields differ between two photos, including fields that only one of them has.
	 *
	 * @param array $a Field => hash.
	 * @param array $b Field => hash.
	 * @return string[]
	 */
	public static function changed_fields( array $a, array $b ) {
		$changed = array();
		foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $field ) {
			if ( ! isset( $a[ $field ], $b[ $field ] ) || $a[ $field ] !== $b[ $field ] ) {
				$changed[] = (string) $field;
			}
		}

		return $changed;
	}

	/**
	 * A value in production terms: serialized data opened (without creating objects), and the
	 * addresses of the staging changed for those of production at any depth.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function normalize( $value ) {
		if ( is_string( $value ) && is_serialized( $value ) ) {
			$opened = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Without classes, so nothing is instantiated; a broken value is compared as text.
			if ( false !== $opened || 'b:0;' === trim( $value ) ) {
				return $this->normalize( $opened );
			}
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->normalize( $item );
			}
			return $value;
		}

		if ( is_object( $value ) ) {
			// Incomplete classes keep their properties: they are compared as arrays.
			return $this->normalize( (array) $value );
		}

		if ( is_string( $value ) && $this->context['pairs'] ) {
			return strtr( $value, $this->context['pairs'] );
		}

		return $value;
	}

	/**
	 * The production ID of an object the photographed one points to.
	 *
	 * @param string     $object_type post or term.
	 * @param int|string $id          ID on the side photographed.
	 * @return string The ID in production, '0' for none, or new:ID when it only exists in the
	 *                staging.
	 */
	private function reference( $object_type, $id ) {
		$id = (string) (int) $id;
		if ( '0' === $id || null === $this->context['translate'] ) {
			return $id;
		}

		$found = call_user_func( $this->context['translate'], $object_type, $id );
		return null === $found ? 'new:' . $id : (string) $found;
	}
}
