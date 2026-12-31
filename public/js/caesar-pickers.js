/*
 * V5-PICKERS-31: the purchased Vuexy picker (flatpickr skin) over every native date, datetime-local, time and month
 * control, including ones added later by page scripts. Progressive only: the original input keeps its id, name, value
 * and server format (Y-m-d, Y-m-dTH:i[:S], H:i[:S], Y-m) in local time, so forms post exactly what they did. A visible
 * text twin shows DD/MM/YYYY and 24-hour time with Latin digits and accepts typing. Without this script or flatpickr,
 * or inside [data-native-picker] and the Finance grid (Univer owns
 * its controls), the browser's native control stays untouched.
 */
(function () {
    'use strict';

    const SELECTOR = 'input[type="date"], input[type="datetime-local"], input[type="time"], input[type="month"]';
    const NATIVE = '[data-native-picker], [data-finance-workspace]';
    const pad = number => String(number).padStart(2, '0');

    /** A native value as a local Date, or null when empty or not a real calendar value of that type. */
    function parse(type, value) {
        const text = String(value ?? '');
        let match;
        if (type === 'date') match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text);
        else if (type === 'datetime-local') match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?$/.exec(text);
        else if (type === 'month') match = /^(\d{4})-(\d{2})$/.exec(text);
        else if (type === 'time') {
            match = /^(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?$/.exec(text);
            if (!match || Number(match[1]) > 23 || Number(match[2]) > 59 || Number(match[3] ?? 0) > 59) return null;
            return new Date(1970, 0, 1, Number(match[1]), Number(match[2]), Number(match[3] ?? 0));
        }
        if (!match) return null;
        const [year, month, day, hour, minute, second] = Array.from({ length: 6 }, (unused, index) => Number(match[index + 1] ?? 0));
        const date = new Date(year, month - 1, type === 'month' ? 1 : day, hour, minute, second);
        date.setFullYear(year);
        const real = year > 0 && date.getMonth() === month - 1 && (type === 'month' || date.getDate() === day) && date.getHours() === hour && date.getMinutes() === minute && date.getSeconds() === second;
        return real ? date : null;
    }

    /** Seconds are kept when the step asks for them or the value already carries them. */
    function withSeconds(type, step, value) {
        if (type !== 'datetime-local' && type !== 'time') return false;
        const number = Number(step);
        return (String(step ?? '') !== '' && Number.isFinite(number) && number > 0 && number % 60 !== 0) || /\d:\d\d:\d\d/.test(String(value ?? ''));
    }

    /** flatpickr options for one control: the server format in the input, the Caesar format on screen. */
    function options(type, attributes, locale) {
        const seconds = withSeconds(type, attributes.step, attributes.value);
        const clock = seconds ? 'H:i:S' : 'H:i';
        const step = Number(attributes.step);
        const base = {
            allowInput: true, altInput: true, disableMobile: true, monthSelectorType: 'static', time_24hr: true, locale,
            enableSeconds: seconds, minuteIncrement: Number.isFinite(step) && step >= 60 && step <= 3600 && step % 60 === 0 ? step / 60 : 1,
            defaultDate: parse(type, attributes.value),
        };
        if (type === 'time') {
            return { ...base, enableTime: true, noCalendar: true, dateFormat: clock, altFormat: clock, minTime: attributes.min || null, maxTime: attributes.max || null };
        }
        const bounds = { minDate: parse(type, attributes.min), maxDate: parse(type, attributes.max) };
        if (type === 'datetime-local') return { ...base, ...bounds, enableTime: true, dateFormat: 'Y-m-d\\TH:i' + (seconds ? ':S' : ''), altFormat: 'd/m/Y ' + clock };
        return { ...base, ...bounds, dateFormat: 'Y-m-d', altFormat: 'd/m/Y' };
    }

    /** flatpickr's locale from the page strings; flatpickr fills anything missing from its English default. */
    function locale(strings) {
        return {
            weekdays: { shorthand: strings.weekdays_short, longhand: strings.weekdays },
            months: { shorthand: strings.months, longhand: strings.months },
            firstDayOfWeek: 6, time_24hr: true, ordinal: () => '',
            yearAriaLabel: strings.year, monthAriaLabel: strings.month, hourAriaLabel: strings.hour, minuteAriaLabel: strings.minute,
        };
    }

    /** "MM/YYYY", "M/YYYY" or the native "YYYY-MM" typed into a month twin, as the native value; null when unreadable. */
    function typedMonth(text) {
        const value = String(text).trim();
        const local = /^(\d{1,2})\s*[/.-]\s*(\d{4})$/.exec(value);
        const native = /^(\d{4})-(\d{1,2})$/.exec(value);
        const [year, month] = local ? [local[2], local[1]] : native ? [native[1], native[2]] : [null, null];
        return year !== null && Number(year) > 0 && Number(month) >= 1 && Number(month) <= 12 ? year + '-' + pad(month) : null;
    }

    // Flatpickr normalises impossible typed dates (31 February becomes March). Reject before conversion.
    function typedValue(type, text, seconds = false) {
        text = text.trim();
        if (!text) return '';
        if (type === 'month') return typedMonth(text);
        if (type !== 'time') {
            const match = /^(\d{1,2})\/(\d{1,2})\/(\d{4})(?:\s+(.+))?$/.exec(text);
            if (!match || (type === 'date' && match[4])) return null;
            const day = match[3] + '-' + pad(match[2]) + '-' + pad(match[1]);
            if (!parse('date', day)) return null;
            if (type === 'date') return day;
            const clock = typedValue('time', match[4] || '', seconds);
            return clock ? day + 'T' + clock : null;
        }
        const parts = /^(\d{1,2}):(\d{2})(?::(\d{2}))?$/.exec(text);
        if (!parts || (!seconds && parts[3])) return null;
        const clock = pad(parts[1]) + ':' + parts[2] + (seconds ? ':' + (parts[3] || '00') : '');
        return parse('time', clock) ? clock : null;
    }

    const displayMonth = value => (/^(\d{4})-(\d{2})$/.test(value) ? value.slice(5) + '/' + value.slice(0, 4) : '');
    const inBounds = (value, min, max) => (!min || value >= min) && (!max || value <= max);

    if (typeof module !== 'undefined' && module.exports) module.exports = { parse, withSeconds, options, locale, typedMonth, typedValue, displayMonth, inBounds };
    if (typeof document === 'undefined') return;

    const script = document.currentScript;
    // Keep translated labels separate from serialized records on history pages.
    if (!script?.hasAttribute('data-picker-strings')) return;
    const strings = { ...script.dataset };
    for (const [key, count] of [['months', 12], ['weekdays', 7], ['weekdays_short', 7]]) {
        const labels = strings[key]?.split('|');
        if (labels?.length !== count) return; // Fall back to native controls for incomplete locales.
        strings[key] = labels;
    }
    const placeholders = { date: strings.format_date, 'datetime-local': strings.format_datetime, time: strings.format_time, month: strings.format_month };
    const valueProperty = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
    const twins = new WeakMap();

    /** The month panel: the flatpickr skin's header and arrows over a 4 x 3 grid of months, since flatpickr has none. */
    function monthPanel(input, twin) {
        const panel = document.createElement('div');
        panel.className = 'flatpickr-calendar caesar-month-calendar';
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', strings.choose_month || '');
        panel.innerHTML = '<div class="flatpickr-months"><span class="flatpickr-prev-month" role="button" tabindex="-1"></span>'
            + '<div class="flatpickr-month"><div class="flatpickr-current-month"><span class="cur-month" aria-live="polite"></span></div></div>'
            + '<span class="flatpickr-next-month" role="button" tabindex="-1"></span></div><div class="caesar-month-grid"></div>';
        const [previous, next] = panel.querySelectorAll('.flatpickr-prev-month, .flatpickr-next-month');
        // flatpickr's own arrow glyphs; the Vuexy skin places both at the inline end and mirrors them in RTL.
        const glyph = path => '<svg viewBox="0 0 17 17" aria-hidden="true"><path d="' + path + '"/></svg>';
        previous.innerHTML = glyph('M5.207 8.471l7.146 7.147-0.707 0.707-7.853-7.854 7.854-7.853 0.707 0.707-7.147 7.146z');
        next.innerHTML = glyph('M13.207 8.472l-7.854 7.854-0.707-0.707 7.146-7.146-7.146-7.148 0.707-0.707 7.854 7.854z');
        previous.setAttribute('aria-label', strings.previous_year || '');
        next.setAttribute('aria-label', strings.next_year || '');
        const title = panel.querySelector('.cur-month');
        const grid = panel.querySelector('.caesar-month-grid');
        const buttons = (strings.months || []).map((name, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'caesar-month';
            button.textContent = name;
            button.dataset.month = pad(index + 1);
            grid.append(button);
            return button;
        });
        let year = new Date().getFullYear();
        const draw = () => {
            title.textContent = String(year);
            const chosen = input.value;
            buttons.forEach(button => {
                const value = year + '-' + button.dataset.month;
                button.disabled = !inBounds(value, input.min, input.max);
                button.classList.toggle('selected', value === chosen);
                button.setAttribute('aria-pressed', String(value === chosen));
                button.tabIndex = value === chosen || (!buttons.some(other => year + '-' + other.dataset.month === chosen) && button === buttons[new Date().getMonth()]) ? 0 : -1;
            });
        };
        const outside = event => { if (!panel.contains(event.target) && event.target !== twin) close(); };
        const close = () => {
            if (!panel.classList.contains('open')) return;
            panel.classList.remove('open');
            twin.classList.remove('active');
            document.removeEventListener('pointerdown', outside, true);
            panel.remove();
        };
        const open = () => {
            if (input.disabled || input.readOnly || panel.classList.contains('open')) return;
            year = Number((input.value || '').slice(0, 4)) || new Date().getFullYear();
            draw();
            document.body.append(panel);
            panel.classList.add('open');
            twin.classList.add('active');
            const box = twin.getBoundingClientRect();
            const height = panel.offsetHeight;
            const above = box.bottom + height > window.innerHeight && box.top > height;
            panel.classList.toggle('arrowTop', !above);
            panel.classList.toggle('arrowBottom', above);
            panel.style.top = (window.scrollY + (above ? box.top - height - 2 : box.bottom + 2)) + 'px';
            const rtl = getComputedStyle(twin.parentElement || twin).direction === 'rtl';
            const left = rtl ? box.right - panel.offsetWidth : box.left;
            panel.style.left = (window.scrollX + Math.max(4, Math.min(left, document.documentElement.clientWidth - panel.offsetWidth - 4))) + 'px';
            document.addEventListener('pointerdown', outside, true);
        };
        const commit = value => {
            twin.setCustomValidity('');
            if (value === input.value) { twin.value = displayMonth(value); return; }
            input.value = value;
            twin.value = displayMonth(value);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        };
        previous.addEventListener('click', () => { year -= 1; draw(); });
        next.addEventListener('click', () => { year += 1; draw(); });
        grid.addEventListener('click', event => {
            const button = event.target.closest('.caesar-month');
            if (!button || button.disabled) return;
            commit(year + '-' + button.dataset.month);
            close();
            twin.focus();
        });
        panel.addEventListener('keydown', event => {
            const at = buttons.indexOf(document.activeElement);
            const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -3, ArrowDown: 3 }[event.key];
            if (event.key === 'Escape' || event.key === 'Tab') {
                if (event.key === 'Escape') event.preventDefault();
                close();
                twin.focus();
            } else if (event.key === 'PageUp' || event.key === 'PageDown') {
                event.preventDefault();
                year += event.key === 'PageUp' ? -1 : 1;
                draw();
            } else if (step !== undefined && at >= 0) {
                event.preventDefault();
                const rtl = getComputedStyle(panel).direction === 'rtl';
                const move = rtl && Math.abs(step) === 1 ? -step : step;
                buttons[Math.max(0, Math.min(11, at + move))].focus();
            }
        });
        twin.addEventListener('click', open);
        // Enter keeps submitting the form (the typed text commits on change first); ArrowDown opens the grid.
        twin.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                open();
                (buttons.find(button => button.tabIndex === 0) || buttons[0])?.focus();
            } else if (event.key === 'Escape' || event.key === 'Tab') close();
        });
        twin.addEventListener('change', () => {
            const typed = typedValue('month', twin.value);
            if (typed !== null && (typed === '' || inBounds(typed, input.min, input.max))) commit(typed);
            else twin.setCustomValidity(strings.invalid);
        });
        return { show: () => { twin.value = displayMonth(input.value); if (panel.classList.contains('open')) draw(); }, bounds: () => draw(), close };
    }

    /** Links the twin to the original: labels, descriptions, state, focus, resets and value writes by other scripts. */
    function pair(input, twin, control) {
        const initial = input.defaultValue;
        const labels = Array.from(input.labels || []);
        twin.addEventListener('input', () => twin.setCustomValidity(''));
        twin.autocomplete = 'off';
        // Avoid covering the calendar with the software keyboard on touch devices.
        if (window.matchMedia?.('(pointer: coarse)').matches) twin.inputMode = 'none';
        twin.classList.add('caesar-picker-input');
        twin.setAttribute('dir', input.getAttribute('dir') || 'ltr');
        twin.placeholder = input.placeholder || placeholders[input.dataset.caesarPicker] || '';
        const linked = labels.filter(label => label.htmlFor === input.id && input.id !== '');
        if (linked.length > 0) {
            twin.setAttribute('aria-labelledby', linked.map(label => label.id || (label.id = input.id + '-picker-label')).join(' '));
            linked.forEach(label => label.addEventListener('click', event => { event.preventDefault(); twin.focus(); }));
        } else if (input.hasAttribute('aria-label')) twin.setAttribute('aria-label', input.getAttribute('aria-label'));
        let opens;
        const mirror = () => {
            twin.disabled = input.disabled;
            twin.readOnly = input.readOnly;
            twin.required = input.required;
            twin.hidden = input.hidden;
            ['aria-describedby', 'aria-invalid', 'aria-required', 'title'].forEach(name => {
                if (input.hasAttribute(name)) twin.setAttribute(name, input.getAttribute(name));
                else twin.removeAttribute(name);
            });
            const own = ['caesar-picker-input', 'flatpickr-input', 'active', 'input'];
            Array.from(twin.classList).filter(name => !own.includes(name) && !input.classList.contains(name)).forEach(name => twin.classList.remove(name));
            input.classList.forEach(name => { if (name !== 'flatpickr-input') twin.classList.add(name); });
            const enabled = !input.disabled && !input.readOnly;
            if (opens !== enabled) control.state();
            opens = enabled;
        };
        mirror();
        new MutationObserver(records => {
            mirror();
            if (records.some(record => record.attributeName === 'min' || record.attributeName === 'max' || record.attributeName === 'step')) control.bounds();
        }).observe(input, { attributes: true, attributeFilter: ['disabled', 'readonly', 'required', 'hidden', 'min', 'max', 'step', 'class', 'aria-describedby', 'aria-invalid', 'aria-required', 'title'] });
        // A write from another script (a PDF prefill, a reset) shows in the twin once flatpickr's own write has settled.
        let pending = false;
        Object.defineProperty(input, 'value', {
            configurable: true,
            get: () => valueProperty.get.call(input),
            set: value => {
                valueProperty.set.call(input, value);
                if (pending) return;
                pending = true;
                queueMicrotask(() => { pending = false; control.show(); });
            },
        });
        input.focus = focusOptions => twin.focus(focusOptions);
        // A hidden input ignores form reset, and the browser empties the unnamed twin, so both are restored here.
        input.form?.addEventListener('reset', () => setTimeout(() => { twin.setCustomValidity(''); valueProperty.set.call(input, initial); control.show(true); }));
        twins.set(input, twin);
    }

    function enhance(input) {
        if (twins.has(input) || input.closest(NATIVE) || input.classList.contains('flatpickr-input')) return;
        const type = input.getAttribute('type');
        if (input.value !== '' && parse(type, input.value) === null) return;
        input.dataset.caesarPicker = type;
        if (type === 'month') {
            const twin = document.createElement('input');
            twin.type = 'text';
            twin.className = input.className;
            twin.tabIndex = input.tabIndex;
            const labels = Array.from(input.labels || []);
            input.type = 'hidden';
            Object.defineProperty(input, 'labels', { configurable: true, get: () => labels });
            input.after(twin);
            const panel = monthPanel(input, twin);
            pair(input, twin, { show: panel.show, bounds: panel.bounds, state: () => { if (input.disabled || input.readOnly) panel.close(); } });
            panel.show();
            return;
        }
        // input.labels is live and empties once the input is hidden, so its labels are kept as they were.
        const labels = Array.from(input.labels || []);
        const rtl = getComputedStyle(input.parentElement || input).direction === 'rtl';
        const config = options(type, { value: input.value, min: input.min, max: input.max, step: input.getAttribute('step') }, locale(strings));
        const picker = window.flatpickr(input, {
            ...config, position: rtl ? 'auto right' : 'auto left',
            onReady: (dates, text, instance) => {
                instance.calendarContainer.classList.add('caesar-picker');
                instance.calendarContainer.setAttribute('role', 'dialog');
                instance.prevMonthNav?.setAttribute('aria-label', strings.previous_month || '');
                instance.nextMonthNav?.setAttribute('aria-label', strings.next_month || '');
                // Number inputs show the system locale's digits (Arabic-Indic on Arabic Windows); text keeps them Latin.
                [...(instance.yearElements || []), instance.hourElement, instance.minuteElement, instance.secondElement].forEach(field => {
                    if (!field) return;
                    field.type = 'text';
                    field.inputMode = 'numeric';
                });
            },
        });
        if (!picker || !picker.altInput) return;
        Object.defineProperty(input, 'labels', { configurable: true, get: () => labels });
        // Blur, Enter and outside clicks all commit via setDate with the display format.
        const setDate = picker.setDate;
        picker.setDate = (value, notify, format) => {
            if (typeof value === 'string' && format === config.altFormat) {
                const native = typedValue(type, value, config.enableSeconds);
                if (native === null || (native && !inBounds(native, input.min, input.max))) {
                    picker.clear(false);
                    picker.altInput.value = value;
                    picker.altInput.setCustomValidity(strings.invalid);
                    return;
                }
                value = native ? parse(type, native) : '';
            }
            picker.altInput.setCustomValidity('');
            return setDate(value, notify, format);
        };
        input.addEventListener('change', () => picker.altInput.setCustomValidity(''));
        pair(input, picker.altInput, {
            // flatpickr's own writes already match its selection and are left alone, so typing in its hour field is never reset.
            show: force => {
                const held = picker.selectedDates.length > 0 ? picker.formatDate(picker.selectedDates[0], picker.config.dateFormat) : '';
                if (!force && held === input.value) return;
                const date = parse(type, input.value);
                if (date) picker.setDate(date, false);
                else picker.clear(false);
            },
            bounds: () => {
                const fresh = options(type, { value: input.value, min: input.min, max: input.max, step: input.getAttribute('step') }, picker.config.locale);
                ['minDate', 'maxDate', 'minTime', 'maxTime', 'minuteIncrement'].forEach(key => { if (key in fresh) picker.set(key, fresh[key]); });
            },
            state: () => {
                picker.set('clickOpens', !input.disabled && !input.readOnly);
                if (input.disabled || input.readOnly) picker.close();
            },
        });
    }

    function scan(root) {
        if (root.matches?.(SELECTOR)) enhance(root);
        root.querySelectorAll?.(SELECTOR).forEach(enhance);
    }

    function start() {
        if (typeof window.flatpickr !== 'function' || typeof queueMicrotask !== 'function') return;
        document.documentElement.classList.add('caesar-pickers');
        scan(document);
        new MutationObserver(records => records.forEach(record => record.addedNodes.forEach(node => { if (node.nodeType === 1) scan(node); })))
            .observe(document.body, { childList: true, subtree: true });
        // An error summary link to an enhanced field lands on its visible twin.
        document.addEventListener('click', event => {
            const link = event.target.closest?.('a[href^="#"]');
            const target = link && link.hash.length > 1 ? document.getElementById(decodeURIComponent(link.hash.slice(1))) : null;
            const twin = target && twins.get(target);
            if (!twin) return;
            event.preventDefault();
            twin.scrollIntoView({ block: 'center' });
            twin.focus();
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
}());
