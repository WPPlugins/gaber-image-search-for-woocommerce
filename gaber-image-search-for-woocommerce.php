<?php
/**
 * Plugin Name:          Gaber Image Search for WooCommerce
 * Description:          Let shoppers upload a photo and find visually similar products. Images are analyzed in the visitor's browser, so no API key or external AI server is needed.
 * Version:              0.3.1
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               ahmedgaber
 * Author URI:           https://profiles.wordpress.org/ahmedgaber/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          gaber-image-search-for-woocommerce
 * WC requires at least: 7.0
 * WC tested up to:      11.4
 *
 * @package ImgSearch
 */

defined( 'ABSPATH' ) || exit;

define( 'IMGSEARCH_VERSION', '0.3.1' );
define( 'IMGSEARCH_FILE', __FILE__ );
define( 'IMGSEARCH_DIR', plugin_dir_path( __FILE__ ) );
define( 'IMGSEARCH_URL', plugin_dir_url( __FILE__ ) );

require_once IMGSEARCH_DIR . 'includes/class-settings.php';
require_once IMGSEARCH_DIR . 'includes/class-db.php';
require_once IMGSEARCH_DIR . 'includes/class-matrix.php';
require_once IMGSEARCH_DIR . 'includes/class-reconciler.php';
require_once IMGSEARCH_DIR . 'includes/class-rest.php';
require_once IMGSEARCH_DIR . 'includes/class-admin.php';
require_once IMGSEARCH_DIR . 'includes/class-frontend.php';
require_once IMGSEARCH_DIR . 'includes/class-hooks.php';
require_once IMGSEARCH_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( 'ImgSearch\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ImgSearch\Plugin', 'deactivate' ) );

ImgSearch\Plugin::init();
