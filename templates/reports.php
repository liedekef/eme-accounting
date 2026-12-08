<?php
// phpcs:ignoreFile WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
defined( 'ABSPATH' ) || exit;
$year  = isset( $_GET['year'] ) ? (int) $_GET['year'] : (int) gmdate( 'Y' );
$fiscal_years = EMEAccounting\FiscalYear::get_all();
if (empty($fiscal_years)) {
    echo '<div class="notice notice-error"><p>'
        . esc_html__( 'Maak eerst een boekjaar aan.', 'eme-accounting' )
        . ' <a href="' . esc_url( admin_url( 'admin.php?page=emeaccounting-fiscal-years' ) ) . '">'
        . esc_html__( 'Ga naar Boekjaren', 'eme-accounting' )
        . '</a></p></div>';
    return;
}

?>
<div class="wrap eme-acc-wrap">
<fieldset>
<h1><?php esc_html_e( 'Financiële Rapporten', 'eme-accounting' ); ?></h1>
<div class="eme-acc-form-box">
<div class="eme-acc-row" stye="align-items:flex-end">
    <div>
        <label for="report_type"><?php esc_html_e( 'Rapporttype', 'eme-accounting' ); ?></label>
        <select id="report_type">
            <optgroup label="Officiële rapporten">
                <option value="income_expenditure"><?php esc_html_e( 'Staat van Ontvangsten en Uitgaven', 'eme-accounting' ); ?></option>
                <option value="vat_report" <?php disabled( ! (bool) ( \EMEVzw\Config::get()->vat_liable ?? false ) ); ?>><?php esc_html_e( 'BTW-aangifte overzicht', 'eme-accounting' ); ?></option>
            </optgroup>
            <optgroup label="Interne rapporten">
                <option value="patrimony"><?php esc_html_e( 'Financiële status vermogen', 'eme-accounting' ); ?></option>
                <option value="cashflow"><?php esc_html_e( 'Cashflow per maand', 'eme-accounting' ); ?></option>
                <option value="financial_diary"><?php esc_html_e( 'Financieel Dagboek', 'eme-accounting' ); ?></option>
                <option value="financial_year"><?php esc_html_e( 'Financieel Jaarverslag per rekening', 'eme-accounting' ); ?></option>
                <option value="events"><?php esc_html_e( 'Evenementen Overzicht', 'eme-accounting' ); ?></option>
            </optgroup>
        </select>
    </div>
    <div id="report_year_div">
        <label for="report_year"><?php esc_html_e( 'Boekjaar', 'eme-accounting' ); ?></label>
        <select id="report_year">
            <?php foreach ( $fiscal_years as $f ): ?>
            <option value="<?php echo (int) $f->year; ?>" <?php echo selected( $f->year, $year, false ); ?>>
            <?php echo (int) $f->year;
                  if ( $f->status === 'closed' ) esc_html_e( ' (gesloten)', 'eme-accounting' );
            ?>
            </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div id="report-date-wrap" style="display:none">
        <label for="report_date"><?php esc_html_e( 'Status op datum', 'eme-accounting' ); ?></label>
        <input type="date" id="report_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>">
    </div>
    <div id="report-cashflow-options" style="display:none">
        <label>
            <input type="checkbox" id="cashflow_exclude_transfers" value="1">
            <?php esc_html_e( 'Transfers uitsluiten', 'eme-accounting' ); ?>
        </label>
    </div>
    <div>
        <button id="btn-load-report" class="button button-primary"><?php esc_html_e( 'Rapport laden', 'eme-accounting' ); ?></button>
        <button id="btn-report-export-csv" class="button"><?php esc_html_e( 'Exporteren CSV', 'eme-accounting' ); ?></button>
        <button id="btn-report-export-pdf" class="button"><?php esc_html_e( 'PDF', 'eme-accounting' ); ?></button>
    </div>
</div>
</div>
<div id="report-output" style="margin-top:20px"></div>

</fieldset>
</div>
