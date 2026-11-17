/*
 * TKT-PDF-INTAKE: optional reading of a ticket PDF on the create form. Without this file the section stays hidden and the form
 * works as before. The PDF goes to the read endpoint only; the answer is shown as suggestions, and only ticked rows are filled:
 * empty fields are ticked by default except the departure time, which always requires confirmation. A different value requires explicit replacement, and a
 * field edited after the preview is left alone. Nothing is submitted, saved or sent here. Text is set with textContent only.
 */
(function (root) {
    'use strict';

    /** The suggested fields and the create form controls they may fill; nothing else is ever written. */
    var CONTROLS = {
        pnr: 'ticket-pnr', booking_reference: 'ticket-booking-reference', passenger_name: 'ticket-passenger-name', flight_datetime: 'ticket-flight-datetime'
    };

    function format(template, values) {
        return String(template).replace(/:(\w+)/g, function (match, name) {
            return Object.prototype.hasOwnProperty.call(values, name) ? String(values[name]) : match;
        });
    }

    /** One row per known suggested field: fill when empty (ticked), replace on request (unticked), or nothing when equal. */
    function plan(fields, current) {
        return (Array.isArray(fields) ? fields : []).filter(function (item) {
            return item && Object.prototype.hasOwnProperty.call(CONTROLS, item.field) && typeof item.value === 'string' && item.value !== '';
        }).map(function (item) {
            var now = String(current(item.field) || '');
            var state = now.trim() === '' ? 'fill' : (now.trim() === item.value ? 'same' : 'replace');
            return { field: item.field, label: String(item.label || item.field), value: item.value, current: now, state: state, checked: state === 'fill' && item.field !== 'flight_datetime' };
        });
    }

    /** An endpoint answer as a message and lists; anything unexpected is the generic failure, never an empty success. */
    function interpret(status, body, messages) {
        var empty = { message: messages.failed, fields: [], notes: [], reminders: [] };
        if (status === 401) {
            empty.message = messages.session;
            return empty;
        }
        if ([200, 403, 422].indexOf(status) === -1 || !body || typeof body.message !== 'string') {
            return empty;
        }
        var list = function (value) { return Array.isArray(value) ? value : []; };
        return { message: body.message, fields: list(body.fields), notes: list(body.notes), reminders: list(body.reminders) };
    }

    /**
     * Writes the ticked rows into their controls, skipping any control changed since the preview, and announces each change
     * as typing would. Returns the filled controls.
     */
    function fill(rows, control, win) {
        var filled = [];
        rows.forEach(function (row) {
            var element = control(row.field);
            if (!row.checked || row.state === 'same' || !element || element.value !== row.current) {
                return;
            }
            element.value = row.value;
            if (typeof win.Event === 'function') {
                element.dispatchEvent(new win.Event('input', { bubbles: true }));
                element.dispatchEvent(new win.Event('change', { bubbles: true }));
            }
            filled.push(element);
        });
        return filled;
    }

    function init(doc, win) {
        var box = doc.querySelector('[data-ticket-pdf]');
        if (!box || !doc.querySelector('[data-ticket-form]') || typeof win.fetch !== 'function' || typeof win.FormData !== 'function') {
            return null;
        }
        var data = box.dataset;
        var form = box.querySelector('[data-ticket-pdf-form]');
        var input = box.querySelector('[data-ticket-pdf-file]');
        var button = box.querySelector('[data-ticket-pdf-read]');
        var status = box.querySelector('[data-ticket-pdf-status]');
        var preview = box.querySelector('[data-ticket-pdf-preview]');
        var body = box.querySelector('[data-ticket-pdf-rows]');
        var notes = box.querySelector('[data-ticket-pdf-notes]');
        var reminders = box.querySelector('[data-ticket-pdf-reminders]');
        var apply = box.querySelector('[data-ticket-pdf-apply]');
        var dismiss = box.querySelector('[data-ticket-pdf-dismiss]');
        var messages = { failed: data.messageFailed, session: data.messageSession };
        var control = function (field) { return doc.getElementById(CONTROLS[field]); };
        var rows = [];
        var token = 0;

        var say = function (text) { status.textContent = text || ''; };
        var items = function (target, texts) {
            target.replaceChildren();
            texts.forEach(function (text) {
                var item = doc.createElement('li');
                item.textContent = String(text);
                target.appendChild(item);
            });
        };
        var cell = function (tag, text) {
            var element = doc.createElement(tag);
            var value = doc.createElement('bdi');
            value.setAttribute('dir', 'auto');
            value.textContent = text;
            element.appendChild(value);
            return element;
        };
        var close = function () {
            rows = [];
            body.replaceChildren();
            items(notes, []);
            items(reminders, []);
            preview.hidden = true;
        };
        var render = function (result) {
            rows = plan(result.fields, function (field) { var element = control(field); return element ? element.value : ''; });
            body.replaceChildren();
            rows.forEach(function (row, index) {
                var line = doc.createElement('tr');
                var name = doc.createElement('th');
                name.setAttribute('scope', 'row');
                name.textContent = row.label;
                line.appendChild(name);
                line.appendChild(cell('td', row.value));
                line.appendChild(cell('td', row.current === '' ? data.labelEmpty : row.current));
                var use = doc.createElement('td');
                if (row.state === 'same') {
                    use.textContent = data.stateSame;
                } else {
                    var wrapper = doc.createElement('div');
                    wrapper.className = 'form-check';
                    var check = doc.createElement('input');
                    check.type = 'checkbox';
                    check.className = 'form-check-input';
                    check.id = 'ticket-pdf-use-' + index;
                    check.checked = row.checked;
                    check.setAttribute('data-ticket-pdf-use', row.field);
                    check.addEventListener('change', function () { row.checked = check.checked; });
                    var text = doc.createElement('label');
                    text.className = 'form-check-label';
                    text.htmlFor = check.id;
                    text.textContent = row.field === 'flight_datetime' ? data.confirmDeparture : (row.state === 'fill' ? data.stateFill : data.stateReplace);
                    wrapper.appendChild(check);
                    wrapper.appendChild(text);
                    use.appendChild(wrapper);
                }
                line.appendChild(use);
                body.appendChild(line);
            });
            items(notes, result.notes.map(function (note) { return note && note.message; }).filter(function (text) { return typeof text === 'string'; }));
            items(reminders, rows.length > 0 ? result.reminders : []);
            apply.hidden = rows.every(function (row) { return row.state === 'same'; });
            preview.hidden = rows.length === 0 && result.notes.length === 0;
        };

        box.hidden = false;
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var file = input.files && input.files[0];
            close();
            if (!file) {
                say(data.messageChoose);
                return Promise.resolve('choose');
            }
            token += 1;
            var mine = token;
            say(data.messageReading);
            button.disabled = true;
            return win.fetch(form.action, { method: 'POST', body: new win.FormData(form), headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (response) {
                    return response.json().catch(function () { return null; }).then(function (json) { return interpret(response.status, json, messages); });
                })
                .catch(function () { return interpret(0, null, messages); })
                .then(function (result) {
                    if (mine !== token) {
                        return 'stale';
                    }
                    button.disabled = false;
                    say(result.message);
                    render(result);
                    return 'done';
                });
        });
        apply.addEventListener('click', function () {
            var filled = fill(rows, control, win);
            close();
            say(filled.length > 0 ? format(data.messageApplied, { count: filled.length }) : data.messageAppliedNone);
            if (filled[0] && filled[0].focus) { filled[0].focus(); }
        });
        dismiss.addEventListener('click', function () {
            close();
            say('');
        });

        return { rows: function () { return rows; } };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { plan: plan, interpret: interpret, fill: fill, format: format, init: init, CONTROLS: CONTROLS };
    } else if (root.document) {
        if (root.document.readyState === 'loading') {
            root.document.addEventListener('DOMContentLoaded', function () { init(root.document, root); });
        } else {
            init(root.document, root);
        }
    }
}(typeof window !== 'undefined' ? window : globalThis));
