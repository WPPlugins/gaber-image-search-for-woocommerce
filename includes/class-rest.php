<?php
/**
 * REST API routes (namespace imgsearch/v1).
 *
 * @package ImgSearch
 */

namespace ImgSearch;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and handles the REST routes.
 */
final class REST {

	const NAMESPACE_V1 = 'imgsearch/v1';

	/** Maximum items accepted by /index/save. */
	const MAX_SAVE_ITEMS = 50;

	/** Maximum products scanned per /index/next call. */
	const MAX_BATCH = 100;

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'require_table' ), 10, 3 );
	}

	/**
	 * Answer this plugin's routes with a clear error while the database table is missing,
	 * instead of running queries against it. Runs after the permission checks passed.
	 *
	 * @param mixed           $result  Dispatch result so far (null to run the callback).
	 * @param WP_REST_Request $request Request.
	 * @param string          $route   Matched route.
	 * @return mixed
	 */
	public static function require_table( $result, $request, $route ) {
		if ( null !== $result || 0 !== strpos( $route, '/' . self::NAMESPACE_V1 . '/' ) || DB::is_ready() ) {
			return $result;
		}
		return new WP_Error(
			'imgsearch_not_ready',
			__( 'Image search is temporarily unavailable.', 'gaber-image-search-for-woocommerce' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Register all routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/index/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'index_status' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/index/next',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'index_next' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'cursor' => array(
						'description'       => __( 'Last product ID already scanned.', 'gaber-image-search-for-woocommerce' ),
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					),
					'batch'  => array(
						'description'       => __( 'Number of products to scan.', 'gaber-image-search-for-woocommerce' ),
						'type'              => 'integer',
						'default'           => 50,
						'minimum'           => 1,
						'maximum'           => self::MAX_BATCH,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/index/save',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'index_save' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'items' => array(
						'description'       => __( 'Embedded images to store.', 'gaber-image-search-for-woocommerce' ),
						'type'              => 'array',
						'required'          => true,
						'validate_callback' => array( __CLASS__, 'validate_items' ),
						'sanitize_callback' => array( __CLASS__, 'sanitize_items' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/index/reset',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'index_reset' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/search',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'search' ),
				// Public by design: the request only carries an image vector.
				'permission_callback' => '__return_true',
				'args'                => array(
					'vector'  => array(
						'description'       => __( 'Image vector (512 numbers).', 'gaber-image-search-for-woocommerce' ),
						'type'              => 'array',
						'required'          => true,
						'validate_callback' => array( __CLASS__, 'validate_vector' ),
						'sanitize_callback' => array( DB::class, 'validate_vector' ),
					),
					'limit'   => array(
						'description'       => __( 'Number of results (clamped to 1-48).', 'gaber-image-search-for-woocommerce' ),
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( Frontend::class, 'clamp_limit' ),
					),
					'columns' => array(
						'description'       => __( 'Columns of the results grid (clamped to 1-6).', 'gaber-image-search-for-woocommerce' ),
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( Frontend::class, 'clamp_columns' ),
					),
				),
			)
		);
	}

	/**
	 * Validate a vector argument.
	 *
	 * @param mixed $value Raw value.
	 * @return true|WP_Error
	 */
	public static function validate_vector( $value ) {
		$vector = DB::validate_vector( $value );
		return is_wp_error( $vector ) ? $vector : true;
	}

	/**
	 * Permission check for admin routes.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_woocommerce' );
	}

	/*
	 * ------------------------------------------------------------------
	 * Validation
	 * ------------------------------------------------------------------
	 */

	/**
	 * Validate the /index/save items. Checks sizes before doing per-value work.
	 *
	 * @param mixed $items Raw items.
	 * @return true|WP_Error
	 */
	public static function validate_items( $items ) {
		if ( ! is_array( $items ) || ! $items ) {
			return new WP_Error( 'imgsearch_invalid_items', __( 'Items must be a non-empty array.', 'gaber-image-search-for-woocommerce' ), array( 'status' => 400 ) );
		}
		if ( count( $items ) > self::MAX_SAVE_ITEMS ) {
			return new WP_Error(
				'imgsearch_too_many_items',
				/* translators: %d: maximum number of items. */
				sprintf( __( 'At most %d items can be saved per request.', 'gaber-image-search-for-woocommerce' ), self::MAX_SAVE_ITEMS ),
				array( 'status' => 400 )
			);
		}

		foreach ( $items as $index => $item ) {
			$error = self::validate_item( $item );
			if ( is_wp_error( $error ) ) {
				return new WP_Error(
					$error->get_error_code(),
					/* translators: 1: item position, 2: error message. */
					sprintf( __( 'Item %1$d: %2$s', 'gaber-image-search-for-woocommerce' ), (int) $index, $error->get_error_message() ),
					array( 'status' => 400 )
				);
			}
		}
		return true;
	}

	/**
	 * Validate one save item.
	 *
	 * @param mixed $item Raw item.
	 * @return true|WP_Error
	 */
	private static function validate_item( $item ) {
		if ( ! is_array( $item ) ) {
			return new WP_Error( 'imgsearch_invalid_item', __( 'each item must be an object.', 'gaber-image-search-for-woocommerce' ) );
		}
		foreach ( array( 'product_id', 'attachment_id' ) as $key ) {
			if ( ! isset( $item[ $key ] ) || ! is_numeric( $item[ $key ] ) || (int) $item[ $key ] <= 0 ) {
				/* translators: %s: field name. */
				return new WP_Error( 'imgsearch_invalid_item', sprintf( __( '%s must be a positive integer.', 'gaber-image-search-for-woocommerce' ), $key ) );
			}
		}
		if ( ! isset( $item['sig'] ) || ! is_string( $item['sig'] ) || ! preg_match( '/^[a-f0-9]{32}$/', $item['sig'] ) ) {
			return new WP_Error( 'imgsearch_invalid_item', __( 'sig must be a 32-character hex string.', 'gaber-image-search-for-woocommerce' ) );
		}
		$vector = DB::validate_vector( isset( $item['vector'] ) ? $item['vector'] : null );
		return is_wp_error( $vector ) ? $vector : true;
	}

	/**
	 * Sanitize validated /index/save items (normalizes vectors).
	 *
	 * @param array $items Validated items.
	 * @return array<int, array{product_id:int, attachment_id:int, sig:string, vector:float[]}>
	 */
	public static function sanitize_items( $items ) {
		$out = array();
		foreach ( (array) $items as $item ) {
			$out[] = array(
				'product_id'    => absint( $item['product_id'] ),
				'attachment_id' => absint( $item['attachment_id'] ),
				'sig'           => (string) $item['sig'],
				'vector'        => DB::validate_vector( $item['vector'] ),
			);
		}
		return $out;
	}

	/*
	 * ------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------
	 */

	/**
	 * GET /index/status
	 *
	 * @return WP_REST_Response
	 */
	public static function index_status() {
		$updated = DB::last_updated();
		return rest_ensure_response(
			array(
				'total_products'   => Reconciler::count_indexable_products(),
				'indexed_products' => DB::count_products(),
				'indexed_images'   => DB::count_images(),
				'version'          => DB::get_version(),
				'last_updated'     => $updated ? gmdate( 'c', $updated ) : null,
				'model'            => DB::MODEL,
			)
		);
	}

	/**
	 * POST /index/next
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function index_next( WP_REST_Request $request ) {
		return rest_ensure_response(
			Reconciler::next_batch( (int) $request['cursor'], (int) $request['batch'] )
		);
	}

	/**
	 * POST /index/save
	 *
	 * Valid items are saved; items for unknown products, unwanted images or stale
	 * signatures are skipped and reported in `rejected`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function index_save( WP_REST_Request $request ) {
		$saved    = 0;
		$rejected = array();

		foreach ( (array) $request['items'] as $item ) {
			$check = Reconciler::check_item( $item['product_id'], $item['attachment_id'], $item['sig'] );
			if ( true === $check && DB::upsert( $item['product_id'], $item['attachment_id'], $item['sig'], $item['vector'] ) ) {
				++$saved;
				continue;
			}
			$rejected[] = array(
				'product_id'    => $item['product_id'],
				'attachment_id' => $item['attachment_id'],
				'code'          => is_wp_error( $check ) ? $check->get_error_code() : 'imgsearch_db_error',
				'message'       => is_wp_error( $check ) ? $check->get_error_message() : __( 'The vector could not be saved.', 'gaber-image-search-for-woocommerce' ),
			);
		}

		if ( $saved > 0 ) {
			DB::bump_version();
		}

		return rest_ensure_response(
			array(
				'saved'    => $saved,
				'rejected' => $rejected,
			)
		);
	}

	/**
	 * POST /index/reset
	 *
	 * @return WP_REST_Response
	 */
	public static function index_reset() {
		DB::delete_all();
		Matrix::delete_files();
		Matrix::regenerate_key();
		DB::bump_version();

		return rest_ensure_response( array( 'reset' => true ) );
	}

	/**
	 * POST /search
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function search( WP_REST_Request $request ) {
		$started = microtime( true );

		$limit   = Frontend::clamp_limit( $request['limit'] );
		$columns = Frontend::clamp_columns( $request['columns'] );
		$found   = Frontend::find_products( $request['vector'], $limit );
		$ranked  = microtime( true );
		$html    = Frontend::render_results( $found['ids'], $columns );
		$done    = microtime( true );

		$data = array(
			'ids'  => $found['ids'],
			'html' => $html,
		);

		if ( Frontend::debug_allowed() ) {
			$data['scores']    = (object) $found['scores'];
			$data['matches']   = (object) Frontend::matched_images( $request['vector'], $found['ids'] );
			$data['threshold'] = array(
				'min_score'  => $found['min_score'],
				'hidden'     => $found['below'],
				'best_below' => $found['best_below'],
			);
			$data['timing']    = array(
				'rank_ms'   => round( ( $ranked - $started ) * 1000, 1 ),
				'render_ms' => round( ( $done - $ranked ) * 1000, 1 ),
				'products'  => $found['ranked'],
			);
		}

		/**
		 * Whether to write search timing to the PHP error log. Off by default; for diagnosing slow searches.
		 *
		 * @param bool $log Log the timing.
		 */
		if ( apply_filters( 'imgsearch_log_search_timing', false ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in diagnostics via the imgsearch_log_search_timing filter.
			error_log(
				sprintf(
					'[imgsearch] search: %d products ranked in %.1f ms, %d results rendered in %.1f ms',
					$found['ranked'],
					( $ranked - $started ) * 1000,
					count( $found['ids'] ),
					( $done - $ranked ) * 1000
				)
			);
		}

		$response = rest_ensure_response( $data );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
