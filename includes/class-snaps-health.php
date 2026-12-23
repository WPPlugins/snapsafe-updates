<?php
/**
 * SnapSafe Updates health checks.
 *
 * MVP checks use the WordPress HTTP API only — no external screenshot
 * service, no staging copy. A check fails if the site stops answering,
 * returns a server error, returns an empty body, or contains a fatal /
 * critical-error marker. Visual screenshot diffing is not included in
 * the free version (planned for Pro).
 *
 * @package SnapSafe Updates
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SNAPS_Health {

    /**
     * Strings that mean the site is broken, even if it returned HTTP 200.
     *
     * @var array
     */
    private static $fatal_markers = array(
        'There has been a critical error',
        'Fatal error',
        'Parse error',
        'Allowed memory size of',
        'Uncaught Error',
        'WordPress database error',
    );

    /**
     * Run the full health-check suite.
     *
     * @param array $key_pages URLs to check (defaults to the settings list).
     * @return array { passed: bool, checks: array[] }
     */
    public static function run_checks( $key_pages = array() ) {
        if ( empty( $key_pages ) ) {
            $settings  = snaps_get_settings();
            $key_pages = self::parse_key_pages( $settings['key_pages'] );
        }

        $checks = array();

        // 1. Homepage — critical.
        $checks[] = self::check_url( home_url( '/' ), __( 'Homepage', 'snapsafe-updates' ), true );

        // 2. Login page — critical. A broken login locks the owner out.
        $checks[] = self::check_url( wp_login_url(), __( 'Login page', 'snapsafe-updates' ), true );

        // 3. Configured key pages — non-critical individually, but a 500
        //    on any of them is still a failure of that check.
        foreach ( $key_pages as $url ) {
            $url = esc_url_raw( trim( $url ) );
            if ( '' === $url ) {
                continue;
            }
            // Skip duplicates of home / login.
            if ( untrailingslashit( $url ) === untrailingslashit( home_url( '/' ) ) ) {
                continue;
            }
            if ( untrailingslashit( $url ) === untrailingslashit( wp_login_url() ) ) {
                continue;
            }
            $checks[] = self::check_url( $url, $url, false );
        }

        // 4. Error log — did a new fatal appear in the last 2 minutes?
        $checks[] = self::check_error_log();

        $passed = true;
        foreach ( $checks as $check ) {
            if ( 'fail' === $check['status'] && ! empty( $check['critical'] ) ) {
                $passed = false;
                break;
            }
            // A 500 on a key page is also a hard failure.
            if ( 'fail' === $check['status'] && isset( $check['code'] ) && $check['code'] >= 500 ) {
                $passed = false;
                break;
            }
        }

        return array(
            'passed' => $passed,
            'checks' => $checks,
        );
    }

    /**
     * Parse the key-pages textarea (one URL per line) into a list.
     *
     * @param string $raw Raw textarea value.
     * @return array
     */
    public static function parse_key_pages( $raw ) {
        $lines = preg_split( "/\r\n|\r|\n/", (string) $raw );
        $urls  = array();
        if ( is_array( $lines ) ) {
            foreach ( $lines as $line ) {
                $line = trim( $line );
                if ( '' !== $line ) {
                    $urls[] = $line;
                }
            }
        }
        return $urls;
    }

    /**
     * Check one URL.
     *
     * @param string $url      URL to fetch.
     * @param string $label    Display label.
     * @param bool   $critical Whether a failure here fails the whole suite.
     * @return array { name, status: pass|fail, code, detail, critical }
     */
    public static function check_url( $url, $label, $critical = false ) {
        $response = wp_remote_get(
            $url,
            array(
                'timeout'     => 15,
                'redirection' => 3,
                'sslverify'   => false,
                'headers'     => array(
                    'User-Agent' => 'SnapSafe Updates/1.0.0 Health Check',
                ),
            )
        );

        if ( is_wp_error( $response ) ) {
            return array(
                'name'     => $label,
                'status'   => 'fail',
                'code'     => 0,
                'detail'   => $response->get_error_message(),
                'critical' => $critical,
            );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = (string) wp_remote_retrieve_body( $response );

        if ( $code >= 500 ) {
            return array(
                'name'     => $label,
                'status'   => 'fail',
                'code'     => $code,
                'detail'   => sprintf(
                    /* translators: %d: HTTP status code */
                    __( 'Server error (HTTP %d).', 'snapsafe-updates' ),
                    $code
                ),
                'critical' => $critical,
            );
        }

        if ( $code >= 400 ) {
            return array(
                'name'     => $label,
                'status'   => 'fail',
                'code'     => $code,
                'detail'   => sprintf(
                    /* translators: %d: HTTP status code */
                    __( 'HTTP %d.', 'snapsafe-updates' ),
                    $code
                ),
                'critical' => $critical,
            );
        }

        if ( '' === trim( $body ) ) {
            return array(
                'name'     => $label,
                'status'   => 'fail',
                'code'     => $code,
                'detail'   => __( 'Empty response body (possible white screen).', 'snapsafe-updates' ),
                'critical' => $critical,
            );
        }

        foreach ( self::$fatal_markers as $marker ) {
            if ( false !== stripos( $body, $marker ) ) {
                return array(
                    'name'     => $label,
                    'status'   => 'fail',
                    'code'     => $code,
                    'detail'   => sprintf(
                    /* translators: %s: fatal-error marker text found in the page */
                    __( 'Page contains fatal-error marker: "%s".', 'snapsafe-updates' ),
                    $marker
                ),
                    'critical' => $critical,
                );
            }
        }

        return array(
            'name'     => $label,
            'status'   => 'pass',
            'code'     => $code,
            'detail'   => sprintf(
                /* translators: %1$d: HTTP status code, %2$s: response size */
                __( 'HTTP %1$d, %2$s received.', 'snapsafe-updates' ),
                $code,
                size_format( strlen( $body ) )
            ),
            'critical' => $critical,
        );
    }

    /**
     * Check the PHP / WordPress error log for a new fatal in the last 2 minutes.
     *
     * Looks at WP_CONTENT_DIR/debug.log first, then the ini error_log path.
     * If no log file is readable, the check passes with a note — it must
     * never block a good update just because logging is off.
     *
     * @return array
     */
    public static function check_error_log() {
        $candidates = array();
        $debug_log  = trailingslashit( WP_CONTENT_DIR ) . 'debug.log';
        if ( file_exists( $debug_log ) ) {
            $candidates[] = $debug_log;
        }
        $ini_log = ini_get( 'error_log' );
        if ( $ini_log && file_exists( $ini_log ) && ! in_array( $ini_log, $candidates, true ) ) {
            $candidates[] = $ini_log;
        }

        if ( empty( $candidates ) ) {
            return array(
                'name'     => __( 'Error log', 'snapsafe-updates' ),
                'status'   => 'pass',
                'code'     => 0,
                'detail'   => __( 'No error log file found or readable — skipped.', 'snapsafe-updates' ),
                'critical' => false,
            );
        }

        $cutoff = time() - 120;
        foreach ( $candidates as $file ) {
            if ( filemtime( $file ) < $cutoff ) {
                continue;
            }
            // Read only the tail (last ~64 KB) — logs can be large.
            $size = filesize( $file );
            if ( false === $size || $size <= 0 ) {
                continue;
            }
            $handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            if ( false === $handle ) {
                continue;
            }
            if ( $size > 65536 ) {
                fseek( $handle, $size - 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
            }
            $tail = stream_get_contents( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_stream_get_contents
            fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            if ( false === $tail ) {
                continue;
            }
            foreach ( array( 'Fatal error', 'PHP Fatal error', 'Uncaught Error', 'Allowed memory size' ) as $marker ) {
                if ( false !== stripos( $tail, $marker ) ) {
                    return array(
                        'name'     => __( 'Error log', 'snapsafe-updates' ),
                        'status'   => 'fail',
                        'code'     => 0,
                        'detail'   => sprintf(
                        /* translators: %1$s: log file name, %2$s: fatal-error marker */
                        __( 'New fatal in %1$s: "%2$s".', 'snapsafe-updates' ),
                        basename( $file ),
                        $marker
                    ),
                        'critical' => true,
                    );
                }
            }
        }

        return array(
            'name'     => __( 'Error log', 'snapsafe-updates' ),
            'status'   => 'pass',
            'code'     => 0,
            'detail'   => __( 'No new fatal errors in the last 2 minutes.', 'snapsafe-updates' ),
            'critical' => false,
        );
    }

    /**
     * Format a checks array as a one-line summary for the log / email.
     *
     * @param array $result run_checks() return value.
     * @return string
     */
    public static function summarize( $result ) {
        $parts = array();
        foreach ( $result['checks'] as $check ) {
            $parts[] = $check['name'] . ': ' . $check['status'] . ' (' . $check['detail'] . ')';
        }
        return implode( ' | ', $parts );
    }
}
