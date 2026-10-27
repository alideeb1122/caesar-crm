/*
 * S-04-U2 air ticket form enhancements. The native form works without this file; the server stays authoritative.
 * - shows the agency and cash location fields only where they apply (hidden values are still discarded by the server);
 * - searches active suppliers in place (debounced, AbortController and a request token so a stale answer never wins);
 * - adds repeated native file batches with a shared count, and prevents a double submit until a back/forward restore.
 * Text is set with textContent only.
 */
(function (root) {
    'use strict';

    /** Which optional groups apply: the agency name for an agency customer, the cash location for a cash payment. */
    function visibility(customerType, paymentStatus) {
        return { agent: customerType === 'agent_representative', cash: paymentStatus === 'cash_payment' };
    }

    function label(item, locale) {
        return locale === 'ar' ? item.name_ar : (item.name_en || item.name_ar);
    }

    /** Replaces the result options, keeping the placeholder and the current choice so a search never drops it. */
    function renderOptions(select, items, locale) {
        var doc = select.ownerDocument;
        var keep = select.value;
        var options = Array.prototype.slice.call(select.options);
        options.forEach(function (option) {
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

    /**
     * The in-place lookup. Each call aborts the previous request and only the latest token may update the list.
     * Returns a function taking the raw search text.
     */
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
            if (options.pages) { options.pages(null); }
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
                    if (options.pages) { options.pages(result.body); }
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

    /**
     * Native requirement per party control: the agency name only for an agency, the cash location only for cash, the
     * customer name required only for a cash customer (an agency may keep its own customer name). A hidden control is
     * disabled, so it is neither required nor posted, but keeps its value for when it is shown again.
     */
    function rules(customerType, paymentStatus) {
        var shown = visibility(customerType, paymentStatus);
        return {
            agent: { shown: shown.agent, required: shown.agent },
            cash: { shown: shown.cash, required: shown.cash },
            customer: { shown: true, required: customerType === 'cash_customer' }
        };
    }

    function applyRule(wrapper, rule) {
        var control = wrapper.querySelector('[data-ticket-control]');
        wrapper.hidden = !rule.shown;
        control.disabled = !rule.shown;
        control.required = rule.shown && rule.required;
    }

    /**
     * Repeated native batches: each "add files" creates another multiple file input with the same attachments[] name,
     * so earlier selections stay in their own inputs. Files are never copied between inputs or into storage.
     */
    function initBatches(doc, form) {
        var box = form.querySelector('[data-ticket-batches]');
        var add = form.querySelector('[data-ticket-add-files]');
        var status = form.querySelector('[data-ticket-files-status]');
        var data = box.dataset;
        var max = Number(data.max);
        var serial = 1;
        var inputs = function () { return box.querySelectorAll('[data-ticket-files]'); };
        // A correction keeps its saved files unless their removal box is checked; they count toward the same limit.
        var retained = form.querySelectorAll('[data-ticket-retained]');
        var refresh = function () {
            var list = inputs();
            var total = 0;
            var last = null;
            retained.forEach(function (box) {
                total += box.checked ? 0 : 1;
            });
            list.forEach(function (input) {
                var count = input.files ? input.files.length : 0;
                total += count;
                if (count > 0) {
                    last = input;
                }
                input.setCustomValidity('');
                input.required = false;
            });
            // Only an empty form needs a file: an empty first batch never blocks files chosen in a later batch.
            list[0].required = total === 0;
            if (total > max) {
                (last || list[0]).setCustomValidity(data.messageTooMany);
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
            button.setAttribute('data-ticket-remove-batch', '');
            button.textContent = format(data.labelRemove, { number: number });
            button.addEventListener('click', function () {
                var input = batch.querySelector('[data-ticket-files]');
                if (inputs().length > 1) {
                    box.removeChild(batch);
                } else {
                    input.value = '';
                }
                refresh();
                add.focus();
            });
            batch.appendChild(button);
        };
        var first = box.querySelector('[data-ticket-batch]');
        removeButton(first, 1);
        add.hidden = false;
        add.addEventListener('click', function () {
            serial += 1;
            var template = first.querySelector('[data-ticket-files]');
            var batch = doc.createElement('div');
            batch.className = 'ticket-batch';
            batch.setAttribute('data-ticket-batch', '');
            var label = doc.createElement('label');
            label.className = 'form-label';
            label.htmlFor = 'ticket-attachments-' + serial;
            label.textContent = format(data.labelBatch, { number: serial });
            var input = doc.createElement('input');
            input.type = 'file';
            input.name = 'attachments[]';
            input.multiple = true;
            input.id = 'ticket-attachments-' + serial;
            input.className = 'form-control';
            input.accept = template.accept;
            input.setAttribute('data-ticket-files', '');
            input.setAttribute('aria-describedby', 'ticket-files-help ticket-files-status');
            input.addEventListener('change', refresh);
            batch.appendChild(label);
            batch.appendChild(input);
            removeButton(batch, serial);
            box.appendChild(batch);
            refresh();
            input.focus();
        });
        inputs().forEach(function (input) { input.addEventListener('change', refresh); });
        retained.forEach(function (box) { box.addEventListener('change', refresh); });
        refresh();
        return refresh;
    }

    function init(doc, win) {
        var form = doc.querySelector('[data-ticket-form]');
        if (!form) {
            return null;
        }
        var customer = form.querySelector('[data-ticket-customer-type]');
        var payment = form.querySelector('[data-ticket-payment-status]');
        var groups = {
            agent: form.querySelector('[data-ticket-when="agent"]'),
            cash: form.querySelector('[data-ticket-when="cash"]'),
            customer: form.querySelector('[data-ticket-when="customer_name"]')
        };
        var sync = function () {
            var current = rules(customer.value, payment.value);
            Object.keys(groups).forEach(function (name) { applyRule(groups[name], current[name]); });
        };
        customer.addEventListener('change', sync);
        payment.addEventListener('change', sync);
        sync();

        var picker = form.querySelector('[data-ticket-supplier]');
        var input = picker.querySelector('[data-ticket-supplier-q]');
        var select = picker.querySelector('[data-ticket-supplier-select]');
        var status = picker.querySelector('[data-ticket-supplier-status]');
        var search = doc.getElementById('ticket-supplier-search');
        var data = picker.dataset;
        picker.querySelector('[data-ticket-nojs-warning]').hidden = true;
        var pages = picker.querySelector('[data-ticket-supplier-pages]');
        var previous = picker.querySelector('[data-ticket-supplier-prev]');
        var next = picker.querySelector('[data-ticket-supplier-next]');
        var fallbackPages = picker.querySelector('[data-ticket-supplier-nojs-pages]');
        var currentPage = 1;
        var currentQuery = input.value;
        if (fallbackPages) { fallbackPages.hidden = true; }
        var lookup = createLookup({
            url: data.optionsUrl,
            fetch: win.fetch.bind(win),
            messages: { loading: data.messageLoading, empty: data.messageEmpty, short: data.messageShort, failed: data.messageFailed, results: data.messageResults, session: data.messageSession },
            status: function (text) { status.textContent = text; },
            render: function (items) { renderOptions(select, items, data.locale); },
            pages: function (body) {
                if (!pages) { return; }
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
        if (pages) {
            previous.addEventListener('click', function () { searchPage(input.value === currentQuery ? currentPage - 1 : 1); });
            next.addEventListener('click', function () { searchPage(input.value === currentQuery ? currentPage + 1 : 1); });
        }
        var timer = null;
        input.addEventListener('input', function () {
            win.clearTimeout(timer);
            timer = win.setTimeout(function () { searchPage(1); }, 300);
        });
        search.addEventListener('submit', function (event) {
            event.preventDefault();
            win.clearTimeout(timer);
            searchPage(1);
        });

        var refreshFiles = initBatches(doc, form);

        var submit = form.querySelector('[data-ticket-submit]');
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
        });

        var errorSummary = doc.getElementById('ticket-error-summary') || doc.getElementById('ticket-outcome');
        if (errorSummary) { errorSummary.focus(); }

        return { sync: sync, refreshFiles: refreshFiles, reset: reset };
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { visibility: visibility, rules: rules, renderOptions: renderOptions, createLookup: createLookup, format: format, init: init };
    } else if (root.document) {
        if (root.document.readyState === 'loading') {
            root.document.addEventListener('DOMContentLoaded', function () { init(root.document, root); });
        } else {
            init(root.document, root);
        }
    }
}(typeof window !== 'undefined' ? window : globalThis));
