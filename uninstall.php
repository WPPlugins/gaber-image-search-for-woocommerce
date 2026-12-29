<?php
/**
 * Uninstall: remove the table, options, transients and the matrix folder.
 *
 * @package ImgSearch
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-db.php';
require_once __DIR__ . '/includes/class-matrix.php';
require_once __DIR__ . '/includes/class-settings.php';

global $wpdb;

$imgsearch_table = ImgSearch\DB::table();
$wpdb->query( "DROP TABLE IF EXISTS {$imgsearch_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping the plugin's own table on uninstall.

delete_option( ImgSearch\DB::SCHEMA_OPTION );
delete_option( ImgSearch\DB::VERSION_OPTION );
delete_option( ImgSearch\DB::UPDATED_OPTION );
delete_option( ImgSearch\Settings::OPTION );
delete_option( ImgSearch\Matrix::KEY_OPTION );
delete_transient( ImgSearch\Matrix::LOCK_TRANSIENT );

ImgSearch\Matrix::delete_dir();
