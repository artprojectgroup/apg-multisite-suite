<?php
/**
 * The objects of a site that a staging follows, listed by table prefix and in batches.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Which objects take part in a staging (posts of any type, terms, options) and which never do
 * (revisions, caches, orders, users and comments: decision B of the design), read straight from
 * the tables of a prefix, so the production site and its staging are read the same way from
 * the same request.
 */
class APG_Multisite_Staging_Objects {

	/**
	 * Object types followed, in the order they are photographed and applied: what others point
	 * to goes first.
	 */
	const TYPES = array( 'term', 'post', 'option' );

	/**
	 * Post types that never take part: revisions and caches, and what belongs to the customers
	 * (orders, refunds, subscriptions), which production keeps.
	 */
	const SKIPPED_POST_TYPES = array( 'revision', 'oembed_cache', 'customize_changeset', 'user_request', 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription', 'scheduled-action', 'wc_user_csv_import', 'flamingo_inbound', 'flamingo_contact', 'wpforms_entries', 'apg_multisite_job' );

	/**
	 * Post statuses that never take part.
	 */
	const SKIPPED_POST_STATUSES = array( 'auto-draft', 'inherit_revision' );

	/**
	 * Options that change by themselves on every site and say nothing about its content: the
	 * journal of production ignores them, and the photos too.
	 */
	const CHANGING_OPTIONS = array( 'cron', 'rewrite_rules', 'recently_activated', 'recently_edited', 'auto_updater.lock', 'core_updater.lock', 'can_compress_scripts', 'db_upgraded', 'uninstall_plugins', 'active_plugins', 'auto_core_update_notified', 'action_scheduler_lock_async-request-runner', 'woocommerce_admin_notices', 'jetpack_sync_settings_' );

	/**
	 * Options that never take part, besides the transients and those of Journal: what tells the
	 * sites apart (address, the marks of the staging) and what WordPress rebuilds by itself.
	 */
	const SKIPPED_OPTIONS = array( 'siteurl', 'home', 'blog_public', 'cron', 'rewrite_rules', 'upload_path', 'upload_url_path', 'admin_email', 'new_admin_email', 'adminhash', 'db_version', 'initial_db_version', 'apg_multisite_staging', 'apg_multisite_hidden_clone', 'apg_multisite_staging_home', 'active_plugins', 'template', 'stylesheet', 'current_theme', 'recently_activated', 'uninstall_plugins', 'auto_update_plugins', 'auto_update_themes', 'fresh_site', 'WPLANG', 'user_roles', 'recovery_keys', 'recovery_mode_email_last_sent', 'https_detection_errors', 'wp_force_deactivated_plugins', 'finished_updating_comment_type', 'auto_core_update_notified', 'dismissed_update_core', 'theme_switched', 'apg_multisite_staging_products', 'apg_multisite_staging_lock', 'post_count', 'category_children', 'product_cat_children', 'nav_menu_children', 'wpoptimizing_pr_gen', 'wpoptimizing_scan_scheduled_reason', 'wpoptimizing_ttfb_stats' );

	/**
	 * Objects listed per batch.
	 */
	const BATCH = 200;

	/**
	 * Post types that do not take part.
	 *
	 * @return string[]
	 */
	public static function skipped_post_types() {
		/**
		 * Post types left out of a staging: never compared nor applied.
		 *
		 * @param string[] $types Post types.
		 */
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'apg_multisite_staging_skipped_post_types', self::SKIPPED_POST_TYPES ) ) ) );
	}

	/**
	 * Whether an option takes part.
	 *
	 * @param string $name Option name, without the table prefix where it carries it.
	 * @return bool
	 */
	public static function follows_option( $name ) {
		$name = (string) $name;
		if ( '' === $name || in_array( $name, self::SKIPPED_OPTIONS, true ) || in_array( $name, self::CHANGING_OPTIONS, true ) ) {
			return false;
		}
		// The hierarchy of the terms of each taxonomy, which WordPress builds by itself.
		if ( '_children' === substr( $name, -9 ) && taxonomy_exists( substr( $name, 0, -9 ) ) ) {
			return false;
		}
		// Caches and sessions only: unlike the journal, the settings of themes and SEO plugins
		// are what a staging is made for.
		foreach ( array( '_transient_', '_site_transient_', 'apg_multisite_', '_wc_session_', 'wc_session_', 'action_scheduler_', 'fusion_dynamic_css', 'elementor_css', '_elementor_assets', 'wc_remote_inbox', 'jetpack_sync_', 'apg_backup_', 'wpoptimizing_autoload_' ) as $start ) {
			if ( 0 === strpos( $name, $start ) ) {
				return false;
			}
		}

		/**
		 * Whether an option takes part in a staging: compared, and passed from one side to the
		 * other.
		 *
		 * @param bool   $follows Whether it takes part.
		 * @param string $name    Option name.
		 */
		return (bool) apply_filters( 'apg_multisite_staging_follows_option', true, $name );
	}

	/**
	 * Next batch of keys of a type, after a key.
	 *
	 * @param string     $type   term|post|option.
	 * @param string     $prefix Table prefix.
	 * @param string|int $after  Last key of the previous batch; '' for the first.
	 * @param int        $limit  Keys per batch.
	 * @return array Keys (IDs, or option names without the table prefix).
	 */
	public static function keys( $type, $prefix, $after = '', $limit = self::BATCH ) {
		global $wpdb;

		$limit = max( 1, (int) $limit );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Tables of a site or of its staging, by prefix; values prepared.
		switch ( $type ) {
			case 'term':
				return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM `{$prefix}terms` WHERE term_id > %d ORDER BY term_id LIMIT %d", (int) $after, $limit ) ) );

			case 'post':
				$types    = self::skipped_post_types();
				$statuses = self::SKIPPED_POST_STATUSES;
				$sql      = "SELECT ID FROM `{$prefix}posts` WHERE ID > %d AND post_type NOT IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status NOT IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY ID LIMIT %d';
				return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( (int) $after ), $types, $statuses, array( $limit ) ) ) ) );

			case 'option':
				$keys  = array();
				$after = (string) $after;
				// Options are walked by name; the ones left out are skipped without counting.
				do {
					$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM `{$prefix}options` WHERE option_name > %s ORDER BY option_name LIMIT %d", $after, $limit ) );
					foreach ( $names as $name ) {
						$after = (string) $name;
						$name  = self::option_name( $name, $prefix );
						if ( self::follows_option( $name ) ) {
							$keys[] = $name;
						}
					}
					$found = count( $keys );
					$read  = count( $names );
				} while ( $found < $limit && $read === $limit );
				// The last name read, even when it is left out, so the next batch goes on after it.
				$keys['__after'] = $after;
				return $keys;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		return array();
	}

	/**
	 * An option name without the table prefix it carries ({prefix}user_roles → user_roles).
	 *
	 * @param string $name   Option name as stored.
	 * @param string $prefix Table prefix.
	 * @return string
	 */
	public static function option_name( $name, $prefix ) {
		$name = (string) $name;
		return '' !== $prefix && 0 === strpos( $name, $prefix ) && 'user_roles' === substr( $name, strlen( $prefix ) ) ? 'user_roles' : $name;
	}

	/**
	 * Photos of a batch of keys of a type.
	 *
	 * @param APG_Multisite_Staging_Photo $camera Photographer of the side.
	 * @param string                      $type   term|post|option.
	 * @param array                       $keys   Keys.
	 * @param string                      $prefix Table prefix.
	 * @return array Key => photo.
	 */
	public static function photos( APG_Multisite_Staging_Photo $camera, $type, array $keys, $prefix ) {
		unset( $keys['__after'] );
		switch ( $type ) {
			case 'term':
				return $camera->terms( $keys, $prefix );
			case 'post':
				return $camera->posts( $keys, $prefix );
			case 'option':
				return $camera->options( $keys, $prefix );
		}
		return array();
	}

	/**
	 * Subtype of each key of a batch (post type, taxonomy), for the screens.
	 *
	 * @param string $type   term|post|option.
	 * @param array  $keys   Keys.
	 * @param string $prefix Table prefix.
	 * @return array Key => subtype.
	 */
	public static function subtypes( $type, array $keys, $prefix ) {
		global $wpdb;

		unset( $keys['__after'] );
		$ids = array_values( array_filter( array_map( 'intval', $keys ) ) );
		if ( ! $ids || 'option' === $type ) {
			return array();
		}
		$in = implode( ', ', $ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables by prefix; integer IDs.
		$rows = 'post' === $type
			? $wpdb->get_results( "SELECT ID AS k, post_type AS s FROM `{$prefix}posts` WHERE ID IN ({$in})" )
			: $wpdb->get_results( "SELECT term_id AS k, taxonomy AS s FROM `{$prefix}term_taxonomy` WHERE term_id IN ({$in})" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$subtypes = array();
		foreach ( (array) $rows as $row ) {
			$subtypes[ (string) $row->k ] = (string) $row->s;
		}

		return $subtypes;
	}

	/**
	 * Title of an object, for the screens.
	 *
	 * @param string $type   term|post|option.
	 * @param string $key    Key.
	 * @param string $prefix Table prefix.
	 * @return string
	 */
	public static function title( $type, $key, $prefix ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables by prefix; values prepared.
		switch ( $type ) {
			case 'post':
				return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM `{$prefix}posts` WHERE ID = %d", (int) $key ) );
			case 'term':
				return (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM `{$prefix}terms` WHERE term_id = %d", (int) $key ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (string) $key;
	}

	/**
	 * Tables of a prefix that do not belong to WordPress nor to the objects followed: tables of
	 * plugins, compared whole by their checksum.
	 *
	 * @param string $prefix Table prefix.
	 * @return string[] Suffixes (names without the prefix).
	 */
	public static function other_tables( $prefix ) {
		global $wpdb;

		$own    = array( 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'options', 'comments', 'commentmeta', 'links', 'users', 'usermeta', 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log', 'blog_versions' );
		$own    = array_merge( $own, APG_Multisite_Site_Cloner_Module::ORDER_TABLES, array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_logs', 'actionscheduler_groups', 'woocommerce_sessions', 'wc_reserved_stock', 'wc_rate_limits', 'woocommerce_log', 'woocommerce_payment_tokens', 'woocommerce_payment_tokenmeta', 'woocommerce_api_keys', 'wc_admin_notes', 'wc_admin_note_actions', 'wc_product_meta_lookup', 'wc_product_attributes_lookup', 'wc_category_lookup' ) );
		$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- List of tables.

		$others = array();
		foreach ( $tables as $table ) {
			$suffix = substr( (string) $table, strlen( $prefix ) );
			// Tables of other sites of the network (wp_2_…) and of the plugin itself stay out.
			if ( '' === $suffix || in_array( $suffix, $own, true ) || preg_match( '/^\d+_/', $suffix ) || 0 === strpos( $suffix, 'apg_multisite_' ) || 0 === strpos( $suffix, 'apgtmp_' ) || 0 === strpos( $suffix, 'apgold_' ) || 0 === strpos( $suffix, 'apgbak_' ) || 0 === strpos( $suffix, 'apgmsanon' ) ) {
				continue;
			}
			$others[] = $suffix;
		}
		sort( $others );

		return $others;
	}

	/**
	 * Checksum of each table of a list, to know later whether it changed.
	 *
	 * @param string   $prefix   Table prefix.
	 * @param string[] $suffixes Table names without the prefix.
	 * @return array Suffix => checksum ('' when the table does not exist).
	 */
	public static function checksums( $prefix, array $suffixes ) {
		global $wpdb;

		$sums = array();
		foreach ( $suffixes as $suffix ) {
			$table = $prefix . $suffix;
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) || ! APG_Multisite_Clone_Jobs::table_exists( $table ) ) {
				$sums[ $suffix ] = '';
				continue;
			}
			$row             = $wpdb->get_row( "CHECKSUM TABLE `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name validated above.
			$sums[ $suffix ] = isset( $row['Checksum'] ) ? (string) $row['Checksum'] : '';
		}

		return $sums;
	}

	/**
	 * Value of an option, read straight from the table of a side.
	 *
	 * @param string $prefix Table prefix.
	 * @param string $name   Option name.
	 * @return mixed
	 */
	public static function raw_option( $prefix, $name ) {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$prefix}options` WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Options of a side, by prefix.
		return null === $value ? null : self::plain( $value );
	}

	/**
	 * A stored value opened without creating objects: values of the other side are data, never
	 * code. An object comes back as __PHP_Incomplete_Class, which serializes again unchanged.
	 *
	 * @param mixed $value Value as stored.
	 * @return mixed
	 */
	public static function plain( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}
		$opened = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Without classes, so nothing is instantiated; a broken value stays as text.
		return false === $opened && 'b:0;' !== trim( $value ) ? $value : $opened;
	}
}
