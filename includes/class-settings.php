<?php
/**
 * Plugin settings: defaults, reading and sanitizing.
 *
 * @package ImgSearch
 */

namespace ImgSearch;

defined( 'ABSPATH' ) || exit;

/**
 * Access to the `imgsearch_settings` option.
 */
final class Settings {

	const OPTION = 'imgsearch_settings';

	const MAX_IMAGES_PER_PRODUCT = 10;

	const MAX_RESULTS = 48;

	/** Highest allowed minimum score. */
	const MAX_MIN_SCORE = 0.99;

	/**
	 * Default settings.
	 *
	 * @return array{images_per_product:int,results_limit:int,min_score:float,debug_scores:bool}
	 */
	public static function defaults() {
		return array(
			'images_per_product' => 3,
			'results_limit'      => 12,
			'min_score'          => 0.9,
			'debug_scores'       => false,
		);
	}

	/**
	 * Current settings, merged with defaults and sanitized.
	 *
	 * @return array{images_per_product:int,results_limit:int,min_score:float,debug_scores:bool}
	 */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return self::sanitize( wp_parse_args( $stored, self::defaults() ) );
	}

	/**
	 * Get a single setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function value( $key ) {
		$settings = self::get();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Sanitize a settings array (also used as the Settings API sanitize callback).
	 *
	 * @param mixed $input Raw input.
	 * @return array{images_per_product:int,results_limit:int,min_score:float,debug_scores:bool}
	 */
	public static function sanitize( $input ) {
		$defaults = self::defaults();
		$input    = is_array( $input ) ? $input : array();

		$images = isset( $input['images_per_product'] ) ? absint( $input['images_per_product'] ) : $defaults['images_per_product'];
		$limit  = isset( $input['results_limit'] ) ? absint( $input['results_limit'] ) : $defaults['results_limit'];
		$min    = isset( $input['min_score'] ) && is_numeric( $input['min_score'] ) ? (float) $input['min_score'] : $defaults['min_score'];

		return array(
			'images_per_product' => max( 1, min( self::MAX_IMAGES_PER_PRODUCT, $images ) ),
			'results_limit'      => max( 1, min( self::MAX_RESULTS, $limit ) ),
			'min_score'          => round( max( 0.0, min( self::MAX_MIN_SCORE, $min ) ), 2 ),
			'debug_scores'       => ! empty( $input['debug_scores'] ),
		);
	}
}
