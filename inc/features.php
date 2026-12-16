<?php
/**
 * Bunseki Analytic – Admin integrations outside the Bunseki pages:
 * privacy policy text, "Views" column in post lists, statistics box in the editor.
 *
 * @package Bunseki_Analytic
 * @since   1.4.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ========================================================================
// Suggested text for the privacy policy (Settings → Privacy)
// ========================================================================
add_action( 'admin_init', 'bunseki_privacy_policy_content' );
function bunseki_privacy_policy_content() {
    if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) return;

    $paras = [
        __( 'This website uses Bunseki Analytic to count visits. The statistics are stored only in the database of this website; no data is sent to third parties.', 'bunseki-analytic' ),
        __( 'For each page view the following is stored: the address of the page, the referring website, campaign parameters (utm_source), device type, operating system, browser, browser language, screen width, loading times and the time spent on the page.', 'bunseki-analytic' ),
        __( 'Your IP address is not stored. To count visitors, a daily changing code is calculated from the IP address, the browser identifier and the date. It cannot be used to recognize you on another day. For abuse protection the server keeps short-lived temporary files for a few minutes.', 'bunseki-analytic' ),
        __( 'Bunseki sets no cookie of its own for tracking. If your browser sends "Do Not Track", nothing is recorded. You can also turn off the statistics with the opt-out button on this page; it sets the cookie "bunseki_dnt" for one year.', 'bunseki-analytic' ),
    ];

    $html = '';
    foreach ( $paras as $p ) {
        $html .= '<p>' . esc_html( $p ) . '</p>';
    }
    $html .= '<p>[bunseki_opt_out]</p>';

    wp_add_privacy_policy_content( 'Bunseki Analytic', wp_kses_post( $html ) );
}

/**
 * Public post types that get the column and the editor box.
 *
 * @return string[]
 */
function bunseki_tracked_post_types(): array {
    return array_values( get_post_types( [ 'public' => true, 'show_ui' => true ] ) );
}

// ========================================================================
// "Views (30 days)" column in the post lists
// ========================================================================
add_action( 'admin_init', 'bunseki_register_post_columns' );
function bunseki_register_post_columns() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    foreach ( bunseki_tracked_post_types() as $pt ) {
        if ( 'attachment' === $pt ) continue;
        add_filter( "manage_{$pt}_posts_columns", 'bunseki_add_views_column' );
        add_action( "manage_{$pt}_posts_custom_column", 'bunseki_render_views_column', 10, 2 );
    }
}

function bunseki_add_views_column( $columns ) {
    $columns['bunseki_views'] = esc_html__( 'Views (30 days)', 'bunseki-analytic' );
    return $columns;
}

function bunseki_render_views_column( $column, $post_id ) {
    if ( 'bunseki_views' !== $column ) return;

    // One query for all posts of the current list page.
    static $views = null;
    if ( null === $views ) {
        global $wp_query;
        $ids   = $wp_query && ! empty( $wp_query->posts ) ? wp_list_pluck( $wp_query->posts, 'ID' ) : [ $post_id ];
        $views = bunseki_post_views( Bunseki_Helper::local_date( time() - 29 * DAY_IN_SECONDS ), $ids );
    }

    $v = $views[ (int) $post_id ]['v'] ?? 0;
    echo $v ? esc_html( number_format_i18n( $v ) ) : '<span aria-hidden="true">–</span>';
}

// ========================================================================
// Statistics box in the editor (last 30 days of this post)
// ========================================================================
add_action( 'add_meta_boxes', 'bunseki_add_post_meta_box' );
function bunseki_add_post_meta_box() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    foreach ( bunseki_tracked_post_types() as $pt ) {
        if ( 'attachment' === $pt ) continue;
        add_meta_box( 'bunseki_post_stats', __( 'Bunseki: last 30 days', 'bunseki-analytic' ), 'bunseki_render_post_meta_box', $pt, 'side', 'low' );
    }
}

function bunseki_render_post_meta_box( $post ) {
    global $wpdb;

    $from = Bunseki_Helper::local_date( time() - 29 * DAY_IN_SECONDS );
    $sum  = bunseki_post_views( $from, [ (int) $post->ID ] );
    $tot  = $sum[ (int) $post->ID ] ?? [ 'v' => 0, 'u' => 0 ];

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $rows = $wpdb->get_results( $wpdb->prepare(
        'SELECT date, views FROM %i WHERE post_id = %d AND date >= %s',
        $wpdb->prefix . 'bunseki_post_daily', (int) $post->ID, $from
    ) );
    $map = [];
    foreach ( (array) $rows as $r ) $map[ $r->date ] = (int) $r->views;

    $today_v = $tot['v'] - array_sum( $map );
    $map[ Bunseki_Helper::local_date() ] = max( 0, $today_v );
    $max = max( 1, max( $map ) );

    echo '<p style="display:flex;justify-content:space-between;margin:0 0 8px;">';
    echo '<span><strong style="font-size:18px;">' . esc_html( number_format_i18n( $tot['v'] ) ) . '</strong> ' . esc_html__( 'Views', 'bunseki-analytic' ) . '</span>';
    echo '<span><strong style="font-size:18px;">' . esc_html( number_format_i18n( $tot['u'] ) ) . '</strong> ' . esc_html__( 'Visitors', 'bunseki-analytic' ) . '</span>';
    echo '</p>';

    echo '<div style="display:flex;align-items:flex-end;gap:1px;height:48px;border-bottom:1px solid #dcdcde;">';
    for ( $i = 29; $i >= 0; $i-- ) {
        $d = Bunseki_Helper::local_date( time() - $i * DAY_IN_SECONDS );
        $v = $map[ $d ] ?? 0;
        $h = (int) round( $v / $max * 100 );
        echo '<div title="' . esc_attr( $d . ': ' . number_format_i18n( $v ) ) . '" style="flex:1;background:#3b82f6;opacity:.8;height:' . esc_attr( (string) max( $v ? 2 : 0, $h ) ) . '%;"></div>';
    }
    echo '</div>';
    echo '<p class="description" style="margin-top:8px;">' . esc_html__( 'Live-tracked views of this post (log imports are not assigned to posts).', 'bunseki-analytic' ) . '</p>';
}
