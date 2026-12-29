/*
 * RES-PAY-28 cash receipt method and transfer channel on the ticket and ground forms, as on a Visa request. The native form works
 * without this file (every location group stays listed); the server stays authoritative.
 * - the method opens after a cash location and lists only that location's methods; the channel opens only for a transfer;
 * - a hidden control is disabled, so it is neither required nor posted, but keeps its value for when it is shown again;
 * - a control the server marked invalid stays shown until the payment, location or method changes, so its error is never hidden;
 * - a ticket saved before methods were recorded may keep an empty method while it stays cash at its saved location.
 */
(function (root) {
    'use strict';

    var CASH = 'cash_payment';

    /** Which detail controls apply and which are required, from the current payment, location and method. */
    function rules(payment, location, method, legacyLocation) {
        var place = payment === CASH ? location : '';
        var transfer = place !== '' && method === 'transfer';
        return {
            place: place,
            method: { shown: place !== '', required: place !== '' && place !== legacyLocation },
            channel: { shown: transfer, required: transfer }
        };
    }

    /** The options the server drew per location (one optgroup data-location each), kept to rebuild a narrowed list. */
    function catalog(select) {
        var groups = {};
        Array.prototype.forEach.call(select.querySelectorAll('optgroup[data-location]'), function (group) {
            groups[group.getAttribute('data-location')] = Array.prototype.map.call(group.children, function (option) {
                return [option.value, option.textContent];
            });
        });
        var blank = Array.prototype.filter.call(select.options, function (option) { return option.value === ''; })[0] || null;
        return { groups: groups, blank: blank, place: null };
    }

    /** Hidden or disabled options are not reliably hidden in every native select, so the list is rebuilt for one location. */
    function narrow(doc, select, list, place) {
        if (list.place === place) {
            return;
        }
        var current = select.value;
        var options = (list.groups[place] || []).map(function (pair) {
            var option = doc.createElement('option');
            option.value = pair[0];
            option.textContent = pair[1];
            return option;
        });
        select.replaceChildren.apply(select, (list.blank ? [list.blank] : []).concat(options));
        // A value of another location is not kept selected where it does not apply.
        select.value = options.some(function (option) { return option.value === current; }) ? current : '';
        list.place = place;
    }

    function init(doc, win) {
        var methodCell = doc.querySelector('[data-payment-method]');
        var channelCell = doc.querySelector('[data-payment-channel]');
        if (!methodCell || !channelCell) {
            return null;
        }
        var payment = doc.getElementById(methodCell.getAttribute('data-payment-for'));
        var location = doc.getElementById(methodCell.getAttribute('data-location-for'));
        var method = methodCell.querySelector('select');
        var channel = channelCell.querySelector('select');
        if (!payment || !location || !method || !channel) {
            return null;
        }
        var legacyLocation = methodCell.getAttribute('data-legacy-location') || null;
        var keepMethod = method.getAttribute('aria-invalid') === 'true';
        var keepChannel = channel.getAttribute('aria-invalid') === 'true';
        var methods = catalog(method);
        var channels = catalog(channel);
        var apply = function (cell, control, rule, keep) {
            var shown = rule.shown || keep;
            cell.hidden = !shown;
            control.disabled = !shown;
            control.required = rule.required;
        };
        var sync = function () {
            var place = rules(payment.value, location.value, '', legacyLocation).place;
            if (place !== '') {
                narrow(doc, method, methods, place);
                narrow(doc, channel, channels, place);
            }
            var current = rules(payment.value, location.value, method.value, legacyLocation);
            apply(methodCell, method, current.method, keepMethod);
            apply(channelCell, channel, current.channel, keepChannel);
        };
        var reset = function () {
            keepMethod = false;
            keepChannel = false;
            sync();
        };
        payment.addEventListener('change', reset);
        location.addEventListener('change', reset);
        method.addEventListener('change', function () {
            keepChannel = false;
            sync();
        });
        win.addEventListener('pageshow', sync);
        sync();
        return sync;
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { rules: rules, init: init };
    } else if (root.document) {
        if (root.document.readyState === 'loading') {
            root.document.addEventListener('DOMContentLoaded', function () { init(root.document, root); });
        } else {
            init(root.document, root);
        }
    }
}(typeof window !== 'undefined' ? window : globalThis));
