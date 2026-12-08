/* global emeAccountingVolunteers, FTable, SnapSelectClass */
(function () {
    'use strict';

    const cfg = window.emeAccountingVolunteers || {};
    const nonce = cfg.nonce || '';
    const ajaxUrl = cfg.ajaxUrl || '';
    const i18n = cfg.i18n || {};

    function esc(s) {
        if (s == null) return '';
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function toFormData(obj, fd = new FormData(), prefix = '') {
        for (const key in obj) {
            if (!Object.prototype.hasOwnProperty.call(obj, key)) continue;
            const val = obj[key];
            const formKey = prefix ? `${prefix}[${key}]` : key;
            if (val !== null && typeof val === 'object' && !(val instanceof File)) {
                toFormData(val, fd, formKey);
            } else {
                fd.append(formKey, val ?? '');
            }
        }
        return fd;
    }

    function ajax(action, data, onSuccess, onError) {
        fetch(ajaxUrl, { method: 'POST', body: toFormData({ action, nonce, ...data }) })
            .then(r => r.json())
            .then(r => r.success ? onSuccess && onSuccess(r.data) : (onError || alert)(r.data || i18n.error || 'Error'))
            .catch(() => (onError || alert)(i18n.error || 'Error'));
    }

    function ajaxForm(formData, onSuccess, onError) {
        fetch(ajaxUrl, { method: 'POST', body: formData })
            .then(r => r.json())
            .then(r => r.success ? onSuccess && onSuccess(r.data) : (onError || alert)(r.data || i18n.error || 'Error'))
            .catch(() => (onError || alert)(i18n.error || 'Error'));
    }

    function confirmDialog(message) {
        return Promise.resolve(window.confirm(message));
    }

    function currentVolYear() {
        const u = new URL(window.location.href);
        return u.searchParams.get('year') || String(new Date().getFullYear());
    }

    function initPersonPicker() {
        const elements = Array.from(document.querySelectorAll('select.emeacc_snapselect_searchemeperson'));
        if (!elements.length || typeof SnapSelectClass === 'undefined') return;
        elements.forEach(el => {
            if (el.snapselectInstance) return;
            if (!el.id) el.id = 'emeacc-vol-person-' + Math.random().toString(36).slice(2, 11);
            el.snapselectInstance = new SnapSelectClass(el, {
                placeholder: i18n.vol_person || 'Vrijwilliger',
                defaultText: 'Select',
                closeOnSelect: false,
                showClearButton: true,
                ajax: {
                    url: ajaxUrl,
                    pagesize: 30,
                    data: function () {
                        return { action: 'eme_accounting_snapselect_searchemeperson', nonce: nonce };
                    },
                    processResults: function (data) {
                        const records = Array.isArray(data) ? data : (data.Records || []);
                        return { results: records, hasMore: !!data.hasMore };
                    }
                }
            });
        });
    }

    const volTableContainer = document.getElementById('emeacc-vol-register-table');
    const volTotalsContainer = document.getElementById('emeacc-vol-totals-table');
    let volTable;
    let volTotalsTable;

    function reloadVolTables() {
        if (volTable) volTable.reload();
        if (volTotalsTable) volTotalsTable.reload();
    }

    function handleVolDelete(btn) {
        const msg = btn.dataset.confirm ? (i18n.confirm_delete || 'Zeker verwijderen?') : (i18n.vol_ignore || 'Negeer?');
        confirmDialog(msg).then(ok => {
            if (!ok) return;
            ajax('eme_accounting_delete_vol', { id: btn.dataset.id }, () => {
                if (volTable) reloadVolTables(); else location.reload();
            });
        });
    }

    function handleVolConfirm(btn) {
        const row = btn.closest('tr');
        const amount = row.querySelector('.emeacc-vol-amount')?.value || '0';
        const compType = row.querySelector('.emeacc-vol-type')?.value || 'forfait';
        const travelMode = row.querySelector('.emeacc-vol-travel')?.value || '';
        const km = row.querySelector('.emeacc-vol-km')?.value || '';
        const kmRate = row.querySelector('.emeacc-vol-km-rate')?.value || '';
        const send = (force) => {
            const fd = new FormData();
            toFormData({ action: 'eme_accounting_confirm_vol', nonce, id: btn.dataset.id, amount, comp_type: compType, travel_mode: travelMode, km, km_rate: kmRate, ...(force ? { force: 1 } : {}) }, fd);
            const proof = row.querySelector('.emeacc-vol-proof');
            if (proof) Array.from(proof.files || []).forEach(f => fd.append('files[]', f));
            ajaxForm(fd, () => location.reload(), (err) => {
                if (!force && err && typeof err === 'object' && Array.isArray(err.confirm)) {
                    confirmDialog(err.confirm.join('\n') + '\n\n' + (i18n.vol_over_limit || '')).then(ok => { if (ok) send(true); });
                } else {
                    alert(typeof err === 'string' ? err : (i18n.error || 'Error'));
                }
            });
        };
        send(false);
    }

    function handleVolConfirmRow(btn) {
        const rec = btn.closest('tr')?.__emeaccVolRecord;
        if (!rec) return;
        const send = (force) => {
            const fd = new FormData();
            toFormData({ action: 'eme_accounting_confirm_vol', nonce, id: rec.id, amount: rec.amount ?? 0, comp_type: rec.comp_type || 'forfait', travel_mode: rec.travel_mode || '', km: rec.km ?? '', km_rate: rec.km_rate ?? '', ...(force ? { force: 1 } : {}) }, fd);
            ajaxForm(fd, () => reloadVolTables(), (err) => {
                if (!force && err && typeof err === 'object' && Array.isArray(err.confirm)) {
                    confirmDialog(err.confirm.join('\n') + '\n\n' + (i18n.vol_over_limit || '')).then(ok => { if (ok) send(true); });
                } else {
                    alert(typeof err === 'string' ? err : (i18n.error || 'Error'));
                }
            });
        };
        send(false);
    }

    function handleVolImport(btn) {
        const from = document.getElementById('emeacc-vol-import-from')?.value || '';
        btn.disabled = true;
        ajax('eme_accounting_import_vol_tasks', { from }, (r) => {
            alert(((r && r.count) || 0) + ' geïmporteerd.');
            location.reload();
        }, (err) => {
            btn.disabled = false;
            alert(typeof err === 'string' ? err : (i18n.error || 'Error'));
        });
    }

    function handleVolDeleteUpload(btn, e) {
        e.preventDefault();
        const data = btn.dataset;
        confirmDialog(i18n.confirm_delete || 'Zeker verwijderen?').then(ok => {
            if (!ok) return;
            ajax('eme_accounting_del_vol_attachment', {
                id: data.id, type: data.type, key: data.key, random_id: data.random_id, name: data.name
            }, () => {
                btn.closest('.eme-acc-attachment, .vzw-attachment')?.remove();
            });
        });
    }

    document.addEventListener('click', function (e) {
        const map = {
            'emeacc-vol-confirm': handleVolConfirm,
            'emeacc-vol-confirm-row': handleVolConfirmRow,
            'emeacc-vol-delete': handleVolDelete,
            'emeacc-vol-import': handleVolImport,
            'del_upload-button': handleVolDeleteUpload,
        };
        for (const [cls, handler] of Object.entries(map)) {
            const btn = e.target.closest('.' + cls);
            if (btn) { handler(btn, e); return; }
        }
    });

    if (volTableContainer && typeof FTable !== 'undefined') {
        volTable = new FTable('#emeacc-vol-register-table', {
            title: (i18n.vol_register || 'Register') + ' ' + currentVolYear(),
            paging: true,
            sorting: true,
            sortingResetButton: true,
            multiSorting: true,
            defaultSorting: 'start_date DESC, person_name ASC, id DESC',
            selecting: false,
            columnSelectButton: true,
            toolbarsearch: true,
            toolbarreset: true,
            actions: {
                listAction: ajaxUrl + '?action=eme_accounting_list_vol&nonce=' + nonce,
            },
            listQueryParams: function () { return { year: currentVolYear() }; },
            fields: {
                id: { key: true, list: false },
                start_date: {
                    title: i18n.vol_date || 'Datum',
                    sorting: true,
                    searchable: false,
                    display: function (data) {
                        const r = data.record;
                        let v = r.start_date ? esc(r.start_date) : '';
                        if (r.end_date && r.end_date !== r.start_date) v += ' – ' + esc(r.end_date);
                        return v;
                    }
                },
                person_name: { title: i18n.vol_person || 'Vrijwilliger', sorting: true, type: 'text', searchPlaceholder: i18n.vol_person || 'Vrijwilliger' },
                person_email: { title: i18n.vol_email || 'E-mail', sorting: true, type: 'text', columnSelectable: true, searchPlaceholder: i18n.vol_email || 'E-mail' },
                type_label: {
                    title: i18n.vol_type || 'Soort',
                    sorting: false,
                    options: {
                        'forfait': 'Forfaitaire vrijwilligersvergoeding',
                        'km': 'Kilometervergoeding (auto/fiets)',
                        'public_transport': 'Verplaatsing openbaar vervoer',
                        'cost_actual': 'Werkelijke kostenvergoeding'
                    },
                    columnSelectable: true,
                    searchPlaceholder: i18n.vol_type || 'Soort'
                },
                label: { title: i18n.vol_label || 'Omschrijving', sorting: true, type: 'text', searchPlaceholder: i18n.vol_label || 'Omschrijving' },
                detail: { title: i18n.vol_details || 'Details', sorting: false, searchable: false, columnSelectable: true },
                amount: {
                    title: i18n.vol_amount || 'Bedrag',
                    sorting: true,
                    searchable: false,
                    listClass: 'amount',
                    display: function (data) { return esc(data.record.amount_fmt || ''); }
                },
                status: {
                    title: i18n.vol_status || 'Status',
                    sorting: true,
                    options: {
                        confirmed: i18n.vol_status_confirmed || 'Bevestigd',
                        proposed: i18n.vol_status_proposed || 'Voorstel',
                        ignored: i18n.vol_status_ignored || 'Genegeerd'
                    }
                },
                files_html: { title: i18n.vol_proof || 'Bewijs', sorting: false, searchable: false, columnSelectable: true },
                _actions: {
                    title: i18n.vol_actions || 'Acties',
                    sorting: false,
                    searchable: false,
                    display: function (data) {
                        const r = data.record;
                        if (!r.can_manage) return '';
                        let html = '';
                        if (r.status === 'proposed') {
                            html += `<button type="button" class="button button-small emeacc-vol-confirm-row" data-id="${esc(String(r.id))}">${esc(i18n.vol_confirm || 'Bevestig')}</button> `;
                            html += `<button type="button" class="button button-small emeacc-vol-delete" data-id="${esc(String(r.id))}">${esc(i18n.vol_ignore || 'Negeer')}</button>`;
                        } else {
                            html += `<button type="button" class="button button-small emeacc-vol-delete" data-confirm="1" data-id="${esc(String(r.id))}">${esc(i18n.vol_delete || 'Verwijder')}</button>`;
                        }
                        // store record for confirm-row action
                        setTimeout(() => {
                            const row = volTableContainer.querySelector(`tr[data-record-key="${r.id}"]`);
                            if (row) row.__emeaccVolRecord = r;
                        }, 0);
                        return html;
                    }
                }
            }
        });
        volTable.load();
    }

    if (volTotalsContainer && typeof FTable !== 'undefined') {
        volTotalsTable = new FTable('#emeacc-vol-totals-table', {
            title: (i18n.vol_totals || 'Overzicht per persoon') + ' ' + currentVolYear(),
            paging: true,
            sorting: false,
            selecting: false,
            actions: { listAction: ajaxUrl + '?action=eme_accounting_list_vol_totals&nonce=' + nonce },
            listQueryParams: function () { return { year: currentVolYear() }; },
            fields: {
                person_id: { key: true, list: false },
                person_name: { title: i18n.vol_person || 'Vrijwilliger' },
                person_email: { title: i18n.vol_email || 'E-mail' },
                entries: { title: i18n.vol_entries || 'Aantal' },
                total_fmt: { title: i18n.vol_total || 'Totaal forfait' },
                pct: {
                    title: i18n.vol_year_limit || 'Jaarplafond',
                    display: function (data) {
                        const r = data.record;
                        if (r.pct === null || r.pct === undefined) return '—';
                        const color = r.level === 'over' ? '#d63638' : (r.level === 'warn' ? '#dba617' : 'inherit');
                        return `<span style="color:${color};font-weight:600">${esc(String(r.pct))}%</span>`;
                    }
                },
                notes: { title: i18n.vol_notes || 'Opmerkingen', display: function (data) { return esc(data.record.notes || ''); } }
            }
        });
        volTotalsTable.load();
    }

    const volForm = document.getElementById('emeacc-vol-form');
    if (volForm) {
        const typeSel = volForm.querySelector('#emeacc-vol-comp-type');
        const travelSel = volForm.querySelector('select[name="travel_mode"]');
        const kmRateInput = volForm.querySelector('input[name="km_rate"]');
        const syncVolType = () => {
            const v = typeSel ? typeSel.value : 'forfait';
            const isKm = v === 'km';
            const isPt = v === 'public_transport';
            const needsProof = isKm || isPt || v === 'cost_actual';
            volForm.querySelectorAll('.emeacc-vol-km-only').forEach(el => { el.style.display = isKm ? '' : 'none'; });
            volForm.querySelectorAll('.emeacc-vol-proof-only').forEach(el => { el.style.display = needsProof ? '' : 'none'; });
            const amountWrap = volForm.querySelector('.emeacc-vol-amount-wrap');
            if (amountWrap) amountWrap.style.display = isKm ? 'none' : '';
        };
        let rateTouched = false;
        if (kmRateInput) kmRateInput.addEventListener('input', () => { rateTouched = true; });
        const syncRate = () => {
            if (!typeSel || typeSel.value !== 'km' || !kmRateInput || !travelSel) return;
            const max = parseFloat(travelSel.selectedOptions[0]?.dataset.max || '0') || 0;
            kmRateInput.max = max > 0 ? String(max) : '';
            if (!rateTouched || !kmRateInput.value || parseFloat(kmRateInput.value) > max) kmRateInput.value = max > 0 ? String(max) : '';
        };
        if (typeSel) { typeSel.addEventListener('change', () => { syncVolType(); syncRate(); }); syncVolType(); }
        if (travelSel) { travelSel.addEventListener('change', syncRate); syncRate(); }

        volForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const persons = Array.from(this.querySelector('select[name="persons[]"]').selectedOptions).map(o => o.value);
            const fd = new FormData(this);
            const data = { persons };
            fd.forEach((value, key) => { if (key !== 'persons[]' && !(value instanceof File)) data[key] = value; });
            const submitVol = (force) => {
                const fd2 = new FormData();
                toFormData({ action: 'eme_accounting_save_vol', nonce, ...data, ...(force ? { force: 1 } : {}) }, fd2);
                this.querySelectorAll('input[type="file"][name="files[]"]').forEach(inp => {
                    Array.from(inp.files || []).forEach(f => fd2.append('files[]', f));
                });
                ajaxForm(fd2, () => location.reload(), (err) => {
                    if (!force && err && typeof err === 'object' && Array.isArray(err.confirm)) {
                        confirmDialog(err.confirm.join('\n') + '\n\n' + (i18n.vol_over_limit || '')).then(ok => { if (ok) submitVol(true); });
                    } else {
                        alert(typeof err === 'string' ? err : (i18n.error || 'Error'));
                    }
                });
            };
            submitVol(false);
        });
    }

    document.querySelectorAll('.emeacc-vol-type').forEach(sel => {
        const row = sel.closest('tr');
        const sync = () => {
            const isKm = sel.value === 'km';
            const kmf = row.querySelector('.emeacc-vol-km-fields');
            if (kmf) kmf.style.display = isKm ? '' : 'none';
            const amt = row.querySelector('.emeacc-vol-amount');
            if (amt) { amt.disabled = isKm; if (isKm) amt.value = ''; }
            const rate = row.querySelector('.emeacc-vol-km-rate');
            const travel = row.querySelector('.emeacc-vol-travel');
            if (isKm && rate && travel) {
                const max = parseFloat(travel.selectedOptions[0]?.dataset.max || '0') || 0;
                rate.max = max > 0 ? String(max) : '';
                if (rate.dataset.touched !== '1' || !rate.value || parseFloat(rate.value) > max) rate.value = max > 0 ? String(max) : '';
            }
        };
        sel.addEventListener('change', sync); sync();
        const travel = row.querySelector('.emeacc-vol-travel');
        if (travel) travel.addEventListener('change', sync);
        const rateInp = row.querySelector('.emeacc-vol-km-rate');
        if (rateInp) rateInp.addEventListener('input', () => { rateInp.dataset.touched = '1'; });
    });

    initPersonPicker();
})();
