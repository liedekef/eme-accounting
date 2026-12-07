<?php
// phpcs:ignoreFile WordPress.DB.DirectDatabaseQuery.DirectQuery WordPress.DB.DirectDatabaseQuery.NoCaching
namespace EMEAccounting;

defined( 'ABSPATH' ) || exit;

use EMEAccounting\Capabilities;

/**
 * Peppol inbox: storage, list/detail, booking and journal links.
 *
 * Documents are stored in {prefix}emeacc_peppol_documents and their UBL / PDF /
 * extra attachments on disk (via EMEFileAttachments). The inbox does not know
 * where a document came from: sources push into it through
 * import_external_document() / upsert_document():
 *
 *   - PeppolEInvoice  e-invoice.be API (webhook + poll)
 *   - PeppolImap      forwarded mails (IMAP mailbox)
 *
 * Deleting a document is a soft delete: the row stays behind with
 * processing_status = 'deleted' so the unique document_id keeps blocking a
 * re-import by an IMAP overlap scan or an API poll. A second delete removes
 * the row and its attachments for real.
 */
class Peppol {

    const OPTION = 'eme_accounting_peppol_settings';
    const TABLE  = 'emeacc_peppol_documents';
    const TYPE   = 'peppol';

    const DOCUMENT_TYPES = [ 'INVOICE', 'CREDIT_NOTE', 'SELFBILLING_INVOICE', 'SELFBILLING_CREDIT_NOTE' ];

    /** Large columns that only the detail view needs; left out of the list query. */
    private const LIST_EXCLUDED_COLUMNS = [ 'items_json', 'tax_details_json', 'attachments_json' ];

    /** @var \EMEFileAttachments|null */
    private static ?\EMEFileAttachments $attachments = null;

    public static function init(): void {
        add_action( 'wp_ajax_eme_accounting_peppol_list',    [ __CLASS__, 'ajax_list' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_get',     [ __CLASS__, 'ajax_get' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_delete',  [ __CLASS__, 'ajax_delete' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_restore', [ __CLASS__, 'ajax_restore' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_book',    [ __CLASS__, 'ajax_book' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_link',    [ __CLASS__, 'ajax_link_journal' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_unlink',  [ __CLASS__, 'ajax_unlink' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_xml_pdf', [ __CLASS__, 'ajax_download_xml_pdf' ] );

        add_action( 'eme_accounting_journal_deleted', [ __CLASS__, 'on_journal_deleted' ] );
    }

    /* ------------------------------------------------------------------
     * Attachments
     * ------------------------------------------------------------------ */

    public static function get_attachments(): \EMEFileAttachments {
        if ( self::$attachments === null ) {
            $upload            = wp_upload_dir();
            self::$attachments = new \EMEFileAttachments(
                $upload['basedir'] . '/eme-accounting',
                $upload['baseurl'] . '/eme-accounting'
            );
        }
        return self::$attachments;
    }

    /* ------------------------------------------------------------------
     * Settings (one option shared by all Peppol sources)
     * ------------------------------------------------------------------ */

    public static function get_settings(): array {
        return wp_parse_args( get_option( self::OPTION, [] ), [
            'api_key'             => '',
            'company_name'        => '',
            'store_xml'           => 1,
            'poll_enabled'        => 1,
            'initial_sync_mode'   => 'now',
            'cursor_created_at'   => '',
            'backfill_page'       => 0,
            'backfill_done'       => 1,
            'webhook_id'          => '',
            'webhook_secret'      => '',
            'webhook_url_override'=> '',
            'last_poll_at'        => '',
            'last_poll_status'    => '',
            'imap_enabled'        => 0,
            'imap_host'           => '',
            'imap_port'           => 993,
            'imap_encryption'     => 'ssl',
            'imap_username'       => '',
            'imap_password'       => '',
            'imap_folder'         => 'INBOX',
            'imap_max_messages'   => 25,
            'imap_delete_after_parse' => 0,
            'imap_checked_at'     => 0,   // unix time of the last successful mailbox scan
            'imap_last_poll_at'   => '',
            'imap_last_poll_status'=> '',
        ] );
    }

    public static function update_settings( array $settings ): void {
        unset( $settings['cursor_ids'], $settings['imap_mark_seen'] ); // legacy keys
        update_option( self::OPTION, $settings, false );
    }

    /** Whether the downloaded UBL XML should be kept on disk (default yes). */
    public static function store_xml_enabled(): bool {
        $settings = self::get_settings();
        return ! empty( $settings['store_xml'] );
    }

    /* ------------------------------------------------------------------
     * AJAX — list / detail / ignore
     * ------------------------------------------------------------------ */

    public static function ajax_list(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_view_ajax( 'peppol' );
        global $wpdb;

        $type          = isset( $_POST['document_type'] ) && $_POST['document_type'] !== '' ? strtoupper( (string) eme_sanitize_request( $_POST['document_type'] ) ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $peppol_status = isset( $_POST['peppol_status'] ) && $_POST['peppol_status'] !== '' ? strtoupper( (string) eme_sanitize_request( $_POST['peppol_status'] ) ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( ! in_array( $type, self::DOCUMENT_TYPES, true ) ) {
            $type = '';
        }
        $status = isset( $_POST['status'] ) && $_POST['status'] !== '' ? sanitize_key( eme_sanitize_request( $_POST['status'] ) ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( ! in_array( $status, [ 'new', 'booked', 'booked_paid', 'autom_paid', 'error', 'deleted' ], true ) ) {
            $status = '';
        }

        $args = [
            'search'        => isset( $_POST['search'] ) && $_POST['search'] !== '' ? eme_sanitize_request( $_POST['search'] ) : '', //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'document_type' => $type,
            'status'        => $status,
            'peppol_status' => $peppol_status,
            'daterange'     => isset( $_POST['daterange'] ) && $_POST['daterange'] !== '' ? eme_sanitize_request( $_POST['daterange'] ) : '', //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        ];

        [ $where_sql, $prepare ] = self::build_where( $args );
        $table   = $wpdb->prefix . self::TABLE;
        $journal = $wpdb->prefix . 'emeacc_journal';
        $from    = "FROM `{$table}` d LEFT JOIN `{$journal}` j ON j.id = d.journal_id";
        $select  = 'SELECT ' . self::list_columns() . ", j.is_reconciled AS journal_is_reconciled {$from}";

        if ( $prepare ) {
            $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from} {$where_sql}", ...$prepare ) ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        } else {
            $total = (int) $wpdb->get_var( "SELECT COUNT(*) {$from} {$where_sql}" ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        $limit = eme_get_ftable_limit();
        $order = self::build_order( eme_get_ftable_orderby() );
        $sql   = "{$select} {$where_sql} ORDER BY {$order} {$limit}";

        if ( $prepare ) {
            $rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$prepare ) ); //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        } else {
            $rows = $wpdb->get_results( $sql ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        $records = [];
        foreach ( (array) $rows as $row ) {
            $row->invoice_date_display = $row->invoice_date ? eme_localized_date( $row->invoice_date . 'UTC', EME_TIMEZONE ) : '';
            $row->due_date_display     = $row->due_date ? eme_localized_date( $row->due_date . 'UTC', EME_TIMEZONE ) : '';
            $row->received_at_display  = $row->received_at ? eme_localized_datetime( $row->received_at . 'UTC', EME_TIMEZONE ) : '';
            $row->journal_edit_url     = ! empty( $row->journal_id ) ? admin_url( 'admin.php?page=emeaccounting-journal&edit=' . (int) $row->journal_id ) : '';
            $row->status               = self::display_status( $row );
            $row->booking_status       = self::booking_state( $row );
            $row->payment_qr_available = EpcQr::is_payable( $row ) ? 1 : 0;
            $row->deleted_at_display   = ! empty( $row->deleted_at ) ? eme_localized_date( $row->deleted_at . 'UTC', EME_TIMEZONE ) : '';
            $row->files                = self::files_html( (int) $row->id );
            unset( $row->journal_is_reconciled );
            $records[]                 = $row;
        }

        wp_send_json( [
            'Result'           => 'OK',
            'Records'          => $records,
            'TotalRecordCount' => $total,
        ] );
    }

    /** Quoted, alias-prefixed column list for the list query: all columns except LIST_EXCLUDED_COLUMNS. */
    private static function list_columns(): string {
        global $wpdb;
        static $columns = null;
        if ( $columns === null ) {
            $table   = $wpdb->prefix . self::TABLE;
            $names   = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $names   = array_diff( $names, self::LIST_EXCLUDED_COLUMNS );
            $columns = $names ? implode( ', ', array_map( static fn( $name ) => 'd.`' . $name . '`', $names ) ) : 'd.id';
        }
        return $columns;
    }

    public static function ajax_get(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_view_ajax( 'peppol' );
        global $wpdb;

        $id      = (int) eme_sanitize_request( $_POST['id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $table   = $wpdb->prefix . self::TABLE;
        $journal = $wpdb->prefix . 'emeacc_journal';
        $row     = $wpdb->get_row( $wpdb->prepare(
            "SELECT d.*, j.is_reconciled AS journal_is_reconciled
             FROM `{$table}` d
             LEFT JOIN `{$journal}` j ON j.id = d.journal_id
             WHERE d.id = %d",
            $id
        ) );
        if ( ! $row ) {
            wp_send_json_error( __( 'Document niet gevonden.', 'eme-accounting' ) );
        }

        $row->items           = json_decode( (string) $row->items_json, true ) ?: [];
        $row->tax_details     = json_decode( (string) $row->tax_details_json, true ) ?: [];
        $row->attachments     = json_decode( (string) $row->attachments_json, true ) ?: [];
        $row->files           = self::files_html( (int) $row->id ) . self::xml_pdf_links_html( $row );
        $row->invoice_date_display = $row->invoice_date ? eme_localized_date( $row->invoice_date . 'UTC', EME_TIMEZONE ) : '';
        $row->due_date_display     = $row->due_date ? eme_localized_date( $row->due_date . 'UTC', EME_TIMEZONE ) : '';
        $row->received_at_display  = $row->received_at ? eme_localized_datetime( $row->received_at . 'UTC', EME_TIMEZONE ) : '';
        $row->fetched_at_display   = $row->fetched_at ? eme_localized_datetime( $row->fetched_at . 'UTC', EME_TIMEZONE ) : '';
        $row->journal_edit_url = ! empty( $row->journal_id ) ? admin_url( 'admin.php?page=emeaccounting-journal&edit=' . (int) $row->journal_id ) : '';
        $row->status           = self::display_status( $row );
        $row->booking_status   = self::booking_state( $row );
        $row->booking_candidates  = empty( $row->journal_id ) ? self::booking_candidates( $row ) : [];
        $row->booking_match_count = count( $row->booking_candidates );
        $row->payment_qr       = EpcQr::for_document( $row );
        $row->deleted_at_display = ! empty( $row->deleted_at ) ? eme_localized_date( $row->deleted_at . 'UTC', EME_TIMEZONE ) : '';
        unset( $row->journal_is_reconciled );

        wp_send_json_success( $row );
    }

    /**
     * Soft-delete a document, or permanently remove it when it is already
     * soft-deleted. The row is kept on the first delete so document_id still
     * blocks re-imports; the linked journal entry is deliberately left alone.
     */
    public static function ajax_delete(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );
        global $wpdb;

        $id   = (int) eme_sanitize_request( $_POST['id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $hard = (int) (bool) eme_sanitize_request( $_POST['hard'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $row  = self::get_document_row( $id );
        if ( ! $row ) {
            wp_send_json_error( __( 'Document niet gevonden.', 'eme-accounting' ) );
        }

        $table  = $wpdb->prefix . self::TABLE;
        $status = (string) $row->processing_status;

        if ( $hard ) {
            if ( $status !== 'deleted' ) {
                wp_send_json_error( __( 'Alleen een verwijderd document kan definitief verwijderd worden.', 'eme-accounting' ) );
            }
            self::get_attachments()->delete_all( $id, self::TYPE );
            $deleted = $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );
            if ( $deleted === false ) {
                wp_send_json_error( __( 'Definitief verwijderen mislukt.', 'eme-accounting' ) );
            }
            wp_send_json_success( [ 'status' => 'hard_deleted' ] );
        }

        $updated = $wpdb->update(
            $table,
            [
                'processing_status' => 'deleted',
                'deleted_at'        => current_time( 'mysql' ),
            ],
            [ 'id' => $id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
        if ( $updated === false ) {
            wp_send_json_error( __( 'Verwijderen mislukt.', 'eme-accounting' ) );
        }
        wp_send_json_success( [ 'status' => 'deleted' ] );
    }

    public static function ajax_restore(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );
        global $wpdb;

        $id  = (int) eme_sanitize_request( $_POST['id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $row = self::get_document_row( $id );
        if ( ! $row ) {
            wp_send_json_error( __( 'Document niet gevonden.', 'eme-accounting' ) );
        }
        if ( (string) $row->processing_status !== 'deleted' ) {
            wp_send_json_error( __( 'Dit document is niet verwijderd.', 'eme-accounting' ) );
        }

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE `{$wpdb->prefix}" . self::TABLE . "`
             SET processing_status = 'new', deleted_at = NULL
             WHERE id = %d",
            $id
        ) );
        if ( $updated === false ) {
            wp_send_json_error( __( 'Terugzetten mislukt.', 'eme-accounting' ) );
        }
        wp_send_json_success( [ 'status' => 'new' ] );
    }

    /* ------------------------------------------------------------------
     * AJAX — booking and journal links
     * ------------------------------------------------------------------ */

    public static function ajax_book(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );

        $id  = (int) eme_sanitize_request( $_POST['id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $row = self::get_document_row( $id );
        if ( ! $row ) {
            wp_send_json_error( __( 'Document niet gevonden.', 'eme-accounting' ) );
        }
        if ( ! empty( $row->journal_id ) ) {
            wp_send_json_error( __( 'Dit document is al geboekt.', 'eme-accounting' ) );
        }
        if ( (string) $row->processing_status === 'deleted' ) {
            wp_send_json_error( __( 'Dit document is verwijderd. Zet het eerst terug.', 'eme-accounting' ) );
        }

        $journal_id = (int) eme_sanitize_request( $_POST['journal_id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( $journal_id > 0 ) {
            $result = self::link_document_to_journal( $row, $journal_id );
            if ( is_wp_error( $result ) ) {
                wp_send_json_error( $result->get_error_message() );
            }
            wp_send_json_success( [
                'journal_id'      => $journal_id,
                'journal_edit_url'=> admin_url( 'admin.php?page=emeaccounting-journal&edit=' . $journal_id ),
                'booking_status'  => 'booked',
            ] );
        }

        $account_id = (int) eme_sanitize_request( $_POST['account_id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $coa_id     = (int) eme_sanitize_request( $_POST['coa_id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( $account_id <= 0 ) {
            wp_send_json_error( __( 'Kies een financiële rekening.', 'eme-accounting' ) );
        }
        $account = Accounts::get( $account_id );
        if ( ! $account || ! (int) $account->is_active ) {
            wp_send_json_error( __( 'Ongeldige of inactieve financiële rekening.', 'eme-accounting' ) );
        }
        $coa = $coa_id > 0 ? ChartOfAccounts::get( $coa_id ) : null;
        if ( ! $coa ) {
            wp_send_json_error( __( 'Kies een geldige rubriek uit het rekeningstelsel.', 'eme-accounting' ) );
        }
        if ( (string) $coa->direction !== self::booking_direction( $row ) ) {
            wp_send_json_error( __( 'De gekozen rubriek past niet bij de richting van dit document.', 'eme-accounting' ) );
        }

        $entry_date = eme_sanitize_request( $_POST['entry_date'] ?? '' ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $entry_date ) ) {
            $entry_date = self::date_or_null( $row->invoice_date ?? null ) ?: current_time( 'Y-m-d' );
        }

        $amount_raw = (string) eme_sanitize_request( $_POST['amount'] ?? '' ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $amount_raw = str_replace( ' ', '', $amount_raw );
        if ( str_contains( $amount_raw, ',' ) ) {
            $amount_raw = str_replace( '.', '', $amount_raw );
            $amount_raw = str_replace( ',', '.', $amount_raw );
        }
        $amount = round( (float) $amount_raw, 2 );
        if ( $amount <= 0 ) {
            $amount = self::booking_amount( $row );
        }
        if ( $amount <= 0 ) {
            wp_send_json_error( __( 'Dit document heeft geen bruikbaar bedrag.', 'eme-accounting' ) );
        }

        $description = trim( (string) eme_sanitize_request( $_POST['description'] ?? '' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $description = mb_substr( $description, 0, 255 );

        $reference = trim( (string) eme_sanitize_request( $_POST['bank_statement_ref'] ?? '' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $reference = mb_substr( $reference, 0, 100 );

        $is_reconciled = (int) (bool) eme_sanitize_request( $_POST['is_reconciled'] ?? 1 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput

        [ $vat_code, $vat_amount ] = self::booking_vat( $row );

        $journal_id = Journal::save( [
            'entry_date'              => $entry_date,
            'description'             => $description,
            'amount'                  => $amount,
            'direction'               => self::booking_direction( $row ),
            'account_id'              => $account_id,
            'coa_id'                  => $coa_id,
            'bank_statement_ref'      => $reference,
            'vat_code'                => $vat_code,
            'vat_amount'              => $vat_amount,
            'counterparty_vat_number' => mb_substr( (string) $row->vendor_tax_id, 0, 100 ),
            'counterparty_name'       => mb_substr( (string) $row->vendor_name, 0, 150 ),
            'is_reconciled'           => $is_reconciled,
            'notes'                   => sprintf( 'Peppol document: %s', (string) $row->document_id ),
        ] );
        if ( is_wp_error( $journal_id ) ) {
            wp_send_json_error( $journal_id->get_error_message() );
        }
        if ( ! $journal_id ) {
            wp_send_json_error( __( 'De boeking kon niet worden aangemaakt.', 'eme-accounting' ) );
        }

        $linked = self::link_document_to_journal( $row, (int) $journal_id );
        if ( is_wp_error( $linked ) ) {
            Journal::delete( (int) $journal_id );
            wp_send_json_error( $linked->get_error_message() );
        }

        wp_send_json_success( [
            'journal_id'       => (int) $journal_id,
            'journal_edit_url' => admin_url( 'admin.php?page=emeaccounting-journal&edit=' . (int) $journal_id ),
            'booking_status'   => 'booked',
        ] );
    }

    public static function ajax_link_journal(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );

        $id         = (int) eme_sanitize_request( $_POST['id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $journal_id = (int) eme_sanitize_request( $_POST['journal_id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $row        = self::get_document_row( $id );
        if ( ! $row ) {
            wp_send_json_error( __( 'Document niet gevonden.', 'eme-accounting' ) );
        }
        if ( $journal_id <= 0 ) {
            wp_send_json_error( __( 'Ongeldige boeking.', 'eme-accounting' ) );
        }

        $result = self::link_document_to_journal( $row, $journal_id );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }
        wp_send_json_success( [
            'journal_id'       => $journal_id,
            'journal_edit_url' => admin_url( 'admin.php?page=emeaccounting-journal&edit=' . $journal_id ),
            'booking_status'   => 'booked',
        ] );
    }

    public static function ajax_unlink(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );
        global $wpdb;

        $id  = (int) eme_sanitize_request( $_POST['id'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $row = self::get_document_row( $id );
        if ( ! $row ) {
            wp_send_json_error( __( 'Document niet gevonden.', 'eme-accounting' ) );
        }

        $table   = $wpdb->prefix . self::TABLE;
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE `{$table}`
             SET journal_id = NULL, booked_at = NULL, booked_by = NULL
             WHERE id = %d",
            $id
        ) );
        if ( $updated === false ) {
            wp_send_json_error( __( 'Ontkoppelen mislukt.', 'eme-accounting' ) );
        }

        wp_send_json_success( [ 'booking_status' => 'unbooked' ] );
    }

    /* ------------------------------------------------------------------
     * Attachments (dispatched from Journal)
     * ------------------------------------------------------------------ */

    public static function ajax_delete_attachment(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );

        // Received invoices are part of the bookkeeping archive: delete the
        // whole document (soft delete) instead of one attachment.
        wp_send_json_error( __( 'Ontvangen Peppol-documenten kunnen niet per bijlage verwijderd worden.', 'eme-accounting' ) );
    }

    public static function ajax_download_attachment(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_view_ajax( 'peppol' );

        $type = isset( $_GET['type'] ) ? sanitize_key( $_GET['type'] ) : '';
        if ( $type !== self::TYPE ) {
            wp_die( 'Invalid attachment type.', '', [ 'response' => 400 ] );
        }
        self::get_attachments()->ajax_download();
    }

    /* ------------------------------------------------------------------
     * Import / storage (used by every source)
     * ------------------------------------------------------------------ */

    /**
     * Find an existing row for a payload, first by document id and then by
     * invoice identity (mail/upload ids differ from API ids).
     *
     * @return object|null Row with document_id and peppol_status.
     */
    public static function find_existing_document( array $doc ): ?object {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        $document_id = self::s( $doc['id'] ?? '', 64 );
        if ( $document_id !== '' ) {
            $exists = $wpdb->get_row( $wpdb->prepare(
                "SELECT document_id, peppol_status FROM `{$table}` WHERE document_id = %s",
                $document_id
            ) );
            if ( $exists ) {
                return $exists;
            }
        }

        $invoice_id   = self::s( $doc['invoice_id'] ?? '', 100 );
        $invoice_date = self::date_or_null( $doc['invoice_date'] ?? null );
        $amount       = abs( (float) ( $doc['invoice_total'] ?? 0 ) );
        if ( $invoice_id === '' || ! $invoice_date || $amount <= 0 ) {
            return null;
        }

        $where  = 'invoice_id = %s AND invoice_date = %s AND ABS(invoice_total - %f) < 0.005';
        $params = [ $invoice_id, $invoice_date, $amount ];

        $tax_id = self::s( $doc['vendor_tax_id'] ?? '', 64 );
        if ( $tax_id !== '' ) {
            $where   .= ' AND vendor_tax_id = %s';
            $params[] = $tax_id;
        } else {
            $vendor = self::s( $doc['vendor_name'] ?? '', 255 );
            if ( $vendor !== '' ) {
                $where   .= ' AND vendor_name = %s';
                $params[] = $vendor;
            }
        }

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT document_id, peppol_status FROM `{$table}` WHERE {$where} ORDER BY id LIMIT 1",
            ...$params
        ) ) ?: null;
    }

    /**
     * Store a document that did not come from the e-invoice.be API (IMAP).
     *
     * @param array<int,array{name:string,contents:string,key?:string,type?:string}> $files
     * @return int|\WP_Error
     */
    public static function import_external_document( array $doc, string $xml = '', array $files = [] ) {
        // The same invoice can arrive through the e-invoice.be API and through
        // a forwarded mail. Reuse the existing row in that case so the
        // XML/PDF is attached to the booking the user already sees.
        $exists = self::find_existing_document( $doc );
        if ( $exists ) {
            $doc['id'] = $exists->document_id;
            $doc['_preserve_status'] = (string) $exists->peppol_status !== '';
        }

        $row_id = self::upsert_document( $doc );
        if ( is_wp_error( $row_id ) ) {
            return $row_id;
        }

        $attachments = self::get_attachments();
        $existing    = [];
        foreach ( $attachments->get_files( (int) $row_id, self::TYPE, '' ) as $file ) {
            $existing[ (string) $file['name'] ] = true;
        }

        if ( $xml !== '' && self::store_xml_enabled() && ! $attachments->get_files( (int) $row_id, self::TYPE, 'ubl' ) ) {
            $name = self::s( $doc['ubl_name'] ?? '', 255 );
            if ( $name === '' ) {
                $name = ( self::s( $doc['invoice_id'] ?? '', 100 ) ?: 'document' ) . '.xml';
            }
            if ( pathinfo( $name, PATHINFO_EXTENSION ) === '' ) {
                $name .= '.xml';
            }
            $attachments->store_bytes( (int) $row_id, self::TYPE, 'ubl', $name, $xml, [ 'xml' ] );
            $existing[ $name ] = true;
        }

        foreach ( $files as $file ) {
            $name = self::s( $file['name'] ?? '', 255 );
            $data = $file['contents'] ?? '';
            if ( $name === '' || $data === '' || isset( $existing[ $name ] ) ) {
                continue;
            }
            $key = in_array( ( $file['key'] ?? '' ), [ 'pdf', 'att' ], true ) ? (string) $file['key'] : 'att';
            if ( $attachments->store_bytes( (int) $row_id, self::TYPE, $key, $name, $data ) !== false ) {
                $existing[ $name ] = true;
            }
        }

        return (int) $row_id;
    }

    public static function upsert_document( array $doc ) {
        global $wpdb;
        $table       = $wpdb->prefix . self::TABLE;
        $document_id = self::s( $doc['id'] ?? '', 64 );
        if ( $document_id === '' ) {
            return new \WP_Error( 'peppol_invalid_document', __( 'Document zonder id ontvangen.', 'eme-accounting' ) );
        }

        $payments = is_array( $doc['payment_details'] ?? null ) ? $doc['payment_details'] : [];
        $payment  = $payments[0] ?? [];

        $data = [
            'direction'          => self::s( $doc['direction'] ?? 'INBOUND', 16 ),
            'peppol_status'      => self::s( $doc['state'] ?? 'RECEIVED', 20 ),
            'document_type'      => self::s( $doc['document_type'] ?? '', 40 ),
            'invoice_id'         => self::s( $doc['invoice_id'] ?? '', 100 ),
            'invoice_date'       => self::date_or_null( $doc['invoice_date'] ?? null ),
            'due_date'           => self::date_or_null( $doc['due_date'] ?? null ),
            'currency'           => self::s( $doc['currency'] ?? 'EUR', 3 ),
            'purchase_order'     => self::s( $doc['purchase_order'] ?? '', 100 ),
            'vendor_name'        => self::s( $doc['vendor_name'] ?? '', 255 ),
            'vendor_tax_id'      => self::s( $doc['vendor_tax_id'] ?? '', 64 ),
            'vendor_company_id'  => self::s( $doc['vendor_company_id'] ?? '', 64 ),
            'vendor_email'       => self::s( $doc['vendor_email'] ?? '', 190 ),
            'vendor_address'     => self::s( $doc['vendor_address'] ?? '' ),
            'customer_name'      => self::s( $doc['customer_name'] ?? '', 255 ),
            'customer_tax_id'    => self::s( $doc['customer_tax_id'] ?? '', 64 ),
            'customer_company_id'=> self::s( $doc['customer_company_id'] ?? '', 64 ),
            'subtotal'           => (float) ( $doc['subtotal'] ?? 0 ),
            'total_tax'          => (float) ( $doc['total_tax'] ?? 0 ),
            'invoice_total'      => (float) ( $doc['invoice_total'] ?? 0 ),
            'amount_due'         => isset( $doc['amount_due'] ) ? (float) $doc['amount_due'] : (float) ( $doc['invoice_total'] ?? 0 ),
            'payment_iban'       => self::s( $payment['iban'] ?? '', 34 ),
            'payment_reference'  => self::s( $payment['payment_reference'] ?? '', 140 ),
            'note'               => self::s( $doc['note'] ?? '' ),
            'items_json'         => wp_json_encode( $doc['items'] ?? [] ),
            'tax_details_json'   => wp_json_encode( $doc['tax_details'] ?? [] ),
            'attachments_json'   => wp_json_encode( $doc['attachments'] ?? [] ),
            'received_at'        => self::datetime_or_null( $doc['created_at'] ?? null ),
            'fetched_at'         => gmdate( 'Y-m-d H:i:s' ),
            'last_error'         => '',
        ];

        $extracted_info = self::first_item_name( $doc );
        if ( $extracted_info !== '' ) {
            $data['extracted_info'] = $extracted_info;
        }

        $existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE document_id = %s", $document_id ) );
        if ( $existing ) {
            if ( ! empty( $doc['_preserve_status'] ) ) {
                unset( $data['peppol_status'] );
            }
            $wpdb->update( $table, $data, [ 'id' => (int) $existing ] );
            return (int) $existing;
        }

        $data['document_id']       = $document_id;
        $data['processing_status'] = 'new';
        $inserted                  = $wpdb->insert( $table, $data );
        if ( ! $inserted ) {
            // A parallel fetch (webhook cron vs poll) may have inserted it first.
            $winner = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE document_id = %s", $document_id ) );
            if ( $winner ) {
                return (int) $winner;
            }
            return new \WP_Error( 'peppol_db', __( 'Kon het Peppol-document niet opslaan.', 'eme-accounting' ) );
        }
        return (int) $wpdb->insert_id;
    }

    /* ------------------------------------------------------------------
     * Booking helpers
     * ------------------------------------------------------------------ */

    private static function get_document_row( int $id ): ?object {
        global $wpdb;
        if ( $id <= 0 ) {
            return null;
        }
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM `{$wpdb->prefix}" . self::TABLE . "` WHERE id = %d", $id )
        );
    }

    private static function booking_state( object $row ): string {
        if ( empty( $row->journal_id ) ) {
            return 'unbooked';
        }
        return ! empty( $row->journal_is_reconciled ) ? 'booked_paid' : 'booked';
    }

    private static function is_autom_paid( object $row ): bool {
        if ( str_contains( strtoupper( (string) ( $row->document_type ?? '' ) ), 'CREDIT_NOTE' ) ) {
            return false;
        }
        return (float) ( $row->invoice_total ?? 0 ) > 0
            && round( abs( (float) ( $row->amount_due ?? 0 ) ), 2 ) <= 0.0;
    }

    private static function display_status( object $row ): string {
        if ( (string) ( $row->processing_status ?? '' ) === 'deleted' ) {
            return 'deleted';
        }
        if ( ! empty( $row->journal_id ) ) {
            return ! empty( $row->journal_is_reconciled ) ? 'booked_paid' : 'booked';
        }
        if ( (string) ( $row->processing_status ?? '' ) === 'error' ) {
            return 'error';
        }
        if ( self::is_autom_paid( $row ) ) {
            return 'autom_paid';
        }
        return 'new';
    }

    private static function booking_amount( object $row ): float {
        $amount = abs( (float) ( $row->invoice_total ?? 0 ) );
        if ( $amount <= 0 ) {
            $amount = abs( (float) ( $row->amount_due ?? 0 ) );
        }
        return round( $amount, 2 );
    }

    private static function booking_direction( object $row ): string {
        return str_contains( strtoupper( (string) ( $row->document_type ?? '' ) ), 'CREDIT_NOTE' ) ? 'in' : 'out';
    }

    /**
     * Link the Peppol document that belongs to a bank import line to the
     * journal entry created from that line. Returns the document id on
     * success, 0 when nothing (safely) matched.
     */
    public static function link_document_for_line( object $line, int $journal_id ): int {
        global $wpdb;

        if ( $journal_id <= 0 ) {
            return 0;
        }
        $amount = abs( (float) ( $line->amount ?? 0 ) );
        if ( $amount <= 0 ) {
            return 0;
        }

        $table     = $wpdb->prefix . self::TABLE;
        $direction = (float) ( $line->amount ?? 0 ) >= 0 ? 'in' : 'out';
        $today     = (string) ( $line->transaction_date ?? current_time( 'Y-m-d' ) );
        $rows      = [];

        $digits = StructuredReference::digits( (string) ( $line->structured_ref ?? '' ) );
        if ( $digits !== '' ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM `{$table}`
                 WHERE journal_id IS NULL
                   AND processing_status <> 'deleted'
                   AND ( ABS(amount_due - %f) < 0.005 OR ABS(invoice_total - %f) < 0.005 )
                   AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(payment_reference, '+', ''), '/', ''), ' ', ''), '-', ''), '.', '') = %s
                 ORDER BY ABS(DATEDIFF(COALESCE(invoice_date, due_date, %s), %s))
                 LIMIT 5",
                $amount,
                $amount,
                $digits,
                $today,
                $today
            ) );
        }

        if ( ! $rows ) {
            $iban = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $line->counterparty_iban ?? '' ) ) );
            if ( $iban !== '' ) {
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT * FROM `{$table}`
                     WHERE journal_id IS NULL
                       AND processing_status <> 'deleted'
                       AND REPLACE(payment_iban, ' ', '') = %s
                       AND ( ABS(amount_due - %f) < 0.005 OR ABS(invoice_total - %f) < 0.005 )
                       AND COALESCE(invoice_date, due_date, %s) BETWEEN DATE_SUB(%s, INTERVAL 365 DAY) AND DATE_ADD(%s, INTERVAL 7 DAY)
                     ORDER BY ABS(DATEDIFF(COALESCE(invoice_date, due_date, %s), %s))
                     LIMIT 5",
                    $iban,
                    $amount,
                    $amount,
                    $today,
                    $today,
                    $today,
                    $today,
                    $today
                ) );
            }
        }

        if ( ! $rows ) {
            $rows = self::documents_matching_line_text( $line, $amount, $today );
        }

        foreach ( (array) $rows as $doc ) {
            if ( self::booking_direction( $doc ) !== $direction ) {
                continue;
            }
            $result = self::link_document_to_journal( $doc, $journal_id );
            if ( ! is_wp_error( $result ) ) {
                return (int) $doc->id;
            }
        }

        return 0;
    }

    /** @return array{0:string,1:float} vat code and vat amount */
    private static function booking_vat( object $row ): array {
        $config = \EMEVzw\Config::get();
        if ( empty( $config->vat_liable ) ) {
            return [ '', 0.0 ];
        }

        $taxes = json_decode( (string) ( $row->tax_details_json ?? '' ), true );
        $taxes = is_array( $taxes ) ? $taxes : [];
        $rates = [];
        foreach ( $taxes as $tax ) {
            if ( ! is_array( $tax ) ) {
                continue;
            }
            $rate = $tax['rate'] ?? ( $tax['tax_rate'] ?? null );
            if ( is_numeric( $rate ) ) {
                $rates[] = (string) (float) $rate;
            }
        }
        $rates = array_values( array_unique( $rates ) );

        $total_tax = round( (float) ( $row->total_tax ?? 0 ), 2 );
        $code      = '';
        if ( count( $rates ) > 1 ) {
            // One journal entry holds one code: flag several rates, vat_amount stays the total.
            $code = Vat::MIXED;
        } elseif ( count( $rates ) === 1 ) {
            $rate = (string) $rates[0];
            if ( (float) $rate === 0.0 ) {
                $code = 'exempt';
            } elseif ( in_array( $rate, Vat::rates(), true ) ) {
                $code = $rate;
            } else {
                $code = Vat::UNKNOWN;   // rate not in Vat::rates(): keep it in the VAT report
            }
        } elseif ( $total_tax > 0 ) {
            $code = Vat::UNKNOWN;       // VAT charged but no rate in the document
        }

        return [ $code, $total_tax ];
    }

    /**
     * Unlinked journal entries that plausibly match this document. A structured
     * payment reference is compared first (without a date window, like the bank
     * import); otherwise we fall back to the same amount and direction within
     * ±60 days.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function booking_candidates( object $row ): array {
        global $wpdb;

        $amount = self::booking_amount( $row );
        if ( $amount <= 0 ) {
            return [];
        }

        $direction  = self::booking_direction( $row );
        $date       = self::date_or_null( $row->invoice_date ?? null ) ?: current_time( 'Y-m-d' );
        $journal    = $wpdb->prefix . 'emeacc_journal';
        $peppol     = $wpdb->prefix . self::TABLE;
        $structured = StructuredReference::digits( (string) ( $row->payment_reference ?? '' ) );

        $select = "SELECT j.id, j.entry_date, j.description, j.amount, j.direction, j.bank_statement_ref, j.bank_statement_seq, j.is_reconciled
                   FROM `{$journal}` j
                   WHERE j.direction = %s
                     AND j.amount = %f
                     AND j.transfer_id IS NULL
                     AND j.is_closing_entry = 0
                     AND NOT EXISTS ( SELECT 1 FROM `{$peppol}` p WHERE p.journal_id = j.id )";

        $rows = [];
        if ( $structured !== '' ) {
            $ref_sql = "AND ( REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(j.bank_statement_ref, '+', ''), '/', ''), ' ', ''), '-', ''), '.', '') = %s
                             OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(j.bank_statement_seq, '+', ''), '/', ''), ' ', ''), '-', ''), '.', '') = %s )";
            $rows    = $wpdb->get_results( $wpdb->prepare(
                "{$select} {$ref_sql} ORDER BY ABS(DATEDIFF(j.entry_date, %s)), j.id DESC LIMIT 10",
                $direction,
                $amount,
                $structured,
                $structured,
                $date
            ) );
        }

        // Same amount + the invoice number somewhere in the booking text. Payments
        // normally follow the invoice date, hence the asymmetric window.
        if ( ! $rows ) {
            $needle = self::normalize_token( (string) ( $row->invoice_id ?? '' ) );
            if ( strlen( $needle ) >= 4 ) {
                $window = $wpdb->get_results( $wpdb->prepare(
                    "{$select}
                       AND j.entry_date BETWEEN DATE_SUB(%s, INTERVAL 30 DAY) AND DATE_ADD(%s, INTERVAL 180 DAY)
                     ORDER BY ABS(DATEDIFF(j.entry_date, %s)), j.id DESC
                     LIMIT 50",
                    $direction,
                    $amount,
                    $date,
                    $date,
                    $date
                ) );
                $rows = array_values( array_filter( (array) $window, static function ( $c ) use ( $needle ) {
                    foreach ( [ $c->description, $c->bank_statement_ref, $c->bank_statement_seq ] as $field ) {
                        if ( str_contains( self::normalize_token( (string) $field ), $needle ) ) {
                            return true;
                        }
                    }
                    return false;
                } ) );
                $rows = array_slice( $rows, 0, 10 );
            }
        }

        if ( ! $rows ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "{$select}
                   AND j.entry_date BETWEEN DATE_SUB(%s, INTERVAL 60 DAY) AND DATE_ADD(%s, INTERVAL 60 DAY)
                 ORDER BY ABS(DATEDIFF(j.entry_date, %s)), j.id DESC
                 LIMIT 10",
                $direction,
                $amount,
                $date,
                $date,
                $date
            ) );
        }

        $out = [];
        foreach ( (array) $rows as $candidate ) {
            $reference = (string) $candidate->bank_statement_ref;
            if ( $reference === '' ) {
                $reference = (string) $candidate->bank_statement_seq;
            }
            $out[] = [
                'id'                 => (int) $candidate->id,
                'entry_date'         => (string) $candidate->entry_date,
                'entry_date_display' => eme_localized_date( $candidate->entry_date . 'UTC', EME_TIMEZONE ),
                'description'        => (string) $candidate->description,
                'amount'             => (float) $candidate->amount,
                'direction'          => (string) $candidate->direction,
                'bank_statement_ref' => $reference,
                'is_reconciled'      => (int) $candidate->is_reconciled,
                'journal_edit_url'   => admin_url( 'admin.php?page=emeaccounting-journal&edit=' . (int) $candidate->id ),
            ];
        }
        return $out;
    }

    private static function link_document_to_journal( object $row, int $journal_id ): bool|\WP_Error {
        global $wpdb;

        if ( ! empty( $row->journal_id ) ) {
            return new \WP_Error( 'peppol_already_booked', __( 'Dit document is al geboekt.', 'eme-accounting' ) );
        }

        $entry = Journal::get( $journal_id );
        if ( ! $entry ) {
            return new \WP_Error( 'peppol_journal_missing', __( 'Boeking niet gevonden.', 'eme-accounting' ) );
        }
        if ( ! empty( $entry->transfer_id ) ) {
            return new \WP_Error( 'peppol_journal_transfer', __( 'Een transfer kan niet aan een Peppol-document gekoppeld worden.', 'eme-accounting' ) );
        }
        if ( ! empty( $entry->is_closing_entry ) ) {
            return new \WP_Error( 'peppol_journal_closing', __( 'Een afsluitboeking kan niet gekoppeld worden.', 'eme-accounting' ) );
        }
        if ( (string) $entry->direction !== self::booking_direction( $row ) ) {
            return new \WP_Error( 'peppol_journal_direction', __( 'De richting van de boeking komt niet overeen met het document.', 'eme-accounting' ) );
        }

        $expected = self::booking_amount( $row );
        if ( $expected > 0 && abs( (float) $entry->amount - $expected ) > 0.005 ) {
            return new \WP_Error( 'peppol_journal_amount', __( 'Het bedrag van de boeking komt niet overeen met het document.', 'eme-accounting' ) );
        }

        $table = $wpdb->prefix . self::TABLE;
        $other = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM `{$table}` WHERE journal_id = %d AND id <> %d LIMIT 1",
            $journal_id,
            (int) $row->id
        ) );
        if ( $other ) {
            return new \WP_Error( 'peppol_journal_in_use', __( 'Deze boeking is al aan een ander Peppol-document gekoppeld.', 'eme-accounting' ) );
        }

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE `{$table}`
             SET journal_id = %d, booked_at = %s, booked_by = %d
             WHERE id = %d AND journal_id IS NULL",
            $journal_id,
            current_time( 'mysql' ),
            (int) get_current_user_id(),
            (int) $row->id
        ) );
        if ( $updated === false || $updated !== 1 ) {
            return new \WP_Error( 'peppol_booking_conflict', __( 'Het document kon niet geboekt worden. Misschien is het intussen al door iemand anders geboekt.', 'eme-accounting' ) );
        }
        return true;
    }

    public static function on_journal_deleted( int $entry_id ): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->query( $wpdb->prepare(
            "UPDATE `{$table}`
             SET journal_id = NULL, booked_at = NULL, booked_by = NULL
             WHERE journal_id = %d",
            $entry_id
        ) );
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    /**
     * Read the first invoice line name straight from a UBL document. Used for
     * API documents whose metadata does not carry the line items.
     */
    public static function first_item_name_from_xml( string $xml ): string {
        if ( $xml === '' || ( ! str_contains( $xml, 'InvoiceLine' ) && ! str_contains( $xml, 'CreditNoteLine' ) ) ) {
            return '';
        }

        $dom  = new \DOMDocument();
        $prev = libxml_use_internal_errors( true );
        $ok   = $dom->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT );
        libxml_clear_errors();
        libxml_use_internal_errors( $prev );
        if ( ! $ok || ! $dom->documentElement ) {
            return '';
        }

        $xpath = new \DOMXPath( $dom );
        foreach ( [
            '//*[local-name()="InvoiceLine"][1]//*[local-name()="Item"]/*[local-name()="Name"]',
            '//*[local-name()="CreditNoteLine"][1]//*[local-name()="Item"]/*[local-name()="Name"]',
            '//*[local-name()="InvoiceLine"][1]//*[local-name()="Item"]/*[local-name()="Description"]',
            '//*[local-name()="CreditNoteLine"][1]//*[local-name()="Item"]/*[local-name()="Description"]',
        ] as $expression ) {
            $nodes = $xpath->query( $expression );
            if ( $nodes && $nodes->length ) {
                $value = self::s( trim( $nodes->item( 0 )->textContent ), 255 );
                if ( $value !== '' ) {
                    return $value;
                }
            }
        }
        return '';
    }

    /** First invoiceLine name, falling back to its description. */
    private static function first_item_name( array $doc ): string {
        $items = is_array( $doc['items'] ?? null ) ? $doc['items'] : [];
        $first = $items[0] ?? null;
        if ( ! is_array( $first ) ) {
            return '';
        }
        foreach ( [ 'name', 'item_name', 'description' ] as $key ) {
            $value = self::s( $first[ $key ] ?? '', 255 );
            if ( $value !== '' ) {
                return $value;
            }
        }
        return '';
    }

    /** Lowercase alphanumerics only, so "2024-0123", "2024/0123" and "20240123" compare equal. */
    public static function normalize_token( string $value ): string {
        return preg_replace( '/[^a-z0-9]/', '', strtolower( $value ) );
    }

    /**
     * Unlinked documents with the same amount whose invoice number occurs in the
     * free text of the bank line (description / bank reference, as imported per
     * bank). The line is used rather than the journal entry, because a line can
     * also be reconciled with an existing entry that carries other text.
     *
     * @return object[]
     */
    private static function documents_matching_line_text( object $line, float $amount, string $date ): array {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        $haystacks = array_filter( [
            self::normalize_token( (string) ( $line->description ?? '' ) ),
            self::normalize_token( (string) ( $line->bank_ref ?? '' ) ),
        ] );
        if ( ! $haystacks ) {
            return [];
        }

        $candidates = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM `{$table}`
             WHERE journal_id IS NULL
               AND processing_status <> 'deleted'
               AND invoice_id <> ''
               AND ( ABS(amount_due - %f) < 0.005 OR ABS(invoice_total - %f) < 0.005 )
               AND COALESCE(invoice_date, due_date, %s) BETWEEN DATE_SUB(%s, INTERVAL 365 DAY) AND DATE_ADD(%s, INTERVAL 7 DAY)
             ORDER BY ABS(DATEDIFF(COALESCE(invoice_date, due_date, %s), %s))
             LIMIT 50",
            $amount,
            $amount,
            $date,
            $date,
            $date,
            $date,
            $date
        ) );

        $out = [];
        foreach ( (array) $candidates as $doc ) {
            $needle = self::normalize_token( (string) $doc->invoice_id );
            if ( strlen( $needle ) < 4 ) {
                continue;
            }
            foreach ( $haystacks as $haystack ) {
                if ( str_contains( $haystack, $needle ) ) {
                    $out[] = $doc;
                    break;
                }
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * PDF embedded in the stored UBL XML
     * ------------------------------------------------------------------ */

    /** @return array<int,array{name:string,b64:string}> Embedded PDFs, keyed by node index. */
    private static function ubl_pdf_nodes( string $xml ): array {
        if ( $xml === '' || ! str_contains( $xml, 'EmbeddedDocumentBinaryObject' ) ) {
            return [];
        }
        $dom  = new \DOMDocument();
        $prev = libxml_use_internal_errors( true );
        $ok   = $dom->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_PARSEHUGE );
        libxml_clear_errors();
        libxml_use_internal_errors( $prev );
        if ( ! $ok ) {
            return [];
        }

        $out   = [];
        $xpath = new \DOMXPath( $dom );
        foreach ( $xpath->query( '//*[local-name()="EmbeddedDocumentBinaryObject"]' ) as $i => $node ) {
            $name = (string) $node->getAttribute( 'filename' );
            $mime = strtolower( (string) $node->getAttribute( 'mimeCode' ) );
            if ( $mime === 'application/pdf' || strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) === 'pdf' ) {
                $out[ $i ] = [ 'name' => $name, 'b64' => (string) $node->textContent ];
            }
        }
        return $out;
    }

    private static function stored_ubl_xml( int $row_id ): string {
        $atts  = self::get_attachments();
        $files = $atts->get_files( $row_id, self::TYPE, 'ubl' );
        if ( ! $files ) {
            return '';
        }
        $xml = $atts->read_file( $row_id, self::TYPE, (string) $files[0]['field_name'] );
        return is_string( $xml ) ? $xml : '';
    }

    /** Download links for PDFs embedded in the stored XML (only when no real PDF is stored). */
    private static function xml_pdf_links_html( object $row ): string {
        $row_id = (int) $row->id;
        if ( self::get_attachments()->get_files( $row_id, self::TYPE, 'pdf' ) ) {
            return '';
        }
        $html = '';
        foreach ( self::ubl_pdf_nodes( self::stored_ubl_xml( $row_id ) ) as $i => $node ) {
            $url = add_query_arg( [
                'action' => 'eme_accounting_peppol_xml_pdf',
                'id'     => $row_id,
                'n'      => $i,
                'nonce'  => wp_create_nonce( 'eme_accounting_nonce' ),
            ], admin_url( 'admin-ajax.php' ) );
            $label = $node['name'] !== '' ? $node['name'] : __( 'PDF', 'eme-accounting' );
            $html .= '<div><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> <span class="description">(' . esc_html__( 'uit XML', 'eme-accounting' ) . ')</span></div>';
        }
        return $html;
    }

    public static function ajax_download_xml_pdf(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_view_ajax( 'peppol' );

        $id    = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
        $n     = isset( $_GET['n'] ) ? (int) $_GET['n'] : 0;
        $nodes = self::ubl_pdf_nodes( self::stored_ubl_xml( $id ) );
        $pdf   = isset( $nodes[ $n ] ) ? base64_decode( preg_replace( '/\s+/', '', $nodes[ $n ]['b64'] ), true ) : false;
        if ( $pdf === false || strncmp( $pdf, '%PDF', 4 ) !== 0 ) {
            wp_die( 'PDF not found.', '', [ 'response' => 404 ] );
        }

        $name = sanitize_file_name( $nodes[ $n ]['name'] !== '' ? $nodes[ $n ]['name'] : 'document-' . $id . '.pdf' );
        if ( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) !== 'pdf' ) {
            $name .= '.pdf';
        }

        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }
        status_header( 200 );
        header( 'Content-Type: application/pdf' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Disposition: attachment; filename="' . $name . '"' );
        header( 'Content-Length: ' . (string) strlen( $pdf ) );
        header( 'Cache-Control: no-store, no-cache, must-revalidate' );
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF
        exit;
    }

    private static function files_html( int $row_id ): string {
        $atts = self::get_attachments();
        return $atts->get_links_html( $row_id, self::TYPE, 'ubl' )
            . $atts->get_links_html( $row_id, self::TYPE, 'pdf' )
            . $atts->get_links_html( $row_id, self::TYPE, 'att' );
    }

    private static function autom_paid_sql( string $alias = 'd' ): string {
        return "({$alias}.processing_status = 'new' AND {$alias}.journal_id IS NULL"
            . " AND {$alias}.invoice_total > 0 AND ABS({$alias}.amount_due) < 0.005"
            . " AND {$alias}.document_type NOT LIKE '%CREDIT_NOTE%')";
    }

    private static function build_where( array $args ): array {
        global $wpdb;
        $where   = [];
        $prepare = [];

        if ( ! empty( $args['search'] ) ) {
            $like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
            $where[]  = '(d.invoice_id LIKE %s OR d.vendor_name LIKE %s OR d.vendor_tax_id LIKE %s OR d.customer_name LIKE %s OR d.purchase_order LIKE %s OR d.note LIKE %s OR d.extracted_info LIKE %s)';
            $prepare  = array_merge( $prepare, array_fill( 0, 7, $like ) );
        }
        if ( ! empty( $args['document_type'] ) ) {
            $where[]   = 'd.document_type = %s';
            $prepare[] = $args['document_type'];
        }
        if ( ! empty( $args['status'] ) ) {
            switch ( $args['status'] ) {
                case 'deleted':
                    $where[] = "d.processing_status = 'deleted'";
                    break;
                case 'booked_paid':
                    $where[] = "d.processing_status <> 'deleted'";
                    $where[] = 'd.journal_id IS NOT NULL AND j.is_reconciled = 1';
                    break;
                case 'booked':
                    $where[] = "d.processing_status <> 'deleted'";
                    $where[] = 'd.journal_id IS NOT NULL AND ( j.is_reconciled = 0 OR j.is_reconciled IS NULL )';
                    break;
                case 'autom_paid':
                    $where[] = self::autom_paid_sql( 'd' );
                    break;
                case 'error':
                    $where[] = "d.processing_status = 'error' AND d.journal_id IS NULL";
                    break;
                case 'new':
                    $where[] = "d.processing_status = 'new' AND d.journal_id IS NULL";
                    $where[] = 'NOT ' . self::autom_paid_sql( 'd' );
                    break;
                default:
                    $where[] = "d.processing_status <> 'deleted'";
                    break;
            }
        } else {
            // Soft-deleted documents are hidden unless explicitly filtered.
            $where[] = "d.processing_status <> 'deleted'";
        }
        if ( ! empty( $args['peppol_status'] ) ) {
            $where[]   = 'd.peppol_status = %s';
            $prepare[] = $args['peppol_status'];
        }
        if ( ! empty( $args['daterange'] ) ) {
            $parts = array_map( 'trim', explode( ',', (string) $args['daterange'] ) );
            if ( count( $parts ) >= 2 && $parts[0] !== '' && $parts[1] !== '' ) {
                $where[]   = 'd.invoice_date >= %s';
                $where[]   = 'd.invoice_date <= %s';
                $prepare[] = $parts[0];
                $prepare[] = $parts[1];
            }
        }

        return [ $where ? 'WHERE ' . implode( ' AND ', $where ) : '', $prepare ];
    }

    private static function build_order( string $raw ): string {
        $allowed = [ 'id', 'invoice_date', 'received_at', 'invoice_total', 'vendor_name', 'invoice_id', 'extracted_info', 'document_type', 'peppol_status', 'processing_status', 'journal_id', 'deleted_at' ];
        $out     = [];

        foreach ( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) as $part ) {
            if ( preg_match( '/^([a-z_]+)(?:\s+(asc|desc))?$/i', $part, $m ) ) {
                $column = strtolower( $m[1] );
                if ( $column === 'booking_status' ) {
                    $column = 'journal_id';
                }
                if ( ! in_array( $column, $allowed, true ) ) {
                    continue;
                }
                $dir   = isset( $m[2] ) && strtoupper( $m[2] ) === 'DESC' ? 'DESC' : 'ASC';
                $out[] = 'd.' . $column . ' ' . $dir;
            }
        }

        return $out ? implode( ', ', $out ) : 'd.received_at DESC, d.id DESC';
    }

    public static function s( $value, int $max = 0 ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $value = (string) $value;
        if ( $max > 0 ) {
            $value = mb_substr( $value, 0, $max );
        }
        return $value;
    }

    private static function date_or_null( $value ) {
        if ( empty( $value ) ) {
            return null;
        }
        $ts = strtotime( (string) $value );
        return $ts ? gmdate( 'Y-m-d', $ts ) : null;
    }

    private static function datetime_or_null( $value ) {
        if ( empty( $value ) ) {
            return null;
        }
        $ts = strtotime( (string) $value );
        return $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
    }
}
