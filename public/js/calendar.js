(() => {
    'use strict';
    // S-12-CAL3: mounts the purchased Vuexy FullCalendar on the scoped CalendarFeed and enhances the native forms. Without
    // this script (or the FullCalendar bundle) the server-rendered month list and native forms stay complete.
    const MAX_PAGES = 100;
    const ZONE = 'Asia/Damascus';

    /** Date-only arithmetic on YYYY-MM-DD, in UTC so no browser zone or DST shift can move the day. */
    function addDays(ymd, days) {
        const [year, month, day] = ymd.split('-').map(Number);
        return new Date(Date.UTC(year, month - 1, day + days)).toISOString().slice(0, 10);
    }

    /**
     * The feed's all-day end date is inclusive while FullCalendar's end is exclusive. Timed values are Damascus wall times
     * without offset, rendered as-is because the calendar runs in UTC-coerced mode.
     */
    function toCalendarEvent(item, colors) {
        return {
            id: String(item.id), title: item.title, url: item.url, allDay: item.all_day === true,
            start: item.all_day ? item.start_date : item.starts_at,
            end: item.all_day ? addDays(item.end_date, 1) : item.ends_at,
            classNames: ['bg-label-' + ((colors && colors[item.label]) || 'secondary')],
            extendedProps: { label: item.label },
        };
    }

    /** The current Damascus wall time as an offsetless ISO string, so "today" never follows the browser's zone. */
    function damascusNow(date) {
        const parts = {};
        for (const part of new Intl.DateTimeFormat('en-GB', {
            timeZone: ZONE, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit',
        }).formatToParts(date)) parts[part.type] = part.value;
        return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}:${parts.second}`;
    }

    function feedPageUrl(base, range, page) {
        let url = `${base}${base.includes('?') ? '&' : '?'}from=${encodeURIComponent(range.from)}&until=${encodeURIComponent(range.until)}`;
        if (range.label) url += `&label=${encodeURIComponent(range.label)}`;
        return `${url}&page=${page}`;
    }

    function failure(kind) {
        const error = new Error(kind);
        error.kind = kind;
        return error;
    }

    /** Every page of the range; an ended session, a failure or an over-long period is an error, never a shorter list. */
    async function loadRange(fetcher, base, range, maxPages = MAX_PAGES) {
        const items = [];
        let page = 1;
        let last = 1;
        do {
            let body;
            try {
                const response = await fetcher(feedPageUrl(base, range, page), {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store',
                });
                if (response.status === 401) throw failure('session');
                if (!response.ok) throw failure('failed');
                body = await response.json();
            } catch (error) {
                throw error && error.kind ? error : failure('failed');
            }
            if (!body || !Array.isArray(body.data) || !Number.isInteger(body.last_page)) throw failure('failed');
            items.push(...body.data);
            last = body.last_page;
            page += 1;
        } while (page <= last && page <= maxPages);
        if (last > maxPages) throw failure('too_many');
        return items;
    }

    function mountCalendar(doc, win) {
        const element = doc.getElementById('calendar');
        const shell = doc.querySelector('[data-calendar-shell]');
        const fallback = doc.querySelector('[data-calendar-fallback]');
        if (!element || !shell || typeof win.Calendar !== 'function') return null;
        const texts = JSON.parse(element.dataset.texts);
        const colors = JSON.parse(element.dataset.colors);
        const errorBox = doc.querySelector('[data-calendar-error]');
        const errorText = doc.querySelector('[data-calendar-error-text]');
        const retry = doc.querySelector('[data-calendar-retry]');
        const login = doc.querySelector('[data-calendar-login]');
        const status = doc.querySelector('[data-calendar-status]');
        const labelSelect = doc.getElementById('calendar-label');
        const createUrl = element.dataset.createUrl;
        let label = element.dataset.label || '';
        let feedRequest = 0;
        const showError = kind => {
            errorText.textContent = kind === 'session' ? texts.session : kind === 'too_many' ? texts.tooMany : texts.failed;
            login.hidden = kind !== 'session';
            retry.hidden = kind === 'session';
            errorBox.hidden = false;
            element.classList.add('calendar-feed-failed');
            // The server month list stays readable when the calendar cannot show the period.
            if (fallback) fallback.hidden = false;
        };
        const clearError = () => {
            errorBox.hidden = true;
            element.classList.remove('calendar-feed-failed');
            if (fallback) fallback.hidden = true;
        };
        shell.hidden = false;
        if (fallback) fallback.hidden = true;
        const narrow = typeof win.matchMedia === 'function' && win.matchMedia('(max-width: 575.98px)').matches;
        const calendar = new win.Calendar(element, {
            plugins: [win.dayGridPlugin, win.interactionPlugin, win.listPlugin, win.timegridPlugin],
            timeZone: 'UTC',
            now: () => damascusNow(new Date()),
            initialView: narrow ? 'listMonth' : 'dayGridMonth',
            initialDate: element.dataset.initialDate,
            locale: element.dataset.locale,
            direction: element.dataset.direction,
            firstDay: 6,
            headerToolbar: { start: 'prev,next today', center: 'title', end: 'dayGridMonth,timeGridWeek,timeGridDay,listMonth' },
            buttonText: { today: texts.views.today, month: texts.views.month, week: texts.views.week, day: texts.views.day, list: texts.views.list },
            buttonHints: { prev: texts.previous, next: texts.next, today: texts.views.today },
            allDayText: texts.allDay,
            noEventsText: texts.noEvents,
            moreLinkText: count => `+${count} ${texts.more}`,
            editable: false,
            selectable: false,
            navLinks: true,
            dayMaxEvents: 2,
            height: 'auto',
            events: (info, success, fail) => {
                const request = ++feedRequest;
                const range = { from: info.startStr.slice(0, 10), until: info.endStr.slice(0, 10), label };
                loadRange(win.fetch.bind(win), element.dataset.feedUrl, range).then(items => {
                    if (request === feedRequest) clearError();
                    success(items.map(item => toCalendarEvent(item, colors)));
                }, error => {
                    if (request === feedRequest) showError(error.kind);
                    fail(error);
                });
            },
            loading: busy => {
                element.setAttribute('aria-busy', busy ? 'true' : 'false');
                status.textContent = busy ? texts.loading : '';
            },
            dateClick: createUrl ? info => win.location.assign(`${createUrl}&date=${info.dateStr.slice(0, 10)}`) : undefined,
        });
        calendar.render();
        retry.addEventListener('click', () => calendar.refetchEvents());
        if (labelSelect) {
            labelSelect.addEventListener('change', () => {
                label = labelSelect.value;
                calendar.refetchEvents();
            });
        }
        return calendar;
    }

    function toggleGroup(group, on) {
        group.hidden = !on;
        for (const control of group.querySelectorAll('input, select, textarea, button')) control.disabled = !on;
    }

    /** Shows only the chosen timing fields and audience list; disabled controls are not posted, like the server mapping. */
    function enhanceForm(doc) {
        const form = doc.querySelector('[data-calendar-form]');
        if (!form) return;
        const sync = () => {
            const guests = form.querySelector('[data-external-guests]');
            if (guests) {
                const meeting = form.querySelector('#calendar-label').value === 'meeting';
                const enabled = meeting && form.querySelector('#calendar-external').checked;
                toggleGroup(guests, meeting);
                toggleGroup(guests.querySelector('[data-guest-input]'), enabled);
                guests.querySelector('textarea').required = enabled;
            }
            const period = form.querySelector('[data-period-choice]:checked');
            for (const group of form.querySelectorAll('[data-period]')) toggleGroup(group, !period || group.dataset.period === period.value);
            const audience = form.querySelector('[data-audience-choice]:checked');
            for (const picker of form.querySelectorAll('[data-audience-list]')) toggleGroup(picker, !!audience && picker.dataset.audienceList === audience.value);
        };
        for (const hint of form.querySelectorAll('[data-period-nojs]')) hint.hidden = true;
        form.addEventListener('change', event => {
            if (event.target.matches('[data-period-choice], [data-audience-choice], #calendar-label, #calendar-external')) sync();
        });
        sync();
    }

    /** In-place search and paging of the scoped choices; checked choices are always kept. */
    function enhancePicker(doc, picker, fetcher) {
        const list = picker.querySelector('[data-picker-list]');
        const input = picker.querySelector('[data-picker-q]');
        const button = picker.querySelector('[data-picker-search]');
        const more = picker.querySelector('[data-picker-more]');
        const error = picker.querySelector('[data-picker-error]');
        const field = picker.dataset.field;
        let next = more && !more.hidden ? Number(more.dataset.nextPage) : null;
        let term = input.value.trim();
        let requestId = 0;
        let busy = false;
        for (const hint of picker.querySelectorAll('[data-picker-nojs]')) hint.hidden = true;
        const load = async (page, replace) => {
            const request = ++requestId;
            busy = true;
            error.hidden = true;
            try {
                const response = await fetcher(`${picker.dataset.optionsUrl}&q=${encodeURIComponent(term)}&page=${page}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store',
                });
                if (!response.ok) throw new Error(String(response.status));
                const body = await response.json();
                if (request !== requestId) return;
                if (replace) {
                    for (const row of [...list.children]) {
                        const box = row.querySelector('input');
                        if (!box || !box.checked) row.remove();
                    }
                }
                for (const item of body.data) {
                    if (picker.querySelector(`input[value="${Number(item.id)}"]`)) continue;
                    const row = doc.createElement('li');
                    row.className = 'form-check';
                    const box = doc.createElement('input');
                    Object.assign(box, { className: 'form-check-input', type: 'checkbox', name: `${field}[]`, value: String(item.id), id: `${picker.id}-${item.id}` });
                    const text = doc.createElement('label');
                    Object.assign(text, { className: 'form-check-label', htmlFor: box.id, textContent: item.label });
                    text.dir = 'auto';
                    row.append(box, text);
                    list.append(row);
                }
                if (!list.children.length) {
                    const empty = doc.createElement('li');
                    empty.className = 'text-body-secondary small';
                    empty.textContent = picker.dataset.empty;
                    list.append(empty);
                }
                next = body.next_page;
                if (more) more.hidden = !next;
            } catch {
                if (request !== requestId) return;
                error.textContent = picker.dataset.failed;
                error.hidden = false;
            } finally {
                if (request === requestId) busy = false;
            }
        };
        button.addEventListener('click', event => {
            event.preventDefault();
            term = input.value.trim();
            load(1, true);
        });
        input.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                button.click();
            }
        });
        if (more) {
            more.addEventListener('click', event => {
                event.preventDefault();
                if (next && !busy) load(next, false);
            });
        }
    }

    const api = { addDays, toCalendarEvent, damascusNow, feedPageUrl, loadRange, mountCalendar, enhanceForm };
    if (typeof window !== 'undefined') window.CaesarCalendar = api;
    if (typeof document !== 'undefined' && typeof document.querySelector === 'function') {
        mountCalendar(document, window);
        enhanceForm(document);
        for (const picker of document.querySelectorAll('[data-calendar-picker]')) enhancePicker(document, picker, window.fetch.bind(window));
    }
})();
