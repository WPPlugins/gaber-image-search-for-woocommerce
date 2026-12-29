<?php
/**
 * Product sync hooks (spec 6.4).
 *
 * Product saves need no hook: the reconcile scan picks up new and changed images.
 * Deleting or trashing a product removes its vectors immediately, so it disappears
 * from search results without waiting for the next indexing run.
 *
 * @package ImgSearch
 */

namespace ImgSearch;

defined( 'ABSPATH' ) || exit;

/**
 * Removes vectors of deleted and trashed products.
 */
final class Hooks {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'before_delete_post', array( __CLASS__, 'remove_product' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'remove_product' ) );
	}

	/**
	 * Delete a product's rows and bump the index version if anything was removed.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function remove_product( $post_id ) {
		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		if ( DB::delete_product( (int) $post_id ) > 0 ) {
			DB::bump_version();
		}
	}
}
