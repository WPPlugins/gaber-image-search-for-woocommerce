<?php
/**
 * Binary matrix file: build and streaming similarity search (spec 9.1, 9.2).
 *
 * File format: repeated records of uint32 product_id (little-endian, pack 'V') followed
 * by 512 float32 (little-endian, pack 'g') = 2052 bytes per record. No header.
 *
 * The plugin reads and writes these files with fopen/fread/fwrite: WP_Filesystem cannot
 * stream binary data and may require FTP credentials during a front-end request.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
 * phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread
 * phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
 * phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose
 * phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 *
 * @package ImgSearch
 */

namespace ImgSearch;

defined( 'ABSPATH' ) || exit;

/**
 * Matrix file storage and search.
 */
final class Matrix {

	const DIR_NAME = 'imgsearch';

	const KEY_OPTION = 'imgsearch_matrix_key';

	const LOCK_TRANSIENT = 'imgsearch_matrix_lock';

	/** Seconds a build lock is held at most. */
	const LOCK_SECONDS = 120;

	/** Bytes per record: uint32 product ID + 512 float32. */
	const RECORD_BYTES = 2052;

	/** Records read per chunk while searching. */
	const READ_CHUNK = 500;

	/** Rows read per query while building or scanning the table. */
	const DB_CHUNK = 1000;

	/*
	 * ------------------------------------------------------------------
	 * Storage folder and key
	 * ------------------------------------------------------------------
	 */

	/**
	 * Absolute path of the storage folder (no trailing slash).
	 *
	 * @return string
	 */
	public static function dir() {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( $uploads['basedir'] ) . self::DIR_NAME;
	}

	/**
	 * Random key used in matrix file names so they cannot be guessed. Created if missing.
	 *
	 * @return string
	 */
	public static function key() {
		$key = get_option( self::KEY_OPTION );
		if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9]{16}$/', $key ) ) {
			$key = self::regenerate_key();
		}
		return $key;
	}

	/**
	 * Replace the file name key.
	 *
	 * @return string New key.
	 */
	public static function regenerate_key() {
		$key = wp_generate_password( 16, false, false );
		update_option( self::KEY_OPTION, $key, false );
		return $key;
	}

	/**
	 * Create the storage folder with index.php and .htaccess protection.
	 *
	 * @return bool True if the folder exists and is writable.
	 */
	public static function ensure_dir() {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$files = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "# Deny direct access to Image Search data files.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- See file header.
			}
		}

		return wp_is_writable( $dir );
	}

	/**
	 * Path of the matrix file for an index version.
	 *
	 * @param int $version Index version.
	 * @return string
	 */
	public static function path( $version ) {
		return self::dir() . '/matrix-' . absint( $version ) . '-' . self::key() . '.bin';
	}

	/*
	 * ------------------------------------------------------------------
	 * Build
	 * ------------------------------------------------------------------
	 */

	/**
	 * Matrix file for the current index version, built if missing.
	 *
	 * @return string|null Path, or null if the file is not available (another request is
	 *                     building it, or the folder is not writable). The caller then
	 *                     falls back to a database scan.
	 */
	public static function current_file() {
		$path = self::path( DB::get_version() );
		if ( is_readable( $path ) ) {
			return $path;
		}

		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			return null;
		}
		set_transient( self::LOCK_TRANSIENT, 1, self::LOCK_SECONDS );

		try {
			return self::build( $path ) ? $path : null;
		} finally {
			delete_transient( self::LOCK_TRANSIENT );
		}
	}

	/**
	 * Write the matrix file from the table: temp file, then atomic rename.
	 *
	 * @param string $path Target path.
	 * @return bool
	 */
	public static function build( $path ) {
		global $wpdb;

		if ( ! self::ensure_dir() ) {
			return false;
		}

		$temp   = substr( $path, 0, -4 ) . '-' . wp_generate_password( 8, false, false ) . '.tmp';
		$handle = fopen( $temp, 'wb' );
		if ( ! $handle ) {
			return false;
		}

		$table   = DB::table();
		$last_id = 0;
		$ok      = true;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT id, product_id, vector FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $last_id, self::DB_CHUNK )
			);

			$fetched = count( (array) $rows );
			$buffer  = '';
			foreach ( (array) $rows as $row ) {
				$last_id = (int) $row->id;
				if ( is_string( $row->vector ) && strlen( $row->vector ) === DB::VECTOR_BYTES ) {
					$buffer .= pack( 'V', (int) $row->product_id ) . $row->vector;
				}
			}
			if ( '' !== $buffer && false === fwrite( $handle, $buffer ) ) {
				$ok = false;
				break;
			}
		} while ( self::DB_CHUNK === $fetched );

		fclose( $handle );

		if ( ! $ok || ! rename( $temp, $path ) ) {
			wp_delete_file( $temp );
			return false;
		}

		self::delete_files( $path );
		return true;
	}

	/*
	 * ------------------------------------------------------------------
	 * Search
	 * ------------------------------------------------------------------
	 */

	/**
	 * Best score per product for a query vector, highest first.
	 *
	 * @param float[] $query Normalized query vector (512 floats).
	 * @return array<int, float> product_id => score, sorted descending.
	 */
	public static function rank( array $query ) {
		$path   = self::current_file();
		$scores = $path ? self::scan_file( $path, $query ) : self::scan_table( $query );
		arsort( $scores, SORT_NUMERIC );
		return $scores;
	}

	/**
	 * Stream a matrix file and keep the best dot product per product.
	 *
	 * @param string  $path  Matrix file.
	 * @param float[] $query Normalized query vector.
	 * @return array<int, float> product_id => best score (unsorted).
	 */
	public static function scan_file( $path, array $query ) {
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return self::scan_table( $query );
		}

		$q    = self::one_based( $query );
		$best = array();
		$size = self::RECORD_BYTES * self::READ_CHUNK;

		while ( ! feof( $handle ) ) {
			$chunk = self::read_bytes( $handle, $size );
			$count = intdiv( strlen( $chunk ), self::RECORD_BYTES );

			for ( $r = 0; $r < $count; $r++ ) {
				$start      = $r * self::RECORD_BYTES;
				$product_id = unpack( 'V', $chunk, $start )[1];
				$floats     = unpack( 'g512', $chunk, $start + 4 );

				$score = 0.0;
				foreach ( $floats as $i => $value ) {
					$score += $value * $q[ $i ];
				}
				if ( ! isset( $best[ $product_id ] ) || $score > $best[ $product_id ] ) {
					$best[ $product_id ] = $score;
				}
			}
		}
		fclose( $handle );

		return $best;
	}

	/**
	 * Slower fallback: scan the table directly (used while the file is being built).
	 *
	 * @param float[] $query Normalized query vector.
	 * @return array<int, float> product_id => best score (unsorted).
	 */
	public static function scan_table( array $query ) {
		global $wpdb;

		$table   = DB::table();
		$q       = self::one_based( $query );
		$best    = array();
		$last_id = 0;

		do {
			$rows    = $wpdb->get_results(
				$wpdb->prepare( "SELECT id, product_id, vector FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $last_id, self::DB_CHUNK )
			);
			$fetched = count( (array) $rows );
			foreach ( (array) $rows as $row ) {
				$last_id = (int) $row->id;
				if ( ! is_string( $row->vector ) || strlen( $row->vector ) !== DB::VECTOR_BYTES ) {
					continue;
				}
				$score = 0.0;
				foreach ( unpack( 'g512', $row->vector ) as $i => $value ) {
					$score += $value * $q[ $i ];
				}
				$product_id = (int) $row->product_id;
				if ( ! isset( $best[ $product_id ] ) || $score > $best[ $product_id ] ) {
					$best[ $product_id ] = $score;
				}
			}
		} while ( self::DB_CHUNK === $fetched );

		return $best;
	}

	/**
	 * Re-key a vector from 1 so it lines up with unpack() output without index math.
	 *
	 * @param float[] $vector Vector.
	 * @return array<int, float>
	 */
	private static function one_based( array $vector ) {
		return array_combine( range( 1, count( $vector ) ), array_values( $vector ) );
	}

	/**
	 * Read up to $length bytes (fread may return less on some streams).
	 *
	 * @param resource $handle File handle.
	 * @param int      $length Bytes wanted.
	 * @return string
	 */
	private static function read_bytes( $handle, $length ) {
		$data = '';
		$have = 0;
		while ( $have < $length && ! feof( $handle ) ) {
			$part = fread( $handle, $length - $have );
			if ( false === $part || '' === $part ) {
				break;
			}
			$data .= $part;
			$have += strlen( $part );
		}
		return $data;
	}

	/*
	 * ------------------------------------------------------------------
	 * Cleanup
	 * ------------------------------------------------------------------
	 */

	/**
	 * Delete matrix files (built and temporary), optionally keeping one.
	 *
	 * @param string $keep Path to keep, or empty to delete all.
	 * @return void
	 */
	public static function delete_files( $keep = '' ) {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$paths = array_merge(
			(array) glob( $dir . '/matrix-*.bin' ),
			(array) glob( $dir . '/matrix-*.tmp' )
		);
		foreach ( array_filter( $paths ) as $path ) {
			if ( $path === $keep ) {
				continue;
			}
			// A temp file of a build running in another request is younger than the lock.
			if ( '' !== $keep && '.tmp' === substr( $path, -4 ) && filemtime( $path ) > time() - self::LOCK_SECONDS ) {
				continue;
			}
			wp_delete_file( $path );
		}
	}

	/**
	 * Delete the storage folder entirely (used on uninstall).
	 *
	 * @return void
	 */
	public static function delete_dir() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		self::delete_files();
		wp_delete_file( $dir . '/index.php' );
		wp_delete_file( $dir . '/.htaccess' );

		// Only remove the folder if nothing else was put in it.
		$left = scandir( $dir );
		if ( is_array( $left ) && count( $left ) <= 2 ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- See file header.
		}
	}
}
