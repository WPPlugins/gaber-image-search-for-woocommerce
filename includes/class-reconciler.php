<?php
/**
 * Reconciler: compares the images each product should have indexed with the stored rows.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 *
 * @package ImgSearch
 */

namespace ImgSearch;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which product images need embedding.
 */
final class Reconciler {

	/** Image size sent to the browser for embedding (decision 1). */
	const IMAGE_SIZE = 'woocommerce_single';

	/** Product types that are indexed. */
	const PRODUCT_TYPES = array( 'simple', 'variable' );

	/**
	 * Per-request cache of wanted images.
	 *
	 * @var array<int, array>
	 */
	private static $wanted_cache = array();

	/**
	 * Reconcile the next batch of products after the cursor.
	 *
	 * Scans every published product (so products that changed type also get their rows
	 * removed). When the scan reaches the end, rows of deleted or unpublished products
	 * are removed too.
	 *
	 * @param int $cursor Last product ID already scanned.
	 * @param int $batch  Number of products to scan.
	 * @return array{tasks:array, next_cursor:int, done:bool, scanned:int, scan_total:int}
	 */
	public static function next_batch( $cursor, $batch ) {
		global $wpdb;

		$cursor = absint( $cursor );
		$batch  = max( 1, absint( $batch ) );

		$ids = array_map(
			'absint',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s AND ID > %d ORDER BY ID ASC LIMIT %d",
					'product',
					'publish',
					$cursor,
					$batch
				)
			)
		);

		$stored  = DB::get_signatures( $ids );
		$tasks   = array();
		$deleted = 0;

		foreach ( $ids as $product_id ) {
			$wanted = self::wanted_images( $product_id );
			$have   = isset( $stored[ $product_id ] ) ? $stored[ $product_id ] : array();

			foreach ( $wanted as $attachment_id => $image ) {
				if ( ! isset( $have[ $attachment_id ] ) || $have[ $attachment_id ] !== $image['sig'] ) {
					$tasks[] = array(
						'product_id'    => $product_id,
						'attachment_id' => $attachment_id,
						'url'           => $image['url'],
						'sig'           => $image['sig'],
					);
				}
			}

			foreach ( array_keys( $have ) as $attachment_id ) {
				if ( ! isset( $wanted[ $attachment_id ] ) ) {
					$deleted += DB::delete_image( $product_id, $attachment_id );
				}
			}
		}

		$done        = count( $ids ) < $batch;
		$next_cursor = $ids ? (int) end( $ids ) : $cursor;

		if ( $done ) {
			$deleted += DB::delete_orphans();
		}
		if ( $deleted > 0 ) {
			DB::bump_version();
		}

		return array(
			'tasks'       => $tasks,
			'next_cursor' => $next_cursor,
			'done'        => $done,
			'scanned'     => $done ? self::count_published_products() : self::count_published_products( $next_cursor ),
			'scan_total'  => self::count_published_products(),
		);
	}

	/**
	 * Images that should be indexed for a product: featured first, then gallery,
	 * limited to the `images_per_product` setting.
	 *
	 * @param int $product_id Product ID.
	 * @return array<int, array{url:string, sig:string}> attachment_id => image data. Empty if the product is not indexable.
	 */
	public static function wanted_images( $product_id ) {
		$product_id = absint( $product_id );
		if ( isset( self::$wanted_cache[ $product_id ] ) ) {
			return self::$wanted_cache[ $product_id ];
		}

		$out     = array();
		$product = $product_id ? wc_get_product( $product_id ) : false;

		if ( $product && 'publish' === $product->get_status() && $product->is_type( self::PRODUCT_TYPES ) ) {
			$limit = (int) Settings::value( 'images_per_product' );
			$ids   = array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() );
			$ids   = array_unique( array_filter( array_map( 'absint', $ids ) ) );

			foreach ( $ids as $attachment_id ) {
				if ( count( $out ) >= $limit ) {
					break;
				}
				if ( ! wp_attachment_is_image( $attachment_id ) ) {
					continue;
				}
				$url = wp_get_attachment_image_url( $attachment_id, self::IMAGE_SIZE );
				if ( ! $url ) {
					continue;
				}
				$out[ $attachment_id ] = array(
					'url' => $url,
					'sig' => self::signature( $attachment_id ),
				);
			}
		}

		self::$wanted_cache[ $product_id ] = $out;
		return $out;
	}

	/**
	 * Change signature of an attachment (decision 6).
	 *
	 * Changes when the attachment is modified, its file path changes, or the file used
	 * for embedding is replaced on disk under the same name.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string 32-char md5, or empty string if the attachment does not exist.
	 */
	public static function signature( $attachment_id ) {
		$post = get_post( $attachment_id );
		if ( ! $post ) {
			return '';
		}

		$meta = wp_get_attachment_metadata( $attachment_id );
		$file = is_array( $meta ) && ! empty( $meta['file'] ) ? (string) $meta['file'] : (string) get_post_meta( $attachment_id, '_wp_attached_file', true );

		$mtime   = 0;
		$size    = image_get_intermediate_size( $attachment_id, self::IMAGE_SIZE );
		$uploads = wp_get_upload_dir();
		if ( is_array( $size ) && ! empty( $size['path'] ) ) {
			$path = trailingslashit( $uploads['basedir'] ) . $size['path'];
			if ( file_exists( $path ) ) {
				$mtime = (int) filemtime( $path );
			}
		}
		if ( ! $mtime ) {
			$original = get_attached_file( $attachment_id );
			if ( $original && file_exists( $original ) ) {
				$mtime = (int) filemtime( $original );
			}
		}

		return md5( $attachment_id . '|' . $post->post_modified_gmt . '|' . $file . '|' . $mtime );
	}

	/**
	 * Check that a submitted vector belongs to an image the server currently wants.
	 *
	 * @param int    $product_id    Product ID.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $sig           Signature the client received with the task.
	 * @return true|WP_Error
	 */
	public static function check_item( $product_id, $attachment_id, $sig ) {
		$wanted = self::wanted_images( $product_id );

		if ( ! $wanted ) {
			return new WP_Error( 'imgsearch_invalid_product', __( 'The product does not exist or is not indexable.', 'gaber-image-search-for-woocommerce' ) );
		}
		if ( ! isset( $wanted[ $attachment_id ] ) ) {
			return new WP_Error( 'imgsearch_invalid_image', __( 'The image is not one of the product\'s indexed images.', 'gaber-image-search-for-woocommerce' ) );
		}
		if ( ! hash_equals( $wanted[ $attachment_id ]['sig'], (string) $sig ) ) {
			return new WP_Error( 'imgsearch_stale_sig', __( 'The image changed since the task was created. Run the indexer again.', 'gaber-image-search-for-woocommerce' ) );
		}
		return true;
	}

	/**
	 * Published simple and variable products (the "total" shown in the admin).
	 *
	 * @return int
	 */
	public static function count_indexable_products() {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				WHERE p.post_type = %s AND p.post_status = %s AND t.slug IN (%s, %s)",
				'product_type',
				'product',
				'publish',
				'simple',
				'variable'
			)
		);
	}

	/**
	 * Published products of any type, optionally only up to a product ID (scan progress).
	 *
	 * @param int $up_to_id Count only IDs <= this value; 0 counts all.
	 * @return int
	 */
	public static function count_published_products( $up_to_id = 0 ) {
		global $wpdb;
		$up_to_id = absint( $up_to_id );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s AND ( %d = 0 OR ID <= %d )",
				'product',
				'publish',
				$up_to_id,
				$up_to_id
			)
		);
	}

	/**
	 * Clear the per-request cache (used after settings change and in tests).
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$wanted_cache = array();
	}
}
