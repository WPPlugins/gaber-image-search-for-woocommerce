<?php
/**
 * Vector table: schema, CRUD and vector packing.
 *
 * Direct queries are required because this plugin owns a custom table; every query
 * that includes a value uses $wpdb->prepare(). The table name comes from $wpdb->prefix
 * and cannot be a placeholder on WordPress < 6.2 (no %i support).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 *
 * @package ImgSearch
 */

namespace ImgSearch;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for image vectors.
 */
final class DB {

	/** Vector dimension (CLIP ViT-B/32). */
	const DIM = 512;

	/** Bytes per packed vector (512 x float32). */
	const VECTOR_BYTES = 2048;

	/** Model identifier stored with each row. */
	const MODEL = 'clip-b32-q8';

	/** Schema version, bump when the CREATE TABLE statement changes. */
	const SCHEMA_VERSION = '1';

	const SCHEMA_OPTION = 'imgsearch_db_version';

	const VERSION_OPTION = 'imgsearch_index_version';

	const UPDATED_OPTION = 'imgsearch_last_updated';

	/** Transient that spaces out retries after a failed table creation. */
	const RETRY_TRANSIENT = 'imgsearch_db_retry';

	/** Seconds between table creation retries. */
	const RETRY_DELAY = 300;

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'imgsearch_vectors';
	}

	/**
	 * Create or update the table with dbDelta.
	 *
	 * The schema version is recorded only after the table is confirmed to exist, so a
	 * failed creation (for example missing CREATE privileges) is retried later.
	 *
	 * @return bool True when the table exists afterwards.
	 */
	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL,
  attachment_id bigint(20) unsigned NOT NULL,
  sig char(32) NOT NULL,
  vector blob NOT NULL,
  model varchar(40) NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY product_attachment (product_id,attachment_id),
  KEY product_id (product_id)
) {$charset};";

		// Never print database errors (for example during activation).
		$suppress = $wpdb->suppress_errors( true );
		dbDelta( $sql );
		$exists = self::table_exists();
		$wpdb->suppress_errors( $suppress );

		if ( ! $exists ) {
			delete_option( self::SCHEMA_OPTION );
			set_transient( self::RETRY_TRANSIENT, 1, self::RETRY_DELAY );
			return false;
		}

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
		delete_transient( self::RETRY_TRANSIENT );
		return true;
	}

	/**
	 * Whether the vectors table exists in the database.
	 *
	 * @return bool
	 */
	public static function table_exists() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check, must not be cached.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return $found === $table;
	}

	/**
	 * Whether the table was created and verified (cheap: reads an autoloaded option).
	 *
	 * @return bool
	 */
	public static function is_ready() {
		return get_option( self::SCHEMA_OPTION ) === self::SCHEMA_VERSION;
	}

	/**
	 * Create or update the table when the stored schema version is outdated or missing.
	 * After a failed attempt, retries at most every RETRY_DELAY seconds.
	 *
	 * @return bool True when the table is ready.
	 */
	public static function maybe_upgrade() {
		if ( self::is_ready() ) {
			return true;
		}
		if ( get_transient( self::RETRY_TRANSIENT ) ) {
			return false;
		}
		return self::create_table();
	}

	/*
	 * ------------------------------------------------------------------
	 * Vectors
	 * ------------------------------------------------------------------
	 */

	/**
	 * Validate a vector and return it L2-normalized.
	 *
	 * Checks the length first so oversized input is rejected before any per-item work.
	 *
	 * @param mixed $value Candidate vector.
	 * @return float[]|WP_Error 512 floats with unit length, or an error (status 400).
	 */
	public static function validate_vector( $value ) {
		if ( ! is_array( $value ) ) {
			return self::vector_error( __( 'The vector must be an array of numbers.', 'gaber-image-search-for-woocommerce' ) );
		}
		if ( count( $value ) !== self::DIM ) {
			return self::vector_error(
				/* translators: %d: required number of values. */
				sprintf( __( 'The vector must contain exactly %d numbers.', 'gaber-image-search-for-woocommerce' ), self::DIM )
			);
		}

		$out = array();
		$sum = 0.0;
		foreach ( $value as $item ) {
			if ( ! is_int( $item ) && ! is_float( $item ) ) {
				return self::vector_error( __( 'The vector contains a value that is not a number.', 'gaber-image-search-for-woocommerce' ) );
			}
			$float = (float) $item;
			if ( ! is_finite( $float ) ) {
				return self::vector_error( __( 'The vector contains a value that is not finite.', 'gaber-image-search-for-woocommerce' ) );
			}
			$out[] = $float;
			$sum  += $float * $float;
		}

		if ( ! is_finite( $sum ) || $sum <= 0.0 ) {
			return self::vector_error( __( 'The vector has zero or invalid length.', 'gaber-image-search-for-woocommerce' ) );
		}

		$norm = sqrt( $sum );
		foreach ( $out as $i => $float ) {
			$out[ $i ] = $float / $norm;
		}
		return $out;
	}

	/**
	 * Build a vector validation error.
	 *
	 * @param string $message Message.
	 * @return WP_Error
	 */
	private static function vector_error( $message ) {
		return new WP_Error( 'imgsearch_invalid_vector', $message, array( 'status' => 400 ) );
	}

	/**
	 * Pack floats as little-endian float32 (portable across machines).
	 *
	 * @param float[] $vector 512 floats.
	 * @return string 2048 bytes.
	 */
	public static function pack_vector( array $vector ) {
		return pack( 'g*', ...array_values( $vector ) );
	}

	/**
	 * Unpack a stored vector.
	 *
	 * @param mixed $blob Packed vector.
	 * @return float[]|null 512 floats, or null if the blob is malformed.
	 */
	public static function unpack_vector( $blob ) {
		if ( ! is_string( $blob ) || strlen( $blob ) !== self::VECTOR_BYTES ) {
			return null;
		}
		return array_values( unpack( 'g' . self::DIM, $blob ) );
	}

	/*
	 * ------------------------------------------------------------------
	 * Rows
	 * ------------------------------------------------------------------
	 */

	/**
	 * Stored signatures for a list of products.
	 *
	 * @param int[] $product_ids Product IDs.
	 * @return array<int, array<int, string>> product_id => [ attachment_id => sig ].
	 */
	public static function get_signatures( array $product_ids ) {
		global $wpdb;

		$product_ids = array_values( array_filter( array_map( 'absint', $product_ids ) ) );
		if ( ! $product_ids ) {
			return array();
		}

		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );

		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built above, one %d per ID.
			$wpdb->prepare( "SELECT product_id, attachment_id, sig FROM {$table} WHERE product_id IN ({$placeholders})", $product_ids )
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->product_id ][ (int) $row->attachment_id ] = (string) $row->sig;
		}
		return $out;
	}

	/**
	 * Stored vectors of a few products (used for the debug "matched image" details).
	 *
	 * @param int[] $product_ids Product IDs.
	 * @return array<int, array{product_id:int, attachment_id:int, vector:float[]}>
	 */
	public static function get_vectors( array $product_ids ) {
		global $wpdb;

		$product_ids = array_values( array_filter( array_map( 'absint', $product_ids ) ) );
		if ( ! $product_ids ) {
			return array();
		}

		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );

		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built above, one %d per ID.
			$wpdb->prepare( "SELECT product_id, attachment_id, vector FROM {$table} WHERE product_id IN ({$placeholders})", $product_ids )
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$vector = self::unpack_vector( $row->vector );
			if ( $vector ) {
				$out[] = array(
					'product_id'    => (int) $row->product_id,
					'attachment_id' => (int) $row->attachment_id,
					'vector'        => $vector,
				);
			}
		}
		return $out;
	}

	/**
	 * Insert or replace the vector of one product image.
	 *
	 * The vector is sent as hex and stored with UNHEX() so binary data never passes
	 * through the connection character set.
	 *
	 * @param int     $product_id    Product ID.
	 * @param int     $attachment_id Attachment ID.
	 * @param string  $sig           Image signature.
	 * @param float[] $vector        Normalized vector.
	 * @return bool
	 */
	public static function upsert( $product_id, $attachment_id, $sig, array $vector ) {
		global $wpdb;
		$table = self::table();

		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (product_id, attachment_id, sig, vector, model, updated_at)
				VALUES (%d, %d, %s, UNHEX(%s), %s, %s)
				ON DUPLICATE KEY UPDATE sig = VALUES(sig), vector = VALUES(vector), model = VALUES(model), updated_at = VALUES(updated_at)",
				$product_id,
				$attachment_id,
				$sig,
				bin2hex( self::pack_vector( $vector ) ),
				self::MODEL,
				current_time( 'mysql', true )
			)
		);
		return false !== $result;
	}

	/**
	 * Delete one product image row.
	 *
	 * @param int $product_id    Product ID.
	 * @param int $attachment_id Attachment ID.
	 * @return int Rows deleted.
	 */
	public static function delete_image( $product_id, $attachment_id ) {
		global $wpdb;
		return (int) $wpdb->delete(
			self::table(),
			array(
				'product_id'    => $product_id,
				'attachment_id' => $attachment_id,
			),
			array( '%d', '%d' )
		);
	}

	/**
	 * Delete all rows of a product.
	 *
	 * @param int $product_id Product ID.
	 * @return int Rows deleted.
	 */
	public static function delete_product( $product_id ) {
		global $wpdb;
		return (int) $wpdb->delete( self::table(), array( 'product_id' => $product_id ), array( '%d' ) );
	}

	/**
	 * Delete rows whose product no longer exists or is no longer a published product.
	 *
	 * @return int Rows deleted.
	 */
	public static function delete_orphans() {
		global $wpdb;
		$table = self::table();

		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE v FROM {$table} v
				LEFT JOIN {$wpdb->posts} p ON p.ID = v.product_id
				WHERE p.ID IS NULL OR p.post_type <> %s OR p.post_status <> %s",
				'product',
				'publish'
			)
		);
		return (int) $result;
	}

	/**
	 * Remove all rows. Uses DELETE rather than TRUNCATE, which needs the DROP privilege
	 * on some hosts.
	 *
	 * @return void
	 */
	public static function delete_all() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( "DELETE FROM {$table}" );
	}

	/**
	 * Number of stored image vectors.
	 *
	 * @return int
	 */
	public static function count_images() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Number of products with at least one stored vector.
	 *
	 * @return int
	 */
	public static function count_products() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT product_id) FROM {$table}" );
	}

	/*
	 * ------------------------------------------------------------------
	 * Index version
	 * ------------------------------------------------------------------
	 */

	/**
	 * Current index version.
	 *
	 * @return int
	 */
	public static function get_version() {
		return max( 1, (int) get_option( self::VERSION_OPTION, 1 ) );
	}

	/**
	 * Increment the index version (invalidates the matrix file) and record the time.
	 *
	 * @return int New version.
	 */
	public static function bump_version() {
		$version = self::get_version() + 1;
		update_option( self::VERSION_OPTION, $version );
		update_option( self::UPDATED_OPTION, time(), false );
		return $version;
	}

	/**
	 * Unix time of the last index change, or 0 if never.
	 *
	 * @return int
	 */
	public static function last_updated() {
		return (int) get_option( self::UPDATED_OPTION, 0 );
	}
}
