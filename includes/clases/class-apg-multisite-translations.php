<?php
/**
 * Links between equivalent content of different sites.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores which posts and terms of different sites are the same content (a translation, or the
 * same product in another store) in one network-wide table, so every lookup is one query and
 * needs no switch_to_blog().
 *
 * A group holds at most one object per site. The group ID is the row ID of its first member.
 */
final class APG_Multisite_Translations {

	/**
	 * Cache group of the lookups.
	 */
	const CACHE_GROUP = 'apg_multisite_translations';

	/**
	 * Groups loaded in this request: "blog:type:id" => group rows keyed by site ID.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Returns the table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'apg_multisite_translations';
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				group_id bigint(20) unsigned NOT NULL DEFAULT 0,
				blog_id bigint(20) unsigned NOT NULL,
				object_type varchar(20) NOT NULL DEFAULT 'post',
				object_id bigint(20) unsigned NOT NULL,
				subtype varchar(64) NOT NULL DEFAULT '',
				url varchar(2048) NOT NULL DEFAULT '',
				origin_id bigint(20) unsigned NOT NULL DEFAULT 0,
				synced datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY object (blog_id,object_type,object_id),
				KEY group_id (group_id)
			) {$charset};"
		);
	}

	/**
	 * Empties the request cache.
	 */
	public static function flush() {
		self::$cache = array();
		wp_cache_delete( 'last_changed', self::CACHE_GROUP );
	}

	/**
	 * Request cache key of an object.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @return string
	 */
	private static function key( $blog_id, $object_type, $object_id ) {
		return (int) $blog_id . ':' . $object_type . ':' . (int) $object_id;
	}

	/**
	 * Returns the group an object belongs to.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @return int Group ID, 0 when the object is not linked.
	 */
	public static function get_group( $blog_id, $object_type, $object_id ) {
		$group = self::get_translations( $blog_id, $object_type, $object_id );
		if ( empty( $group ) ) {
			return 0;
		}
		$first = reset( $group );
		return (int) $first->group_id;
	}

	/**
	 * Returns every member of the group an object belongs to, itself included.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @return object[] Site ID => row (group_id, blog_id, object_type, object_id, subtype, url).
	 */
	public static function get_translations( $blog_id, $object_type, $object_id ) {
		global $wpdb;

		$object_id = (int) $object_id;
		if ( ! $object_id ) {
			return array();
		}

		$key = self::key( $blog_id, $object_type, $object_id );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; cached per request in self::$cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built from the base prefix.
				"SELECT t.* FROM {$table} t INNER JOIN {$table} me ON ( me.group_id = t.group_id ) WHERE me.blog_id = %d AND me.object_type = %s AND me.object_id = %d",
				(int) $blog_id,
				$object_type,
				$object_id
			)
		);

		self::store_group( (array) $rows );

		if ( ! isset( self::$cache[ $key ] ) ) {
			self::$cache[ $key ] = array();
		}

		return self::$cache[ $key ];
	}

	/**
	 * Stores the rows of a group in the request cache, under every member.
	 *
	 * @param object[] $rows Rows of one group.
	 */
	private static function store_group( array $rows ) {
		$group = array();
		foreach ( $rows as $row ) {
			$group[ (int) $row->blog_id ] = $row;
		}
		foreach ( $group as $row ) {
			self::$cache[ self::key( $row->blog_id, $row->object_type, $row->object_id ) ] = $group;
		}
	}

	/**
	 * Loads the groups of many objects of one site in one query (list tables, menus).
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int[]  $object_ids  Object IDs.
	 */
	public static function prime( $blog_id, $object_type, array $object_ids ) {
		global $wpdb;

		$object_ids = array_filter( array_map( 'intval', $object_ids ) );
		$missing    = array();
		foreach ( $object_ids as $object_id ) {
			if ( ! isset( self::$cache[ self::key( $blog_id, $object_type, $object_id ) ] ) ) {
				$missing[] = $object_id;
			}
		}
		if ( empty( $missing ) ) {
			return;
		}

		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
		$params       = array_merge( array( (int) $blog_id, $object_type ), $missing );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name from the base prefix; one %d placeholder per ID.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; cached per request.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.* FROM {$table} t INNER JOIN {$table} me ON ( me.group_id = t.group_id ) WHERE me.blog_id = %d AND me.object_type = %s AND me.object_id IN ( {$placeholders} )", $params ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$groups = array();
		foreach ( (array) $rows as $row ) {
			$groups[ (int) $row->group_id ][] = $row;
		}
		foreach ( $groups as $rows_of_group ) {
			self::store_group( $rows_of_group );
		}
		foreach ( $missing as $object_id ) {
			$key = self::key( $blog_id, $object_type, $object_id );
			if ( ! isset( self::$cache[ $key ] ) ) {
				self::$cache[ $key ] = array();
			}
		}
	}

	/**
	 * Returns the equivalent of an object on another site.
	 *
	 * @param int    $blog_id     Site of the object.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @param int    $target_blog Site of the equivalent.
	 * @return int Object ID on the target site, 0 when there is none.
	 */
	public static function get_translation( $blog_id, $object_type, $object_id, $target_blog ) {
		$group = self::get_translations( $blog_id, $object_type, $object_id );
		return isset( $group[ (int) $target_blog ] ) ? (int) $group[ (int) $target_blog ]->object_id : 0;
	}

	/**
	 * Whether a transaction is open around the current code (a clone step): a merge then uses a
	 * savepoint instead of a transaction of its own, which would commit the outer one.
	 *
	 * @var bool
	 */
	public static $outer_transaction = false;

	/**
	 * Links two objects. The groups of both are merged: a group holds one object per site, so
	 * when both groups have something on the same site, A's group keeps its own member, except on
	 * B's site, where B replaces whatever A's group had. When only B is linked, A joins B's group.
	 * The merge is all or nothing: in a transaction of its own, or in a savepoint of the
	 * transaction of a clone step.
	 *
	 * @param int    $blog_a        Site of A.
	 * @param string $object_type   post|term.
	 * @param int    $id_a          Object A.
	 * @param int    $blog_b        Site of B.
	 * @param int    $id_b          Object B.
	 * @param string $subtype       Post type or taxonomy.
	 * @param bool   $only_if_alone Only when B is in no group yet.
	 * @return bool
	 */
	public static function link( $blog_a, $object_type, $id_a, $blog_b, $id_b, $subtype = '', $only_if_alone = false ) {
		global $wpdb;

		$blog_a = (int) $blog_a;
		$blog_b = (int) $blog_b;
		$id_a   = (int) $id_a;
		$id_b   = (int) $id_b;

		if ( ! $id_a || ! $id_b || $blog_a === $blog_b || ! in_array( $object_type, array( 'post', 'term' ), true ) ) {
			return false;
		}

		// Groups change one at a time, read again under the lock: two requests linking different
		// objects of the same site into one group would otherwise both see the place free.
		if ( ! self::lock_groups() ) {
			return false;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Transaction of the merge; fixed SQL without data.
		$wpdb->query( self::$outer_transaction ? 'SAVEPOINT apg_multisite_union' : 'START TRANSACTION' );
		// B joins only if it is still in no group, checked under the same lock.
		$ok = $only_if_alone && self::get_translations( $blog_b, $object_type, $id_b ) ? false : self::link_locked( $blog_a, $object_type, $id_a, $blog_b, $id_b, $subtype );
		if ( $ok ) {
			$ok = false !== $wpdb->query( self::$outer_transaction ? 'RELEASE SAVEPOINT apg_multisite_union' : 'COMMIT' );
		}
		if ( ! $ok ) {
			$wpdb->query( self::$outer_transaction ? 'ROLLBACK TO SAVEPOINT apg_multisite_union' : 'ROLLBACK' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		self::flush();
		self::unlock_groups();

		if ( $ok ) {
			/**
			 * Fires when two objects have been linked as translations.
			 *
			 * @since 1.0.0
			 *
			 * @param int    $blog_a      Site of the first object.
			 * @param string $object_type post or term.
			 * @param int    $id_a        First object.
			 * @param int    $blog_b      Site of the second object.
			 * @param int    $id_b        Second object.
			 */
			do_action( 'apg_multisite_translation_linked', $blog_a, $object_type, $id_a, $blog_b, $id_b );
		}

		return $ok;
	}

	/**
	 * Takes the lock of the groups, waiting up to 10 seconds for it. Empties the request cache:
	 * what this request read before may be stale; another request's change already renewed the
	 * shared cache when it finished.
	 *
	 * @return bool Whether it was taken.
	 */
	private static function lock_groups() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $wpdb->base_prefix . 'apg_multisite_grupos' ) ) ) {
			return false;
		}
		self::$cache = array();
		return true;
	}

	/**
	 * Releases the lock of the groups.
	 */
	private static function unlock_groups() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $wpdb->base_prefix . 'apg_multisite_grupos' ) );
	}

	/**
	 * Links two objects, once the lock of the groups is taken.
	 *
	 * @param int    $blog_a      Site of A.
	 * @param string $object_type post|term.
	 * @param int    $id_a        Object A.
	 * @param int    $blog_b      Site of B.
	 * @param int    $id_b        Object B.
	 * @param string $subtype     Post type or taxonomy.
	 * @return bool
	 */
	private static function link_locked( $blog_a, $object_type, $id_a, $blog_b, $id_b, $subtype ) {
		global $wpdb;

		$group_a = self::get_translations( $blog_a, $object_type, $id_a );
		$group_b = self::get_translations( $blog_b, $object_type, $id_b );

		// Only B is linked: A joins B's group.
		if ( empty( $group_a ) && ! empty( $group_b ) ) {
			list( $blog_a, $id_a, $group_a, $blog_b, $id_b, $group_b ) = array( $blog_b, $id_b, $group_b, $blog_a, $id_a, $group_a );
		}

		if ( isset( $group_a[ $blog_b ] ) && (int) $group_a[ $blog_b ]->object_id === $id_b ) {
			return true;
		}

		if ( empty( $group_a ) ) {
			$group_id = self::insert_row( 0, $blog_a, $object_type, $id_a, $subtype );
		} else {
			$first    = reset( $group_a );
			$group_id = (int) $first->group_id;
		}

		if ( ! $group_id ) {
			return false;
		}

		// Every change is checked; the transaction (or savepoint) of link() undoes them all when
		// one fails, so a merge never half happens.
		$table    = self::table();
		$ok       = true;
		$expected = array( (int) $blog_a => (int) $id_a );
		foreach ( $group_a as $member_blog => $member ) {
			if ( (int) $member_blog !== (int) $blog_b ) {
				$expected[ (int) $member_blog ] = (int) $member->object_id;
			}
		}
		$expected[ (int) $blog_b ] = (int) $id_b;

		// B takes the place of whatever A's group had on B's site.
		if ( isset( $group_a[ $blog_b ] ) ) {
			$ok = self::delete_row( $blog_b, $object_type, (int) $group_a[ $blog_b ]->object_id );
		}

		if ( $ok && empty( $group_b ) ) {
			$ok = (bool) self::insert_row( $group_id, $blog_b, $object_type, $id_b, $subtype );
		} elseif ( $ok ) {
			foreach ( $group_b as $member_blog => $member ) {
				if ( $member_blog === $blog_b || ! isset( $group_a[ $member_blog ] ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
					$ok                             = false !== $wpdb->update( $table, array( 'group_id' => $group_id ), array( 'id' => (int) $member->id ), array( '%d' ), array( '%d' ) );
					$expected[ (int) $member_blog ] = (int) $member->object_id;
				} else {
					$ok = self::delete_row( $member_blog, $object_type, (int) $member->object_id );
				}
				if ( ! $ok ) {
					break;
				}
			}
		}

		// The whole group, read back, is the one expected.
		self::flush();
		$now = self::get_translations( $blog_a, $object_type, $id_a );
		foreach ( $expected as $member_blog => $object_id ) {
			$ok = $ok && isset( $now[ $member_blog ] ) && (int) $now[ $member_blog ]->object_id === $object_id;
		}

		return $ok && count( $now ) === count( $expected );
	}

	/**
	 * Inserts a row. With group 0 the row starts a new group named after itself.
	 *
	 * @param int    $group_id    Group ID, 0 for a new group.
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @param string $subtype     Post type or taxonomy.
	 * @return int Group ID, 0 on failure.
	 */
	private static function insert_row( $group_id, $blog_id, $object_type, $object_id, $subtype ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'group_id'    => (int) $group_id,
				'blog_id'     => (int) $blog_id,
				'object_type' => $object_type,
				'object_id'   => (int) $object_id,
				'subtype'     => substr( sanitize_key( $subtype ), 0, 64 ),
			),
			array( '%d', '%d', '%s', '%d', '%s' )
		);

		if ( ! $ok ) {
			return 0;
		}

		if ( ! $group_id ) {
			$group_id = (int) $wpdb->insert_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			if ( false === $wpdb->update( self::table(), array( 'group_id' => $group_id ), array( 'id' => $group_id ), array( '%d' ), array( '%d' ) ) ) {
				return 0;
			}
		}

		return (int) $group_id;
	}

	/**
	 * Deletes the row of an object.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @return bool Whether the database accepted it.
	 */
	private static function delete_row( $blog_id, $object_type, $object_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return false !== $wpdb->delete(
			self::table(),
			array(
				'blog_id'     => (int) $blog_id,
				'object_type' => $object_type,
				'object_id'   => (int) $object_id,
			),
			array( '%d', '%s', '%d' )
		);
	}

	/**
	 * Takes an object out of its group. A group left with a single member is dissolved.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 */
	public static function unlink( $blog_id, $object_type, $object_id ) {
		// The same lock as link(): the group is read again under it, so a member added meanwhile
		// is not taken for a group left alone.
		if ( ! self::lock_groups() ) {
			return;
		}
		$former = self::unlink_locked( $blog_id, $object_type, $object_id );
		self::unlock_groups();

		if ( $former ) {
			/**
			 * Fires when an object has been taken out of its group of translations.
			 *
			 * @since 2.2.0
			 *
			 * @param int      $blog_id     Site of the object.
			 * @param string   $object_type post or term.
			 * @param int      $object_id   Object.
			 * @param object[] $former      Members the group had, the object included: site ID => row.
			 */
			do_action( 'apg_multisite_translation_unlinked', (int) $blog_id, $object_type, (int) $object_id, $former );
		}
	}

	/**
	 * Unlinks an object, once the lock of the groups is taken.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @return object[] Members the group had, the object included; empty when it was not linked.
	 */
	private static function unlink_locked( $blog_id, $object_type, $object_id ) {
		$group = self::get_translations( $blog_id, $object_type, $object_id );
		if ( empty( $group ) ) {
			return array();
		}
		$former = $group;

		self::delete_row( $blog_id, $object_type, $object_id );
		unset( $group[ (int) $blog_id ] );

		if ( 1 === count( $group ) ) {
			$last = reset( $group );
			self::delete_row( $last->blog_id, $object_type, $last->object_id );
		}

		self::flush();

		return $former;
	}

	/**
	 * Notes that a translation is up to date with the object it was translated from: the date
	 * is kept, and the translation is outdated when its original changes after it.
	 *
	 * @param int    $blog_id     Site of the translation.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Translation.
	 * @param int    $origin_blog Site of the original.
	 * @param int    $origin_id   Original.
	 */
	public static function mark_synced( $blog_id, $object_type, $object_id, $origin_blog, $origin_id ) {
		global $wpdb;

		$group = self::get_translations( $blog_id, $object_type, $object_id );
		if ( ! isset( $group[ (int) $blog_id ], $group[ (int) $origin_blog ] ) || (int) $group[ (int) $origin_blog ]->object_id !== (int) $origin_id ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update(
			self::table(),
			array(
				'origin_id' => (int) $group[ (int) $origin_blog ]->id,
				'synced'    => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $group[ (int) $blog_id ]->id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		self::flush();
	}

	/**
	 * Whether a translated post is outdated: its original was modified after it was translated
	 * or marked up to date.
	 *
	 * @param int $blog_id Site of the translation.
	 * @param int $post_id Translation.
	 * @return array|false Site, ID and modification date (GMT) of the original, or false.
	 */
	public static function outdated( $blog_id, $post_id ) {
		global $wpdb;

		$group = self::get_translations( $blog_id, 'post', $post_id );
		$me    = isset( $group[ (int) $blog_id ] ) ? $group[ (int) $blog_id ] : null;
		if ( ! $me || empty( $me->origin_id ) || empty( $me->synced ) ) {
			return false;
		}

		foreach ( $group as $member ) {
			if ( (int) $member->id === (int) $me->origin_id ) {
				$posts = $wpdb->get_blog_prefix( (int) $member->blog_id ) . 'posts';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table built from the network prefix; one value.
				$modified = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_modified_gmt FROM `{$posts}` WHERE ID = %d", (int) $member->object_id ) );
				return '' !== $modified && $modified > $me->synced ? array(
					'blog'     => (int) $member->blog_id,
					'id'       => (int) $member->object_id,
					'modified' => $modified,
				) : false;
			}
		}

		return false;
	}

	/**
	 * Removes the links of a site: all of them when the site is deleted, or only those of its
	 * posts or of its terms when a clone replaced that content.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term, or '' for every link.
	 */
	public static function forget_site( $blog_id, $object_type = '' ) {
		global $wpdb;

		$table = self::table();
		$where = array( 'blog_id' => (int) $blog_id );
		if ( in_array( $object_type, array( 'post', 'term' ), true ) ) {
			$where['object_type'] = $object_type;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->delete( $table, $where, array_fill( 0, count( $where ), '%s' ) );

		// Dissolve the groups left with a single member.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, no user input.
		$wpdb->query( "DELETE t FROM {$table} t INNER JOIN ( SELECT group_id FROM {$table} GROUP BY group_id HAVING COUNT(*) = 1 ) g ON ( g.group_id = t.group_id )" );

		self::flush();
	}

	/**
	 * Stores the public URL of an object, computed on its own site where the permalink settings
	 * are right.
	 *
	 * @param int    $blog_id     Site ID.
	 * @param string $object_type post|term.
	 * @param int    $object_id   Object ID.
	 * @param string $url         Public URL, '' when the object is not public.
	 */
	public static function set_url( $blog_id, $object_type, $object_id, $url ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$changed = $wpdb->update(
			self::table(),
			array( 'url' => substr( (string) $url, 0, 2048 ) ),
			array(
				'blog_id'     => (int) $blog_id,
				'object_type' => $object_type,
				'object_id'   => (int) $object_id,
			),
			array( '%s' ),
			array( '%d', '%s', '%d' )
		);

		$key = self::key( $blog_id, $object_type, $object_id );
		if ( isset( self::$cache[ $key ][ (int) $blog_id ] ) ) {
			self::$cache[ $key ][ (int) $blog_id ]->url = (string) $url;
		}

		if ( $changed ) {
			/**
			 * Fires when the stored URL of a linked object changes.
			 *
			 * @since 1.2.0
			 *
			 * @param int    $blog_id     Site ID.
			 * @param string $object_type post|term.
			 * @param int    $object_id   Object ID.
			 */
			do_action( 'apg_multisite_translation_url_changed', (int) $blog_id, $object_type, (int) $object_id );
		}
	}

	/**
	 * Returns the objects of a site that are linked, to refresh their URLs.
	 *
	 * @param int $blog_id Site ID.
	 * @param int $limit   Maximum rows.
	 * @param int $offset  Rows to skip.
	 * @return object[]
	 */
	public static function get_site_rows( $blog_id, $limit = 200, $offset = 0 ) {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the base prefix.
				"SELECT * FROM {$table} WHERE blog_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
				(int) $blog_id,
				(int) $limit,
				(int) $offset
			)
		);
	}

	/**
	 * Counts the links between two sites, for a subtype or for all.
	 *
	 * @param int    $blog_a  Site ID.
	 * @param int    $blog_b  Site ID.
	 * @param string $subtype Post type or taxonomy; '' for all.
	 * @return int
	 */
	public static function count_between( $blog_a, $blog_b, $subtype = '' ) {
		global $wpdb;

		$table = self::table();
		$sql   = "SELECT COUNT(*) FROM {$table} a INNER JOIN {$table} b ON ( b.group_id = a.group_id ) WHERE a.blog_id = %d AND b.blog_id = %d";
		$args  = array( (int) $blog_a, (int) $blog_b );
		if ( '' !== $subtype ) {
			$sql   .= ' AND a.subtype = %s';
			$args[] = $subtype;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; the query is prepared right here.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}
}
