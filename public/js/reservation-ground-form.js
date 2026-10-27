/*
 * S-07-U1 ground transport form enhancements. The native form works without this file; the server stays authoritative.
 * - shows the agency name and cash location only where they apply (hidden values are still discarded by the server);
 * - searches active suppliers in place (debounced, AbortController and a request token so a stale answer never wins);
 * - previews sale minus cost as exact BigInt thousandths and asks for the loss confirmation only when it is negative;
 * - adds repeated native file batches (files stay optional), and prevents a double submit until a back/forward restore.
 * Text is set with textContent only; files are never copied between inputs.
 */
(function (root) {
    'use strict';

    var MONEY = /^(0|[1-9][0-9]{0,14})(?:\.([0-9]{1,3}))?$/;

    /**
     * Native requirement per party control: the agency name only for an agency, the cash location only for cash, the
     * customer name required only for a cash customer (an agency may keep its own customer name). A hidden control is
     * disabled, so it is neither required nor posted, but keeps its value for when it is shown again.
     */
    function rules(customerType, paymentStatus) {
        var agent = customerType === 'agent_representative';
        var cash = paymentStatus === 'cash_payment';
        return {
            agent: { shown: agent, required: agent },
            cash: { shown: cash, required: cash },
            customer: { shown: true, required: customerType === 'cash_customer' }
        };
    }

    /** Exact thousandths of a GroundInput amount, or null for anything else (negative, exponent, extra decimals). */
    function thousandths(raw) {
        var match = MONEY.exec(String(raw));
        if (!match || match[0] !== raw || typeof BigInt !== 'function') {
            return null;
        }
        return BigInt(match[1]) * BigInt(1000) + BigInt((match[2] || '').padEnd(3, '0'));
    }

    function decimal(value) {
        var negative = value < BigInt(0);
        var absolute = negative ? -value : value;
        return (negative ? '-' : '') + (absolute / BigInt(1000)).toString() + '.' + (absolute % BigInt(1000)).toString().padStart(3, '0');
    }

    /** Sale minus cost: {issue} while incomplete or malformed, otherwise {amount, text, loss}. */
    function preview(sale, cost, currency) {
        var raws = [sale, cost];
        if (raws.some(function (raw) { return raw !== '' && thousandths(raw) === null; })) {
            return { issue: 'money' };
        }
        if (raws.some(function (raw) { return raw === ''; })) {
            return { issue: 'incomplete' };
        }
        // A loss is known from the amounts alone, so the confirmation never waits for the currency.
        var amount = thousandths(sale) - thousandths(cost);
        var suffix = currency === '' ? '' : ' ' + currency;
        return { amount: amount, text: decimal(amount) + suffix, loss: amount < BigInt(0), lossText: decimal(amount < BigInt(0) ? -amount : amount) + suffix, currency: currency !== '' };
    }

    function label(item, locale) {
        return locale === 'ar' ? item.name_ar : (item.name_en || item.name_ar);
    }

    /** Replaces the result options, keeping the placeholder and the current choice so a search never drops it. */
    function renderOptions(select, items, locale) {
        var doc = select.ownerDocument;
        var keep = select.value;
        Array.prototype.slice.call(select.options).forEach(function (option) {
            if (option.value !== '' && option.value !== keep) {
                select.removeChild(option);
            }
        });
        items.forEach(function (item) {
            if (String(item.id) === keep) {
                return;
            }
            var option = doc.createElement('option');
            option.value = String(item.id);
            option.textContent = label(item, locale);
            select.appendChild(option);
        });
    }

    function format(template, values) {
        return String(template).replace(/:(\w+)/g, function (match, name) {
            return Object.prototype.hasOwnProperty.call(values, name) ? String(values[name]) : match;
        });
    }

    /** The in-place lookup: each call aborts the previous request and only the latest token may update the list. */
    function createLookup(options) {
        var token = 0;
        var controller = null;
        var messages = options.messages;
        return function (raw, page) {
            var q = String(raw).trim();
            page = Number.isInteger(page) && page > 0 ? page : 1;
            token += 1;
            var mine = token;
            if (controller) {
                controller.abort();
                controller = null;
            }
            options.pages(null);
            if (q.length === 1) {
                options.status(messages.short);
                return Promise.resolve('short');
            }
            controller = typeof AbortController === 'function' ? new AbortController() : null;
            options.status(messages.loading);
            var url = options.url + (options.url.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q) + '&page=' + page;
            return options.fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller ? controller.signal : undefined })
                .then(function (response) {
                    return response.json().then(function (body) { return { status: response.status, body: body }; });
                })
                .then(function (result) {
                    if (mine !== token) {
                        return 'stale';
                    }
                    if (result.status === 401) {
                        options.status(messages.session);
                        return 'session';
                    }
                    if (result.status !== 200 || !Array.isArray(result.body.items)) {
                        options.status(messages.failed);
                        return 'failed';
                    }
                    options.render(result.body.items);
                    options.pages(result.body);
                    options.status(result.body.items.length === 0 ? messages.empty : format(messages.results, { count: result.body.items.length }));
                    return 'ok';
                })
                .catch(function (error) {
                    if (mine !== token || (error && error.name === 'AbortError')) {
                        return 'stale';
                    }
                    options.status(messages.failed);
                    return 'failed';
                });
        };
    }

    /** Repeated native batches: each "add files" creates another multiple file input with the same attachments[] name. */
    function initBatches(doc, form) {
        var box = form.querySelector('[data-ground-batches]');
        var add = form.querySelector('[data-ground-add-files]');
        var status = form.querySelector('[data-ground-files-status]');
        var data = box.dataset;
        var max = Number(data.max);
        var serial = 1;
        var inputs = function () { return box.querySelectorAll('[data-ground-files]'); };
        var refresh = function () {
            var total = 0;
            var last = null;
            inputs().forEach(function (input) {
                var count = input.files ? input.files.length : 0;
                total += count;
                if (count > 0) {
                    last = input;
                }
                input.setCustomValidity('');
            });
            if (total > max) {
                (last || inputs()[0]).setCustomValidity(data.messageTooMany);
                status.textContent = data.messageTooMany;
            } else {
                status.textContent = total > 0 ? format(data.messageSelected, { count: total }) : '';
            }
            return total;
        };
        var removeButton = function (batch, number) {
            var button = doc.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-outline-secondary';
            button.setAttribute('data-ground-remove-batch', '');
            button.textContent = format(data.labelRemove, { number: number });
            button.addEventListener('click', function () {
                if (inputs().length > 1) {
                    box.removeChild(batch);
                } else {
                    batch.querySelector('[data-ground-files]').value = '';
                }
                refresh();
                add.focus();
            });
            batch.appendChild(button);
        };
        var first = box.querySelector('[data-ground-batch]');
        removeButton(first, 1);
        add.hidden = false;
        add.addEventListener('click', function () {
            serial += 1;
            var template = first.querySelector('[data-ground-files]');
            var batch = doc.createElement('div');
            batch.className = 'ticket-batch';
            batch.setAttribute('data-ground-batch', '');
            var caption = doc.createElement('label');
            caption.className = 'form-label';
            caption.htmlFor = 'ground-attachments-' + serial;
            caption.textContent = format(data.labelBatch, { number: serial });
            var input = doc.createElement('input');
            input.type = 'file';
            input.name = 'attachments[]';
            input.multiple = true;
            input.id = 'ground-attachments-' + serial;
            input.className = 'form-control';
            input.accept = template.accept;
            input.setAttribute('data-ground-files', '');
            input.setAttribute('aria-describedby', 'ground-files-help ground-files-status');
            input.addEventListener('change', refresh);
            batch.appendChild(caption);
            batch.appendChild(input);
            removeButton(batch, serial);
            box.appendChild(batch);
            refresh();
            input.focus();
        });
        inputs().forEach(function (input) { input.addEventListener('change', refresh); });
        refresh();
        return refresh;
    }

    /** The loss preview and confirmation. A changed amount or currency clears an earlier confirmation. */
    function initFinance(doc, form) {
        var box = form.querySelector('[data-ground-finance]');
        var read = function (name) { return form.querySelector('[name="' + name + '"]').value; };
        var result = box.querySelector('[data-ground-result]');
        var hint = box.querySelector('[data-ground-hint]');
        var loss = box.querySelector('[data-ground-loss]');
        var lossText = box.querySelector('[data-ground-loss-text]');
        var confirmation = box.querySelector('[data-ground-confirmation]');
        var checkbox = box.querySelector('[data-ground-loss-confirmed]');
        var figure = function (target, text) {
            target.textContent = '';
            var bdi = doc.createElement('bdi');
            bdi.setAttribute('dir', 'ltr');
            bdi.textContent = text;
            target.appendChild(bdi);
        };
        var update = function () {
            ['total_sale_amount', 'total_cost_amount'].forEach(function (name) {
                var raw = read(name);
                form.querySelector('[name="' + name + '"]').setCustomValidity(raw !== '' && thousandths(raw) === null ? box.dataset.messageMoney : '');
            });
            var outcome = preview(read('total_sale_amount'), read('total_cost_amount'), read('currency'));
            if (outcome.issue) {
                result.textContent = '—';
                hint.textContent = outcome.issue === 'money' ? box.dataset.messageMoney : box.dataset.messageIncomplete;
            } else {
                figure(result, outcome.text);
                hint.textContent = outcome.currency ? '' : box.dataset.messageIncomplete;
            }
            var negative = !outcome.issue && outcome.loss;
            result.classList.toggle('text-danger-emphasis', negative);
            loss.hidden = !negative;
            lossText.textContent = '';
            if (negative) {
                var parts = String(lossText.dataset.template).split(':amount');
                lossText.appendChild(doc.createTextNode(parts[0]));
                figure(lossText.appendChild(doc.createElement('span')), outcome.lossText);
                lossText.appendChild(doc.createTextNode(parts.slice(1).join(':amount')));
            }
            confirmation.hidden = !negative;
            checkbox.disabled = !negative;
            checkbox.required = negative;
        };
        var snapshot = function () { return [read('total_sale_amount'), read('total_cost_amount'), read('currency')].join('\u0000'); };
        var last = snapshot();
        box.querySelectorAll('[data-ground-amount]').forEach(function (control) {
            ['input', 'change'].forEach(function (type) {
                control.addEventListener(type, function () {
                    var next = snapshot();
                    if (next !== last) {
                        checkbox.checked = false;
                    }
                    last = next;
                    update();
                });
            });
        });
        update();
        return update;
    }

    function init(doc, win) {
        var form = doc.querySelector('[data-ground-form]');
        if (!form) {
            return null;
        }
        var customer = form.querySelector('[data-ground-customer-type]');
        var payment = form.querySelector('[data-ground-payment-status]');
        var groups = {
            agent: form.querySelector('[data-ground-when="agent"]'),
            cash: form.querySelector('[data-ground-when="cash"]'),
            customer: form.querySelector('[data-ground-when="customer"]')
        };
        var sync = function () {
            var current = rules(customer.value, payment.value);
            Object.keys(groups).forEach(function (name) {
                var control = groups[name].querySelector('[data-ground-control]');
                groups[name].hidden = !current[name].shown;
                control.disabled = !current[name].shown;
                control.required = current[name].shown && current[name].required;
            });
        };
        customer.addEventListener('change', sync);
        payment.addEventListener('change', sync);
        sync();

        var picker = form.querySelector('[data-ground-supplier]');
        var input = picker.querySelector('[data-ground-supplier-q]');
        var select = picker.querySelector('[data-ground-supplier-select]');
        var status = picker.querySelector('[data-ground-supplier-status]');
        var data = picker.dataset;
        var pages = picker.querySelector('[data-ground-supplier-pages]');
        var previous = picker.querySelector('[data-ground-supplier-prev]');
        var next = picker.querySelector('[data-ground-supplier-next]');
        var fallbackPages = picker.querySelector('[data-ground-supplier-nojs-pages]');
        picker.querySelector('[data-ground-nojs-warning]').hidden = true;
        if (fallbackPages) { fallbackPages.hidden = true; }
        var currentPage = 1;
        var currentQuery = input.value;
        var timer = null;
        var lookup = createLookup({
            url: data.optionsUrl,
            fetch: win.fetch.bind(win),
            messages: { loading: data.messageLoading, empty: data.messageEmpty, short: data.messageShort, failed: data.messageFailed, results: data.messageResults, session: data.messageSession },
            status: function (text) { status.textContent = text; },
            render: function (items) { renderOptions(select, items, data.locale); },
            pages: function (body) {
                previous.disabled = !body || body.page <= 1;
                next.disabled = !body || body.page >= body.last_page;
                if (body) {
                    currentPage = body.page;
                    pages.hidden = body.last_page <= 1;
                }
            }
        });
        var searchPage = function (page) {
            win.clearTimeout(timer);
            currentQuery = input.value;
            return lookup(currentQuery, page);
        };
        previous.addEventListener('click', function () { searchPage(input.value === currentQuery ? currentPage - 1 : 1); });
        next.addEventListener('click', function () { searchPage(input.value === currentQuery ? currentPage + 1 : 1); });
        input.addEventListener('input', function () {
            win.clearTimeout(timer);
            timer = win.setTimeout(function () { searchPage(1); }, 300);
        });
        doc.getElementById('ground-supplier-search').addEventListener('submit', function (event) {
            event.preventDefault();
            searchPage(1);
        });

        var refreshFiles = initBatches(doc, form);
        var refreshFinance = initFinance(doc, form);

        var submit = form.querySelector('[data-ground-submit]');
        var original = Array.prototype.map.call(submit.childNodes, function (node) { return node.cloneNode(true); });
        var reset = function () {
            delete form.dataset.submitting;
            submit.removeAttribute('aria-disabled');
            submit.replaceChildren.apply(submit, original.map(function (node) { return node.cloneNode(true); }));
        };
        form.addEventListener('submit', function (event) {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }
            form.dataset.submitting = '1';
            submit.setAttribute('aria-disabled', 'true');
            submit.textContent = form.dataset.saving;
        });
        // A page restored from the back/forward cache must be submittable again; the server key still prevents duplicates.
        win.addEventListener('pageshow', function () {
            reset();
            sync();
            refreshFiles();
            refreshFinance();
        });

        var summary = doc.getElementById('ground-error-summary') || doc.getElementById('ground-outcome');
        if (summary) { summary.focus(); }

        return { sync: sync, refreshFiles: refreshFiles, refreshFinance: refreshFinance, reset: reset };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { rules: rules, thousandths: thousandths, preview: preview, renderOptions: renderOptions, createLookup: createLookup, format: format, init: init };
    } else if (root.document) {
        if (root.document.readyState === 'loading') {
            root.document.addEventListener('DOMContentLoaded', function () { init(root.document, root); });
        } else {
            init(root.document, root);
        }
    }
}(typeof window !== 'undefined' ? window : globalThis));
