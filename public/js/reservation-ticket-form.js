/*
 * S-04-U2 air ticket form enhancements. The native form works without this file; the server stays authoritative.
 * - shows the agency and cash location fields only where they apply (hidden values are still discarded by the server);
 * - S-08-B: one searchable supplier chooser (WAI-ARIA combobox) from 2 characters, debounced, with AbortController and a
 *   request token so a stale answer never wins; only a chosen ID is posted and changing the text clears it;
 * - adds repeated native file batches with a shared count, and prevents a double submit until a back/forward restore.
 * Text is set with textContent only.
 */
(function (root) {
    'use strict';

    /** Which optional groups apply: the agency name for an agency customer, the cash location for a cash payment. */
    function visibility(customerType, paymentStatus) {
        return { agent: customerType === 'agent_representative', cash: paymentStatus === 'cash_payment' };
    }

    /** The same label the server renders for the chosen supplier. */
    function label(item, locale) {
        return locale === 'ar' ? item.name_ar : (item.name_en || item.name_ar);
    }

    function format(template, values) {
        return String(template).replace(/:(\w+)/g, function (match, name) {
            return Object.prototype.hasOwnProperty.call(values, name) ? String(values[name]) : match;
        });
    }

    /**
     * The in-place lookup. Each call aborts the previous request and only the latest token may update the list.
     * Returns a function taking the raw search text; its cancel() makes every pending answer stale.
     */
    function createLookup(options) {
        var token = 0;
        var controller = null;
        var messages = options.messages;
        var lookup = function (raw, page) {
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
                    options.render(result.body.items, page);
                    if (options.pages) { options.pages(result.body); }
                    options.status(result.body.items.length === 0 ? messages.empty
                        : (options.describe ? options.describe(result.body) : format(messages.results, { count: result.body.items.length })));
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
        lookup.cancel = function () {
            token += 1;
            if (controller) {
                controller.abort();
                controller = null;
            }
        };
        return lookup;
    }

    /**
     * S-08-B: the one supplier chooser. The script hides the no-JS search and select (neither is posted nor required any
     * more), shows the combobox and enables its hidden supplier_id. Typing clears the chosen ID at once; a list opens from
     * 2 characters after a 250 ms pause, and only an explicit click or Enter on a highlighted entry chooses: never the
     * first match by itself. Names are written with textContent only.
     */
    function initSupplier(doc, win, picker) {
        var combo = picker.querySelector('[data-ticket-supplier-combo]');
        var fallback = picker.querySelector('[data-ticket-supplier-fallback]');
        if (!combo || !fallback || typeof win.fetch !== 'function') {
            return null;
        }
        var input = combo.querySelector('[data-ticket-supplier-input]');
        var hidden = combo.querySelector('[data-ticket-supplier-id]');
        var list = combo.querySelector('[data-ticket-supplier-list]');
        var live = combo.querySelector('[data-ticket-supplier-live]');
        var more = combo.querySelector('[data-ticket-supplier-more]');
        var select = fallback.querySelector('[data-ticket-supplier-select]');
        var data = picker.dataset;
        var chosenLabel = hidden.value === '' ? '' : input.value;
        var items = [];
        var active = -1;
        var query = '';
        var page = 0;
        var timer = null;

        // The error summary links to the field ID, so the chooser takes it over from the fallback select.
        var fieldId = select.id;
        select.id = fieldId + '-fallback';
        input.id = fieldId;
        combo.querySelector('[data-ticket-supplier-label]').setAttribute('for', fieldId);
        select.disabled = true;
        select.required = false;
        fallback.hidden = true;
        hidden.disabled = false;
        input.required = true;
        combo.hidden = false;

        var say = function (text) { live.textContent = text || ''; };
        // A typed text without a chosen ID never submits: the browser shows why instead.
        var validity = function () { input.setCustomValidity(hidden.value === '' && input.value.trim() !== '' ? data.messageChoose : ''); };
        var close = function () {
            if (list.children[active]) { list.children[active].className = 'list-group-item list-group-item-action'; }
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        };
        var choose;
        var render = function () {
            list.replaceChildren();
            items.forEach(function (item, index) {
                var option = doc.createElement('li');
                option.id = 'ticket-supplier-option-' + index;
                option.className = 'list-group-item list-group-item-action';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', String(String(item.id) === hidden.value));
                var ar = doc.createElement('span');
                ar.className = 'd-block fw-medium';
                ar.setAttribute('lang', 'ar');
                ar.setAttribute('dir', 'rtl');
                ar.textContent = item.name_ar;
                option.appendChild(ar);
                if (item.name_en) {
                    var en = doc.createElement('span');
                    en.className = 'd-block small text-body-secondary';
                    en.setAttribute('lang', 'en');
                    en.setAttribute('dir', 'ltr');
                    en.textContent = item.name_en;
                    option.appendChild(en);
                }
                // Keep input focus on mouse down; choose on click so touch and assistive activation work too.
                option.addEventListener('mousedown', function (event) { event.preventDefault(); });
                option.addEventListener('click', function () { choose(item); });
                list.appendChild(option);
            });
            list.hidden = items.length === 0;
            input.setAttribute('aria-expanded', String(items.length > 0));
        };
        var lookup = createLookup({
            url: data.optionsUrl,
            fetch: win.fetch.bind(win),
            messages: { loading: data.messageLoading, empty: data.messageEmpty, short: data.messageShort, failed: data.messageFailed, session: data.messageSession },
            status: say,
            render: function (found, wanted) {
                items = wanted > 1 ? items.concat(found) : found.slice();
                render();
            },
            pages: function (body) {
                more.hidden = !body || body.page >= body.last_page;
                if (body) { page = body.page; }
            },
            describe: function (body) { return format(data.messageCount, { shown: items.length, total: body.total }); }
        });
        var reset = function () {
            win.clearTimeout(timer);
            timer = null;
            lookup.cancel();
            items = [];
            render();
            close();
            more.hidden = true;
        };
        choose = function (item) {
            reset();
            hidden.value = String(item.id);
            chosenLabel = label(item, data.locale);
            input.value = chosenLabel;
            validity();
            say('');
        };
        var schedule = function () {
            reset();
            var text = input.value.trim();
            if (text.length < 2) {
                say(text === '' ? '' : data.messageShort);
                return;
            }
            say('');
            timer = win.setTimeout(function () {
                timer = null;
                query = text;
                lookup(text, 1);
            }, 250);
        };
        var move = function (step) {
            if (items.length === 0) {
                return;
            }
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            var options = list.children;
            if (options[active]) { options[active].className = 'list-group-item list-group-item-action'; }
            active = active < 0 ? (step > 0 ? 0 : items.length - 1) : (active + step + items.length) % items.length;
            options[active].className = 'list-group-item list-group-item-action active';
            input.setAttribute('aria-activedescendant', options[active].id);
            if (options[active].scrollIntoView) { options[active].scrollIntoView({ block: 'nearest' }); }
        };

        input.addEventListener('input', function () {
            if (input.value !== chosenLabel && hidden.value !== '') {
                hidden.value = '';
                chosenLabel = '';
            }
            validity();
            schedule();
        });
        input.addEventListener('focus', function () {
            if (hidden.value === '' && items.length === 0 && timer === null) { schedule(); }
        });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                move(event.key === 'ArrowDown' ? 1 : -1);
            } else if (event.key === 'Enter' && !list.hidden) {
                // Enter picks the highlighted entry and never submits the ticket while the list is open.
                event.preventDefault();
                if (active >= 0) { choose(items[active]); }
            } else if (event.key === 'Escape' && !list.hidden) {
                event.preventDefault();
                close();
            }
        });
        input.addEventListener('blur', close);
        more.addEventListener('mousedown', function (event) { event.preventDefault(); });
        more.addEventListener('click', function () { lookup(query, page + 1); });
        validity();

        return { choose: function (item) { choose(item); }, value: function () { return hidden.value; } };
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
        var supplier = picker ? initSupplier(doc, win, picker) : null;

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

        return { sync: sync, refreshFiles: refreshFiles, reset: reset, supplier: supplier };
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { visibility: visibility, rules: rules, createLookup: createLookup, initSupplier: initSupplier, format: format, init: init };
    } else if (root.document) {
        if (root.document.readyState === 'loading') {
            root.document.addEventListener('DOMContentLoaded', function () { init(root.document, root); });
        } else {
            init(root.document, root);
        }
    }
}(typeof window !== 'undefined' ? window : globalThis));
