// ARGO-INCIDENT-TICKETS: asks once per page whether today's Argo follow-up popup is due. The server answers with the popup's
// markup only the first time on each Damascus day (ArgoReminders), otherwise 204; nothing is marked read or sent anywhere.
(() => {
    'use strict';

    const meta = document.querySelector('meta[name="argo-reminder"]');
    const token = document.querySelector('meta[name="csrf-token"]');
    if (!meta || !token || typeof window.fetch !== 'function') {
        return;
    }

    const show = (html) => {
        const holder = document.createElement('div');
        holder.innerHTML = html;
        const dialog = holder.querySelector('dialog[data-argo-reminder-dialog]');
        if (!dialog || typeof dialog.showModal !== 'function') {
            return;
        }
        const previous = document.activeElement;
        document.body.appendChild(dialog);
        dialog.addEventListener('close', () => {
            dialog.remove();
            if (previous && typeof previous.focus === 'function') {
                previous.focus();
            }
        });
        dialog.querySelector('[data-argo-reminder-close]')?.addEventListener('click', () => dialog.close());
        dialog.showModal();
    };

    const ask = () => {
        window.fetch(meta.content, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': token.content, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then((response) => (response.status === 200 ? response.json() : null))
            .then((body) => {
                if (body && typeof body.html === 'string') {
                    show(body.html);
                }
            })
            .catch(() => {
                // The ticket list still marks overdue tickets; a missed popup changes nothing else.
            });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ask, { once: true });
    } else {
        ask();
    }
})();
