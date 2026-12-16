<?php
/**
 * Bunseki Analytic – Admin dashboard, settings, CSV export and log importer
 *
 * @package Bunseki_Analytic
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ========================================================================
// Assets (dashboard page only)
// ========================================================================
add_action( 'admin_enqueue_scripts', 'bunseki_enqueue_admin_assets' );
function bunseki_enqueue_admin_assets( $hook ) {
    if ( ! in_array( $hook, [ 'toplevel_page_bunseki-analytic', 'bunseki_page_bunseki-importer' ], true ) ) return;

    wp_enqueue_style( 'bunseki-admin-css', BUNSEKI_URL . 'css/admin.css', [], BUNSEKI_VERSION );

    // Tabs, endpoint self-test, range selector and the chunked log importer (no inline JavaScript).
    wp_enqueue_script( 'bunseki-admin', BUNSEKI_URL . 'js/admin.js', [], BUNSEKI_VERSION, true );
    wp_localize_script( 'bunseki-admin', 'bunsekiAdmin', [
        'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
        'trackUrl' => esc_url_raw( rest_url( 'bunseki/v1/track' ) ),
        'i18n'     => [
            'requestFailed' => __( 'Request failed', 'bunseki-analytic' ),
            'routeNotFound' => __( 'route not found', 'bunseki-analytic' ),
            'enterPath'     => __( 'Please enter a path!', 'bunseki-analytic' ),
            'reading'       => __( 'Reading file and processing first lines...', 'bunseki-analytic' ),
            /* translators: %d: number of log lines */
            'progress'      => __( '%d lines parsed and imported...', 'bunseki-analytic' ),
            /* translators: %d: number of log lines */
            'complete'      => __( 'Import complete! (%d lines)', 'bunseki-analytic' ),
            'unknownError'  => __( 'Unknown error', 'bunseki-analytic' ),
            'errorPrefix'   => __( 'Error: ', 'bunseki-analytic' ),
            'badJson'       => __( 'Response could not be read (JSON). Check PHP error log / browser console.', 'bunseki-analytic' ),
        ],
    ] );
}

// ========================================================================
// Menu
// ========================================================================
add_action( 'admin_menu', 'bunseki_menu' );
function bunseki_menu() {
    add_menu_page( 'Bunseki', 'Bunseki', 'manage_options', 'bunseki-analytic', 'bunseki_render_page', 'dashicons-chart-bar', 80 );
    add_submenu_page( 'bunseki-analytic', __( 'Dashboard', 'bunseki-analytic' ), __( 'Dashboard', 'bunseki-analytic' ), 'manage_options', 'bunseki-analytic', 'bunseki_render_page' );
    add_submenu_page( 'bunseki-analytic', __( 'Log Importer', 'bunseki-analytic' ), __( 'Log Importer', 'bunseki-analytic' ), 'manage_options', 'bunseki-importer', 'bunseki_render_importer' );
}

/**
 * Page header in the Tegatai style: banner on the left, version badge on the right.
 */
function bunseki_render_brand_header( ?callable $tools = null ) {
    $base = BUNSEKI_URL . 'assets/';
    ?>
    <div class="bun-header bun-header-brand">
        <div class="bun-brand">
            <img class="bun-banner" src="<?php echo esc_url( $base . 'banner-772x250.png' ); ?>" srcset="<?php echo esc_url( $base . 'banner-772x250.png' ); ?> 1x, <?php echo esc_url( $base . 'banner-1544x500.webp' ); ?> 2x" width="772" height="250" alt="Bunseki Analytic">
        </div>
        <div class="bun-header-side">
            <span class="bun-badge">v<?php echo esc_html( BUNSEKI_VERSION ); ?></span>
            <?php if ( $tools ) { $tools(); } ?>
        </div>
    </div>
    <?php
}

/**
 * Allowed dashboard ranges -> number of days.
 */
function bunseki_range_days( string $range ): int {
    return $range === 'all' ? 3650 : (int) $range;
}

function bunseki_sanitize_range( $range ): string {
    $range = is_string( $range ) ? sanitize_key( $range ) : '30';
    return in_array( $range, [ '30', '60', '90', '120', 'all' ], true ) ? $range : '30';
}

// ========================================================================
// CSV export (runs on admin-post.php, before any admin HTML is sent)
// ========================================================================
add_action( 'admin_post_bunseki_export', 'bunseki_export_csv' );
function bunseki_export_csv() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Access denied.', 'bunseki-analytic' ), 403 );
    }
    check_admin_referer( 'bunseki_export' );

    global $wpdb;
    $range      = bunseki_sanitize_range( isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '30' );
    $date_limit = gmdate( 'Y-m-d H:i:s', time() - bunseki_range_days( $range ) * DAY_IN_SECONDS );
    $tbl_usr    = $wpdb->prefix . 'bunseki_log';

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $results = $wpdb->get_results( $wpdb->prepare(
        'SELECT time, url, referrer, ref_domain, utm_source, device, os, browser, lang, status, duration FROM %i WHERE time > %s ORDER BY id DESC LIMIT 50000',
        $tbl_usr, $date_limit
    ), ARRAY_A );

    nocache_headers();
    header( 'Content-Type: text/csv; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="bunseki_export_' . wp_date( 'Y-m-d' ) . '.csv"' );

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
    $output = fopen( 'php://output', 'w' );
    // UTF-8 BOM so Excel shows Japanese text correctly (static bytes, nothing to escape).
    echo "\xEF\xBB\xBF"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    fputcsv( $output, [ 'Time (UTC)', 'URL', 'Referrer', 'Source', 'UTM', 'Device', 'OS', 'Browser', 'Lang', 'Status', 'Duration (s)' ], ',', '"', '\\' );
    foreach ( (array) $results as $row ) {
        // Neutralize spreadsheet formulas (CSV injection) in user-controlled text fields.
        foreach ( $row as $k => $v ) {
            if ( is_string( $v ) && $v !== '' && strpbrk( $v[0], "=+-@\t\r" ) !== false ) {
                $row[ $k ] = "'" . $v;
            }
        }
        fputcsv( $output, $row, ',', '"', '\\' );
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose( $output );
    exit;
}

/**
 * Calculates all dashboard figures for a range (cached by the caller for 15 minutes).
 *
 * Totals, the chart and the comparison come from the daily summaries; the lists
 * (top pages, referrers, ...) are read from the raw log.
 *
 * @param int $days Range in days.
 * @return array
 */
function bunseki_compute_dashboard( int $days ): array {
    global $wpdb;

    $tbl_usr     = $wpdb->prefix . 'bunseki_log';
    $tbl_bot     = $wpdb->prefix . 'bunseki_bots';
    $tbl_evt     = $wpdb->prefix . 'bunseki_events';
    $like_dslash = '%' . $wpdb->esc_like( '//' ) . '%'; // URLs with a double slash are not real pages

    // Day boundaries follow the site timezone (Settings > General), data is stored in UTC.
    $today          = Bunseki_Helper::local_date();
    $first_day      = Bunseki_Helper::local_date( time() - $days * DAY_IN_SECONDS );
    $date_limit     = Bunseki_Helper::local_day_start_utc( $first_day );
    $date_limit_bot = $first_day;

    // ---- Totals, chart and comparison (daily summaries + today live) ----
    $per_day = bunseki_days_between( $first_day, $today );
    $views = 0; $visitors = 0; $bot_hits = 0; $ds = 0; $dc = 0;
    foreach ( $per_day as $d ) {
        $views += $d['v']; $visitors += $d['u']; $bot_hits += $d['b']; $ds += $d['ds']; $dc += $d['dc'];
    }
    $avg_duration = $dc > 0 ? $ds / $dc : 0.0;

    $prev = null;
    if ( $days < 3650 ) {
        $prev_to   = Bunseki_Helper::local_date( time() - ( $days + 1 ) * DAY_IN_SECONDS );
        $prev_from = Bunseki_Helper::local_date( time() - ( 2 * $days + 1 ) * DAY_IN_SECONDS );
        $prev      = bunseki_period_totals( $prev_from, $prev_to );
    }

    $chart_data = [];
    $max_val    = 10;
    $chart_days = min( 120, $days ); // Cap the chart at 120 days to keep the page light
    for ( $i = $chart_days; $i >= 0; $i-- ) {
        $d = Bunseki_Helper::local_date( time() - $i * DAY_IN_SECONDS );
        $u = $per_day[ $d ]['v'] ?? 0;
        $b = $per_day[ $d ]['b'] ?? 0;
        $max_val = max( $max_val, $u + $b );
        $chart_data[ $d ] = [ 'u' => $u, 'b' => $b ];
    }

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $top_pages    = $wpdb->get_results( $wpdb->prepare( "SELECT url, COUNT(*) as c FROM %i WHERE time >= %s AND status = 200 AND url NOT LIKE %s AND url != '' GROUP BY url ORDER BY c DESC LIMIT 10", $tbl_usr, $date_limit, $like_dslash ) );
    $top_duration = $wpdb->get_results( $wpdb->prepare( "SELECT url, AVG(duration) as d, COUNT(*) as c FROM %i WHERE time >= %s AND status = 200 AND duration > 10 AND url != '/' AND url NOT LIKE %s GROUP BY url HAVING c > 1 ORDER BY d DESC LIMIT 5", $tbl_usr, $date_limit, $like_dslash ) );
    $top_refs     = $wpdb->get_results( $wpdb->prepare( "SELECT ref_domain, COUNT(*) as c FROM %i WHERE time >= %s AND ref_domain NOT IN ('Internal', '') GROUP BY ref_domain ORDER BY c DESC LIMIT 10", $tbl_usr, $date_limit ) );
    $top_search   = $wpdb->get_results( $wpdb->prepare( "SELECT search_term, COUNT(*) as c, MIN(search_results) as found FROM %i WHERE time >= %s AND search_term != '' GROUP BY search_term ORDER BY c DESC LIMIT 10", $tbl_usr, $date_limit ) );
    $top_bots     = $wpdb->get_results( $wpdb->prepare( 'SELECT bot_name, SUM(hits) as h FROM %i WHERE date >= %s GROUP BY bot_name ORDER BY h DESC LIMIT 10', $tbl_bot, $date_limit_bot ) );
    $stats_device = $wpdb->get_results( $wpdb->prepare( 'SELECT device, COUNT(*) as c FROM %i WHERE time >= %s GROUP BY device ORDER BY c DESC', $tbl_usr, $date_limit ) );
    $stats_lang   = $wpdb->get_results( $wpdb->prepare( "SELECT UPPER(lang) as lang, COUNT(*) as c FROM %i WHERE time >= %s AND lang != '' GROUP BY UPPER(lang) ORDER BY c DESC LIMIT 10", $tbl_usr, $date_limit ) );
    $lost_chances = $wpdb->get_results( $wpdb->prepare( "SELECT search_term, COUNT(*) as c FROM %i WHERE time >= %s AND search_term != '' AND search_results = 0 GROUP BY search_term ORDER BY c DESC LIMIT 5", $tbl_usr, $date_limit ) );
    $bot_404      = $wpdb->get_results( $wpdb->prepare( 'SELECT url, SUM(hits) as h FROM %i WHERE date >= %s AND status = 404 GROUP BY url ORDER BY h DESC LIMIT 5', $tbl_bot, $date_limit_bot ) );
    $top_events   = $wpdb->get_results( $wpdb->prepare( 'SELECT event_name, event_val, COUNT(*) as c FROM %i WHERE time >= %s GROUP BY event_name, event_val ORDER BY c DESC LIMIT 15', $tbl_evt, $date_limit ) );
    $top_utm      = $wpdb->get_results( $wpdb->prepare( "SELECT utm_source, COUNT(*) as c, COUNT(DISTINCT hash) as u FROM %i WHERE time >= %s AND utm_source != '' GROUP BY utm_source ORDER BY c DESC LIMIT 15", $tbl_usr, $date_limit ) );

    // ---- 404 of real visitors (with the share coming from internal links) ----
    $human_404 = $wpdb->get_results( $wpdb->prepare(
        "SELECT url, COUNT(*) AS c, SUM(ref_domain = 'Internal') AS internal FROM %i WHERE time >= %s AND status = 404 GROUP BY url ORDER BY c DESC LIMIT 10",
        $tbl_usr, $date_limit
    ) );

    // ---- Entry / exit pages and bounce rate (visit = one visitor on one day; max. 7 days,
    //      these need GROUP BY hash over the raw log, which is expensive on large sites) ----
    $visit_limit = Bunseki_Helper::local_day_start_utc( Bunseki_Helper::local_date( time() - min( 6, $days ) * DAY_IN_SECONDS ) );
    $entry_pages = $wpdb->get_results( $wpdb->prepare(
        'SELECT l.url, COUNT(*) AS c FROM %i l JOIN (SELECT MIN(id) AS mid FROM %i WHERE time >= %s GROUP BY hash) f ON l.id = f.mid GROUP BY l.url ORDER BY c DESC LIMIT 10',
        $tbl_usr, $tbl_usr, $visit_limit
    ) );
    $exit_pages = $wpdb->get_results( $wpdb->prepare(
        'SELECT l.url, COUNT(*) AS c FROM %i l JOIN (SELECT MAX(id) AS mid FROM %i WHERE time >= %s GROUP BY hash) f ON l.id = f.mid GROUP BY l.url ORDER BY c DESC LIMIT 10',
        $tbl_usr, $tbl_usr, $visit_limit
    ) );
    $b_row = $wpdb->get_row( $wpdb->prepare(
        'SELECT COUNT(*) AS visits, COALESCE(SUM(c = 1), 0) AS single FROM (SELECT COUNT(*) AS c FROM %i WHERE time >= %s GROUP BY hash) t',
        $tbl_usr, $visit_limit
    ) );
    $bounce = ( $b_row && (int) $b_row->visits > 0 ) ? round( (int) $b_row->single / (int) $b_row->visits * 100, 1 ) : null;

    // ---- Core Web Vitals (75th percentile of live-tracked views, last 7 days) ----
    $vitals = [];
    foreach ( bunseki_has_v3_columns() ? [ 'lcp', 'cls', 'inp' ] : [] as $metric ) {
        $n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE time >= %s AND %i > 0', $tbl_usr, $visit_limit, $metric ) );
        $vitals[ $metric ] = [ 'n' => $n, 'p75' => null ];
        if ( $n > 0 ) {
            $vitals[ $metric ]['p75'] = (int) $wpdb->get_var( $wpdb->prepare(
                'SELECT %i FROM %i WHERE time >= %s AND %i > 0 ORDER BY %i ASC LIMIT 1 OFFSET %d',
                $metric, $tbl_usr, $visit_limit, $metric, $metric, (int) floor( $n * 0.75 )
            ) );
        }
    }

    // ---- Categories and tags (daily post summaries, completed days) ----
    $terms = [];
    foreach ( [ 'category', 'post_tag' ] as $tax ) {
        $terms[ $tax ] = $wpdb->get_results( $wpdb->prepare(
            'SELECT t.term_id, t.name, SUM(pd.views) AS v, COUNT(DISTINCT pd.post_id) AS posts
             FROM %i pd
             JOIN %i tr ON tr.object_id = pd.post_id
             JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             JOIN %i t ON t.term_id = tt.term_id
             WHERE pd.date >= %s AND tt.taxonomy = %s
             GROUP BY t.term_id, t.name ORDER BY v DESC LIMIT 15',
            $wpdb->prefix . 'bunseki_post_daily', $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $first_day, $tax
        ) );
    }
    $top_cats = $terms['category'];
    $top_tags = $terms['post_tag'];

    // ---- Goals ----
    $goals = [];
    foreach ( (array) get_option( 'bunseki_goals', [] ) as $g ) {
        $match  = (string) $g['match'];
        $prefix = str_ends_with( $match, '*' );
        $base   = $prefix ? substr( $match, 0, -1 ) : $match;
        if ( 'page' === $g['type'] ) {
            $path = Bunseki_Helper::normalize_path( $base );
            $row  = $prefix
                ? $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS c, COUNT(DISTINCT hash) AS u FROM %i WHERE time >= %s AND ( url = %s OR url LIKE %s )', $tbl_usr, $date_limit, $path, $wpdb->esc_like( rtrim( $path, '/' ) ) . '/%' ) )
                : $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS c, COUNT(DISTINCT hash) AS u FROM %i WHERE time >= %s AND url = %s', $tbl_usr, $date_limit, $path ) );
        } else {
            // "Event name" or "Event name: value*"
            $parts = array_map( 'trim', explode( ':', $base, 2 ) );
            if ( isset( $parts[1] ) && $parts[1] !== '' ) {
                $val_like = $prefix ? $wpdb->esc_like( $parts[1] ) . '%' : $wpdb->esc_like( $parts[1] );
                $row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS c, COUNT(DISTINCT hash) AS u FROM %i WHERE time >= %s AND event_name = %s AND event_val LIKE %s', $tbl_evt, $date_limit, $parts[0], $val_like ) );
            } else {
                $row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS c, COUNT(DISTINCT hash) AS u FROM %i WHERE time >= %s AND event_name = %s', $tbl_evt, $date_limit, $parts[0] ) );
            }
        }
        $goals[] = [
            'name'  => $g['name'],
            'type'  => $g['type'],
            'match' => $match,
            'c'     => $row ? (int) $row->c : 0,
            'u'     => $row ? (int) $row->u : 0,
        ];
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    return compact(
        'views', 'visitors', 'bot_hits', 'avg_duration', 'prev', 'bounce', 'chart_data', 'max_val',
        'top_pages', 'top_duration', 'top_refs', 'top_search', 'top_bots', 'stats_device', 'bot_404',
        'stats_lang', 'lost_chances', 'top_utm', 'top_events', 'human_404', 'entry_pages', 'exit_pages',
        'vitals', 'top_cats', 'top_tags', 'goals'
    );
}

/**
 * Trend badge for a KPI ("▲ 12 %" / "▼ 3 %"), empty without comparison data.
 */
function bunseki_trend_html( $current, $previous, bool $lower_is_better = false ): string {
    if ( null === $previous || (float) $previous <= 0 ) return '';
    $pct  = ( (float) $current - (float) $previous ) / (float) $previous * 100;
    $up   = $pct >= 0;
    $good = $lower_is_better ? ! $up : $up;
    return '<span class="bun-trend ' . ( $good ? 'good' : 'bad' ) . '" title="' . esc_attr__( 'Compared to the period before', 'bunseki-analytic' ) . '">'
        . ( $up ? '▲ ' : '▼ ' ) . esc_html( number_format_i18n( abs( $pct ), 0 ) ) . ' %</span>';
}

// ========================================================================
// Chart notes ("server move", "new import", ...) – stored in one option
// ========================================================================

/**
 * @return array<int, array{date:string,text:string}> Sorted by date.
 */
function bunseki_get_notes(): array {
    $notes = (array) get_option( 'bunseki_notes', [] );
    usort( $notes, static fn( $a, $b ) => strcmp( (string) $a['date'], (string) $b['date'] ) );
    return $notes;
}

add_action( 'admin_post_bunseki_add_note', 'bunseki_handle_add_note' );
function bunseki_handle_add_note() {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Access denied.', 'bunseki-analytic' ), 403 );
    check_admin_referer( 'bunseki_add_note' );

    $date = isset( $_POST['note_date'] ) ? sanitize_text_field( wp_unslash( $_POST['note_date'] ) ) : '';
    $text = isset( $_POST['note_text'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['note_text'] ) ), 0, 120 ) : '';

    if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && $text !== '' ) {
        $notes   = (array) get_option( 'bunseki_notes', [] );
        $notes[] = [ 'date' => $date, 'text' => $text ];
        update_option( 'bunseki_notes', array_slice( $notes, -200 ), false );
    }
    wp_safe_redirect( admin_url( 'admin.php?page=bunseki-analytic' ) );
    exit;
}

add_action( 'admin_post_bunseki_delete_note', 'bunseki_handle_delete_note' );
function bunseki_handle_delete_note() {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Access denied.', 'bunseki-analytic' ), 403 );
    check_admin_referer( 'bunseki_delete_note' );

    $idx   = isset( $_GET['note'] ) ? absint( $_GET['note'] ) : -1;
    $notes = bunseki_get_notes();
    if ( isset( $notes[ $idx ] ) ) {
        unset( $notes[ $idx ] );
        update_option( 'bunseki_notes', array_values( $notes ), false );
    }
    wp_safe_redirect( admin_url( 'admin.php?page=bunseki-analytic' ) );
    exit;
}

function bunseki_render_page() {
    global $wpdb;

    // Read-only view parameters (range filter, cache refresh); no state is changed.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $range = bunseki_sanitize_range( isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '30' );
    $days  = bunseki_range_days( $range );

    $cache_key = 'bunseki_dashboard_stats_v9_' . $range;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $is_refresh = isset( $_GET['refresh'] ) && '1' === sanitize_key( wp_unslash( $_GET['refresh'] ) );

    if ( $is_refresh ) {
        delete_transient( $cache_key );
        delete_transient( 'bunseki_today' );
    }
    $data = get_transient( $cache_key );

    if ( false === $data || $is_refresh ) {
        $data = bunseki_compute_dashboard( $days );
        set_transient( $cache_key, $data, 900 );
    }

    // Unpack the (cached) dashboard figures.
    $views        = (int) $data['views'];
    $visitors     = (int) $data['visitors'];
    $bot_hits     = (int) $data['bot_hits'];
    $avg_duration = (float) $data['avg_duration'];
    $prev         = $data['prev'];
    $bounce       = $data['bounce'];
    $chart_data   = (array) $data['chart_data'];
    $max_val      = (int) $data['max_val'];
    $top_pages    = (array) $data['top_pages'];
    $top_duration = (array) $data['top_duration'];
    $top_refs     = (array) $data['top_refs'];
    $top_search   = (array) $data['top_search'];
    $top_bots     = (array) $data['top_bots'];
    $stats_device = (array) $data['stats_device'];
    $bot_404      = (array) $data['bot_404'];
    $stats_lang   = (array) $data['stats_lang'];
    $lost_chances = (array) $data['lost_chances'];
    $top_utm      = (array) $data['top_utm'];
    $top_events   = (array) $data['top_events'];
    $entry_pages  = (array) $data['entry_pages'];
    $exit_pages   = (array) $data['exit_pages'];
    $human_404    = (array) $data['human_404'];
    $vitals       = (array) $data['vitals'];
    $top_cats     = (array) $data['top_cats'];
    $top_tags     = (array) $data['top_tags'];
    $goals        = (array) $data['goals'];
    $notes        = bunseki_get_notes();
    
    $two_hours_ago = gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS );
    $five_mins_ago = gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS );
    
    $tbl_live    = $wpdb->prefix . 'bunseki_log';
    $like_dslash = '%' . $wpdb->esc_like( '//' ) . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $live = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT hash) FROM %i WHERE time > %s AND DATE_ADD(time, INTERVAL duration SECOND) > %s", $tbl_live, $two_hours_ago, $five_mins_ago ) );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $live_pages = $wpdb->get_results( $wpdb->prepare( "SELECT url, COUNT(DISTINCT hash) as c FROM %i WHERE time > %s AND DATE_ADD(time, INTERVAL duration SECOND) > %s AND status = 200 AND url NOT LIKE %s AND url != '' GROUP BY url ORDER BY c DESC LIMIT 10", $tbl_live, $two_hours_ago, $five_mins_ago, $like_dslash ) );

    $mins = floor((float)$avg_duration / 60);
    $secs = (int)round((float)$avg_duration) % 60;
    $time_str = $mins . 'm ' . $secs . 's';

    // Tracking health (cached for 60 s): last live hit, live views and bot hits in the last 24 h
    $health = get_transient( 'bunseki_health' );
    if ( false === $health ) {
        $tbl_h    = $wpdb->prefix . 'bunseki_log';
        $since_h  = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row_h    = $wpdb->get_row( $wpdb->prepare( "SELECT MAX(time) AS last_live, COUNT(*) AS cnt FROM %i WHERE time > %s AND width > 0", $tbl_h, $since_h ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $last_bot = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(last_seen) FROM %i', $wpdb->prefix . 'bunseki_bots' ) );
        $health   = [ 'last_live' => $row_h ? $row_h->last_live : null, 'cnt' => $row_h ? (int) $row_h->cnt : 0, 'last_bot' => $last_bot ];
        set_transient( 'bunseki_health', $health, 60 );
    }
    $live_ts   = $health['last_live'] ? strtotime( $health['last_live'] . ' UTC' ) : 0;
    $health_ok = ( $live_ts && ( time() - $live_ts ) < 3 * HOUR_IN_SECONDS );
    ?>
    <div class="bun-wrap">
        <?php bunseki_render_brand_header( function () use ( $range, $live ) { ?>
            <div class="bun-toolbar">
                <form method="GET" action="admin.php">
                    <input type="hidden" name="page" value="bunseki-analytic">
                    <select name="range" class="bun-select bun-autosubmit">
                        <option value="30" <?php selected($range, '30'); ?>><?php esc_html_e('Last 30 Days', 'bunseki-analytic'); ?></option>
                        <option value="60" <?php selected($range, '60'); ?>><?php esc_html_e('Last 60 Days', 'bunseki-analytic'); ?></option>
                        <option value="90" <?php selected($range, '90'); ?>><?php esc_html_e('Last 90 Days', 'bunseki-analytic'); ?></option>
                        <option value="120" <?php selected($range, '120'); ?>><?php esc_html_e('Last 120 Days', 'bunseki-analytic'); ?></option>
                        <option value="all" <?php selected($range, 'all'); ?>><?php esc_html_e('All Time', 'bunseki-analytic'); ?></option>
                    </select>
                </form>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=bunseki-analytic&refresh=1&range=' . $range ) ); ?>" class="button button-secondary"><?php esc_html_e('Refresh', 'bunseki-analytic'); ?></a>
                <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bunseki_export&range=' . $range ), 'bunseki_export' ) ); ?>" class="button button-primary"><?php esc_html_e('Export CSV', 'bunseki-analytic'); ?></a>
                <div class="bun-live <?php echo esc_attr( $live > 0 ? 'active' : '' ); ?>"><span class="dot"></span> <?php echo esc_html($live); ?> <?php esc_html_e('Live', 'bunseki-analytic'); ?></div>
            </div>
        <?php } ); ?>

        <div class="bun-nav">
            <div class="bun-tabs-nav">
                <div class="bun-tab active" data-target="tab-overview"><?php esc_html_e('Overview', 'bunseki-analytic'); ?></div>
                <div class="bun-tab" data-target="tab-content"><?php esc_html_e('Content & Engagement', 'bunseki-analytic'); ?></div>
                <div class="bun-tab" data-target="tab-categories"><?php esc_html_e('Categories & Tags', 'bunseki-analytic'); ?></div>
                <div class="bun-tab" data-target="tab-marketing"><?php esc_html_e('Marketing & UTM', 'bunseki-analytic'); ?></div>
                <div class="bun-tab" data-target="tab-tech"><?php esc_html_e('Acquisition & Tech', 'bunseki-analytic'); ?></div>
                <div class="bun-tab" data-target="tab-settings"><?php esc_html_e('Settings', 'bunseki-analytic'); ?></div>
                <a class="bun-tab bun-tab-link" href="<?php echo esc_url( admin_url( 'admin.php?page=bunseki-importer' ) ); ?>"><?php esc_html_e('Log Importer', 'bunseki-analytic'); ?></a>
            </div>
        </div>

        <div class="bun-card" style="margin-bottom:18px; border-left: 4px solid <?php echo esc_attr( $health_ok ? '#10b981' : '#ef4444' ); ?>;">
            <h3 style="margin-bottom:10px;"><span>🩺 <?php esc_html_e('Tracking Health', 'bunseki-analytic'); ?></span></h3>
            <div style="display:flex; gap:30px; flex-wrap:wrap; align-items:center; font-size:14px;">
                <div>
                    <strong><?php echo $health_ok ? '✅ ' . esc_html__('Live tracking active', 'bunseki-analytic') : '❌ ' . esc_html__('No live hits in the last 3 hours - check the endpoint, caching and firewall rules', 'bunseki-analytic'); ?></strong><br>
                    <span style="color:#64748b;">
                        <?php echo $live_ts ? esc_html( sprintf( /* translators: %s: time difference */ __('Last live hit: %s ago', 'bunseki-analytic'), human_time_diff( $live_ts, time() ) ) ) : esc_html__('Last live hit: none in the last 24 h', 'bunseki-analytic'); ?>
                        &nbsp;|&nbsp; <?php echo esc_html( number_format( (float) $health['cnt'] ) ); ?> <?php esc_html_e('live views (24 h)', 'bunseki-analytic'); ?>
                        &nbsp;|&nbsp; <?php echo $health['last_bot'] ? esc_html( sprintf( /* translators: %s: time difference */ __('Last bot hit: %s ago', 'bunseki-analytic'), human_time_diff( strtotime( $health['last_bot'] . ' UTC' ), time() ) ) ) : esc_html__('No bot hits yet', 'bunseki-analytic'); ?>
                    </span>
                </div>
                <div>
                    <button type="button" class="button" id="bun-selftest"><?php esc_html_e('Test endpoint', 'bunseki-analytic'); ?></button>
                    <span id="bun-selftest-result" style="margin-left:10px; font-weight:600;"></span>
                </div>
            </div>
        </div>

        <div id="tab-overview" class="bun-tab-content active">
            <?php $missing_days = count( bunseki_missing_rollup_days() ); if ( $missing_days > 0 ) : ?>
            <div class="bun-card bun-notice">
                <?php echo esc_html( sprintf( /* translators: %s: number of days */ _n( 'Daily summaries are being built in the background (%s day left). Until then the figures are read from the raw data.', 'Daily summaries are being built in the background (%s days left). Until then the figures are read from the raw data.', $missing_days, 'bunseki-analytic' ), number_format_i18n( $missing_days ) ) ); ?>
            </div>
            <?php endif; ?>

            <div class="bun-grid-kpi bun-grid-kpi-4">
                <div class="bun-card kpi">
                    <div class="lbl"><?php echo esc_html(/* translators: %s: Time range */ sprintf(__('Visitors (%s)', 'bunseki-analytic'), $range === 'all' ? 'All' : $range.'d')); ?></div>
                    <div class="val"><?php echo esc_html( number_format( (float) $visitors ) ); ?> <?php echo wp_kses_post( bunseki_trend_html( $visitors, $prev['visitors'] ?? null ) ); ?></div>
                    <div class="sub"><?php echo esc_html( number_format( (float) $views ) ); ?> <?php esc_html_e('Views', 'bunseki-analytic'); ?> <?php echo wp_kses_post( bunseki_trend_html( $views, $prev['views'] ?? null ) ); ?></div>
                </div>
                <div class="bun-card kpi" style="border-left: 4px solid #8b5cf6;">
                    <div class="lbl"><?php esc_html_e('Avg. Time on Page', 'bunseki-analytic'); ?></div>
                    <div class="val" style="color:#8b5cf6;"><?php echo esc_html($time_str); ?> <?php echo wp_kses_post( bunseki_trend_html( $avg_duration, $prev['avg_duration'] ?? null ) ); ?></div>
                    <div class="sub"><?php esc_html_e('Active time in tab', 'bunseki-analytic'); ?></div>
                </div>
                <div class="bun-card kpi" style="border-left: 4px solid #f59e0b;">
                    <div class="lbl"><?php esc_html_e('Bounce Rate', 'bunseki-analytic'); ?></div>
                    <div class="val" style="color:#d97706;"><?php echo null === $bounce ? '–' : esc_html( number_format_i18n( (float) $bounce, 1 ) . ' %' ); ?></div>
                    <div class="sub"><?php esc_html_e('Visits with only one page (last 7 days)', 'bunseki-analytic'); ?></div>
                </div>
                <div class="bun-card kpi" style="border-left: 4px solid #0ea5e9;">
                    <div class="lbl"><?php esc_html_e('Bot Hits', 'bunseki-analytic'); ?></div>
                    <div class="val" style="color:#0ea5e9;"><?php echo esc_html( number_format( (float) $bot_hits ) ); ?></div>
                    <div class="sub"><?php esc_html_e('Scanner & AI', 'bunseki-analytic'); ?></div>
                </div>
            </div>

            <?php
            // Notes per day for the chart markers.
            $notes_by_day = [];
            foreach ( $notes as $n ) {
                $notes_by_day[ $n['date'] ][] = $n['text'];
            }
            ?>
            <div class="bun-card chart-card">
                <h3 style="display:flex; justify-content:space-between; align-items:center;">
                    <span>📈 <?php echo esc_html(/* translators: %s: Time range */ sprintf(__('Traffic Stream (%s)', 'bunseki-analytic'), $range === 'all' ? 'All' : $range.' Days')); ?></span>
                    <span style="font-size:13px; font-weight:normal; color:#64748b;">
                        <span style="color:#3b82f6;">■</span> <?php esc_html_e('Human Visitors', 'bunseki-analytic'); ?> &nbsp;&nbsp;
                        <span style="color:#cbd5e1;">■</span> <?php esc_html_e('Bots & Crawlers', 'bunseki-analytic'); ?> &nbsp;&nbsp;
                        <span class="bun-pin">●</span> <?php esc_html_e('Note', 'bunseki-analytic'); ?>
                    </span>
                </h3>
                <div class="bun-chart" style="height: 320px; padding-bottom: 5px;">
                    <?php foreach($chart_data as $date => $vals):
                        $h_u  = ($max_val > 0) ? round(($vals['u'] / $max_val) * 100) : 0;
                        $h_b  = ($max_val > 0) ? round(($vals['b'] / $max_val) * 100) : 0;
                        $note = isset( $notes_by_day[ $date ] ) ? implode( ' / ', $notes_by_day[ $date ] ) : '';
                        $tip  = $date . ' | User: ' . number_format( (float) $vals['u'] ) . ' | Bot: ' . number_format( (float) $vals['b'] ) . ( $note !== '' ? ' | 📌 ' . $note : '' );
                    ?>
                        <div style="flex:1; display:flex; flex-direction:column; height:100%;">
                            <div class="bar-stack<?php echo $note !== '' ? ' has-note' : ''; ?>" style="width:100%; flex:1;" title="<?php echo esc_attr( $tip ); ?>">
                                <div class="b-bot" style="height:<?php echo esc_attr($h_b); ?>%"></div>
                                <div class="b-usr" style="height:<?php echo esc_attr($h_u); ?>%"></div>
                            </div>
                            <div style="text-align:center; font-size:10px; color:#94a3b8; margin-top:8px; font-weight:500;">
                                <?php echo esc_html( substr( $date, 8, 2 ) . '.' . substr( $date, 5, 2 ) ); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="bun-card" style="margin-top:18px;">
                <h3>📌 <?php esc_html_e('Notes', 'bunseki-analytic'); ?></h3>
                <p class="bun-desc"><?php esc_html_e('Mark events like a server move or a big import, so spikes and dips can be explained later. Notes appear as markers in the chart.', 'bunseki-analytic'); ?></p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bun-note-form">
                    <input type="hidden" name="action" value="bunseki_add_note">
                    <?php wp_nonce_field( 'bunseki_add_note' ); ?>
                    <input type="date" name="note_date" value="<?php echo esc_attr( Bunseki_Helper::local_date() ); ?>" required>
                    <input type="text" name="note_text" maxlength="120" class="bun-input" placeholder="<?php esc_attr_e( 'e.g. Server move', 'bunseki-analytic' ); ?>" required>
                    <button type="submit" class="button button-secondary"><?php esc_html_e( 'Add note', 'bunseki-analytic' ); ?></button>
                </form>
                <?php if ( $notes ) : ?>
                <table class="bun-table" style="margin-top:12px;">
                    <?php foreach ( array_reverse( $notes, true ) as $idx => $n ) : ?>
                    <tr>
                        <td style="width:110px; color:#64748b;"><?php echo esc_html( $n['date'] ); ?></td>
                        <td><?php echo esc_html( $n['text'] ); ?></td>
                        <td class="text-r"><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bunseki_delete_note&note=' . (int) $idx ), 'bunseki_delete_note' ) ); ?>" style="color:#b91c1c;"><?php esc_html_e( 'Delete', 'bunseki-analytic' ); ?></a></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
                <?php endif; ?>
            </div>
        </div>

        <div id="tab-content" class="bun-tab-content">
            <div class="bun-grid-main">
                <div class="bun-stack">
                    <?php if($live > 0 && !empty($live_pages)): ?>
                    <div class="bun-card" style="border-left: 4px solid #ef4444; background: #fff5f5;">
                        <h3 style="color: #b91c1c; margin-top:0; border-bottom: 1px solid #fecaca; padding-bottom: 15px;"><span class="dot" style="display:inline-block; width:8px; height:8px; background:#ef4444; border-radius:50%; margin-right:8px; animation: pulse 2s infinite;"></span> <?php esc_html_e('Live Right Now', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php foreach($live_pages as $lp): ?>
                            <tr>
                                <td style="width:85%;"><a href="<?php echo esc_url($lp->url); ?>" target="_blank" class="trunc" style="color:#991b1b; font-weight:600;"><?php echo esc_html($lp->url); ?></a></td>
                                <td class="text-r" style="font-weight:bold; color: #ef4444; font-size:16px;"><?php echo esc_html($lp->c); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                    <?php endif; ?>

                    <div class="bun-card">
                        <h3>🔥 <?php esc_html_e('Top Content (by Clicks)', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php foreach($top_pages as $p): $pct = ($views > 0) ? round(($p->c / $views) * 100) : 0; ?>
                            <tr>
                                <td style="width:75%;">
                                    <a href="<?php echo esc_url($p->url); ?>" target="_blank" class="trunc"><?php echo esc_html($p->url); ?></a>
                                    <div class="minibar-bg" style="height:4px; margin-top:6px;"><div class="minibar-fill" style="width:<?php echo esc_attr($pct); ?>%; background:#3b82f6;"></div></div>
                                </td>
                                <td class="text-r"><?php echo esc_html( number_format( (float) $p->c ) ); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>

                    <div class="bun-card" style="border-left: 4px solid #8b5cf6;">
                        <h3 style="color: #6d28d9;">⏱️ <?php esc_html_e('Highest Time on Page (Top 5)', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php if(empty($top_duration)) echo '<tr><td style="color:#999;">' . esc_html__('Not enough data yet...', 'bunseki-analytic') . '</td></tr>'; ?>
                            <?php foreach($top_duration as $td): 
                                $dmins = (int) floor( (float) $td->d / 60 ); $dsecs = (int) round( (float) $td->d ) % 60;
                            ?>
                            <tr>
                                <td style="width:75%;"><a href="<?php echo esc_url($td->url); ?>" target="_blank" class="trunc"><?php echo esc_html($td->url); ?></a></td>
                                <td class="text-r" style="color:#8b5cf6; font-weight:bold;"><?php echo esc_html($dmins.'m '.$dsecs.'s'); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                
                <div class="bun-stack">
                    <div class="bun-card">
                        <h3>🔍 <?php esc_html_e('Top Search Terms', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php if(empty($top_search)) echo '<tr><td style="color:#999;">' . esc_html__('No search data...', 'bunseki-analytic') . '</td></tr>'; ?>
                            <?php foreach($top_search as $s): ?>
                            <tr>
                                <td>
                                    <?php echo esc_html($s->search_term); ?>
                                    <?php if($s->found == 0) echo ' <span style="background:#fecaca; color:#b91c1c; font-size:10px; padding:2px 4px; border-radius:4px; margin-left:5px;">0 ' . esc_html__('Hits', 'bunseki-analytic') . '</span>'; ?>
                                </td>
                                <td class="text-r"><?php echo esc_html( number_format( (float) $s->c ) ); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>

                    <?php if(!empty($lost_chances)): ?>
                    <div class="bun-card" style="border-left: 4px solid #f97316; background: #fffcf9;">
                        <h3 style="color: #c2410c;">⚠️ <?php esc_html_e('Lost Chances (0 Hits)', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php foreach($lost_chances as $lc): ?>
                            <tr><td><strong><?php echo esc_html($lc->search_term); ?></strong></td><td class="text-r"><?php echo esc_html($lc->c); ?></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="bun-grid-main" style="margin-top:20px;">
                <div class="bun-stack">
                    <div class="bun-card">
                        <h3>🚪 <?php esc_html_e('Entry Pages', 'bunseki-analytic'); ?></h3>
                        <p class="bun-hint"><?php esc_html_e('First page of a visit (one visitor on one day, last 7 days).', 'bunseki-analytic'); ?></p>
                        <table class="bun-table">
                            <?php if ( empty( $entry_pages ) ) echo '<tr><td style="color:#999;">' . esc_html__('Not enough data yet...', 'bunseki-analytic') . '</td></tr>'; ?>
                            <?php foreach ( $entry_pages as $p ) : ?>
                            <tr><td style="width:80%;"><a href="<?php echo esc_url( $p->url ); ?>" target="_blank" class="trunc"><?php echo esc_html( $p->url ); ?></a></td><td class="text-r"><?php echo esc_html( number_format( (float) $p->c ) ); ?></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                    <div class="bun-card">
                        <h3>👋 <?php esc_html_e('Exit Pages', 'bunseki-analytic'); ?></h3>
                        <p class="bun-hint"><?php esc_html_e('Last page of a visit.', 'bunseki-analytic'); ?></p>
                        <table class="bun-table">
                            <?php if ( empty( $exit_pages ) ) echo '<tr><td style="color:#999;">' . esc_html__('Not enough data yet...', 'bunseki-analytic') . '</td></tr>'; ?>
                            <?php foreach ( $exit_pages as $p ) : ?>
                            <tr><td style="width:80%;"><a href="<?php echo esc_url( $p->url ); ?>" target="_blank" class="trunc"><?php echo esc_html( $p->url ); ?></a></td><td class="text-r"><?php echo esc_html( number_format( (float) $p->c ) ); ?></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                <div class="bun-stack">
                    <div class="bun-card" style="border-left: 4px solid #ef4444;">
                        <h3 style="color:#b91c1c;">🔗 <?php esc_html_e('404 Errors of Visitors', 'bunseki-analytic'); ?></h3>
                        <p class="bun-hint"><?php esc_html_e('Pages that real visitors could not find. "Internal" counts visits that came from a link on your own site – those links are broken.', 'bunseki-analytic'); ?></p>
                        <table class="bun-table">
                            <tr>
                                <th style="text-align:left;"><?php esc_html_e('URL', 'bunseki-analytic'); ?></th>
                                <th class="text-r"><?php esc_html_e('Internal', 'bunseki-analytic'); ?></th>
                                <th class="text-r"><?php esc_html_e('Total', 'bunseki-analytic'); ?></th>
                            </tr>
                            <?php if ( empty( $human_404 ) ) echo '<tr><td colspan="3" style="color:#999;">' . esc_html__('No 404 errors of visitors. 🎉', 'bunseki-analytic') . '</td></tr>'; ?>
                            <?php foreach ( $human_404 as $p ) : ?>
                            <tr>
                                <td class="trunc" style="color:#dc2626; max-width:320px;" title="<?php echo esc_attr( $p->url ); ?>"><?php echo esc_html( $p->url ); ?></td>
                                <td class="text-r" style="<?php echo (int) $p->internal > 0 ? 'color:#b91c1c;font-weight:bold;' : ''; ?>"><?php echo esc_html( number_format( (float) $p->internal ) ); ?></td>
                                <td class="text-r"><?php echo esc_html( number_format( (float) $p->c ) ); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        
        <div id="tab-categories" class="bun-tab-content">
            <p class="bun-hint" style="margin-top:0;"><?php esc_html_e('Live-tracked views of posts, summed per category and tag (completed days of the selected range). A post with several categories counts for each of them.', 'bunseki-analytic'); ?></p>
            <div class="bun-grid-main">
                <?php foreach ( [ [ '📂', __( 'Categories', 'bunseki-analytic' ), $top_cats, '#3b82f6' ], [ '🏷️', __( 'Tags', 'bunseki-analytic' ), $top_tags, '#10b981' ] ] as [ $icon, $title, $rows, $color ] ) :
                    $max_t = 0; foreach ( $rows as $r ) { $max_t = max( $max_t, (int) $r->v ); } ?>
                <div class="bun-stack">
                    <div class="bun-card">
                        <h3><?php echo esc_html( $icon . ' ' . $title ); ?></h3>
                        <table class="bun-table">
                            <tr>
                                <th style="text-align:left;"><?php esc_html_e('Name', 'bunseki-analytic'); ?></th>
                                <th class="text-r"><?php esc_html_e('Posts', 'bunseki-analytic'); ?></th>
                                <th class="text-r"><?php esc_html_e('Views', 'bunseki-analytic'); ?></th>
                            </tr>
                            <?php if ( empty( $rows ) ) echo '<tr><td colspan="3" style="color:#999;">' . esc_html__('No data yet – views are assigned to posts from version 1.4.0 on and summed up once a day.', 'bunseki-analytic') . '</td></tr>'; ?>
                            <?php foreach ( $rows as $r ) : $pct = $max_t > 0 ? round( (int) $r->v / $max_t * 100 ) : 0; ?>
                            <tr>
                                <td style="width:70%;">
                                    <a href="<?php echo esc_url( (string) get_term_link( (int) $r->term_id ) ); ?>" target="_blank"><strong><?php echo esc_html( $r->name ); ?></strong></a>
                                    <div class="minibar-bg" style="height:4px; margin-top:6px;"><div class="minibar-fill" style="width:<?php echo esc_attr( $pct ); ?>%; background:<?php echo esc_attr( $color ); ?>;"></div></div>
                                </td>
                                <td class="text-r" style="color:#64748b;"><?php echo esc_html( number_format( (float) $r->posts ) ); ?></td>
                                <td class="text-r"><?php echo esc_html( number_format( (float) $r->v ) ); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div id="tab-marketing" class="bun-tab-content">
            <div class="bun-card" style="margin-bottom:20px; border-left:4px solid #10b981;">
                <h3>🏁 <?php esc_html_e('Goals', 'bunseki-analytic'); ?></h3>
                <?php if ( empty( $goals ) ) : ?>
                    <p class="bun-desc"><?php esc_html_e('No goals defined yet. Add them in the Settings tab (e.g. a "Thank you" page or the event "Outbound Link").', 'bunseki-analytic'); ?></p>
                <?php else : ?>
                <table class="bun-table">
                    <tr>
                        <th style="text-align:left;"><?php esc_html_e('Goal', 'bunseki-analytic'); ?></th>
                        <th class="text-r"><?php esc_html_e('Reached', 'bunseki-analytic'); ?></th>
                        <th class="text-r"><?php esc_html_e('Visitors', 'bunseki-analytic'); ?></th>
                        <th class="text-r"><?php esc_html_e('Conversion Rate', 'bunseki-analytic'); ?></th>
                    </tr>
                    <?php foreach ( $goals as $g ) : $rate = $visitors > 0 ? $g['u'] / $visitors * 100 : 0; ?>
                    <tr>
                        <td><strong><?php echo esc_html( $g['name'] ); ?></strong><br><span class="bun-hint"><?php echo esc_html( ( 'page' === $g['type'] ? __( 'Page', 'bunseki-analytic' ) : __( 'Event', 'bunseki-analytic' ) ) . ': ' . $g['match'] ); ?></span></td>
                        <td class="text-r"><?php echo esc_html( number_format( (float) $g['c'] ) ); ?></td>
                        <td class="text-r"><?php echo esc_html( number_format( (float) $g['u'] ) ); ?></td>
                        <td class="text-r" style="color:#059669; font-weight:bold;"><?php echo esc_html( number_format_i18n( $rate, 2 ) . ' %' ); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
                <?php endif; ?>
            </div>
            <div class="bun-card">
                <h3>🎯 <?php esc_html_e('Campaigns & Marketing (UTM Source)', 'bunseki-analytic'); ?></h3>
                <table class="bun-table">
                    <tr>
                        <th style="text-align:left; padding-bottom:10px;"><?php esc_html_e('Campaign / Source', 'bunseki-analytic'); ?></th>
                        <th class="text-r" style="padding-bottom:10px;"><?php esc_html_e('Visitors', 'bunseki-analytic'); ?></th>
                        <th class="text-r" style="padding-bottom:10px;"><?php esc_html_e('Views', 'bunseki-analytic'); ?></th>
                    </tr>
                    <?php if(empty($top_utm)) echo '<tr><td colspan="3" style="color:#999; padding-top:15px;">' . esc_html__('No UTM campaigns tracked yet. Add ?utm_source=newsletter to your links!', 'bunseki-analytic') . '</td></tr>'; ?>
                    <?php foreach($top_utm as $utm): ?>
                    <tr>
                        <td><strong><?php echo esc_html($utm->utm_source); ?></strong></td>
                        <td class="text-r" style="color:#06b6d4; font-weight:bold;"><?php echo esc_html( number_format( (float) $utm->u ) ); ?></td>
                        <td class="text-r"><?php echo esc_html( number_format( (float) $utm->c ) ); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </div>
            
            <div class="bun-card" style="margin-top: 20px;">
                <h3>🖱️ <?php esc_html_e('Custom Events & Downloads', 'bunseki-analytic'); ?></h3>
                <table class="bun-table">
                    <tr>
                        <th style="text-align:left; padding-bottom:10px;"><?php esc_html_e('Event Type', 'bunseki-analytic'); ?></th>
                        <th style="text-align:left; padding-bottom:10px;"><?php esc_html_e('Target / Value', 'bunseki-analytic'); ?></th>
                        <th class="text-r" style="padding-bottom:10px;"><?php esc_html_e('Triggered', 'bunseki-analytic'); ?></th>
                    </tr>
                    <?php if(empty($top_events)) echo '<tr><td colspan="3" style="color:#999; padding-top:15px;">' . esc_html__('No events tracked yet. Clicks on external links and downloads (.pdf, .zip) will appear here automatically!', 'bunseki-analytic') . '</td></tr>'; ?>
                    <?php foreach($top_events as $evt): ?>
                    <tr>
                        <td><strong><?php echo esc_html($evt->event_name); ?></strong></td>
                        <td class="trunc" style="max-width: 300px;" title="<?php echo esc_attr($evt->event_val); ?>"><?php echo esc_html($evt->event_val); ?></td>
                        <td class="text-r" style="color:#8b5cf6; font-weight:bold;"><?php echo esc_html( number_format( (float) $evt->c ) ); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        </div>
        
        <div id="tab-tech" class="bun-tab-content">
            <div class="bun-card" style="margin-bottom:20px;">
                <h3>⚡ <?php esc_html_e('Core Web Vitals (75th percentile, last 7 days)', 'bunseki-analytic'); ?></h3>
                <p class="bun-hint"><?php esc_html_e('Measured in the browsers of your visitors (Chromium-based browsers report all three values). Green = good, orange = needs improvement, red = poor.', 'bunseki-analytic'); ?></p>
                <div class="bun-vitals">
                    <?php
                    $vdefs = [
                        'lcp' => [ 'Largest Contentful Paint (LCP)', 2500, 4000, static fn( $v ) => number_format_i18n( $v / 1000, 2 ) . ' s' ],
                        'inp' => [ 'Interaction to Next Paint (INP)', 200, 500, static fn( $v ) => number_format_i18n( $v ) . ' ms' ],
                        'cls' => [ 'Cumulative Layout Shift (CLS)', 100, 250, static fn( $v ) => number_format_i18n( $v / 1000, 3 ) ],
                    ];
                    foreach ( $vdefs as $key => [ $label, $good, $poor, $fmt ] ) :
                        $vv    = $vitals[ $key ] ?? [ 'n' => 0, 'p75' => null ];
                        $class = null === $vv['p75'] ? '' : ( $vv['p75'] <= $good ? 'good' : ( $vv['p75'] <= $poor ? 'mid' : 'bad' ) );
                    ?>
                    <div class="bun-vital <?php echo esc_attr( $class ); ?>">
                        <div class="lbl"><?php echo esc_html( $label ); ?></div>
                        <div class="val"><?php echo null === $vv['p75'] ? '–' : esc_html( $fmt( $vv['p75'] ) ); ?></div>
                        <div class="sub"><?php echo esc_html( sprintf( /* translators: %s: number of measurements */ __( '%s measurements', 'bunseki-analytic' ), number_format_i18n( $vv['n'] ) ) ); ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="bun-grid-main">
                <div class="bun-stack">
                    <div class="bun-card">
                        <h3>🌍 <?php esc_html_e('Traffic Sources', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php foreach($top_refs as $r): $pct = ($views > 0) ? round(($r->c / $views) * 100) : 0; ?>
                            <tr>
                                <td style="width:75%;">
                                    <strong><?php echo esc_html($r->ref_domain); ?></strong>
                                    <div class="minibar-bg" style="height:4px; margin-top:6px;"><div class="minibar-fill" style="width:<?php echo esc_attr($pct); ?>%; background:#10b981;"></div></div>
                                </td>
                                <td class="text-r"><?php echo esc_html( number_format( (float) $r->c ) ); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>

                    <div class="bun-card">
                        <h3>🤖 <?php esc_html_e('Top Bots', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php foreach($top_bots as $b): $pct = ($bot_hits > 0) ? round(($b->h / $bot_hits) * 100) : 0; ?>
                            <tr>
                                <td>
                                    <strong><?php echo esc_html($b->bot_name); ?></strong>
                                    <div class="minibar-bg" style="height:4px; margin-top:6px;"><div class="minibar-fill" style="width:<?php echo esc_attr($pct); ?>%; background:#cbd5e1;"></div></div>
                                </td>
                                <td class="text-r"><?php echo esc_html( number_format( (float) $b->h ) ); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                
                <div class="bun-stack">
                    <div class="bun-card">
                        <h3>🌍 <?php esc_html_e('Top Languages', 'bunseki-analytic'); ?></h3><table class='bun-table'><?php foreach($stats_lang as $l): ?><tr><td><?php echo esc_html($l->lang); ?></td><td class='text-r'><?php echo esc_html($l->c); ?></td></tr><?php endforeach; ?></table><br><h3>📱 <?php esc_html_e('Devices', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php foreach($stats_device as $d): ?>
                            <tr><td><?php echo esc_html($d->device); ?></td><td class="text-r"><?php echo esc_html($d->c); ?></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                    
                    <?php if(!empty($bot_404)): ?>
                    <div class="bun-card" style="border-left: 4px solid #ef4444; background:#fffafa;">
                        <h3 style="color:#b91c1c;">⚠️ <?php esc_html_e('Bot 404', 'bunseki-analytic'); ?></h3>
                        <table class="bun-table">
                            <?php foreach($bot_404 as $p): ?>
                            <tr><td class="trunc" style="color:#dc2626;"><?php echo esc_html($p->url); ?></td><td class="text-r"><?php echo esc_html($p->h); ?></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    
        <div id="tab-settings" class="bun-tab-content">
            <form method="post" action="options.php">
            <?php settings_fields('bunseki_settings_group'); ?>
            <div class="bun-grid-main">
                <div class="bun-stack">
                    <div class="bun-card">
                        <h3>🛡️ <?php esc_html_e('Security & Firewall', 'bunseki-analytic'); ?></h3>

                        <label style="font-weight: 600; color: #1e293b; display: flex; align-items: center; gap: 10px; cursor: pointer;">
                            <input type="hidden" name="bunseki_block_bots" value="0">
                            <input type="checkbox" name="bunseki_block_bots" value="1" <?php checked(get_option('bunseki_block_bots', '0'), '1'); ?>>
                            <?php esc_html_e('Block AI-Scrapers & Bad Bots', 'bunseki-analytic'); ?>
                        </label>
                        <p style="color: #64748b; font-size: 13px; margin-top: 5px;"><?php esc_html_e('When activated, Bunseki acts as a firewall. It instantly returns a 403 Forbidden status to known AI training bots (like GPTBot, ClaudeBot, ByteSpider) and aggressive generic scrapers. This protects your content and saves massive server bandwidth. Good bots (Google, Bing) are still allowed.', 'bunseki-analytic'); ?></p>

                        <label class="bun-label" for="bunseki_bot_block_extra"><?php esc_html_e('Also block (one user agent fragment per line):', 'bunseki-analytic'); ?></label>
                        <textarea id="bunseki_bot_block_extra" name="bunseki_bot_block_extra" rows="4" class="bun-input bun-mono" placeholder="SomeScraperBot"><?php echo esc_textarea( (string) get_option( 'bunseki_bot_block_extra', '' ) ); ?></textarea>

                        <label class="bun-label" for="bunseki_bot_allow"><?php esc_html_e('Never block (one user agent fragment per line), e.g. your uptime monitor:', 'bunseki-analytic'); ?></label>
                        <textarea id="bunseki_bot_allow" name="bunseki_bot_allow" rows="4" class="bun-input bun-mono" placeholder="UptimeRobot"><?php echo esc_textarea( (string) get_option( 'bunseki_bot_allow', '' ) ); ?></textarea>
                        <p class="bun-hint"><?php esc_html_e('Matching ignores upper and lower case. The lists only apply while the firewall is on.', 'bunseki-analytic'); ?></p>
                    </div>

                    <div class="bun-card">
                        <h3>🗄️ <?php esc_html_e('Data Retention', 'bunseki-analytic'); ?></h3>
                        <label class="bun-label" for="bunseki_retention_days"><?php esc_html_e('Keep detailed raw data for:', 'bunseki-analytic'); ?></label>
                        <select id="bunseki_retention_days" name="bunseki_retention_days" class="bun-select">
                            <?php
                            $ret = (int) get_option( 'bunseki_retention_days', 3650 );
                            foreach ( bunseki_retention_choices() as $choice ) :
                                $label = 0 === $choice
                                    ? __( 'Forever', 'bunseki-analytic' )
                                    /* translators: %d: number of years */
                                    : sprintf( _n( '%d year', '%d years', (int) round( $choice / 365 ), 'bunseki-analytic' ), (int) round( $choice / 365 ) );
                            ?>
                            <option value="<?php echo esc_attr( (string) $choice ); ?>" <?php selected( $ret, $choice ); ?>><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="bun-hint"><?php esc_html_e('Older page views, events and bot hits are deleted once a day. Daily totals (visitors, views, chart, categories) are kept, so long-term statistics stay available.', 'bunseki-analytic'); ?></p>

                        <hr style="border: 0; border-top: 1px solid #e2e8f0; margin: 20px 0;">

                        <label style="font-weight: 600; color: #1e293b; display: flex; align-items: center; gap: 10px; cursor: pointer;">
                            <input type="hidden" name="bunseki_delete_on_uninstall" value="0">
                            <input type="checkbox" name="bunseki_delete_on_uninstall" value="1" <?php checked( (int) get_option( 'bunseki_delete_on_uninstall', 0 ), 1 ); ?>>
                            <?php esc_html_e('Delete all statistics when the plugin is deleted', 'bunseki-analytic'); ?>
                        </label>
                        <p style="color: #64748b; font-size: 13px; margin-top: 5px;"><?php esc_html_e('Off by default: deactivating or deleting Bunseki keeps your data. Turn this on only if you want the tables and settings removed together with the plugin.', 'bunseki-analytic'); ?></p>
                    </div>
                </div>

                <div class="bun-stack">
                    <div class="bun-card">
                        <h3>📧 <?php esc_html_e('Weekly E-Mail Report', 'bunseki-analytic'); ?></h3>
                        <label style="font-weight: 600; color: #1e293b; display: flex; align-items: center; gap: 10px; cursor: pointer;">
                            <input type="hidden" name="bunseki_email_enabled" value="0">
                            <input type="checkbox" name="bunseki_email_enabled" value="1" <?php checked( (int) get_option( 'bunseki_email_enabled', 0 ), 1 ); ?>>
                            <?php esc_html_e('Send a weekly report', 'bunseki-analytic'); ?>
                        </label>
                        <label class="bun-label" for="bunseki_email_to"><?php esc_html_e('Recipients (comma separated):', 'bunseki-analytic'); ?></label>
                        <input type="text" id="bunseki_email_to" name="bunseki_email_to" class="bun-input" value="<?php echo esc_attr( (string) get_option( 'bunseki_email_to', '' ) ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
                        <p class="bun-hint"><?php esc_html_e('Empty = the administration e-mail address. The report contains visitors and views of the last 7 days compared to the week before, plus the top 5 pages.', 'bunseki-analytic'); ?></p>
                    </div>

                    <div class="bun-card" style="border-left: 4px solid #06b6d4;">
                        <h3>🍪 <?php esc_html_e('GDPR / DSGVO Opt-Out', 'bunseki-analytic'); ?></h3>
                        <p style="color: #334155;"><?php esc_html_e('Bunseki is highly privacy-focused. However, to provide a legally compliant privacy policy, you can allow users to opt-out of tracking entirely.', 'bunseki-analytic'); ?></p>
                        <p style="color: #64748b; font-size: 13px;"><?php esc_html_e('Simply copy this shortcode and paste it anywhere on your Privacy Policy page:', 'bunseki-analytic'); ?></p>
                        <code style="display: block; background: #f1f5f9; padding: 12px; border-radius: 6px; font-size: 15px; user-select: all; font-weight: bold; color: #0f1720;">[bunseki_opt_out]</code>
                        <p class="bun-hint"><?php esc_html_e('A suggested text for your privacy policy is available under Settings → Privacy → Policy Guide.', 'bunseki-analytic'); ?></p>
                    </div>
                </div>
            </div>
            <?php submit_button(__('Save Settings', 'bunseki-analytic')); ?>
            </form>

            <div class="bun-card" style="margin-top:10px;">
                <h3>🏁 <?php esc_html_e('Goals', 'bunseki-analytic'); ?></h3>
                <p class="bun-desc"><?php esc_html_e('A goal is reached when a visitor opens a page or triggers an event. Page: a path like /thank-you (end it with * to include all pages below it). Event: the event name, optionally with a value after a colon; end the value with * to match only its beginning, e.g. "Outbound Link: https://example.com*".', 'bunseki-analytic'); ?></p>
                <form method="post" action="options.php">
                    <?php settings_fields( 'bunseki_goals_group' ); ?>
                    <table class="bun-table bun-goals">
                        <tr>
                            <th style="text-align:left;"><?php esc_html_e('Name', 'bunseki-analytic'); ?></th>
                            <th style="text-align:left;"><?php esc_html_e('Type', 'bunseki-analytic'); ?></th>
                            <th style="text-align:left;"><?php esc_html_e('Page path or event', 'bunseki-analytic'); ?></th>
                        </tr>
                        <?php
                        $saved = array_values( (array) get_option( 'bunseki_goals', [] ) );
                        for ( $gi = 0; $gi < 10; $gi++ ) :
                            $g = $saved[ $gi ] ?? [ 'name' => '', 'type' => 'page', 'match' => '' ];
                        ?>
                        <tr>
                            <td><input type="text" class="bun-input" name="bunseki_goals[<?php echo (int) $gi; ?>][name]" value="<?php echo esc_attr( $g['name'] ); ?>" maxlength="60"></td>
                            <td>
                                <select name="bunseki_goals[<?php echo (int) $gi; ?>][type]" class="bun-select">
                                    <option value="page" <?php selected( $g['type'], 'page' ); ?>><?php esc_html_e('Page', 'bunseki-analytic'); ?></option>
                                    <option value="event" <?php selected( $g['type'], 'event' ); ?>><?php esc_html_e('Event', 'bunseki-analytic'); ?></option>
                                </select>
                            </td>
                            <td><input type="text" class="bun-input bun-mono" name="bunseki_goals[<?php echo (int) $gi; ?>][match]" value="<?php echo esc_attr( $g['match'] ); ?>" maxlength="255"></td>
                        </tr>
                        <?php endfor; ?>
                    </table>
                    <?php submit_button( __( 'Save Goals', 'bunseki-analytic' ) ); ?>
                </form>
            </div>

            <div class="bun-card" style="margin-top:20px;">
                <h3>🧩 <?php esc_html_e('For Developers', 'bunseki-analytic'); ?></h3>
                <p class="bun-desc"><?php esc_html_e('Other plugins and themes can record events from PHP (for example redirects or live searches):', 'bunseki-analytic'); ?></p>
                <code class="bun-code">do_action( 'bunseki_track_event', 'Shortlink', '/go/abc' );</code>
                <p class="bun-desc" style="margin-top:12px;"><?php esc_html_e('In JavaScript:', 'bunseki-analytic'); ?></p>
                <code class="bun-code">bunseki.track( 'Newsletter Signup', 'footer' );</code>
                <p class="bun-desc" style="margin-top:12px;"><?php esc_html_e('WP-CLI (as the PHP-FPM user of the site):', 'bunseki-analytic'); ?></p>
                <code class="bun-code">wp bunseki report --days=7</code>
            </div>
        </div>
            </div>
    <?php
}

function bunseki_render_importer() {
    $nonce = wp_create_nonce('bunseki_import_log');
    ?>
    <div class="bun-wrap">
        <?php bunseki_render_brand_header(); ?>

        <div class="bun-nav">
            <div class="bun-tabs-nav">
                <a class="bun-back" href="<?php echo esc_url( admin_url( 'admin.php?page=bunseki-analytic' ) ); ?>"><span class="dashicons dashicons-arrow-left-alt"></span> <?php esc_html_e('Dashboard', 'bunseki-analytic'); ?></a>
                <span class="bun-tab active"><?php esc_html_e('Log Importer', 'bunseki-analytic'); ?></span>
            </div>
        </div>

        <div class="bun-grid-main">
            <div class="bun-stack">
                <div class="bun-card">
                    <h3><?php esc_html_e('Import an access log', 'bunseki-analytic'); ?></h3>
                    <p class="bun-desc"><?php esc_html_e('Imports Apache or Nginx access logs (combined format) into the Bunseki tables. The file is read in chunks, so large logs do not run into PHP time or memory limits. Days that already have live-tracked data only get bot hits, so pageviews are not counted twice.', 'bunseki-analytic'); ?></p>
                    <label for="log_path" class="bun-label"><?php esc_html_e('Absolute server path to the .log file:', 'bunseki-analytic'); ?></label>
                    <input type="text" id="log_path" class="bun-input bun-mono" value="<?php echo esc_attr( get_option( 'bunseki_auto_log_path' ) ?: ABSPATH . 'access.log' ); ?>">
                    <input type="hidden" id="bunseki_import_nonce" value="<?php echo esc_attr($nonce); ?>">
                    <p class="bun-hint"><?php esc_html_e('Example: ', 'bunseki-analytic'); ?><code>/var/log/nginx/access.log</code></p>

                    <div><button type="button" id="btn-import" class="button button-primary"><?php esc_html_e('Read & Process Log', 'bunseki-analytic'); ?></button></div>

                    <div id="import-progress" style="display:none; margin-top: 18px;">
                        <p id="import-status" class="bun-status"><?php esc_html_e('Start...', 'bunseki-analytic'); ?></p>
                        <div class="bun-progress"><div id="import-bar"></div></div>
                    </div>
                </div>
            </div>

            <div class="bun-stack">
                <div class="bun-card">
                    <h3><?php esc_html_e('Automatic Background Import (Cron)', 'bunseki-analytic'); ?></h3>
                    <form method="post" action="options.php">
                        <?php settings_fields('bunseki_importer_group'); ?>
                        <p class="bun-desc"><?php esc_html_e('Enter a path here so Bunseki automatically imports new logs every 12 hours.', 'bunseki-analytic'); ?></p>
                        <input type="text" name="bunseki_auto_log_path" class="bun-input bun-mono" value="<?php echo esc_attr(get_option('bunseki_auto_log_path')); ?>" placeholder="/var/log/nginx/access.log">
                        <?php submit_button(__('Save Settings', 'bunseki-analytic'), 'primary', 'submit', false); ?>
                    </form>
                </div>
                <div class="bun-card">
                    <h3><?php esc_html_e('WP-CLI', 'bunseki-analytic'); ?></h3>
                    <p class="bun-desc"><?php esc_html_e('For very large or compressed logs (.gz), run the import on the server as the PHP-FPM user of the site:', 'bunseki-analytic'); ?></p>
                    <code class="bun-code">wp bunseki parse_log /var/log/nginx/access.log.2.gz</code>
                </div>
            </div>
        </div>
    </div>

    <?php
}


// --- AJAX BATCH PROCESSOR ---
add_action('wp_ajax_bunseki_import_log', 'bunseki_ajax_import_log');
function bunseki_ajax_import_log() {
    if (!current_user_can('manage_options')) wp_send_json_error(__('Access denied.', 'bunseki-analytic'));

    // CSRF protection
    check_ajax_referer('bunseki_import_log', 'nonce');
    
    $file = isset( $_POST['file'] ) ? sanitize_text_field( wp_unslash( $_POST['file'] ) ) : '';

    // Path whitelist: only files inside the auto-import log directory (or ABSPATH if none is set)
    $auto_path = get_option('bunseki_auto_log_path');
    $allowed_base = $auto_path ? realpath(dirname($auto_path)) : realpath(ABSPATH);
    $real_file = realpath($file);
    if (!$real_file || !$allowed_base || strncmp($real_file, $allowed_base . DIRECTORY_SEPARATOR, strlen($allowed_base) + 1) !== 0) {
        wp_send_json_error(__('Invalid file path.', 'bunseki-analytic'));
    }
    $file = $real_file;
    $offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
    
    if (!file_exists($file) || !is_readable($file)) {
        wp_send_json_error(__('File not found or server permissions (open_basedir) block reading.', 'bunseki-analytic'));
    }
    if (substr($file, -3) === '.gz') {
        wp_send_json_error(__('Compressed .gz logs can only be imported via WP-CLI: wp bunseki parse_log <file>', 'bunseki-analytic'));
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
    $handle = fopen($file, 'r');
    if (!$handle) wp_send_json_error(__('Could not open file.', 'bunseki-analytic'));

    if ($offset > 0) fseek($handle, $offset);

    // Process exactly 2,500 lines per request to stay clear of timeouts.
    $parser = new Bunseki_Log_Parser();
    $lines  = 0;
    while ($lines < 2500 && ($line = fgets($handle)) !== false) {
        $lines++;
        $parser->add_line($line);
    }

    $new_offset = ftell($handle);
    $is_done    = feof($handle) || fgets($handle) === false;
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($handle);

    $parser->flush();
    if ($parser->last_error !== '') {
        wp_send_json_error(__('DATABASE ERROR: ', 'bunseki-analytic') . $parser->last_error);
    }

    bunseki_rollup_dates( $parser->touched_dates() );
    if ($is_done) { bunseki_clear_dashboard_cache(); }
    wp_send_json_success(['offset' => $new_offset, 'done' => $is_done, 'parsed' => $parser->parsed]);
}
