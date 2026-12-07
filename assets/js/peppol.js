/* eme-accounting/assets/js/peppol.js */
/* global emeAccounting, emeAccountingPeppol, FTable, FDatepicker, esc, formatCurrency */
(function () {
    'use strict';

    const cfg     = window.emeAccountingPeppol || {};
    const ajaxUrl = cfg.ajaxUrl || emeAccounting.ajaxUrl;
    const nonce   = cfg.nonce || emeAccounting.nonce;

    // esc() expects a string; JSON values can be numbers, null or undefined.
    function E(value) { return esc(value === null || value === undefined ? '' : String(value)); }

    function post(action, data) {
        const fd = new FormData();
        fd.append('action', action);
        fd.append('nonce', nonce);
        Object.entries(data || {}).forEach(([k, v]) => fd.append(k, v));
        return fetch(ajaxUrl, { method: 'POST', body: fd })
            .then(r => r.json())
            .catch(function () { return { success: false, data: 'Netwerk- of serverfout' }; });
    }

    function confirmBox(title, message) {
        if (typeof FTable !== 'undefined' && typeof FTable.confirm === 'function') {
            return FTable.confirm(title, message);
        }
        return Promise.resolve(window.confirm(message));
    }

    function isoRange(value) {
        if (!value) return '';
        return value.split(' -- ').map(function (part) {
            const m = part.trim().match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
            if (!m) return part.trim();
            return m[3] + '-' + m[2].padStart(2, '0') + '-' + m[1].padStart(2, '0');
        }).filter(Boolean).join(',');
    }

    const typeLabels = {
        INVOICE: 'Factuur',
        CREDIT_NOTE: 'Creditnota',
        SELFBILLING_INVOICE: 'Self-billing factuur',
        SELFBILLING_CREDIT_NOTE: 'Self-billing creditnota'
    };

    const actionIcons = {
        view: '🔍',
        trash: '🗑️',
        restore: '↻',
        qr: '€'
    };

    function actionButton(className, icon, id, title) {
        return '<button type="button" class="button button-small ' + className + '" data-id="' +
            E(id) + '" title="' + E(title) + '" aria-label="' + E(title) + '" style="line-height:1;padding:3px 5px;border:0">' +
            actionIcons[icon] + '</button>';
    }

    const statusBadge = function (status) {
        if (status === 'deleted') {
            return '<span class="eme-acc-tag eme-acc-ignored">Verwijderd</span>';
        }
        if (status === 'booked_paid') {
            return '<span class="eme-acc-tag eme-acc-reconciled">Geboekt en betaald</span>';
        }
        if (status === 'autom_paid') {
            return '<span class="eme-acc-tag eme-acc-reconciled">Automatisch betaald</span>';
        }
        if (status === 'booked') {
            return '<span class="eme-acc-tag eme-acc-pending">Geboekt, nog niet betaald</span>';
        }
        if (status === 'error') {
            return '<span class="eme-acc-tag" style="background:#fcf0f1;color:#d63638">Fout</span>';
        }
        return '<span class="eme-acc-tag eme-acc-pending">Nieuw</span>';
    };

    function fmtCur(value, currency) {
        const amount = Number(value) || 0;
        try {
            return new Intl.NumberFormat('nl-BE', {
                style: 'currency',
                currency: currency || emeAccounting.i18n.currency || 'EUR',
                minimumFractionDigits: 2
            }).format(amount);
        } catch (e) { // malformed currency code from external data
            return amount.toFixed(2) + ' ' + (currency || '');
        }
    }

    /* ── Inbox table ──────────────────────────────────────────────── */
    let table = null;
    const container = document.getElementById('PeppolTableContainer');

    if (container) {
        table = new FTable('#PeppolTableContainer', {
            forcePost: true,
            paging: true,
            sorting: true,
            sortingResetButton: true,
            multiSorting: true,
            defaultSorting: 'received_at DESC, id DESC',
            actions: {
                listAction: ajaxUrl + '?action=eme_accounting_peppol_list&nonce=' + nonce
            },
            listQueryParams: function () {
                return {
                    search: (document.getElementById('peppol-search-filter') || {}).value || '',
                    document_type: (document.getElementById('peppol-type-filter') || {}).value || '',
                    status: (document.getElementById('peppol-status-filter') || {}).value || '',
                    daterange: isoRange((document.getElementById('peppol-daterange-filter') || {}).value || '')
                };
            },
            fields: {
                id: {
                    title: '#', key: true, list: false
                },
                received_at: {
                    title: 'Ontvangstdatum',
                    display: function (data) {
                        return '<span style="font-size:11px;color:#646970">' +
                            E(data.record.received_at_display || data.value || '') + '</span>';
                    }
                },
                invoice_date: {
                    title: 'Factuurdatum',
                    display: function (data) {
                        return data.record.invoice_date_display
                            ? E(data.record.invoice_date_display)
                            : E(data.value || '');
                    }
                },
                invoice_id: {
                    title: 'Factuurnummer',
                    display: function (data) {
                        return data.value ? '<strong>' + E(data.value) + '</strong>' : '<span style="color:#a7aaad">—</span>';
                    }
                },
                extracted_info: {
                    title: 'Onderwerp',
                    display: function (data) {
                        if (!data.value) return '';
                        return '<span style="font-size:12px;color:#50575e">' + E(data.value) + '</span>';
                    }
                },
                vendor_name: {
                    title: 'Leverancier',
                    display: function (data) {
                        if (!data.value && !data.record.vendor_tax_id) return '';
                        return '<span style="font-size:12px">' + E(data.value || '') +
                            (data.record.vendor_tax_id
                                ? '<br><span style="color:#646970">' + E(data.record.vendor_tax_id) + '</span>'
                                : '') +
                            '</span>';
                    }
                },
                document_type: {
                    title: 'Type',
                    display: function (data) {
                        if (!data.value) return '';
                        return '<span class="eme-acc-tag">' + E(typeLabels[data.value] || data.value) + '</span>';
                    }
                },
                invoice_total: {
                    title: 'Totaal',
                    listClass: 'amount',
                    display: function (data) {
                        return '<span style="font-weight:bold">' + fmtCur(data.value, data.record.currency) + '</span>';
                    }
                },
                amount_due: {
                    title: 'Openstaand', sortable: false,
                    listClass: 'amount',
                    display: function (data) {
                        return fmtCur(data.value, data.record.currency);
                    }
                },
                peppol_status: {
                    title: 'Peppol status',
                    visibility: 'hidden',
                    display: function (data) {
                        if (!data.value) return '';
                        const cls = data.value === 'FAILED' ? 'eme-acc-pending' : 'eme-acc-reconciled';
                        return '<span class="eme-acc-tag ' + cls + '">' + E(data.value) + '</span>';
                    }
                },
                status: {
                    title: 'Status',
                    sortable: false,
                    display: function (data) {
                        let html = statusBadge(data.value);
                        if (data.record.journal_edit_url) {
                            html += ' <a href="' + E(data.record.journal_edit_url) + '">#' +
                                E(data.record.journal_id) + '</a>';
                        }
                        return html;
                    }
                },
                files: {
                    title: 'Bestanden', sortable: false,
                    visibility: 'hidden',
                    display: function (data) {
                        return data.value || '';
                    }
                },
                _actions: {
                    title: 'Acties', sortable: false,
                    display: function (data) {
                        const record = data.record;
                        let html = actionButton('peppol-view', 'view', record.id, 'Details bekijken');
                        if (Number(record.payment_qr_available) && record.processing_status !== 'deleted') {
                            html += ' ' + actionButton('peppol-qr', 'qr', record.id, 'Betaal met QR-code');
                        }
                        if (cfg.canManage) {
                            if (record.processing_status === 'deleted') {
                                html += ' ' + actionButton('peppol-restore', 'restore', record.id, 'Terugzetten');
                                html += ' ' + actionButton('peppol-hard-delete', 'trash', record.id, 'Definitief verwijderen');
                            } else {
                                html += ' ' + actionButton('peppol-delete', 'trash', record.id, 'Verwijderen');
                            }
                        }
                        if (record.processing_status === 'error') {
                            html += ' <button type="button" class="button button-small peppol-retry" data-id="' +
                                E(record.id) + '">Opnieuw</button>';
                        }
                        return html;
                    }
                }
            }
        });

        table.load();

        const filterIds = ['peppol-type-filter', 'peppol-status-filter', 'peppol-daterange-filter'];
        filterIds.forEach(function (id) {
            const el = document.getElementById(id);
            if (el) el.addEventListener('change', function () { table.reload(); });
        });

        const search = document.getElementById('peppol-search-filter');
        if (search) {
            let timer = null;
            search.addEventListener('input', function () {
                clearTimeout(timer);
                timer = setTimeout(function () { table.reload(); }, 350);
            });
        }
        const apply = document.getElementById('peppol-filter-apply');
        if (apply) apply.addEventListener('click', function () { table.reload(); });

        if (typeof FDatepicker !== 'undefined') {
            const range = document.getElementById('peppol-daterange-filter');
            if (range) new FDatepicker('#peppol-daterange-filter', { fieldsizing: true, format: 'd/m/Y' });
        }
    }

    /* ── Detail panel ─────────────────────────────────────────────── */
    const detail          = document.getElementById('peppol-detail');
    const detailBody      = document.getElementById('peppol-detail-body');
    const detailTitle     = document.getElementById('peppol-detail-title');
    const detailDelete    = document.getElementById('peppol-detail-delete');
    const detailRestore   = document.getElementById('peppol-detail-restore');
    const detailHardDelete= document.getElementById('peppol-detail-hard-delete');
    const detailRetry     = document.getElementById('peppol-detail-retry');
    let detailRow = null;

    function row(label, value) {
        if (value === null || value === undefined || value === '') return '';
        return '<tr><th style="width:220px">' + E(label) + '</th><td>' + value + '</td></tr>';
    }

    function renderDetail(data, showQr) {
        const items = Array.isArray(data.items) ? data.items : [];
        const taxes = Array.isArray(data.tax_details) ? data.tax_details : [];
        const atts  = Array.isArray(data.attachments) ? data.attachments : [];

        let html = '<table class="eme-acc-table"><tbody>';
        html += row('Factuurnummer', E(data.invoice_id || ''));
        html += row('Onderwerp', E(data.extracted_info || ''));
        html += row('Type', E(typeLabels[data.document_type] || data.document_type || ''));
        html += row('Factuurdatum', E(data.invoice_date_display || data.invoice_date || ''));
        html += row('Vervaldatum', E(data.due_date_display || data.due_date || ''));
        html += row('Leverancier', E(data.vendor_name || '') +
            (data.vendor_tax_id ? '<br><span style="color:#646970">' + E(data.vendor_tax_id) + '</span>' : '') +
            (data.vendor_email ? '<br><span style="color:#646970">' + E(data.vendor_email) + '</span>' : ''));
        html += row('Klant', E(data.customer_name || '') +
            (data.customer_tax_id ? '<br><span style="color:#646970">' + E(data.customer_tax_id) + '</span>' : ''));
        html += row('Subtotaal', fmtCur(data.subtotal, data.currency));
        html += row('BTW', fmtCur(data.total_tax, data.currency));
        html += row('Totaal', '<strong>' + fmtCur(data.invoice_total, data.currency) + '</strong>');
        html += row('Openstaand', fmtCur(data.amount_due, data.currency));
        html += row('IBAN', E(data.payment_iban || ''));
        html += row('Betalingsreferentie', E(data.payment_reference || ''));
        html += row('Aankooporder', E(data.purchase_order || ''));
        html += row('Nota', E(data.note || ''));
        html += row('Toestand', E(data.peppol_status || ''));
        let statusHtml = statusBadge(data.status);
        if (data.journal_edit_url) {
            statusHtml += ' <a href="' + E(data.journal_edit_url) + '">Open boeking #' + E(data.journal_id) + '</a>';
        }
        if (data.booking_status !== 'unbooked') {
            if (cfg.canManage) {
                statusHtml += ' <button type="button" class="button button-small peppol-unlink">Ontkoppel</button>';
            }
        } else if (cfg.canManage) {
            statusHtml += ' <button type="button" class="button button-small peppol-book-open">Boek naar dagboek</button>';
            if (data.booking_status === 'unbooked' && data.processing_status !== 'deleted') {
                const matchCount = Array.isArray(data.booking_candidates) ? data.booking_candidates.length : 0;
                if (!matchCount) {
                    statusHtml += '<div class="notice notice-info inline" >' +
                        'Geen gekoppelde boeking en geen passende bestaande boeking gevonden. ' +
                        'Boek deze factuur naar het dagboek of koppel ze later aan een passende bankboeking.' +
                        '</div>';
                } else {
                    // The server returns at most 10 candidates.
                    const countText = matchCount >= 10 ? '10 of meer' : String(matchCount);
                    statusHtml += '<div class="notice notice-info inline" >' +
                        'Geen gekoppelde boeking, maar er ' + (matchCount === 1 ? 'is ' : 'zijn ') + countText +
                        ' mogelijke bestaande boeking' + (matchCount === 1 ? '' : 'en') + ' gevonden. ' +
                        'Klik op &lsquo;Boek naar dagboek&rsquo; om ' + 'ze' + ' te bekijken en te koppelen.' +
                        '</div>';
                }
            }
        }
        html += row('Status', statusHtml);
        if (data.status === 'autom_paid') {
            html += row('Betaling', 'Automatisch betaald of geïnd — geen manuele betaling nodig.');
        }
        html += row('Ontvangen', E(data.received_at_display || data.received_at || ''));
        html += row('Opgehaald', E(data.fetched_at_display || data.fetched_at || ''));
        if (data.last_error) {
            html += row('Laatste fout', '<span style="color:#d63638">' + E(data.last_error) + '</span>');
        }
        html += '</tbody></table>';

        if (items.length) {
            html += '<h3>Lijnen</h3><table class="eme-acc-table"><thead><tr>' +
                '<th>Omschrijving</th><th>Aantal</th><th class="amount">Eenheidsprijs</th><th class="amount">Totaal</th><th>BTW</th>' +
                '</tr></thead><tbody>';
            items.forEach(function (item) {
                const desc  = item.description || item.name || item.item_name || '';
                const qty   = item.quantity !== undefined ? item.quantity : '';
                const price = item.unit_price !== undefined ? item.unit_price : (item.price !== undefined ? item.price : '');
                const total = item.line_total !== undefined ? item.line_total
                    : (item.total_amount !== undefined ? item.total_amount
                    : (item.amount !== undefined ? item.amount : ''));
                const vat   = item.vat_rate !== undefined ? item.vat_rate
                    : (item.tax_rate !== undefined ? item.tax_rate : '');
                html += '<tr><td>' + E(desc) + '</td><td>' + E(qty) + '</td>' +
                    '<td class="amount">' + (price !== '' ? fmtCur(price, data.currency) : '') + '</td>' +
                    '<td class="amount">' + (total !== '' ? fmtCur(total, data.currency) : '') + '</td>' +
                    '<td>' + E(vat !== '' ? vat + '%' : '') + '</td></tr>';
            });
            html += '</tbody></table>';
        }

        if (taxes.length) {
            html += '<h3>BTW-details</h3><table class="eme-acc-table"><thead><tr>' +
                '<th>Categorie</th><th>Tarief</th><th class="amount">Basis</th><th class="amount">BTW</th></tr></thead><tbody>';
            taxes.forEach(function (tax) {
                const cat   = tax.category || tax.tax_category || tax.code || '';
                const rate  = tax.rate !== undefined ? tax.rate
                    : (tax.tax_rate !== undefined ? tax.tax_rate : '');
                const base  = tax.taxable_amount !== undefined ? tax.taxable_amount
                    : (tax.base !== undefined ? tax.base : (tax.amount_base !== undefined ? tax.amount_base : ''));
                const amt   = tax.tax_amount !== undefined ? tax.tax_amount
                    : (tax.amount !== undefined ? tax.amount : '');
                html += '<tr><td>' + E(cat) + '</td><td>' + E(rate !== '' ? rate + '%' : '') + '</td>' +
                    '<td class="amount">' + (base !== '' ? fmtCur(base, data.currency) : '') + '</td>' +
                    '<td class="amount">' + (amt !== '' ? fmtCur(amt, data.currency) : '') + '</td></tr>';
            });
            html += '</tbody></table>';
        }

        if (data.files) {
            html += '<h3>Lokale bestanden</h3><div>' + data.files + '</div>';
        }

        if (data.payment_qr && data.payment_qr.svg) {
            html += '<div class="eme-acc-payment-qr">' +
                '<h3>Betaling</h3>' +
                '<div id="peppol-qr-box" class="eme-acc-qr-box">' +
                data.payment_qr.svg +
                '<p class="description">Scan deze code met je bankapp om ' +
                fmtCur(data.amount_due || data.invoice_total, data.currency) +
                ' aan ' + E(data.vendor_name || '') + ' te betalen.</p>' +
                '</div></div>';
        }

        detailBody.innerHTML = html;
        detailTitle.textContent = (data.invoice_id || data.document_id || 'Document') +
            (data.vendor_name ? ' – ' + data.vendor_name : '');

        detailRetry.style.display = data.processing_status === 'error' ? '' : 'none';
        const isDeleted = data.processing_status === 'deleted';
        if (detailDelete) detailDelete.style.display = (!cfg.canManage || isDeleted) ? 'none' : '';
        if (detailRestore) detailRestore.style.display = (cfg.canManage && isDeleted) ? '' : 'none';
        if (detailHardDelete) detailHardDelete.style.display = (cfg.canManage && isDeleted) ? '' : 'none';

        detail.style.display = '';
        const scrollTarget = (showQr && document.getElementById('peppol-qr-box')) || detail;
        scrollTarget.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function openDetail(id, showQr) {
        detailBody.innerHTML = '<p>Laden…</p>';
        detail.style.display = '';
        post('eme_accounting_peppol_get', { id: id }).then(function (r) {
            if (!r.success) {
                detailBody.innerHTML = '<p style="color:#d63638">' + E(r.data || 'Fout') + '</p>';
                return;
            }
            detailRow = r.data;
            renderDetail(r.data, showQr);
        });
    }

    /* ── Manual booking ───────────────────────────────────────────── */
    const bookingBox        = document.getElementById('peppol-booking');
    const bookingForm       = document.getElementById('peppol-booking-form');
    const bookingCandidates = document.getElementById('peppol-booking-candidates');
    const bookingResult     = document.getElementById('peppol-booking-result');

    function bookingDirection(data) {
        return String(data.document_type || '').indexOf('CREDIT_NOTE') !== -1 ? 'in' : 'out';
    }

    function bookingAmount(data) {
        const amount = Math.abs(Number(data.invoice_total) || 0) ||
            Math.abs(Number(data.amount_due) || 0);
        return amount;
    }

    function validStructuredDigits(digits) {
        if (!/^\d{12}$/.test(digits)) return false;
        let mod = 0;
        for (let i = 0; i < 10; i++) {
            mod = (mod * 10 + Number(digits[i])) % 97;
        }
        if (mod === 0) mod = 97;
        return mod === Number(digits.slice(10));
    }

    function structuredReference(reference) {
        const ref    = String(reference || '');
        const digits = ref.replace(/\D/g, '');
        if (digits.length === 12 && /^[\d\s+\/.-]+$/.test(ref) && validStructuredDigits(digits)) {
            return '+++' + digits.slice(0, 3) + '/' + digits.slice(3, 7) + '/' + digits.slice(7) + '+++';
        }
        return '';
    }

    function preferredReference(data) {
        const ref        = String(data.payment_reference || '');
        const structured = structuredReference(ref);
        if (structured) return structured;

        const invoiceId = String(data.invoice_id || '');
        let free = ref;
        if (free === '') {
            free = invoiceId;
        } else if (invoiceId !== '' && free.indexOf(invoiceId) === -1) {
            free = (invoiceId + ' ' + free).slice(0, 140);
        }
        return free;
    }

    function bookingDescription(data) {
        const label = bookingDirection(data) === 'in' ? 'Peppol creditnota' : 'Peppol factuur';
        let text = label;
        if (data.invoice_id) text += ' ' + data.invoice_id;
        if (data.vendor_name) text += ' – ' + data.vendor_name;
        return text;
    }

    function amountInput(value) {
        return (Number(value) || 0).toFixed(2).replace('.', ',');
    }

    function bookingValues() {
        const data = {};
        if (!bookingForm) return data;
        new FormData(bookingForm).forEach(function (value, key) { data[key] = value; });
        return data;
    }

    function openBookingForm(data) {
        if (!bookingBox || !bookingForm || !data) return;

        bookingForm.reset();
        bookingForm.querySelector('#peppol-booking-id').value = data.id || '';
        bookingForm.querySelector('#peppol-booking-date').value =
            data.invoice_date || new Date().toISOString().slice(0, 10);
        bookingForm.querySelector('#peppol-booking-amount').value = amountInput(bookingAmount(data));
        bookingForm.querySelector('#peppol-booking-description').value = bookingDescription(data);
        bookingForm.querySelector('#peppol-booking-reference').value = preferredReference(data);

        const direction = bookingDirection(data);
        const info = document.getElementById('peppol-booking-info');
        if (info) {
            info.textContent = (data.invoice_id || data.document_id || '') +
                (data.vendor_name ? ' – ' + data.vendor_name : '');
        }
        const dirInfo = document.getElementById('peppol-booking-direction');
        if (dirInfo) {
            dirInfo.textContent = direction === 'in'
                ? 'Richting: ontvangst (creditnota)'
                : 'Richting: uitgave (factuur)';
        }

        const coaSelect = bookingForm.querySelector('#peppol-booking-coa');
        if (coaSelect) {
            const placeholder = coaSelect.querySelector('option[value=""]');
            const opts = direction === 'in'
                ? (cfg.coaSelectIn || [])
                : (cfg.coaSelectOut || []);
            coaSelect.innerHTML = '';
            if (placeholder) coaSelect.appendChild(placeholder);
            coaSelect.insertAdjacentHTML('beforeend', opts.join(''));
            coaSelect.value = '';
        }

        if (!bookingForm.querySelector('#peppol-booking-account').value) {
            const accountSelect = bookingForm.querySelector('#peppol-booking-account');
            if (accountSelect.options.length === 2) {
                accountSelect.selectedIndex = 1;
            }
        }

        if (bookingCandidates) bookingCandidates.innerHTML = '';
        if (bookingResult) {
            bookingResult.textContent = '';
            bookingResult.style.color = '';
        }
        bookingForm.style.display = '';
        bookingBox.style.display = '';

        const candidates = Array.isArray(data.booking_candidates) ? data.booking_candidates : [];
        if (candidates.length) {
            renderBookingCandidates(candidates);
            bookingForm.style.display = 'none';
        }

        bookingBox.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function showNewBookingForm() {
        if (bookingCandidates) bookingCandidates.innerHTML = '';
        if (!bookingForm) return;
        bookingForm.style.display = '';
        const first = bookingForm.querySelector('input:not([type="hidden"]), select');
        if (first) first.focus();
    }

    function renderBookingCandidates(candidates) {
        if (!bookingCandidates) return;

        let html = '<h3>Bestaande boekingen met hetzelfde bedrag of dezelfde referentie</h3>';
        if (!candidates.length) {
            html += '<p>Geen bestaande boeking gevonden.</p>';
        } else {
            html += '<table class="eme-acc-table"><thead><tr>' +
                '<th>Datum</th><th>Omschrijving</th><th>Referentie</th><th>Bedrag</th><th>Status</th><th></th>' +
                '</tr></thead><tbody>';
            candidates.forEach(function (candidate) {
                html += '<tr><td>' + E(candidate.entry_date_display || candidate.entry_date) + '</td>' +
                    '<td>' + E(candidate.description) + '</td>' +
                    '<td>' + E(candidate.bank_statement_ref || '') + '</td>' +
                    '<td class="amount">' + fmtCur(candidate.amount) + '</td>' +
                    '<td>' + (Number(candidate.is_reconciled)
                        ? '<span class="eme-acc-tag eme-acc-reconciled">Afgestemd</span>'
                        : '<span class="eme-acc-tag eme-acc-pending">Open</span>') + '</td>' +
                    '<td><button type="button" class="button button-small peppol-book-link" data-journal-id="' +
                    E(candidate.id) + '">Koppel</button></td></tr>';
            });
            html += '</tbody></table>';
            html += '<p><button type="button" id="peppol-book-new" class="button">' +
                'Nieuwe boeking aanmaken</button></p>';
        }
        bookingCandidates.innerHTML = html;
    }

    function handleBookingResponse(r) {
        if (!bookingResult) return;
        if (!r.success) {
            bookingResult.textContent = r.data || 'Fout';
            bookingResult.style.color = '#d63638';
            return;
        }
        if (bookingBox) bookingBox.style.display = 'none';
        if (bookingCandidates) bookingCandidates.innerHTML = '';
        if (bookingForm) bookingForm.style.display = '';
        if (table) table.reload();
        if (detailRow) openDetail(detailRow.id);
    }

    if (bookingForm) {
        bookingForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (bookingResult) {
                bookingResult.textContent = 'Bezig…';
                bookingResult.style.color = '#646970';
            }
            post('eme_accounting_peppol_book', bookingValues()).then(handleBookingResponse);
        });
    }

    /* ── Delegated clicks ─────────────────────────────────────────── */
    document.addEventListener('click', function (e) {
        const bookOpen = e.target.closest('.peppol-book-open');
        if (bookOpen && detailRow) {
            openBookingForm(detailRow);
            return;
        }

        const unlink = e.target.closest('.peppol-unlink');
        if (unlink && detailRow) {
            if (!window.confirm('Boeking ontkoppelen? De journaalboeking blijft bestaan.')) return;
            unlink.disabled = true;
            post('eme_accounting_peppol_unlink', { id: detailRow.id }).then(function (r) {
                unlink.disabled = false;
                if (!r.success) { alert(r.data || 'Fout'); return; }
                if (table) table.reload();
                openDetail(detailRow.id);
            });
            return;
        }

        const link = e.target.closest('.peppol-book-link');
        if (link) {
            const data = bookingValues();
            data.journal_id = link.dataset.journalId;
            link.disabled = true;
            if (bookingResult) {
                bookingResult.textContent = 'Bezig…';
                bookingResult.style.color = '#646970';
            }
            post('eme_accounting_peppol_link', data).then(function (r) {
                link.disabled = false;
                handleBookingResponse(r);
            });
            return;
        }

        if (e.target.id === 'peppol-book-new') {
            showNewBookingForm();
            return;
        }

        if (e.target.id === 'peppol-booking-cancel') {
            if (bookingBox) bookingBox.style.display = 'none';
            if (bookingCandidates) bookingCandidates.innerHTML = '';
            if (bookingForm) bookingForm.style.display = '';
            return;
        }

        const view = e.target.closest('.peppol-view');
        if (view) {
            openDetail(view.dataset.id);
            return;
        }

        const qr = e.target.closest('.peppol-qr');
        if (qr) {
            openDetail(qr.dataset.id, true);
            return;
        }

        const remove = e.target.closest('.peppol-delete');
        if (remove) {
            confirmBox('Verwijderen', 'Dit document wordt verborgen. Je kan het later terugzetten of definitief verwijderen.').then(function (ok) {
                if (!ok) return;
                remove.disabled = true;
                post('eme_accounting_peppol_delete', { id: remove.dataset.id }).then(function (r) {
                    remove.disabled = false;
                    if (!r.success) { alert(r.data || 'Fout'); return; }
                    if (table) table.reload();
                    if (detailRow && String(detailRow.id) === String(remove.dataset.id)) {
                        openDetail(detailRow.id);
                    }
                });
            });
            return;
        }

        const hardDelete = e.target.closest('.peppol-hard-delete');
        if (hardDelete) {
            confirmBox('Definitief verwijderen', 'Dit document en zijn bestanden worden permanent verwijderd. Bij een IMAP-overlap of een volledige API-import kan het opnieuw verschijnen.').then(function (ok) {
                if (!ok) return;
                hardDelete.disabled = true;
                post('eme_accounting_peppol_delete', { id: hardDelete.dataset.id, hard: 1 }).then(function (r) {
                    hardDelete.disabled = false;
                    if (!r.success) { alert(r.data || 'Fout'); return; }
                    if (detailRow && String(detailRow.id) === String(hardDelete.dataset.id)) {
                        detail.style.display = 'none';
                        detailRow = null;
                    }
                    if (table) table.reload();
                });
            });
            return;
        }

        const restore = e.target.closest('.peppol-restore');
        if (restore) {
            restore.disabled = true;
            post('eme_accounting_peppol_restore', { id: restore.dataset.id }).then(function (r) {
                restore.disabled = false;
                if (!r.success) { alert(r.data || 'Fout'); return; }
                if (table) table.reload();
                if (detailRow && String(detailRow.id) === String(restore.dataset.id)) {
                    openDetail(detailRow.id);
                }
            });
            return;
        }

        const retry = e.target.closest('.peppol-retry');
        if (retry) {
            retry.disabled = true;
            retry.textContent = 'Bezig…';
            post('eme_accounting_peppol_retry', { id: retry.dataset.id }).then(function (r) {
                retry.disabled = false;
                retry.textContent = 'Opnieuw';
                if (!r.success) { alert(r.data || 'Fout'); return; }
                if (table) table.reload();
                openDetail(retry.dataset.id);
            });
            return;
        }

        if (e.target.id === 'peppol-detail-close') {
            detail.style.display = 'none';
            detailRow = null;
            return;
        }

        if (e.target.id === 'peppol-detail-delete' && detailRow) {
            const id = detailRow.id;
            confirmBox('Verwijderen', 'Dit document wordt verborgen. Je kan het later terugzetten of definitief verwijderen.').then(function (ok) {
                if (!ok) return;
                e.target.disabled = true;
                post('eme_accounting_peppol_delete', { id: id }).then(function (r) {
                    e.target.disabled = false;
                    if (!r.success) { alert(r.data || 'Fout'); return; }
                    if (table) table.reload();
                    openDetail(id);
                });
            });
            return;
        }

        if (e.target.id === 'peppol-detail-hard-delete' && detailRow) {
            const id = detailRow.id;
            confirmBox('Definitief verwijderen', 'Dit document en zijn bestanden worden permanent verwijderd. Bij een IMAP-overlap of een volledige API-import kan het opnieuw verschijnen.').then(function (ok) {
                if (!ok) return;
                e.target.disabled = true;
                post('eme_accounting_peppol_delete', { id: id, hard: 1 }).then(function (r) {
                    e.target.disabled = false;
                    if (!r.success) { alert(r.data || 'Fout'); return; }
                    detail.style.display = 'none';
                    detailRow = null;
                    if (table) table.reload();
                });
            });
            return;
        }

        if (e.target.id === 'peppol-detail-restore' && detailRow) {
            const id = detailRow.id;
            e.target.disabled = true;
            post('eme_accounting_peppol_restore', { id: id }).then(function (r) {
                e.target.disabled = false;
                if (!r.success) { alert(r.data || 'Fout'); return; }
                if (table) table.reload();
                openDetail(id);
            });
            return;
        }

        if (e.target.id === 'peppol-detail-retry' && detailRow) {
            e.preventDefault();
            e.target.textContent = 'Bezig…';
            post('eme_accounting_peppol_retry', { id: detailRow.id }).then(function (r) {
                e.target.textContent = 'Opnieuw ophalen';
                if (!r.success) { alert(r.data || 'Fout'); return; }
                openDetail(detailRow.id);
                if (table) table.reload();
            });
            return;
        }
    });

    /* ── Sync now (inbox + settings) ──────────────────────────────── */
    const syncBtn = document.getElementById('peppol-api-sync');
    if (syncBtn) {
        syncBtn.addEventListener('click', function () {
            const result = document.getElementById('peppol-api-sync-result');
            syncBtn.disabled = true;
            if (result) result.textContent = 'Bezig…';
            post('eme_accounting_peppol_api_sync', {}).then(function (r) {
                syncBtn.disabled = false;
                if (!r.success) {
                    if (result) result.textContent = r.data || 'Fout';
                    return;
                }
                const s = r.data.summary || {};
                if (result) {
                    result.textContent = 'Verwerkt: ' + (s.processed || 0) +
                        ', overgeslagen: ' + (s.skipped || 0) +
                        ', fouten: ' + (s.errors || 0);
                }
                if (table) table.reload();
            });
        });
    }

    /* ── XML upload ───────────────────────────────────────────────── */
    const xmlBtn = document.getElementById('peppol-xml-import');
    if (xmlBtn) {
        xmlBtn.addEventListener('click', function () {
            const input  = document.getElementById('peppol-xml-files');
            const result = document.getElementById('peppol-xml-result');
            const detailEl = document.getElementById('peppol-xml-detail');
            const files  = input && input.files ? Array.prototype.slice.call(input.files) : [];

            if (!files.length) {
                if (result) result.textContent = 'Kies eerst een of meer XML-bestanden.';
                return;
            }

            const fd = new FormData();
            fd.append('action', 'eme_accounting_peppol_import_xml');
            fd.append('nonce', nonce);
            files.forEach(function (file) { fd.append('xml_files[]', file); });

            xmlBtn.disabled = true;
            if (result) result.textContent = 'Bezig…';
            if (detailEl) detailEl.textContent = '';

            fetch(ajaxUrl, { method: 'POST', body: fd })
                .then(function (r) { return r.json(); })
                .catch(function () { return { success: false, data: 'Netwerk- of serverfout' }; })
                .then(function (r) {
                    xmlBtn.disabled = false;
                    if (!r.success) {
                        if (result) result.textContent = r.data || 'Fout';
                        return;
                    }
                    const s = r.data || {};
                    if (result) {
                        result.textContent = 'Verwerkt: ' + (s.processed || 0) +
                            ', overgeslagen: ' + (s.skipped || 0) +
                            ', fouten: ' + (s.errors || 0);
                    }
                    if (detailEl) {
                        detailEl.textContent = Array.isArray(s.detail) ? s.detail.join('\n') : '';
                    }
                    if (input) input.value = '';
                    if (table) table.reload();
                });
        });
    }

    /* ── Settings page actions ────────────────────────────────────── */
    function setText(id, text) {
        const el = document.getElementById(id);
        if (el) el.textContent = text;
    }

    const testBtn = document.getElementById('peppol-api-test');
    if (testBtn) {
        testBtn.addEventListener('click', function () {
            testBtn.disabled = true;
            setText('peppol-api-test-result', 'Bezig…');
            post('eme_accounting_peppol_api_test', {}).then(function (r) {
                testBtn.disabled = false;
                if (!r.success) {
                    setText('peppol-api-test-result', r.data || 'Fout');
                    return;
                }
                setText('peppol-api-test-result', 'Verbonden met ' +
                    (r.data.company_name || 'e-invoice.be') +
                    (r.data.company_email ? ' (' + r.data.company_email + ')' : ''));
            });
        });
    }

    const mailboxTest = document.getElementById('peppol-mailbox-test');
    if (mailboxTest) {
        mailboxTest.addEventListener('click', function () {
            mailboxTest.disabled = true;
            setText('peppol-mailbox-test-result', 'Bezig…');
            post('eme_accounting_peppol_mailbox_test', {}).then(function (r) {
                mailboxTest.disabled = false;
                if (!r.success) {
                    setText('peppol-mailbox-test-result', r.data || 'Fout');
                    return;
                }
                setText('peppol-mailbox-test-result', 'Verbonden met ' +
                    (r.data.mailbox || 'mailbox') + ': ' + (r.data.messages || 0) +
                    ' berichten in de map.');
            });
        });
    }

    const mailboxSync = document.getElementById('peppol-mailbox-sync');
    if (mailboxSync) {
        mailboxSync.addEventListener('click', function () {
            mailboxSync.disabled = true;
            setText('peppol-mailbox-sync-result', 'Bezig…');
            post('eme_accounting_peppol_mailbox_sync', {}).then(function (r) {
                mailboxSync.disabled = false;
                if (!r.success) {
                    setText('peppol-mailbox-sync-result', r.data || 'Fout');
                    return;
                }
                const s = r.data.summary || {};
                setText('peppol-mailbox-sync-result', 'Verwerkt: ' + (s.processed || 0) +
                    ', overgeslagen: ' + (s.skipped || 0) +
                    ', fouten: ' + (s.errors || 0));
                if (table) table.reload();
            });
        });
    }
})();
