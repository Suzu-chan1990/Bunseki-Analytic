<?php
/**
 * Bunseki Analytic – Database installation, migrations & settings registration
 *
 * @package Bunseki_Analytic
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Schema version; bump when bunseki_migrate_db() gets a new step. */
const BUNSEKI_DB_VERSION = 3;

add_action( 'plugins_loaded', 'bunseki_update_check' );
/**
 * Runs install/migration steps after an update.
 *
 * Only in the admin (not AJAX), WP-Cron or WP-CLI – never on front-end or REST
 * requests – and only in one request at a time. On large sites a schema change
 * of the log table can take long, and parallel visitor requests must never
 * start it or wait for it.
 */
function bunseki_update_check() {
    if ( get_option( 'bunseki_version' ) === BUNSEKI_VERSION ) return;

    $context_ok = ( is_admin() && ! wp_doing_ajax() ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
    if ( ! $context_ok ) return;

    if ( ! bunseki_acquire_upgrade_lock() ) return;
    try {
        bunseki_install_db();
        update_option( 'bunseki_version', BUNSEKI_VERSION );
        bunseki_clear_dashboard_cache();
    } finally {
        delete_option( 'bunseki_upgrade_lock' );
    }
}

/**
 * Simple lock: add_option() fails if the option already exists.
 * A lock older than 15 minutes is treated as stale (crashed request).
 */
function bunseki_acquire_upgrade_lock(): bool {
    if ( add_option( 'bunseki_upgrade_lock', time(), '', false ) ) return true;
    $since = (int) get_option( 'bunseki_upgrade_lock', 0 );
    if ( $since > 0 && ( time() - $since ) > 15 * MINUTE_IN_SECONDS ) {
        update_option( 'bunseki_upgrade_lock', time(), false );
        return true;
    }
    return false;
}

/**
 * True once the log table has the 1.4 columns (post_id, lcp, cls, inp).
 */
function bunseki_has_v3_columns(): bool {
    return (int) get_option( 'bunseki_db_version', 0 ) >= 3;
}

register_activation_hook( BUNSEKI_FILE, 'bunseki_install_db' );

add_action( 'admin_init', 'bunseki_register_settings' );
function bunseki_register_settings() {
    // Each form gets its own option group: options.php resets every option of a group
    // that is missing from the submitted form, so shared groups wipe each other's values.
    register_setting( 'bunseki_settings_group', 'bunseki_block_bots', [
        'type'              => 'integer',
        'sanitize_callback' => 'absint',
        'default'           => 0,
    ] );
    register_setting( 'bunseki_settings_group', 'bunseki_delete_on_uninstall', [
        'type'              => 'integer',
        'sanitize_callback' => 'absint',
        'default'           => 0,
    ] );
    register_setting( 'bunseki_settings_group', 'bunseki_email_enabled', [
        'type'              => 'integer',
        'sanitize_callback' => 'absint',
        'default'           => 0,
    ] );
    register_setting( 'bunseki_settings_group', 'bunseki_email_to', [
        'type'              => 'string',
        'sanitize_callback' => 'bunseki_sanitize_email_list',
        'default'           => '',
    ] );
    register_setting( 'bunseki_settings_group', 'bunseki_retention_days', [
        'type'              => 'integer',
        'sanitize_callback' => 'bunseki_sanitize_retention',
        'default'           => 3650,
    ] );
    register_setting( 'bunseki_settings_group', 'bunseki_bot_block_extra', [
        'type'              => 'string',
        'sanitize_callback' => 'bunseki_sanitize_ua_list',
        'default'           => '',
    ] );
    register_setting( 'bunseki_settings_group', 'bunseki_bot_allow', [
        'type'              => 'string',
        'sanitize_callback' => 'bunseki_sanitize_ua_list',
        'default'           => '',
    ] );
    register_setting( 'bunseki_goals_group', 'bunseki_goals', [
        'type'              => 'array',
        'sanitize_callback' => 'bunseki_sanitize_goals',
        'default'           => [],
    ] );
    register_setting( 'bunseki_importer_group', 'bunseki_auto_log_path', [
        'type'              => 'string',
        'sanitize_callback' => 'bunseki_sanitize_log_path',
        'default'           => '',
    ] );
}

/**
 * Keeps the auto-import path a plain absolute file path.
 */
function bunseki_sanitize_log_path( $value ) {
    $value = trim( sanitize_text_field( (string) $value ) );
    if ( $value === '' ) return '';
    if ( str_contains( $value, '..' ) || str_contains( $value, '://' ) ) {
        add_settings_error( 'bunseki_auto_log_path', 'bunseki_bad_path', __( 'Invalid log path.', 'bunseki-analytic' ) );
        return (string) get_option( 'bunseki_auto_log_path', '' );
    }
    return $value;
}

/** Allowed values for the raw data retention (days; 0 = keep forever). */
function bunseki_retention_choices(): array {
    return [ 365, 730, 1825, 3650, 0 ];
}

function bunseki_sanitize_retention( $value ): int {
    $value = absint( $value );
    return in_array( $value, bunseki_retention_choices(), true ) ? $value : 3650;
}

/**
 * Comma or line separated e-mail addresses; invalid entries are dropped.
 */
function bunseki_sanitize_email_list( $value ): string {
    $parts = preg_split( '/[\s,;]+/', (string) $value ) ?: [];
    $valid = [];
    foreach ( $parts as $p ) {
        $p = sanitize_email( $p );
        if ( $p !== '' && is_email( $p ) ) $valid[] = $p;
    }
    return implode( ', ', array_unique( $valid ) );
}

/**
 * One user agent fragment per line (max. 50 lines, 100 characters each).
 */
function bunseki_sanitize_ua_list( $value ): string {
    $lines = preg_split( '/\r\n|\r|\n/', (string) $value ) ?: [];
    $clean = [];
    foreach ( $lines as $l ) {
        $l = trim( sanitize_text_field( $l ) );
        if ( $l !== '' ) $clean[] = substr( $l, 0, 100 );
    }
    return implode( "\n", array_slice( array_unique( $clean ), 0, 50 ) );
}

/**
 * Goals: up to 10 rows of [ name, type (event|page), match ].
 */
function bunseki_sanitize_goals( $value ): array {
    $out = [];
    foreach ( (array) $value as $g ) {
        if ( ! is_array( $g ) ) continue;
        $name  = substr( trim( sanitize_text_field( (string) ( $g['name'] ?? '' ) ) ), 0, 60 );
        $type  = ( ( $g['type'] ?? '' ) === 'page' ) ? 'page' : 'event';
        $match = substr( trim( sanitize_text_field( (string) ( $g['match'] ?? '' ) ) ), 0, 255 );
        if ( $name === '' || $match === '' ) continue;
        $out[] = [ 'name' => $name, 'type' => $type, 'match' => $match ];
        if ( count( $out ) >= 10 ) break;
    }
    return $out;
}

/**
 * User agent fragments from a list option.
 *
 * @return string[]
 */
function bunseki_ua_list( string $option ): array {
    return array_values( array_filter( array_map( 'trim', explode( "\n", (string) get_option( $option, '' ) ) ) ) );
}

function bunseki_install_db() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    // Main pageview table
    $table_users = $wpdb->prefix . 'bunseki_log';
    $sql_users   = "CREATE TABLE $table_users (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        time datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
        url varchar(255) DEFAULT '' NOT NULL,
        referrer varchar(255) DEFAULT '' NOT NULL,
        ref_domain varchar(100) DEFAULT '' NOT NULL,
        utm_source varchar(50) DEFAULT '' NOT NULL,
        hash varchar(32) DEFAULT '' NOT NULL,
        device varchar(20) DEFAULT 'Desktop' NOT NULL,
        os varchar(50) DEFAULT 'Unknown' NOT NULL,
        browser varchar(50) DEFAULT 'Unknown' NOT NULL,
        lang varchar(5) DEFAULT 'en' NOT NULL,
        width int(5) DEFAULT 0 NOT NULL,
        load_time int(5) DEFAULT 0 NOT NULL,
        ttfb int(5) DEFAULT 0 NOT NULL,
        status int(3) DEFAULT 200 NOT NULL,
        duration int(10) DEFAULT 0 NOT NULL,
        search_term varchar(100) DEFAULT '' NOT NULL,
        search_results int(1) DEFAULT 1 NOT NULL,
        post_id bigint(20) unsigned DEFAULT 0 NOT NULL,
        lcp int(6) DEFAULT 0 NOT NULL,
        cls int(6) DEFAULT 0 NOT NULL,
        inp int(6) DEFAULT 0 NOT NULL,
        PRIMARY KEY  (id),
        KEY time (time),
        KEY url (url),
        KEY hash_url (hash,url)
    ) $charset_collate;";

    // Daily summaries (one row per local day)
    $table_daily = $wpdb->prefix . 'bunseki_daily';
    $sql_daily   = "CREATE TABLE $table_daily (
        date date NOT NULL,
        views int(10) unsigned DEFAULT 0 NOT NULL,
        visitors int(10) unsigned DEFAULT 0 NOT NULL,
        bots int(10) unsigned DEFAULT 0 NOT NULL,
        dur_sum bigint(20) unsigned DEFAULT 0 NOT NULL,
        dur_cnt int(10) unsigned DEFAULT 0 NOT NULL,
        PRIMARY KEY  (date)
    ) $charset_collate;";

    // Daily summaries per post
    $table_post_daily = $wpdb->prefix . 'bunseki_post_daily';
    $sql_post_daily   = "CREATE TABLE $table_post_daily (
        date date NOT NULL,
        post_id bigint(20) unsigned NOT NULL,
        views int(10) unsigned DEFAULT 0 NOT NULL,
        visitors int(10) unsigned DEFAULT 0 NOT NULL,
        PRIMARY KEY  (date,post_id),
        KEY post_date (post_id,date)
    ) $charset_collate;";

    // Custom events table
    $table_events = $wpdb->prefix . 'bunseki_events';
    $sql_events   = "CREATE TABLE $table_events (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        time datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
        event_name varchar(100) DEFAULT '' NOT NULL,
        event_val varchar(255) DEFAULT '' NOT NULL,
        url varchar(255) DEFAULT '' NOT NULL,
        hash varchar(32) DEFAULT '' NOT NULL,
        PRIMARY KEY  (id),
        KEY time (time)
    ) $charset_collate;";

    // Bot tracking table (one row per local day / bot / url / status)
    $table_bots = $wpdb->prefix . 'bunseki_bots';
    $sql_bots   = "CREATE TABLE $table_bots (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        date date DEFAULT '0000-00-00' NOT NULL,
        bot_name varchar(50) DEFAULT 'Unknown' NOT NULL,
        url varchar(255) DEFAULT '' NOT NULL,
        hits int(10) DEFAULT 1 NOT NULL,
        status int(3) DEFAULT 200 NOT NULL,
        last_seen datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY bot_day_url (date, bot_name, url, status)
    ) $charset_collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    // The log table can hold many millions of rows. dbDelta() only creates it;
    // later changes run as explicit, fast migrations (see bunseki_migrate_db()).
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $log_exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_users ) ) );
    if ( ! $log_exists ) {
        dbDelta( $sql_users );
    }
    dbDelta( $sql_bots );
    dbDelta( $sql_events );
    dbDelta( $sql_daily );
    dbDelta( $sql_post_daily );

    bunseki_migrate_db();

    // Register cron jobs
    if ( ! wp_next_scheduled( 'bunseki_weekly_email_event' ) ) {
        wp_schedule_event( time(), 'weekly', 'bunseki_weekly_email_event' );
    }
    if ( ! wp_next_scheduled( 'bunseki_daily_cleanup_event' ) ) {
        wp_schedule_event( time(), 'daily', 'bunseki_daily_cleanup_event' );
    }
    if ( ! wp_next_scheduled( 'bunseki_auto_import_event' ) ) {
        wp_schedule_event( time(), 'twicedaily', 'bunseki_auto_import_event' );
    }

    // Build missing daily summaries in the background (31 days per run).
    if ( ! wp_next_scheduled( 'bunseki_rollup_backfill_event' ) ) {
        wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'bunseki_rollup_backfill_event' );
    }
}

/**
 * Versioned schema migrations that dbDelta cannot express.
 */
function bunseki_migrate_db( bool $allow_slow = false ): bool {
    global $wpdb;
    $from = (int) get_option( 'bunseki_db_version', 0 );
    if ( $from >= BUNSEKI_DB_VERSION ) return true;
    // Fresh installation: dbDelta just created the current schema.
    if ( 0 === $from && ! get_option( 'bunseki_version' ) ) {
        add_option( 'bunseki_email_enabled', 0 );
        update_option( 'bunseki_db_version', BUNSEKI_DB_VERSION );
        return true;
    }
    $from = max( 1, $from );

    $tbl = $wpdb->prefix . 'bunseki_log';

    if ( $from < 2 ) {
        // v2: idx_url duplicated the "url" key created by dbDelta – drop it.
        bunseki_drop_index( $tbl, 'idx_url' );

        // Secondary indexes for dashboard aggregation (previously added on admin_init).
        bunseki_ensure_index( $tbl, 'idx_ref', 'ref_domain' );
        bunseki_ensure_index( $tbl, 'idx_utm', 'utm_source' );
        bunseki_ensure_index( $tbl, 'idx_status', 'status' );
        bunseki_ensure_index( $tbl, 'idx_device', 'device' );

        // Options that no longer do anything.
        delete_option( 'bunseki_db_indexes_added_v1' );
        delete_option( 'bunseki_disable_live_bots' );
    }

    if ( $from < 3 ) {
        // v3: four new columns in the log table. Only done if the database can add them
        // instantly (MariaDB 10.3+ / MySQL 8.0+); otherwise WP-CLI has to do it:
        // wp bunseki migrate
        if ( ! bunseki_add_log_columns( $allow_slow ) ) {
            update_option( 'bunseki_db_version', 2 );
            update_option( 'bunseki_migration_pending', 1, false );
            return false;
        }
        delete_option( 'bunseki_migration_pending' );

        // v3: the weekly e-mail became opt-in. Installations that already had it keep it.
        if ( false === get_option( 'bunseki_email_enabled', false ) ) {
            add_option( 'bunseki_email_enabled', get_option( 'bunseki_version' ) ? 1 : 0 );
        }
        delete_option( 'bunseki_first_day' );
    }

    update_option( 'bunseki_db_version', BUNSEKI_DB_VERSION );
    return true;
}

/**
 * Adds the 1.4 columns to the log table (only those that are missing).
 *
 * @param bool $allow_slow False: ALGORITHM=INSTANT only (fails at once if the database
 *                         would have to rebuild the table). True (WP-CLI): fall back to
 *                         an online rebuild that keeps the table writable.
 */
function bunseki_add_log_columns( bool $allow_slow = false ): bool {
    global $wpdb;

    $table = $wpdb->prefix . 'bunseki_log';
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    $have = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );

    $defs = [
        'post_id' => 'ADD COLUMN `post_id` bigint(20) unsigned NOT NULL DEFAULT 0',
        'lcp'     => 'ADD COLUMN `lcp` int(6) NOT NULL DEFAULT 0',
        'cls'     => 'ADD COLUMN `cls` int(6) NOT NULL DEFAULT 0',
        'inp'     => 'ADD COLUMN `inp` int(6) NOT NULL DEFAULT 0',
    ];
    $add = [];
    foreach ( $defs as $col => $sql ) {
        if ( ! in_array( $col, $have, true ) ) $add[] = $sql;
    }
    if ( ! $add ) return true;

    // Fixed column definitions from the list above; only the table name is variable.
    $clauses   = implode( ', ', $add );
    $suppress  = $wpdb->suppress_errors( true );
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $ok = false !== $wpdb->query( $wpdb->prepare( "ALTER TABLE %i {$clauses}, ALGORITHM=INSTANT", $table ) );
    if ( ! $ok && $allow_slow ) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $ok = false !== $wpdb->query( $wpdb->prepare( "ALTER TABLE %i {$clauses}, ALGORITHM=INPLACE, LOCK=NONE", $table ) );
    }
    if ( ! $ok && $allow_slow ) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $ok = false !== $wpdb->query( $wpdb->prepare( "ALTER TABLE %i {$clauses}", $table ) );
    }
    $wpdb->suppress_errors( $suppress );
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    return $ok;
}

/**
 * Admin notice while the 1.4 columns are missing.
 */
add_action( 'admin_notices', 'bunseki_migration_notice' );
function bunseki_migration_notice() {
    if ( ! get_option( 'bunseki_migration_pending' ) || ! current_user_can( 'manage_options' ) ) return;
    echo '<div class="notice notice-warning"><p><strong>Bunseki Analytic:</strong> '
        . esc_html__( 'The statistics table is too large to be changed during a page view. Please run this command once on the server (as the PHP-FPM user of the site). Until then, post views and Core Web Vitals are not recorded; everything else keeps working.', 'bunseki-analytic' )
        . '</p><p><code>wp bunseki migrate</code></p></div>';
}

/**
 * True if the table has an index with this name.
 */
function bunseki_index_exists( string $table, string $name ): bool {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $name ) );
}

function bunseki_ensure_index( string $table, string $name, string $column ): void {
    global $wpdb;
    if ( bunseki_index_exists( $table, $name ) ) return;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX %i (%i)', $table, $name, $column ) );
}

function bunseki_drop_index( string $table, string $name ): void {
    global $wpdb;
    if ( ! bunseki_index_exists( $table, $name ) ) return;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, $name ) );
}

register_deactivation_hook( BUNSEKI_FILE, 'bunseki_remove_schedule' );
function bunseki_remove_schedule() {
    wp_clear_scheduled_hook( 'bunseki_daily_cleanup_event' );
    wp_clear_scheduled_hook( 'bunseki_weekly_email_event' );
    wp_clear_scheduled_hook( 'bunseki_auto_import_event' );
    wp_clear_scheduled_hook( 'bunseki_rollup_backfill_event' );
}
