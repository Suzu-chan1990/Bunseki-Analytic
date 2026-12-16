<?php
/**
 * Bunseki Analytic – WP-CLI commands
 *
 * @package Bunseki_Analytic
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Bunseki_CLI {

    /**
     * Imports Nginx/Apache access logs into the Bunseki database.
     *
     * Plain files are read incrementally (the last read position is remembered);
     * .gz files are always read completely.
     *
     * ## OPTIONS
     *
     * <file>...
     * : One or more log files (.log or .gz).
     *
     * [--force]
     * : Ignore the remembered position and read plain files from the start.
     *
     * ## EXAMPLES
     *
     *     wp bunseki parse_log /var/log/nginx/access.log
     *     wp bunseki parse_log /var/log/nginx/access.log.2.gz --force
     *
     * @param array $args       Paths to log files.
     * @param array $assoc_args Optional flags: --force
     */
    public function parse_log( $args, $assoc_args ) {
        $is_cli = defined( 'WP_CLI' ) && WP_CLI;

        if ( empty( $args ) ) {
            $is_cli && WP_CLI::error( __( 'No file specified.', 'bunseki-analytic' ) );
            return;
        }

        foreach ( $args as $file ) {
            if ( ! file_exists( $file ) || ! is_readable( $file ) ) {
                /* translators: %s: file path */
                $is_cli && WP_CLI::warning( sprintf( __( 'Skipping: File not found -> %s', 'bunseki-analytic' ), $file ) );
                continue;
            }

            $is_gzip    = ( substr( $file, -3 ) === '.gz' );
            $offset_key = 'bunseki_log_offset_' . md5( $file );
            $last_pos   = $is_gzip ? 0 : (int) get_option( $offset_key, 0 );

            if ( isset( $assoc_args['force'] ) ) $last_pos = 0;
            if ( ! $is_gzip && filesize( $file ) < $last_pos ) $last_pos = 0; // log was rotated

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $handle = $is_gzip ? gzopen( $file, 'r' ) : fopen( $file, 'r' );
            if ( ! $handle ) {
                /* translators: %s: file path */
                $is_cli && WP_CLI::warning( sprintf( __( 'Could not open file: %s', 'bunseki-analytic' ), $file ) );
                continue;
            }
            if ( ! $is_gzip && $last_pos > 0 ) fseek( $handle, $last_pos );

            /* translators: 1: file path, 2: byte offset */
            $is_cli && WP_CLI::line( sprintf( __( 'Starting import of: %1$s (Offset: %2$s)', 'bunseki-analytic' ), $file, $last_pos ) );

            $parser = new Bunseki_Log_Parser();
            $lines  = 0;

            while ( ( $line = ( $is_gzip ? gzgets( $handle ) : fgets( $handle ) ) ) !== false ) {
                $lines++;
                $parser->add_line( $line );

                // Write every 2500 lines to keep memory flat.
                if ( ( $lines % 2500 ) === 0 ) {
                    $parser->flush();
                    /* translators: 1: lines read, 2: lines parsed */
                    $is_cli && WP_CLI::line( sprintf( __( '%1$d read | %2$d imported...', 'bunseki-analytic' ), $lines, $parser->parsed ) );
                }
            }
            $parser->flush();

            if ( $parser->last_error !== '' ) {
                $is_cli && WP_CLI::warning( __( 'DATABASE ERROR: ', 'bunseki-analytic' ) . $parser->last_error );
            }

            if ( $is_gzip ) {
                gzclose( $handle );
            } else {
                update_option( $offset_key, ftell( $handle ), false );
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose( $handle );
            }

            bunseki_rollup_dates( $parser->touched_dates() );

            $is_cli && WP_CLI::success( sprintf(
                /* translators: 1: file path, 2: lines read, 3: lines parsed */
                __( '  -> %1$s: %2$d read, %3$d imported.', 'bunseki-analytic' ),
                $file, $lines, $parser->parsed
            ) );
        }

        bunseki_clear_dashboard_cache();
        $is_cli && WP_CLI::success( __( '✅ All provided files successfully processed! Cache cleared.', 'bunseki-analytic' ) );
    }

    /**
     * Resets all Bunseki data (pageviews, events, bots, cache, import offsets).
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Skip the confirmation prompt.
     */
    public function reset( $args = [], $assoc_args = [] ) {
        global $wpdb;

        WP_CLI::confirm( __( 'Delete ALL Bunseki statistics?', 'bunseki-analytic' ), $assoc_args );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . 'bunseki_log' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . 'bunseki_events' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . 'bunseki_bots' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . 'bunseki_daily' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . 'bunseki_post_daily' ) );
        delete_option( 'bunseki_first_day' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bunseki\\_log\\_offset\\_%'" );

        bunseki_clear_dashboard_cache();

        WP_CLI::success( __( '✅ Bunseki database & cache completely cleared! System ready for fresh import.', 'bunseki-analytic' ) );
    }

    /**
     * Shows a traffic report in the terminal.
     *
     * ## OPTIONS
     *
     * [--days=<days>]
     * : Number of days including today.
     * ---
     * default: 7
     * ---
     *
     * [--format=<format>]
     * : Output format of the lists.
     * ---
     * default: table
     * options:
     *   - table
     *   - csv
     *   - json
     * ---
     *
     * ## EXAMPLES
     *
     *     wp bunseki report
     *     wp bunseki report --days=30 --format=json
     */
    public function report( $args = [], $assoc_args = [] ) {
        global $wpdb;

        $days   = max( 1, min( 3650, (int) ( $assoc_args['days'] ?? 7 ) ) );
        $format = (string) ( $assoc_args['format'] ?? 'table' );
        if ( ! in_array( $format, [ 'table', 'csv', 'json' ], true ) ) $format = 'table';

        $from      = Bunseki_Helper::local_date( time() - ( $days - 1 ) * DAY_IN_SECONDS );
        $to        = Bunseki_Helper::local_date();
        $prev_to   = Bunseki_Helper::local_date( time() - $days * DAY_IN_SECONDS );
        $prev_from = Bunseki_Helper::local_date( time() - ( 2 * $days - 1 ) * DAY_IN_SECONDS );
        $cur       = bunseki_period_totals( $from, $to );
        $prev      = bunseki_period_totals( $prev_from, $prev_to );

        $summary = [
            [ 'metric' => 'Visitors',          'value' => $cur['visitors'],                  'change' => bunseki_format_change( $cur['visitors'], $prev['visitors'] ) ],
            [ 'metric' => 'Views',             'value' => $cur['views'],                     'change' => bunseki_format_change( $cur['views'], $prev['views'] ) ],
            [ 'metric' => 'Bot hits',          'value' => $cur['bots'],                      'change' => bunseki_format_change( $cur['bots'], $prev['bots'] ) ],
            [ 'metric' => 'Avg. time on page', 'value' => round( $cur['avg_duration'] ) . ' s', 'change' => bunseki_format_change( $cur['avg_duration'], $prev['avg_duration'] ) ],
        ];

        $start = Bunseki_Helper::local_day_start_utc( $from );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $pages = $wpdb->get_results( $wpdb->prepare(
            'SELECT url, COUNT(*) AS views FROM %i WHERE time >= %s AND status = 200 GROUP BY url ORDER BY views DESC LIMIT 10',
            $wpdb->prefix . 'bunseki_log', $start
        ), ARRAY_A );
        $refs = $wpdb->get_results( $wpdb->prepare(
            "SELECT ref_domain AS source, COUNT(*) AS views FROM %i WHERE time >= %s AND ref_domain NOT IN ('Internal', '') GROUP BY ref_domain ORDER BY views DESC LIMIT 10",
            $wpdb->prefix . 'bunseki_log', $start
        ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( 'json' === $format ) {
            WP_CLI::line( (string) wp_json_encode( [ 'from' => $from, 'to' => $to, 'summary' => $summary, 'top_pages' => $pages, 'sources' => $refs ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
            return;
        }

        WP_CLI::line( sprintf( 'Bunseki: %s – %s (%d days)', $from, $to, $days ) );
        WP_CLI\Utils\format_items( $format, $summary, [ 'metric', 'value', 'change' ] );
        WP_CLI::line( '' );
        WP_CLI::line( 'Top pages:' );
        WP_CLI\Utils\format_items( $format, (array) $pages, [ 'url', 'views' ] );
        WP_CLI::line( '' );
        WP_CLI::line( 'Sources:' );
        WP_CLI\Utils\format_items( $format, (array) $refs, [ 'source', 'views' ] );
    }

    /**
     * Runs pending database changes of Bunseki.
     *
     * Page views only make changes that the database can do instantly. If the
     * statistics table is too large for that, run this command once. It adds the
     * missing columns while the table stays usable (online change where possible).
     *
     * ## EXAMPLES
     *
     *     wp bunseki migrate
     */
    public function migrate( $args = [], $assoc_args = [] ) {
        if ( bunseki_has_v3_columns() && ! get_option( 'bunseki_migration_pending' ) ) {
            WP_CLI::success( 'Database is up to date.' );
            return;
        }
        WP_CLI::line( 'Changing the statistics table – on large tables this can take a while...' );
        if ( ! bunseki_migrate_db( true ) ) {
            global $wpdb;
            WP_CLI::error( 'Migration failed: ' . $wpdb->last_error );
        }
        update_option( 'bunseki_version', BUNSEKI_VERSION );
        bunseki_clear_dashboard_cache();
        WP_CLI::success( 'Database updated. Post views and Core Web Vitals are recorded from now on.' );
    }

    /**
     * Builds the daily summaries (dashboard totals, chart, categories).
     *
     * Normally WP-Cron does this in the background, 7 days per run. Use this
     * command to build all missing days at once, or to rebuild a period.
     *
     * ## OPTIONS
     *
     * [--from=<date>]
     * : Rebuild every day from this local date (Y-m-d) up to yesterday.
     *
     * ## EXAMPLES
     *
     *     wp bunseki rollup
     *     wp bunseki rollup --from=2026-01-01
     */
    public function rollup( $args = [], $assoc_args = [] ) {
        if ( ! empty( $assoc_args['from'] ) ) {
            $from = (string) $assoc_args['from'];
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
                WP_CLI::error( 'Use --from=YYYY-MM-DD.' );
            }
            $dates = [];
            $d     = new DateTimeImmutable( $from );
            $y     = new DateTimeImmutable( Bunseki_Helper::local_date( time() - DAY_IN_SECONDS ) );
            while ( $d <= $y ) {
                $dates[] = $d->format( 'Y-m-d' );
                $d       = $d->modify( '+1 day' );
            }
        } else {
            $dates = bunseki_missing_rollup_days();
        }

        if ( ! $dates ) {
            WP_CLI::success( 'All daily summaries are up to date.' );
            return;
        }

        $progress = WP_CLI\Utils\make_progress_bar( 'Building daily summaries', count( $dates ) );
        foreach ( $dates as $date ) {
            bunseki_rollup_day( $date );
            $progress->tick();
        }
        $progress->finish();

        bunseki_rollup_dates( [ $dates[0] ] ); // updates the first-day marker and clears the cache
        WP_CLI::success( sprintf( '%d days summarized.', count( $dates ) ) );
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'bunseki', 'Bunseki_CLI' );
}
