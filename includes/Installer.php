<?php
// phpcs:ignoreFile WordPress.DB.DirectDatabaseQuery.DirectQuery WordPress.DB.DirectDatabaseQuery.NoCaching WordPress.DB.DirectDatabaseQuery.SchemaChange
namespace EMEAccounting;

defined( 'ABSPATH' ) || exit;

/**
 * Handles plugin activation, deactivation and uninstall.
 * Creates / updates all custom database tables.
 *
 * Tables created:
 *  - {prefix}emeacc_accounts         Financial accounts (bank, cash, savings…)
 *  - {prefix}emeacc_journal          Journal entries (income / expense / transfer)
 *  - {prefix}emeacc_journal_lines    TODO: Split bookings (one journal → many lines)
 *  - {prefix}emeacc_stock            Stock items
 *  - {prefix}emeacc_stock_movements  Stock in/out history
 *  - {prefix}emeacc_depreciation     Depreciable assets + rules
 *  - {prefix}emeacc_budget           Budget lines per account/category/year
 *  - {prefix}emeacc_import_log       Bank import batches
 *  - {prefix}emeacc_import_lines     Individual bank statement lines (for reconciliation)
 */
class Installer {

    const DB_VERSION_OPTION = 'eme_accounting_db_version';
    const DB_VERSION        = '34';
    const CRON_HOOK         = 'eme_accounting_weekly_rebuild_totals';

    /**
     * Register cron plumbing. Must run on every request (via plugins_loaded),
     * NOT only on activation, because WP-Cron needs the 'weekly' interval and
     * the action callback registered whenever wp-cron.php actually fires.
     */
    public static function init(): void {
        add_filter( 'cron_schedules', [ __CLASS__, 'register_cron_schedule' ] );
        add_action( self::CRON_HOOK, [ 'EMEAccounting\\Accounts', 'scheduled_rebuild_totals' ] );
    }

    public static function register_cron_schedule( array $schedules ): array {
        if ( ! isset( $schedules['weekly'] ) ) {
            $schedules['weekly'] = [
                'interval' => WEEK_IN_SECONDS,
                'display'  => __( 'Once Weekly', 'eme-accounting' ),
            ];
        }
        return $schedules;
    }

    /**
     * Schedule or clear the weekly rebuild cron based on the
     * 'weekly_rebuild_totals' setting. Call this on activation and whenever
     * the settings form is saved, so a toggle takes effect immediately.
     */
    public static function sync_weekly_rebuild_cron(): void {
        $settings  = get_option( 'eme_accounting_settings', [] );
        $enabled   = ! empty( $settings['weekly_rebuild_totals'] );
        $scheduled = wp_next_scheduled( self::CRON_HOOK );

        if ( $enabled && ! $scheduled ) {
            wp_schedule_event( strtotime( 'next sunday 03:00' ), 'weekly', self::CRON_HOOK );
        } elseif ( ! $enabled && $scheduled ) {
            wp_clear_scheduled_hook( self::CRON_HOOK );
        }
    }

    /**
     * Activation hook. WordPress calls it once, also for a network activation
     * (then with $network_wide = true), so loop over all sites ourselves.
     */
    public static function activate( bool $network_wide = false ): void {
        if ( is_multisite() && $network_wide ) {
            foreach ( get_sites( [ 'fields' => 'ids' ] ) as $site_id ) {
                switch_to_blog( $site_id );
                try {
                    self::activate_site();
                } finally {
                    restore_current_blog();
                }
            }
            return;
        }
        self::activate_site();
    }

    private static function activate_site(): void {
        self::install_site();
        self::seed_data();
        // Grant all EME Accounting capabilities to the administrator role.
        \EMEAccounting\Capabilities::add_caps_to_admin();
        // In case of re-activation with a pre-existing 'yes' setting.
        self::sync_weekly_rebuild_cron();
        // Re-arm the Peppol poll when it was already configured.
        \EMEAccounting\PeppolEInvoice::sync_poll_cron();
        \EMEAccounting\PeppolImap::sync_cron();
        //flush_rewrite_rules();
    }

    /**
     * Keep the schema in sync on every request.
     *
     * The activation hook does not fire on silent plugin updates, so this version
     * check is the only place where an update is picked up. Same approach as EME:
     * a named MySQL lock keeps parallel requests (cron, other tabs) from
     * upgrading concurrently.
     */
    public static function maybe_upgrade(): void {
        if ( (int) get_option( self::DB_VERSION_OPTION, '0' ) === (int) self::DB_VERSION ) {
            return;
        }
        self::install_site();
        // New accounts/capabilities may have been added in this version.
        self::seed_data();
        \EMEAccounting\Capabilities::add_caps_to_admin();
    }

    /**
     * Create the tables and apply pending migrations for the current site.
     * Guarded by a named lock, so parallel requests don't upgrade concurrently.
     */
    private static function install_site(): void {
        global $wpdb;

        $lock_name = 'emeacc_db_upgrade_' . $wpdb->prefix;
        $got_lock  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 30)', $lock_name ) );
        if ( $got_lock != 1 ) {
            // another request is already performing the upgrade, let it finish
            return;
        }

        try {
            $current_version = (int) get_option( self::DB_VERSION_OPTION, '0' );
            self::create_tables();
            if ( $current_version && $current_version < (int) self::DB_VERSION ) {
                self::migrate( $current_version );
            }
            update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    /**
     * A new site was created in the network: install the schema for it.
     */
    public static function new_site( \WP_Site $new_site, array $args = [] ): void {
        if ( ! is_multisite() ) return;
        if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! is_plugin_active_for_network( plugin_basename( EME_ACCOUNTING_FILE ) ) ) return;
        switch_to_blog( $new_site->blog_id );
        try {
            self::install_site();
            self::seed_data();
            \EMEAccounting\Capabilities::add_caps_to_admin();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * Run migrations for version upgrades.
     *
     * @param int $current_version The version currently stored in the options.
     *                             0 means "not installed yet": create_tables()
     *                             already made the current schema, so there is
     *                             nothing to migrate.
     */
    private static function migrate( int $current_version ): void {
        global $wpdb;
        if ( $current_version && $current_version < 21 ) {
            //$wpdb->query( "ALTER TABLE {$wpdb->prefix}emeacc_journal ADD INDEX idx_transfer (transfer_id)" );
        }
        if ( $current_version && $current_version < 22 ) {
            // find_match() in Import.php looks up import lines by journal_id
            $table = $wpdb->prefix . 'emeacc_import_lines';
            if ( ! $wpdb->get_var( "SHOW INDEX FROM {$table} WHERE Key_name = 'idx_journal'" ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->query( "ALTER TABLE {$table} ADD INDEX idx_journal (journal_id)" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }
        }
        if ( $current_version && $current_version < 24 ) {
            // The 'peppol' page was added in v23, but some installs already ran
            // that version without the role sync. Fill the new page from the
            // matching named profile (viewer/bookkeeper/manager) so existing
            // roles keep their profile instead of turning 'custom'. Roles that
            // already have an explicit peppol cap are left untouched.
            \EMEAccounting\Capabilities::ensure_page_caps_from_profile( 'peppol' );
        }
        if ( $current_version && $current_version < 26 ) {
            // Manual booking of a Peppol document links it to one journal entry.
            // Version 25 briefly added a separate booking_status column; version
            // 26 derives it from journal_id and renames state to peppol_status.
            self::migrate_peppol_documents_table();
        }
        if ( $current_version && $current_version < 27 ) {
            // "Negeren" and soft-delete are the same thing: a hidden document
            // whose document_id stays in the table so an IMAP overlap scan or
            // an API re-import does not resurrect it.
            self::migrate_peppol_delete_columns();
        }
        if ( $current_version && $current_version < 28 ) {
            // raw_json duplicated every other column and was never read: the
            // UBL file on disk is the original document.
            self::migrate_peppol_drop_raw_json();
        }
        if ( $current_version && $current_version < 29 ) {
            // Show a short subject (first invoice line) in the inbox.
            self::migrate_peppol_extracted_info();
        }
        if ( $current_version && $current_version < 30 ) {
            // Volunteers register moved from eme-vzw-helper to eme-accounting.
            \EMEAccounting\Capabilities::ensure_page_caps_from_profile( 'volunteers' );
        }
        if ( $current_version && $current_version < 31 ) {
            // cash_valuation_note is replaced by the per-year patrimony_note setting.
            $table = $wpdb->prefix . 'emeacc_patrimony';
            if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'cash_valuation_note' ) ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN cash_valuation_note" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }
        }
        if ( $current_version && $current_version < 32 ) {
            // patrimony_note (waarderingsregels-toelichting) is now a per-book-year column.
            $table = $wpdb->prefix . 'emeacc_patrimony';
            if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'patrimony_note' ) ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN patrimony_note TEXT" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }
        }
        if ( $current_version && $current_version < 33 ) {
            // Volunteer settings moved from eme-vzw-helper to eme-accounting.
            // Copy any existing vol_* values from the helper's settings into the
            // accounting settings (without overwriting values already set there).
            $helper = get_option( 'emevzw_helper_settings', [] );
            if ( is_array( $helper ) ) {
                $keys = [ 'vol_day_limit', 'vol_year_limit', 'vol_limits_year', 'vol_limits_url',
                          'vol_km_rate_car', 'vol_km_rate_bike', 'vol_group_id', 'vol_task_categories' ];
                $acct = get_option( 'eme_accounting_settings', [] );
                foreach ( $keys as $key ) {
                    if ( array_key_exists( $key, $helper ) && ! array_key_exists( $key, $acct ) ) {
                        $acct[ $key ] = $helper[ $key ];
                    }
                }
                update_option( 'eme_accounting_settings', $acct );
            }
        }
        if ( $current_version && $current_version < 34 ) {
            // Store payment terms (PaymentTerms/Note) separately from the
            // payment reference (PaymentID) so the reference column stays clean.
            $table = $wpdb->prefix . 'emeacc_peppol_documents';
            if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'payment_terms' ) ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN payment_terms VARCHAR(255) NOT NULL DEFAULT '' AFTER payment_reference" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }
        }
    }

    /** Add the extracted_info column and backfill it from the stored line items. Idempotent. */
    private static function migrate_peppol_extracted_info(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'emeacc_peppol_documents';

        if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'extracted_info' ) ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN extracted_info VARCHAR(255) NOT NULL DEFAULT '' AFTER note" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        $wpdb->query( "UPDATE `{$table}`
            SET extracted_info = LEFT(COALESCE(
                NULLIF(JSON_UNQUOTE(JSON_EXTRACT(items_json, '$[0].name')), ''),
                NULLIF(JSON_UNQUOTE(JSON_EXTRACT(items_json, '$[0].description')), ''),
                ''
            ), 255)
            WHERE extracted_info = '' AND items_json IS NOT NULL AND items_json <> '' AND JSON_VALID(items_json)" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /** Drop the unused raw_json column. Idempotent. */
    private static function migrate_peppol_drop_raw_json(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'emeacc_peppol_documents';

        if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'raw_json' ) ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN raw_json" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    /**
     * Add the soft-delete marker and turn existing "ignored" rows into
     * soft-deleted ones. Idempotent.
     */
    private static function migrate_peppol_delete_columns(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'emeacc_peppol_documents';

        if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'deleted_at' ) ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN deleted_at DATETIME DEFAULT NULL" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        if ( ! $wpdb->get_var( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_deleted_at'" ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` ADD INDEX idx_deleted_at (deleted_at)" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        $wpdb->query( "UPDATE `{$table}` SET processing_status = 'deleted', deleted_at = COALESCE(deleted_at, updated_at) WHERE processing_status = 'ignored'" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Bring the Peppol table to the version 26 schema.
     *
     * Idempotent so both a 24 → 26 upgrade and a 25 → 26 upgrade land in the
     * same state, and so a partially migrated table can be repaired.
     */
    private static function migrate_peppol_documents_table(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'emeacc_peppol_documents';

        $has_state         = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'state' ) ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $has_peppol_status = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'peppol_status' ) ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( $has_state && ! $has_peppol_status ) {
            $wpdb->query( "ALTER TABLE `{$table}` CHANGE COLUMN state peppol_status VARCHAR(20) NOT NULL DEFAULT 'RECEIVED'" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        // booked/unbooked is derived from journal_id, so drop the intermediate column.
        if ( $wpdb->get_var( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_booking_status'" ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` DROP INDEX idx_booking_status" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'booking_status' ) ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN booking_status" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        $columns = [
            'journal_id' => "ALTER TABLE `{$table}` ADD COLUMN journal_id BIGINT UNSIGNED DEFAULT NULL",
            'booked_at'  => "ALTER TABLE `{$table}` ADD COLUMN booked_at DATETIME DEFAULT NULL",
            'booked_by'  => "ALTER TABLE `{$table}` ADD COLUMN booked_by BIGINT UNSIGNED DEFAULT NULL",
        ];
        foreach ( $columns as $column => $sql ) {
            $exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( ! $exists ) {
                $wpdb->query( $sql ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
            }
        }

        if ( ! $wpdb->get_var( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'uniq_peppol_journal'" ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` ADD UNIQUE KEY uniq_peppol_journal (journal_id)" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        if ( ! $wpdb->get_var( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_peppol_status'" ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` ADD INDEX idx_peppol_status (peppol_status)" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        if ( $wpdb->get_var( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_state'" ) ) { //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "ALTER TABLE `{$table}` DROP INDEX idx_state" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    private static function seed_data(): void {
        ChartOfAccounts::seed();
    }

    public static function deactivate( bool $network_deactivating = false ): void {
        //flush_rewrite_rules();
        if ( is_multisite() && $network_deactivating ) {
            foreach ( get_sites( [ 'fields' => 'ids' ] ) as $site_id ) {
                switch_to_blog( $site_id );
                try {
                    self::deactivate_site();
                } finally {
                    restore_current_blog();
                }
            }
            return;
        }
        self::deactivate_site();
    }

    private static function deactivate_site(): void {
        // Always clear, regardless of the setting, so no orphaned cron event
        // survives a deactivation (re-activation will reschedule if enabled).
        wp_clear_scheduled_hook( self::CRON_HOOK );
        wp_clear_scheduled_hook( 'eme_accounting_peppol_poll' );
        wp_clear_scheduled_hook( 'eme_accounting_peppol_imap_poll' );
        wp_unschedule_hook( 'eme_accounting_peppol_fetch_document' ); // per-document events carry args; clear_scheduled_hook() would miss them
    }

    public static function uninstall(): void {
        // The uninstall hook is fired once, also for a network-wide delete,
        // so clean up every site ourselves.
        if ( is_multisite() ) {
            foreach ( get_sites( [ 'fields' => 'ids' ] ) as $site_id ) {
                switch_to_blog( $site_id );
                try {
                    self::uninstall_site();
                } finally {
                    restore_current_blog();
                }
            }
            return;
        }
        self::uninstall_site();
    }

    private static function uninstall_site(): void {
        // Always clean up capabilities, regardless of the delete_on_uninstall setting.
        \EMEAccounting\Capabilities::remove_all_caps();

        if ( get_option( 'eme_accounting_delete_on_uninstall' ) !== 'yes' ) {
            return;
        }
        self::drop_tables();
        delete_option( self::DB_VERSION_OPTION );
        delete_option( 'eme_accounting_delete_on_uninstall' );
        delete_option( 'eme_accounting_settings' );
        delete_option( 'eme_accounting_peppol_settings' );
        wp_clear_scheduled_hook( 'eme_accounting_peppol_poll' );
        wp_clear_scheduled_hook( 'eme_accounting_peppol_imap_poll' );
        wp_unschedule_hook( 'eme_accounting_peppol_fetch_document' ); // per-document events carry args; clear_scheduled_hook() would miss them
    }

    /* ------------------------------------------------------------------
     * Table creation
     * ------------------------------------------------------------------ */
    public static function create_tables(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        // ── Financial accounts ──────────────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_accounts (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name            VARCHAR(150)    NOT NULL,
            iban            VARCHAR(34)     NOT NULL DEFAULT '',
            bic             VARCHAR(11)     NOT NULL DEFAULT '',
            opening_balance DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            opening_date    DATE            DEFAULT NULL,
            is_active       TINYINT(1)      NOT NULL DEFAULT 1,
            sort_order      SMALLINT        NOT NULL DEFAULT 0,
            description     TEXT,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_active (is_active)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Fiscal years ─────────────────────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_fiscal_years (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            year            SMALLINT        NOT NULL UNIQUE,
            start_date      DATE            NOT NULL,
            end_date        DATE            NOT NULL,
            status          ENUM('open','closed') DEFAULT 'open',
            closed_at       DATETIME                     DEFAULT NULL,
            closed_by       BIGINT UNSIGNED              DEFAULT NULL,
            closed_reason   VARCHAR(255)                 DEFAULT NULL,
            reopened_at     DATETIME                     DEFAULT NULL,
            reopened_by     BIGINT UNSIGNED              DEFAULT NULL,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_status (status),
            KEY idx_year (year)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Chart of accounts (rekeningstelsel) ───────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_chart_of_accounts (
            id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            parent_id           BIGINT UNSIGNED              DEFAULT NULL,
            code                VARCHAR(20)     NOT NULL,
            name                VARCHAR(200)    NOT NULL,
            direction           ENUM('in','out') NOT NULL DEFAULT 'out',
            is_active           TINYINT(1)      NOT NULL DEFAULT 1,
            description         TEXT,
            created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_parent (parent_id),
            KEY idx_direction (direction),
            KEY idx_code (code)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Journal entries ─────────────────────────────────────────────
        // Each entry = one financial transaction (may have multiple lines)
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_journal (
            id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            entry_date          DATE            NOT NULL,
            booking_date        DATE                     DEFAULT NULL,
            description         VARCHAR(255)    NOT NULL,
            category            VARCHAR(100)    NOT NULL DEFAULT '',
            amount              DECIMAL(14,2)   NOT NULL,
            direction           ENUM('in','out','transfer')  NOT NULL DEFAULT 'out',
            account_id          BIGINT UNSIGNED NOT NULL,
            contra_account_id   BIGINT UNSIGNED          DEFAULT NULL,
            transfer_id         BIGINT UNSIGNED          DEFAULT NULL,
            coa_id              BIGINT UNSIGNED          DEFAULT NULL,
            bank_statement_ref  VARCHAR(100)    NOT NULL DEFAULT '',
            bank_statement_seq  VARCHAR(20)     NOT NULL DEFAULT '',
            payment_method      VARCHAR(50)     NOT NULL DEFAULT '',
            vat_code            VARCHAR(10)     NOT NULL DEFAULT '',
            vat_amount          DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            counterparty_vat_number VARCHAR(100)    NOT NULL DEFAULT '',
            counterparty_name   VARCHAR(150)    NOT NULL DEFAULT '',
            eme_payment_id      BIGINT UNSIGNED          DEFAULT NULL,
            eme_event_id        BIGINT UNSIGNED          DEFAULT NULL,
            attachment_url      VARCHAR(500)    NOT NULL DEFAULT '',
            is_reconciled       TINYINT(1)      NOT NULL DEFAULT 0,
            reconciled_at       DATETIME                 DEFAULT NULL,
            import_line_id      BIGINT UNSIGNED          DEFAULT NULL,
            fiscal_year         SMALLINT        NOT NULL,
            is_closing_entry    TINYINT(1)      NOT NULL DEFAULT 0,
            notes               TEXT,
            created_by          BIGINT UNSIGNED          DEFAULT NULL,
            created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_by          BIGINT UNSIGNED          DEFAULT NULL,
            updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_date (entry_date),
            KEY idx_account (account_id),
            KEY idx_coa (coa_id),
            KEY idx_fiscal_year (fiscal_year),
            KEY idx_closing (is_closing_entry),
            KEY idx_category (category),
            KEY idx_reconciled (is_reconciled),
            KEY idx_eme_payment (eme_payment_id),
            KEY idx_bank_ref (bank_statement_ref),
            KEY idx_transfer (transfer_id),
            KEY idx_fiscal_account (fiscal_year, account_id)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Stock items ─────────────────────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_stock (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name            VARCHAR(150)    NOT NULL,
            sku             VARCHAR(50)     NOT NULL DEFAULT '',
            description     TEXT,
            unit            VARCHAR(20)     NOT NULL DEFAULT 'stuk',
            purchase_price  DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            sale_price      DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            current_qty     DECIMAL(12,3)   NOT NULL DEFAULT 0.000,
            min_qty         DECIMAL(12,3)   NOT NULL DEFAULT 0.000,
            account_id      BIGINT UNSIGNED          DEFAULT NULL,
            is_active       TINYINT(1)      NOT NULL DEFAULT 1,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY sku (sku),
            KEY idx_active (is_active)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Stock movements ─────────────────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_stock_movements (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            stock_id        BIGINT UNSIGNED NOT NULL,
            movement_date   DATE            NOT NULL,
            type            ENUM('in','out','adjustment','write_off') NOT NULL,
            qty             DECIMAL(12,3)   NOT NULL,
            unit_price      DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            total_value     DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            journal_id      BIGINT UNSIGNED          DEFAULT NULL,
            notes           VARCHAR(255)    NOT NULL DEFAULT '',
            created_by      BIGINT UNSIGNED          DEFAULT NULL,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_stock (stock_id),
            KEY idx_date (movement_date)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Depreciable assets ──────────────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_depreciation (
            id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name                VARCHAR(150)    NOT NULL,
            description         TEXT,
            purchase_date       DATE            NOT NULL,
            purchase_price      DECIMAL(14,2)   NOT NULL,
            residual_value      DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            useful_life_years   SMALLINT        NOT NULL DEFAULT 5,
            method              VARCHAR(150)    NOT NULL DEFAULT 'linear',
            asset_type          VARCHAR(150)    NOT NULL DEFAULT 'machines',
            account_id          BIGINT UNSIGNED          DEFAULT NULL,
            depreciation_account_id BIGINT UNSIGNED      DEFAULT NULL,
            current_book_value  DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            last_depreciation   DATE                     DEFAULT NULL,
            is_active           TINYINT(1)      NOT NULL DEFAULT 1,
            notes               TEXT,
            created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_active (is_active)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Budget lines ────────────────────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_budget (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            fiscal_year     SMALLINT        NOT NULL,
            coa_id          BIGINT UNSIGNED NOT NULL,
            budgeted_amount DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_year_coa (fiscal_year, coa_id),
            KEY idx_year (fiscal_year)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Staat van het Vermogen (Bijlage C – per boekjaar) ───────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_patrimony (
            id                          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
            fiscal_year                 SMALLINT        NOT NULL,

            -- Sectie 1: Waarderingsregels (art. 6)
            depr_machines_new_years     TINYINT         NOT NULL DEFAULT 5,
            depr_machines_used_years    TINYINT         NOT NULL DEFAULT 2,
            depr_computers_new_years    TINYINT         NOT NULL DEFAULT 5,
            depr_computers_used_years   TINYINT         NOT NULL DEFAULT 2,
            depr_furniture_new_years    TINYINT         NOT NULL DEFAULT 5,
            depr_furniture_used_years   TINYINT         NOT NULL DEFAULT 2,
            depr_other_new_years        TINYINT         NOT NULL DEFAULT 5,
            depr_other_used_years       TINYINT         NOT NULL DEFAULT 2,
            depr_method                 VARCHAR(12)     NOT NULL DEFAULT 'linear',
            patrimony_note              TEXT,

            -- Sectie 2: Aanpassing waarderingsregels (art. 7)
            valuation_changes           TEXT,

            -- Sectie 3: Bijkomende inlichtingen (art. 14)
            additional_info             TEXT,

            -- Sectie 4: Bezittingen
            asset_real_estate           DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            asset_machines              DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            asset_movables              DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            asset_stocks                DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            asset_receivables           DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            asset_investments           DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            asset_cash                  DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            asset_other                 DECIMAL(12,2)   NOT NULL DEFAULT 0.00,

            -- Sectie 4: Schulden
            liab_financial              DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            liab_suppliers              DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            liab_members                DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            liab_fiscal_social          DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            liab_other                  DECIMAL(12,2)   NOT NULL DEFAULT 0.00,

            -- Sectie 4: Rechten
            right_subsidies             DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            right_donations             DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            right_other                 DECIMAL(12,2)   NOT NULL DEFAULT 0.00,

            -- Sectie 4: Verplichtingen
            oblig_mortgages             DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            oblig_guarantees            DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
            oblig_other                 DECIMAL(12,2)   NOT NULL DEFAULT 0.00,

            -- Sectie 5
            non_numeric_obligations     TEXT,

            status                      ENUM('draft','final') NOT NULL DEFAULT 'draft',
            notes                       TEXT,
            created_at                  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at                  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_year (fiscal_year)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // ── Aggregated account totals (single row per account) ─────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_account_totals (
            account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            delta      DECIMAL(14,2)   NOT NULL DEFAULT 0.00
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Bank import batches ─────────────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_import_log (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id      BIGINT UNSIGNED NOT NULL,
            import_date     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            filename        VARCHAR(255)    NOT NULL DEFAULT '',
            format          VARCHAR(20)     NOT NULL DEFAULT 'csv',
            total_lines     INT(11)         NOT NULL DEFAULT 0,
            matched_lines   INT(11)         NOT NULL DEFAULT 0,
            unmatched_lines INT(11)         NOT NULL DEFAULT 0,
            imported_by     BIGINT UNSIGNED          DEFAULT NULL,
            notes           VARCHAR(255)    NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            KEY idx_account (account_id)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Individual bank statement lines ─────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_import_lines (
            id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            import_log_id       BIGINT UNSIGNED NOT NULL,
            account_id          BIGINT UNSIGNED NOT NULL,
            transaction_date    DATE            NOT NULL,
            value_date          DATE                     DEFAULT NULL,
            description         VARCHAR(500)    NOT NULL DEFAULT '',
            counterparty_name   VARCHAR(150)    NOT NULL DEFAULT '',
            counterparty_iban   VARCHAR(34)     NOT NULL DEFAULT '',
            amount              DECIMAL(14,2)   NOT NULL,
            bank_ref            VARCHAR(100)    NOT NULL DEFAULT '',
            structured_ref      VARCHAR(21)     NOT NULL DEFAULT '',
            status              ENUM('pending','matched','ignored','manual') NOT NULL DEFAULT 'pending',
            journal_id          BIGINT UNSIGNED          DEFAULT NULL,
            raw_data            TEXT,
            created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_import (import_log_id),
            KEY idx_account (account_id),
            KEY idx_status (status),
            KEY idx_date (transaction_date),
            KEY idx_status_log (status, import_log_id),
            KEY idx_journal (journal_id)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Peppol inbox (e-invoice.be) ─────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_peppol_documents (
            id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            document_id          VARCHAR(64)     NOT NULL,
            direction            VARCHAR(16)     NOT NULL DEFAULT 'INBOUND',
            peppol_status        VARCHAR(20)     NOT NULL DEFAULT 'RECEIVED',
            document_type        VARCHAR(40)     NOT NULL DEFAULT '',
            invoice_id           VARCHAR(100)    NOT NULL DEFAULT '',
            invoice_date         DATE                     DEFAULT NULL,
            due_date             DATE                     DEFAULT NULL,
            currency             VARCHAR(3)      NOT NULL DEFAULT 'EUR',
            purchase_order       VARCHAR(100)    NOT NULL DEFAULT '',
            vendor_name          VARCHAR(255)    NOT NULL DEFAULT '',
            vendor_tax_id        VARCHAR(64)     NOT NULL DEFAULT '',
            vendor_company_id    VARCHAR(64)     NOT NULL DEFAULT '',
            vendor_email         VARCHAR(190)    NOT NULL DEFAULT '',
            vendor_address       TEXT,
            customer_name        VARCHAR(255)    NOT NULL DEFAULT '',
            customer_tax_id      VARCHAR(64)     NOT NULL DEFAULT '',
            customer_company_id  VARCHAR(64)     NOT NULL DEFAULT '',
            subtotal             DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            total_tax            DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            invoice_total        DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            amount_due           DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
            payment_iban         VARCHAR(34)     NOT NULL DEFAULT '',
            payment_reference    VARCHAR(140)    NOT NULL DEFAULT '',
            payment_terms        VARCHAR(255)    NOT NULL DEFAULT '',
            note                 TEXT,
            extracted_info       VARCHAR(255)    NOT NULL DEFAULT '',
            items_json           LONGTEXT,
            tax_details_json     LONGTEXT,
            attachments_json     LONGTEXT,
            processing_status    VARCHAR(20)     NOT NULL DEFAULT 'new',
            journal_id           BIGINT UNSIGNED          DEFAULT NULL,
            booked_at            DATETIME                 DEFAULT NULL,
            booked_by            BIGINT UNSIGNED          DEFAULT NULL,
            deleted_at           DATETIME                 DEFAULT NULL,
            last_error           TEXT,
            received_at          DATETIME                 DEFAULT NULL,
            fetched_at           DATETIME                 DEFAULT NULL,
            created_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_document (document_id),
            UNIQUE KEY uniq_peppol_journal (journal_id),
            KEY idx_peppol_status (peppol_status),
            KEY idx_invoice_date (invoice_date),
            KEY idx_status (processing_status),
            KEY idx_deleted_at (deleted_at)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // ── Volunteer compensations ─────────────────────────────────────
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}emeacc_vol_comp (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            person_id     BIGINT UNSIGNED NOT NULL,
            person_name   VARCHAR(160) NOT NULL DEFAULT '',
            person_email  VARCHAR(190) NOT NULL DEFAULT '',
            label         VARCHAR(150) NOT NULL DEFAULT '',
            comp_type     VARCHAR(20)  NOT NULL DEFAULT 'forfait',
            travel_mode   VARCHAR(10)  NOT NULL DEFAULT '',
            km            DECIMAL(10,2) NULL,
            km_rate       DECIMAL(10,4) NULL,
            start_date    DATE         NOT NULL,
            end_date      DATE         DEFAULT NULL,
            amount        DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            status        VARCHAR(20)  NOT NULL DEFAULT 'proposed',
            task_signup_id BIGINT UNSIGNED DEFAULT NULL,
            notes         TEXT         NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by    BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_signup (task_signup_id),
            KEY idx_person (person_id, start_date),
            KEY idx_status (status, start_date)
        ) $charset;" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /* ------------------------------------------------------------------
     * Drop all tables (only on explicit uninstall)
     * ------------------------------------------------------------------ */
    private static function drop_tables(): void {
        global $wpdb;
        $tables = [
            'emeacc_vol_comp',
            'emeacc_peppol_documents',
            'emeacc_patrimony',
            'emeacc_fiscal_years',
            'emeacc_import_lines',
            'emeacc_import_log',
            'emeacc_budget',
            'emeacc_account_totals',
            'emeacc_depreciation',
            'emeacc_stock_movements',
            'emeacc_stock',
            'emeacc_journal',
            'emeacc_chart_of_accounts',
            'emeacc_accounts',
        ];
        foreach ( $tables as $table ) {
            $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" ); // phpcs:ignore
        }
    }
}
