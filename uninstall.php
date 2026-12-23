<?php
/**
 * SnapSafe Updates uninstall.
 *
 * Runs only when the plugin is DELETED from WordPress (not on deactivation).
 * Removes the custom tables, options, and snapshot files.
 *
 * @package SnapSafe Updates
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}snaps_snapshots" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}snaps_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

delete_option( 'snaps_settings' );
delete_option( 'snaps_version' );
delete_option( 'snaps_last_auto_snapshot' );

// Delete snapshot files under wp-content/uploads/snapsafe-updates/.
$snaps_upload = wp_upload_dir();
$snaps_dir    = trailingslashit( $snaps_upload['basedir'] ) . 'snapsafe-updates';
if ( file_exists( $snaps_dir ) ) {
    // Recursive delete, local to this function so uninstall stays self-contained.
    $snaps_delete_recursive = function ( $path ) use ( &$snaps_delete_recursive ) {
        if ( is_file( $path ) || is_link( $path ) ) {
            unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            return;
        }
        if ( ! is_dir( $path ) ) {
            return;
        }
        $items = scandir( $path );
        if ( is_array( $items ) ) {
            foreach ( $items as $item ) {
                if ( '.' === $item || '..' === $item ) {
                    continue;
                }
                $snaps_delete_recursive( $path . '/' . $item );
            }
        }
        rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
    };
    $snaps_delete_recursive( $snaps_dir );
}
