<?php
/**
 * Reading and writing of tar archives, the container of the packages.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A tar archive (POSIX ustar, with pax headers for long names and big files) written and read
 * entry by entry.
 *
 * Tar is the container of the packages because an entry can be added at the end of the archive
 * without touching what is already written: a package of several gigabytes is built across many
 * requests, each one appending its entries, where a ZIP would be rewritten whole every time it is
 * closed. And any system opens it, without this plugin.
 */
final class APG_Multisite_Tar {

	/**
	 * Size of a block of the archive.
	 */
	const BLOCK = 512;

	/**
	 * Biggest size the ustar header holds (eleven octal digits); bigger files carry a pax header.
	 */
	const MAX_USTAR_SIZE = 8589934591;

	/**
	 * Appends a file of the disk as an entry.
	 *
	 * @param resource $handle Archive, open for writing at its end.
	 * @param string   $name   Name of the entry.
	 * @param string   $path   File.
	 * @return bool
	 */
	public static function add_file( $handle, $name, $path ) {
		$size   = filesize( $path );
		$source = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streamed into the archive.
		if ( false === $size || ! $source ) {
			return false;
		}
		$ok = self::write_header( $handle, $name, (int) $size, (int) filemtime( $path ) );
		if ( $ok ) {
			$copied = stream_copy_to_stream( $source, $handle );
			$ok     = (int) $copied === (int) $size && self::pad( $handle, (int) $size );
		}
		fclose( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.

		return $ok;
	}

	/**
	 * Appends a text or binary value as an entry.
	 *
	 * @param resource $handle Archive, open for writing at its end.
	 * @param string   $name   Name of the entry.
	 * @param string   $data   Content.
	 * @return bool
	 */
	public static function add_string( $handle, $name, $data ) {
		$size = strlen( $data );

		return self::write_header( $handle, $name, $size, time() ) && fwrite( $handle, $data ) === $size && self::pad( $handle, $size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Archive of the plugin.
	}

	/**
	 * Ends the archive: two empty blocks.
	 *
	 * @param resource $handle Archive, open for writing at its end.
	 * @return bool
	 */
	public static function close( $handle ) {
		return fwrite( $handle, str_repeat( "\0", self::BLOCK * 2 ) ) === self::BLOCK * 2; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Archive of the plugin.
	}

	/**
	 * Reads the entry that starts at a position of the archive.
	 *
	 * @param resource $handle Archive, open for reading.
	 * @param int      $offset Position of the header of the entry.
	 * @return array|null|WP_Error name, size, type ('file', 'dir' or 'other'), data (position of
	 *                            its content) and next (position of the next entry); null at the
	 *                            end of the archive.
	 */
	public static function entry( $handle, $offset ) {
		$extended = array();
		while ( true ) {
			if ( 0 !== fseek( $handle, $offset ) ) {
				return null;
			}
			$header = fread( $handle, self::BLOCK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Archive being read.
			if ( false === $header || strlen( $header ) < self::BLOCK || str_repeat( "\0", self::BLOCK ) === $header ) {
				return null;
			}
			if ( ! self::valid_checksum( $header ) ) {
				return new WP_Error( 'tar', __( 'The package is damaged: one of its entries does not pass its check.', 'apg-multisite-suite' ) );
			}

			$type = substr( $header, 156, 1 );
			$size = isset( $extended['size'] ) ? (int) $extended['size'] : self::octal( substr( $header, 124, 12 ) );
			// A pax size that is not a plain number would send the reading backwards for ever.
			if ( $size < 0 || ( isset( $extended['size'] ) && ! ctype_digit( (string) $extended['size'] ) ) ) {
				return new WP_Error( 'tar', __( 'The package is damaged: one of its entries does not pass its check.', 'apg-multisite-suite' ) );
			}
			// Folders, links and devices have no content, whatever size some archivers write.
			if ( in_array( $type, array( '1', '2', '3', '4', '5', '6' ), true ) ) {
				$size = 0;
			}
			$data = $offset + self::BLOCK;
			$next = $data + self::padded( $size );

			// A pax header (x, or g for every entry) or a GNU long name (L): it describes the next
			// entry, which is read with it.
			if ( 'x' === $type || 'g' === $type || 'L' === $type ) {
				if ( $size > MB_IN_BYTES ) {
					return new WP_Error( 'tar', __( 'The package is damaged: one of its entries does not pass its check.', 'apg-multisite-suite' ) );
				}
				$content = $size ? (string) fread( $handle, $size ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Archive being read.
				if ( 'L' === $type ) {
					$extended['path'] = rtrim( $content, "\0" );
				} elseif ( 'x' === $type ) {
					$extended = array_merge( $extended, self::pax_records( $content ) );
				}
				$offset = $next;
				continue;
			}

			$name = rtrim( substr( $header, 0, 100 ), "\0" );
			if ( "ustar\0" === substr( $header, 257, 6 ) || 'ustar ' === substr( $header, 257, 6 ) ) {
				$prefix = rtrim( substr( $header, 345, 155 ), "\0" );
				$name   = '' !== $prefix ? $prefix . '/' . $name : $name;
			}
			if ( isset( $extended['path'] ) ) {
				$name = $extended['path'];
			}

			if ( '0' === $type || "\0" === $type || '7' === $type ) {
				$kind = 'file';
			} elseif ( '5' === $type ) {
				$kind = 'dir';
			} else {
				$kind = 'other';
			}

			return array(
				'name' => $name,
				'size' => $size,
				'type' => $kind,
				'data' => $data,
				'next' => $next,
			);
		}
	}

	/**
	 * Reads the content of an entry that fits in memory.
	 *
	 * @param resource $handle Archive, open for reading.
	 * @param array    $entry  Entry (see entry()).
	 * @return string|false
	 */
	public static function read( $handle, array $entry ) {
		if ( 0 !== fseek( $handle, $entry['data'] ) ) {
			return false;
		}
		if ( 0 === (int) $entry['size'] ) {
			return '';
		}
		$data = fread( $handle, (int) $entry['size'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Archive being read.

		return false !== $data && strlen( $data ) === (int) $entry['size'] ? $data : false;
	}

	/**
	 * Copies the content of an entry to a file of the disk.
	 *
	 * @param resource $handle Archive, open for reading.
	 * @param array    $entry  Entry (see entry()).
	 * @param string   $path   File to write.
	 * @return bool
	 */
	public static function extract( $handle, array $entry, $path ) {
		if ( 0 !== fseek( $handle, $entry['data'] ) ) {
			return false;
		}
		$target = fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streamed out of the archive.
		if ( ! $target ) {
			return false;
		}
		$copied = (int) $entry['size'] ? stream_copy_to_stream( $handle, $target, (int) $entry['size'] ) : 0;
		fclose( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.

		return (int) $copied === (int) $entry['size'];
	}

	/**
	 * Writes the header of an entry, with a pax header before it when the name or the size do
	 * not fit in the ustar one.
	 *
	 * @param resource $handle Archive.
	 * @param string   $name   Name of the entry.
	 * @param int      $size   Size of its content.
	 * @param int      $mtime  Modification time.
	 * @return bool
	 */
	private static function write_header( $handle, $name, $size, $mtime ) {
		$records = '';
		$short   = $name;
		if ( strlen( $name ) > 100 ) {
			$records .= self::pax_record( 'path', $name );
			// What tools without pax read: the end of the name, inside the 100 bytes.
			$short = 'PaxHeaders/' . substr( md5( $name ), 0, 16 ) . '/' . substr( basename( $name ), -60 );
		}
		if ( $size > self::MAX_USTAR_SIZE ) {
			$records .= self::pax_record( 'size', (string) $size );
		}
		if ( '' !== $records ) {
			$pax = self::header( 'PaxHeaders/' . substr( md5( $name ), 0, 16 ), strlen( $records ), $mtime, 'x' );
			if ( fwrite( $handle, $pax . $records ) !== strlen( $pax . $records ) || ! self::pad( $handle, strlen( $records ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Archive of the plugin.
				return false;
			}
		}
		$header = self::header( $short, min( $size, self::MAX_USTAR_SIZE ), $mtime, '0' );

		return fwrite( $handle, $header ) === self::BLOCK; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Archive of the plugin.
	}

	/**
	 * A ustar header.
	 *
	 * @param string $name  Name, 100 bytes at most.
	 * @param int    $size  Size.
	 * @param int    $mtime Modification time.
	 * @param string $type  Type flag.
	 * @return string
	 */
	private static function header( $name, $size, $mtime, $type ) {
		$header  = str_pad( substr( $name, 0, 100 ), 100, "\0" );
		$header .= sprintf( '%07o', 0644 ) . "\0";
		$header .= sprintf( '%07o', 0 ) . "\0";
		$header .= sprintf( '%07o', 0 ) . "\0";
		$header .= sprintf( '%011o', $size ) . "\0";
		$header .= sprintf( '%011o', max( 0, $mtime ) ) . "\0";
		$header .= str_repeat( ' ', 8 );
		$header .= $type;
		$header .= str_repeat( "\0", 100 );
		$header .= "ustar\0" . '00';
		$header .= str_repeat( "\0", 32 + 32 + 8 + 8 + 155 + 12 );

		$sum = 0;
		for ( $i = 0; $i < self::BLOCK; $i++ ) {
			$sum += ord( $header[ $i ] );
		}

		return substr_replace( $header, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}

	/**
	 * Whether the checksum of a header is right.
	 *
	 * @param string $header Header.
	 * @return bool
	 */
	private static function valid_checksum( $header ) {
		$stored = self::octal( substr( $header, 148, 8 ) );
		$blank  = substr_replace( $header, str_repeat( ' ', 8 ), 148, 8 );
		$sum    = 0;
		for ( $i = 0; $i < self::BLOCK; $i++ ) {
			$sum += ord( $blank[ $i ] );
		}

		return $sum === $stored;
	}

	/**
	 * A number written in octal in a header.
	 *
	 * @param string $field Field.
	 * @return int
	 */
	private static function octal( $field ) {
		// Base 256 (GNU, also APG Backup Suite): the high bit of the first byte set, then the number
		// in big-endian binary. It holds sizes beyond the 8 GB of eleven octal digits.
		if ( '' !== $field && ( ord( $field[0] ) & 0x80 ) ) {
			$number = ord( $field[0] ) & 0x7f;
			for ( $i = 1, $length = strlen( $field ); $i < $length; $i++ ) {
				$number = $number * 256 + ord( $field[ $i ] );
			}
			return $number > PHP_INT_MAX ? 0 : (int) $number;
		}
		$field = trim( $field, " \0" );

		// A field that is not octal (a file that is not a tar) reads as nothing, without warnings.
		return '' === $field || ! preg_match( '/^[0-7]+$/', $field ) ? 0 : (int) octdec( $field );
	}

	/**
	 * A pax record: "length key=value\n", where the length counts itself.
	 *
	 * @param string $key   Key.
	 * @param string $value Value.
	 * @return string
	 */
	private static function pax_record( $key, $value ) {
		$body        = ' ' . $key . '=' . $value . "\n";
		$body_length = strlen( $body );
		$length      = $body_length + 1;
		// The length counts its own digits: one more digit can make it one longer.
		while ( strlen( (string) $length ) + $body_length !== $length ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- The size of the number changes in the loop.
			++$length;
		}

		return $length . $body;
	}

	/**
	 * The records of a pax header.
	 *
	 * @param string $content Content of the header.
	 * @return array Key => value.
	 */
	private static function pax_records( $content ) {
		$records  = array();
		$position = 0;
		$total    = strlen( $content );
		while ( $position < $total ) {
			$space = strpos( $content, ' ', $position );
			if ( false === $space ) {
				break;
			}
			$length = (int) substr( $content, $position, $space - $position );
			if ( $length <= 0 ) {
				break;
			}
			$record = substr( $content, $space + 1, $length - ( $space - $position ) - 2 );
			$equal  = strpos( $record, '=' );
			if ( false !== $equal ) {
				$records[ substr( $record, 0, $equal ) ] = substr( $record, $equal + 1 );
			}
			$position += $length;
		}

		return $records;
	}

	/**
	 * Fills the last block of an entry.
	 *
	 * @param resource $handle Archive.
	 * @param int      $size   Size of the content written.
	 * @return bool
	 */
	private static function pad( $handle, $size ) {
		$rest = self::padded( $size ) - $size;

		return 0 === $rest || fwrite( $handle, str_repeat( "\0", $rest ) ) === $rest; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Archive of the plugin.
	}

	/**
	 * Size taken by a content, in whole blocks.
	 *
	 * @param int $size Size.
	 * @return int
	 */
	private static function padded( $size ) {
		return (int) ( ceil( $size / self::BLOCK ) * self::BLOCK );
	}
}
