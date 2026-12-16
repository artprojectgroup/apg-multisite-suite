<?php
/**
 * Equivalent media items across sites.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds, or creates, the attachment of another site that stands for a given attachment, so a
 * cloned post keeps its featured image, gallery and inline images.
 *
 * With media sharing on, the equivalent is the linked copy the Media module manages (one file on
 * disk). Otherwise the file and its image sizes are copied to the uploads folder of the target.
 */
final class APG_Multisite_Media_Mapper {

	/**
	 * Equivalents resolved in this request: "source:id:target" => attachment ID.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Returns the attachment of the target site equivalent to an attachment of the source site.
	 *
	 * @param int  $source_blog   Site of the attachment.
	 * @param int  $attachment_id Attachment ID.
	 * @param int  $target_blog   Site where the equivalent is wanted.
	 * @param bool $create        Whether to create the equivalent when there is none.
	 * @return int Attachment ID on the target site, 0 when there is none.
	 */
	public static function get_equivalent( $source_blog, $attachment_id, $target_blog, $create = true ) {
		$source_blog   = (int) $source_blog;
		$attachment_id = (int) $attachment_id;
		$target_blog   = (int) $target_blog;

		if ( ! $attachment_id || $source_blog === $target_blog ) {
			return $attachment_id;
		}

		$key = $source_blog . ':' . $attachment_id . ':' . $target_blog;
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}

		// Find the original of the attachment: the attachment itself, or the one it was copied from.
		switch_to_blog( $source_blog );
		$exists   = 'attachment' === get_post_type( $attachment_id );
		$origin   = $exists ? get_post_meta( $attachment_id, 'apg_multisite_media_original_file', true ) : '';
		$orig_blg = $source_blog;
		$orig_id  = $attachment_id;
		if ( is_array( $origin ) && ! empty( $origin ) ) {
			$orig_blg = (int) key( $origin );
			$orig_id  = (int) current( $origin );
		}
		restore_current_blog();

		if ( ! $exists ) {
			self::$cache[ $key ] = 0;
			return 0;
		}

		if ( $orig_blg === $target_blog ) {
			self::$cache[ $key ] = self::attachment_exists( $target_blog, $orig_id ) ? $orig_id : 0;
			return self::$cache[ $key ];
		}

		// The original knows its copies.
		switch_to_blog( $orig_blg );
		$copies = get_post_meta( $orig_id, 'apg_multisite_media_replication_info', true );
		restore_current_blog();

		if ( is_array( $copies ) && isset( $copies[ $target_blog ] ) && self::attachment_exists( $target_blog, (int) $copies[ $target_blog ] ) ) {
			self::$cache[ $key ] = (int) $copies[ $target_blog ];
			return self::$cache[ $key ];
		}

		if ( ! $create ) {
			return 0;
		}

		$linked = APG_Multisite_Media_Module::is_sharing() && self::attachment_exists( $orig_blg, $orig_id );
		$new_id = $linked ? self::create_linked_copy( $orig_blg, $orig_id, $target_blog ) : self::create_file_copy( $source_blog, $attachment_id, $target_blog );

		// The copy is attached to the translation of the post its source is attached to.
		if ( $new_id ) {
			if ( $linked ) {
				APG_Multisite_Media_Parents::sync_copy( $orig_blg, $orig_id, $target_blog, $new_id );
			} else {
				APG_Multisite_Media_Parents::sync_copy( $source_blog, $attachment_id, $target_blog, $new_id );
			}
		}

		self::$cache[ $key ] = $new_id;

		return $new_id;
	}

	/**
	 * Points the background images of a block content, or of the JSON of the global styles, to
	 * their equivalents on the target site: "backgroundImage":{"url":…,"id":N} in the style of any
	 * block and in theme.json data. The ID gets its equivalent and the address follows it; an
	 * image without an equivalent is left as it was.
	 *
	 * @param string $content     Block markup or JSON.
	 * @param int    $source_blog Source site.
	 * @param int    $target_blog Target site.
	 * @param bool   $create      Whether to create the equivalents that do not exist yet.
	 * @return string
	 */
	public static function map_background_images( $content, $source_blog, $target_blog, $create = true ) {
		$content = (string) $content;
		if ( false === strpos( $content, '"backgroundImage"' ) || (int) $source_blog === (int) $target_blog ) {
			return $content;
		}

		return (string) preg_replace_callback(
			'/"backgroundImage":\{([^{}]*)\}/',
			function ( $found ) use ( $source_blog, $target_blog, $create ) {
				if ( ! preg_match( '/"id":(\d+)/', $found[1], $id ) ) {
					return $found[0];
				}
				$mapped = self::get_equivalent( (int) $source_blog, (int) $id[1], (int) $target_blog, $create );
				if ( ! $mapped || (int) $mapped === (int) $id[1] ) {
					return $found[0];
				}
				$inner = preg_replace( '/"id":\d+/', '"id":' . (int) $mapped, $found[1], 1 );

				switch_to_blog( (int) $target_blog );
				$url = (string) wp_get_attachment_url( (int) $mapped );
				restore_current_blog();
				if ( '' !== $url ) {
					$inner = preg_replace_callback(
						'/"url":"((?:[^"\\\\]|\\\\.)*)"/',
						function ( $old ) use ( $url ) {
							// JSON written with its slashes escaped keeps them so.
							$new = false !== strpos( $old[1], '\\/' ) ? str_replace( '/', '\\/', $url ) : $url;
							return '"url":"' . $new . '"';
						},
						$inner,
						1
					);
				}

				return '"backgroundImage":{' . $inner . '}';
			},
			$content
		);
	}

	/**
	 * IDs of the background images of a block content or of theme.json data.
	 *
	 * @param string $content Block markup or JSON.
	 * @return int[]
	 */
	public static function background_image_ids( $content ) {
		$ids = array();
		if ( preg_match_all( '/"backgroundImage":\{[^{}]*?"id":(\d+)/', (string) $content, $found ) ) {
			$ids = array_map( 'intval', $found[1] );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Whether an attachment exists on a site.
	 *
	 * @param int $blog_id       Site ID.
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private static function attachment_exists( $blog_id, $attachment_id ) {
		switch_to_blog( (int) $blog_id );
		$exists = 'attachment' === get_post_type( (int) $attachment_id );
		restore_current_blog();
		return $exists;
	}

	/**
	 * Reads what a copy needs from the source attachment.
	 *
	 * @param int $blog_id       Site of the attachment.
	 * @param int $attachment_id Attachment ID.
	 * @return array|null
	 */
	private static function read_attachment( $blog_id, $attachment_id ) {
		switch_to_blog( (int) $blog_id );

		$post = get_post( (int) $attachment_id );
		$data = null;

		if ( $post instanceof WP_Post ) {
			$data = array(
				'post'     => $post,
				'file'     => (string) get_attached_file( $post->ID ),
				'metadata' => wp_get_attachment_metadata( $post->ID ),
				'alt'      => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			);
		}

		restore_current_blog();

		return ( $data && '' !== $data['file'] ) ? $data : null;
	}

	/**
	 * Builds the post data of a copy, slashed as wp_insert_attachment() expects it: a backslash
	 * in a text is not lost.
	 *
	 * @param WP_Post $post Source attachment.
	 * @return array
	 */
	private static function copy_args( WP_Post $post ) {
		return array(
			'post_mime_type' => $post->post_mime_type,
			'post_title'     => wp_slash( $post->post_title ),
			'post_excerpt'   => wp_slash( $post->post_excerpt ),
			'post_content'   => wp_slash( $post->post_content ),
			'post_status'    => 'inherit',
			'post_parent'    => 0,
		);
	}

	/**
	 * Creates a linked copy (same file on disk) on the target site and registers it with the
	 * original, exactly as the Media module does when it replicates.
	 *
	 * @param int $orig_blog   Site of the original.
	 * @param int $orig_id     Original attachment.
	 * @param int $target_blog Target site.
	 * @return int
	 */
	private static function create_linked_copy( $orig_blog, $orig_id, $target_blog ) {
		// Under the lock of the group, like every other change of its list of copies.
		if ( ! APG_Multisite_Media_Module::lock_group( $orig_blog, $orig_id ) ) {
			return 0;
		}
		$new_id = self::create_linked_copy_locked( $orig_blog, $orig_id, $target_blog );
		APG_Multisite_Media_Module::unlock_group( $orig_blog, $orig_id );

		return $new_id;
	}

	/**
	 * Creates a linked copy, once the lock of the group is taken.
	 *
	 * @param int $orig_blog   Site of the original.
	 * @param int $orig_id     Original attachment.
	 * @param int $target_blog Target site.
	 * @return int
	 */
	private static function create_linked_copy_locked( $orig_blog, $orig_id, $target_blog ) {
		$data = self::read_attachment( $orig_blog, $orig_id );
		if ( ! $data ) {
			return 0;
		}

		// Another request may have made it while this one waited for the lock.
		switch_to_blog( (int) $orig_blog );
		$known = get_post_meta( $orig_id, 'apg_multisite_media_replication_info', true );
		restore_current_blog();
		if ( is_array( $known ) && ! empty( $known[ (int) $target_blog ] ) && self::attachment_exists( $target_blog, $known[ (int) $target_blog ] ) ) {
			return (int) $known[ (int) $target_blog ];
		}

		$engine = APG_Multisite_Media_Replicator_Engine::instance();
		$engine->pause();

		switch_to_blog( $target_blog );

		$args         = self::copy_args( $data['post'] );
		$args['guid'] = str_replace( get_site_url( $orig_blog ), get_site_url( $target_blog ), $data['post']->guid );
		$new_id       = wp_insert_attachment( $args, $data['file'], 0, true );

		if ( ! is_wp_error( $new_id ) && $new_id ) {
			$metadata = $data['metadata'];
			if ( is_array( $metadata ) && isset( $metadata['file'] ) ) {
				$metadata['file'] = _wp_relative_upload_path( $data['file'] );
			}
			if ( is_array( $metadata ) ) {
				wp_update_attachment_metadata( $new_id, $metadata );
			}
			if ( '' !== $data['alt'] ) {
				update_post_meta( $new_id, '_wp_attachment_image_alt', wp_slash( $data['alt'] ) );
			}
			update_post_meta( $new_id, 'apg_multisite_media_original_file', array( (int) $orig_blog => (int) $orig_id ) );
		}

		restore_current_blog();

		if ( is_wp_error( $new_id ) || ! $new_id ) {
			$engine->resume();
			return 0;
		}

		switch_to_blog( $orig_blog );
		$copies = get_post_meta( $orig_id, 'apg_multisite_media_replication_info', true );
		$copies = is_array( $copies ) ? $copies : array();

		$copies[ (int) $target_blog ] = (int) $new_id;
		update_post_meta( $orig_id, 'apg_multisite_media_replication_info', $copies );
		restore_current_blog();

		$engine->resume();

		return (int) $new_id;
	}

	/**
	 * Whether a file is really inside the uploads of a site (its own folder or the shared one),
	 * once links are resolved.
	 *
	 * @param int    $site_id Site.
	 * @param string $file    Absolute path; it may not exist yet.
	 * @return bool
	 */
	private static function in_uploads( $site_id, $file ) {
		$media = APG_Multisite::instance()->get_module( 'media' );
		if ( $media instanceof APG_Multisite_Media_Module ) {
			$roots = array_values( $media->get_folders( $site_id ) );
		} else {
			switch_to_blog( (int) $site_id );
			$uploads = wp_upload_dir( null, false );
			restore_current_blog();
			$roots = array( untrailingslashit( $uploads['basedir'] ) );
		}
		$real = realpath( $file );
		$real = false !== $real ? $real : realpath( dirname( $file ) ) . DIRECTORY_SEPARATOR . wp_basename( $file );
		foreach ( $roots as $root ) {
			$root = realpath( $root );
			if ( false !== $root && 0 === strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Copies the file and its image sizes to the uploads folder of the target site and creates an
	 * independent attachment for them.
	 *
	 * @param int $source_blog   Site of the attachment.
	 * @param int $attachment_id Attachment ID.
	 * @param int $target_blog   Target site.
	 * @return int
	 */
	private static function create_file_copy( $source_blog, $attachment_id, $target_blog ) {
		$data = self::read_attachment( $source_blog, $attachment_id );
		if ( ! $data || ! file_exists( $data['file'] ) || is_link( $data['file'] ) || ! self::in_uploads( $source_blog, $data['file'] ) ) {
			return 0;
		}

		$metadata = is_array( $data['metadata'] ) ? $data['metadata'] : array();
		$relative = isset( $metadata['file'] ) ? (string) $metadata['file'] : basename( $data['file'] );
		$subdir   = trim( dirname( $relative ), './' );

		$engine = APG_Multisite_Media_Replicator_Engine::instance();
		$engine->pause();

		switch_to_blog( $target_blog );

		$uploads = wp_upload_dir( '' !== $subdir && preg_match( '#^\d{4}/\d{2}$#', $subdir ) ? $subdir : null );
		$new_id  = 0;

		if ( empty( $uploads['error'] ) && wp_mkdir_p( $uploads['path'] ) ) {
			$filename = wp_unique_filename( $uploads['path'], basename( $data['file'] ) );
			$target   = trailingslashit( $uploads['path'] ) . $filename;

			$real = realpath( $uploads['path'] );
			if ( false === $real || ! self::in_uploads( $target_blog, $real . '/' . $filename ) ) {
				$target = '';
			}

			if ( '' !== $target && copy( $data['file'], $target ) ) {
				$source_dir = dirname( $data['file'] );

				// Every size keeps its file name when the main file did and each one is copied, or is
				// already there with the same content; otherwise the sizes are made again from the
				// copied file, so the copy never shows the thumbnail of another image.
				$same = basename( $data['file'] ) === $filename && ! empty( $metadata['sizes'] );
				foreach ( $same ? (array) $metadata['sizes'] : array() as $size ) {
					// A size is a file name next to the main file, never a path.
					$size_file = ! empty( $size['file'] ) ? wp_basename( (string) $size['file'] ) : '';
					$from_size = $source_dir . '/' . $size_file;
					$to_size   = $uploads['path'] . '/' . $size_file;
					if ( '' === $size_file || ! is_file( $from_size ) || is_link( $from_size ) ) {
						$same = false;
						break;
					}
					if ( file_exists( $to_size ) ? md5_file( $to_size ) !== md5_file( $from_size ) : ! copy( $from_size, $to_size ) ) {
						$same = false;
						break;
					}
				}
				// The original of a scaled image too, with the same checks; without it, the copy
				// does not name a file it does not have.
				if ( $same && ! empty( $metadata['original_image'] ) ) {
					$original  = wp_basename( (string) $metadata['original_image'] );
					$from_orig = $source_dir . '/' . $original;
					$to_orig   = $uploads['path'] . '/' . $original;
					$copied    = is_file( $from_orig ) && ! is_link( $from_orig ) && ( file_exists( $to_orig ) ? md5_file( $to_orig ) === md5_file( $from_orig ) : copy( $from_orig, $to_orig ) );
					if ( ! $copied ) {
						unset( $metadata['original_image'] );
					}
				}
				if ( $same ) {
					$metadata['file'] = _wp_relative_upload_path( $target );
				} else {
					$metadata = null;
				}

				$args         = self::copy_args( $data['post'] );
				$args['guid'] = $uploads['url'] . '/' . $filename;
				$new_id       = wp_insert_attachment( $args, $target, 0, true );

				if ( is_wp_error( $new_id ) ) {
					$new_id = 0;
				} else {
					if ( null === $metadata ) {
						require_once ABSPATH . 'wp-admin/includes/image.php';
						$metadata = wp_generate_attachment_metadata( $new_id, $target );
					}
					wp_update_attachment_metadata( $new_id, $metadata );
					if ( '' !== $data['alt'] ) {
						update_post_meta( $new_id, '_wp_attachment_image_alt', wp_slash( $data['alt'] ) );
					}
				}
			}
		}

		restore_current_blog();
		$engine->resume();

		return (int) $new_id;
	}
}
