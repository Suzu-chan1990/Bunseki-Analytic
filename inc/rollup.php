<?php
/**
 * Bunseki Analytic – Daily summaries (rollups)
 *
 * Completed days are condensed into two small tables:
 *   wp_bunseki_daily       one row per local day (views, visitors, bot hits, time on page)
 *   wp_bunseki_post_daily  one row per local day and post (views, visitors)
 *
 * Dashboard totals, the chart, the period comparison, category statistics, the
 * posts list column and the editor box read from these tables instead of the raw
 * log. "Today" is always read live from the raw log. Raw rows may be deleted by the
 * retention setting; the summaries are kept.
 *
 * @package Bunseki_Analytic
 * @since   1.4.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Builds (or rebuilds) the summary rows of one local day.
 *
 * @param string $local_date Y-m-d in the site timezone.
 */
function bunseki_rollup_day( string $local_date ): void {
    global $wpdb;

    $tbl_log   = $wpdb->prefix . 'bunseki_log';
    $tbl_bot   = $wpdb->prefix . 'bunseki_bots';
    $tbl_day   = $wpdb->prefix . 'bunseki_daily';
    $tbl_post  = $wpdb->prefix . 'bunseki_post_daily';
    $start     = Bunseki_Helper::local_day_start_utc( $local_date );
    $next_date = ( new DateTimeImmutable( $local_date ) )->modify( '+1 day' )->format( 'Y-m-d' );
    $end       = Bunseki_Helper::local_day_start_utc( $next_date );

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $row = $wpdb->get_row( $wpdb->prepare(
        'SELECT COUNT(*) AS v, COUNT(DISTINCT hash) AS u, COALESCE(SUM(CASE WHEN duration > 0 THEN duration ELSE 0 END), 0) AS ds, COALESCE(SUM(duration > 0), 0) AS dc
         FROM %i WHERE time >= %s AND time < %s',
        $tbl_log, $start, $end
    ) );
    $bots = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(hits), 0) FROM %i WHERE date = %s', $tbl_bot, $local_date ) );

    $wpdb->replace( $tbl_day, [
        'date'     => $local_date,
        'views'    => $row ? (int) $row->v : 0,
        'visitors' => $row ? (int) $row->u : 0,
        'bots'     => $bots,
        'dur_sum'  => $row ? (int) $row->ds : 0,
        'dur_cnt'  => $row ? (int) $row->dc : 0,
    ] );

    if ( ! bunseki_has_v3_columns() ) {
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return; // no post_id column yet (migration pending)
    }
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE date = %s', $tbl_post, $local_date ) );
    $wpdb->query( $wpdb->prepare(
        'INSERT INTO %i (date, post_id, views, visitors)
         SELECT %s, post_id, COUNT(*), COUNT(DISTINCT hash) FROM %i
         WHERE time >= %s AND time < %s AND post_id > 0 GROUP BY post_id',
        $tbl_post, $local_date, $tbl_log, $start, $end
    ) );
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/**
 * Rebuilds the summaries of the given days (used after log imports).
 * Today is skipped: it is always read live.
 *
 * @param string[] $dates Local dates (Y-m-d).
 */
function bunseki_rollup_dates( array $dates ): void {
    $today = Bunseki_Helper::local_date();
    $dates = array_unique( array_filter( $dates, static fn( $d ) => is_string( $d ) && $d < $today ) );
    if ( ! $dates ) return;

    sort( $dates );
    foreach ( $dates as $d ) {
        bunseki_rollup_day( $d );
    }
    $first = (string) get_option( 'bunseki_first_day', '' );
    if ( $first === '' || $dates[0] < $first ) {
        update_option( 'bunseki_first_day', $dates[0], false );
    }
    bunseki_clear_dashboard_cache();
}

/**
 * Earliest local day with any data (raw log or bot table). Cached in an option.
 */
function bunseki_first_day(): string {
    $first = (string) get_option( 'bunseki_first_day', '' );
    if ( $first !== '' ) return $first;

    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $min_log = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(time) FROM %i', $wpdb->prefix . 'bunseki_log' ) );
    $min_bot = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(date) FROM %i', $wpdb->prefix . 'bunseki_bots' ) );
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    $cands = [];
    if ( $min_log ) $cands[] = Bunseki_Helper::local_date( (int) strtotime( $min_log . ' UTC' ) );
    if ( $min_bot ) $cands[] = (string) $min_bot;
    $first = $cands ? min( $cands ) : Bunseki_Helper::local_date();

    update_option( 'bunseki_first_day', $first, false );
    return $first;
}

/**
 * Local days between the first data day and yesterday that have no summary yet.
 *
 * @return string[] Oldest first.
 */
function bunseki_missing_rollup_days(): array {
    global $wpdb;

    $first     = bunseki_first_day();
    $yesterday = Bunseki_Helper::local_date( time() - DAY_IN_SECONDS );
    if ( $first > $yesterday ) return [];

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $have = $wpdb->get_col( $wpdb->prepare( 'SELECT date FROM %i WHERE date >= %s', $wpdb->prefix . 'bunseki_daily', $first ) );
    $have = array_flip( (array) $have );

    $missing = [];
    $d = new DateTimeImmutable( $first );
    $y = new DateTimeImmutable( $yesterday );
    while ( $d <= $y ) {
        $key = $d->format( 'Y-m-d' );
        if ( ! isset( $have[ $key ] ) ) $missing[] = $key;
        $d = $d->modify( '+1 day' );
    }
    return $missing;
}

/**
 * Builds up to $limit missing summaries (oldest first).
 *
 * @return int Days still missing afterwards.
 */
function bunseki_rollup_run( int $limit = 31 ): int {
    $missing = bunseki_missing_rollup_days();
    foreach ( array_slice( $missing, 0, max( 1, $limit ) ) as $d ) {
        bunseki_rollup_day( $d );
    }
    $left = max( 0, count( $missing ) - $limit );
    if ( count( $missing ) > 0 ) bunseki_clear_dashboard_cache();
    return $left;
}

/**
 * Background backfill after an update: 7 days per run until everything is summarized.
 */
add_action( 'bunseki_rollup_backfill_event', 'bunseki_rollup_backfill' );
function bunseki_rollup_backfill(): void {
    $left = bunseki_rollup_run( 7 );
    if ( $left > 0 && ! wp_next_scheduled( 'bunseki_rollup_backfill_event' ) ) {
        wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, 'bunseki_rollup_backfill_event' );
    }
}

/**
 * True if every day from $from to yesterday has a summary.
 */
function bunseki_rollup_covers( string $from ): bool {
    global $wpdb;

    $from      = max( $from, bunseki_first_day() );
    $yesterday = Bunseki_Helper::local_date( time() - DAY_IN_SECONDS );
    if ( $from > $yesterday ) return true;

    $expected = (int) ( new DateTimeImmutable( $from ) )->diff( new DateTimeImmutable( $yesterday ) )->days + 1;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $have = (int) $wpdb->get_var( $wpdb->prepare(
        'SELECT COUNT(*) FROM %i WHERE date >= %s AND date <= %s',
        $wpdb->prefix . 'bunseki_daily', $from, $yesterday
    ) );
    return $have >= $expected;
}

/**
 * Per-day figures for a range of local days, from the summaries (complete days)
 * plus the raw log for today. Falls back to the raw log while the summaries are
 * still being built.
 *
 * @param string $from Local date (inclusive).
 * @param string $to   Local date (inclusive).
 * @return array<string, array{v:int,u:int,b:int,ds:int,dc:int}> Keyed by local date.
 */
function bunseki_days_between( string $from, string $to ): array {
    global $wpdb;

    $today   = Bunseki_Helper::local_date();
    $tbl_log = $wpdb->prefix . 'bunseki_log';
    $tbl_bot = $wpdb->prefix . 'bunseki_bots';
    $out     = [];

    $past_to = min( $to, Bunseki_Helper::local_date( time() - DAY_IN_SECONDS ) );

    if ( $from <= $past_to ) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( bunseki_rollup_covers( $from ) ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                'SELECT date, views, visitors, bots, dur_sum, dur_cnt FROM %i WHERE date >= %s AND date <= %s',
                $wpdb->prefix . 'bunseki_daily', $from, $past_to
            ) );
            foreach ( (array) $rows as $r ) {
                $out[ $r->date ] = [ 'v' => (int) $r->views, 'u' => (int) $r->visitors, 'b' => (int) $r->bots, 'ds' => (int) $r->dur_sum, 'dc' => (int) $r->dur_cnt ];
            }
        } else {
            // Summaries not complete yet: same figures straight from the raw tables.
            $start = Bunseki_Helper::local_day_start_utc( $from );
            $end   = Bunseki_Helper::local_day_start_utc( ( new DateTimeImmutable( $past_to ) )->modify( '+1 day' )->format( 'Y-m-d' ) );
            $rows  = $wpdb->get_results( $wpdb->prepare(
                'SELECT DATE(DATE_ADD(time, INTERVAL %d SECOND)) AS d, COUNT(*) AS v, COUNT(DISTINCT hash) AS u,
                        COALESCE(SUM(CASE WHEN duration > 0 THEN duration ELSE 0 END), 0) AS ds, COALESCE(SUM(duration > 0), 0) AS dc
                 FROM %i WHERE time >= %s AND time < %s GROUP BY d',
                Bunseki_Helper::tz_offset(), $tbl_log, $start, $end
            ) );
            foreach ( (array) $rows as $r ) {
                $out[ $r->d ] = [ 'v' => (int) $r->v, 'u' => (int) $r->u, 'b' => 0, 'ds' => (int) $r->ds, 'dc' => (int) $r->dc ];
            }
            $brows = $wpdb->get_results( $wpdb->prepare(
                'SELECT date, SUM(hits) AS h FROM %i WHERE date >= %s AND date <= %s GROUP BY date',
                $tbl_bot, $from, $past_to
            ) );
            foreach ( (array) $brows as $r ) {
                $out[ $r->date ] = ( $out[ $r->date ] ?? [ 'v' => 0, 'u' => 0, 'b' => 0, 'ds' => 0, 'dc' => 0 ] );
                $out[ $r->date ]['b'] = (int) $r->h;
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    if ( $to >= $today ) {
        $out[ $today ] = bunseki_today_figures();
    }

    ksort( $out );
    return $out;
}

/**
 * Today's figures, read live from the raw log (cached for 60 seconds).
 *
 * @return array{v:int,u:int,b:int,ds:int,dc:int}
 */
function bunseki_today_figures(): array {
    $cached = get_transient( 'bunseki_today' );
    if ( is_array( $cached ) ) return $cached;

    global $wpdb;
    $today = Bunseki_Helper::local_date();
    $start = Bunseki_Helper::local_day_start_utc( $today );
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $row = $wpdb->get_row( $wpdb->prepare(
        'SELECT COUNT(*) AS v, COUNT(DISTINCT hash) AS u, COALESCE(SUM(CASE WHEN duration > 0 THEN duration ELSE 0 END), 0) AS ds, COALESCE(SUM(duration > 0), 0) AS dc
         FROM %i WHERE time >= %s',
        $wpdb->prefix . 'bunseki_log', $start
    ) );
    $b = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(hits), 0) FROM %i WHERE date = %s', $wpdb->prefix . 'bunseki_bots', $today ) );
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    $fig = [ 'v' => $row ? (int) $row->v : 0, 'u' => $row ? (int) $row->u : 0, 'b' => $b, 'ds' => $row ? (int) $row->ds : 0, 'dc' => $row ? (int) $row->dc : 0 ];
    set_transient( 'bunseki_today', $fig, 60 );
    return $fig;
}

/**
 * Sums of a period (visitors = sum of daily unique visitors).
 *
 * @return array{views:int,visitors:int,bots:int,avg_duration:float}
 */
function bunseki_period_totals( string $from, string $to ): array {
    $t = [ 'views' => 0, 'visitors' => 0, 'bots' => 0, 'ds' => 0, 'dc' => 0 ];
    foreach ( bunseki_days_between( $from, $to ) as $d ) {
        $t['views']    += $d['v'];
        $t['visitors'] += $d['u'];
        $t['bots']     += $d['b'];
        $t['ds']       += $d['ds'];
        $t['dc']       += $d['dc'];
    }
    return [
        'views'        => $t['views'],
        'visitors'     => $t['visitors'],
        'bots'         => $t['bots'],
        'avg_duration' => $t['dc'] > 0 ? $t['ds'] / $t['dc'] : 0.0,
    ];
}

/**
 * Views per post for a range of local days (summaries, plus today live).
 *
 * @param int[]  $post_ids Limit to these posts (empty = all).
 * @return array<int, array{v:int,u:int}> Keyed by post ID.
 */
function bunseki_post_views( string $from, array $post_ids = [] ): array {
    global $wpdb;

    $out      = [];
    $post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
    // Comma separated list of integers for FIND_IN_SET(); '' = all posts.
    $id_list  = implode( ',', $post_ids );
    $start    = Bunseki_Helper::local_day_start_utc( Bunseki_Helper::local_date() );

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT post_id, SUM(views) AS v, SUM(visitors) AS u FROM %i WHERE date >= %s AND ( %s = '' OR FIND_IN_SET(post_id, %s) ) GROUP BY post_id",
        $wpdb->prefix . 'bunseki_post_daily', $from, $id_list, $id_list
    ) );
    foreach ( (array) $rows as $r ) {
        $out[ (int) $r->post_id ] = [ 'v' => (int) $r->v, 'u' => (int) $r->u ];
    }

    $rows = ! bunseki_has_v3_columns() ? [] : $wpdb->get_results( $wpdb->prepare(
        "SELECT post_id, COUNT(*) AS v, COUNT(DISTINCT hash) AS u FROM %i WHERE time >= %s AND post_id > 0 AND ( %s = '' OR FIND_IN_SET(post_id, %s) ) GROUP BY post_id",
        $wpdb->prefix . 'bunseki_log', $start, $id_list, $id_list
    ) );
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    foreach ( (array) $rows as $r ) {
        $id = (int) $r->post_id;
        $out[ $id ] = [ 'v' => ( $out[ $id ]['v'] ?? 0 ) + (int) $r->v, 'u' => ( $out[ $id ]['u'] ?? 0 ) + (int) $r->u ];
    }
    return $out;
}
