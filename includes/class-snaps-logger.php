<?php
/**
 * SnapSafe Updates logger.
 *
 * Writes every snapshot / update / rollback / health-check event to a
 * custom table so the dashboard can show a plain audit trail.
 *
 * @package SnapSafe Updates
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SNAPS_Logger {

    /**
     * Log table name (with prefix).
     *
     * @return string
     */
    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'snaps_log';
    }

    /**
     * Write a log entry.
     *
     * @param string $action  snapshot|update|rollback|check|activate|deactivate|delete|settings.
     * @param string $item    Plugin/theme slug or label.
     * @param string $result  success|failed|info|warning.
     * @param string $details Human-readable detail.
     * @return int|false Insert id or false.
     */
    public static function log( $action, $item, $result, $details = '' ) {
        global $wpdb;

        $table = self::table_name();

        // Table may not exist yet during very early activation; fail silently.
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            return false;
        }

        $inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $table,
            array(
                'created_at' => current_time( 'mysql' ),
                'action'     => sanitize_text_field( $action ),
                'item'       => sanitize_text_field( $item ),
                'result'     => sanitize_text_field( $result ),
                'details'    => wp_kses_post( $details ),
            ),
            array( '%s', '%s', '%s', '%s', '%s' )
        );

        return $inserted ? (int) $wpdb->insert_id : false;
    }

    /**
     * Get the most recent log entries, newest first.
     *
     * @param int $limit Number of rows.
     * @return array
     */
    public static function get_recent( $limit = 50 ) {
        global $wpdb;
        $table = self::table_name();
        $limit = max( 1, (int) $limit );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare( "SELECT * FROM $table ORDER BY id DESC LIMIT %d", $limit ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ARRAY_A
        );

        return is_array( $rows ) ? $rows : array();
    }

    /**
     * Delete log rows older than $days days. Used to keep the table small.
     *
     * @param int $days Keep entries newer than this.
     * @return int|false Rows deleted.
     */
    public static function prune_old( $days = 90 ) {
        global $wpdb;
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $table WHERE created_at < DATE_SUB(%s, INTERVAL %d DAY)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                current_time( 'mysql' ),
                max( 1, (int) $days )
            )
        );
    }
}
