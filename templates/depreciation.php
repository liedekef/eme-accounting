<?php
// phpcs:ignoreFile WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
defined( 'ABSPATH' ) || exit;
$formatter = new NumberFormatter('nl_BE',  NumberFormatter::CURRENCY);
$config =  \EMEVzw\Config::get();
$currency  = $config->currency;

$assets   = EMEAccounting\Depreciation::get_all();
$accounts = EMEAccounting\Accounts::get_dropdown();
?>
<div class="wrap eme-acc-wrap">
<fieldset <?php echo $form_disabled; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
<h1><?php esc_html_e( 'Activa en Afschrijvingen', 'eme-accounting' ); ?></h1>

<div class="eme-acc-form-box">
<h2 id="eme-acc-asset-form-title"><?php esc_html_e( 'Activum toevoegen', 'eme-accounting' ); ?></h2>
<form id="eme-acc-asset-form">
<input type="hidden" name="id" value="0">
<div class="eme-acc-row">
    <div class="eme-acc-field" style="flex:2">
        <label for="name"><?php esc_html_e( 'Naam', 'eme-accounting' ); ?> *</label>
        <input type="text" id="name" name="name" required maxlength="150">
    </div>
    <div class="eme-acc-field">
        <label for="purchase_date"><?php esc_html_e( 'Aankoopdatum', 'eme-accounting' ); ?> *</label>
        <input type="date" id="purchase_date" name="purchase_date" required value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>">
    </div>
    <div class="eme-acc-field">
        <label for="purchase_price"><?php esc_html_e( 'Aankoopprijs (€)', 'eme-accounting' ); ?> *</label>
        <input type="text" id="purchase_price" name="purchase_price" required
               inputmode="decimal"
               oninput="this.value=this.value.replace(/[^0-9,.]/g,'');"
               placeholder="0,00">
    </div>
</div>
<div class="eme-acc-row">
    <div class="eme-acc-field">
        <label for="asset_type"><?php esc_html_e( 'Type afschrijving', 'eme-accounting' ); ?></label>
        <select name="asset_type" id="asset_type">
            <option value="machines"><?php esc_html_e( 'Machines', 'eme-accounting' ); ?></option>
            <option value="onroerende_goederen"><?php esc_html_e( 'Onroerende goederen', 'eme-accounting' ); ?></option>
            <option value="roerende_goederen"><?php esc_html_e( 'Roerende goederen & rollend materieel', 'eme-accounting' ); ?></option>
        </select>
    </div>
    <div class="eme-acc-field">
        <label for="residual_value"><?php esc_html_e( 'Restwaarde na volledige afschrijving (€)', 'eme-accounting' ); ?></label>
        <input type="text" name="residual_value" id="residual_value"
               inputmode="decimal"
               oninput="this.value=this.value.replace(/[^0-9,.]/g,'');"
               placeholder="0,00" value="0,00">
    </div>
    <div class="eme-acc-field">
        <label for="current_book_value"><?php esc_html_e( 'Huidge waarde (€)', 'eme-accounting' ); ?></label>
        <input type="text" disabled id="current_book_value" value="0,00">
    </div>
    <div class="eme-acc-field">
        <label for="useful_life_years"><?php esc_html_e( 'Gebruiksduur (jaar)', 'eme-accounting' ); ?></label>
        <input type="number" name="useful_life_years" id="useful_life_years" min="1" max="50" value="5">
    </div>
    <div class="eme-acc-field">
        <label for="method"><?php esc_html_e( 'Methode', 'eme-accounting' ); ?></label>
        <select name="method" id="method">
            <option value="linear"><?php esc_html_e( 'Lineair', 'eme-accounting' ); ?></option>
            <option value="declining"><?php esc_html_e( 'Degressief', 'eme-accounting' ); ?></option>
        </select>
    </div>
</div>
<div class="eme-acc-row">
    <div class="eme-acc-field">
        <label for="account_id"><?php esc_html_e( 'Activumrekening', 'eme-accounting' ); ?></label>
        <select id="account_id" name="account_id">
            <option value=""><?php esc_html_e( '—', 'eme-accounting' ); ?></option>
            <?php foreach ( $accounts as $id => $name ): ?>
            <option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="eme-acc-field">
        <label for="depreciation_account_id"><?php esc_html_e( 'Afschrijvingsrekening', 'eme-accounting' ); ?></label>
        <select id="depreciation_account_id" name="depreciation_account_id">
            <option value=""><?php esc_html_e( '—', 'eme-accounting' ); ?></option>
            <?php foreach ( $accounts as $id => $name ): ?>
            <option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="eme-acc-field">
        <label for="description"><?php esc_html_e( 'Omschrijving', 'eme-accounting' ); ?></label>
        <textarea id="description" name="description" style="min-height:38px"></textarea>
    </div>
</div>
<p id="depreciation-preview" style="font-weight:600;color:#0073aa"></p>
<p><button type="submit" class="button button-primary submit-btn"><?php esc_html_e( 'Activum opslaan', 'eme-accounting' ); ?></button></p>
</form>
</div>

<?php if ( $assets ): ?>
<table class="eme-acc-table">
<thead><tr>
    <th><?php esc_html_e( 'Naam', 'eme-accounting' ); ?></th>
    <th><?php esc_html_e( 'Type', 'eme-accounting' ); ?></th>
    <th><?php esc_html_e( 'Aankoopdatum', 'eme-accounting' ); ?></th>
    <th class="amount"><?php esc_html_e( 'Aankoopprijs', 'eme-accounting' ); ?></th>
    <th><?php esc_html_e( 'Boekwaarde', 'eme-accounting' ); ?></th>
    <th><?php esc_html_e( 'Methode', 'eme-accounting' ); ?></th>
    <th><?php esc_html_e( 'Duur', 'eme-accounting' ); ?></th>
    <th class="amount"><?php esc_html_e( 'Jaarl. afschr.', 'eme-accounting' ); ?></th>
    <th><?php esc_html_e( 'Laatste afschrijving', 'eme-accounting' ); ?></th>
</tr></thead>
<tbody>
<?php foreach ( $assets as $asset ):
    $annual = EMEAccounting\Depreciation::calculate_annual_amount( $asset );
    $pct    = $asset->purchase_price > 0
        ? round( ( 1 - $asset->current_book_value / $asset->purchase_price ) * 100, 1 )
        : 0;
?>
<tr data-asset-row="<?php echo (int) $asset->id; ?>">
    <td>
        <strong><?php echo esc_html( $asset->name ); ?></strong>
        <?php if ( $asset->description ): ?>
        <br><span style="font-size:11px;color:#646970"><?php echo esc_html( mb_substr( $asset->description, 0, 60 ) ); ?></span>
        <?php endif; ?>
        <div class="row-actions">
            <a href="#" class="eme-acc-edit-asset" data-id="<?php echo (int) $asset->id; ?>" data-name="<?php echo esc_attr( $asset->name ); ?>" data-purchase-date="<?php echo esc_attr( $asset->purchase_date ); ?>" data-purchase-price="<?php echo (float) $asset->purchase_price; ?>" data-residual-value="<?php echo (float) $asset->residual_value; ?>" data-current-book-value="<?php echo (float) $asset->current_book_value; ?>" data-useful-life-years="<?php echo (int) $asset->useful_life_years; ?>" data-method="<?php echo esc_attr( $asset->method ); ?>" data-asset-type="<?php echo esc_attr( $asset->asset_type ); ?>" data-account-id="<?php echo (int) $asset->account_id; ?>" data-depreciation-account-id="<?php echo (int) $asset->depreciation_account_id; ?>" data-description="<?php echo esc_attr( $asset->description ); ?>"><?php esc_html_e( 'Bewerken', 'eme-accounting' ); ?></a> |
            <a href="#" class="eme-acc-delete-asset" data-id="<?php echo (int) $asset->id; ?>"><?php esc_html_e( 'Verwijderen', 'eme-accounting' ); ?></a>
        </div>
    </td>
    <td><span class="eme-acc-tag"><?php echo isset( $asset->asset_type ) ? esc_html__( ucfirst( str_replace( '_', ' ', $asset->asset_type ) ), 'eme-accounting' ) : '—'; ?></span></td>
    <td><?php echo esc_html( date_i18n( 'd/m/Y', strtotime( $asset->purchase_date ) ) ); ?></td>
    <td class="amount"><?php echo esc_html( $formatter->formatCurrency( $asset->purchase_price, $currency ) ); ?></td>
    <td>
        <?php echo esc_html( $formatter->formatCurrency( (float) $asset->current_book_value, $currency ) ); ?>
        <div class="budget-bar-wrap" title="<?php echo esc_attr( $pct ); ?>% afgeschreven">
            <div class="budget-bar-fill <?php echo esc_attr( $pct >= 100 ? 'over' : '' ); ?>" style="width:<?php echo esc_attr( min(100,$pct) ); ?>%"></div>
        </div>
    </td>
    <td><span class="eme-acc-tag"><?php echo $asset->method === 'linear' ? esc_html__( 'Lineair', 'eme-accounting' ) : esc_html__( 'Degressief', 'eme-accounting' ); ?></span></td>
    <td><?php echo (int) $asset->useful_life_years; ?> <?php esc_html_e( 'jaar', 'eme-accounting' ); ?></td>
    <td class="amount out"><?php echo esc_html( $formatter->formatCurrency( $annual, $currency ) ); ?></td>
    <td style="font-size:11px;color:#646970">
        <?php echo $asset->last_depreciation
            ? esc_html( date_i18n( 'd/m/Y', strtotime( $asset->last_depreciation ) ) )
            : '—'; ?>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php else: ?>
<p><?php esc_html_e( 'Nog geen activa geregistreerd.', 'eme-accounting' ); ?></p>
<?php endif; ?>
</fieldset>
</div>
