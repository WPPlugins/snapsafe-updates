<?php
/**
 * SnapSafe Updates rollback.
 *
 * Restores a snapshot: extracts the snapshot's files.zip archive back
 * over the updated plugin/theme, then restores the database from the
 * snapshot's db.sql.
 *
 * Every path is validated before it is read, written or deleted: the
 * snapshot folder must live inside our snapshots base directory, the
 * restore target must stay inside the plugins or themes directory, and
 * archive entries are rejected if they try to escape the target.
 *
 * WARNING (also shown in the admin UI): restoring the database returns
 * EVERY table to the snapshot moment. Any posts, orders, comments or
 * settings changed after the snapshot was taken are lost. That is the
 * correct trade-off for a broken update, but the owner must know it.
 *
 * @package SnapSafe Updates
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SNAPS_Rollback {

    /**
     * Restore a snapshot by id.
     *
     * @param int  $snapshot_id Snapshot id.
     * @param bool $restore_db  Whether to restore the database as well.
     * @return true|WP_Error True on success.
     */
    public static function restore( $snapshot_id, $restore_db = true ) {
        $snapshot = SNAPS_Snapshot::get( (int) $snapshot_id );
        if ( ! $snapshot ) {
            return new WP_Error( 'snaps_rollback_missing', __( 'Snapshot not found.', 'snapsafe-updates' ) );
        }

        $label = $snapshot['name'] ? $snapshot['name'] : $snapshot['slug'];

        // 1. Restore files.
        $files_result = self::restore_files( $snapshot );
        if ( is_wp_error( $files_result ) ) {
            SNAPS_Logger::log( 'rollback', $snapshot['slug'], 'failed', $files_result->get_error_message() );
            return $files_result;
        }

        // 2. Restore the database (unless the caller opted out).
        if ( $restore_db ) {
            if ( empty( $snapshot['db_file'] ) || ! file_exists( $snapshot['db_file'] ) ) {
                $error = new WP_Error( 'snaps_rollback_db', __( 'Snapshot database file is missing — files were restored, database was not.', 'snapsafe-updates' ) );
                SNAPS_Logger::log( 'rollback', $snapshot['slug'], 'failed', $error->get_error_message() );
                return $error;
            }
            $db_result = self::restore_database( $snapshot['db_file'] );
            if ( is_wp_error( $db_result ) ) {
                SNAPS_Logger::log( 'rollback', $snapshot['slug'], 'failed', $db_result->get_error_message() );
                return $db_result;
            }
        }

        // Mark the snapshot as restored (kept, so it can be restored again).
        global $wpdb;

        // The database restore rewinds the snapshots table itself: the
        // restored snapshot's own row was recorded AFTER its db.sql dump
        // was taken, so the rewind wiped it — and newer snapshots' rows
        // are gone too, leaving their folders orphaned on disk. Re-record
        // the restored snapshot (marked 'restored') and delete orphan
        // folders that no longer have a database row.
        if ( $restore_db && ! SNAPS_Snapshot::get( (int) $snapshot_id ) ) {
            $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                SNAPS_Snapshot::table_name(),
                array(
                    'id'           => (int) $snapshot['id'],
                    'type'         => $snapshot['type'],
                    'slug'         => $snapshot['slug'],
                    'name'         => $snapshot['name'],
                    'version_from' => $snapshot['version_from'],
                    'version_to'   => $snapshot['version_to'],
                    'path'         => $snapshot['path'],
                    'db_file'      => $snapshot['db_file'],
                    'archive_file' => isset( $snapshot['archive_file'] ) ? $snapshot['archive_file'] : '',
                    'file_count'   => (int) $snapshot['file_count'],
                    'db_size'      => (int) $snapshot['db_size'],
                    'status'       => 'restored',
                    'created_at'   => $snapshot['created_at'],
                ),
                array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
            );
        }
        self::prune_orphan_folders();

        $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            SNAPS_Snapshot::table_name(),
            array( 'status' => 'restored' ),
            array( 'id' => (int) $snapshot_id ),
            array( '%s' ),
            array( '%d' )
        );

        SNAPS_Logger::log(
            'rollback',
            $snapshot['slug'],
            'success',
            sprintf(
                /* translators: %1$d: snapshot id, %2$s: item name, %3$s: " + database" or " only — database kept as-is" */
                __( 'Snapshot #%1$d restored for %2$s (files%3$s).', 'snapsafe-updates' ),
                (int) $snapshot_id,
                $label,
                $restore_db ? __( ' + database', 'snapsafe-updates' ) : __( ' only — database kept as-is', 'snapsafe-updates' )
            )
        );

        return true;
    }

    /**
     * Resolve a restore target for a plugin/theme, with containment.
     *
     * Returns the absolute target path, or false. The target's parent
     * must be the plugins directory (for plugins) or the theme root
     * (for themes) — never anything else.
     *
     * @param string $type plugin|theme.
     * @param string $slug Plugin file or theme slug.
     * @return string|false
     */
    private static function resolve_target( $type, $slug ) {
        $valid = SNAPS_Snapshot::validate_slug( $type, $slug );
        if ( false === $valid ) {
            return false;
        }
        if ( 'plugin' === $type ) {
            $root = realpath( WP_PLUGIN_DIR );
            if ( false === $root ) {
                return false;
            }
            $folder = ( false !== strpos( $valid, '/' ) ) ? dirname( $valid ) : $valid;
            if ( '.' === $folder ) {
                return false;
            }
            // A single-file plugin restores to its file, not a folder.
            if ( 1 === count( explode( '/', $valid ) ) && '.php' === substr( $valid, -4 ) ) {
                return trailingslashit( $root ) . $valid;
            }
            return trailingslashit( $root ) . $folder;
        }
        $root = realpath( get_theme_root() );
        if ( false === $root ) {
            return false;
        }
        return trailingslashit( $root ) . $valid;
    }

    /**
     * Restore files from a snapshot row.
     *
     * The snapshot's files.zip is validated entry by entry, extracted to
     * a staging folder inside our snapshots base, and only then copied
     * into the validated target. Nothing is ever written outside the
     * plugins or themes directory.
     *
     * @param array $snapshot Snapshot DB row.
     * @return true|WP_Error
     */
    public static function restore_files( $snapshot ) {
        $type = $snapshot['type'];
        $slug = $snapshot['slug'];

        // Core snapshots are DB-only — nothing to restore on disk.
        if ( 'core' === $type ) {
            return true;
        }

        if ( false === SNAPS_Snapshot::validate_slug( $type, $slug ) ) {
            return new WP_Error( 'snaps_rollback_slug', __( 'Invalid snapshot slug — path traversal is not allowed.', 'snapsafe-updates' ) );
        }

        // The snapshot folder itself must live inside our base directory.
        $base_real = realpath( SNAPS_Snapshot::base_dir() );
        $snap_real = ! empty( $snapshot['path'] ) ? realpath( $snapshot['path'] ) : false;
        if ( false === $base_real || false === $snap_real || 0 !== strpos( $snap_real, trailingslashit( $base_real ) ) ) {
            return new WP_Error( 'snaps_rollback_path', __( 'Snapshot folder is outside the snapshots directory — refusing to restore.', 'snapsafe-updates' ) );
        }

        $archive = ! empty( $snapshot['archive_file'] ) ? $snapshot['archive_file'] : trailingslashit( $snapshot['path'] ) . 'files.zip';
        // The archive must be the files.zip inside this snapshot folder.
        $archive_real = realpath( $archive );
        if ( false === $archive_real || 0 !== strpos( $archive_real, trailingslashit( $snap_real ) ) || 'files.zip' !== basename( $archive_real ) ) {
            return new WP_Error( 'snaps_rollback_files', __( 'Snapshot archive is missing or outside the snapshot folder.', 'snapsafe-updates' ) );
        }
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'snaps_rollback_zip', __( 'Restoring snapshots needs the PHP ZipArchive extension, which is not available on this server.', 'snapsafe-updates' ) );
        }

        $target = self::resolve_target( $type, $slug );
        if ( false === $target ) {
            return new WP_Error( 'snaps_rollback_target', __( 'Could not resolve a safe restore target for this item.', 'snapsafe-updates' ) );
        }

        // Validate every archive entry before extracting anything.
        $zip = new ZipArchive();
        if ( true !== $zip->open( $archive_real ) ) {
            return new WP_Error( 'snaps_rollback_files', __( 'Could not open the snapshot archive.', 'snapsafe-updates' ) );
        }
        $entries = array();
        for ( $i = 0; $i < $zip->numFiles; $i++ ) {
            $name = $zip->getNameIndex( $i );
            if ( false === $name || '' === $name ) {
                continue;
            }
            // Reject absolute paths, drive letters, backslashes and traversal.
            if ( '/' === $name[0] || '\\' === $name[0] || false !== strpos( $name, '\\' ) || false !== strpos( $name, '..' ) || preg_match( '/^[A-Za-z]:/', $name ) ) {
                $zip->close();
                return new WP_Error( 'snaps_rollback_files', __( 'Snapshot archive contains an unsafe file path — refusing to restore.', 'snapsafe-updates' ) );
            }
            $entries[] = $name;
        }
        if ( empty( $entries ) ) {
            $zip->close();
            return new WP_Error( 'snaps_rollback_files', __( 'Snapshot archive is empty.', 'snapsafe-updates' ) );
        }

        // Extract to a staging folder inside our snapshots base, then
        // copy the validated staging tree into the target.
        $staging = trailingslashit( SNAPS_Snapshot::base_dir() ) . 'restore-tmp-' . SNAPS_Snapshot::random_suffix();
        if ( ! wp_mkdir_p( $staging ) ) {
            $zip->close();
            return new WP_Error( 'snaps_rollback_files', __( 'Could not create a staging folder for the restore.', 'snapsafe-updates' ) );
        }
        if ( true !== $zip->extractTo( $staging ) ) {
            $zip->close();
            SNAPS_Snapshot::delete_recursive( $staging );
            return new WP_Error( 'snaps_rollback_files', __( 'Could not extract the snapshot archive.', 'snapsafe-updates' ) );
        }
        $zip->close();

        $ok = false;
        if ( '.php' === substr( $target, -4 ) && 1 === count( array_filter( $entries, function ( $e ) {
            return '/' !== substr( $e, -1 );
        } ) ) ) {
            // Single-file plugin: the one archived file goes to the file path.
            $file_entries = array_values( array_filter( $entries, function ( $e ) {
                return '/' !== substr( $e, -1 );
            } ) );
            $src_file = trailingslashit( $staging ) . $file_entries[0];
            if ( is_file( $src_file ) && ! is_link( $src_file ) ) {
                wp_mkdir_p( dirname( $target ) );
                $ok = SNAPS_Snapshot::copy_file( $src_file, $target );
            }
        } else {
            // Folder target: replace the current copy with the staged tree.
            if ( file_exists( $target ) ) {
                SNAPS_Snapshot::delete_recursive( $target );
            }
            wp_mkdir_p( $target );
            $copied = SNAPS_Snapshot::copy_recursive( $staging, $target );
            if ( is_wp_error( $copied ) ) {
                SNAPS_Snapshot::delete_recursive( $staging );
                return $copied;
            }
            $ok = $copied > 0;
        }

        SNAPS_Snapshot::delete_recursive( $staging );

        if ( ! $ok ) {
            return new WP_Error( 'snaps_rollback_files', __( 'No files were restored from the snapshot.', 'snapsafe-updates' ) );
        }

        return true;
    }

    /**
     * Delete snapshot folders on disk that no longer have a database row.
     *
     * After a database restore, newer snapshots' rows are gone (rewound)
     * but their folders remain. They are invisible in the UI and can never
     * be deleted from it, so remove them here. Only directories directly
     * under the snapshots base dir are considered; index.php/.htaccess
     * guard files are files, not directories, and are left alone.
     *
     * @return int Number of orphan folders deleted.
     */
    public static function prune_orphan_folders() {
        $base = SNAPS_Snapshot::base_dir();
        if ( ! is_dir( $base ) ) {
            return 0;
        }
        $rows  = SNAPS_Snapshot::get_all( 1000 );
        $known = array();
        foreach ( $rows as $row ) {
            if ( ! empty( $row['path'] ) ) {
                $known[ untrailingslashit( $row['path'] ) ] = true;
            }
        }
        $deleted = 0;
        $items   = scandir( $base );
        if ( ! is_array( $items ) ) {
            return 0;
        }
        foreach ( $items as $item ) {
            if ( '.' === $item || '..' === $item ) {
                continue;
            }
            $path = trailingslashit( $base ) . $item;
            if ( ! is_dir( $path ) ) {
                continue;
            }
            if ( ! isset( $known[ untrailingslashit( $path ) ] ) ) {
                SNAPS_Snapshot::delete_recursive( $path );
                $deleted++;
            }
        }
        return $deleted;
    }

    /**
     * Is a dump statement safe to execute?
     *
     * Allowlist: SET FOREIGN_KEY_CHECKS, DROP TABLE IF EXISTS, CREATE
     * TABLE, INSERT INTO — each with a table name that is a plain SQL
     * identifier (letters, digits, underscores only, 1–64 chars).
     * Anything else (UPDATE, DELETE, GRANT, SELECT, UNION, a second
     * statement, a table name with backticks/quotes/spaces) is refused.
     *
     * @param string $statement Trimmed SQL statement (no trailing ";").
     * @return bool
     */
    private static function is_allowed_dump_statement( $statement ) {
        if ( 1 === preg_match( '/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]$/i', $statement ) ) {
            return true;
        }
        if ( 1 === preg_match( '/^DROP\s+TABLE\s+IF\s+EXISTS\s+`([A-Za-z0-9_]{1,64})`$/i', $statement, $m ) ) {
            return true;
        }
        if ( 1 === preg_match( '/^CREATE\s+TABLE\s+`([A-Za-z0-9_]{1,64})`\s*\(/i', $statement ) ) {
            return true;
        }
        if ( 1 === preg_match( '/^INSERT\s+INTO\s+`([A-Za-z0-9_]{1,64})`\s+VALUES\s*\(/i', $statement ) ) {
            return true;
        }
        return false;
    }

    /**
     * Restore the database from a db.sql dump file.
     *
     * Executes the dump statement by statement. The dump was written by
     * SNAPS_Snapshot::dump_database() with one statement per line-group and
     * statements terminated by ";\n", so splitting on that boundary is
     * reliable for dumps this plugin creates. Do NOT feed it an arbitrary
     * hand-edited SQL file.
     *
     * @param string $file Absolute path to db.sql.
     * @return true|WP_Error
     */
    public static function restore_database( $file ) {
        global $wpdb;

        if ( ! file_exists( $file ) || ! is_readable( $file ) ) {
            return new WP_Error( 'snaps_rollback_db', __( 'Database dump file is not readable.', 'snapsafe-updates' ) );
        }

        // The dump must live inside our snapshots base directory.
        $base_real = realpath( SNAPS_Snapshot::base_dir() );
        $file_real = realpath( $file );
        if ( false === $base_real || false === $file_real || 0 !== strpos( $file_real, trailingslashit( $base_real ) ) ) {
            return new WP_Error( 'snaps_rollback_db', __( 'Refusing to restore: database file is outside the snapshots directory.', 'snapsafe-updates' ) );
        }

        $sql = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ( false === $sql || '' === trim( $sql ) ) {
            return new WP_Error( 'snaps_rollback_db', __( 'Database dump file is empty.', 'snapsafe-updates' ) );
        }

        // Safety: refuse a dump that does not look like a SnapSafe Updates dump.
        if ( false === strpos( $sql, 'SnapSafe Updates database snapshot' ) ) {
            return new WP_Error( 'snaps_rollback_db', __( 'Refusing to restore: file is not a SnapSafe Updates database snapshot.', 'snapsafe-updates' ) );
        }

        $statements = preg_split( "/;\s*\n/", $sql );
        if ( ! is_array( $statements ) ) {
            return new WP_Error( 'snaps_rollback_db', __( 'Could not parse the database dump.', 'snapsafe-updates' ) );
        }

        $executed = 0;
        $errors   = array();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );

        foreach ( $statements as $statement ) {
            $statement = trim( $statement );
            if ( '' === $statement ) {
                continue;
            }
            // Skip comments and the SET lines (already handled / harmless).
            if ( 0 === strpos( $statement, '--' ) ) {
                continue;
            }
            // Allowlist validation: a dump statement must be exactly one
            // of SET FOREIGN_KEY_CHECKS, DROP TABLE IF EXISTS, CREATE
            // TABLE or INSERT INTO, with a table name that is a plain
            // identifier (letters, digits, underscores only). Anything
            // else is refused, never executed. The dump comes only from
            // our own files (marker + path containment checked above),
            // but a hand-edited or corrupted dump must never be able to
            // run arbitrary SQL through the restore.
            if ( ! self::is_allowed_dump_statement( $statement ) ) {
                $errors[] = __( 'Refused unsafe statement in database dump: ', 'snapsafe-updates' ) . substr( $statement, 0, 80 );
                continue;
            }
            // NOTE: $statement is a complete statement (DROP / CREATE /
            // INSERT) from a dump this plugin wrote itself
            // (SNAPS_Snapshot::dump_database()), validated above against
            // the allowlist; its values were escaped at dump time. There
            // is no variable data to bind, so $wpdb->prepare() with
            // placeholders does not apply here — executing the whole
            // statement is the only way to restore a dump, and the
            // allowlist above is what makes it safe.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $result = $wpdb->query( $statement );
            if ( false === $result ) {
                $errors[] = $wpdb->last_error ? $wpdb->last_error : substr( $statement, 0, 80 );
                // Keep going: one failed INSERT should not abort the rest
                // of the restore. Errors are reported below.
            } else {
                $executed++;
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );

        if ( ! empty( $errors ) ) {
            return new WP_Error(
                'snaps_rollback_db_partial',
                sprintf(
                    /* translators: %1$d: statements executed, %2$d: errors, %3$s: first error */
                    __( 'Database restore finished with %1$d statements executed and %2$d errors. First error: %3$s', 'snapsafe-updates' ),
                    $executed,
                    count( $errors ),
                    $errors[0]
                )
            );
        }

        return true;
    }
}
