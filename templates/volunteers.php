<?php
// phpcs:ignoreFile WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
defined( 'ABSPATH' ) || exit;

use EMEAccounting\Volunteers;
use EMEAccounting\Capabilities;

$cfg       = \EMEVzw\Config::get();
$settings  = wp_parse_args( get_option( 'eme_accounting_settings', [] ), [] );
$year      = isset( $_GET['year'] ) ? (int) $_GET['year'] : (int) current_time( 'Y' ); //phpcs:ignore WordPress.Security.NonceVerification
$lim       = Volunteers::limits();
$km_rates  = Volunteers::km_rates();
$proposed  = Volunteers::get_rows( $year, 'proposed' );
$settings_url = admin_url( 'admin.php?page=emeaccounting-settings&tab=volunteers' );
$vzw_settings = admin_url( 'admin.php?page=emevzwhelper-config&tab=volunteers' );
$this_year = (int) current_time( 'Y' );
$types     = Volunteers::comp_types();
$modes     = Volunteers::travel_modes();
$can_manage = Capabilities::can_manage( 'volunteers' );
?>
<div class="wrap eme-acc-wrap">
<h1><?php esc_html_e( 'Vrijwilligers', 'eme-accounting' ); ?></h1>

<?php if ( $lim['day'] <= 0 || $lim['year'] <= 0 ): ?>
<div class="notice notice-warning inline"><p><?php
    printf( //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        esc_html__( 'De forfaitplafonds zijn nog niet ingesteld, dus er wordt niets gecontroleerd. Stel ze in bij %s.', 'eme-accounting' ),
        '<a href="' . esc_url( $vzw_settings ) . '">' . esc_html__( 'Instellingen VZW', 'eme-accounting' ) . '</a>'
    );
?></p></div>
<?php elseif ( (int) ( $cfg->vol_limits_year ?? 0 ) !== $year ): ?>
<div class="notice notice-warning inline"><p><?php
    printf( //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        /* translators: 1 year the ceilings were set for, 2 shown year, 3 link */
        esc_html__( 'De ingestelde plafonds/tarieven gelden voor %1$s, maar je bekijkt %2$d. Controleer de bedragen en pas ze aan in %3$s.', 'eme-accounting' ),
        ! empty( $cfg->vol_limits_year ) ? (int) $cfg->vol_limits_year : esc_html__( '(geen jaar ingesteld)', 'eme-accounting' ),
        $year,
        '<a href="' . esc_url( $vzw_settings ) . '">' . esc_html__( 'Instellingen VZW', 'eme-accounting' ) . '</a>'
    );
    if ( ! empty( $cfg->vol_limits_url ) ) {
        echo ' <a href="' . esc_url( $cfg->vol_limits_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Actuele bedragen opzoeken', 'eme-accounting' ) . '</a>';
    }
?></p></div>
<?php endif; ?>

<form method="get" style="margin:12px 0">
    <input type="hidden" name="page" value="emeaccounting-volunteers">
    <label><?php esc_html_e( 'Kalenderjaar', 'eme-accounting' ); ?>
        <select name="year" onchange="this.form.submit()">
            <?php for ( $y = $this_year + 1; $y >= $this_year - 6; $y-- ): ?>
            <option value="<?php echo (int) $y; ?>" <?php echo selected( $y, $year, false ); ?>><?php echo (int) $y; ?></option>
            <?php endfor; ?>
        </select>
    </label>
    <?php if ( $can_manage ) : ?>
    <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=eme_accounting_export_vol&year=' . $year ), 'eme_accounting_export_vol' ) ); ?>"><?php esc_html_e( 'Exporteer bevestigde lijst (CSV)', 'eme-accounting' ); ?></a>
    <?php endif; ?>
</form>

<?php if ( $proposed && $can_manage ): ?>
<h2 style="margin-top:28px"><?php esc_html_e( 'Voorstellen uit taakinschrijvingen', 'eme-accounting' ); ?></h2>
<p class="description"><?php esc_html_e( 'Een inschrijving bewijst niet dat de persoon er stond. Een voorstel telt pas mee na bevestiging. Kies het juiste type. Bij openbaar vervoer/werkelijke kosten: bedrag invullen en bewijs mee uploaden (of nadien zichtbaar in het register).', 'eme-accounting' ); ?></p>
<table class="widefat striped" style="max-width:1150px">
<thead><tr><th><?php esc_html_e( 'Datum', 'eme-accounting' ); ?></th><th><?php esc_html_e( 'Vrijwilliger', 'eme-accounting' ); ?></th><th><?php esc_html_e( 'E-mail', 'eme-accounting' ); ?></th><th><?php esc_html_e( 'Activiteit', 'eme-accounting' ); ?></th><th><?php esc_html_e( 'Soort', 'eme-accounting' ); ?></th><th><?php esc_html_e( 'Details', 'eme-accounting' ); ?></th><th><?php esc_html_e( 'Bedrag', 'eme-accounting' ); ?></th><th></th></tr></thead>
<tbody>
<?php foreach ( $proposed as $r ): ?>
<tr>
    <td><?php echo esc_html( date_i18n( 'd/m/Y', strtotime( $r->start_date ) ) ); ?></td>
    <td><?php echo esc_html( $r->person_name ); ?></td>
    <td><?php echo esc_html( $r->person_email ?? '' ); ?></td>
    <td><?php echo esc_html( $r->label ); ?></td>
    <td>
        <select class="emeacc-vol-type">
            <?php foreach ( $types as $k => $label ): ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
        </select>
    </td>
    <td>
        <span class="emeacc-vol-km-fields" style="display:none">
            <select class="emeacc-vol-travel">
                <?php foreach ( $modes as $k => $label ): ?><option value="<?php echo esc_attr( $k ); ?>" data-max="<?php echo esc_attr( $km_rates[ $k ] ?? 0 ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
            </select>
            <input type="number" step="0.01" min="0" class="emeacc-vol-km" value="" placeholder="<?php esc_attr_e( 'Km', 'eme-accounting' ); ?>" style="width:80px">
            <input type="number" step="0.0001" min="0" class="emeacc-vol-km-rate" value="" placeholder="<?php esc_attr_e( '€/km', 'eme-accounting' ); ?>" style="width:90px">
            <span class="description"><?php esc_html_e( 'bedrag = km × tarief (max = instelling)', 'eme-accounting' ); ?></span>
        </span>
    </td>
    <td><input type="number" step="0.01" min="0" class="emeacc-vol-amount" value="0.00" style="width:90px"></td>
    <td>
        <input type="file" class="emeacc-vol-proof" multiple style="max-width:180px">
        <button type="button" class="button button-small button-primary emeacc-vol-confirm" data-id="<?php echo (int) $r->id; ?>"><?php esc_html_e( 'Bevestig', 'eme-accounting' ); ?></button>
        <button type="button" class="button button-small emeacc-vol-delete" data-id="<?php echo (int) $r->id; ?>"><?php esc_html_e( 'Negeer', 'eme-accounting' ); ?></button>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>

<div id="emeacc-vol-totals-table" style="margin-top:28px"></div>
<br>

<div id="emeacc-vol-register-table"></div>
<br>

<?php if ( $can_manage ) : ?>
<div class="eme-acc-form-box">
<h2><?php esc_html_e( 'Vergoeding registreren', 'eme-accounting' ); ?></h2>
<form id="emeacc-vol-form" enctype="multipart/form-data">
<div class="eme-acc-row">
    <div class="eme-acc-field" style="flex:2">
        <label for="emeacc-vol-persons"><?php esc_html_e( 'Vrijwilligers (EME-personen)', 'eme-accounting' ); ?> *</label>
        <select name="persons[]" id="emeacc-vol-persons" multiple class="emeacc_snapselect_searchemeperson"></select>
    </div>
</div>
<div class="eme-acc-row">
    <div class="eme-acc-field" style="flex:2">
        <label for="emeacc-vol-label"><?php esc_html_e( 'Omschrijving (activiteit, taak, event, ...)', 'eme-accounting' ); ?></label>
        <input type="text" id="emeacc-vol-label" name="label" maxlength="150">
    </div>
</div>
<div class="eme-acc-row">
    <div class="eme-acc-field">
        <label for="emeacc-vol-comp-type"><?php esc_html_e( 'Soort', 'eme-accounting' ); ?></label>
        <select name="comp_type" id="emeacc-vol-comp-type">
            <?php foreach ( $types as $k => $label ): ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="eme-acc-field emeacc-vol-km-only" style="display:none">
        <label for="emeacc-vol-travel-mode"><?php esc_html_e( 'Vervoermiddel', 'eme-accounting' ); ?></label>
        <select id="emeacc-vol-travel-mode" name="travel_mode">
            <?php foreach ( $modes as $k => $label ): ?><option value="<?php echo esc_attr( $k ); ?>" data-max="<?php echo esc_attr( $km_rates[ $k ] ?? 0 ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="eme-acc-field emeacc-vol-km-only" style="display:none">
        <label for="emeacc-vol-km"><?php esc_html_e( 'Aantal km', 'eme-accounting' ); ?></label>
        <input type="number" id="emeacc-vol-km" step="0.01" min="0" name="km" value="">
    </div>
    <div class="eme-acc-field emeacc-vol-km-only" style="display:none">
        <label for="emeacc-vol-km-rate"><?php esc_html_e( 'Tarief (€/km, max = instelling)', 'eme-accounting' ); ?></label>
        <input type="number" id="emeacc-vol-km-rate" step="0.0001" min="0" name="km_rate" value="">
        <span class="description"><?php esc_html_e( 'Bedrag = km × tarief. Max = ingesteld tarief (auto/fiets).', 'eme-accounting' ); ?></span>
    </div>
</div>
<div class="eme-acc-row">
    <div class="eme-acc-field"><label for="emeacc-vol-start-date"><?php esc_html_e( 'Begindatum', 'eme-accounting' ); ?> *</label><input type="date" id="emeacc-vol-start-date" name="start_date" required value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>"></div>
    <div class="eme-acc-field"><label for="emeacc-vol-end-date"><?php esc_html_e( 'Einddatum', 'eme-accounting' ); ?></label><input type="date" id="emeacc-vol-end-date" name="end_date"></div>
    <div class="eme-acc-field emeacc-vol-amount-wrap"><label for="emeacc-vol-amount"><?php esc_html_e( 'Bedrag (€)', 'eme-accounting' ); ?></label><input type="number" id="emeacc-vol-amount" step="0.01" min="0" name="amount" value="0.00"></div>
    <div class="eme-acc-field">
        <span><?php esc_html_e( 'Bij meerdere personen', 'eme-accounting' ); ?></span>
        <label style="display:block"><input type="radio" name="mode" value="split" checked> <?php esc_html_e( 'Bedrag gelijk verdelen', 'eme-accounting' ); ?></label>
        <label style="display:block"><input type="radio" name="mode" value="each"> <?php esc_html_e( 'Bedrag voor elke persoon', 'eme-accounting' ); ?></label>
    </div>
</div>
<div class="eme-acc-row emeacc-vol-proof-only" style="display:none">
    <div class="eme-acc-field" style="flex:2">
        <label for="emeacc-vol-files"><?php esc_html_e( 'Bewijsstukken', 'eme-accounting' ); ?></label>
        <input type="file" id="emeacc-vol-files" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.doc,.docx,.xls,.xlsx,.csv,.txt">
        <span class="description"><?php esc_html_e( 'Voor openbaar vervoer en werkelijke kosten: bewaar het bewijs (ticket/factuur).', 'eme-accounting' ); ?></span>
    </div>
</div>
<p class="description"><?php esc_html_e( 'Forfait: dag-/jaarplafond. Kilometervergoeding: km × tarief (max = instelling auto/fiets), met jaarmax = 2000 × auto-tarief (samen met openbaar vervoer). Openbaar vervoer/werkelijke kosten: bedrag volgens bewijs, geen forfaitplafond.', 'eme-accounting' ); ?></p>
<p><button type="submit" class="button button-primary submit-btn"><?php esc_html_e( 'Opslaan', 'eme-accounting' ); ?></button></p>
</form>
</div>

<?php if ( ! empty( $cfg->vol_task_categories ) ): ?>
<div class="eme-acc-form-box">
<h2><?php esc_html_e( 'Taakinschrijvingen importeren', 'eme-accounting' ); ?></h2>
<p class="description"><?php esc_html_e( 'Haalt ingeschreven personen van afgelopen taken (events in de gekozen categorieën) op als voorstel. Reeds geïmporteerde of genegeerde inschrijvingen worden niet opnieuw voorgesteld.', 'eme-accounting' ); ?></p>
<label><?php esc_html_e( 'Vanaf', 'eme-accounting' ); ?> <input type="date" id="emeacc-vol-import-from" value="<?php echo esc_attr( $year . '-01-01' ); ?>"></label>
<button type="button" class="button emeacc-vol-import"><?php esc_html_e( 'Importeer', 'eme-accounting' ); ?></button>
</div>
<?php endif; ?>
<?php endif; ?>
</div>
