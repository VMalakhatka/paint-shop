(function () {
    'use strict';

    var root = document.querySelector('[data-pc-folio-documents]');
    if (!root || typeof pcFolioDocuments === 'undefined') return;

    var form = root.querySelector('[data-pc-documents-form]');
    var statusBox = root.querySelector('[data-pc-documents-status]');
    var warningBox = root.querySelector('[data-pc-documents-warning]');
    var tableWrap = root.querySelector('[data-pc-documents-table-wrap]');
    var rowsBox = root.querySelector('[data-pc-documents-rows]');
    var pagination = root.querySelector('[data-pc-documents-pagination]');
    var prevButton = root.querySelector('[data-pc-documents-prev]');
    var nextButton = root.querySelector('[data-pc-documents-next]');
    var pageLabel = root.querySelector('[data-pc-documents-page]');
    var detailBox = root.querySelector('[data-pc-document-detail]');
    var detailTitle = root.querySelector('[data-pc-document-detail-title]');
    var detailContent = root.querySelector('[data-pc-document-detail-content]');
    var closeDetailButton = root.querySelector('[data-pc-document-close]');
    var submitButton = form.querySelector('[type="submit"]');
    var listController = null;
    var detailController = null;
    var cursors = [''];
    var pageIndex = 0;
    var nextCursor = '';
    var hasMore = false;
    var labels = pcFolioDocuments.labels;
    var managerCustomerId = Number.parseInt(pcFolioDocuments.managerCustomerId, 10);
    managerCustomerId = Number.isInteger(managerCustomerId) && managerCustomerId > 0 ? managerCustomerId : 0;
    var managerMode = managerCustomerId > 0;
    var bundleSelection = new Set();
    var bundleButton;
    var bundleCount;
    var paymentSelection = new Map();
    var paymentButton, paymentCount, paymentBox, paymentController, bundleClear;
    var fileBusy = false;
    if (managerMode && (pcFolioDocuments.approvalUrl || pcFolioDocuments.paymentBundle)) {
        root.classList.add('pc-folio-documents--manager');
        var bundlePanel = documentNode('div', 'pc-folio-documents__bundles');
        var bundleHint = documentNode('p');
        bundleHint.textContent = pcFolioDocuments.paymentBundle ? labels.paymentHint : pcFolioDocuments.bundleHint;
        bundlePanel.append(bundleHint);
        if (pcFolioDocuments.paymentBundle) {
            paymentButton = documentNode('button', 'button button-primary');
            paymentButton.type = 'button';
            paymentButton.textContent = labels.combinePayment;
            paymentButton.setAttribute('data-payment-preview', '');
            paymentButton.addEventListener('click', previewPayment);
            paymentCount = documentNode('strong');
            paymentCount.setAttribute('aria-live', 'polite');
            paymentBox = documentNode('div', 'pc-folio-documents__combined');
            paymentBox.setAttribute('aria-live', 'polite');
            var paymentGroup = documentNode('div');
            paymentGroup.append(paymentButton, paymentCount);
            bundlePanel.append(paymentGroup);
        }
        if (pcFolioDocuments.approvalUrl) {
            bundleButton = documentNode('button', 'button');
            bundleButton.type = 'button';
            bundleButton.textContent = pcFolioDocuments.bundleLabel;
            bundleCount = documentNode('span');
            bundleCount.setAttribute('aria-live', 'polite');
            bundleButton.addEventListener('click', function () {
                if (!bundleSelection.size || bundleSelection.size > 20) return;
                var url = new URL(pcFolioDocuments.approvalUrl, window.location.href);
                url.searchParams.set('document_ids', Array.from(bundleSelection).join(','));
                window.location.assign(url.toString());
            });
            var approvalGroup = documentNode('div');
            approvalGroup.append(bundleButton, bundleCount);
            bundlePanel.append(approvalGroup);
        }
        bundleClear = documentNode('button', 'button');
        bundleClear.type = 'button';
        bundleClear.textContent = pcFolioDocuments.bundleClear;
        bundleClear.addEventListener('click', clearSelections);
        bundlePanel.append(bundleClear);
        tableWrap.before(bundlePanel);
        if (paymentBox) tableWrap.before(paymentBox);
    }

    function updateBundle() {
        if (bundleButton) {
            bundleButton.disabled = fileBusy || !bundleSelection.size || bundleSelection.size > 20;
            bundleCount.textContent = bundleSelection.size + '/20';
        }
        if (paymentButton) {
            var cents = 0;
            paymentSelection.forEach(function (item) { cents += item.cents; });
            paymentButton.disabled = fileBusy || !!paymentController || paymentSelection.size < 2;
            paymentCount.textContent = paymentSelection.size + '/20' + (cents ? ' · ' + moneyText(cents / 100) : '');
            rowsBox.querySelectorAll('[data-payment-select]').forEach(function (box) { box.disabled = fileBusy; });
        }
        if (bundleClear) bundleClear.disabled = fileBusy || (!bundleSelection.size && !paymentSelection.size);
    }

    function invalidatePayment() {
        if (paymentController) paymentController.abort();
        paymentController = null;
        if (paymentBox) paymentBox.replaceChildren();
        updateBundle();
    }

    function clearSelections() {
        if (fileBusy) return;
        bundleSelection.clear();
        paymentSelection.clear();
        rowsBox.querySelectorAll('[data-bundle-select], [data-payment-select]').forEach(function (box) { box.checked = false; });
        invalidatePayment();
    }

    function paymentChoice(doc, parent) {
        var id = String(doc.documentId);
        var label = documentNode('label', 'pc-folio-documents__pay-select');
        var box = documentNode('input');
        box.type = 'checkbox';
        box.setAttribute('data-payment-select', id);
        box.setAttribute('aria-label', labels.selectPayment + ' № ' + documentNumber(doc));
        box.checked = paymentSelection.has(id);
        box.disabled = fileBusy;
        box.addEventListener('change', function () {
            if (box.checked && paymentSelection.size >= 20) {
                box.checked = false;
                setStatus(labels.paymentLimit, 'error');
                return;
            }
            if (box.checked) paymentSelection.set(id, {
                cents: Math.round(number(doc.totalAmount) * 100),
                number: (text(doc.documentNumber) + text(doc.documentNumberSuffix)).trim()
            });
            else paymentSelection.delete(id);
            invalidatePayment();
        });
        label.append(box, labels.selectPayment);
        parent.append(label);
    }

    async function previewPayment() {
        if (paymentButton.disabled) return;
        var ids = Array.from(paymentSelection.keys()).join(',');
        var controller = new AbortController();
        paymentController = controller;
        paymentBox.textContent = labels.paymentPreparing;
        paymentBox.classList.remove('is-error');
        updateBundle();
        try {
            var preview = await request('pc_folio_customer_invoice', {
                document_type: 'EXPENSE', document_ids: ids, mode: 'preview', format: 'combined_xlsx'
            }, controller.signal);
            if (paymentController !== controller) return;
            if (!preview.token || !Array.isArray(preview.sources) || preview.sources.length !== paymentSelection.size
                || !Array.isArray(preview.items) || !preview.items.length) {
                throw new Error(labels.requestFailed);
            }
            // A document may have changed between opening the list and previewing the selection.
            preview.sources.forEach(function (source) {
                var selected = paymentSelection.get(String(source.id));
                if (!selected || selected.number !== source.number || selected.cents !== Math.round(number(source.amount) * 100)) {
                    throw new Error(labels.paymentChanged);
                }
            });
            var title = documentNode('h3');
            title.textContent = labels.formats.combined_xlsx;
            var customer = documentNode('p');
            customer.textContent = labels.paymentCustomer + ' · ' + preview.customer;
            var payee = documentNode('p');
            payee.textContent = [labels.paymentRecipient, preview.payee, preview.bank, 'IBAN …' + preview.ibanEnd].join(' · ');
            var list = documentNode('ul');
            var numbers = [];
            preview.sources.forEach(function (source) {
                var item = documentNode('li');
                numbers.push(source.number);
                item.textContent = ['№ ' + source.number, source.date.split('-').reverse().join('.'),
                    source.warehouse, moneyText(source.amount)].join(' · ');
                list.append(item);
            });
            var total = documentNode('strong');
            total.textContent = labels.paymentTotal + ' · ' + moneyText(preview.totalAmount);
            var items = renderDataTable('', preview.items, [
                {key: 'sku', label: root.dataset.skuLabel},
                {key: 'name', label: root.dataset.nameLabel},
                {key: 'quantity', label: root.dataset.quantityLabel, className: 'is-money'},
                {key: 'price', label: root.dataset.priceLabel, className: 'is-money'},
                {key: 'amount', label: root.dataset.amountLabel, className: 'is-money'}
            ]);
            var sources = documentNode('details');
            var heading = documentNode('summary');
            heading.textContent = labels.paymentSources + ' (' + numbers.length + ')';
            sources.append(heading, list);
            paymentBox.replaceChildren(title, customer, payee, items, total, sources);
            renderInvoiceActions({documentType: 'EXPENSE', documentNumber: numbers.join(', '),
                totalAmount: preview.totalAmount, combinedIds: ids}, preview, paymentBox);
            paymentBox.scrollIntoView({behavior: 'smooth', block: 'nearest'});
        } catch (error) {
            if (paymentController !== controller || error.name === 'AbortError') return;
            paymentBox.classList.add('is-error');
            paymentBox.textContent = error.message || labels.requestFailed;
        } finally {
            if (paymentController === controller) {
                paymentController = null;
                updateBundle();
            }
        }
    }

    var money = new Intl.NumberFormat('uk-UA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var dateFormatter = new Intl.DateTimeFormat('uk-UA');

    function text(value) {
        return value == null ? '' : String(value);
    }

    function number(value) {
        var parsed = Number(value);
        return Number.isFinite(parsed) ? parsed : 0;
    }

    function moneyText(value, currency) {
        return money.format(number(value)) + ' ' + (currency || labels.currency);
    }

    function dateText(value, includeTime) {
        if (!value) return '';
        if (Array.isArray(value) && value.length >= 3) {
            var arrayDate = new Date(Number(value[0]), Number(value[1]) - 1, Number(value[2]), Number(value[3] || 0), Number(value[4] || 0));
            return includeTime ? arrayDate.toLocaleString('uk-UA') : dateFormatter.format(arrayDate);
        }
        var raw = String(value);
        var parsed = new Date(raw);
        if (Number.isNaN(parsed.getTime())) return raw;
        return includeTime ? parsed.toLocaleString('uk-UA') : dateFormatter.format(parsed);
    }

    function setStatus(message, kind) {
        statusBox.textContent = message || '';
        statusBox.className = 'pc-folio-documents__status' + (kind ? ' is-' + kind : '');
    }

    var managerRepeatKeys = {};
    function requestBody(action, params) {
        var body = new URLSearchParams();
        body.set('action', managerMode ? 'pcoe_manager' : action);
        if (managerMode) {
            body.set('operation', action);
            body.set('customer_id', managerCustomerId);
            body.set('manager_nonce', pcFolioDocuments.managerNonce);
            if (action === 'pc_folio_customer_document_repeat') {
                var repeatKey = JSON.stringify(params || {});
                if (!managerRepeatKeys[repeatKey]) managerRepeatKeys[repeatKey] = 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) { var r = crypto.getRandomValues(new Uint8Array(1))[0] & 15; return (c === 'x' ? r : (r & 3) | 8).toString(16); });
                body.set('request_key', managerRepeatKeys[repeatKey]);
            }
        }
        body.set('_ajax_nonce', pcFolioDocuments.nonce);
        Object.keys(params || {}).forEach(function (key) {
            if (params[key] !== '' && params[key] != null) body.set(key, String(params[key]));
        });
        return body;
    }

    function request(action, params, signal) {
        var body = requestBody(action, params);
        return fetch(pcFolioDocuments.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString(),
            signal: signal
        }).catch(function (error) {
            if (error instanceof TypeError) {
                throw new Error(action === 'pc_folio_customer_document_repeat' ? labels.repeatUnconfirmed : labels.offline);
            }
            throw error;
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (payload) {
                if (!response.ok || !payload.success) {
                    var data = payload.data || {};
                    var message = data.message || labels.requestFailed;
                    if (data.reqId) message += ' ' + labels.requestId.replace('%s', data.reqId);
                    var error = new Error(message);
                    error.data = data;
                    throw error;
                }
                return payload.data.result;
            });
        });
    }

    function cell(row, value, className) {
        var td = document.createElement('td');
        td.textContent = value;
        if (className) td.className = className;
        row.appendChild(td);
        return td;
    }

    function documentNumber(folioDocument) {
        var number = text(folioDocument.documentNumber).trim();
        var suffix = text(folioDocument.documentNumberSuffix).trim();
        if (!suffix) return number;
        if (!number) return suffix;
        return number + (/^[\/-]/.test(suffix) ? '' : ' \u00b7 ') + suffix;
    }

    function renderWarnings(warnings) {
        var activeOnly = (Array.isArray(warnings) ? warnings : []).some(function (warning) {
            return warning && warning.code === 'ACTIVE_LEDGER_ONLY';
        });
        warningBox.textContent = activeOnly ? labels.activeOnly : '';
        warningBox.hidden = !warningBox.textContent;
    }

    function renderList(result) {
        var documents = Array.isArray(result.documents) ? result.documents : [];
        rowsBox.replaceChildren();
        documents.forEach(function (folioDocument) {
            var row = documentNode('tr');
            var typeCell = cell(row, labels.types[folioDocument.documentType] || text(folioDocument.documentType));
            if (paymentButton && folioDocument.documentType === 'EXPENSE' && folioDocument.accounted === true
                && !folioDocument.returnDocument && number(folioDocument.totalAmount) > 0) {
                paymentChoice(folioDocument, typeCell);
            }
            cell(row, documentNumber(folioDocument));
            cell(row, dateText(folioDocument.documentDate));
            cell(row, moneyText(folioDocument.totalAmount), 'is-money');
            cell(row, folioDocument.documentType === 'PAYMENT' ? '\u2014' : (folioDocument.warehouseLabel || '\u2014'));
            var accountingLabel = folioDocument.accounted === true
                ? labels.accounted
                : (folioDocument.accounted === false ? labels.notAccounted : '\u2014');
            cell(row, accountingLabel, folioDocument.accounted === false ? 'is-not-accounted' : '');
            cell(row, folioDocument.information || '\u2014');
            cell(row, folioDocument.lineCount == null ? '\u2014' : text(folioDocument.lineCount));
            var actions = cell(row, '');
            var button = documentNode('button', 'button button-small');
            button.type = 'button';
            button.textContent = folioDocument.documentType === 'PAYMENT' ? labels.types.PAYMENT : labels.fields.documentNumber;
            button.textContent = root.dataset.viewLabel || button.textContent;
            button.setAttribute('data-document-view', '');
            button.dataset.documentType = folioDocument.documentType;
            button.dataset.documentId = folioDocument.documentId;
            actions.appendChild(button);
            if (bundleButton && folioDocument.documentType === 'ACCOUNT' && folioDocument.accounted === true && !folioDocument.returnDocument && number(folioDocument.totalAmount) > 0) {
                var selectLabel = documentNode('label');
                var select = documentNode('input'); select.type = 'checkbox';
                select.setAttribute('data-bundle-select', '');
                var selectedId = String(folioDocument.documentId);
                select.checked = bundleSelection.has(selectedId);
                select.addEventListener('change', function () {
                    if (select.checked && bundleSelection.size >= 20) { select.checked = false; return; }
                    if (select.checked) bundleSelection.add(selectedId); else bundleSelection.delete(selectedId);
                    updateBundle();
                });
                selectLabel.append(select, document.createTextNode(pcFolioDocuments.bundleSelect));
                actions.appendChild(selectLabel);
            }
            rowsBox.appendChild(row);
        });
        tableWrap.hidden = documents.length === 0;
        setStatus(documents.length ? '' : labels.empty, documents.length ? '' : 'info');
        renderWarnings(result.warnings);
        hasMore = result.hasMore === true && !!result.nextCursor;
        nextCursor = hasMore ? String(result.nextCursor) : '';
        prevButton.disabled = pageIndex === 0;
        nextButton.disabled = !hasMore;
        pageLabel.textContent = String(pageIndex + 1);
        pagination.hidden = pageIndex === 0 && !hasMore;
    }

    function documentNode(tag, className) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        return node;
    }

    function selectedTypes() {
        return Array.prototype.slice.call(form.querySelectorAll('[name="types"]:checked')).map(function (input) {
            return input.value;
        });
    }

    function loadList(reset) {
        var preordersOnly = form.elements.preorders_only && form.elements.preorders_only.checked;
        var types = preordersOnly ? ['ACCOUNT'] : selectedTypes();
        if (reset) {
            clearSelections();
            cursors = [''];
            pageIndex = 0;
        }
        if (listController) listController.abort();
        listController = null;
        // A previous filter's invoices must not appear to match the new request.
        tableWrap.hidden = true;
        rowsBox.replaceChildren();
        pagination.hidden = true;
        renderWarnings([]);
        closeDetail();
        prevButton.disabled = true;
        nextButton.disabled = true;
        if (!types.length) {
            submitButton.disabled = false;
            setStatus(root.dataset.typesRequired, 'error');
            return;
        }
        var controller = new AbortController();
        listController = controller;
        submitButton.disabled = true;
        setStatus(labels.loading, 'loading');
        request('pc_folio_customer_documents', {
            date_from: form.elements.date_from.value,
            date_to: form.elements.date_to.value,
            types: types.join(','),
            preorders_only: preordersOnly ? '1' : '',
            limit: form.elements.limit.value,
            cursor: cursors[pageIndex] || ''
        }, controller.signal)
            .then(function (result) { if (listController === controller) renderList(result); })
            .catch(function (error) {
                if (listController === controller && error.name !== 'AbortError') setStatus(error.message || labels.requestFailed, 'error');
            })
            .finally(function () {
                if (listController === controller) {
                    listController = null;
                    submitButton.disabled = fileBusy;
                }
            });
    }

    function valueText(value, key) {
        if (typeof value === 'boolean') return value ? labels.yes : labels.no;
        if (value == null || value === '') return labels.notSpecified;
        if (key === 'documentDate') return dateText(value, false);
        if (/date|created|updated/i.test(key)) return dateText(value, true);
        if (/amount|price/i.test(key) && Number.isFinite(Number(value))) return moneyText(value);
        if (Array.isArray(value) || typeof value === 'object') return JSON.stringify(value);
        return String(value);
    }

    function information(folioDocument) {
        return text(folioDocument.information || folioDocument.additionalInfo || folioDocument.additionalInformation || folioDocument.documentInfo || folioDocument.infoText || folioDocument.info);
    }

    function productLink(item, label) {
        var woo = item && item.woo ? item.woo : {};
        if (!woo.found || !woo.url) {
            var fallback = documentNode('span');
            fallback.textContent = label || text(item && item.sku);
            return fallback;
        }
        var link = documentNode('a');
        link.href = woo.url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = label || text(item.sku);
        return link;
    }

    function stockText(item) {
        var woo = item && item.woo ? item.woo : {};
        if (!woo.found) return labels.productMissing;
        var locations = Array.isArray(woo.locations) ? woo.locations.filter(function (location) {
            return number(location.quantity) > 0;
        }) : [];
        if (locations.length) {
            return locations.map(function (location) {
                return text(location.name) + ' \u2014 ' + money.format(number(location.quantity));
            }).join(', ');
        }
        if (!woo.inStock) return labels.stockEmpty;
        return woo.stockTotal == null ? labels.notSpecified : labels.stockTotal.replace('%s', money.format(number(woo.stockTotal)));
    }

    function renderKeyValues(title, data, preferredKeys) {
        if (!data || typeof data !== 'object') return null;
        var keys = (preferredKeys || Object.keys(data)).filter(function (key) {
            return Object.prototype.hasOwnProperty.call(data, key) && !Array.isArray(data[key]) && typeof data[key] !== 'object';
        });
        if (!keys.length) return null;
        var section = documentNode('section', 'pc-folio-documents__detail-section');
        var heading = null;
        if (title) {
            heading = documentNode('h4');
            heading.textContent = title;
        }
        var list = documentNode('dl', 'pc-folio-documents__requisites');
        keys.forEach(function (key) {
            var wrapper = documentNode('div');
            var dt = documentNode('dt');
            var dd = documentNode('dd');
            dt.textContent = labels.fields[key] || key;
            dd.textContent = valueText(data[key], key);
            wrapper.append(dt, dd);
            list.appendChild(wrapper);
        });
        if (heading) section.appendChild(heading);
        section.appendChild(list);
        return section;
    }

    function renderDataTable(title, rows, columns) {
        rows = Array.isArray(rows) ? rows : [];
        if (!rows.length) return null;
        var section = documentNode('section', 'pc-folio-documents__detail-section');
        var heading = null;
        if (title) {
            heading = documentNode('h4');
            heading.textContent = title;
        }
        var wrap = documentNode('div', 'pc-folio-documents__detail-table-wrap');
        var table = documentNode('table', 'pc-folio-documents__detail-table');
        var head = documentNode('thead');
        var headRow = documentNode('tr');
        columns.forEach(function (column) {
            var th = documentNode('th');
            th.textContent = column.label;
            headRow.appendChild(th);
        });
        head.appendChild(headRow);
        var body = documentNode('tbody');
        rows.forEach(function (item, rowIndex) {
            var row = documentNode('tr');
            columns.forEach(function (column) {
                var td = documentNode('td', column.className || '');
                var value = item[column.key];
                if (column.render) {
                    var rendered = column.render(value, item, rowIndex);
                    if (rendered) td.appendChild(rendered);
                } else {
                    td.textContent = column.format ? column.format(value, item) : valueText(value, column.key);
                }
                row.appendChild(td);
            });
            body.appendChild(row);
        });
        table.append(head, body);
        wrap.appendChild(table);
        if (heading) section.appendChild(heading);
        section.appendChild(wrap);
        return section;
    }

    function renderInvoiceActions(doc, preview, target) {
        var combined = !!doc.combinedIds;
        if (!preview || doc.returnDocument || !['ACCOUNT', 'EXPENSE'].includes(doc.documentType)) return;
        var section = documentNode('section', 'pc-folio-documents__invoice');
        (target || detailContent).appendChild(section);
        if (preview.blocked) {
            section.textContent = labels.personalLink;
            return;
        }
        var files = documentNode('form', 'pc-folio-documents__invoice-form');
        var options = documentNode('fieldset', 'pc-folio-documents__formats');
        var heading = documentNode('legend');
        heading.textContent = labels.fileChoice;
        options.append(heading);
        var formats = combined ? ['combined_xlsx'] : doc.documentType === 'EXPENSE' ? ['expense_pdf', 'expense_xlsx', 'invoice_xlsx'] : ['invoice_xlsx'];
        var selected = formats[0];
        var hint = documentNode('p', 'pc-folio-documents__file-hint');
        function recipientLabel() {
            return preview.payee + ' · ' + preview.bank + ' · IBAN …' + preview.ibanEnd;
        }
        function setHint() {
            hint.textContent = combined ? labels.paymentNote : selected === 'invoice_xlsx' ? labels.fullAmount : labels.copyNote;
            if (selected === 'invoice_xlsx' && preview.paymentToken) hint.textContent += ' ' + labels.paymentRecipient + ' · ' + recipientLabel();
        }
        if (!combined) formats.forEach(function (name) {
            var choice = documentNode('label');
            var input = documentNode('input');
            input.type = 'radio';
            input.name = 'folio_format';
            input.value = name;
            input.checked = selected === name;
            input.addEventListener('change', function () {
                selected = name;
                setHint();
                status.textContent = '';
            });
            choice.append(input, labels.formats[name]);
            options.append(choice);
        });
        setHint();
        var actions = documentNode('div', 'pc-folio-documents__file-actions');
        var download = documentNode('button', 'button');
        download.type = 'button';
        download.textContent = labels.download;
        var emailLabel = documentNode('label');
        var email = documentNode('input');
        email.type = 'email';
        email.required = true;
        email.maxLength = 254;
        email.value = pcFolioDocuments.invoiceEmail || '';
        email.readOnly = managerMode;
        email.autocomplete = managerMode ? 'off' : 'email';
        emailLabel.append(labels.invoiceEmail, email);
        var send = documentNode('button', 'button');
        send.type = 'submit';
        send.textContent = labels.invoiceSend;
        var status = documentNode('p', 'pc-folio-documents__file-status');
        status.setAttribute('role', 'status');
        var history = documentNode('div', 'pc-folio-documents__mail-history');
        function showHistory(events) {
            history.replaceChildren();
            if (!events || !events.length) return;
            var title = documentNode('h4');
            title.textContent = labels.history;
            var list = documentNode('ul');
            events.forEach(function (entry) {
                var item = documentNode('li');
                item.textContent = [entry.date, entry.manager ? labels.manager : labels.customer,
                    labels.formats[entry.format], entry.recipient, labels.mailStatus[entry.status]].join(' · ');
                list.append(item);
            });
            history.append(title, list);
        }
        showHistory(preview.history);
        var busy = false;
        var attempted = new Set();
        function toggle(value) {
            busy = options.disabled = email.disabled = download.disabled = value;
            send.disabled = busy || attempted.has(selected);
            section.setAttribute('aria-busy', String(busy));
            if (combined) {
                fileBusy = value;
                submitButton.disabled = value || !!listController;
                updateBundle();
            }
        }
        options.addEventListener('change', function () { if (!busy) toggle(false); });
        async function run(mode) {
            var mailing = mode === 'email';
            if (busy || (mailing && attempted.has(selected))) return;
            if (mailing && managerMode && !email.value) {
                status.textContent = labels.checkEmail;
                return;
            }
            if (mailing && !files.reportValidity()) return;
            var params = {document_type: doc.documentType, document_id: doc.documentId,
                mode: mode, format: selected, preview: selected === 'invoice_xlsx' ? preview.paymentToken : preview.token};
            if (combined) params.document_ids = doc.combinedIds;
            if (mailing) {
                var confirmation = [labels.confirmSend, labels.formats[selected] + ' · ' + documentNumber(doc), moneyText(doc.totalAmount)];
                if (combined || (selected === 'invoice_xlsx' && preview.paymentToken)) confirmation.push(recipientLabel());
                confirmation.push(email.value);
                if (!window.confirm(confirmation.join('\n'))) return;
                params.email = email.value;
                params.request_key = typeof crypto.randomUUID === 'function' ? crypto.randomUUID()
                    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                        var r = crypto.getRandomValues(new Uint8Array(1))[0] & 15;
                        return (c === 'x' ? r : (r & 3) | 8).toString(16);
                    });
                attempted.add(selected);
            }
            toggle(true);
            status.classList.remove('is-error');
            status.textContent = labels.preparing;
            var fallback = mailing ? labels.unconfirmed : labels.offline;
            try {
                var response = await fetch(pcFolioDocuments.ajaxUrl, {method: 'POST', credentials: 'same-origin',
                    body: requestBody('pc_folio_customer_invoice', params)});
                var mime = (response.headers.get('content-type') || '').split(';')[0];
                var pdf = selected === 'expense_pdf';
                if (!mailing && response.ok && mime === (pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')) {
                    var blob = await response.blob();
                    if (!blob.size) throw new Error();
                    var link = documentNode('a');
                    link.href = URL.createObjectURL(blob);
                    link.download = combined ? 'combined-invoice.xlsx' : (selected === 'invoice_xlsx' ? 'invoice-' : 'expense-') +
                        documentNumber(doc).replace(/[^\p{L}\d._-]/gu, '_') + (pdf ? '.pdf' : '.xlsx');
                    document.body.append(link);
                    link.click();
                    link.remove();
                    setTimeout(function () { URL.revokeObjectURL(link.href); }, 60000);
                    status.textContent = labels.downloaded;
                    return;
                }
                var payload = await response.json();
                var result = payload.success ? payload.data.result : payload.data;
                if (result && result.history) showHistory(result.history);
                if (!response.ok || !payload.success || !mailing || !result.accepted) {
                    if (result && result.message) {
                        fallback = result.message;
                        // Release only explicit server rejections. An ambiguous response needs a history check.
                        if (mailing && result.message !== labels.unconfirmed) attempted.delete(selected);
                    }
                    throw new Error();
                }
                status.textContent = labels.accepted;
            } catch (error) {
                status.classList.add('is-error');
                status.textContent = fallback;
            } finally {
                toggle(false);
            }
        }
        download.addEventListener('click', function () { run('download'); });
        files.addEventListener('submit', function (event) { event.preventDefault(); run('email'); });
        actions.append(download, emailLabel, send);
        if (!combined) files.append(options);
        files.append(hint, actions);
        section.append(files, status, history);
    }

    function renderDetail(result) {
        var folioDocument = result.document || {};
        detailContent.replaceChildren();
        detailTitle.textContent = (labels.types[folioDocument.documentType] || text(folioDocument.documentType)) + ' ' + documentNumber(folioDocument);
        renderInvoiceActions(folioDocument, result.export);
        if (managerMode && pcFolioDocuments.approvalUrl && folioDocument.documentType === 'ACCOUNT' && !folioDocument.returnDocument) {
            var approval = documentNode('a', 'button');
            var approvalUrl = new URL(pcFolioDocuments.approvalUrl, window.location.href);
            approvalUrl.searchParams.set('document_type', 'ACCOUNT');
            approvalUrl.searchParams.set('document_id', String(folioDocument.documentId));
            approval.href = approvalUrl.toString();
            approval.textContent = pcFolioDocuments.approvalLabel;
            detailContent.appendChild(approval);
        }

        var headerData = {
            documentTypeLabel: labels.types[folioDocument.documentType] || text(folioDocument.documentType),
            documentNumber: folioDocument.documentNumber,
            documentNumberSuffix: folioDocument.documentNumberSuffix,
            documentDate: folioDocument.documentDate,
            totalAmount: folioDocument.totalAmount,
            operationKind: folioDocument.operationKind,
            information: information(folioDocument)
        };
        if (folioDocument.documentType !== 'PAYMENT') {
            headerData.warehouseLabel = folioDocument.warehouseLabel;
            headerData.accounted = folioDocument.accounted;
            headerData.nonCash = folioDocument.nonCash;
            headerData.returnDocument = folioDocument.returnDocument;
        }
        var header = renderKeyValues(root.dataset.requisitesLabel, headerData, [
            'documentTypeLabel', 'documentNumber', 'documentNumberSuffix', 'documentDate', 'totalAmount',
            'warehouseLabel', 'operationKind', 'accounted', 'nonCash', 'returnDocument', 'information'
        ]);
        if (header) detailContent.appendChild(header);

        var requisites = folioDocument.documentRequisites || result.documentRequisites;
        var requisitesBlock = renderKeyValues(root.dataset.additionalLabel, requisites);
        if (requisitesBlock) detailContent.appendChild(requisitesBlock);

        var paymentRequisites = folioDocument.paymentRequisites || result.paymentRequisites;
        if (folioDocument.documentType === 'ACCOUNT' || folioDocument.documentType === 'PAYMENT') {
            var paymentBlock = renderKeyValues(root.dataset.paymentRequisitesLabel, paymentRequisites);
            if (paymentBlock) {
                detailContent.appendChild(paymentBlock);
            } else if (folioDocument.documentType === 'ACCOUNT') {
                var paymentEmpty = documentNode('section', 'pc-folio-documents__detail-section pc-folio-documents__payment-requisites');
                var paymentHeading = documentNode('h4');
                var paymentText = documentNode('p');
                paymentHeading.textContent = root.dataset.paymentRequisitesLabel;
                paymentText.textContent = root.dataset.paymentRequisitesEmpty;
                paymentEmpty.append(paymentHeading, paymentText);
                detailContent.appendChild(paymentEmpty);
            }
        }

        var items = renderDataTable(root.dataset.itemsLabel, folioDocument.items || result.items, [
            { key: 'lineNumber', label: root.dataset.lineLabel },
            { key: 'sku', label: root.dataset.skuLabel },
            { key: 'name', label: root.dataset.nameLabel, render: function (value, item) { return productLink(item, text(value)); } },
            { key: 'warehouseLabel', label: labels.fields.warehouseLabel },
            { key: 'requestedQuantity', label: root.dataset.requestedQuantityLabel, className: 'is-money' },
            { key: 'quantity', label: root.dataset.quantityLabel, className: 'is-money' },
            { key: 'price', label: root.dataset.priceLabel, className: 'is-money', format: function (value) { return moneyText(value); } },
            { key: 'amount', label: root.dataset.amountLabel, className: 'is-money', format: function (value) { return moneyText(value); } },
            { key: 'repeatable', label: root.dataset.repeatableLabel }
        ]);
        if (items) detailContent.appendChild(items);

        var linked = renderDataTable(root.dataset.paymentsLabel, folioDocument.linkedPayments || result.linkedPayments, [
            { key: 'documentNumber', label: labels.fields.documentNumber },
            { key: 'documentDate', label: labels.fields.documentDate, format: function (value) { return dateText(value); } },
            { key: 'amount', label: root.dataset.amountLabel, className: 'is-money', format: function (value) { return moneyText(value); } },
            { key: 'note', label: root.dataset.noteLabel }
        ]);
        if (linked) detailContent.appendChild(linked);

        var allocations = renderDataTable(root.dataset.allocationsLabel, folioDocument.allocations || result.allocations, [
            { key: 'documentNumber', label: labels.fields.documentNumber },
            { key: 'documentType', label: root.dataset.typeLabel, format: function (value) { return labels.types[value] || text(value); } },
            { key: 'amount', label: root.dataset.amountLabel, className: 'is-money', format: function (value) { return moneyText(value); } },
            { key: 'note', label: root.dataset.noteLabel }
        ]);
        if (allocations) detailContent.appendChild(allocations);

        var repeatOrder = folioDocument.repeatOrder || result.repeatOrder || {};
        var repeatSection = documentNode('section', 'pc-folio-documents__detail-section pc-folio-documents__repeat');
        if (repeatOrder.allowed === true) {
            var repeatHeading = documentNode('h4');
            repeatHeading.textContent = root.dataset.repeatItemsLabel;
            repeatSection.appendChild(repeatHeading);
            var repeatNotice = documentNode('p');
            repeatNotice.textContent = root.dataset.repeatNotice;
            repeatSection.appendChild(repeatNotice);
            var selectionHelp = documentNode('p');
            selectionHelp.textContent = labels.selectionHelp;
            repeatSection.appendChild(selectionHelp);
            var repeatItems = renderDataTable('', repeatOrder.items, [
                { key: '_selected', label: root.dataset.selectLabel, render: function (value, item, rowIndex) {
                    var checkbox = documentNode('input');
                    checkbox.type = 'checkbox';
                    checkbox.checked = !!(item.woo && item.woo.found);
                    checkbox.disabled = !checkbox.checked;
                    checkbox.setAttribute('data-repeat-index', String(rowIndex));
                    return checkbox;
                } },
                { key: 'sku', label: root.dataset.skuLabel },
                { key: 'name', label: root.dataset.productLabel, render: function (value, item) { return productLink(item, text(value)); } },
                { key: 'quantity', label: root.dataset.quantityLabel, className: 'is-money' },
                { key: 'historicalPrice', label: root.dataset.historicalPriceLabel, className: 'is-money', format: function (value) { return moneyText(value); } },
                { key: '_stock', label: root.dataset.currentStockLabel, format: function (value, item) { return stockText(item); } }
            ]);
            if (repeatItems) repeatSection.appendChild(repeatItems);
            var selectAllLabel = documentNode('label', 'pc-folio-documents__select-all');
            var selectAll = documentNode('input');
            selectAll.type = 'checkbox';
            selectAll.checked = !!repeatSection.querySelector('[data-repeat-index]:not(:disabled)');
            selectAll.disabled = !selectAll.checked;
            selectAll.setAttribute('data-repeat-select-all', '');
            var selectAllText = documentNode('span');
            selectAllText.textContent = ' ' + labels.selectAll;
            selectAllLabel.append(selectAll, selectAllText);
            repeatSection.appendChild(selectAllLabel);
            var repeatActions = documentNode('div', 'pc-folio-documents__repeat-actions');
            var cartButton = documentNode('button', 'button alt');
            var draftButton = documentNode('button', 'button');
            cartButton.type = draftButton.type = 'button';
            cartButton.textContent = root.dataset.addCartLabel;
            draftButton.textContent = root.dataset.addDraftLabel;
            cartButton.dataset.repeatTarget = 'cart';
            draftButton.dataset.repeatTarget = 'draft';
            cartButton.dataset.documentType = draftButton.dataset.documentType = folioDocument.documentType;
            cartButton.dataset.documentId = draftButton.dataset.documentId = folioDocument.documentId;
            if (!managerMode) repeatActions.append(cartButton);
            repeatActions.append(draftButton);
            repeatSection.appendChild(repeatActions);
            repeatSection.appendChild(documentNode('div', 'pc-folio-documents__repeat-result'));
        } else {
            var reason = documentNode('p');
            reason.textContent = labels.repeatReasons[repeatOrder.reason] || text(repeatOrder.reason) || root.dataset.repeatUnavailable;
            repeatSection.appendChild(reason);
        }
        detailContent.appendChild(repeatSection);
        detailBox.hidden = false;
        detailBox.scrollIntoView({ behavior: 'smooth', block: 'start' });
        setStatus('', '');
    }

    function selectedRepeatIndexes(section) {
        return Array.prototype.slice.call(section.querySelectorAll('[data-repeat-index]:checked')).map(function (checkbox) {
            return Number(checkbox.getAttribute('data-repeat-index'));
        }).filter(Number.isInteger);
    }

    function repeatResult(section, result) {
        var box = section.querySelector('.pc-folio-documents__repeat-result');
        box.replaceChildren();
        var message = documentNode('p');
        message.textContent = result.target === 'draft' ? labels.draftSuccess : labels.cartSuccess;
        box.appendChild(message);
        if (Array.isArray(result.skipped) && result.skipped.length) {
            var warning = documentNode('p', 'is-warning');
            warning.textContent = labels.partialSuccess;
            var list = documentNode('ul');
            result.skipped.forEach(function (item) {
                var row = documentNode('li');
                row.textContent = (item.sku ? item.sku + ': ' : '') + text(item.message);
                list.appendChild(row);
            });
            box.append(warning, list);
        }
        if (result.url) {
            var link = documentNode('a', 'button');
            link.href = result.url;
            link.textContent = result.target === 'draft' ? root.dataset.openDraftLabel : root.dataset.openCartLabel;
            box.appendChild(link);
        }
    }

    function repeatError(section, error) {
        var box = section.querySelector('.pc-folio-documents__repeat-result');
        box.replaceChildren();
        var message = documentNode('p', 'is-warning');
        message.textContent = error.message || labels.requestFailed;
        box.appendChild(message);
        var skipped = error.data && Array.isArray(error.data.skipped) ? error.data.skipped : [];
        if (skipped.length) {
            var list = documentNode('ul');
            skipped.forEach(function (item) {
                var row = documentNode('li');
                row.textContent = (item.sku ? item.sku + ': ' : '') + text(item.message);
                list.appendChild(row);
            });
            box.appendChild(list);
        }
    }

    function runRepeatAction(button) {
        var section = button.closest('.pc-folio-documents__repeat');
        var indexes = selectedRepeatIndexes(section);
        if (!indexes.length) {
            setStatus(labels.selectItems, 'error');
            return;
        }
        var buttons = section.querySelectorAll('[data-repeat-target]');
        buttons.forEach(function (item) { item.disabled = true; });
        setStatus(labels.loading, 'loading');
        request('pc_folio_customer_document_repeat', {
            document_type: button.dataset.documentType,
            document_id: button.dataset.documentId,
            target: button.dataset.repeatTarget,
            selected_indexes: JSON.stringify(indexes)
        })
            .then(function (result) {
                repeatResult(section, result);
                setStatus('', '');
            })
            .catch(function (error) {
                repeatError(section, error);
                setStatus(error.message || labels.requestFailed, 'error');
            })
            .finally(function () {
                buttons.forEach(function (item) { item.disabled = false; });
            });
    }

    function loadDetail(type, id) {
        if (detailController) detailController.abort();
        detailController = new AbortController();
        detailBox.hidden = true;
        setStatus(labels.detailsLoading, 'loading');
        request('pc_folio_customer_document_detail', { document_type: type, document_id: id }, detailController.signal)
            .then(renderDetail)
            .catch(function (error) {
                if (error.name !== 'AbortError') setStatus(error.message || labels.requestFailed, 'error');
            });
    }

    function closeDetail() {
        if (detailController) detailController.abort();
        detailBox.hidden = true;
        detailContent.replaceChildren();
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!fileBusy) loadList(true);
    });
    rowsBox.addEventListener('click', function (event) {
        var button = event.target.closest('[data-document-view]');
        if (button) loadDetail(button.dataset.documentType, button.dataset.documentId);
    });
    prevButton.addEventListener('click', function () {
        if (pageIndex > 0) {
            pageIndex -= 1;
            loadList(false);
        }
    });
    nextButton.addEventListener('click', function () {
        if (!hasMore || !nextCursor) return;
        pageIndex += 1;
        cursors[pageIndex] = nextCursor;
        loadList(false);
    });
    closeDetailButton.addEventListener('click', closeDetail);
    detailContent.addEventListener('click', function (event) {
        var selectAll = event.target.closest('[data-repeat-select-all]');
        if (selectAll) {
            var repeatSection = selectAll.closest('.pc-folio-documents__repeat');
            repeatSection.querySelectorAll('[data-repeat-index]:not(:disabled)').forEach(function (checkbox) {
                checkbox.checked = selectAll.checked;
            });
            return;
        }
        var button = event.target.closest('[data-repeat-target]');
        if (button) runRepeatAction(button);
    });

    loadList(true);
}());
