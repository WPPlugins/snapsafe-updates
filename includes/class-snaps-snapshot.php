<?php
/**
 * SnapSafe Updates snapshots.
 *
 * A snapshot is a point-in-time copy of one plugin/theme — its files stored
 * as a ZIP archive (never loose executable PHP) plus a full database dump —
 * stored under wp-content/uploads/snapsafe-updates/snapshots/
 * and recorded in wp_snaps_snapshots. Restoring a snapshot extracts the
 * archive back over the item and restores the database to that moment.
 *
 * Every slug/folder that reaches the filesystem is validated first:
 * traversal segments are rejected and the resolved path must stay inside
 * the intended plugin or theme directory (path containment).
 *
 * @package SnapSafe Updates
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SNAPS_Snapshot {

    /**
     * Snapshots table name.
     *
     * @return string
     */
    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'snaps_snapshots';
    }

    /**
     * Base snapshot directory.
     *
     * @return string
     */
    public static function base_dir() {
        return snaps_snapshot_base_dir();
    }

    /**
     * Generate a long random suffix for snapshot folder names.
     *
     * @return string 32 hex characters.
     */
    public static function random_suffix() {
        try {
            if ( function_exists( 'random_bytes' ) ) {
                return bin2hex( random_bytes( 16 ) );
            }
        } catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
            // Fall through to the WordPress fallback below.
        }
        return wp_generate_password( 32, false );
    }

    /**
     * Validate a database table name so it can be used safely as an SQL
     * identifier (via the %i placeholder in $wpdb->prepare()).
     *
     * Only letters, digits and underscores, 1–64 characters. Anything
     * else (backticks, quotes, spaces, dots) is rejected — a table name
     * like that can never be used safely in a query.
     *
     * @param string $table Raw table name.
     * @return string|false Validated table name, or false if invalid.
     */
    public static function validate_table_name( $table ) {
        $table = (string) $table;
        if ( '' === $table || strlen( $table ) > 64 ) {
            return false;
        }
        if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
            return false;
        }
        return $table;
    }

    /**
     * Validate a plugin/theme slug so it cannot escape its directory.
     *
     * Plugin slugs are a folder, a single plugin file (name.php), or a
     * folder/file.php path. Theme slugs are a single folder name.
     * Rejects traversal segments, backslashes, absolute paths, empty
     * segments and hidden (dot-prefixed) segments.
     *
     * @param string $type plugin|theme|core.
     * @param string $slug Raw slug.
     * @return string|false Validated slug, or false if invalid.
     */
    public static function validate_slug( $type, $slug ) {
        $slug = (string) $slug;
        if ( '' === $slug || false !== strpos( $slug, "\0" ) || false !== strpos( $slug, '\\' ) ) {
            return false;
        }
        if ( '/' === $slug[0] || '.' === $slug[0] ) {
            return false;
        }
        $segments = explode( '/', $slug );
        if ( count( $segments ) > 2 ) {
            return false;
        }
        foreach ( $segments as $segment ) {
            if ( '' === $segment || '.' === $segment || '..' === $segment ) {
                return false;
            }
            if ( '.' === $segment[0] ) {
                return false;
            }
            if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $segment ) ) {
                return false;
            }
        }
        if ( 'theme' === $type ) {
            if ( 1 !== count( $segments ) ) {
                return false;
            }
            return $slug;
        }
        if ( 'plugin' === $type ) {
            if ( 2 === count( $segments ) && '.php' !== substr( $segments[1], -4 ) ) {
                return false;
            }
            return $slug;
        }
        return false;
    }

    /**
     * Is $path inside $base (both resolved with realpath)?
     *
     * @param string $path Path to test.
     * @param string $base Containing directory.
     * @return bool
     */
    public static function path_is_within( $path, $base ) {
        $real_path = realpath( $path );
        $real_base = realpath( $base );
        if ( false === $real_path || false === $real_base ) {
            return false;
        }
        $real_base = trailingslashit( $real_base );
        return 0 === strpos( $real_path, $real_base ) || $real_path === untrailingslashit( $real_base );
    }

    /**
     * Resolve the on-disk source for a plugin or theme, with validation.
     *
     * @param string $type plugin|theme|core.
     * @param string $slug For plugins, the plugin file (e.g. akismet/akismet.php)
     *                     or the folder slug; for themes, the theme slug.
     * @return string|false Absolute real path, or false if it cannot be resolved safely.
     */
    public static function get_source_path( $type, $slug ) {
        $slug = sanitize_text_field( $slug );

        if ( 'plugin' === $type ) {
            $valid = self::validate_slug( 'plugin', $slug );
            if ( false === $valid ) {
                return false;
            }
            // $slug may be "akismet/akismet.php" or just "akismet".
            if ( false !== strpos( $valid, '/' ) ) {
                $folder = dirname( $valid );
                if ( '.' === $folder ) {
                    $candidate = WP_PLUGIN_DIR . '/' . $valid;
                } else {
                    $candidate = WP_PLUGIN_DIR . '/' . $folder;
                }
            } else {
                $candidate = WP_PLUGIN_DIR . '/' . $valid;
            }
            if ( ! file_exists( $candidate ) ) {
                return false;
            }
            $real = realpath( $candidate );
            $root = realpath( WP_PLUGIN_DIR );
            if ( false === $real || false === $root || 0 !== strpos( $real, trailingslashit( $root ) ) ) {
                return false;
            }
            return $real;
        }

        if ( 'theme' === $type ) {
            $valid = self::validate_slug( 'theme', $slug );
            if ( false === $valid ) {
                return false;
            }
            $candidate = trailingslashit( get_theme_root() ) . $valid;
            if ( ! file_exists( $candidate ) ) {
                return false;
            }
            $real = realpath( $candidate );
            $root = realpath( get_theme_root() );
            if ( false === $real || false === $root || 0 !== strpos( $real, trailingslashit( $root ) ) ) {
                return false;
            }
            return $real;
        }

        // Core: no single folder to copy. The DB dump is the
        // snapshot; file restore for core is intentionally out of scope.
        return false;
    }

    /**
     * Current installed version of a plugin/theme, for the snapshot record.
     *
     * @param string $type plugin|theme.
     * @param string $slug Plugin file or theme slug.
     * @return string Version string or ''.
     */
    public static function get_version_from( $type, $slug ) {
        if ( 'plugin' === $type ) {
            if ( ! function_exists( 'get_plugins' ) ) {
                return '';
            }
            $plugins = get_plugins();
            $file    = $slug;
            if ( false === strpos( $file, '/' ) ) {
                // Find the main file inside the folder.
                foreach ( $plugins as $path => $data ) {
                    if ( 0 === strpos( $path, $slug . '/' ) ) {
                        $file = $path;
                        break;
                    }
                }
            }
            return isset( $plugins[ $file ]['Version'] ) ? (string) $plugins[ $file ]['Version'] : '';
        }

        if ( 'theme' === $type ) {
            $theme = wp_get_theme( $slug );
            return $theme && $theme->exists() ? (string) $theme->get( 'Version' ) : '';
        }

        return '';
    }

    /**
     * Human label for a plugin/theme.
     *
     * @param string $type plugin|theme.
     * @param string $slug Plugin file or theme slug.
     * @return string
     */
    public static function get_label( $type, $slug ) {
        if ( 'plugin' === $type ) {
            if ( ! function_exists( 'get_plugins' ) ) {
                return $slug;
            }
            $plugins = get_plugins();
            $file    = $slug;
            if ( false === strpos( $file, '/' ) ) {
                foreach ( $plugins as $path => $data ) {
                    if ( 0 === strpos( $path, $slug . '/' ) ) {
                        $file = $path;
                        break;
                    }
                }
            }
            return isset( $plugins[ $file ]['Name'] ) ? (string) $plugins[ $file ]['Name'] : $slug;
        }
        if ( 'theme' === $type ) {
            $theme = wp_get_theme( $slug );
            return $theme && $theme->exists() ? (string) $theme->get( 'Name' ) : $slug;
        }
        return $slug;
    }

    /**
     * Create a snapshot.
     *
     * @param string $type       plugin|theme|core.
     * @param string $slug       Plugin file / theme slug.
     * @param string $version_to Version being updated to (may be '').
     * @return int|WP_Error Snapshot id on success.
     */
    public static function create( $type, $slug, $version_to = '' ) {
        global $wpdb;

        $type       = in_array( $type, array( 'plugin', 'theme', 'core' ), true ) ? $type : 'plugin';
        $slug       = sanitize_text_field( $slug );
        $version_to = sanitize_text_field( $version_to );

        if ( 'core' !== $type && false === self::validate_slug( $type, $slug ) ) {
            return new WP_Error( 'snaps_snapshot_slug', __( 'Invalid item slug — path traversal is not allowed.', 'snapsafe-updates' ) );
        }

        $base = self::base_dir();
        if ( ! file_exists( $base ) ) {
            wp_mkdir_p( $base );
        }
        // Writability via WP_Filesystem (WordPress.org requires the
        // Filesystem API instead of a direct is_writable() call).
        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        global $wp_filesystem;
        if ( ! $wp_filesystem ) {
            WP_Filesystem();
        }
        if ( ! $wp_filesystem || ! $wp_filesystem->is_writable( $base ) ) {
            return new WP_Error( 'snaps_snapshot_dir', __( 'Snapshot directory is not writable.', 'snapsafe-updates' ) );
        }

        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'snaps_snapshot_zip', __( 'Snapshots need the PHP ZipArchive extension, which is not available on this server.', 'snapsafe-updates' ) );
        }

        $stamp     = current_time( 'Ymd-His' ) . '-' . self::random_suffix();
        $safe_slug = sanitize_file_name( str_replace( '/', '-', $slug ) );
        $dir_name  = $stamp . '-' . $type . '-' . $safe_slug;
        $dest_dir  = trailingslashit( $base ) . $dir_name;

        if ( ! wp_mkdir_p( $dest_dir ) ) {
            return new WP_Error( 'snaps_snapshot_dir', __( 'Could not create snapshot folder.', 'snapsafe-updates' ) );
        }

        // 1. Archive files into files.zip (plugins + themes only; core is
        // DB-only). Files are stored as a zip archive, never as loose
        // executable PHP under uploads.
        $file_count   = 0;
        $archive_file = trailingslashit( $dest_dir ) . 'files.zip';
        $source       = self::get_source_path( $type, $slug );
        if ( $source ) {
            $zip = new ZipArchive();
            if ( true !== $zip->open( $archive_file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
                self::delete_recursive( $dest_dir );
                return new WP_Error( 'snaps_snapshot_zip', __( 'Could not create the snapshot archive.', 'snapsafe-updates' ) );
            }
            if ( is_file( $source ) && ! is_link( $source ) ) {
                $zip->addFile( $source, basename( $source ) );
                $file_count = 1;
            } else {
                $file_count = self::zip_recursive( $source, $zip, '' );
            }
            $zip->close();
            if ( 0 === $file_count ) {
                // An empty archive is useless; keep it anyway for core-style
                // DB-only snapshots only when there was no source at all.
                if ( ! file_exists( $archive_file ) ) {
                    self::delete_recursive( $dest_dir );
                    return new WP_Error( 'snaps_snapshot_zip', __( 'No files were found to snapshot.', 'snapsafe-updates' ) );
                }
            }
        }

        // 2. Dump the database (full dump — see TESTING.md for the trade-off).
        $db_file = trailingslashit( $dest_dir ) . 'db.sql';
        $db_size = self::dump_database( $db_file );
        if ( false === $db_size ) {
            self::delete_recursive( $dest_dir );
            return new WP_Error( 'snaps_snapshot_db', __( 'Database dump failed. Snapshot was not created.', 'snapsafe-updates' ) );
        }

        $table = self::table_name();
        $inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $table,
            array(
                'type'         => $type,
                'slug'         => $slug,
                'name'         => self::get_label( $type, $slug ),
                'version_from' => self::get_version_from( $type, $slug ),
                'version_to'   => $version_to,
                'path'         => $dest_dir,
                'db_file'      => $db_file,
                'archive_file' => $source ? $archive_file : '',
                'file_count'   => (int) $file_count,
                'db_size'      => (int) $db_size,
                'status'       => 'complete',
                'created_at'   => current_time( 'mysql' ),
            ),
            array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
        );

        if ( ! $inserted ) {
            self::delete_recursive( $dest_dir );
            return new WP_Error( 'snaps_snapshot_db', __( 'Could not record the snapshot in the database.', 'snapsafe-updates' ) );
        }

        $snapshot_id = (int) $wpdb->insert_id;

        SNAPS_Logger::log(
            'snapshot',
            $slug,
            'success',
            sprintf(
                /* translators: %1$d: snapshot id, %2$s: item name, %3$d: file count, %4$s: database size */
                __( 'Snapshot #%1$d created for %2$s (%3$d files, DB %4$s).', 'snapsafe-updates' ),
                $snapshot_id,
                self::get_label( $type, $slug ),
                $file_count,
                size_format( $db_size )
            )
        );

        // Prune old snapshots, keeping the configured count.
        $settings = snaps_get_settings();
        self::prune( max( 1, (int) $settings['keep_snapshots'] ) );

        return $snapshot_id;
    }

    /**
     * Get one snapshot row.
     *
     * @param int $id Snapshot id.
     * @return array|null
     */
    public static function get( $id ) {
        global $wpdb;
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", (int) $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ARRAY_A
        );
        return $row ? $row : null;
    }

    /**
     * Get snapshots, newest first.
     *
     * @param int $limit Number of rows.
     * @return array
     */
    public static function get_all( $limit = 50 ) {
        global $wpdb;
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare( "SELECT * FROM $table ORDER BY id DESC LIMIT %d", max( 1, (int) $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ARRAY_A
        );
        return is_array( $rows ) ? $rows : array();
    }

    /**
     * Delete a snapshot: its files on disk and its DB row.
     *
     * @param int $id Snapshot id.
     * @return bool
     */
    public static function delete( $id ) {
        global $wpdb;
        $row = self::get( $id );
        if ( ! $row ) {
            return false;
        }
        if ( ! empty( $row['path'] ) && file_exists( $row['path'] ) ) {
            // Only delete inside our own snapshots base directory.
            if ( self::path_is_within( $row['path'], self::base_dir() ) || trailingslashit( realpath( $row['path'] ) ) === trailingslashit( realpath( self::base_dir() ) ) ) {
                self::delete_recursive( $row['path'] );
            }
        }
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->delete( $table, array( 'id' => (int) $id ), array( '%d' ) );
        if ( $deleted ) {
            SNAPS_Logger::log(
                'delete',
                $row['slug'],
                'success',
                sprintf(
                    /* translators: %d: snapshot id */
                    __( 'Snapshot #%d deleted.', 'snapsafe-updates' ),
                    (int) $id
                )
            );
        }
        return (bool) $deleted;
    }

    /**
     * Keep only the newest $keep snapshots; delete older ones.
     *
     * @param int $keep Number to keep.
     */
    public static function prune( $keep = 10 ) {
        global $wpdb;
        $keep  = max( 1, (int) $keep );
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $old = $wpdb->get_col(
            $wpdb->prepare( "SELECT id FROM $table ORDER BY id DESC LIMIT 1000 OFFSET %d", $keep ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        );
        if ( is_array( $old ) ) {
            foreach ( $old as $id ) {
                self::delete( (int) $id );
            }
        }
    }

    /**
     * Add a directory tree to a ZipArchive, skipping symlinks.
     *
     * Symlinked files and directories are never followed or archived:
     * a symlink inside a plugin could otherwise pull arbitrary readable
     * files from elsewhere on the server into snapshot storage.
     *
     * @param string     $src  Source directory (real path).
     * @param ZipArchive $zip  Open archive.
     * @param string     $root Path inside the archive built so far.
     * @return int Number of files added.
     */
    public static function zip_recursive( $src, $zip, $root ) {
        $count = 0;
        $items = scandir( $src );
        if ( ! is_array( $items ) ) {
            return 0;
        }
        foreach ( $items as $item ) {
            if ( '.' === $item || '..' === $item ) {
                continue;
            }
            $src_path = $src . '/' . $item;
            // Never follow symlinks.
            if ( is_link( $src_path ) ) {
                continue;
            }
            $zip_path = '' === $root ? $item : $root . '/' . $item;
            if ( is_dir( $src_path ) ) {
                $count += self::zip_recursive( $src_path, $zip, $zip_path );
            } elseif ( is_file( $src_path ) ) {
                if ( $zip->addFile( $src_path, $zip_path ) ) {
                    $count++;
                }
            }
        }
        return $count;
    }

    /**
     * WordPress Filesystem API instance, or false if it cannot initialise
     * with a usable method.
     *
     * Only the 'direct' method is used here: the other methods (FTP,
     * FTPSockets, SSH2) need stored credentials and an open connection,
     * and an unconnected FTPext instance fatals instead of returning
     * false (seen live: ftp_fget() TypeError on a host where
     * WP_Filesystem() picked ftpext). When direct is unavailable the
     * caller falls back to a verified PHP copy().
     *
     * @return WP_Filesystem_Base|false
     */
    private static function filesystem() {
        global $wp_filesystem;
        if ( isset( $wp_filesystem ) && is_object( $wp_filesystem ) && isset( $wp_filesystem->method ) && 'direct' === $wp_filesystem->method ) {
            return $wp_filesystem;
        }
        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ( function_exists( 'WP_Filesystem' ) && WP_Filesystem() ) {
            global $wp_filesystem;
            if ( isset( $wp_filesystem ) && is_object( $wp_filesystem ) && isset( $wp_filesystem->method ) && 'direct' === $wp_filesystem->method ) {
                return $wp_filesystem;
            }
        }
        return false;
    }

    /**
     * Copy one file, via the WordPress Filesystem API when it is
     * available, with the result verified. Falls back to a direct copy
     * only when the Filesystem API cannot initialise (e.g. a host that
     * needs FTP credentials) — the result is still checked by the
     * caller, so a failed copy is never silently ignored.
     *
     * @param string $src Source file.
     * @param string $dst Destination file.
     * @return bool True on success.
     */
    public static function copy_file( $src, $dst ) {
        $fs = self::filesystem();
        if ( false !== $fs && method_exists( $fs, 'copy' ) ) {
            try {
                if ( $fs->copy( $src, $dst, true ) ) {
                    return true;
                }
            } catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
                // Filesystem API failed — fall through to a direct copy.
            } catch ( Error $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
                // Same: a broken filesystem object must never fatal a restore.
            }
        }
        return copy( $src, $dst ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
    }

    /**
     * Recursively copy a directory, skipping symlinks.
     *
     * Used only to move validated, freshly extracted restore staging
     * files into place. Symlinks are never followed or recreated.
     * Every copy goes through the WordPress Filesystem API when it is
     * available (see copy_file()) and every failure is counted: if any
     * file fails to copy, a WP_Error is returned so a partial restore
     * is never reported as successful (WordPress.org review, round 2).
     *
     * @param string $src Source directory.
     * @param string $dst Destination directory.
     * @return int|WP_Error Number of files copied, or a WP_Error if any copy failed.
     */
    public static function copy_recursive( $src, $dst ) {
        $count  = 0;
        $failed = 0;
        if ( ! file_exists( $dst ) ) {
            wp_mkdir_p( $dst );
        }
        $items = scandir( $src );
        if ( ! is_array( $items ) ) {
            return new WP_Error( 'snaps_copy_failed', __( 'Could not read the snapshot staging folder during restore.', 'snapsafe-updates' ) );
        }
        foreach ( $items as $item ) {
            if ( '.' === $item || '..' === $item ) {
                continue;
            }
            $src_path = $src . '/' . $item;
            $dst_path = $dst . '/' . $item;
            // Never follow symlinks.
            if ( is_link( $src_path ) ) {
                continue;
            }
            if ( is_dir( $src_path ) ) {
                $sub = self::copy_recursive( $src_path, $dst_path );
                if ( is_wp_error( $sub ) ) {
                    return $sub;
                }
                $count += $sub;
            } elseif ( is_file( $src_path ) ) {
                if ( self::copy_file( $src_path, $dst_path ) ) {
                    $count++;
                } else {
                    $failed++;
                }
            }
        }
        if ( $failed > 0 ) {
            return new WP_Error(
                'snaps_copy_failed',
                sprintf(
                    /* translators: %d: number of files that failed to copy */
                    __( 'Restore failed: %d file(s) could not be copied. The restore is incomplete — check the snapshot and try again.', 'snapsafe-updates' ),
                    $failed
                )
            );
        }
        return $count;
    }

    /**
     * Recursively delete a file or directory.
     *
     * Refuses to delete WordPress roots, the plugins/themes directories,
     * or the snapshots base directory itself, so a bad path can never
     * wipe a whole installation.
     *
     * @param string $path Path to delete.
     */
    public static function delete_recursive( $path ) {
        if ( is_file( $path ) || is_link( $path ) ) {
            unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            return;
        }
        if ( ! is_dir( $path ) ) {
            return;
        }
        $real = realpath( $path );
        if ( false !== $real ) {
            $protected = array();
            foreach ( array( ABSPATH, WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root(), self::base_dir() ) as $guard ) {
                $g = realpath( $guard );
                if ( false !== $g ) {
                    $protected[] = $g;
                }
            }
            if ( in_array( $real, $protected, true ) ) {
                return;
            }
        }
        $items = scandir( $path );
        if ( is_array( $items ) ) {
            foreach ( $items as $item ) {
                if ( '.' === $item || '..' === $item ) {
                    continue;
                }
                self::delete_recursive( $path . '/' . $item );
            }
        }
        rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
    }

    /**
     * Escape a value for inclusion in a SQL dump.
     *
     * @param mixed $value Value from the database.
     * @return string Escaped SQL literal.
     */
    private static function escape_value( $value ) {
        if ( is_null( $value ) ) {
            return 'NULL';
        }
        // Numbers stay unquoted; everything else is a quoted, escaped string.
        if ( is_int( $value ) || is_float( $value ) ) {
            return (string) $value;
        }
        $value = (string) $value;
        $value = str_replace( array( '\\', "\0", "\n", "\r", "'", '"', "\x1a" ), array( '\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z' ), $value );
        return "'" . $value . "'";
    }

    /**
     * Dump every table in the current database to $file.
     *
     * Pure-PHP dump (no mysqldump dependency): SHOW CREATE TABLE plus
     * batched INSERTs of 100 rows. Works on shared hosting where shell
     * access / mysqldump is unavailable.
     *
     * @param string $file Absolute path to write db.sql to.
     * @return int|false File size in bytes, or false on failure.
     */
    public static function dump_database( $file ) {
        global $wpdb;

        $handle = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if ( false === $handle ) {
            return false;
        }

        fwrite( $handle, "-- SnapSafe Updates database snapshot\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        fwrite( $handle, "-- Created: " . current_time( 'mysql' ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        fwrite( $handle, "-- Database: " . DB_NAME . "\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        fwrite( $handle, "SET FOREIGN_KEY_CHECKS=0;\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $tables = $wpdb->get_col( 'SHOW TABLES' );
        if ( ! is_array( $tables ) ) {
            fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            return false;
        }

        foreach ( $tables as $table ) {
            // Table names come from SHOW TABLES (the database's own table
            // list), never from user input — but a table name is an SQL
            // identifier, so it is still validated before it is used: only
            // letters, digits and underscores. A table with any other
            // characters in its name is skipped, not dumped.
            $table = self::validate_table_name( $table );
        if ( false === $table ) {
            continue;
        }
        // DROP + CREATE.
        fwrite( $handle, 'DROP TABLE IF EXISTS `' . $table . "`;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        // SHOW CREATE TABLE is a read, not a schema change (the
        // SchemaChange warning is a false positive here); the table name
        // is a validated identifier passed via the %i placeholder, and a
        // full-database dump has no WP API — direct queries are inherent,
        // and caching a point-in-time dump would be wrong.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
        $create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
        if ( $create && isset( $create[1] ) ) {
            fwrite( $handle, $create[1] . ";\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        }

        // Rows, in batches of 100.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
        if ( $total <= 0 ) {
            continue;
        }
        $offset = 0;
        while ( $offset < $total ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d, 100', $table, $offset ), ARRAY_N );
                if ( ! is_array( $rows ) || empty( $rows ) ) {
                    break;
                }
                $values = array();
                foreach ( $rows as $row ) {
                    $escaped = array_map( array( __CLASS__, 'escape_value' ), $row );
                    $values[] = '(' . implode( ',', $escaped ) . ')';
                }
                fwrite( $handle, "INSERT INTO `$table` VALUES " . implode( ",\n", $values ) . ";\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                $offset += count( $rows );
            }
            fwrite( $handle, "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        }

        fwrite( $handle, "SET FOREIGN_KEY_CHECKS=1;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

        $size = filesize( $file );
        return false === $size ? false : (int) $size;
    }
}
