<?php
/**
 * Plugin bootstrap: activation, deactivation and loading.
 *
 * @package ImgSearch
 */

namespace ImgSearch;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress.
 */
final class Plugin {

	/**
	 * Script handles that must load as ES modules.
	 *
	 * @var string[]
	 */
	private static $module_handles = array();

	/**
	 * Register the top-level hooks. Called once from the main plugin file.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'boot' ) );
	}

	/**
	 * Declare compatibility with WooCommerce features (HPOS, cart/checkout blocks).
	 *
	 * @return void
	 */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', IMGSEARCH_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', IMGSEARCH_FILE, true );
		}
	}

	/**
	 * Load the plugin once all plugins are available.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_woocommerce_notice' ) );
			return;
		}

		if ( ! DB::maybe_upgrade() ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_table_notice' ) );
		}
		REST::init();
		add_filter( 'script_loader_tag', array( __CLASS__, 'module_script_tag' ), 10, 2 );
		Frontend::init();
		Hooks::init();

		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * Load an enqueued script as an ES module (type="module"). Uses the classic script
	 * API because the Script Modules API needs WordPress 6.5 and the minimum is 6.0.
	 *
	 * @param string $handle Script handle.
	 * @return void
	 */
	public static function mark_module( $handle ) {
		self::$module_handles[ $handle ] = true;
	}

	/**
	 * Add type="module" to the <script src> tag of module handles (not to their inline scripts).
	 *
	 * @param string $tag    Script HTML.
	 * @param string $handle Script handle.
	 * @return string
	 */
	public static function module_script_tag( $tag, $handle ) {
		if ( empty( self::$module_handles[ $handle ] ) ) {
			return $tag;
		}
		$pattern = '/<script(?=[^>]*\sid=["\']' . preg_quote( $handle, '/' ) . '-js["\'])/';
		return (string) preg_replace( $pattern, '<script type="module"', $tag, 1 );
	}

	/**
	 * Versioned URL of the shared embedder module (imported dynamically by the UI scripts).
	 *
	 * @return string
	 */
	public static function embedder_url() {
		return esc_url_raw( add_query_arg( 'ver', IMGSEARCH_VERSION, IMGSEARCH_URL . 'assets/js/embedder.js' ) );
	}

	/**
	 * Activation: create the table, default options and the protected storage folder.
	 *
	 * @return void
	 */
	public static function activate() {
		DB::create_table();
		add_option( DB::VERSION_OPTION, 1 );
		add_option( Settings::OPTION, Settings::defaults() );
		Matrix::key();
		Matrix::ensure_dir();
	}

	/**
	 * Deactivation keeps all data (it is removed on uninstall); only clears the build lock.
	 *
	 * @return void
	 */
	public static function deactivate() {
		delete_transient( Matrix::LOCK_TRANSIENT );
	}

	/**
	 * Admin notice shown when the database table could not be created.
	 *
	 * @return void
	 */
	public static function missing_table_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: database table name. */
					__( 'Gaber Image Search for WooCommerce could not create its database table (%s), so image search is unavailable. Please check that the database user can create tables, then reload this page or deactivate and activate the plugin again.', 'gaber-image-search-for-woocommerce' ),
					DB::table()
				)
			)
		);
	}

	/**
	 * Admin notice shown when WooCommerce is not active.
	 *
	 * @return void
	 */
	public static function missing_woocommerce_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Gaber Image Search for WooCommerce requires WooCommerce to be installed and active.', 'gaber-image-search-for-woocommerce' )
		);
	}
}
