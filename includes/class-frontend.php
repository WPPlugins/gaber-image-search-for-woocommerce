<?php
/**
 * Frontend: [imgsearch] shortcode, assets, result filtering and rendering.
 *
 * @package ImgSearch
 */

namespace ImgSearch;

use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Shortcode and search results.
 */
final class Frontend {

	const SHORTCODE = 'imgsearch';

	const SCRIPT_HANDLE = 'imgsearch-search-ui';

	const STYLE_HANDLE = 'imgsearch-search';

	const DEFAULT_COLUMNS = 4;

	const MAX_COLUMNS = 6;

	/** Largest photo accepted in the browser (10 MB). */
	const MAX_UPLOAD_BYTES = 10485760;

	/** Catalog visibility values shown in image search results (decision 5). */
	const VISIBLE = array( 'visible', 'search' );

	/**
	 * Number of shortcodes rendered on this page (for unique element IDs).
	 *
	 * @var int
	 */
	private static $instances = 0;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/**
	 * Register (not enqueue) the assets. The script is enqueued by the shortcode, so it is
	 * only loaded on pages that use it. The style is enqueued early when the current post
	 * contains the shortcode, to avoid unstyled content.
	 *
	 * Safe to call more than once: block themes render the page content (and so the
	 * shortcode) before wp_enqueue_scripts fires, so the shortcode registers the assets
	 * itself in that case.
	 *
	 * @return void
	 */
	public static function register_assets() {
		if ( ! wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			self::register_handles();
		}

		$post = get_post();
		if ( is_singular() && $post && has_shortcode( $post->post_content, self::SHORTCODE ) ) {
			wp_enqueue_style( self::STYLE_HANDLE );
		}
	}

	/**
	 * Register the style and the module script with its configuration.
	 *
	 * @return void
	 */
	private static function register_handles() {
		wp_register_style( self::STYLE_HANDLE, IMGSEARCH_URL . 'assets/css/search.css', array(), IMGSEARCH_VERSION );

		wp_register_script(
			self::SCRIPT_HANDLE,
			IMGSEARCH_URL . 'assets/js/search-ui.js',
			array( 'wp-i18n' ),
			IMGSEARCH_VERSION,
			true
		);
		Plugin::mark_module( self::SCRIPT_HANDLE );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'gaber-image-search-for-woocommerce' );

		$config = array(
			'searchUrl'   => esc_url_raw( rest_url( REST::NAMESPACE_V1 . '/search' ) ),
			'embedderUrl' => Plugin::embedder_url(),
			'maxBytes'    => self::MAX_UPLOAD_BYTES,
			'types'       => array( 'image/jpeg', 'image/png', 'image/webp' ),
		);
		// Decision 4: a nonce is only printed for logged-in users, never into pages a
		// page cache may serve to visitors.
		if ( is_user_logged_in() ) {
			$config['nonce'] = wp_create_nonce( 'wp_rest' );
		}
		// Debug "Detected in your photo" labels: logged-in administrators only.
		if ( self::debug_allowed() ) {
			$config['debugLabels'] = self::debug_labels();
		}
		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.imgsearchConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Whether the current user gets debug output (scores, matched images, detected labels).
	 *
	 * @return bool
	 */
	public static function debug_allowed() {
		return (bool) Settings::value( 'debug_scores' ) && current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Word lists used to describe a photo in debug mode (CLIP zero-shot labels).
	 *
	 * Labels are English because CLIP was trained on English text. Each group is scored
	 * separately; the browser shows the top matches of each group.
	 *
	 * @return array<int, array{title:string, labels:array<int, array{label:string, prompt:string}>}>
	 */
	public static function debug_labels() {
		$group = static function ( $title, array $labels, $template ) {
			return array(
				'title'  => $title,
				'labels' => array_map(
					static function ( $label ) use ( $template ) {
						return array(
							'label'  => $label,
							'prompt' => sprintf( $template, $label ),
						);
					},
					$labels
				),
			);
		};

		$groups = array(
			$group(
				__( 'Item', 'gaber-image-search-for-woocommerce' ),
				array( 't-shirt', 'shirt', 'polo shirt', 'blouse', 'sweater', 'hoodie', 'jacket', 'coat', 'blazer', 'suit', 'dress', 'skirt', 'jeans', 'trousers', 'shorts', 'shoes', 'sneakers', 'boots', 'bag', 'hat', 'cap', 'scarf', 'belt', 'sunglasses', 'watch', 'jewelry' ),
				'a photo of a %s'
			),
			$group(
				__( 'Color', 'gaber-image-search-for-woocommerce' ),
				array( 'black', 'white', 'grey', 'beige', 'brown', 'red', 'pink', 'orange', 'yellow', 'green', 'blue', 'navy blue', 'purple' ),
				'a photo of %s clothing'
			),
			$group(
				__( 'Pattern', 'gaber-image-search-for-woocommerce' ),
				array( 'plain', 'striped', 'checked', 'floral', 'polka dot', 'printed logo', 'denim', 'knitted', 'leather' ),
				'a photo of %s clothing'
			),
			$group(
				__( 'Photo type', 'gaber-image-search-for-woocommerce' ),
				array( 'a product photo on a plain background', 'a person wearing the clothes', 'a close-up of fabric details', 'a folded garment', 'a flat lay of clothes', 'a screenshot from a phone' ),
				'%s'
			),
		);

		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'number'     => 60,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'fields'     => 'names',
			)
		);
		if ( is_array( $categories ) ) {
			$names = array_values(
				array_unique(
					array_filter(
						array_map(
							static function ( $name ) {
								return trim( wp_strip_all_tags( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) ) );
							},
							$categories
						),
						static function ( $name ) {
							return '' !== $name && 'uncategorized' !== strtolower( $name );
						}
					)
				)
			);
			if ( count( $names ) > 1 ) {
				$groups[] = $group( __( 'Your store categories', 'gaber-image-search-for-woocommerce' ), $names, 'a photo of %s' );
			}
		}

		/**
		 * Filters the word groups used to describe a photo in debug mode.
		 *
		 * @param array $groups Groups: [ 'title' => string, 'labels' => [ [ 'label' => string, 'prompt' => string ] ] ].
		 */
		return (array) apply_filters( 'imgsearch_debug_labels', $groups );
	}

	/**
	 * Clamp the number of columns.
	 *
	 * @param mixed $columns Raw value.
	 * @return int
	 */
	public static function clamp_columns( $columns ) {
		$columns = absint( $columns );
		return $columns ? min( self::MAX_COLUMNS, $columns ) : self::DEFAULT_COLUMNS;
	}

	/**
	 * Clamp the number of results.
	 *
	 * @param mixed $limit Raw value.
	 * @return int
	 */
	public static function clamp_limit( $limit ) {
		$limit = absint( $limit );
		return $limit ? min( Settings::MAX_RESULTS, $limit ) : (int) Settings::value( 'results_limit' );
	}

	/**
	 * [imgsearch limit="12" columns="4"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'limit'   => Settings::value( 'results_limit' ),
				'columns' => self::DEFAULT_COLUMNS,
			),
			$atts,
			self::SHORTCODE
		);

		self::register_assets();
		wp_enqueue_style( self::STYLE_HANDLE );
		wp_enqueue_script( self::SCRIPT_HANDLE );

		++self::$instances;
		$input_id = 'imgsearch-input-' . self::$instances;

		ob_start();
		?>
		<div class="imgsearch" data-limit="<?php echo esc_attr( self::clamp_limit( $atts['limit'] ) ); ?>" data-columns="<?php echo esc_attr( self::clamp_columns( $atts['columns'] ) ); ?>">
			<div class="imgsearch-dropzone">
				<input type="file" id="<?php echo esc_attr( $input_id ); ?>" class="imgsearch-input" accept="image/jpeg,image/png,image/webp" />
				<label for="<?php echo esc_attr( $input_id ); ?>" class="imgsearch-label">
					<img class="imgsearch-preview" alt="<?php esc_attr_e( 'Selected photo', 'gaber-image-search-for-woocommerce' ); ?>" hidden />
					<span class="imgsearch-label-text">
						<strong><?php esc_html_e( 'Search by photo', 'gaber-image-search-for-woocommerce' ); ?></strong>
						<span><?php esc_html_e( 'Choose a photo or drop it here (JPEG, PNG or WebP, up to 10 MB).', 'gaber-image-search-for-woocommerce' ); ?></span>
					</span>
				</label>
			</div>
			<div class="imgsearch-progress" hidden><progress max="1" value="0"></progress></div>
			<p class="imgsearch-status" role="status" aria-live="polite"></p>
			<div class="imgsearch-results"></div>
			<noscript><p><?php esc_html_e( 'Image search needs JavaScript.', 'gaber-image-search-for-woocommerce' ); ?></p></noscript>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/*
	 * ------------------------------------------------------------------
	 * Search
	 * ------------------------------------------------------------------
	 */

	/**
	 * Rank all products and keep the top visible ones.
	 *
	 * Over-fetches: up to 5 x limit ranked products are checked against the filters.
	 *
	 * @param float[] $vector Normalized query vector.
	 * @param int     $limit  Number of results wanted.
	 * @return array{ids:int[], scores:array<int,float>, ranked:int, min_score:float, below:int, best_below:float|null}
	 */
	public static function find_products( array $vector, $limit ) {
		$ranking    = Matrix::rank( $vector );
		$hide_stock = 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' );
		$max_checks = $limit * 5;
		$checked    = 0;
		$position   = 0;
		$below      = 0;
		$best_below = null;
		$ids        = array();
		$scores     = array();

		/**
		 * Filters the minimum similarity score a product needs to be shown.
		 *
		 * @param float $min_score Minimum score from the settings (0 shows the closest products always).
		 */
		$min_score = (float) apply_filters( 'imgsearch_min_score', (float) Settings::value( 'min_score' ) );

		foreach ( $ranking as $product_id => $score ) {
			++$position;
			if ( $min_score > 0 && $score < $min_score ) {
				// Sorted descending: nothing after this passes either.
				$below      = count( $ranking ) - $position + 1;
				$best_below = round( (float) $score, 4 );
				break;
			}
			if ( ++$checked > $max_checks ) {
				break;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product || 'publish' !== $product->get_status() ) {
				continue;
			}
			if ( ! in_array( $product->get_catalog_visibility(), self::VISIBLE, true ) ) {
				continue;
			}
			if ( $hide_stock && ! $product->is_in_stock() ) {
				continue;
			}

			$ids[]                 = (int) $product_id;
			$scores[ $product_id ] = round( (float) $score, 4 );
			if ( count( $ids ) >= $limit ) {
				break;
			}
		}

		/**
		 * Filters the product IDs returned by an image search, in ranking order.
		 *
		 * @param int[]             $ids    Product IDs.
		 * @param array<int, float> $scores Product ID => similarity score.
		 */
		$ids = array_values( array_map( 'absint', (array) apply_filters( 'imgsearch_result_ids', $ids, $scores ) ) );

		return array(
			'ids'        => $ids,
			'scores'     => array_intersect_key( $scores, array_flip( $ids ) ),
			'ranked'     => count( $ranking ),
			'min_score'  => $min_score,
			'below'      => $below,
			'best_below' => $best_below,
		);
	}

	/**
	 * For each result product, the indexed image that produced its score (debug only).
	 *
	 * Re-scores the few result products against their stored images, so the matrix file
	 * format does not need to carry attachment IDs.
	 *
	 * @param float[] $vector Normalized query vector.
	 * @param int[]   $ids    Result product IDs.
	 * @return array<int, array{score:float, attachment_id:int, image:string, thumb:string}>
	 */
	public static function matched_images( array $vector, array $ids ) {
		$best = array();
		foreach ( DB::get_vectors( $ids ) as $row ) {
			$score = 0.0;
			foreach ( $row['vector'] as $i => $value ) {
				$score += $value * $vector[ $i ];
			}
			$product_id = $row['product_id'];
			if ( ! isset( $best[ $product_id ] ) || $score > $best[ $product_id ]['score'] ) {
				$best[ $product_id ] = array(
					'score'         => $score,
					'attachment_id' => $row['attachment_id'],
				);
			}
		}

		$out = array();
		foreach ( $best as $product_id => $match ) {
			$product            = wc_get_product( $product_id );
			$is_featured        = $product && (int) $product->get_image_id() === $match['attachment_id'];
			$out[ $product_id ] = array(
				'score'         => round( $match['score'], 4 ),
				'attachment_id' => $match['attachment_id'],
				'image'         => $is_featured ? 'featured' : 'gallery',
				'thumb'         => (string) wp_get_attachment_image_url( $match['attachment_id'], 'thumbnail' ),
			);
		}
		return $out;
	}

	/**
	 * Make sure WooCommerce's frontend template hooks are loaded. In REST requests
	 * WooCommerce skips them, so product cards would render without title, price or button.
	 *
	 * @return void
	 */
	private static function ensure_frontend_loaded() {
		if ( ! has_action( 'woocommerce_shop_loop_item_title', 'woocommerce_template_loop_product_title' ) ) {
			WC()->frontend_includes();
		}
		if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
	}

	/**
	 * Render results with the theme's WooCommerce product loop templates.
	 *
	 * @param int[] $ids     Product IDs in ranking order.
	 * @param int   $columns Columns.
	 * @return string HTML.
	 */
	public static function render_results( array $ids, $columns ) {
		if ( ! $ids ) {
			return '<p class="woocommerce-info imgsearch-empty">' . esc_html__( 'No similar products found.', 'gaber-image-search-for-woocommerce' ) . '</p>';
		}

		self::ensure_frontend_loaded();

		$query = new WP_Query(
			array(
				'post_type'           => 'product',
				'post_status'         => 'publish',
				'post__in'            => $ids,
				'orderby'             => 'post__in',
				'posts_per_page'      => count( $ids ),
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);

		ob_start();

		wc_setup_loop(
			array(
				'name'         => 'imgsearch',
				'columns'      => $columns,
				'is_shortcode' => true,
				'is_search'    => false,
				'is_paginated' => false,
				'total'        => $query->post_count,
				'total_pages'  => 1,
				'per_page'     => $query->post_count,
				'current_page' => 1,
			)
		);

		echo '<div class="woocommerce columns-' . esc_attr( (string) $columns ) . '">';
		woocommerce_product_loop_start();
		while ( $query->have_posts() ) {
			$query->the_post();
			wc_get_template_part( 'content', 'product' );
		}
		woocommerce_product_loop_end();
		echo '</div>';

		wp_reset_postdata();
		wc_reset_loop();

		return (string) ob_get_clean();
	}
}
