<?php
/**
 * SnapSafe Updates admin UI + safe-update flow + auto-snapshot hooks.
 *
 * @package SnapSafe Updates
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SNAPS_Admin {

    /**
     * True while our own AJAX safe-update is running, so the generic
     * upgrader_post_install hook does not health-check / roll back twice.
     *
     * @var bool
     */
    private static $doing_safe_update = false;

    /**
     * Capability for plugin/theme updates and restores.
     *
     * On multisite these actions touch shared plugins/themes, so only a
     * network admin may run them. On single-site, manage_options is enough.
     *
     * @return bool
     */
    public static function user_can_manage_updates() {
        if ( is_multisite() ) {
            return current_user_can( 'manage_network_plugins' );
        }
        return current_user_can( 'manage_options' );
    }

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'register_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

        add_action( 'wp_ajax_snaps_safe_update', array( $this, 'ajax_safe_update' ) );
        add_action( 'wp_ajax_snaps_rollback', array( $this, 'ajax_rollback' ) );
        add_action( 'wp_ajax_snaps_delete_snapshot', array( $this, 'ajax_delete_snapshot' ) );
        add_action( 'wp_ajax_snaps_create_snapshot', array( $this, 'ajax_create_snapshot' ) );

        // Auto-snapshot before ANY update (Dashboard > Updates, plugin page,
        // or another plugin's bulk updater) when auto-snapshot is on.
        add_filter( 'upgrader_pre_install', array( $this, 'auto_snapshot_pre_install' ), 10, 2 );
        add_filter( 'upgrader_post_install', array( $this, 'auto_snapshot_post_install' ), 10, 3 );
    }

    // ------------------------------------------------------------------
    // Menu / assets
    // ------------------------------------------------------------------

    public function register_menu() {
        $cap = is_multisite() ? 'manage_network_plugins' : 'manage_options';
        add_menu_page(
            __( 'SnapSafe Updates', 'snapsafe-updates' ),
            __( 'SnapSafe Updates', 'snapsafe-updates' ),
            $cap,
            'snapsafe-updates',
            array( $this, 'render_page' ),
            'dashicons-shield-alt',
            80
        );
    }

    public function enqueue_assets( $hook ) {
        if ( 'toplevel_page_snapsafe-updates' !== $hook ) {
            return;
        }
        wp_enqueue_style( 'snapsafe-updates-admin', SNAPS_PLUGIN_URL . 'assets/css/admin.css', array(), SNAPS_VERSION );
        wp_enqueue_script( 'snapsafe-updates-admin', SNAPS_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), SNAPS_VERSION, true );
        wp_localize_script(
            'snapsafe-updates-admin',
            'SNAPS_Admin',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'snaps_nonce' ),
                'i18n'    => array(
                    'confirmUpdate'  => __( 'Create a snapshot and safely update this item? The site will be health-checked afterwards. If a check fails you will be warned and can restore the snapshot manually — nothing is rolled back automatically in the free version.', 'snapsafe-updates' ),
                    'confirmRollback' => __( 'Restore this snapshot? Files will be replaced and the DATABASE will be restored to the snapshot moment. Any content changed after the snapshot will be lost.', 'snapsafe-updates' ),
                    'confirmDelete'  => __( 'Delete this snapshot permanently? You will no longer be able to roll back to it.', 'snapsafe-updates' ),
                    'working'        => __( 'Working… do not close this page.', 'snapsafe-updates' ),
                ),
            )
        );
    }

    // ------------------------------------------------------------------
    // Auto-snapshot hooks (protect updates started outside SnapSafe Updates)
    // ------------------------------------------------------------------

    /**
     * upgrader_pre_install: snapshot the item about to be updated.
     *
     * @param bool|WP_Error $response   Previous filter result.
     * @param array         $hook_extra Extra data: type, plugin/theme, action.
     * @return bool|WP_Error Unchanged response (or an error to abort the update).
     */
    public function auto_snapshot_pre_install( $response, $hook_extra ) {
        if ( is_wp_error( $response ) || false === $response ) {
            return $response;
        }
        // Our own Safe Update already took a snapshot just before calling
        // the upgrader — taking a second one here would duplicate it.
        if ( self::$doing_safe_update ) {
            return $response;
        }
        $settings = snaps_get_settings();
        if ( empty( $settings['auto_snapshot'] ) ) {
            return $response;
        }
        // On multisite, only a network admin may snapshot/update shared
        // plugins and themes.
        if ( is_multisite() && ! current_user_can( 'manage_network_plugins' ) ) {
            return $response;
        }
        if ( ! isset( $hook_extra['type'] ) || ! in_array( $hook_extra['type'], array( 'plugin', 'theme' ), true ) ) {
            return $response;
        }
        if ( ! isset( $hook_extra['action'] ) || 'update' !== $hook_extra['action'] ) {
            return $response;
        }

        $type = $hook_extra['type'];
        $slug = ( 'plugin' === $type && isset( $hook_extra['plugin'] ) ) ? $hook_extra['plugin'] : ( isset( $hook_extra['theme'] ) ? $hook_extra['theme'] : '' );
        if ( '' === $slug ) {
            return $response;
        }

        $snapshot_id = SNAPS_Snapshot::create( $type, $slug );
        if ( is_wp_error( $snapshot_id ) ) {
            // Do not abort the update if the snapshot failed — log it and
            // let the owner decide. Aborting would block security updates.
            SNAPS_Logger::log( 'snapshot', $slug, 'failed', $snapshot_id->get_error_message() );
            delete_option( 'snaps_last_auto_snapshot' );
            return $response;
        }

        update_option(
            'snaps_last_auto_snapshot',
            array(
                'id'   => (int) $snapshot_id,
                'type' => $type,
                'slug' => $slug,
                'time' => time(),
            )
        );

        return $response;
    }

    /**
     * upgrader_post_install: health-check after an outside update.
     *
     * FREE VERSION — ADVISORY ONLY. If a check fails, SnapSafe Updates logs it
     * and emails the admin, but does NOT roll anything back. The owner
     * restores the snapshot manually from SnapSafe Updates > Snapshots.
     * Auto-rollback is deferred to Pro.
     *
     * @param bool|WP_Error $response   Previous filter result.
     * @param array         $hook_extra Extra data.
     * @param array         $result     Upgrader result.
     * @return bool|WP_Error Unchanged response.
     */
    public function auto_snapshot_post_install( $response, $hook_extra, $result ) {
        if ( self::$doing_safe_update ) {
            return $response;
        }
        $last = get_option( 'snaps_last_auto_snapshot' );
        if ( ! is_array( $last ) || empty( $last['id'] ) ) {
            return $response;
        }
        // Only act on a snapshot taken for this update (within 10 minutes).
        if ( time() - (int) $last['time'] > 600 ) {
            delete_option( 'snaps_last_auto_snapshot' );
            return $response;
        }
        delete_option( 'snaps_last_auto_snapshot' );

        $health = SNAPS_Health::run_checks();
        SNAPS_Logger::log( 'check', $last['slug'], $health['passed'] ? 'success' : 'failed', SNAPS_Health::summarize( $health ) );

        if ( ! $health['passed'] ) {
            $message = sprintf(
                /* translators: %1$s: item slug, %2$d: snapshot id */
                __( 'SnapSafe Updates health check FAILED after updating %1$s. Nothing was rolled back automatically (free version). Review the site, then restore snapshot #%2$d manually from SnapSafe Updates > Snapshots if the update broke it.', 'snapsafe-updates' ),
                $last['slug'],
                (int) $last['id']
            ) . "\n\n" . SNAPS_Health::summarize( $health );
            $this->send_alert( __( 'SnapSafe Updates: health check failed — review before rolling back', 'snapsafe-updates' ), $message );
        }

        return $response;
    }

    // ------------------------------------------------------------------
    // Email alerts
    // ------------------------------------------------------------------

    /**
     * Send an alert email to the configured address.
     *
     * @param string $subject Subject line.
     * @param string $message Plain-text body.
     * @return bool
     */
    public function send_alert( $subject, $message ) {
        $settings = snaps_get_settings();
        $to       = sanitize_email( $settings['alert_email'] );
        if ( '' === $to || ! is_email( $to ) ) {
            $to = get_option( 'admin_email' );
        }
        $body = $message . "\n\n--\n" . __( 'SnapSafe Updates on ', 'snapsafe-updates' ) . home_url( '/' ) . "\n" . admin_url( 'admin.php?page=snapsafe-updates' );
        return wp_mail( $to, $subject, $body );
    }

    // ------------------------------------------------------------------
    // AJAX: safe update
    // ------------------------------------------------------------------

    /**
     * AJAX handler: snapshot -> update -> health-check (advisory only).
     * The free version never rolls back automatically: on a failed check
     * it reports the failure, keeps the snapshot, and emails the admin so
     * the owner can restore manually. Auto-rollback is deferred to Pro.
     * Expects POST: nonce, type (plugin|theme), slug, version_to.
     */
    public function ajax_safe_update() {
        check_ajax_referer( 'snaps_nonce', 'nonce' );
        if ( ! self::user_can_manage_updates() ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'snapsafe-updates' ) ) );
        }

        $type       = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'plugin'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $slug       = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $version_to = isset( $_POST['version_to'] ) ? sanitize_text_field( wp_unslash( $_POST['version_to'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        if ( '' === $slug || ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
            wp_send_json_error( array( 'message' => __( 'Missing or invalid item.', 'snapsafe-updates' ) ) );
        }

        // Capability check per item type: manage_options alone is not
        // enough — theme updates need update_themes, plugin updates need
        // update_plugins (WordPress.org review, round 2).
        if ( 'theme' === $type && ! current_user_can( 'update_themes' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to update themes.', 'snapsafe-updates' ) ) );
        }
        if ( 'plugin' === $type && ! current_user_can( 'update_plugins' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to update plugins.', 'snapsafe-updates' ) ) );
        }

        self::$doing_safe_update = true;

        // Remember whether the plugin was active: the core upgrader
        // deactivates it before upgrading and (unlike the Dashboard update
        // screen, which reactivates it afterwards) never turns it back on.
        // Without this, a "successful" Safe Update would silently leave
        // e.g. spam protection or a store switched off.
        // Only reactivate a plugin that was active on THIS site only.
        // A network-active plugin must never be reactivated on a single
        // site by a Safe Update.
        $was_active = false;
        if ( 'plugin' === $type && function_exists( 'is_plugin_active' ) ) {
            $was_active = is_plugin_active( $slug );
            if ( $was_active && function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $slug ) ) {
                $was_active = false;
            }
        }

        // Step 1: snapshot.
        $snapshot_id = SNAPS_Snapshot::create( $type, $slug, $version_to );
        if ( is_wp_error( $snapshot_id ) ) {
            self::$doing_safe_update = false;
            wp_send_json_error( array( 'message' => $snapshot_id->get_error_message() ) );
        }

        // Step 2: run the update.
        $updated = $this->run_update( $type, $slug );
        if ( is_wp_error( $updated ) ) {
            // Update itself failed. Free version: do NOT roll back
            // automatically. Report the error and point at the snapshot so
            // the owner can restore it manually if the site is half-updated.
            self::$doing_safe_update = false;
            SNAPS_Logger::log( 'update', $slug, 'failed', $updated->get_error_message() );
            wp_send_json_error(
                array(
                    'message'     => $updated->get_error_message() . ' ' . sprintf(
                        /* translators: %d: snapshot id */
                        __( 'Snapshot #%d was taken before the update and is available to restore manually from SnapSafe Updates > Snapshots.', 'snapsafe-updates' ),
                        (int) $snapshot_id
                    ),
                    'snapshot_id' => (int) $snapshot_id,
                )
            );
        }

        SNAPS_Logger::log(
            'update',
            $slug,
            'success',
            sprintf(
                /* translators: %1$s: item slug, %2$s: new version, or "latest" if unknown */
                __( 'Updated %1$s to %2$s.', 'snapsafe-updates' ),
                $slug,
                $version_to ? $version_to : __( 'latest', 'snapsafe-updates' )
            )
        );

        // Step 2b: reactivate the plugin if it was active before the update.
        $reactivate_warning = '';
        if ( $was_active ) {
            // activate_plugin() lives in wp-admin/includes/plugin.php, which
            // WordPress loads for admin AJAX requests — no direct require
            // of core files here (WordPress.org review, round 2). Guard
            // anyway so a missing function degrades to a warning, never
            // a fatal.
            if ( ! function_exists( 'activate_plugin' ) ) {
                $reactivate_warning = ' ' . __( 'Warning: the plugin updated but could not be reactivated automatically. Reactivate it manually from Plugins.', 'snapsafe-updates' );
                SNAPS_Logger::log( 'update', $slug, 'failed', __( 'Plugin updated but reactivation failed: activate_plugin() is not available.', 'snapsafe-updates' ) );
            } else {
                $reactivated = activate_plugin( $slug, '', false, true );
                if ( is_wp_error( $reactivated ) ) {
                    $reactivate_warning = ' ' . sprintf(
                        /* translators: %s: reactivation error message */
                        __( 'Warning: the plugin updated but could not be reactivated automatically (%s). Reactivate it manually from Plugins.', 'snapsafe-updates' ),
                        $reactivated->get_error_message()
                    );
                    SNAPS_Logger::log( 'update', $slug, 'failed', __( 'Plugin updated but reactivation failed: ', 'snapsafe-updates' ) . $reactivated->get_error_message() );
                } else {
                    SNAPS_Logger::log( 'update', $slug, 'success', __( 'Plugin reactivated after update.', 'snapsafe-updates' ) );
                }
            }
        }

        // Step 3: health check.
        $health = SNAPS_Health::run_checks();
        SNAPS_Logger::log( 'check', $slug, $health['passed'] ? 'success' : 'failed', SNAPS_Health::summarize( $health ) );

        if ( ! $health['passed'] ) {
            // Advisory only: warn, log, email — do NOT roll back.
            $message = __( 'Update completed, but the health check FAILED. Nothing was rolled back automatically — review the site, then restore the snapshot manually from SnapSafe Updates > Snapshots if the update broke it.', 'snapsafe-updates' ) . ' ' . SNAPS_Health::summarize( $health ) . $reactivate_warning;
            $this->send_alert( __( 'SnapSafe Updates: health check failed — review before rolling back', 'snapsafe-updates' ), $message );
            self::$doing_safe_update = false;
            wp_send_json_error(
                array(
                    'message'       => $message,
                    'rolled_back'   => false,
                    'health_failed' => true,
                    'snapshot_id'   => (int) $snapshot_id,
                    'checks'        => $health['checks'],
                )
            );
        }

        self::$doing_safe_update = false;
        wp_send_json_success(
            array(
                'message'     => __( 'Updated successfully and all health checks passed.', 'snapsafe-updates' ) . $reactivate_warning,
                'snapshot_id' => (int) $snapshot_id,
                'checks'      => $health['checks'],
            )
        );
    }

    /**
     * Run a WordPress plugin/theme update via the core upgrader.
     *
     * @param string $type plugin|theme.
     * @param string $slug Plugin file (akismet/akismet.php) or theme slug.
     * @return true|WP_Error
     */
    private function run_update( $type, $slug ) {
        // Defence in depth: the AJAX handler already checked these, but
        // never run an upgrader without the matching core capability.
        if ( 'theme' === $type && ! current_user_can( 'update_themes' ) ) {
            return new WP_Error( 'snaps_no_permission', __( 'You do not have permission to update themes.', 'snapsafe-updates' ) );
        }
        if ( 'plugin' === $type && ! current_user_can( 'update_plugins' ) ) {
            return new WP_Error( 'snaps_no_permission', __( 'You do not have permission to update plugins.', 'snapsafe-updates' ) );
        }
        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ( ! function_exists( 'request_filesystem_credentials' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        // class-wp-upgrader.php is loaded here (require_once + immediate
        // use of Plugin_Upgrader / Theme_Upgrader below) — the documented
        // exception to the no-direct-core-file rule. wp-admin/includes/
        // plugin.php is NOT loaded here: WordPress already loads it for
        // admin requests (WordPress.org review, round 2).
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        // Direct filesystem access: if the server needs FTP credentials this
        // returns false and we fail cleanly instead of hanging on a prompt.
        $creds = request_filesystem_credentials( admin_url( 'admin.php?page=snapsafe-updates' ), '', false, false, array() );
        if ( false === $creds ) {
            return new WP_Error( 'snaps_filesystem', __( 'Filesystem access is not available (the server needs FTP credentials for updates). Update from Dashboard > Updates instead.', 'snapsafe-updates' ) );
        }
        if ( ! WP_Filesystem( $creds ) ) {
            return new WP_Error( 'snaps_filesystem', __( 'Could not initialise the filesystem for the update.', 'snapsafe-updates' ) );
        }

        if ( 'plugin' === $type ) {
            $upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
            $result   = $upgrader->upgrade( $slug );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            if ( false === $result ) {
                return new WP_Error( 'snaps_update_failed', __( 'Plugin update failed (upgrader returned false). Check the SnapSafe Updates log.', 'snapsafe-updates' ) );
            }
            return true;
        }

        $upgrader = new Theme_Upgrader( new Automatic_Upgrader_Skin() );
        $result   = $upgrader->upgrade( $slug );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        if ( false === $result ) {
            return new WP_Error( 'snaps_update_failed', __( 'Theme update failed (upgrader returned false). Check the SnapSafe Updates log.', 'snapsafe-updates' ) );
        }
        return true;
    }

    // ------------------------------------------------------------------
    // AJAX: rollback / delete / manual snapshot
    // ------------------------------------------------------------------

    public function ajax_rollback() {
        check_ajax_referer( 'snaps_nonce', 'nonce' );
        if ( ! self::user_can_manage_updates() ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'snapsafe-updates' ) ) );
        }
        $id = isset( $_POST['snapshot_id'] ) ? (int) $_POST['snapshot_id'] : 0;
        if ( $id <= 0 ) {
            wp_send_json_error( array( 'message' => __( 'Missing snapshot id.', 'snapsafe-updates' ) ) );
        }
        $result = SNAPS_Rollback::restore( $id, true );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }
        wp_send_json_success( array( 'message' => __( 'Snapshot restored successfully.', 'snapsafe-updates' ) ) );
    }

    public function ajax_delete_snapshot() {
        check_ajax_referer( 'snaps_nonce', 'nonce' );
        if ( ! self::user_can_manage_updates() ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'snapsafe-updates' ) ) );
        }
        $id = isset( $_POST['snapshot_id'] ) ? (int) $_POST['snapshot_id'] : 0;
        if ( $id <= 0 ) {
            wp_send_json_error( array( 'message' => __( 'Missing snapshot id.', 'snapsafe-updates' ) ) );
        }
        if ( SNAPS_Snapshot::delete( $id ) ) {
            wp_send_json_success( array( 'message' => __( 'Snapshot deleted.', 'snapsafe-updates' ) ) );
        }
        wp_send_json_error( array( 'message' => __( 'Snapshot could not be deleted.', 'snapsafe-updates' ) ) );
    }

    public function ajax_create_snapshot() {
        check_ajax_referer( 'snaps_nonce', 'nonce' );
        if ( ! self::user_can_manage_updates() ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'snapsafe-updates' ) ) );
        }
        $type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'plugin'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $slug = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        if ( '' === $slug ) {
            wp_send_json_error( array( 'message' => __( 'Missing item.', 'snapsafe-updates' ) ) );
        }
        $id = SNAPS_Snapshot::create( $type, $slug );
        if ( is_wp_error( $id ) ) {
            wp_send_json_error( array( 'message' => $id->get_error_message() ) );
        }
        wp_send_json_success(
            array(
                'message'     => sprintf(
                    /* translators: %d: snapshot id */
                    __( 'Snapshot #%d created.', 'snapsafe-updates' ),
                    (int) $id
                ),
                'snapshot_id' => (int) $id,
            )
        );
    }

    // ------------------------------------------------------------------
    // Page rendering
    // ------------------------------------------------------------------

    /**
     * Pending plugin/theme/core updates, from the core update transients.
     *
     * @return array { plugins: [], themes: [], core: array|null }
     */
    private function get_pending_updates() {
        $pending = array( 'plugins' => array(), 'themes' => array(), 'core' => null );

        $plugin_updates = get_site_transient( 'update_plugins' );
        if ( $plugin_updates && ! empty( $plugin_updates->response ) ) {
            $installed = function_exists( 'get_plugins' ) ? get_plugins() : array();
            foreach ( $plugin_updates->response as $file => $data ) {
                $pending['plugins'][] = array(
                    'slug'        => $file,
                    'name'        => isset( $installed[ $file ]['Name'] ) ? $installed[ $file ]['Name'] : $file,
                    'version'     => isset( $installed[ $file ]['Version'] ) ? $installed[ $file ]['Version'] : '',
                    'version_new' => isset( $data->new_version ) ? (string) $data->new_version : '',
                );
            }
        }

        $theme_updates = get_site_transient( 'update_themes' );
        if ( $theme_updates && ! empty( $theme_updates->response ) ) {
            foreach ( $theme_updates->response as $slug => $data ) {
                $theme = wp_get_theme( $slug );
                $pending['themes'][] = array(
                    'slug'        => $slug,
                    'name'        => $theme && $theme->exists() ? (string) $theme->get( 'Name' ) : $slug,
                    'version'     => $theme && $theme->exists() ? (string) $theme->get( 'Version' ) : '',
                    'version_new' => isset( $data['new_version'] ) ? (string) $data['new_version'] : '',
                );
            }
        }

        $core_updates = get_site_transient( 'update_core' );
        if ( $core_updates && ! empty( $core_updates->updates ) ) {
            foreach ( $core_updates->updates as $update ) {
                if ( isset( $update->response ) && 'upgrade' === $update->response ) {
                    $pending['core'] = array(
                        'version'     => get_bloginfo( 'version' ),
                        'version_new' => isset( $update->version ) ? (string) $update->version : '',
                    );
                    break;
                }
            }
        }

        return $pending;
    }

    /**
     * Save settings from the settings form.
     */
    private function maybe_save_settings() {
        if ( ! isset( $_POST['snaps_save_settings'] ) ) {
            return;
        }
        if ( ! self::user_can_manage_updates() ) {
            return;
        }
        check_admin_referer( 'snaps_save_settings' );

        $settings = array(
            'auto_snapshot'  => isset( $_POST['auto_snapshot'] ) ? 1 : 0,
            'key_pages'      => isset( $_POST['key_pages'] ) ? sanitize_textarea_field( wp_unslash( $_POST['key_pages'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            'alert_email'    => isset( $_POST['alert_email'] ) ? sanitize_email( wp_unslash( $_POST['alert_email'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            'keep_snapshots' => isset( $_POST['keep_snapshots'] ) ? max( 1, min( 50, (int) $_POST['keep_snapshots'] ) ) : 10,
        );
        update_option( 'snaps_settings', $settings );
        SNAPS_Logger::log( 'settings', 'snapsafe-updates', 'success', __( 'Settings saved.', 'snapsafe-updates' ) );
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'snapsafe-updates' ) . '</p></div>';
    }

    public function render_page() {
        if ( ! self::user_can_manage_updates() ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'snapsafe-updates' ) );
        }

        // Tab is a read-only display switch, not a state change: it is
        // sanitized and whitelisted to four known values below, so no
        // nonce applies to it. (NonceVerification flags any $_GET read;
        // the settings form on the settings tab has its own nonce, and
        // every AJAX handler verifies the snaps_nonce.)
        $tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $tab, array( 'dashboard', 'snapshots', 'log', 'settings' ), true ) ) {
            $tab = 'dashboard';
        }

        if ( 'settings' === $tab ) {
            $this->maybe_save_settings();
        }

        $settings  = snaps_get_settings();
        $pending   = $this->get_pending_updates();
        $snapshots = SNAPS_Snapshot::get_all( 50 );
        $log       = SNAPS_Logger::get_recent( 50 );

        $pending_count = count( $pending['plugins'] ) + count( $pending['themes'] ) + ( $pending['core'] ? 1 : 0 );
        $last_snapshot = ! empty( $snapshots ) ? $snapshots[0] : null;
        $last_check    = null;
        foreach ( $log as $entry ) {
            if ( 'check' === $entry['action'] ) {
                $last_check = $entry;
                break;
            }
        }
        ?>
        <div class="wrap snaps-wrap">
            <h1><?php esc_html_e( 'SnapSafe Updates', 'snapsafe-updates' ); ?> <span class="snaps-version"><?php echo esc_html( SNAPS_VERSION ); ?></span></h1>
            <p class="description"><?php esc_html_e( 'Safe updates: snapshot first, update, health-check, and restore manually if the site breaks. The free version never rolls anything back automatically.', 'snapsafe-updates' ); ?></p>

            <h2 class="nav-tab-wrapper">
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=snapsafe-updates&tab=dashboard' ) ); ?>" class="nav-tab <?php echo 'dashboard' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Dashboard', 'snapsafe-updates' ); ?></a>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=snapsafe-updates&tab=snapshots' ) ); ?>" class="nav-tab <?php echo 'snapshots' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Snapshots', 'snapsafe-updates' ); ?></a>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=snapsafe-updates&tab=log' ) ); ?>" class="nav-tab <?php echo 'log' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Update Log', 'snapsafe-updates' ); ?></a>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=snapsafe-updates&tab=settings' ) ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'snapsafe-updates' ); ?></a>
            </h2>

            <div id="snaps-notice" class="snaps-notice" style="display:none;"></div>

            <?php if ( 'dashboard' === $tab ) : ?>
                <div class="snaps-cards">
                    <div class="snaps-card"><strong><?php esc_html_e( 'WordPress', 'snapsafe-updates' ); ?></strong><span><?php echo esc_html( get_bloginfo( 'version' ) ); ?></span></div>
                    <div class="snaps-card"><strong><?php esc_html_e( 'PHP', 'snapsafe-updates' ); ?></strong><span><?php echo esc_html( PHP_VERSION ); ?></span></div>
                    <div class="snaps-card"><strong><?php esc_html_e( 'Pending updates', 'snapsafe-updates' ); ?></strong><span><?php echo esc_html( (string) $pending_count ); ?></span></div>
                    <div class="snaps-card"><strong><?php esc_html_e( 'Snapshots', 'snapsafe-updates' ); ?></strong><span><?php echo esc_html( (string) count( $snapshots ) ); ?></span></div>
                    <div class="snaps-card"><strong><?php esc_html_e( 'Last snapshot', 'snapsafe-updates' ); ?></strong><span><?php echo $last_snapshot ? esc_html( $last_snapshot['created_at'] . ' — ' . $last_snapshot['name'] ) : esc_html__( 'None yet', 'snapsafe-updates' ); ?></span></div>
                    <div class="snaps-card"><strong><?php esc_html_e( 'Last health check', 'snapsafe-updates' ); ?></strong><span><?php echo $last_check ? esc_html( $last_check['created_at'] . ' — ' . $last_check['result'] ) : esc_html__( 'None yet', 'snapsafe-updates' ); ?></span></div>
                </div>

                <h2><?php esc_html_e( 'Pending updates', 'snapsafe-updates' ); ?></h2>
                <?php if ( 0 === $pending_count ) : ?>
                    <p><?php esc_html_e( 'Everything is up to date. Nice work.', 'snapsafe-updates' ); ?></p>
                <?php else : ?>
                    <p><?php esc_html_e( '“Safe Update” snapshots the item first, updates it, then health-checks the site. If a check fails, SnapSafe Updates warns you and emails you — you restore the snapshot manually from the Snapshots tab. Nothing is rolled back automatically in the free version.', 'snapsafe-updates' ); ?></p>
                    <table class="widefat striped">
                        <thead><tr><th><?php esc_html_e( 'Type', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Item', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Current', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Available', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Action', 'snapsafe-updates' ); ?></th></tr></thead>
                        <tbody>
                        <?php foreach ( $pending['plugins'] as $item ) : ?>
                            <tr>
                                <td><?php esc_html_e( 'Plugin', 'snapsafe-updates' ); ?></td>
                                <td><?php echo esc_html( $item['name'] ); ?></td>
                                <td><?php echo esc_html( $item['version'] ); ?></td>
                                <td><?php echo esc_html( $item['version_new'] ); ?></td>
                                <td>
                                    <button class="button button-primary snaps-safe-update" data-type="plugin" data-slug="<?php echo esc_attr( $item['slug'] ); ?>" data-version-to="<?php echo esc_attr( $item['version_new'] ); ?>"><?php esc_html_e( 'Safe Update', 'snapsafe-updates' ); ?></button>
                                    <button class="button snaps-create-snapshot" data-type="plugin" data-slug="<?php echo esc_attr( $item['slug'] ); ?>"><?php esc_html_e( 'Snapshot only', 'snapsafe-updates' ); ?></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php foreach ( $pending['themes'] as $item ) : ?>
                            <tr>
                                <td><?php esc_html_e( 'Theme', 'snapsafe-updates' ); ?></td>
                                <td><?php echo esc_html( $item['name'] ); ?></td>
                                <td><?php echo esc_html( $item['version'] ); ?></td>
                                <td><?php echo esc_html( $item['version_new'] ); ?></td>
                                <td>
                                    <button class="button button-primary snaps-safe-update" data-type="theme" data-slug="<?php echo esc_attr( $item['slug'] ); ?>" data-version-to="<?php echo esc_attr( $item['version_new'] ); ?>"><?php esc_html_e( 'Safe Update', 'snapsafe-updates' ); ?></button>
                                    <button class="button snaps-create-snapshot" data-type="theme" data-slug="<?php echo esc_attr( $item['slug'] ); ?>"><?php esc_html_e( 'Snapshot only', 'snapsafe-updates' ); ?></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( $pending['core'] ) : ?>
                            <tr>
                                <td><?php esc_html_e( 'WordPress core', 'snapsafe-updates' ); ?></td>
                                <td><?php esc_html_e( 'WordPress', 'snapsafe-updates' ); ?></td>
                                <td><?php echo esc_html( $pending['core']['version'] ); ?></td>
                                <td><?php echo esc_html( $pending['core']['version_new'] ); ?></td>
                                <td><em><?php esc_html_e( 'Core safe-update is not in the MVP — update core from Dashboard > Updates. Auto-snapshot still protects the database.', 'snapsafe-updates' ); ?></em></td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                    <p><button class="button snaps-safe-update-all" id="snaps-safe-update-all"><?php esc_html_e( 'Safe Update All (plugins + themes)', 'snapsafe-updates' ); ?></button></p>
                <?php endif; ?>

                <h2><?php esc_html_e( 'Latest snapshots', 'snapsafe-updates' ); ?></h2>
                <?php $this->render_snapshots_table( array_slice( $snapshots, 0, 10 ) ); ?>
                <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=snapsafe-updates&tab=snapshots' ) ); ?>"><?php esc_html_e( 'View all snapshots →', 'snapsafe-updates' ); ?></a></p>

                <div class="snaps-pro-box">
                    <h2><?php esc_html_e( 'SnapSafe Updates Pro — coming soon', 'snapsafe-updates' ); ?></h2>
                    <p><?php esc_html_e( 'The free version above is complete: snapshots, Safe Update, advisory health checks, manual restore, log, and email alerts. Planned for Pro: automatic rollback on a failed health check, visual screenshot diffing, scheduled safe updates, and a WooCommerce checkout test.', 'snapsafe-updates' ); ?></p>
                </div>
            <?php endif; ?>

            <?php if ( 'snapshots' === $tab ) : ?>
                <h2><?php esc_html_e( 'Snapshots', 'snapsafe-updates' ); ?></h2>
                <div class="notice notice-warning inline"><p><strong><?php esc_html_e( 'Restoring a snapshot also restores the database to the snapshot moment.', 'snapsafe-updates' ); ?></strong> <?php esc_html_e( 'Posts, orders, comments and settings changed after the snapshot will be lost. That is the right trade-off for a broken update — but do not restore casually.', 'snapsafe-updates' ); ?></p></div>
                <?php $this->render_snapshots_table( $snapshots ); ?>
            <?php endif; ?>

            <?php if ( 'log' === $tab ) : ?>
                <h2><?php esc_html_e( 'Update log', 'snapsafe-updates' ); ?></h2>
                <?php if ( empty( $log ) ) : ?>
                    <p><?php esc_html_e( 'No log entries yet.', 'snapsafe-updates' ); ?></p>
                <?php else : ?>
                    <table class="widefat striped">
                        <thead><tr><th><?php esc_html_e( 'Time', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Action', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Item', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Result', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Details', 'snapsafe-updates' ); ?></th></tr></thead>
                        <tbody>
                        <?php foreach ( $log as $entry ) : ?>
                            <tr>
                                <td><?php echo esc_html( $entry['created_at'] ); ?></td>
                                <td><?php echo esc_html( $entry['action'] ); ?></td>
                                <td><?php echo esc_html( $entry['item'] ); ?></td>
                                <td><?php echo esc_html( $entry['result'] ); ?></td>
                                <td><?php echo wp_kses_post( $entry['details'] ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ( 'settings' === $tab ) : ?>
                <h2><?php esc_html_e( 'Settings', 'snapsafe-updates' ); ?></h2>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=snapsafe-updates&tab=settings' ) ); ?>">
                    <?php wp_nonce_field( 'snaps_save_settings' ); ?>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><label for="auto_snapshot"><?php esc_html_e( 'Auto-snapshot before updates', 'snapsafe-updates' ); ?></label></th>
                            <td><input type="checkbox" id="auto_snapshot" name="auto_snapshot" value="1" <?php checked( ! empty( $settings['auto_snapshot'] ) ); ?> /> <span class="description"><?php esc_html_e( 'Snapshot plugins/themes automatically before any update — even updates started from Dashboard > Updates.', 'snapsafe-updates' ); ?></span></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="key_pages"><?php esc_html_e( 'Key pages to health-check', 'snapsafe-updates' ); ?></label></th>
                            <td><textarea id="key_pages" name="key_pages" rows="5" cols="60" class="large-text"><?php echo esc_textarea( $settings['key_pages'] ); ?></textarea><p class="description"><?php esc_html_e( 'One URL per line. Homepage and login are always checked.', 'snapsafe-updates' ); ?></p></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="alert_email"><?php esc_html_e( 'Alert email', 'snapsafe-updates' ); ?></label></th>
                            <td><input type="email" id="alert_email" name="alert_email" value="<?php echo esc_attr( $settings['alert_email'] ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="keep_snapshots"><?php esc_html_e( 'Snapshots to keep', 'snapsafe-updates' ); ?></label></th>
                            <td><input type="number" id="keep_snapshots" name="keep_snapshots" value="<?php echo esc_attr( (int) $settings['keep_snapshots'] ); ?>" min="1" max="50" /> <span class="description"><?php esc_html_e( 'Oldest snapshots are deleted automatically.', 'snapsafe-updates' ); ?></span></td>
                        </tr>
                    </table>
                    <p class="submit"><input type="submit" name="snaps_save_settings" class="button button-primary" value="<?php esc_attr_e( 'Save Settings', 'snapsafe-updates' ); ?>" /></p>
                </form>
                <h2><?php esc_html_e( 'Storage', 'snapsafe-updates' ); ?></h2>
                <p><?php echo esc_html(
                    sprintf(
                        /* translators: %s: snapshot storage directory */
                        __( 'Snapshots are stored in: %s', 'snapsafe-updates' ),
                        snaps_snapshot_base_dir()
                    )
                ); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render the snapshots table (shared by Dashboard and Snapshots tab).
     *
     * @param array $snapshots Snapshot rows.
     */
    private function render_snapshots_table( $snapshots ) {
        if ( empty( $snapshots ) ) {
            echo '<p>' . esc_html__( 'No snapshots yet. Use “Snapshot only” or “Safe Update” to create one.', 'snapsafe-updates' ) . '</p>';
            return;
        }
        ?>
        <table class="widefat striped">
            <thead><tr><th><?php esc_html_e( 'ID', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Item', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Type', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'From → To', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Created', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Size', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Status', 'snapsafe-updates' ); ?></th><th><?php esc_html_e( 'Action', 'snapsafe-updates' ); ?></th></tr></thead>
            <tbody>
            <?php foreach ( $snapshots as $snap ) : ?>
                <tr>
                    <td><?php echo esc_html( (string) $snap['id'] ); ?></td>
                    <td><?php echo esc_html( $snap['name'] ? $snap['name'] : $snap['slug'] ); ?></td>
                    <td><?php echo esc_html( $snap['type'] ); ?></td>
                    <td><?php echo esc_html( $snap['version_from'] . ' → ' . $snap['version_to'] ); ?></td>
                    <td><?php echo esc_html( $snap['created_at'] ); ?></td>
                    <td><?php echo esc_html( size_format( (int) $snap['db_size'] ) ); ?> / <?php echo esc_html( (string) $snap['file_count'] ); ?> <?php esc_html_e( 'files', 'snapsafe-updates' ); ?></td>
                    <td><?php echo esc_html( $snap['status'] ); ?></td>
                    <td>
                        <button class="button snaps-rollback" data-snapshot-id="<?php echo esc_attr( (string) $snap['id'] ); ?>"><?php esc_html_e( 'Restore', 'snapsafe-updates' ); ?></button>
                        <button class="button snaps-delete-snapshot" data-snapshot-id="<?php echo esc_attr( (string) $snap['id'] ); ?>"><?php esc_html_e( 'Delete', 'snapsafe-updates' ); ?></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
