/*
 * CRM-UI-DEC15: the few shared microinteractions that need script; everything else is CSS in workspace-interactions.css.
 * Nothing here invents an outcome or a number: a counter only animates towards the integer the server already printed and
 * screen readers hear that final integer at once; the bell moves only when the unread count reported by the existing poller
 * rises above the last count this tab saw; a flashed confirmation stays until the reader dismisses it. Reduced motion skips
 * every animation. No business request is made or delayed.
 */
(function () {
    'use strict';

    const reducedQuery = '(prefers-reduced-motion: reduce)';
    const countDuration = 600;

    function countFrame(target, elapsed) {
        const progress = Math.min(1, Math.max(0, elapsed / countDuration));
        return Math.round(target * (1 - Math.pow(1 - progress, 3)));
    }

    /** Animates a printed non-negative integer from zero; the element's original text is restored when it ends. */
    function countUp(element, environment) {
        const text = element.textContent.trim();
        if (!/^[0-9]{1,7}$/.test(text) || element.hasAttribute('data-counted')) return false;
        element.setAttribute('data-counted', '');
        const target = Number(text);
        const motion = environment.matchMedia(reducedQuery);
        if (target < 2 || motion.matches) return false;
        const documentRef = element.ownerDocument;
        const spoken = documentRef.createElement('span');
        spoken.className = 'sr-only';
        spoken.textContent = text;
        const visual = documentRef.createElement('span');
        visual.className = 'workspace-count-visual';
        visual.setAttribute('aria-hidden', 'true');
        visual.style.minInlineSize = text.length + 'ch';
        visual.textContent = '0';
        element.replaceChildren(spoken, visual);
        let frame;
        let start;
        function finish() {
            environment.cancelAnimationFrame(frame);
            element.replaceChildren(text);
        }
        function draw(now) {
            if (start === undefined) start = now;
            if (now - start >= countDuration || motion.matches) return finish();
            visual.textContent = String(countFrame(target, now - start));
            frame = environment.requestAnimationFrame(draw);
        }
        environment.addEventListener('pagehide', finish, { once: true });
        frame = environment.requestAnimationFrame(draw);
        return true;
    }

    /** Rings the bell when the poller's unread total rises above the last total this tab recorded; the first is a baseline. */
    function bellWatcher(bell, environment) {
        const key = 'caesar-bell-unread:' + bell.getAttribute('href');
        let previous = null;
        try {
            const stored = environment.sessionStorage.getItem(key);
            if (stored !== null && /^[0-9]{1,9}$/.test(stored)) previous = Number(stored);
        } catch (error) { /* Private mode: ring only on rises seen within this page. */ }
        return function onSummary(event) {
            const payload = event.detail || {};
            const count = Object.prototype.hasOwnProperty.call(payload, 'unread_total') ? payload.unread_total : payload.unread_calendar;
            if (!Number.isSafeInteger(count) || count < 0) return false;
            const rose = previous !== null && count > previous;
            previous = count;
            try { environment.sessionStorage.setItem(key, String(count)); } catch (error) { /* See above. */ }
            if (!rose || environment.matchMedia(reducedQuery).matches) return false;
            bell.classList.remove('is-ringing');
            void bell.offsetWidth;
            bell.classList.add('is-ringing');
            environment.setTimeout(() => bell.classList.remove('is-ringing'), 700);
            return true;
        };
    }

    /** Adds a labelled close button to a flashed confirmation; it never closes on its own. */
    function dismissible(alert, documentRef) {
        const label = alert.getAttribute('data-dismiss-label');
        if (!label || alert.querySelector('[data-status-dismiss-button]')) return;
        const button = documentRef.createElement('button');
        button.type = 'button';
        button.className = 'workspace-status-dismiss';
        button.setAttribute('data-status-dismiss-button', '');
        button.setAttribute('aria-label', label);
        button.title = label;
        const icon = documentRef.createElement('i');
        icon.className = 'ti tabler-x';
        icon.setAttribute('aria-hidden', 'true');
        button.append(icon);
        button.addEventListener('click', () => {
            const content = documentRef.getElementById('content');
            alert.hidden = true;
            if (content) content.focus();
        });
        alert.append(button);
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = { countFrame, countUp, bellWatcher, dismissible };
    if (typeof document === 'undefined') return;
    document.querySelectorAll('.visa-workspace-number').forEach(element => countUp(element, window));
    const bell = document.querySelector('.calendar-notification-bell[data-calendar-unread-url]');
    if (bell) document.addEventListener('notification-summary', bellWatcher(bell, window));
    document.querySelectorAll('[data-status-dismiss]').forEach(alert => dismissible(alert, document));
}());
