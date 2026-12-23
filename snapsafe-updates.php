<?php
/**
 * Plugin Name:       SnapSafe Updates
 * Description:       Safe WordPress updates. SnapSafe Updates snapshots a plugin or theme before updating it, health-checks the site after the update, warns you if a check fails, and lets you restore any snapshot in one click. Free version — no tracking, no upsells.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Shoaib Ud-Din
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       snapsafe-updates
 * Domain Path:       /languages
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'SNAPS_VERSION', '1.0.0' );
define( 'SNAPS_PLUGIN_FILE', __FILE__ );
define( 'SNAPS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SNAPS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SNAPS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once SNAPS_PLUGIN_DIR . 'includes/class-snaps-logger.php';
require_once SNAPS_PLUGIN_DIR . 'includes/class-snaps-snapshot.php';
require_once SNAPS_PLUGIN_DIR . 'includes/class-snaps-health.php';
require_once SNAPS_PLUGIN_DIR . 'includes/class-snaps-rollback.php';
require_once SNAPS_PLUGIN_DIR . 'includes/class-snaps-admin.php';

/**
 * Default plugin settings.
 *
 * @return array
 */
function snaps_get_default_settings() {
    return array(
        'auto_snapshot'  => 1,
        'key_pages'      => home_url( '/' ) . "\n" . wp_login_url(),
        'alert_email'    => get_option( 'admin_email' ),
        'keep_snapshots' => 10,
    );
}

/**
 * Get merged plugin settings.
 *
 * @return array
 */
function snaps_get_settings() {
    $saved    = get_option( 'snaps_settings', array() );
    $defaults = snaps_get_default_settings();
    if ( ! is_array( $saved ) ) {
        $saved = array();
    }
    return wp_parse_args( $saved, $defaults );
}

/**
 * Snapshot storage directory (inside uploads, so it survives plugin updates).
 *
 * @return string Absolute path, with trailing slash.
 */
function snaps_snapshot_base_dir() {
    $upload = wp_upload_dir();
    return trailingslashit( $upload['basedir'] ) . 'snapsafe-updates/snapshots/';
}

/**
 * Create the custom tables, default settings and snapshot directory
 * for the CURRENT site. Called by snaps_activate() for each site on a
 * network activation, and for a single site on a normal activation.
 */
function snaps_create_tables() {
    global $wpdb;

    // upgrade.php is loaded here (require_once + immediate use of dbDelta
    // below) — the documented exception to the no-direct-core-file rule.
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $charset_collate = $wpdb->get_charset_collate();
    $snapshots_table = $wpdb->prefix . 'snaps_snapshots';
    $log_table       = $wpdb->prefix . 'snaps_log';

    $sql_snapshots = "CREATE TABLE $snapshots_table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        type varchar(20) NOT NULL DEFAULT 'plugin',
        slug varchar(200) NOT NULL DEFAULT '',
        name varchar(200) NOT NULL DEFAULT '',
        version_from varchar(50) NOT NULL DEFAULT '',
        version_to varchar(50) NOT NULL DEFAULT '',
        path text NOT NULL,
        db_file varchar(255) NOT NULL DEFAULT '',
        archive_file varchar(255) NOT NULL DEFAULT '',
        file_count int(11) NOT NULL DEFAULT 0,
        db_size bigint(20) NOT NULL DEFAULT 0,
        status varchar(20) NOT NULL DEFAULT 'complete',
        created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
        PRIMARY KEY  (id),
        KEY slug (slug),
        KEY created_at (created_at)
    ) $charset_collate;";

    $sql_log = "CREATE TABLE $log_table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
        action varchar(50) NOT NULL DEFAULT '',
        item varchar(200) NOT NULL DEFAULT '',
        result varchar(20) NOT NULL DEFAULT '',
        details text NOT NULL,
        PRIMARY KEY  (id),
        KEY created_at (created_at),
        KEY action (action)
    ) $charset_collate;";

    dbDelta( $sql_snapshots );
    dbDelta( $sql_log );

    if ( false === get_option( 'snaps_settings' ) ) {
        add_option( 'snaps_settings', snaps_get_default_settings() );
    }
    update_option( 'snaps_version', SNAPS_VERSION );

    // Create snapshot directory with a guard file so snapshots are not browsable.
    $base = snaps_snapshot_base_dir();
    if ( ! file_exists( $base ) ) {
        wp_mkdir_p( $base );
    }
    if ( file_exists( $base ) ) {
        if ( ! file_exists( $base . 'index.php' ) ) {
            // Silence is golden.
            file_put_contents( $base . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        }
        if ( ! file_exists( $base . '.htaccess' ) ) {
            file_put_contents( $base . '.htaccess', "deny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        }
    }
}

/**
 * Create the custom tables on activation.
 *
 * On a multisite network activation, tables are created for EVERY site
 * in the network — not just the current one — so snapshots and logging
 * work on all sites (WordPress.org review, round 2).
 *
 * @param bool $network_wide Whether the plugin is being network-activated.
 */
function snaps_activate( $network_wide = false ) {
    if ( is_multisite() && $network_wide ) {
        $site_ids = get_sites( array( 'fields' => 'ids' ) );
        foreach ( $site_ids as $site_id ) {
            switch_to_blog( $site_id );
            snaps_create_tables();
        }
        restore_current_blog();
    } else {
        snaps_create_tables();
    }

    SNAPS_Logger::log( 'activate', 'snapsafe-updates', 'success', 'SnapSafe Updates ' . SNAPS_VERSION . ' activated.' );
}

register_activation_hook( __FILE__, 'snaps_activate' );

/**
 * Create the tables for a site added AFTER a network activation.
 *
 * @param int $blog_id New site ID.
 */
function snaps_new_site( $blog_id ) {
    if ( ! function_exists( 'is_plugin_active_for_network' ) || ! is_plugin_active_for_network( SNAPS_PLUGIN_BASENAME ) ) {
        return;
    }
    switch_to_blog( $blog_id );
    snaps_create_tables();
    restore_current_blog();
}
add_action( 'wpmu_new_blog', 'snaps_new_site' );

/**
 * Deactivation: nothing destructive. Tables and snapshots are kept so a
 * re-activation can still roll back. Uninstall (uninstall.php) removes them.
 */
function snaps_deactivate() {
    SNAPS_Logger::log( 'deactivate', 'snapsafe-updates', 'success', 'SnapSafe Updates deactivated. Snapshots and log kept.' );
}

register_deactivation_hook( __FILE__, 'snaps_deactivate' );

/**
 * Boot the admin UI.
 *
 * Note: no load_plugin_textdomain() call — WordPress loads translations
 * automatically for WordPress.org plugins since 4.6.
 */
function snaps_init_admin() {
    if ( is_admin() ) {
        new SNAPS_Admin();
    }
}
add_action( 'plugins_loaded', 'snaps_init_admin' );
