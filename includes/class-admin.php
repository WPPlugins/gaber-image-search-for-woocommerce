<?php
/**
 * Admin page: WooCommerce > Image Search.
 *
 * @package ImgSearch
 */

namespace ImgSearch;

defined( 'ABSPATH' ) || exit;

/**
 * Admin submenu page with the indexer and settings.
 */
final class Admin {

	const PAGE_SLUG = 'imgsearch';

	const SETTINGS_GROUP = 'imgsearch';

	const SCRIPT_HANDLE = 'imgsearch-admin-indexer';

	/**
	 * Page hook suffix returned by add_submenu_page().
	 *
	 * @var string|false
	 */
	private static $hook_suffix = false;

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_content' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'option_page_capability_' . self::SETTINGS_GROUP, array( __CLASS__, 'settings_capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( IMGSEARCH_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the submenu under WooCommerce.
	 *
	 * @return void
	 */
	public static function add_menu() {
		self::$hook_suffix = add_submenu_page(
			'woocommerce',
			__( 'Image Search', 'gaber-image-search-for-woocommerce' ),
			__( 'Image Search', 'gaber-image-search-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Let shop managers save the settings (options.php defaults to manage_options).
	 *
	 * @return string
	 */
	public static function settings_capability() {
		return 'manage_woocommerce';
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ),
				esc_html__( 'Settings', 'gaber-image-search-for-woocommerce' )
			)
		);
		return $links;
	}

	/**
	 * Suggested text for the site's privacy policy (Settings > Privacy > Policy Guide).
	 *
	 * @return void
	 */
	public static function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = sprintf(
			'<p class="privacy-policy-tutorial">%1$s</p><p>%2$s</p><p>%3$s</p>',
			esc_html__( 'Gaber Image Search for WooCommerce does not store uploaded photos. Suggested text:', 'gaber-image-search-for-woocommerce' ),
			esc_html__( 'When you use "Search by photo", the photo you choose is analyzed in your own browser and is never uploaded to this website. Only a list of numbers describing the image is sent to this website to find similar products. It is not stored.', 'gaber-image-search-for-woocommerce' ),
			sprintf(
				/* translators: %s: Hugging Face privacy policy URL. */
				esc_html__( 'The first time you use the photo search, your browser downloads the image recognition model from Hugging Face (huggingface.co). Hugging Face receives the usual technical information of a download request, such as your IP address. See the Hugging Face privacy policy: %s', 'gaber-image-search-for-woocommerce' ),
				'<a href="https://huggingface.co/privacy">https://huggingface.co/privacy</a>'
			)
		);
		wp_add_privacy_policy_content( __( 'Gaber Image Search for WooCommerce', 'gaber-image-search-for-woocommerce' ), wp_kses_post( $content ) );
	}

	/**
	 * Register the settings with the Settings API.
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting(
			self::SETTINGS_GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);

		add_settings_section( 'imgsearch_main', '', '__return_false', self::PAGE_SLUG );

		add_settings_field(
			'imgsearch_images_per_product',
			__( 'Images per product', 'gaber-image-search-for-woocommerce' ),
			array( __CLASS__, 'field_number' ),
			self::PAGE_SLUG,
			'imgsearch_main',
			array(
				'key'         => 'images_per_product',
				'min'         => 1,
				'max'         => Settings::MAX_IMAGES_PER_PRODUCT,
				'label_for'   => 'imgsearch_images_per_product',
				'description' => __( 'Featured image first, then gallery images. Run indexing again after changing this. More images improve matching but make search slower.', 'gaber-image-search-for-woocommerce' ),
			)
		);

		add_settings_field(
			'imgsearch_results_limit',
			__( 'Results limit', 'gaber-image-search-for-woocommerce' ),
			array( __CLASS__, 'field_number' ),
			self::PAGE_SLUG,
			'imgsearch_main',
			array(
				'key'         => 'results_limit',
				'min'         => 1,
				'max'         => Settings::MAX_RESULTS,
				'label_for'   => 'imgsearch_results_limit',
				'description' => __( 'Default number of results. The shortcode "limit" attribute overrides it.', 'gaber-image-search-for-woocommerce' ),
			)
		);

		add_settings_field(
			'imgsearch_min_score',
			__( 'Minimum score', 'gaber-image-search-for-woocommerce' ),
			array( __CLASS__, 'field_min_score' ),
			self::PAGE_SLUG,
			'imgsearch_main',
			array( 'label_for' => 'imgsearch_min_score' )
		);

		add_settings_field(
			'imgsearch_debug_scores',
			__( 'Debug scores', 'gaber-image-search-for-woocommerce' ),
			array( __CLASS__, 'field_debug' ),
			self::PAGE_SLUG,
			'imgsearch_main',
			array( 'label_for' => 'imgsearch_debug_scores' )
		);
	}

	/**
	 * Number input field.
	 *
	 * @param array $args Field arguments.
	 * @return void
	 */
	public static function field_number( $args ) {
		printf(
			'<input type="number" class="small-text" id="%1$s" name="%2$s[%3$s]" value="%4$d" min="%5$d" max="%6$d" step="1" /><p class="description">%7$s</p>',
			esc_attr( $args['label_for'] ),
			esc_attr( Settings::OPTION ),
			esc_attr( $args['key'] ),
			(int) Settings::value( $args['key'] ),
			(int) $args['min'],
			(int) $args['max'],
			esc_html( $args['description'] )
		);
	}

	/**
	 * Minimum score field.
	 *
	 * @param array $args Field arguments.
	 * @return void
	 */
	public static function field_min_score( $args ) {
		printf(
			'<input type="number" class="small-text" id="%1$s" name="%2$s[min_score]" value="%3$s" min="0" max="%4$s" step="0.01" /><p class="description">%5$s</p>',
			esc_attr( $args['label_for'] ),
			esc_attr( Settings::OPTION ),
			esc_attr( number_format( (float) Settings::value( 'min_score' ), 2, '.', '' ) ),
			esc_attr( (string) Settings::MAX_MIN_SCORE ),
			esc_html__( 'Products with a lower similarity score are not shown (0 to 0.99). Higher values show fewer but closer matches; 0 always shows the closest products. Use "Debug scores" with a few real photos to choose the value.', 'gaber-image-search-for-woocommerce' )
		);
	}

	/**
	 * Debug scores checkbox.
	 *
	 * @param array $args Field arguments.
	 * @return void
	 */
	public static function field_debug( $args ) {
		printf(
			'<label><input type="checkbox" id="%1$s" name="%2$s[debug_scores]" value="1" %3$s /> %4$s</label>',
			esc_attr( $args['label_for'] ),
			esc_attr( Settings::OPTION ),
			checked( Settings::value( 'debug_scores' ), true, false ),
			esc_html__( 'Show the similarity score on each result (visible to logged-in administrators only).', 'gaber-image-search-for-woocommerce' )
		);
	}

	/**
	 * Enqueue the indexer on this page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ) {
		if ( ! self::$hook_suffix || $hook_suffix !== self::$hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'imgsearch-admin', IMGSEARCH_URL . 'assets/css/admin.css', array(), IMGSEARCH_VERSION );

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			IMGSEARCH_URL . 'assets/js/admin-indexer.js',
			array( 'wp-i18n' ),
			IMGSEARCH_VERSION,
			true
		);
		Plugin::mark_module( self::SCRIPT_HANDLE );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'gaber-image-search-for-woocommerce' );

		$config = array(
			'restUrl'     => esc_url_raw( rest_url( REST::NAMESPACE_V1 . '/' ) ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'embedderUrl' => Plugin::embedder_url(),
		);
		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.imgsearchAdmin = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Render the admin page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( ! DB::is_ready() ) {
			// The admin notice from Plugin::missing_table_notice() explains the problem.
			printf( '<div class="wrap"><h1>%s</h1></div>', esc_html__( 'Image Search', 'gaber-image-search-for-woocommerce' ) );
			return;
		}

		$total    = Reconciler::count_indexable_products();
		$products = DB::count_products();
		$images   = DB::count_images();
		$updated  = DB::last_updated();
		?>
		<div class="wrap imgsearch-admin">
			<h1><?php esc_html_e( 'Image Search', 'gaber-image-search-for-woocommerce' ); ?></h1>

			<div id="imgsearch-notice" class="notice inline" hidden><p></p></div>

			<?php if ( ! Matrix::ensure_dir() ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
						printf(
							/* translators: %s: folder path. */
							esc_html__( 'The folder %s could not be created or is not writable. Image search still works, but searches are slower on large stores. Please make the uploads folder writable.', 'gaber-image-search-for-woocommerce' ),
							'<code>' . esc_html( Matrix::dir() ) . '</code>'
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<div class="notice notice-info inline">
				<p>
					<?php esc_html_e( 'Indexing runs in this browser tab and only while this page is open. It does not run automatically: after each product import or image change, open this page and click "Start / Resume indexing". Only new or changed images are processed.', 'gaber-image-search-for-woocommerce' ); ?>
				</p>
			</div>

			<h2><?php esc_html_e( 'Index status', 'gaber-image-search-for-woocommerce' ); ?></h2>
			<table class="widefat striped imgsearch-status">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Indexed products', 'gaber-image-search-for-woocommerce' ); ?></th>
						<td>
							<span data-imgsearch-status="indexed_products"><?php echo esc_html( number_format_i18n( $products ) ); ?></span>
							/
							<span data-imgsearch-status="total_products"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Indexed images', 'gaber-image-search-for-woocommerce' ); ?></th>
						<td><span data-imgsearch-status="indexed_images"><?php echo esc_html( number_format_i18n( $images ) ); ?></span></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last updated', 'gaber-image-search-for-woocommerce' ); ?></th>
						<td>
							<span data-imgsearch-status="last_updated">
								<?php
								echo esc_html(
									$updated
										? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $updated )
										: __( 'Never', 'gaber-image-search-for-woocommerce' )
								);
								?>
							</span>
						</td>
					</tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Indexing', 'gaber-image-search-for-woocommerce' ); ?></h2>
			<p class="imgsearch-actions">
				<button type="button" class="button button-primary" id="imgsearch-start" disabled><?php esc_html_e( 'Start / Resume indexing', 'gaber-image-search-for-woocommerce' ); ?></button>
				<button type="button" class="button" id="imgsearch-stop" disabled><?php esc_html_e( 'Stop', 'gaber-image-search-for-woocommerce' ); ?></button>
				<button type="button" class="button imgsearch-danger" id="imgsearch-rebuild" disabled><?php esc_html_e( 'Rebuild from scratch', 'gaber-image-search-for-woocommerce' ); ?></button>
			</p>

			<div class="imgsearch-progress" id="imgsearch-progress" hidden>
				<progress id="imgsearch-progress-bar" max="1" value="0"></progress>
				<p id="imgsearch-progress-text" aria-live="polite"></p>
			</div>

			<div id="imgsearch-errors" hidden>
				<h3><?php esc_html_e( 'Recent errors', 'gaber-image-search-for-woocommerce' ); ?></h3>
				<ul id="imgsearch-log" class="imgsearch-log"></ul>
			</div>

			<noscript>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'JavaScript is required to build the image index.', 'gaber-image-search-for-woocommerce' ); ?></p></div>
			</noscript>

			<h2><?php esc_html_e( 'Settings', 'gaber-image-search-for-woocommerce' ); ?></h2>
			<form method="post" action="options.php">
				<?php
				settings_fields( self::SETTINGS_GROUP );
				do_settings_sections( self::PAGE_SLUG );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}
}
