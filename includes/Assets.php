<?php
namespace EMEAccounting;

defined( 'ABSPATH' ) || exit;

class Assets {
    public static function init(): void {
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
    }

    public static function enqueue( string $hook ): void {
        global $plugin_page;
        if (empty($plugin_page)) {
            return;
        }
        if ( strpos( $plugin_page, 'emeaccounting' ) === false && strpos( $plugin_page, 'eme_accounting' ) === false ) {
            return;
        }

        $config =  \EMEVzw\Config::get();

        wp_enqueue_script( 'emeaccounting-select', EME_PLUGIN_URL . 'js/snapselect/snapselect.min.js', [], EME_VERSION, true );
        wp_enqueue_style( 'emeaccounting-select-css', EME_PLUGIN_URL . 'js/snapselect/snapselect.min.css', [], EME_VERSION );
        wp_enqueue_script( 'emeaccounting-sortable', EME_PLUGIN_URL . 'js/sortable/sortable.min.js', [ ], EME_VERSION, true );
        wp_enqueue_style( 'emeaccounting-fdatepicker', EME_PLUGIN_URL . 'js/fdatepicker/css/fdatepicker.min.css', [], EME_VERSION );
        wp_enqueue_script( 'emeaccounting-fdatepicker', EME_PLUGIN_URL . 'js/fdatepicker/js/fdatepicker.min.js', [ ], EME_VERSION, true );

        wp_enqueue_style( 'emeaccounting-ftable-css', EME_PLUGIN_URL . 'js/ftable/themes/lightcolor/gray/ftable.min.css', [], EME_VERSION );
        wp_enqueue_style( 'emeaccounting-ftables-css', EME_PLUGIN_URL . 'css/ftables.css', [], EME_VERSION );
        wp_enqueue_script( 'emeaccounting-ftable', EME_PLUGIN_URL . 'js/ftable/ftable.min.js', [ ], EME_VERSION, true );
        $locale_code     = determine_locale();
        $locale_code     = str_replace( '_', '-', $locale_code );
        // for english, no translation code is needed)
        if ( $locale_code != 'en-US' ) {
            $locale_code     = substr( $locale_code, 0, 2 );
            $locale_file     = EME_PLUGIN_DIR . "js/ftable/localization/ftable.$locale_code.js";
            if ( file_exists( $locale_file ) ) {
                $locale_file_url = EME_PLUGIN_URL . "js/ftable/localization/ftable.$locale_code.js";
                wp_enqueue_script( 'emeaccounting-ftable-locale', $locale_file_url, '', EME_VERSION, true );
            }
            $locale_file     = EME_PLUGIN_DIR . "js/fdatepicker/js/i18n/fdatepicker.$locale_code.js";
            if ( file_exists( $locale_file ) ) {
                $locale_file_url    = EME_PLUGIN_URL . "js/fdatepicker/js/i18n/fdatepicker.$locale_code.js";
                wp_enqueue_script( 'emeaccounting-fdatepick-locale', $locale_file_url, '', EME_VERSION, true );
            }
        }

        wp_enqueue_style( 'emeaccounting', EME_ACCOUNTING_URL . 'assets/css/admin.css', [], EME_ACCOUNTING_VERSION );
        wp_enqueue_script( 'emeaccounting', EME_ACCOUNTING_URL . 'assets/js/admin.js', [ 'emeaccounting-sortable' ], EME_ACCOUNTING_VERSION, true );
        wp_localize_script( 'emeaccounting', 'emeAccounting', [
            'nonce'   => wp_create_nonce( 'eme_accounting_nonce' ),
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'i18n'    => [
                'confirm_delete' => __( 'Zeker verwijderen?', 'eme-accounting' ),
                'confirm_delete_patrimony' => __( 'Staat van Vermogen verwijderen?', 'eme-accounting' ),
                'confirm_delete_budget'    => __( 'Begroting van dit boekjaar verwijderen?', 'eme-accounting' ),
                'save'           => __( 'Opslaan', 'eme-accounting' ),
                'update'         => __( 'Bijwerken', 'eme-accounting' ),
                'saving'         => __( 'Opslaan…', 'eme-accounting' ),
                'loaded'         => __( 'Opgeladen', 'eme-accounting' ),
                'saved'          => __( 'Opgeslagen', 'eme-accounting' ),
                'date'           => __( 'Datum', 'eme-accounting' ),
                'description'    => __( 'Omschrijving', 'eme-accounting' ),
                'category'       => __( 'Categorie', 'eme-accounting' ),
                'filename'       => __( 'Bestandsnaam', 'eme-accounting' ),
                'files'          => __( 'Bijlagen', 'eme-accounting' ),
                'bankref'        => __( 'Bankref.', 'eme-accounting' ),
                'account'        => __( 'Rekening', 'eme-accounting' ),
                'amount'         => __( 'Bedrag', 'eme-accounting' ),
                'currency'       => $config->currency,
                'reconciled'     => __( 'Vereffend', 'eme-accounting' ),
                'fyClosed'       => __( 'GESLOTEN', 'eme-accounting' ),
                'pending'        => __( 'Openstaand', 'eme-accounting' ),
                'noFyFound'      => __( 'Geen boekjaar gevonden', 'eme-accounting' ),
                'processing'     => __( 'Bezig…', 'eme-accounting' ),
                'error'          => __( 'Er is een fout opgetreden.', 'eme-accounting' ),
                // translators: %s is the fiscal year.
                'confirmClose'   => __( 'Boekjaar %s afsluiten? Dit kan niet ongedaan gemaakt worden.', 'eme-accounting' ),
                // translators: %s is the fiscal year.
                'confirmReopen'  => __( 'Boekjaar %s heropenen? De afsluitboekingen worden verwijderd.', 'eme-accounting' ),
                // translators: %s is the fiscal year.
                'confirmDelete'   => __( 'Boekjaar %s verwijderen?', 'eme-accounting' ),
                'translate_fdateformat'        => get_option( 'date_format' ),
                'translate_fdatetimeformat'    => get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
                'vat_liable'                   => (bool) ( $config->vat_liable ?? false ),
                'counterparty_name'            => __( 'Tegenpartij', 'eme-accounting' ),
                'vat_code'                     => __( 'BTW-code', 'eme-accounting' ),
                'vat_amount'                   => __( 'BTW-bedrag', 'eme-accounting' ),
                'col_required'     => __( 'Vereist', 'eme-accounting' ),
                'col_optional'     => __( 'Optioneel', 'eme-accounting' ),
                'status'           => __( 'Status', 'eme-accounting' ),
                'action'           => __( 'Actie', 'eme-accounting' ),
                'actions'          => __( 'Acties', 'eme-accounting' ),
                'select_event'     => __( 'Selecteer event', 'eme-accounting' ),
                'total_lines'      => __( 'Totaal', 'eme-accounting' ),
                'cnt_matched'      => __( 'Gematcht', 'eme-accounting' ),
                'cnt_manual'       => __( 'Manueel', 'eme-accounting' ),
                'cnt_pending'      => __( 'Open', 'eme-accounting' ),
                'cnt_ignored'      => __( 'Genegeerd', 'eme-accounting' ),
            ],
        ] );
        if ( $plugin_page === 'emeaccounting-reports' ) {
            wp_enqueue_script( 'emeaccounting-chartjs', EME_ACCOUNTING_URL . 'assets/js/chart.umd.min.js', [], '4.5.1', true );
        }
        if ( $plugin_page === 'emeaccounting-journal' ) {
            wp_enqueue_script( 'emeaccounting-journal', EME_ACCOUNTING_URL . 'assets/js/journal.js', [ 'emeaccounting' ], EME_ACCOUNTING_VERSION, true );
        }
        if ( $plugin_page === 'emeaccounting-volunteers' ) {
            wp_enqueue_script( 'emeaccounting-volunteers', EME_ACCOUNTING_URL . 'assets/js/volunteers.js', [ 'emeaccounting', 'emeaccounting-ftable' ], EME_ACCOUNTING_VERSION, true );
            wp_localize_script( 'emeaccounting-volunteers', 'emeAccountingVolunteers', [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'eme_accounting_nonce' ),
                'i18n'    => [
                    'save' => __( 'Opslaan', 'eme-accounting' ),
                    'saving' => __( 'Opslaan…', 'eme-accounting' ),
                    'saved' => __( 'Opgeslagen', 'eme-accounting' ),
                    'error' => __( 'Er is een fout opgetreden.', 'eme-accounting' ),
                    'vol_register' => __( 'Register', 'eme-accounting' ),
                    'vol_totals' => __( 'Overzicht per persoon', 'eme-accounting' ),
                    'vol_date' => __( 'Datum', 'eme-accounting' ),
                    'vol_person' => __( 'Vrijwilliger', 'eme-accounting' ),
                    'vol_email' => __( 'E-mail', 'eme-accounting' ),
                    'vol_type' => __( 'Soort', 'eme-accounting' ),
                    'vol_label' => __( 'Omschrijving', 'eme-accounting' ),
                    'vol_details' => __( 'Details', 'eme-accounting' ),
                    'vol_amount' => __( 'Bedrag', 'eme-accounting' ),
                    'vol_status' => __( 'Status', 'eme-accounting' ),
                    'vol_status_confirmed' => __( 'Bevestigd', 'eme-accounting' ),
                    'vol_status_proposed' => __( 'Voorstel', 'eme-accounting' ),
                    'vol_status_ignored' => __( 'Genegeerd', 'eme-accounting' ),
                    'vol_proof' => __( 'Bewijs', 'eme-accounting' ),
                    'vol_actions' => __( 'Acties', 'eme-accounting' ),
                    'vol_confirm' => __( 'Bevestig', 'eme-accounting' ),
                    'vol_ignore' => __( 'Negeer', 'eme-accounting' ),
                    'vol_delete' => __( 'Verwijder', 'eme-accounting' ),
                    'vol_entries' => __( 'Aantal', 'eme-accounting' ),
                    'vol_total' => __( 'Totaal forfait', 'eme-accounting' ),
                    'vol_year_limit' => __( 'Jaarplafond', 'eme-accounting' ),
                    'vol_notes' => __( 'Opmerkingen', 'eme-accounting' ),
                    'vol_over_limit' => __( 'Plafond overschreden. Toch opslaan?', 'eme-accounting' ),
                    'vol_save_anyway' => __( 'Toch opslaan', 'eme-accounting' ),
                    'cancel' => __( 'Annuleren', 'eme-accounting' ),
                    'confirm_delete' => __( 'Zeker verwijderen?', 'eme-accounting' ),
                ],
            ] );
        }
        if ( $plugin_page === 'emeaccounting-import' ) {
            $coa_accounts = ChartOfAccounts::get_dropdown();
            // Build COA option arrays for ftable (direction-filtered, category headers excluded)
            $coa_in_select = [];
            $coa_out_select = [];
            $coa_in_select[] = "<optgroup label='".esc_html__( 'Ontvangsten', 'eme-accounting' )."'>";
            $coa_out_select[] = "<optgroup label='".esc_html__( 'Uitgaven', 'eme-accounting' )."'>";
            foreach ( $coa_accounts as $id => $acc ) {
                //if ( ! $acc || empty( $acc->parent_id ) ) continue;
                $disabled = '';
                if (empty( $acc->parent_id )) $disabled='disabled';
                if ( $acc->direction === 'in' )  {
                    $coa_in_select[] = "<option value='$id' $disabled>". esc_html( $acc->code . ' - ' . $acc->name )."</option>";
                }
                if ( $acc->direction === 'out' )  {
                    $coa_out_select[] = "<option value='$id' $disabled>". esc_html( $acc->code . ' - ' . $acc->name )."</option>";
                }
            }
            $coa_in_select[] = "</optgroup>";
            $coa_out_select[] = "</optgroup>";
            // Account options for creating transfers (other leg): active accounts only.
            $account_options = [];
            foreach ( Accounts::get_all() as $acc ) {
                if ( ! $acc->is_active ) continue;
                $label = $acc->name . ( $acc->iban ? ' (' . $acc->iban . ')' : '' );
                $account_options[] = "<option value='".(int)$acc->id."'>". esc_html( $label )."</option>";
            }
            wp_enqueue_script( 'emeaccounting-import', EME_ACCOUNTING_URL . 'assets/js/import.js', [ 'emeaccounting' ], EME_ACCOUNTING_VERSION, true );
            wp_localize_script( 'emeaccounting-import', 'emeAccountingImport', [
                'coaSelectIn'  => $coa_in_select,
                'coaSelectOut' => $coa_out_select,
                'accountOptions' => $account_options,
                'columnSchema' => \EMEAccounting\Import::get_column_schema(),
            ] );
        }

        if ( $plugin_page === 'emeaccounting-peppol'
            || ( $plugin_page === 'emeaccounting-settings' && sanitize_key( $_GET['tab'] ?? '' ) === 'peppol' ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch only
            $coa_in_select  = [ "<optgroup label='".esc_html__( 'Ontvangsten', 'eme-accounting' )."'>" ];
            $coa_out_select = [ "<optgroup label='".esc_html__( 'Uitgaven', 'eme-accounting' )."'>" ];
            foreach ( ChartOfAccounts::get_all() as $coa ) {
                if ( empty( $coa->is_active ) ) {
                    continue;
                }
                $disabled = empty( $coa->parent_id ) ? 'disabled' : '';
                if ( ( $coa->direction ?? '' ) === 'in' ) {
                    $coa_in_select[] = "<option value='".(int) $coa->id."' $disabled>". esc_html( $coa->code . ' - ' . $coa->name )."</option>";
                }
                if ( ( $coa->direction ?? '' ) === 'out' ) {
                    $coa_out_select[] = "<option value='".(int) $coa->id."' $disabled>". esc_html( $coa->code . ' - ' . $coa->name )."</option>";
                }
            }
            $coa_in_select[]  = '</optgroup>';
            $coa_out_select[] = '</optgroup>';
            wp_enqueue_script( 'emeaccounting-peppol', EME_ACCOUNTING_URL . 'assets/js/peppol.js', [ 'emeaccounting' ], EME_ACCOUNTING_VERSION, true );
            wp_localize_script( 'emeaccounting-peppol', 'emeAccountingPeppol', [
                'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
                'nonce'        => wp_create_nonce( 'eme_accounting_nonce' ),
                'canManage'    => Capabilities::can_manage( 'peppol' ) ? 1 : 0,
                'journalUrl'   => admin_url( 'admin.php?page=emeaccounting-journal' ),
                'coaSelectIn'  => $coa_in_select,
                'coaSelectOut' => $coa_out_select,
            ] );
        }

        if ( $plugin_page === 'emeaccounting-fiscal-years' ) {
            $current_year = (int) gmdate( 'Y' );
            $dates = FiscalYear::calculate_dates($current_year);
            wp_enqueue_script( 'emeaccounting-fiscalyears', EME_ACCOUNTING_URL . 'assets/js/fiscalyears.js', [ 'emeaccounting' ], EME_ACCOUNTING_VERSION, true );
            /*wp_localize_script( 'emeaccounting-fiscalyears', 'emeAccountingFy', [
                'currentYear'       => $current_year,
                'defaultStartDate'  => $dates['start_date'],
                'defaultEndDate'    => $dates['end_date']
            ] );*/
        }
    }
}
